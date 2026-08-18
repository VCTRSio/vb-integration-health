# vb-integration-health — Design

> Owner-approved design record, 2026-08-17. Derived from
> `vctrbase-php/docs/superpowers/specs/2026-08-17-next-plugin-build-shortlist.md`
> (shortlist item 3). Grounded against core **`f7ad1f7`** (= `v1.0.0-rc.4`) by reading the
> tree, not from memory. Prod runs **rc3** (`1579c35`).

---

## AMENDED 2026-08-17 — the read seam was reworked mid-build (READ THIS FIRST)

**This amendment supersedes three passages of the design below. They are left in place
deliberately — this is the record of what was approved, not a description of what shipped —
but where they disagree with this block, THIS BLOCK IS THE SHIPPED ARCHITECTURE.**

The three superseded passages are marked inline with **`⚠ SUPERSEDED`** and each points
back here: the "Core seams consumed" bullet, the "Read model" paragraph, and the "Testing"
harness pin.

### 1. `App\Models\IntegrationRun` is NOT a sanctioned seam — the import is FORBIDDEN

The design sanctioned reading `App\Models\IntegrationRun` directly, quoting the shortlist
("Consuming `IntegrationRunRecorder`/`IntegrationRun` is fine"). **That was reversed.**
The plugin's own `tools/plugin-lint.php` rejects any `App\Models\*` import in `src/`, and
the owner declined to add an allowlist entry for it. `php tools/plugin-lint.php` must stay
clean **with NO allowlist** — this is now a binding constraint on the branch, not a
preference.

The reversal is recorded in full, with the three options considered and the owner's choice,
in `docs/superpowers/2026-08-17-HANDOFF-paused-for-core-seam.md`. Build was HALTED mid-Task-2
for it, and a core round was run to add the missing seam.

### 2. The reader no longer runs its own query — it calls `latestPerIdentity()`

The design had the reader running its own `DISTINCT ON (integration_type, target_ref)` query
over `IntegrationRun`. **It does not.** `src/Support/IntegrationHealthReader.php:44` now calls
core's `IntegrationRunRecorder::latestPerIdentity()` — the full-roster read seam added by the
core round above. The rejected alternative was a `DB::table()` rewrite, declined on the
merits: the query builder gets no Eloquent global scopes, so the tenant fence would have had
to be hand-written as explicit `WHERE` predicates, duplicating a security control core owns.

`latestPerIdentity()` and `overdue()` narrow the **same** tenant-fenced query inside core, so
the board and the escalation authority cannot drift about what "the latest run" means. The
plugin now owns only the derivation (raw runs in, health states out).

What is UNCHANGED: `IntegrationRunRecorder::overdue()` remains the sole escalation authority,
and the state table and precedence rules below still describe the shipped derivation exactly.

### 3. The test harness pins core `63ace1b`, not `f7ad1f7`

`scripts/test-in-app.sh:48` pins `CORE_PIN=63ace1b` — the merge that landed
`latestPerIdentity()`. `f7ad1f7` predates the seam, so the suite cannot run against it.

Deployment consequence, unchanged by any of the above: `63ace1b` is merged to core master but
**NOT deployed** — the seam is post-rc4 and prod runs rc3. The pin lets the suite verify the
integration locally; shipping the board to production still waits on the owner deploying a
core build that carries the seam. The escalation half has no such dependency (it rides
`overdue()`, which is deployed on rc3).

---

## What this plugin is — and is not

Core already ships the **detection** half of integration health monitoring:
`IntegrationRunRecorder::overdue()` answers the silence question, and the scheduled
`integrations:health-sweep` command emits a structured log line per overdue integration.
The R1-E beacon names a UI/API/alerting surface as "the deliverable for future work".

**This plugin is that surface.** It is a dealer-facing UI and escalation packaging layer.
It does **not** reimplement overdue detection: `overdue()` remains the sole authority for
what counts as overdue and the only input to escalation. A test pins the plugin's own
read model to agree with it.

## Deployment reality (do not paper over)

Three writers record integration runs:

| # | Writer | `integration_type` | Cadence | Shipped | On deployed rc3? |
|---|---|---|---|---|---|
| 1 | `OAuthConnectionManager::refresh()` | `oauth_token_refresh` | token lifetime | rc3 | ✅ **armed** |
| 2 | context-hub `RunSyndicationJob` | `context_syndication` | opt-in per destination | rc4 | ❌ |
| 3 | inventory-hub `FeedPollJob` | `inventory_feed_poll` | `poll_interval_hours` | rc4 | ❌ |

On the currently deployed host **only writer #1 is armed**, so the board will be
near-empty in production until rc4 deploys. The build is unblocked; the *value* is
deploy-gated. The UI is designed to make this legible rather than to hide it (see
"Coverage honesty").

## Core seams consumed

All read-only or event-emitting. **Zero vctrbase-php edits.**

- `App\Support\Integration\IntegrationRunRecorder::overdue(int $graceSeconds)` — per-tenant,
  shipped rc3, **deployed**. The escalation authority.
- ⚠ **SUPERSEDED** (see the AMENDED block at the top) — ~~`App\Models\IntegrationRun` — read
  directly for the full-roster board query. Sanctioned by the shortlist ("Consuming
  `IntegrationRunRecorder`/`IntegrationRun` is fine").~~ **The import is FORBIDDEN.** What
  shipped: `IntegrationRunRecorder::latestPerIdentity()`, the full-roster read seam.
- `App\Support\Integration\IntegrationRunStatus` — status enum.
- `App\Plugins\Contracts\ProvidesScheduledTasks` + `App\Plugins\Scheduling\PluginScheduledJob`
  — per-tenant scheduled fan-out.
- `App\Events\TaskRequested`, `App\Events\FeedEventRequested` — escalation and visibility.

**Explicitly NOT used:** `IntegrationRunRecorder::overdueAcrossTenants()`. It is rc4-only and
cross-tenant; a tenant-scoped plugin has no business calling it. Avoiding it is what lets the
escalation half ship against the deployed host.

## Why a per-tenant scheduled task

Three escalation transports were considered:

1. **Own artisan command + own cron** — rejected. Requires enumerating tenants; no sanctioned
   seam exposes that to an external plugin, and the cross-tenant read is rc4-only.
2. **React to core's sweep** — impossible. `SweepIntegrationHealth` is `Log::warning` only.
   No event, no hook, nothing to subscribe to.
3. **Declare `perTenant: true` in `scheduledTasks()`** — **chosen.** Core's
   `PluginScheduleDispatcher` dispatches one `PluginScheduledJob` per enabled tenant, and the
   base class re-establishes tenant context via `SystemContext::runAsTenant()` before calling
   `run()`. Inside that context the deployed `overdue()` works exactly as designed.

Option 3 is both the only viable path and the best one — no rc4 dependency on the escalation
half at all.

## Architecture

### Read model — `src/Support/IntegrationHealthReader.php`

⚠ **SUPERSEDED** (see the AMENDED block at the top) — ~~Runs its own
`DISTINCT ON (integration_type, target_ref)` query over `IntegrationRun`, ordered
`started_at DESC`, through the **tenant-scoped Eloquent builder**~~ — **the reader runs no
query of its own.** It calls `IntegrationRunRecorder::latestPerIdentity()`
(`src/Support/IntegrationHealthReader.php:44`), which applies that same `DISTINCT ON` shape
and the same fencing (`BelongsToTenant`'s `TenantScope`, plus Postgres RLS at runtime)
**inside core**, narrowing the same query as `overdue()`.

Still accurate: it returns the full roster, not just the broken rows, because `overdue()`
alone cannot render a board — it has no healthy rows and no "last succeeded 4 minutes ago".

One derived state per identity, evaluated in this precedence order:

| State | Rule |
|---|---|
| `Stuck` | `status = running` AND `started_at` older than `stuckAfterHours` |
| `Running` | `status = running`, started within the threshold — in flight, healthy |
| `NoCadence` | terminal run AND `expected_next_at IS NULL` — never armed, not monitored |
| `Overdue` | `expected_next_at < now − graceSeconds` |
| `Failing` | `status = failed`, next attempt not yet due |
| `Healthy` | terminal, succeeded, next run still in the future |

`Stuck` is **display-only**. A crashed job leaves `status = running` with a NULL
`expected_next_at` forever, invisible to `overdue()`; the board says so rather than showing a
permanently "running" row that implies health. It never feeds escalation — that would be a
competing detection path.

### Episode ledger — `vb_integration_health_escalations`

A tenant table, therefore **fail-closed FORCE-RLS** (guardrail 2): `ENABLE ROW LEVEL
SECURITY` + `tenant_isolation` policy carrying core's verbatim predicate (`app.bypass_rls`
escape, `app.tenant_type`/`app.tenant_id` match) + `FORCE ROW LEVEL SECURITY` +
`OWNER TO postgres` + the `pg_roles`-guarded `app_user` grant.

| Column | Notes |
|---|---|
| `id`, `tenant_type`, `tenant_id` | standard |
| `integration_type` | indexed |
| `target_ref` | **NOT NULL DEFAULT `''`** — see below |
| `episode_started_at` | the `expected_next_at` that was missed |
| `escalated_at` | when the task was requested |
| `resolved_at` | nullable; set when the integration reports again |

A **partial unique index** on `(tenant_type, tenant_id, integration_type, target_ref)
WHERE resolved_at IS NULL` enforces at most one open episode per integration. This is the
whole idempotency mechanism — it is why the sweep can run every 15 minutes and escalate once.

`target_ref` is stored as `''` rather than NULL when the run has no target because **Postgres
treats NULLs as distinct in a unique index**: a nullable `target_ref` would silently permit
unlimited duplicate open episodes for exactly the identities that have no target ref. The
reader maps NULL → `''` on the way in.

The generator emits the RLS block correctly (verified against the generated migration) but
does **not** emit `OWNER TO postgres`, the partial unique index, or the `DEFAULT ''`. Those
three are hand-added.

### Sweep job — `src/Jobs/SweepIntegrationHealthJob.php`

`perTenant: true`, cron `5,20,35,50 * * * *` — deliberately offset from core's `*/15` so the
plugin sweep and the core sweep do not contend for the same rows.

1. Call `overdue($graceSeconds)`.
2. Overdue identity with **no open episode** → insert one, fire `TaskRequested` +
   `FeedEventRequested` (went silent).
3. Open episode whose identity now has a **newer run** (`started_at > episode_started_at`)
   and is no longer overdue → set `resolved_at`, fire `FeedEventRequested` (recovered).
   No task on recovery.

**Re-fire policy (owner decision):** once per *silence episode*. A recovery closes the
episode; a subsequent re-break finds no open episode and opens a fresh one, earning a new
task. Recovery is judged on "a newer run exists AND it is no longer overdue" rather than
merely "absent from `overdue()`" — an identity can also leave the overdue set by having its
cadence disarmed (`expected_next_at` set to NULL), which is not a recovery and must not close
the episode.

Escalation is skipped entirely when `escalationEnabled` is false; the board still renders.

### HTTP — `src/Http/Controllers/BoardController.php`

- `GET /api/v1/vb-integration-health/board` — full roster.
- `GET /api/v1/vb-integration-health/summary` — counts for the widget.

Registered in `src/routes.php` under the `['web', 'session-api']` middleware group with
prefix `api/v1/vb-integration-health` (the scaffold's convention — there is no `/plugins/`
path segment).

Both gated on `vb-integration-health.board.read.rooftop`.

**Privacy (owner decision): mirror core's posture.** Core's sweep deliberately logs identity,
status and timestamps only — no `stats`, no `error_message` — and that omission is
test-enforced. The plugin responds identically. `error_message` is free-form provider text
that has never been audited for secrets, and `stats` is unbounded writer-controlled JSON.

Both columns are excluded **at the serializer**, not merely omitted from the view, and the
model's `$hidden` is populated to match — because controllers return models inside the
`ApiResponse` envelope, so any column not actively withheld ships in the response body.

### UI — `ui/`

A client-fetch React bundle built to `dist/entry.js` (**not** Inertia, per guardrail 3).

- Board page: rows grouped by friendly integration-type label, state badge, last run,
  next due, overdue-by duration.
- Dashboard widget: count of integrations needing attention.

**Row labels (owner decision).** `target_ref` is an opaque UUID in all three writers — an
OAuth connection id, a syndication destination id, a feed source id — and no sanctioned seam
resolves any of them to a human name. The board maps `integration_type` to a friendly label
via an in-plugin lookup table ("OAuth token refresh", "Inventory feed poll", "Context
syndication"), falls back to the raw type for unknown writers, and shows `target_ref`
truncated with click-to-copy for the full value. A tenant-scoped label-override table was
considered and rejected as scope: a second table, a CRUD surface, and manual upkeep for
something rc4 may make moot.

### Coverage honesty

Silence detection requires **at least one recorded run with an armed `expected_next_at`**. An
integration that has never run, or whose writer never declared a cadence, is invisible to core
and therefore to this plugin. The UI states this rather than implying full coverage:

- A persistent footer noting only integrations that have reported at least once with a
  declared schedule can appear.
- An empty state reading "no integrations have reported yet" — **not** "all healthy".
- `NoCadence` rendered as its own visible state, so an integration that reports but declares
  no schedule is distinguishable from a monitored one.

## Testing

Harness: `bash scripts/test-in-app.sh` against a throwaway `vctrbase-php` worktree pinned to
core ⚠ **SUPERSEDED** ~~`f7ad1f7`~~ → **`63ace1b`** (see the AMENDED block at the top:
`f7ad1f7` predates `latestPerIdentity()`, so the suite cannot run against it)
(`git worktree add --detach`, gitignored `vendor/` + `.env` copied from the
main checkout). Plugin migrations are pre-migrated **COMMITTED** inside the script — **no
`beforeEach` migration hook**, which deadlocks jobs running on the `app_user` RLS connection
against the owner-connection test transaction (gbp lesson).

Pest:

- State derivation — one case per state, including the `Stuck` and `NoCadence` edges.
- Reader/`overdue()` agreement — the reader's `Overdue` set equals `overdue()`'s.
- Episode opens exactly once across repeated sweep ticks.
- Recovery closes the episode and emits a feed event but **no** task.
- Cadence-disarmed (not recovered) does **not** close an open episode.
- Re-break after recovery opens a fresh episode and fires a second task.
- Serializer withholds `error_message` and `stats`.
- Ledger RLS verified via `pg_class.relrowsecurity` + `relforcerowsecurity` + the policy's
  actual PREDICATE, and the partial unique index rejects a second open episode.
  (Strengthened 2026-08-17: the test asserted only that the policy NAME existed, which a
  rewrite to `USING (true)` would have left green. It now reads `pg_policies.qual` and
  `with_check` back from the catalog and asserts both name `app.bypass_rls`,
  `app.tenant_type` and `app.tenant_id`. `tools/plugin-lint.php` is no backstop here — it is
  a substring check over the migration's SOURCE TEXT and never sees what Postgres installed.)
- `SignedInstallBootTest` + `SigningByteCompatTest` (generator-supplied, must stay green).

Vitest for the board and widget components. Full gate = Pest + vitest + `npm run build`,
run as a **whole suite**, never per-file.

**Known harness caveat (guardrail 5a):** core's "RLS isolation" tests run on a SUPERUSER test
connection, where Postgres RLS is bypassed and the Eloquent `TenantScope` is the only fence.
A green isolation test therefore proves the scope, **not** live RLS. True RLS is verified
separately via the `pg_class` assertions above and `php artisan rls:coverage`.

## Out of scope

- Cross-tenant / platform-admin view — needs the rc4-only `overdueAcrossTenants()`.
- Label-override table for `target_ref`.
- Muting, snoozing, or per-integration alert routing.
- Any vctrbase-php core edit. If one proves necessary (e.g. a richer read projection), it
  **halts** and goes to the owner as its own gated round — never bundled here.

## Guardrails binding this build

1. **Core firewall** — `git -C vctrbase-php status --porcelain` proven EMPTY after every task.
2. **FORCE-RLS** on the ledger table, fail-closed, per the template above.
3. **Repo structure** — own repo, `src/ ui/ database/ tests/ dist/`, `manifest.json` with
   `distribution`, own `.github/workflows/release.yml`, signing key `angusfox-ed25519-2026`
   (pubkey `Jf8T1JxrKQMZDJhVa5IsbY8GHFPUEHkEdUxaOE6ildw=`). `dist/` is gitignored and built by
   release CI — never committed from a local build.
4. **Models** — Opus implementer, Opus reviewer. Never Sonnet. (Owner amended this on
   2026-08-17; the originating brief had specified a fable 5 implementer.)
5. **HALT AT READY-TO-RELEASE** — no merge, push, tag, publish, or marketplace submission
   without explicit owner approval.
