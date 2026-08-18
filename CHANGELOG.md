# Changelog

All notable changes to `vb-integration-health` are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/), and the project adheres to
[Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-08-17

First release. The dealer-facing surface over the integration-health detection that
VCTRbase core already ships — core detects, this plugin shows and escalates.
`IntegrationRunRecorder::overdue()` remains the sole escalation authority.

### Added

- **Health board** over core's integration runs. Reads the full per-identity roster
  through core's `IntegrationRunRecorder::latestPerIdentity()` seam — every identity that
  has recorded a run, not just the broken ones — at
  `GET /api/v1/vb-integration-health/board`, plus `GET /summary` for the count needing
  attention. Both return the canonical `{traceId, data, status}` envelope and are gated on
  `vb-integration-health.board.read.rooftop`.
- **Six derived health states** — `healthy`, `running`, `failing`, `overdue`, `stuck`,
  `no_cadence` — computed per identity from its latest run. Only `overdue` and `stuck`
  count as needing attention; `failing` does not, because a retry is already scheduled.
  **`stuck` is display-only and never escalates**: it exists so a crashed job that left a
  permanently-`running` row is visible rather than reading as healthy, but escalation is
  driven purely by core's `overdue()`.
- **Per-tenant silence sweep** (`5,20,35,50 * * * *`, offset from core's own sweep) that
  escalates **once per silence episode**, not once per tick. A recovered-then-re-broken
  integration earns a new task. Closing an episode requires a strictly newer run that
  reached a terminal state *and* armed a cadence — a merely disarmed cadence is not
  recovery, and neither is an in-flight or still-overdue run.
- **Escalation as a task plus a feed event**: `TaskRequested` (carrying the configured
  `escalationPriority` and `escalationDepartment`, no assignee) and `FeedEventRequested`
  (`integration.silent` at `high`, `integration.recovered` at `normal`). Payloads carry
  identity and timing only — `error_message` and `stats` are structurally absent,
  mirroring core's sweep.
- **FORCE-RLS episode ledger** (`vb_integration_health_escalations`): fail-closed Postgres
  row-level security — `ENABLE` + a `tenant_isolation` policy + `FORCE`, owned by
  `postgres` — asserted unconditionally and idempotently in the migration, because core's
  `enforce_real_rls` sweep never travels with an extracted plugin. Once-per-episode is
  arbitrated by a partial unique index over the open rows
  (`… WHERE resolved_at IS NULL`), so concurrent sweeps cannot double-escalate.
- **Dashboard widget** (`vb-integration-health.needsAttention`), nav entry, and admin
  settings: `graceSeconds` (600), `stuckAfterHours` (6), `escalationEnabled` (true),
  `escalationDepartment` (null), `escalationPriority` (normal).
- **Coverage is stated, not implied.** The board reports `requiresRecordedRun` and the UI
  renders "No integrations have reported yet" rather than "all healthy": an integration
  that has never run, or whose writer declared no cadence, is invisible to core and
  therefore to this board.

### Known deployment gate

Not yet functional on the live host, for two independent reasons.

1. The board's read seam, `IntegrationRunRecorder::latestPerIdentity()`, is merged to core
   at `63ace1b` but carried by no tag — it is post-`v1.0.0-rc.4`, and `v1.0.0-rc.3` is
   deployed. Deploying rc4 does **not** clear this; the board needs a build past rc4.
2. Only the `oauth_token_refresh` writer is armed on rc3. The `context_syndication`
   (`plugins/context-hub`) and `inventory_feed_poll` (`plugins/inventory-hub`) writers
   first appear in rc4.

**A near-empty board on the current host is expected behaviour, not a bug.** Escalation is
unaffected by the seam — it uses `overdue()`, which is already live on rc3 — but it can
still only escalate what has actually reported.
