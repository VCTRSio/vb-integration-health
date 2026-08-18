# vb-integration-health — PAUSED pending a core read seam

> # ✅ RESOLVED 2026-08-17 — this halt is OVER. Historical record only.
>
> **Do not act on the status line or the "To resume" checklist below — both are
> discharged.** This document is retained because it is the record of WHY a core round
> happened and why `App\Models\IntegrationRun` is not a sanctioned seam; it is not a
> description of the branch's current state.
>
> **What resolved it:** core added `IntegrationRunRecorder::latestPerIdentity()` (the
> full-roster read seam), landing on core master at **`63ace1b`**. The plugin's reader was
> reworked onto it (`src/Support/IntegrationHealthReader.php:44`), the harness was re-pinned
> from `f7ad1f7` to `63ace1b` (`scripts/test-in-app.sh:48`), and `php tools/plugin-lint.php`
> is clean **with NO allowlist** — the outcome this halt was called to obtain.
>
> **Current state:** all seven implementation tasks complete and reviewed; whole suite green
> (Pest + vitest + build + lint + typecheck). The branch is at READY-TO-RELEASE, awaiting an
> owner release decision. Still never pushed, tagged, merged or published.
>
> **The `HEAD: c2c1f84` below is eleven-plus commits stale.** For the shipped architecture
> read the `AMENDED 2026-08-17` block at the top of
> `docs/superpowers/specs/2026-08-17-vb-integration-health-design.md`.
>
> Deployment caveat that did NOT change: `63ace1b` is merged to core master but **not
> deployed** (prod runs rc3, the seam is post-rc4), so the BOARD's value stays deploy-gated.
> The escalation half rides `overdue()` and is unaffected.

**Date:** 2026-08-17
**Branch:** `feat/integration-health-board` (local only — never pushed)
**HEAD:** `c2c1f84`
**Status:** ~~Plan execution HALTED mid-Task-2 by owner decision. Not releasable, not merged.~~
→ **SUPERSEDED — see the RESOLVED banner above.**

## Why we stopped

Task 2 built the full-roster read model. It reads core's `integration_runs` through
`use App\Models\IntegrationRun`, which the approved design explicitly sanctioned
(shortlist record: "Consuming `IntegrationRunRecorder`/`IntegrationRun` is fine").

The plugin's own `tools/plugin-lint.php` rejects that import:

```
[import-boundary (no cross-plugin or core-model imports)]
  src/Support/IntegrationHealthReader.php:7: use App\Models\IntegrationRun; (forbidden import: App\Models\IntegrationRun)
plugin-lint: 1 violation(s)
```

The rule exists because importing a core Eloquent model bypasses the core seams. Three
options were put to the owner:

1. Narrow allowlist for `IntegrationRun` only.
2. Rewrite the reader on `DB::table()` — rejected on the merits: the query builder gets no
   Eloquent global scopes, so the tenant fence would have to be hand-written as explicit
   `WHERE` predicates. That duplicates a security control core owns. Core's own `overdue()`
   deliberately routes its inner scan through `IntegrationRun::query()` precisely so
   `TenantScope` applies — and that scope is the **only** tenant fence in the superuser
   test harness, where Postgres RLS is bypassed.
3. **Owner chose:** halt, and add a proper core read seam in its own gated round.

## Why this gap exists at all

`IntegrationRunRecorder::overdue()` returns ONLY already-overdue runs. A health board needs
the *full* roster — healthy rows, "last succeeded 4 minutes ago", never-armed rows. Core
exposes no method for that, so the plugin reproduced the query. The right fix is for core to
own the read, exactly as it owns the overdue read.

## The core change requested (its own gated round)

Minimal seam on `App\Support\Integration\IntegrationRunRecorder`:

```php
/**
 * The LATEST run per (integration_type, target_ref) in the current tenant scope —
 * every identity, not only the overdue ones. Same DISTINCT ON shape and same
 * tenant fencing as overdue(), so the two agree on what "the latest run" means.
 *
 * @return Collection<int, IntegrationRun>
 */
public function latestPerIdentity(): Collection
```

Implementation is the existing `overdue()` body minus the two `expected_next_at` filters:
the `DISTINCT ON (integration_type, target_ref)` subquery ordered `started_at DESC`, run
through the tenant-scoped Eloquent builder, hydrated back to detached models.

**This removes the plugin's need to import `App\Models\*` entirely.** The plugin calls
`app(IntegrationRunRecorder::class)->latestPerIdentity()` and reads properties off the
returned models without a `use` statement; `App\Support\Integration\IntegrationRunStatus`
is already allowed by the lint (`App\Support\*` is explicitly permitted). Lint goes clean
with no allowlist and no relaxed boundary.

## Consequence the owner should hold onto

The board now needs this seam **deployed** before it can ship — on top of the pre-existing
caveat that only `oauth_token_refresh` is an armed writer on rc3. Escalation is unaffected:
it uses `overdue()`, which is per-tenant and already deployed on rc3.

## State of the work

| Task | Status |
|---|---|
| 1. Harden scaffold (harness, migration, model) | **Complete**, reviewed clean after one fix round |
| 2. Health state + read model | **Committed but lint-red** — see below |
| 3-7 | Not started |

### Task 1 — keep as-is
Harness pinned to core `f7ad1f7` and now *enforces* the pin every run; signs with the
correct `angusfox-ed25519-2026` key; pre-migrates plugin tables COMMITTED. Ledger table
carries fail-closed FORCE-RLS + `OWNER TO postgres` + the partial unique index that makes
escalation fire once per silence episode. Model carries `BelongsToTenant` + `HasStringUuid`.

### Task 2 — mostly salvageable
`c2c1f84` is deliberately left on the branch rather than reverted. Only the reader's data
access changes when the seam lands:

- `src/Support/HealthState.php` — **keep unchanged.**
- `src/Support/IntegrationHealthRow.php` — **keep unchanged.**
- `src/Support/IntegrationHealthReader.php` — **one change:** drop the `use App\Models\IntegrationRun`
  and the inline `DISTINCT ON` query; call `latestPerIdentity()` instead. All state-derivation
  logic stays.
- `tests/IntegrationHealthReaderTest.php` — **keep**, including three tests added beyond the
  plan (sort order, tenant fencing, and a non-empty pin on the core-agreement assertion,
  which as written would have passed with both lists empty).

**The branch is currently lint-red on purpose.** Do not treat that as a regression; it is the
open item this pause exists to close.

## Non-obvious findings worth carrying forward

- **Nothing binds a `TenantContext` outside an HTTP request.** `integration_runs.tenant_type/tenant_id`
  are NOT NULL, so creating runs in a test without binding a tenant fails `SQLSTATE 23502`.
  Tests bind one via a helper. Related and important: `TenantScope::apply()` returns **early**
  when unbound — so an unfenced reader would read *every* tenant's rows, and a test that
  forgets to bind proves nothing about fencing.
- **Core master moved off the pin during this work** (`f7ad1f7` → `144ec92`) via an unrelated
  concurrent session (docs-only commit). Our firewall held — we authored nothing in core. The
  harness pins and enforces `f7ad1f7`, so tests were unaffected. Note that
  `git status --porcelain` alone is necessary-but-not-sufficient as a firewall proof when
  other sessions share the repo.
- **`tools/plugin-lint.php` is new in the generator.** Older external plugins (vb-hrizn,
  vb-pulse) do not ship it, which is why vb-hrizn's `use App\Models\PluginNamespace` and
  `use App\Models\WebhookEndpoint` never tripped it. Those imports are now retroactively
  out of policy — worth a separate sweep decision.
- **Generator defect found and fixed locally:** `manifest.json` / `plugin.spec.json` emitted
  select-field `options` as bare strings, but core's `ManifestValidator` requires
  `{value,label}` objects — install failed outright. Fixed here; the generator still emits
  the bad shape upstream.
- `pluginInstallSignedAndBoot()` in `tests/bootstrap.php` now enables the plugin and hard-fails
  if it cannot. A later test needing disabled-state behavior must disable explicitly.

## Minor findings deferred to the final whole-branch review

- T1-a `scripts/test-in-app.sh` — re-point swallows git stderr, hiding the real cause of a
  failed re-point.
- T1-b `scripts/test-in-app.sh` — `CORE_PIN` is env-overridable, which can defeat the
  "do not test against any other core commit" constraint. **Reviewer flagged this one for the
  OWNER**: hardcode, or keep the override for convenience (resolved sha is echoed every run).
- T1-c `scripts/test-in-app.sh` — redundant `rm -rf "$DEST"`.
- T1-d migration — docblock claims "self-sufficient on ANY substrate", but
  `CREATE UNIQUE INDEX IF NOT EXISTS` aborts on a pre-fix host holding duplicate open
  episodes, and matches on index NAME only.
- T1-e migration — policy omits an explicit `WITH CHECK` (behaviorally identical via
  Postgres' USING fallback; core spells both out).
- T1-f `tests/LedgerSchemaTest.php` — policy test asserts only the policy NAME, not that the
  predicate matches core's verbatim text.
- T2-a `overdueSeconds` is populated even on non-`Overdue` rows (a grace-window row reads
  `healthy` with `overdueSeconds ≈ 300`). Per the plan; decide at the board task whether the
  UI should suppress it.

## Where the core work happens

In a **worktree**, not the main checkout: `/home/carmelo/Work/VCTRS/vctrbase-php-core-seam`
on branch `feat/integration-run-latest-per-identity`, branched from `144ec92`.

Two reasons this matters to whoever resumes here:

- Core `master` is shared and demonstrably active (an unrelated session committed to it
  mid-build). Isolating the seam work keeps this plugin's firewall proof —
  `git -C vctrbase-php status --porcelain` empty — meaningful.
- Worktrees share the object database, so the seam commit is reachable from the main
  checkout. This harness can pin straight to it with `CORE_PIN=<sha> bash scripts/test-in-app.sh`
  and verify the integration **before** anything merges to master or deploys.

Note that `docker-compose.yml`'s `app` service mounts `".:/var/www/html"` — the MAIN
checkout — so testing a worktree's code requires overriding that mount
(`-v "$WT:/var/www/html" -v "$MAIN/vendor:/var/www/html/vendor"`), exactly as this plugin's
own `scripts/test-in-app.sh` does.

## To resume

1. Land the core seam in its own gated round.
2. Hand back a brief naming the core commit SHA carrying `latestPerIdentity()`.
3. Set `CORE_PIN` in `scripts/test-in-app.sh` to that commit — it can be a worktree-branch
   commit; it does NOT need to be merged to master or deployed to verify the integration
   locally. (A real deploy is still required before the board can ship to production.)
4. Rework `IntegrationHealthReader` onto the seam; confirm `php tools/plugin-lint.php` is clean.
5. Resume the plan at Task 3 (`docs/superpowers/plans/2026-08-17-vb-integration-health.md`),
   via `superpowers:subagent-driven-development`, Opus implementer and Opus reviewer.

Nothing has been pushed, tagged, merged, or submitted to the marketplace.
