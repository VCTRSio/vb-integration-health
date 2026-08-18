# `vb-integration-health` — Integration Health

Shows whether your vendor data feeds are still running. Every integration that has
reported at least one run gets a row: when it last ran, whether it succeeded, and when
it is next due. A feed that goes quiet past its schedule is flagged on the board and
raises a task, so silent breakage surfaces here instead of in a support ticket weeks
later.

## Core owns detection. This plugin is the surface.

VCTRbase core already detects silent integrations. `App\Support\Integration\IntegrationRunRecorder`
records runs (`start()` / `succeed()` / `fail()`), and `overdue()` answers "which of this
tenant's integrations are past their declared cadence?". Core's `integrations:health-sweep`
command consumes that and writes a log line.

This plugin does **not** reimplement any of that. It adds the three things core does not
ship:

- a **board** — the full per-identity roster, read through core's `latestPerIdentity()`
  seam, with a health state derived per row;
- an **escalation** — a per-tenant sweep that turns core's `overdue()` answer into a task
  and a feed event, exactly once per silence episode;
- the **packaging** — nav entry, dashboard widget, permissions, settings.

`IntegrationRunRecorder::overdue()` remains the **sole escalation authority**. The health
states below are derived for display only; none of them can cause or suppress an
escalation. See `src/Support/IntegrationHealthReader.php` — a test pins this plugin's
`Overdue` set to core's `overdue()` so the two cannot silently diverge.

## The six health states

Derived in `src/Support/HealthState.php` and `IntegrationHealthReader::deriveState()` from
each identity's **latest** run. Precedence is top-to-bottom — the first match wins.

| State | Meaning | Needs attention? |
| --- | --- | --- |
| `stuck` | A run is still `running` and started more than `stuckAfterHours` ago. A crashed job leaves a row like this forever, and it arms no cadence, so core's `overdue()` never sees it. | Yes (display only) |
| `running` | A run is in flight and started recently. Normal. | No |
| `no_cadence` | The run reached a terminal state but declared no `expected_next_at`. It reported, but nothing is watching it — checked *before* `failing`, so a failed run that armed no cadence reads as unmonitored rather than as will-retry. | No |
| `overdue` | Terminal, and `expected_next_at` is further in the past than `graceSeconds`. Checked *before* `failing`: failed-and-overdue is the more urgent fact. | Yes |
| `failing` | The last attempt failed, but the next attempt is still in the future. Deliberately not "needs attention" — a retry is already scheduled, and counting it would make the widget cry wolf on every transient provider error. | No |
| `healthy` | Succeeded, next run in the future. | No |

**`stuck` is display-only and never escalates.** It is counted on the "needs attention"
widget and shown on the board, but the sweep only ever escalates what core's `overdue()`
returns, and a stuck run has no armed cadence to be past. That asymmetry is intentional,
not an oversight — it is what keeps core the single detection authority. A stuck run is
something an operator must go look at; it is not something this plugin will open a task
for.

## Escalation: once per silence episode

The `SweepIntegrationHealthJob` runs per tenant at `5,20,35,50 * * * *` (offset from
core's own sweep so the two do not contend). Each tick:

1. **Close recovered episodes.** An open episode closes only when the identity has a
   **strictly newer run** whose state is `healthy` or `failing` — i.e. a run that reached a
   terminal state *and* armed a cadence. This is an allowlist, on purpose:
   - a **disarmed cadence is not recovery** (the identity leaves `overdue()` because
     nothing will retry it — the opposite of recovery);
   - an **in-flight run is not recovery** (`running` / `stuck` — nothing has reported yet);
   - a newer run that is *itself* already overdue is one continuous outage, not a recovery
     followed by a re-break.

   Recovery is announced even when escalation is switched off, so an episode opened while
   it was on cannot strand an identity permanently.

2. **Open new episodes** for everything in `IntegrationRunRecorder::overdue($graceSeconds)`,
   emitting an `App\Events\TaskRequested` and an `App\Events\FeedEventRequested`.

Exactly-once is arbitrated by the **database**, not by a read-then-write check: a partial
unique index over the ledger's open rows,
`(tenant_type, tenant_id, integration_type, target_ref) WHERE resolved_at IS NULL`. Two
sweeps racing on the same tenant cannot both open an episode.

A **recovered-then-re-broken integration earns a new task.** A re-break is a new episode.

The escalation payload carries **identity and timing only**. `error_message` and `stats`
are structurally absent — `IntegrationHealthRow` has no field for either — mirroring
core's sweep, which withholds both deliberately. `error_message` is unaudited free-form
provider text.

Tasks are emitted with the configured `priority` and `department` and no assignee;
resolving a department to a person is the tasks plugin's job, and no sanctioned seam
exposes it here.

## Coverage limitation

**The board can only show integrations that have recorded at least one run.** There is no
registry of "integrations that ought to exist" — the roster *is* the set of
`(integration_type, target_ref)` pairs that have written an `IntegrationRun`. So:

- an integration that has **never run** is invisible to core and therefore to this board;
- an integration whose writer **never declared a cadence** appears, but as `no_cadence`,
  and is invisible to silence detection: `overdue()` excludes rows with a NULL
  `expected_next_at`, so it can never escalate.

An empty board therefore means "nothing has reported yet", **not** "everything is
healthy". The UI says exactly that, and `/board` returns a `coverage` block
(`monitoredCount`, `requiresRecordedRun`) so the limitation is stated rather than implied.

## Deploy caveat — read this before filing a bug

**On the currently deployed host (rc3), this board will be near-empty, and until the core
seam ships it will not load at all. Both are expected right now.**

Two separate gates:

1. **The read seam is not deployed — and rc4 does not fix this.** The board reads through
   `IntegrationRunRecorder::latestPerIdentity()`, merged to core at commit `63ace1b` but
   carried by **no tag at all** — it is post-`v1.0.0-rc.4`, and `v1.0.0-rc.3` is what is
   live. Until the owner deploys a core build containing `63ace1b`, the board and the
   widget cannot function. The test harness pins core to `63ace1b` (`CORE_PIN` in
   `scripts/test-in-app.sh`) so the integration is verified locally; shipping it still
   waits on that deploy.

2. **Only one writer is armed on rc3.** Three writers record integration runs:

   | Writer | `integration_type` | Where it lives | First tag |
   | --- | --- | --- | --- |
   | Core OAuth refresh | `oauth_token_refresh` | `App\Support\OAuth\OAuthConnectionManager::refresh()` | rc3 (live) |
   | context-hub syndication | `context_syndication` | `plugins/context-hub` `RunSyndicationJob` — **opt-in per destination** (`expectedIntervalHours` in the destination config) | rc4 (not live) |
   | inventory-hub feed poll | `inventory_feed_poll` | `plugins/inventory-hub` `FeedPollJob` — always-on | rc4 (not live) |

   So on rc3 the only rows that can exist are OAuth refreshes, and even those arm a cadence
   only when the connection has a `token_expires_at` — a non-expiring token calls
   `succeed()` with a null cadence, leaves `expected_next_at` NULL, and reads as
   `no_cadence`.

Deploying **rc4** arms the other two writers, so the board would have something to show —
but rc4 still lacks the seam, so the board still cannot render. Both gates must clear, and
the seam gate needs a build **past** rc4.

**Escalation is unaffected by gate 1.** The sweep escalates through `overdue()`, which is
per-tenant and already live on rc3. It is still bounded by gate 2 — it can only escalate
what has actually reported.

## Settings

Admin settings, gated on `vb-integration-health.escalations.manage.rooftop`:

| Key | Type | Default | What it does |
| --- | --- | --- | --- |
| `graceSeconds` | number (0–86400) | `600` | How far past `expected_next_at` a run must be before it counts as overdue. Passed straight to core's `overdue($graceSeconds)`, so the board and the escalation use the same threshold. |
| `stuckAfterHours` | number (1–168) | `6` | How long an in-flight run may stay `running` before the board calls it `stuck`. Display only. |
| `escalationEnabled` | boolean | `true` | Whether a silent integration raises a task. When off, new episodes are not opened — but already-open episodes are still closed and their recovery announced. |
| `escalationDepartment` | string | `null` | Department carried onto the requested task. Null means "no department"; it is never coerced to an empty string. |
| `escalationPriority` | select (`low` / `normal` / `high`) | `normal` | Priority carried onto the requested task. The feed event's own priority is fixed: `high` on silence, `normal` on recovery. |

## Permissions

| Key | Grants |
| --- | --- |
| `vb-integration-health.board.read.rooftop` | Read `/api/v1/vb-integration-health/board` and `/summary`, see the nav page and the dashboard widget. Granted to agency/group/rooftop owners and admins, department managers, and read-only auditors. |
| `vb-integration-health.escalations.manage.rooftop` | Change the admin settings above. Granted to agency/group/rooftop owners and admins. |

Every route carries a `can:` gate; a test sweeps the route table and fails the suite if one
is added without one.

## Architecture

- **PHP** — `src/VbIntegrationHealthServiceProvider.php` implements `App\Plugins\Contracts\PluginModule`
  and `ProvidesScheduledTasks`. Routes in `src/routes.php`, models in `src/Models/`,
  namespace `Vctrs\Plugins\VbIntegrationHealth`.
- **UI** — `ui/entry.tsx` builds to a single ESM bundle at `dist/entry.js`. React comes
  from the host at mount; it is never bundled.
- **Migrations** — `database/migrations/`, tables prefixed `vb_integration_health_`. Every
  tenant table (one with a `tenant_id` column) carries fail-closed Postgres RLS —
  `ENABLE` + a `tenant_isolation` policy + `FORCE`, owned by `postgres` — applied in
  `up()`. Do not drop that block; `tools/plugin-lint.php` and CI reject a tenant migration
  without it.
- **Trust** — ships a `provider`, so the artifact must be signed by a trusted marketplace
  key to install.

## Development

```bash
npm install
bash scripts/test-in-app.sh   # full Pest suite in a throwaway app worktree (pinned core)
npm run test                  # Vitest — labels + the ESM mount contract
npm run build                 # -> dist/entry.js
php tools/plugin-lint.php     # tenant-RLS + cross-plugin import boundary (fail-closed)
bash scripts/build-zip.sh     # deterministic shippable ZIP
```

Run the Pest suite **whole**, never per-file — the route-gate sweep and the
core-`overdue()` agreement test only mean something across the full suite.

`tools/plugin-lint.php` is dependency-free and also runs in CI. It fails the build if a
tenant migration is missing its RLS block, or if `src/` imports another plugin's internals
(only published `*Directory` seams are allowed) or a core `App\Models\*`.

### Verifying RLS for real

The app's isolation tests run on a **superuser** connection, where Postgres RLS is
bypassed. A green isolation test therefore proves the Eloquent `TenantScope`, **not** live
RLS. Confirm the policy independently against the database:

```bash
cd ../../vctrbase-php && docker compose exec -T postgres \
  psql -U postgres -d vctrs_test_vb_integration_health -c \
  "SELECT relname, relrowsecurity, relforcerowsecurity, pg_get_userbyid(relowner) AS owner
     FROM pg_class WHERE relname = 'vb_integration_health_escalations';"
```

Expect one row with `relrowsecurity = t`, `relforcerowsecurity = t`, `owner = postgres`.

## Publishing

Tag `v<version>` to build, sign, and release. Copy the `artifact` block that CI prints
to the job summary into `marketplace-repository/plugins/vb-integration-health/manifest.json`.

**Use CI's digest and signature, never a local build's.** Local ZIP bytes differ from
CI ZIP bytes, so locally computed values fail verification on every install.

## License

AGPL-3.0-or-later with the VCTRbase plugin exception. See [LICENSE](LICENSE).
