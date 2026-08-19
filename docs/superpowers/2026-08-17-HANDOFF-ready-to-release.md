# vb-integration-health — READY TO RELEASE (halted for owner decision)

**Date:** 2026-08-17
**Branch:** `feat/integration-health-board` — local only, 21 commits, HEAD `e7aa587`
**Status:** Complete and reviewed. **Nothing pushed, tagged, merged, published, or submitted.**

---

## What was built

The dealer-facing **surface** over integration-health detection that vctrbase-php core already
ships. Core detects overdue integrations and writes a log line; this plugin adds the board, the
escalation, and the packaging. It does **not** reimplement detection —
`IntegrationRunRecorder::overdue()` remains the sole escalation authority, and a test pins the
plugin's own read model to agree with it.

| Piece | Where |
|---|---|
| Six-state health derivation (`Healthy`/`Running`/`Failing`/`Overdue`/`Stuck`/`NoCadence`) | `src/Support/HealthState.php`, `IntegrationHealthReader.php` |
| Row DTO — the serialization boundary, structurally has no `error_message`/`stats` field | `src/Support/IntegrationHealthRow.php` |
| Episode ledger — once-per-silence-episode, arbitrated by a partial unique index | `src/Support/EscalationLedger.php` + migration |
| Per-tenant sweep — `TaskRequested` on newly-silent, `FeedEventRequested` on silent + recovered | `src/Jobs/SweepIntegrationHealthJob.php` |
| `GET /board`, `GET /summary`, dashboard widget | `src/Http/Controllers/BoardController.php`, `src/routes.php`, provider |
| Client-fetch React bundle (never imports React; host injects it) | `ui/entry.tsx`, `ui/labels.ts` |

## Gate results — re-run independently at HEAD `e7aa587`

| Gate | Result |
|---|---|
| `bash scripts/test-in-app.sh` (whole suite) | **61 passed, 172 assertions** — incl. `SignedInstallBootTest` + `SigningByteCompatTest` |
| `npm run test` | **16 passed**, 2 files |
| `npm run build` | `dist/entry.js` **77.53 kB** (gzip 24.71) |
| `npm run typecheck` (added this round) | clean |
| `php tools/plugin-lint.php` | **clean — NO allowlist** |
| Live RLS via `pg_class` | `relrowsecurity=t`, `relforcerowsecurity=t`, `owner=postgres` |

The `pg_class` check is separate on purpose: core's RLS isolation tests run on a SUPERUSER
connection where Postgres RLS is bypassed, so a green isolation test proves the Eloquent
`TenantScope`, **not** live RLS.

## Core firewall proof

`git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain` → **empty**, verified after
every task.

Stronger claim, because a clean tree is necessary but not sufficient when sessions share the
repo: **we authored zero commits in core.** Core's tip is `a93cac8`, and every commit in this
window belongs either to an unrelated concurrent session (a docs-only commit that moved master
off the pin mid-build) or to the `latestPerIdentity()` seam round, which ran as its **own
owner-gated round in a separate worktree** — precisely so this proof stayed meaningful.

## Halt state

`git tag` → 0. `git remote -v` → 0 (the repo has no remotes at all). Working tree clean.
`dist/` is gitignored; `build-zip.sh` was never run.

---

## THE DEPLOY GATE — read this before filing a bug

**There are TWO independent gates, and they clear at different core versions.**

**Gate 1 — writers.** Three writers record integration runs. On deployed **rc3** only
`oauth_token_refresh` is armed; `context_syndication` (context-hub) and `inventory_feed_poll`
(inventory-hub) landed post-rc3. Clearing this gate makes the board *populated*.

**Gate 2 — the read seam.** The board reads through
`IntegrationRunRecorder::latestPerIdentity()`, merged to core master at **`63ace1b`** but
carried by **no tag at all**. Clearing this gate makes the board *function*.

**rc4 alone does NOT clear gate 2.** The intuitive assumption — "ship rc4 and we're done" — is
wrong: rc4 carries the two writers, but the seam post-dates it. Until a core build past rc4
deploys, the board and the widget cannot render.

**Escalation is unaffected by either gate.** It rides `overdue()`, which is per-tenant and
already live on rc3. A dealer on today's production would get silence-detection tasks for OAuth
refresh failures with no working board.

So the release decision here is really a decision about **core's deploy schedule**.

## Coverage limitation — and a correction to an earlier statement

Silence detection needs at least one recorded run. An integration that has **never run** is
invisible to core and therefore to this board. The UI states this rather than implying full
coverage: the empty state reads "No integrations have reported yet", **not** "all healthy".

**Correction:** an earlier draft of this handoff said an integration whose writer never declared
a cadence is also invisible. That is wrong. `latestPerIdentity()` applies no cadence filter, so
cadence-less identities **do** appear on the board, as `no_cadence` ("No schedule declared").
Only `overdue()` filters on cadence. Never-ran is the only true blind spot.

A related thinness on rc3: a non-expiring OAuth token arms no cadence, so it shows as
`no_cadence` rather than contributing a monitored row.

---

## Deferred items (reviewed, accepted, NOT blocking)

| Item | Why accepted |
|---|---|
| `CORE_PIN` is env-overridable | **Owner decision.** It is what made the seam round verifiable pre-merge. The pin is *enforced* every run and the resolved SHA is echoed. |
| `identityKey()` can throw `JsonException` | Unreachable — both columns are Postgres text. |
| 23505 narrowing matches the composed exception message | Already pinned by a test asserting both the SQLSTATE and the index name. |
| `600`/`6` settings defaults literal in four places | Cross-referencing comments in place; extract on a fourth *runtime* consumer. |
| No widget-403 test | A wrong permission string would already fail the positive 200 test. |
| `greaterThan` vs `>=` on the newer-run check | Reviewed twice, correct as strict. |
| `data: null` → empty-board copy | Unreachable; `ApiResponse::success()` always carries an array here. |
| Unread payload fields (`needsAttention`, `lastStatus`, `finishedAt`) | Deliberate stable API. |

## Known issues worth the owner's eye

1. **`ui/plugin-ui/client.ts` is vendored and had a latent type error** (`as Error` on an
   already-narrowed value), surfaced once the typecheck gate existed. Fixed locally with the
   compiler's prescribed form; assertions erase at compile time so emitted JS is unchanged.
   **The same error likely exists upstream** — candidate for a future core round.
2. **`tools/plugin-lint.php` is new in the generator.** vb-hrizn and vb-pulse do not ship it,
   so their existing `use App\Models\PluginNamespace` / `WebhookEndpoint` imports are now
   retroactively out of policy. **Separate sweep decision — deliberately not touched here.**
3. **Generator defect, fixed locally only:** `manifest.json`/`plugin.spec.json` emitted
   select-field `options` as bare strings, but core's `ManifestValidator` requires
   `{value,label}` objects — install failed outright. Still wrong upstream in
   `vb-plugin-generator`.
4. **One test binds a forwarding decorator over the `final` `IntegrationRunRecorder`** to
   advance a frozen clock inside `overdue()` — the only deterministic way to open the
   sub-millisecond two-clock window. Test-only, documented at the call site, flagged as a
   judgement call.
5. **`latestPerIdentity()` is unbounded** — no limit or pagination. A tenant with very many
   distinct `target_ref` values pulls every identity each tick. Out of scope; core's seam.

---

## Exact release steps (DO NOT RUN without owner approval)

1. **Wait for the deploy gate.** Confirm a core build carrying `63ace1b` is deployed. Until
   then the board cannot render and releasing ships a dead surface.
2. Re-run the full gate at whatever core commit is being deployed:
   `CORE_PIN=<deployed-sha> bash scripts/test-in-app.sh && npm run test && npm run build && npm run typecheck && php tools/plugin-lint.php`
   If it is green, update the committed `CORE_PIN` default to that SHA.
3. Merge `feat/integration-health-board` into the default branch.
4. Create the GitHub repo (`gh repo create VCTRSio/vb-integration-health --public` — always
   public regardless of plugin `visibility`, since a marketplace release asset must be publicly
   downloadable) and push. **conventions.md singles out this first push as never-skippable
   owner confirmation.**
5. Tag `v0.1.0`. Release CI signs with `vctrs-ed25519-2026` and produces the digest —
   **the publish digest and signature must come from release CI, never a local build.**
6. Submit to marketplace-repository via `vb-plugin-publish`.

---

## Process record

Seven planned tasks, each: fresh Opus implementer → Opus reviewer (spec + quality) → fix round
where needed → re-review. Then a whole-branch Opus review, which returned **NEEDS FIXES FIRST**
on three items (a design record contradicting the shipped code; the RLS *predicate* untested,
only its name; the `Failing` recovery arm uncovered) plus a triage of every carried Minor. One
fix wave addressed all of them; the gate above is post-fix.

Ledger: `.superpowers/sdd/progress.md`. Task briefs and reports: `.superpowers/sdd/task-*.md`
(gitignored — on disk only).

**Four defects in my own plan were caught by implementers during execution**, each of which
would have failed at runtime rather than review: `apiGet()` arguments reversed; JSX that would
have bundled React and broken the never-imports-React contract; a `try/catch` that poisoned the
caller's transaction; and a re-break fixture whose 5-minute value sat inside the 600s grace
window, making the test unpassable.

---

## AMENDMENT — 2026-08-19 (post-review, owner-directed)

Two changes were made to this reviewed branch after the final review, on owner
instruction, in commit `ad3a325`. The full gate was re-run afterwards and is green.

**1. Publisher identity → VCTRS.** `author` is now `"VCTRS"` and the signing key is
`vctrs-ed25519-2026` (pubkey `xwrZM4oG+MTlm5a2CVi3DEkE3zl1ctsHGA9j5kDuluw=`) across
`manifest.json`, `plugin.spec.json`, `marketplace/manifest.json`,
`.github/workflows/release.yml` and `scripts/test-in-app.sh`. That key was **already**
present in `marketplace-repository/trusted-keys.json` as publisher "VCTRS" and the local
`vctrs.pubkey.b64` matches it byte for byte, so **no keyring change is required**.
sign→verify was round-tripped against the local private key before the swap (rc=0), and
verified to reject a foreign pubkey (rc=1).

Any earlier reference in this document to Angus Fox or `angusfox-ed25519-2026` has been
corrected. The release step that read a key file named
`angusfox-ed25519-2026.privkey.b64` was **broken** — no such file exists; the real file
is `vctrs.privkey.b64`. That command would have failed as written.

**2. FORCE-RLS recipe standardized across all three sibling plugins.** All tenant
migrations in vb-departure-debrief, vb-compliance-export and vb-integration-health now
carry the identical six elements: `ENABLE` + `FORCE ROW LEVEL SECURITY` + a
`tenant_isolation` policy with explicit `USING` **and** `WITH CHECK` + a
`pg_has_role`-guarded `OWNER TO postgres` + the `app_user` grant, with RLS applied
**before** ownership so a failed owner step degrades to "isolated but not postgres-owned"
rather than fail-open.

Before this pass the three repos each implemented the guardrail differently — one omitted
`OWNER TO postgres` entirely, one left `WITH CHECK` implicit (Postgres defaults it to
the `USING` predicate, so this was never a hole), and one used a **bare**
`ALTER TABLE … OWNER TO postgres` that raises `must be able to SET ROLE "postgres"`
(SQLSTATE 42501) and aborts the whole install on a managed host (RDS, Cloud SQL) where the
migrating role is not a member of `postgres`. None of the three individual reviews could
see this, because each only looked at its own repo.

**Gate re-run after both changes** — `bash scripts/test-in-app.sh`: **61 passed (172 assertions)**;
`npm run test`: **16 passed**; `npm run build`: clean; `php tools/plugin-lint.php`: clean.
Core firewall re-verified EMPTY (`vctrbase-php` and `vctrbase-toolbox` both untouched).
