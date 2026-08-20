> **ARCHIVED SDD LEDGER — vb-integration-health.**
>
> Preserved verbatim from `.superpowers/sdd/progress.md` on 2026-08-20. That directory is
> **gitignored**, so this record did not travel with any commit, clone or fresh checkout — it
> existed only on one workstation and would have been lost silently.
>
> Kept because it is the verification provenance for shipped software: the per-task reviewer
> verdicts, the defects found and fixed during the build, and the gate numbers behind each
> release. The README and CHANGELOG carry the behaviour contract; this is the working record
> behind it.
>
> History, not live guidance. Where this and the code disagree, the code is right.

---

# vb-integration-health — SDD progress ledger

Plan: `docs/superpowers/plans/2026-08-17-vb-integration-health.md`
Branch: `feat/integration-health-board`
Base before Task 1: `3706bc0`
Models: Opus implementer, Opus reviewer (owner-specified 2026-08-17).

## Task status

- Task 1: complete (commits 3706bc0..f8be6d6, review clean after one fix round)
- Task 2: complete. UNBLOCKED 2026-08-17: core seam merged at `63ace1b`; reader reworked onto
  `latestPerIdentity()` (ece0bda), harness re-pinned, lint clean with NO allowlist, and
  `IntegrationHealthReaderTest` passed UNMODIFIED — the proof the rework preserved behavior.
  T2-a resolved in e1ddc02.
- Task 3: complete (commits e1ddc02..767194a, approved after one fix round)
- Task 4: complete (commits 767194a..42654de, approved after one fix round)
- Task 5: complete (commit 45d3bb9, approved first pass, 0 Critical/Important)
- Task 6: complete (commit be3b5f0, approved first pass, 0 Critical/Important)
- Task 7: complete (commit 8ef4135)
- WHOLE-BRANCH REVIEW: NEEDS FIXES FIRST -> one fix wave (6a341fa..e7aa587) -> all cleared
- STATUS: READY TO RELEASE, halted for owner decision. See
  docs/superpowers/2026-08-17-HANDOFF-ready-to-release.md

## Environment facts worth keeping

- Core repo master moved off the pin during Task 1 (`f7ad1f7` → `144ec92`) via an
  UNRELATED concurrent session (docs-only commit, `docs/superpowers/specs/2026-08-17-desktop-agent-client-design.md`).
  Our firewall is intact — we authored nothing in core. The harness pins the test
  worktree to `f7ad1f7` and now ENFORCES it every run, so tests are unaffected.
- Firewall check is necessary-but-not-sufficient as `status --porcelain`: another
  session can commit to core. Verify we authored nothing, not merely that the tree is clean.
- `pluginInstallSignedAndBoot()` in `tests/bootstrap.php` now ENABLES the plugin and
  hard-fails if it cannot. A later test needing disabled-state behavior must disable explicitly.

## Owner decisions during execution

- Task 1 plan-mandated Minors: owner chose "fix both, deviate from plan" — global
  `const LEDGER` replaced with a guarded helper; `applyRls()` → `applyRlsAndInvariants()`.

## Minor findings carried to final review

- T1-a `scripts/test-in-app.sh:272` — re-point swallows git stderr (`2>&1`), so a failed
  re-point prints a generic FATAL and hides the real cause.
- T1-b `scripts/test-in-app.sh:228` — `CORE_PIN` is env-overridable, which can defeat the
  "do not test against any other core commit" constraint. **Reviewer flagged explicitly for
  the OWNER to decide**: hardcode vs keep the override (override is convenient for bumping
  the pin; resolved sha is echoed every run).
- T1-c `scripts/test-in-app.sh:271` — redundant `rm -rf "$DEST"`, duplicated a few lines later.
- T1-d migration `:121-125` — docblock claims "self-sufficient on ANY substrate", but
  `CREATE UNIQUE INDEX IF NOT EXISTS` aborts on a pre-fix host holding duplicate open
  episodes, and matches on index NAME only.
- T1-e migration `:88` — policy omits explicit `WITH CHECK`; behaviorally identical via
  Postgres' USING fallback, but core spells both out.
- T1-f `tests/LedgerSchemaTest.php:488-497` — policy test asserts only the policy NAME, not
  that the predicate matches core's verbatim text.

## Task 3 minors carried to final review

- T3-a `EscalationLedger::resolveEpisode()` docblock claims race protection the code lacks —
  the guard reads the IN-MEMORY model, so two sweeps with separate instances both write.
  Impact confined to audit accuracy (`resolved_at` drifts later); cannot block re-escalation.
- T3-b `tests/EscalationLedgerTest.php` wire-format assertion uses a value with no escapable
  characters, so adding JSON_UNESCAPED_SLASHES later would silently change every persisted
  sourceId without failing a test.
- T3-c `identityKey()` can throw JsonException (JSON_THROW_ON_ERROR); unreachable in practice
  since both columns are Postgres text, but the trade is undocumented.
- T3-d the 23505 narrowing matches the composed exception message (which includes SQL +
  bindings) rather than `errorInfo[2]`.
- T3-e stale `|` join remains in the plan's Task 3 CODE SKETCHES (line ~852). Verified
  harmless: Task 4's sketches call identityKey() rather than hand-rolling the join.

## Task 4 minors carried to final review

- T4-a the `Failing` arm of the recovery allowlist has ZERO coverage — no test seeds a Failed
  run with a FUTURE expected_next_at while an episode is open. Deleting that arm fails no test,
  yet it encodes the debatable judgement (does a failing-but-reporting integration end a
  SILENCE episode? decided: yes). Most likely half to be silently "corrected" by someone with
  a different view. Worth a test.
- T4-b the disarm test is the only case running WITHOUT Event::fake, so it dispatches real
  events into whatever listeners are registered. Correct today (asserts only episode counts);
  inconsistent with every sibling case.
- T4-c `greaterThan` vs `greaterThanOrEqualTo` on the newer-run check remains untested;
  reviewed twice and judged correct as strict. Noted, not open.

## Task 5 minors carried to final review

- T5-a `tests/BoardEndpointTest.php` coverage case lacks `assertOk()`; a non-200 fails as an
  obscure "array offset on null" instead of a status assertion.
- T5-b the gate sweep filters on URI prefix, so a future plugin route under a different prefix
  escapes it entirely. Matching the route NAME prefix (`vb-integration-health.`) closes it.
- T5-c no test asserts the WIDGET refuses a caller lacking board.read.rooftop (403 case covers
  /board and /summary only).
- T5-d the 600/6 settings defaults are now literal in three places (controller, provider,
  manifest), mitigated by cross-referencing comments. Extract on the third consumer.
- T5-e provider resolves `Support\...` by relative namespace while importing everything else
  at the top — plan artifact, stylistic only.

## Task 6 minors carried to final review

- T6-a `ui/entry.tsx` `data?.rows ?? []` maps a success envelope carrying `data: null` to the
  reassuring empty-board copy rather than the error banner — the one path where a server fault
  reads as "nothing has reported yet".
- T6-b clipboard `writeText` has no `.catch()`; a denied permission is an unhandled rejection.
- T6-c PLAN-MANDATED: `formatOverdue(30)` returns `'0m'` for a genuinely overdue row — the
  exact ambiguity the brief tried to avoid. Distinct from the null case. Worth "<1m".
- T6-d `IS_REACT_ACT_ENVIRONMENT` set at module scope; harmless under vitest's default per-file
  isolation, would leak if isolation is ever disabled.
- T6-e no coverage for the loading state, the unknown-state label fallback, or the clipboard
  click handler.
- T6-f `package.json` has NO tsc gate (build and test both transpile without typechecking), so
  the `BoardRow` type carries zero enforcement. Pre-existing scaffold gap, not introduced here.
