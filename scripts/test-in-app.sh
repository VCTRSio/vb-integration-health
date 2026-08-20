#!/usr/bin/env bash
#
# test-in-app.sh — run the Integration Health Pest suite against a throwaway
# vctrbase-php worktree, inside the app container, using a PRIVATE test database.
#
# vb-integration-health is an EXTERNAL, uploaded, first-party plugin — it does not live in
# the app tree. Its tests therefore run against a mounted, throwaway app worktree:
#
#   1. Restore the private DB ($DB) from the committed schema dump (shared postgres).
#   2. Run the app's in-tree migrations (`artisan migrate`) — this creates the
#      app_user role + pgsql_app connection (enforce_real_rls) but NOT the plugin's
#      own tables; feature tests install+migrate the plugin in-process, unit tests
#      run its migrations directly.
#   3. Sync this plugin's tests/ into the worktree at tests/Feature/Plugins/VbIntegrationHealth/
#      — a path Pest already scans, so the tests inherit the app's TestCase +
#      DatabaseTransactions + the worktree Pest.php beforeEach hooks.
#   4. Mount the plugin read-only at /plugin-src and pass the VCTRS signing key via env
#      (PLUGIN_PRIV / PLUGIN_PUB) so the signed-install boot test can sign a real ZIP.
#   5. Run Pest against the synced test path (or an optional override arg).
#
# Usage:
#   scripts/test-in-app.sh                                       # whole suite
#   scripts/test-in-app.sh tests/Feature/Plugins/VbIntegrationHealth/MigrationsTest.php
#   scripts/test-in-app.sh tests/Feature/Plugins/VbIntegrationHealth "--filter=isolation"
#
# Env overrides:
#   MAIN   app repo (has the running docker compose stack)   default: ../../vctrbase-php
#   WT     throwaway app worktree to mount                    default: ../../vctrbase-php-vb-integration-health-test
#   KEYDIR dir holding vctrs.privkey.b64 / vctrs.pubkey.b64
#   DB     private test database name                         default: vctrs_test_vb_integration_health
set -euo pipefail

PLUGIN="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MAIN="${MAIN:-$(cd "$PLUGIN/../../vctrbase-php" && pwd)}"
WT="${WT:-$PLUGIN/../../vctrbase-php-vb-integration-health-test}"
KEYDIR="${KEYDIR:-$(cd "$PLUGIN/../../.plugin-signing-keys" && pwd)}"
DB="${DB:-vctrs_test_vb_integration_health}"

# The core commit this plugin's suite is pinned to. Bump deliberately, never
# implicitly — and see the enforcement block below: this value is CHECKED on
# every run, not only when the worktree is first created.
#
# 57d0d71 is core's v1.0.0-rc.6 tag — DEPLOYED to production 2026-08-20. rc6
# carries both gates this plugin waited on: the IntegrationRunRecorder::
# latestPerIdentity() read seam (merged at 63ace1b, the previous pin), and rc6's
# A1 change that widened integration_runs.started_at to timestamp(6) and altered
# which row wins a tie in latestPerIdentity() — behaviour this board consumes
# directly. Pinning to the deployed SHA is what makes this gate meaningful.
CORE_PIN="${CORE_PIN:-57d0d71}"

# Optional args: $1 = test path/dir (relative to worktree root), $2… = extra pest flags.
TARGET="${1:-tests/Feature/Plugins/VbIntegrationHealth}"
shift || true
EXTRA_ARGS="$*"

PRIV="$(cat "$KEYDIR/vctrs.privkey.b64")"
PUB="$(cat "$KEYDIR/vctrs.pubkey.b64")"

# ── Create the throwaway worktree if missing (pinned, NOT floating HEAD) ────────
# Pinned to $CORE_PIN so a core commit landing mid-development cannot change what
# this plugin's suite runs against.
if [ ! -d "$WT" ]; then
  echo ">> creating throwaway worktree $WT at $CORE_PIN"
  git -C "$MAIN" worktree add -f --detach "$WT" "$CORE_PIN" >/dev/null
fi
WT="$(cd "$WT" && pwd)"

DEST="$WT/tests/Feature/Plugins/VbIntegrationHealth"

# ── ENFORCE the pin on EVERY run ───────────────────────────────────────────────
# The block above only fires the first time. Without this check a worktree that
# already exists at some other commit is used silently and the pin is decorative
# — core master has already moved past $CORE_PIN, so this drift is live, not
# theoretical. Verify, re-point, and re-verify; a mismatch must never pass.
PIN_SHA="$(git -C "$MAIN" rev-parse "${CORE_PIN}^{commit}" 2>/dev/null)" || {
  echo "!! FATAL: CORE_PIN '$CORE_PIN' does not resolve to a commit in $MAIN." >&2
  exit 1
}
WT_SHA="$(git -C "$WT" rev-parse HEAD)"

if [ "$WT_SHA" != "$PIN_SHA" ]; then
  echo ">> worktree is at ${WT_SHA:0:7}, pin is ${PIN_SHA:0:7} — re-pointing"
  # The plugin tests/ sync lives at an UNTRACKED path that core does not carry,
  # so a forced detached checkout cannot fight it; it is wiped and re-synced
  # below regardless (see the `rm -rf "$DEST"` at the sync step). --force also
  # discards the in-tree-plugin removal made by a previous run, which this script
  # redoes every time anyway.
  #
  # stderr is deliberately NOT swallowed: when this checkout fails the FATAL below
  # is generic ("worktree is at X but the pin is Y"), and git's own message is the
  # only thing that says WHY — a locked index, a missing object, a dirty tree.
  git -C "$WT" checkout --detach --force "$CORE_PIN" >/dev/null || true

  WT_SHA="$(git -C "$WT" rev-parse HEAD)"
  if [ "$WT_SHA" != "$PIN_SHA" ]; then
    echo "!! FATAL: worktree $WT is at $WT_SHA but the pin $CORE_PIN is $PIN_SHA." >&2
    echo "!! Refusing to run the suite against an unpinned core tree." >&2
    echo "!! Fix it manually:  git -C $WT checkout --detach $CORE_PIN" >&2
    exit 1
  fi
fi
echo ">> core worktree pinned at ${PIN_SHA:0:7} (verified)"

echo ">> syncing plugin tests → $DEST"
rm -rf "$DEST"
mkdir -p "$DEST"
cp -R "$PLUGIN/tests/." "$DEST/"

# Defensive only: core carries NO in-tree plugins/vb-integration-health at $CORE_PIN, so
# this never fires today. It is retained because the harness installs the uploaded
# plugin in-process under the same slug — should core ever vendor one, the in-tree
# copy would shadow the uploaded install and every route/widget assertion would
# silently exercise the wrong code. The guard is cheap; the failure it prevents is not.
if [ -d "$WT/plugins/vb-integration-health" ]; then
  echo ">> removing in-tree plugins/vb-integration-health from worktree ($WT)"
  rm -rf "$WT/plugins/vb-integration-health"
fi

cd "$MAIN"

echo ">> restoring $DB from the schema dump (shared postgres, private DB)…"
docker compose exec -T postgres sh -c \
  "dropdb -U postgres --if-exists $DB >/dev/null 2>&1; \
   createdb -U postgres $DB && \
   psql -q -U postgres -d $DB -f /docker-entrypoint-initdb.d/01-schema.sql >/dev/null 2>&1 && \
   echo '   '$DB' ready'"

echo ">> running pest ($TARGET) in worktree ($WT)…"
# NOTE on the core `artisan migrate` below: its stdout is silenced (hundreds of
# routine migration lines) but its stderr is NOT. The step is allowed to fail
# (`|| true`) because the schema dump has usually already supplied the tables —
# but a genuinely broken core migration would then leave a HALF-BUILT database
# and surface far away as an inscrutable Pest failure. Letting stderr through is
# what names the real cause at the point it happens.
#
# Everything inside the `sh -c "…"` string below is ONE logical line: a
# backslash-newline inside double quotes is a line continuation and is removed.
# Do NOT add a `#` comment in there — it would comment out every command after it.
docker compose run --rm -T --no-deps \
  -v "$WT:/var/www/html" \
  -v "$MAIN/vendor:/var/www/html/vendor" \
  -v "$PLUGIN:/plugin-src:ro" \
  -e DB_DATABASE="$DB" -e APP_ENV=testing \
  -e PLUGIN_SRC=/plugin-src -e PLUGIN_PRIV="$PRIV" -e PLUGIN_PUB="$PUB" \
  app sh -c "rm -rf database/schema 2>/dev/null || true; \
             touch .env; \
             php artisan migrate --force --no-interaction >/dev/null || true; \
             php artisan migrate --force --no-interaction --realpath --path=/plugin-src/database/migrations && \
             php -d memory_limit=1024M ./vendor/bin/pest $TARGET $EXTRA_ARGS"
