# vb-integration-health Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship the dealer-facing UI and escalation surface over core's already-shipped integration-health detection, as an external marketplace plugin with zero vctrbase-php edits.

**Architecture:** A read model runs its own `DISTINCT ON` query over core's `IntegrationRun` to render a full health roster; core's `IntegrationRunRecorder::overdue()` remains the sole authority for escalation. A per-tenant scheduled job opens one escalation episode per silence episode — enforced by a partial unique index on a FORCE-RLS ledger table — and fires `TaskRequested` + `FeedEventRequested`. A client-fetch React bundle renders the board.

**Tech Stack:** PHP 8.3+ / Laravel, Pest, Postgres (RLS), React 19 + Vite + Vitest, Ed25519 plugin signing.

## Global Constraints

- **CORE FIREWALL:** ZERO edits to `/home/carmelo/Work/VCTRS/vctrbase-php`. Run `git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain` after EVERY task; output MUST be empty. If a task seems to need a core change, STOP and escalate to the owner — never bundle it.
- **Core pinned at `f7ad1f7`.** Do not test against any other core commit.
- **Every new tenant table is fail-closed FORCE-RLS:** `ENABLE ROW LEVEL SECURITY` + `<table>_tenant_isolation` policy with core's verbatim predicate + `FORCE ROW LEVEL SECURITY` + `OWNER TO postgres` + `pg_roles`-guarded `app_user` grant.
- **Never surface `error_message` or `stats`** from `integration_runs` in any API response, widget payload, log line, or UI string. Core withholds both deliberately and its omission is test-enforced.
- **Escalation authority is `IntegrationRunRecorder::overdue()` only.** Never call `overdueAcrossTenants()` — it is rc4-only and cross-tenant.
- **Full gate, whole suite, never per-file:** `bash scripts/test-in-app.sh` && `npm run test` && `npm run build`.
- **Signing key:** `angusfox-ed25519-2026`, pubkey `Jf8T1JxrKQMZDJhVa5IsbY8GHFPUEHkEdUxaOE6ildw=`.
- **HALT AT READY-TO-RELEASE.** No merge to main, push, tag, publish, or marketplace submission. Commit to the feature branch only.
- Plugin slug `vb-integration-health`; PHP namespace `Vctrs\Plugins\VbIntegrationHealth`; table `vb_integration_health_escalations`; route prefix `api/v1/vb-integration-health`.

## File Structure

| File | Responsibility |
|---|---|
| `database/migrations/2026_08_17_000001_create_vb_integration_health_escalations_table.php` | Ledger table + FORCE-RLS + partial unique index (exists; hardened in Task 1) |
| `src/Models/IntegrationHealthEscalation.php` | Ledger Eloquent model (exists; traits added in Task 1) |
| `src/Support/HealthState.php` | Derived-state enum |
| `src/Support/IntegrationHealthRow.php` | Immutable board row DTO — the serialization boundary |
| `src/Support/IntegrationHealthReader.php` | Full-roster read model over `IntegrationRun` |
| `src/Support/EscalationLedger.php` | Episode open/close, idempotent |
| `src/Jobs/SweepIntegrationHealthJob.php` | Per-tenant sweep; wires reader + `overdue()` + ledger + events |
| `src/Http/Controllers/BoardController.php` | `board` + `summary` endpoints |
| `src/routes.php` | Route registration with `can:` gates |
| `src/VbIntegrationHealthServiceProvider.php` | Widget resolver |
| `ui/entry.tsx` | Board page + coverage footer |
| `ui/labels.ts` | `integration_type` → friendly label map |
| `scripts/test-in-app.sh` | Test harness (hardened in Task 1) |

**Why `IntegrationHealthRow` exists:** the design forbids `error_message`/`stats` reaching any response. A DTO that never carries those fields makes leaking them impossible by construction, rather than relying on every controller remembering to strip them.

---

### Task 1: Harden the scaffold — harness, migration, model

The generator produced a working skeleton with three concrete defects and one wrong default. Fix all four before writing domain logic, because every later task's tests depend on this harness running at all.

**Files:**
- Modify: `scripts/test-in-app.sh`
- Modify: `database/migrations/2026_08_17_000001_create_vb_integration_health_escalations_table.php`
- Modify: `src/Models/IntegrationHealthEscalation.php`
- Test: `tests/LedgerSchemaTest.php`

**Interfaces:**
- Consumes: nothing (first task).
- Produces: table `vb_integration_health_escalations` with columns `id, tenant_type, tenant_id, integration_type, target_ref, episode_started_at, escalated_at, resolved_at, created_at, updated_at`; model `Vctrs\Plugins\VbIntegrationHealth\Models\IntegrationHealthEscalation` with `BelongsToTenant` + `HasStringUuid` and `datetime` casts on `episode_started_at`, `escalated_at`, `resolved_at`.

- [ ] **Step 1: Fix the harness — pin core, use the right signing key, pre-migrate COMMITTED**

Three separate corrections in `scripts/test-in-app.sh`.

(a) Pin the worktree to `f7ad1f7` instead of floating `HEAD`. Replace line 50:

```bash
  git -C "$MAIN" worktree add -f --detach "$WT" f7ad1f7 >/dev/null 2>&1
```

(b) The scaffold defaults to the `vctrs.*` keypair, but this plugin's manifest declares `keyId: angusfox-ed25519-2026`. Signing with the wrong key fails `SignedInstallBootTest`. Replace lines 44-45:

```bash
PRIV="$(cat "$KEYDIR/angusfox.privkey.b64")"
PUB="$(cat "$KEYDIR/angusfox.pubkey.b64")"
```

(c) Pre-migrate the plugin's own migrations **COMMITTED**, outside any test transaction. Replace the final `app sh -c` block (lines 87-90) with:

```bash
  app sh -c "rm -rf database/schema 2>/dev/null || true; \
             touch .env; \
             php artisan migrate --force --no-interaction >/dev/null 2>&1 || true; \
             php artisan migrate --force --no-interaction --realpath --path=/plugin-src/database/migrations; \
             php -d memory_limit=1024M ./vendor/bin/pest $TARGET $EXTRA_ARGS"
```

**Do NOT add a `beforeEach` migration hook in `tests/`.** Creating these tables inside the owner-connection test transaction deadlocks any job running on the `app_user` RLS connection. This pre-migrate step is the sanctioned alternative and the reason it lives in the shell script.

- [ ] **Step 2: Write the failing schema test**

Create `tests/LedgerSchemaTest.php`:

```php
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

const LEDGER = 'vb_integration_health_escalations';

it('enables and forces row level security on the ledger', function () {
    $row = DB::selectOne(
        'SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ?',
        [LEDGER]
    );

    expect($row)->not->toBeNull()
        ->and($row->relrowsecurity)->toBeTrue()
        ->and($row->relforcerowsecurity)->toBeTrue();
});

it('carries a tenant isolation policy', function () {
    $policy = DB::selectOne(
        'SELECT policyname FROM pg_policies WHERE tablename = ? AND policyname = ?',
        [LEDGER, LEDGER.'_tenant_isolation']
    );

    expect($policy)->not->toBeNull();
});

it('is owned by postgres', function () {
    $owner = DB::selectOne(
        'SELECT pg_get_userbyid(relowner) AS owner FROM pg_class WHERE relname = ?',
        [LEDGER]
    );

    expect($owner->owner)->toBe('postgres');
});

it('permits only one open episode per integration identity', function () {
    $tenant = ['tenant_type' => 'rooftop', 'tenant_id' => (string) Str::uuid()];
    $identity = ['integration_type' => 'oauth_token_refresh', 'target_ref' => 'conn-1'];

    $insert = fn (?string $resolvedAt) => DB::table(LEDGER)->insert(array_merge($tenant, $identity, [
        'id' => (string) Str::uuid(),
        'episode_started_at' => now(),
        'escalated_at' => now(),
        'resolved_at' => $resolvedAt,
        'created_at' => now(),
        'updated_at' => now(),
    ]));

    $insert(null);

    // A second OPEN episode for the same identity must be rejected.
    expect(fn () => $insert(null))->toThrow(Illuminate\Database\QueryException::class);

    // A RESOLVED episode for the same identity is fine — that is a past episode.
    expect($insert(now()->toDateTimeString()))->toBeTrue();
});

it('defaults target_ref to an empty string rather than null', function () {
    $default = DB::selectOne(
        "SELECT column_default, is_nullable FROM information_schema.columns
         WHERE table_name = ? AND column_name = 'target_ref'",
        [LEDGER]
    );

    expect($default->is_nullable)->toBe('NO')
        ->and($default->column_default)->toContain("''");
});
```

- [ ] **Step 3: Run the tests to verify they fail**

```bash
bash scripts/test-in-app.sh
```

Expected: `LedgerSchemaTest` fails — "is owned by postgres" may pass incidentally (migrations run as the owner), but "permits only one open episode" FAILS because no unique index exists yet, and "defaults target_ref" FAILS because the column has no default.

- [ ] **Step 4: Harden the migration**

In `database/migrations/2026_08_17_000001_create_vb_integration_health_escalations_table.php`, change the `target_ref` column declaration inside `Schema::create` to carry a default:

```php
                $table->string('target_ref')->default('')->index();
```

Then append these three statements to the END of `applyRls()`, after the existing `app_user` grant block:

```php
        // Explicit ownership. Guardrail: an extracted plugin's table must be owned by
        // postgres so FORCE RLS cannot be bypassed by a table owner other than the
        // superuser the platform expects. Idempotent.
        DB::unprepared("ALTER TABLE public.{$t} OWNER TO postgres;");

        // THE idempotency mechanism for escalation. At most one OPEN episode per
        // (tenant, integration identity) — this is what lets the sweep run every 15
        // minutes and escalate exactly once per silence episode.
        //
        // target_ref is NOT NULL DEFAULT '' precisely so this index bites: Postgres
        // treats NULLs as distinct in a unique index, so a nullable target_ref would
        // silently permit unlimited duplicate open episodes for every identity that
        // has no target ref.
        DB::unprepared(
            "CREATE UNIQUE INDEX IF NOT EXISTS {$t}_one_open_episode
             ON public.{$t} (tenant_type, tenant_id, integration_type, target_ref)
             WHERE resolved_at IS NULL;"
        );
```

Add the matching drop to `down()`, before the `NO FORCE` line:

```php
        DB::unprepared("DROP INDEX IF EXISTS {$t}_one_open_episode;");
```

- [ ] **Step 5: Add the tenant traits and casts to the model**

The generated model has neither tenant trait. Without `BelongsToTenant` the rows are never tenant-stamped and the `TenantScope` never fences reads; without `HasStringUuid` every insert fails, because the migration declares `uuid('id')->primary()` with **no** database default.

Replace the top of `src/Models/IntegrationHealthEscalation.php` (imports through `$fillable`) with:

```php
use App\Support\Concerns\BelongsToTenant;
use App\Support\Concerns\HasStringUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One silence episode for a single integration identity within a tenant.
 *
 * An episode is OPEN from the moment the integration is first seen overdue
 * (resolved_at IS NULL) until it reports a newer run (resolved_at set). The
 * partial unique index on the open rows is what makes escalation fire once per
 * episode rather than once per sweep tick.
 *
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $integration_type
 * @property string $target_ref
 * @property Carbon $episode_started_at
 * @property Carbon|null $escalated_at
 * @property Carbon|null $resolved_at
 */
class IntegrationHealthEscalation extends Model
{
    use BelongsToTenant;
    use HasStringUuid;

    protected $table = 'vb_integration_health_escalations';

    /** @var list<string> */
    protected $fillable = [
        'integration_type',
        'target_ref',
        'episode_started_at',
        'escalated_at',
        'resolved_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'episode_started_at' => 'datetime',
        'escalated_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];
```

Keep the existing `$hidden` block below it unchanged (nothing on this table is sensitive; the note stays for future columns).

- [ ] **Step 6: Run the full gate**

```bash
bash scripts/test-in-app.sh
```

Expected: all `LedgerSchemaTest` cases PASS, plus `SignedInstallBootTest` and `SigningByteCompatTest` PASS (the angusfox key fix).

- [ ] **Step 7: Prove the core firewall holds**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
```

Expected: EMPTY output.

- [ ] **Step 8: Commit**

```bash
git add -A
git commit -m "fix: harden scaffold — pin core, angusfox key, FORCE-RLS ledger invariants

Generator gaps closed: OWNER TO postgres, partial unique index enforcing one
open episode per identity, target_ref NOT NULL DEFAULT '', and the tenant
traits the model shipped without (HasStringUuid is load-bearing — the migration
declares no DB default for the uuid PK)."
```

---

### Task 2: Health state derivation and the read model

**Files:**
- Create: `src/Support/HealthState.php`
- Create: `src/Support/IntegrationHealthRow.php`
- Create: `src/Support/IntegrationHealthReader.php`
- Test: `tests/IntegrationHealthReaderTest.php`

**Interfaces:**
- Consumes: nothing from Task 1 (independent of the ledger).
- Produces:
  - `HealthState` enum with cases `Healthy`, `Running`, `Failing`, `Overdue`, `Stuck`, `NoCadence` (backed by strings `healthy`, `running`, `failing`, `overdue`, `stuck`, `no_cadence`) and method `needsAttention(): bool` (true for `Overdue` and `Stuck` only).
  - `IntegrationHealthRow` readonly class with public properties `string $integrationType`, `string $targetRef`, `HealthState $state`, `string $lastStatus`, `?CarbonImmutable $startedAt`, `?CarbonImmutable $finishedAt`, `?CarbonImmutable $expectedNextAt`, `?int $overdueSeconds`; and `toArray(): array`.
  - `IntegrationHealthReader` with constructor `__construct(private readonly int $graceSeconds, private readonly int $stuckAfterHours)` and method `rows(): Illuminate\Support\Collection` returning `IntegrationHealthRow` objects.

- [ ] **Step 1: Write the failing test**

Create `tests/IntegrationHealthReaderTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\IntegrationRun;
use App\Support\Integration\IntegrationRunRecorder;
use App\Support\Integration\IntegrationRunStatus;
use Vctrs\Plugins\VbIntegrationHealth\Support\HealthState;
use Vctrs\Plugins\VbIntegrationHealth\Support\IntegrationHealthReader;

/**
 * Seed one run. Every field is explicit because the derived state depends on the
 * exact combination of status / finished_at / expected_next_at.
 */
function seedRun(array $attributes): IntegrationRun
{
    return IntegrationRun::create(array_merge([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'conn-1',
        'status' => IntegrationRunStatus::Succeeded,
        'started_at' => now()->subMinutes(5),
        'finished_at' => now()->subMinutes(4),
        'expected_next_at' => now()->addHour(),
    ], $attributes));
}

function readerRows(int $grace = 0, int $stuckAfterHours = 6)
{
    return (new IntegrationHealthReader($grace, $stuckAfterHours))->rows();
}

it('reports a succeeded run with a future cadence as healthy', function () {
    seedRun([]);

    expect(readerRows()->first()->state)->toBe(HealthState::Healthy);
});

it('reports a run past its expected_next_at as overdue', function () {
    seedRun(['expected_next_at' => now()->subMinutes(30)]);

    $row = readerRows()->first();

    expect($row->state)->toBe(HealthState::Overdue)
        ->and($row->overdueSeconds)->toBeGreaterThan(1500);
});

it('honours the grace period before calling a run overdue', function () {
    seedRun(['expected_next_at' => now()->subMinutes(5)]);

    expect(readerRows(grace: 3600)->first()->state)->toBe(HealthState::Healthy);
});

it('reports a failed run whose next attempt is not yet due as failing', function () {
    seedRun([
        'status' => IntegrationRunStatus::Failed,
        'expected_next_at' => now()->addHour(),
    ]);

    expect(readerRows()->first()->state)->toBe(HealthState::Failing);
});

it('prefers overdue over failing when a failed run is also past due', function () {
    seedRun([
        'status' => IntegrationRunStatus::Failed,
        'expected_next_at' => now()->subHour(),
    ]);

    expect(readerRows()->first()->state)->toBe(HealthState::Overdue);
});

it('reports a terminal run with no cadence as no_cadence', function () {
    seedRun(['expected_next_at' => null]);

    expect(readerRows()->first()->state)->toBe(HealthState::NoCadence);
});

it('prefers no_cadence over failing for a failed run that armed no cadence', function () {
    seedRun([
        'status' => IntegrationRunStatus::Failed,
        'expected_next_at' => null,
    ]);

    expect(readerRows()->first()->state)->toBe(HealthState::NoCadence);
});

it('reports a long-running run as stuck', function () {
    seedRun([
        'status' => IntegrationRunStatus::Running,
        'started_at' => now()->subHours(9),
        'finished_at' => null,
        'expected_next_at' => null,
    ]);

    expect(readerRows()->first()->state)->toBe(HealthState::Stuck);
});

it('reports a recently started run as running, not stuck', function () {
    seedRun([
        'status' => IntegrationRunStatus::Running,
        'started_at' => now()->subMinutes(2),
        'finished_at' => null,
        'expected_next_at' => null,
    ]);

    expect(readerRows()->first()->state)->toBe(HealthState::Running);
});

it('returns only the latest run per identity', function () {
    seedRun(['started_at' => now()->subHours(3), 'expected_next_at' => now()->subHour()]);
    seedRun(['started_at' => now()->subMinutes(2), 'expected_next_at' => now()->addHour()]);

    $rows = readerRows();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->state)->toBe(HealthState::Healthy);
});

it('treats a null target_ref as an empty string so identities are stable', function () {
    seedRun(['target_ref' => null]);

    expect(readerRows()->first()->targetRef)->toBe('');
});

it('agrees with core overdue() about which identities are overdue', function () {
    seedRun(['target_ref' => 'conn-overdue', 'expected_next_at' => now()->subHour()]);
    seedRun(['target_ref' => 'conn-healthy', 'expected_next_at' => now()->addHour()]);
    seedRun(['target_ref' => 'conn-nocadence', 'expected_next_at' => null]);

    $readerOverdue = readerRows()
        ->filter(fn ($r) => $r->state === HealthState::Overdue)
        ->pluck('targetRef')->sort()->values()->all();

    $coreOverdue = app(IntegrationRunRecorder::class)->overdue()
        ->map(fn ($r) => (string) $r->target_ref)->sort()->values()->all();

    expect($readerOverdue)->toBe($coreOverdue);
});

it('never exposes error_message or stats', function () {
    seedRun([
        'status' => IntegrationRunStatus::Failed,
        'error_message' => 'provider said: bad_token secret-value-here',
        'stats' => ['provider' => 'acme', 'internal' => 'do-not-leak'],
    ]);

    $encoded = json_encode(readerRows()->first()->toArray());

    expect($encoded)->not->toContain('secret-value-here')
        ->and($encoded)->not->toContain('do-not-leak')
        ->and($encoded)->not->toContain('error_message')
        ->and($encoded)->not->toContain('stats');
});
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
bash scripts/test-in-app.sh
```

Expected: FAIL with `Class "Vctrs\Plugins\VbIntegrationHealth\Support\HealthState" not found`.

- [ ] **Step 3: Write the enum**

Create `src/Support/HealthState.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Support;

/**
 * The derived health of a single integration identity, computed from its LATEST
 * recorded run. Derived for display; it is NOT a competing detection mechanism —
 * IntegrationRunRecorder::overdue() remains the sole authority for escalation.
 */
enum HealthState: string
{
    case Healthy = 'healthy';
    case Running = 'running';
    case Failing = 'failing';
    case Overdue = 'overdue';
    case Stuck = 'stuck';
    case NoCadence = 'no_cadence';

    /**
     * Whether this state should be counted on the "needs attention" widget.
     *
     * Failing is deliberately excluded: a failed run whose next attempt is still
     * in the future is self-healing by design, and counting it would make the
     * widget cry wolf on every transient provider error.
     */
    public function needsAttention(): bool
    {
        return $this === self::Overdue || $this === self::Stuck;
    }
}
```

- [ ] **Step 4: Write the row DTO**

Create `src/Support/IntegrationHealthRow.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Support;

use Carbon\CarbonImmutable;

/**
 * One board row: a single integration identity and its derived health.
 *
 * This DTO is the serialization boundary. It deliberately has NO field for
 * error_message or stats — core's health sweep withholds both (test-enforced),
 * and reproducing that omission structurally means no controller, widget, or
 * future edit can leak them by forgetting to strip a field.
 */
final readonly class IntegrationHealthRow
{
    public function __construct(
        public string $integrationType,
        public string $targetRef,
        public HealthState $state,
        public string $lastStatus,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $finishedAt,
        public ?CarbonImmutable $expectedNextAt,
        public ?int $overdueSeconds,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'integrationType' => $this->integrationType,
            'targetRef' => $this->targetRef,
            'state' => $this->state->value,
            'needsAttention' => $this->state->needsAttention(),
            'lastStatus' => $this->lastStatus,
            'startedAt' => $this->startedAt?->toIso8601String(),
            'finishedAt' => $this->finishedAt?->toIso8601String(),
            'expectedNextAt' => $this->expectedNextAt?->toIso8601String(),
            'overdueSeconds' => $this->overdueSeconds,
        ];
    }
}
```

- [ ] **Step 5: Write the reader**

Create `src/Support/IntegrationHealthReader.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Support;

use App\Models\IntegrationRun;
use App\Support\Integration\IntegrationRunStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The full-roster read model behind the health board.
 *
 * Core's IntegrationRunRecorder::overdue() returns ONLY the broken rows, so it
 * cannot render a board — there are no healthy rows and no "last succeeded 4
 * minutes ago". This reader answers the wider question with the same shape of
 * query and the same fencing: the scan runs through the tenant-scoped Eloquent
 * builder, so BelongsToTenant's TenantScope fences it to the current tenant
 * (and Postgres RLS fences it again at runtime — the scope is the ONLY fence in
 * the superuser test harness).
 *
 * A test pins this reader's Overdue set to core's overdue() so the two can never
 * silently diverge.
 */
final class IntegrationHealthReader
{
    public function __construct(
        private readonly int $graceSeconds = 0,
        private readonly int $stuckAfterHours = 6,
    ) {}

    /** @return Collection<int, IntegrationHealthRow> */
    public function rows(): Collection
    {
        // DISTINCT ON keeps the newest run per identity — the same technique core
        // uses in overdue(), so the two agree on what "the latest run" means.
        $latestPerIdentity = IntegrationRun::query()
            ->selectRaw('DISTINCT ON (integration_type, target_ref) *')
            ->orderBy('integration_type')
            ->orderBy('target_ref')
            ->orderByDesc('started_at');

        return DB::query()
            ->fromSub($latestPerIdentity, 'latest')
            ->get()
            ->map(fn ($row) => $this->toRow($row))
            ->sortBy([['integrationType', 'asc'], ['targetRef', 'asc']])
            ->values();
    }

    private function toRow(object $row): IntegrationHealthRow
    {
        $startedAt = $row->started_at !== null ? CarbonImmutable::parse($row->started_at) : null;
        $finishedAt = $row->finished_at !== null ? CarbonImmutable::parse($row->finished_at) : null;
        $expectedNextAt = $row->expected_next_at !== null ? CarbonImmutable::parse($row->expected_next_at) : null;
        $status = IntegrationRunStatus::from((string) $row->status);

        $overdueSeconds = $expectedNextAt !== null && $expectedNextAt->isPast()
            ? now()->getTimestamp() - $expectedNextAt->getTimestamp()
            : null;

        return new IntegrationHealthRow(
            integrationType: (string) $row->integration_type,
            // NULL collapses to '' so an identity has one stable key everywhere —
            // the board, the ledger, and the partial unique index all agree.
            targetRef: (string) ($row->target_ref ?? ''),
            state: $this->deriveState($status, $startedAt, $expectedNextAt),
            lastStatus: $status->value,
            startedAt: $startedAt,
            finishedAt: $finishedAt,
            expectedNextAt: $expectedNextAt,
            overdueSeconds: $overdueSeconds,
        );
    }

    /**
     * Precedence matters and is load-bearing:
     *
     *  1. Stuck      — a crashed job leaves status=running with a NULL cadence
     *                  forever, invisible to overdue(). Say so rather than showing
     *                  a permanently "running" row that implies health.
     *  2. Running    — in flight and recent. Healthy.
     *  3. NoCadence  — terminal but never armed. Checked BEFORE Failing so a failed
     *                  run that armed no cadence reads as unmonitored (true) rather
     *                  than as failing-and-will-retry (false — nothing will retry it).
     *  4. Overdue    — past due. Checked BEFORE Failing: failed-and-overdue is the
     *                  more urgent fact.
     *  5. Failing    — last attempt failed, next attempt still to come.
     *  6. Healthy    — succeeded, next run in the future.
     */
    private function deriveState(
        IntegrationRunStatus $status,
        ?CarbonImmutable $startedAt,
        ?CarbonImmutable $expectedNextAt,
    ): HealthState {
        if (! $status->isTerminal()) {
            $stuckBefore = now()->subHours($this->stuckAfterHours);

            return $startedAt !== null && $startedAt->isBefore($stuckBefore)
                ? HealthState::Stuck
                : HealthState::Running;
        }

        if ($expectedNextAt === null) {
            return HealthState::NoCadence;
        }

        if ($expectedNextAt->isBefore(now()->subSeconds($this->graceSeconds))) {
            return HealthState::Overdue;
        }

        return $status === IntegrationRunStatus::Failed
            ? HealthState::Failing
            : HealthState::Healthy;
    }
}
```

- [ ] **Step 6: Run the tests to verify they pass**

```bash
bash scripts/test-in-app.sh
```

Expected: all `IntegrationHealthReaderTest` cases PASS.

- [ ] **Step 7: Prove the core firewall holds**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
```

Expected: EMPTY output.

- [ ] **Step 8: Commit**

```bash
git add -A
git commit -m "feat: add health state derivation and full-roster read model

Reader answers the board question core's overdue() cannot (healthy rows), with
the same DISTINCT ON shape and the same tenant fencing. A test pins its Overdue
set to core's overdue() so they cannot diverge. The row DTO structurally omits
error_message and stats."
```

---

### Task 3: Escalation episode ledger

**Files:**
- Create: `src/Support/EscalationLedger.php`
- Test: `tests/EscalationLedgerTest.php`

**Interfaces:**
- Consumes: `IntegrationHealthEscalation` (Task 1).
- Produces: `EscalationLedger` with methods:
  - `openEpisode(string $integrationType, string $targetRef, CarbonImmutable $episodeStartedAt): ?IntegrationHealthEscalation` — returns the newly created episode, or `null` if one was already open (already escalated).
  - `openEpisodes(): Collection` — all currently open episodes for the tenant, keyed by `EscalationLedger::identityKey()`.

**AMENDED 2026-08-17 (owner-decided).** `identityKey()` returns `json_encode([$integrationType, $targetRef])`, e.g. `["oauth_token_refresh","conn-1"]` — NOT the `"{type}|{ref}"` join this plan originally specified. A `|` join is not injective (`('oauth|x','y')` and `('oauth','x|y')` collide), and since `openEpisodes()` keys a collection by it, a collision silently drops one open episode — which then never resolves and permanently blocks that identity from re-escalating. Always CALL `EscalationLedger::identityKey()`; never hand-roll the join.
  - `resolveEpisode(IntegrationHealthEscalation $episode): void` — marks it resolved.
  - `public static function identityKey(string $integrationType, string $targetRef): string`.

- [ ] **Step 1: Write the failing test**

Create `tests/EscalationLedgerTest.php`:

```php
<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Vctrs\Plugins\VbIntegrationHealth\Models\IntegrationHealthEscalation;
use Vctrs\Plugins\VbIntegrationHealth\Support\EscalationLedger;

function ledger(): EscalationLedger
{
    return new EscalationLedger;
}

it('opens an episode and returns it', function () {
    $episode = ledger()->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());

    expect($episode)->not->toBeNull()
        ->and($episode->integration_type)->toBe('oauth_token_refresh')
        ->and($episode->resolved_at)->toBeNull()
        ->and($episode->escalated_at)->not->toBeNull();
});

it('returns null instead of opening a second episode for the same identity', function () {
    ledger()->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());

    $second = ledger()->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());

    expect($second)->toBeNull()
        ->and(IntegrationHealthEscalation::count())->toBe(1);
});

it('opens separate episodes for different identities', function () {
    ledger()->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());
    ledger()->openEpisode('oauth_token_refresh', 'conn-2', CarbonImmutable::now());
    ledger()->openEpisode('inventory_feed_poll', 'conn-1', CarbonImmutable::now());

    expect(IntegrationHealthEscalation::count())->toBe(3);
});

it('opens a fresh episode after the previous one resolved', function () {
    $first = ledger()->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now()->subDay());
    ledger()->resolveEpisode($first);

    $second = ledger()->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());

    expect($second)->not->toBeNull()
        ->and($second->id)->not->toBe($first->id)
        ->and(IntegrationHealthEscalation::count())->toBe(2);
});

it('indexes open episodes by identity key', function () {
    ledger()->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());
    $resolved = ledger()->openEpisode('inventory_feed_poll', 'src-9', CarbonImmutable::now());
    ledger()->resolveEpisode($resolved);

    $open = ledger()->openEpisodes();

    expect($open->keys()->all())->toBe(['oauth_token_refresh|conn-1']);
});

it('treats an empty target_ref as a valid identity', function () {
    $episode = ledger()->openEpisode('some_integration', '', CarbonImmutable::now());
    $second = ledger()->openEpisode('some_integration', '', CarbonImmutable::now());

    expect($episode)->not->toBeNull()
        ->and($second)->toBeNull();
});
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
bash scripts/test-in-app.sh
```

Expected: FAIL with `Class "Vctrs\Plugins\VbIntegrationHealth\Support\EscalationLedger" not found`.

- [ ] **Step 3: Write the ledger**

Create `src/Support/EscalationLedger.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Vctrs\Plugins\VbIntegrationHealth\Models\IntegrationHealthEscalation;

/**
 * Tracks silence EPISODES so escalation fires once per outage rather than once
 * per sweep tick.
 *
 * An episode is open from the first sweep that sees an integration overdue until
 * the integration reports a newer run. Owner decision: a recovered-then-re-broken
 * integration DOES earn a second task — a re-break is a new episode.
 *
 * Uniqueness is enforced by the database (partial unique index on the open rows),
 * not by a read-then-write check here, so two sweeps racing on the same tenant
 * cannot both open an episode.
 */
final class EscalationLedger
{
    public static function identityKey(string $integrationType, string $targetRef): string
    {
        return $integrationType.'|'.$targetRef;
    }

    /**
     * Open an episode, or return null if one is already open for this identity.
     *
     * The INSERT is allowed to fail: the partial unique index is the arbiter, and
     * catching its violation is what makes this safe under concurrency. Any other
     * QueryException is a real fault and re-thrown.
     */
    public function openEpisode(
        string $integrationType,
        string $targetRef,
        CarbonImmutable $episodeStartedAt,
    ): ?IntegrationHealthEscalation {
        try {
            return IntegrationHealthEscalation::create([
                'integration_type' => $integrationType,
                'target_ref' => $targetRef,
                'episode_started_at' => $episodeStartedAt,
                'escalated_at' => now(),
                'resolved_at' => null,
            ]);
        } catch (QueryException $e) {
            // 23505 = unique_violation. An episode is already open: nothing to do.
            if ($e->getCode() === '23505') {
                return null;
            }

            throw $e;
        }
    }

    /** @return Collection<string, IntegrationHealthEscalation> */
    public function openEpisodes(): Collection
    {
        return IntegrationHealthEscalation::query()
            ->whereNull('resolved_at')
            ->get()
            ->keyBy(fn (IntegrationHealthEscalation $e) => self::identityKey(
                $e->integration_type,
                $e->target_ref,
            ));
    }

    public function resolveEpisode(IntegrationHealthEscalation $episode): void
    {
        $episode->resolved_at = now();
        $episode->save();
    }
}
```

- [ ] **Step 4: Run the tests to verify they pass**

```bash
bash scripts/test-in-app.sh
```

Expected: all `EscalationLedgerTest` cases PASS.

- [ ] **Step 5: Prove the core firewall holds**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
```

Expected: EMPTY output.

- [ ] **Step 6: Commit**

```bash
git add -A
git commit -m "feat: add escalation episode ledger

One open episode per identity, enforced by the DB partial unique index rather
than a read-then-write check, so racing sweeps cannot double-escalate. A resolved
episode frees the identity for a fresh one — a re-break earns a new task."
```

---

### Task 4: The per-tenant sweep job

**Files:**
- Modify: `src/Jobs/SweepIntegrationHealthJob.php`
- Test: `tests/SweepIntegrationHealthJobTest.php`

**Interfaces:**
- Consumes: `IntegrationHealthReader` (Task 2), `EscalationLedger` + `EscalationLedger::identityKey()` (Task 3), `IntegrationHealthEscalation` (Task 1).
- Produces: a runnable `SweepIntegrationHealthJob`. No new public API.

Settings are read via `app(App\Plugins\PluginSettings::class)->resolve('vb-integration-health')`, which returns the merged settings array with the defaults declared in `plugin.spec.json` (`graceSeconds` 600, `stuckAfterHours` 6, `escalationEnabled` true, `escalationDepartment` null, `escalationPriority` `normal`).

- [ ] **Step 1: Write the failing test**

Create `tests/SweepIntegrationHealthJobTest.php`:

```php
<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use App\Models\IntegrationRun;
use App\Support\Integration\IntegrationRunStatus;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbIntegrationHealth\Jobs\SweepIntegrationHealthJob;
use Vctrs\Plugins\VbIntegrationHealth\Models\IntegrationHealthEscalation;

function seedSweepRun(array $attributes): IntegrationRun
{
    return IntegrationRun::create(array_merge([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'conn-1',
        'status' => IntegrationRunStatus::Succeeded,
        'started_at' => now()->subHours(2),
        'finished_at' => now()->subHours(2),
        'expected_next_at' => now()->subHour(),
    ], $attributes));
}

/** Run the sweep in the CURRENT tenant context (as the dispatcher would). */
function runSweep(): void
{
    (new SweepIntegrationHealthJob)->handle();
}

it('opens an episode and requests a task when an integration goes overdue', function () {
    Event::fake([TaskRequested::class, FeedEventRequested::class]);
    seedSweepRun([]);

    runSweep();

    expect(IntegrationHealthEscalation::whereNull('resolved_at')->count())->toBe(1);
    Event::assertDispatched(TaskRequested::class);
    Event::assertDispatched(FeedEventRequested::class);
});

it('does not request a second task while the same episode is still open', function () {
    Event::fake([TaskRequested::class]);
    seedSweepRun([]);

    runSweep();
    runSweep();
    runSweep();

    expect(IntegrationHealthEscalation::count())->toBe(1);
    Event::assertDispatchedTimes(TaskRequested::class, 1);
});

it('closes the episode and announces recovery when a newer run arrives', function () {
    seedSweepRun([]);
    runSweep();

    Event::fake([TaskRequested::class, FeedEventRequested::class]);

    // The integration reports again, arming a future cadence.
    seedSweepRun([
        'started_at' => now(),
        'finished_at' => now(),
        'expected_next_at' => now()->addHour(),
    ]);

    runSweep();

    expect(IntegrationHealthEscalation::whereNull('resolved_at')->count())->toBe(0)
        ->and(IntegrationHealthEscalation::whereNotNull('resolved_at')->count())->toBe(1);

    Event::assertDispatched(FeedEventRequested::class);
    Event::assertNotDispatched(TaskRequested::class);
});

it('does NOT close the episode when the cadence is merely disarmed', function () {
    seedSweepRun([]);
    runSweep();

    // A newer run exists but declares NO cadence. The integration left overdue()
    // without recovering — nothing will retry it. The episode must stay open.
    seedSweepRun([
        'started_at' => now(),
        'finished_at' => now(),
        'expected_next_at' => null,
    ]);

    runSweep();

    expect(IntegrationHealthEscalation::whereNull('resolved_at')->count())->toBe(1);
});

it('opens a fresh episode and requests a second task when an integration re-breaks', function () {
    seedSweepRun([]);
    runSweep();

    seedSweepRun([
        'started_at' => now()->subMinutes(30),
        'finished_at' => now()->subMinutes(30),
        'expected_next_at' => now()->addHour(),
    ]);
    runSweep();

    Event::fake([TaskRequested::class]);

    seedSweepRun([
        'started_at' => now()->subMinutes(10),
        'finished_at' => now()->subMinutes(10),
        'expected_next_at' => now()->subMinutes(5),
    ]);
    runSweep();

    Event::assertDispatchedTimes(TaskRequested::class, 1);
    expect(IntegrationHealthEscalation::count())->toBe(2)
        ->and(IntegrationHealthEscalation::whereNull('resolved_at')->count())->toBe(1);
});

it('does not escalate a stuck run', function () {
    Event::fake([TaskRequested::class]);

    seedSweepRun([
        'status' => IntegrationRunStatus::Running,
        'started_at' => now()->subDays(2),
        'finished_at' => null,
        'expected_next_at' => null,
    ]);

    runSweep();

    Event::assertNotDispatched(TaskRequested::class);
    expect(IntegrationHealthEscalation::count())->toBe(0);
});

it('never puts error_message or stats in the escalation payload', function () {
    Event::fake([TaskRequested::class]);

    seedSweepRun([
        'status' => IntegrationRunStatus::Failed,
        'error_message' => 'provider said: leaked-secret-token',
        'stats' => ['internal' => 'do-not-leak'],
    ]);

    runSweep();

    Event::assertDispatched(TaskRequested::class, function (TaskRequested $event) {
        $blob = $event->title.' '.(string) $event->description;

        return ! str_contains($blob, 'leaked-secret-token')
            && ! str_contains($blob, 'do-not-leak');
    });
});
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
bash scripts/test-in-app.sh
```

Expected: FAIL — the job's `run()` is an empty stub, so no episode is created and no event dispatched.

- [ ] **Step 3: Implement the sweep**

Replace `src/Jobs/SweepIntegrationHealthJob.php` in full:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Jobs;

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use App\Plugins\PluginSettings;
use App\Plugins\Scheduling\PluginScheduledJob;
use App\Support\Integration\IntegrationRunRecorder;
use Carbon\CarbonImmutable;
use Vctrs\Plugins\VbIntegrationHealth\Support\EscalationLedger;
use Vctrs\Plugins\VbIntegrationHealth\Support\HealthState;
use Vctrs\Plugins\VbIntegrationHealth\Support\IntegrationHealthReader;

/**
 * Per-tenant silence sweep.
 *
 * Author logic goes in run(), NOT handle(). The base class's handle()
 * re-establishes tenant context via SystemContext::runAsTenant() before
 * calling run(); overriding handle() breaks per-tenant execution.
 *
 * Escalation authority is core's IntegrationRunRecorder::overdue() — the
 * per-tenant, rc3-DEPLOYED method. overdueAcrossTenants() is deliberately NOT
 * used: it is rc4-only and cross-tenant, and using it would both break on the
 * deployed host and escalate other tenants' integrations into this tenant.
 */
class SweepIntegrationHealthJob extends PluginScheduledJob
{
    private const SLUG = 'vb-integration-health';

    protected function run(): void
    {
        $settings = app(PluginSettings::class)->resolve(self::SLUG);

        $grace = (int) ($settings['graceSeconds'] ?? 600);
        $stuckAfterHours = (int) ($settings['stuckAfterHours'] ?? 6);
        $ledger = new EscalationLedger;

        // Snapshot of every identity's latest run — used to decide RECOVERY.
        $rows = (new IntegrationHealthReader($grace, $stuckAfterHours))->rows()
            ->keyBy(fn ($row) => EscalationLedger::identityKey($row->integrationType, $row->targetRef));

        $this->closeRecoveredEpisodes($ledger, $rows);

        if (($settings['escalationEnabled'] ?? true) === false) {
            return;
        }

        $this->openNewEpisodes($ledger, $settings);
    }

    /**
     * Close episodes whose integration has reported a NEWER run and is no longer
     * overdue.
     *
     * "No longer in overdue()" alone is NOT recovery: an identity also leaves that
     * set by having its cadence disarmed (expected_next_at set to NULL), which
     * means nothing will retry it — the opposite of recovery. So both conditions
     * are required: a strictly newer run AND a state that is not Overdue/NoCadence.
     *
     * @param  \Illuminate\Support\Collection<string, \Vctrs\Plugins\VbIntegrationHealth\Support\IntegrationHealthRow>  $rows
     */
    private function closeRecoveredEpisodes(EscalationLedger $ledger, $rows): void
    {
        foreach ($ledger->openEpisodes() as $key => $episode) {
            $row = $rows->get($key);

            if ($row === null || $row->startedAt === null) {
                continue;
            }

            $hasNewerRun = $row->startedAt->greaterThan(
                CarbonImmutable::parse($episode->episode_started_at)
            );

            $recovered = $hasNewerRun
                && $row->state !== HealthState::Overdue
                && $row->state !== HealthState::NoCadence;

            if (! $recovered) {
                continue;
            }

            $ledger->resolveEpisode($episode);

            $this->announce(
                $episode->integration_type,
                $episode->target_ref,
                'integration.recovered',
                sprintf(
                    '%s is reporting again.',
                    $this->identityLabel($episode->integration_type, $episode->target_ref)
                ),
                'normal',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function openNewEpisodes(EscalationLedger $ledger, array $settings): void
    {
        $grace = (int) ($settings['graceSeconds'] ?? 600);

        foreach (app(IntegrationRunRecorder::class)->overdue($grace) as $run) {
            $integrationType = (string) $run->integration_type;
            $targetRef = (string) ($run->target_ref ?? '');

            $episodeStartedAt = $run->expected_next_at !== null
                ? CarbonImmutable::parse($run->expected_next_at)
                : CarbonImmutable::now();

            // Returns null when an episode is already open — already escalated.
            if ($ledger->openEpisode($integrationType, $targetRef, $episodeStartedAt) === null) {
                continue;
            }

            $label = $this->identityLabel($integrationType, $targetRef);

            // NOTE: identity + timing only. error_message and stats are NEVER
            // included — core's sweep withholds both deliberately and error_message
            // is unaudited free-form provider text.
            event(new TaskRequested(
                pluginNamespace: self::SLUG,
                tenantType: (string) $this->tenantType,
                tenantId: (string) $this->tenantId,
                requestedBy: 'system',
                title: sprintf('Integration has gone silent: %s', $label),
                description: sprintf(
                    '%s has not reported since %s and is past its expected schedule. '
                    .'Check the Integration Health board for details.',
                    $label,
                    $episodeStartedAt->toIso8601String(),
                ),
                priority: (string) ($settings['escalationPriority'] ?? 'normal'),
                department: $settings['escalationDepartment'] ?? null,
            ));

            $this->announce(
                $integrationType,
                $targetRef,
                'integration.silent',
                sprintf('%s has gone silent.', $label),
                'high',
            );
        }
    }

    private function announce(
        string $integrationType,
        string $targetRef,
        string $eventType,
        string $summary,
        string $priority,
    ): void {
        event(new FeedEventRequested(
            tenantType: (string) $this->tenantType,
            tenantId: (string) $this->tenantId,
            actorType: 'system',
            actorId: 'system',
            sourceType: 'integration',
            sourceId: EscalationLedger::identityKey($integrationType, $targetRef),
            pluginNamespace: self::SLUG,
            eventType: $eventType,
            summary: $summary,
            priority: $priority,
        ));
    }

    /**
     * A human-readable identity. target_ref is an opaque UUID in every known
     * writer and no sanctioned seam resolves it to a name, so it is shortened
     * rather than expanded.
     */
    private function identityLabel(string $integrationType, string $targetRef): string
    {
        if ($targetRef === '') {
            return $integrationType;
        }

        return $integrationType.' ('.substr($targetRef, 0, 8).')';
    }
}
```

- [ ] **Step 4: Run the tests to verify they pass**

```bash
bash scripts/test-in-app.sh
```

Expected: all `SweepIntegrationHealthJobTest` cases PASS.

- [ ] **Step 5: Prove the core firewall holds**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
```

Expected: EMPTY output.

- [ ] **Step 6: Commit**

```bash
git add -A
git commit -m "feat: wire the per-tenant silence sweep

Escalates via core's rc3-deployed per-tenant overdue(), never the rc4-only
cross-tenant method. Recovery requires a strictly newer run AND a non-overdue,
non-disarmed state, so a merely disarmed cadence does not read as recovery."
```

---

### Task 5: HTTP surface and widget resolver

**Files:**
- Modify: `src/Http/Controllers/BoardController.php`
- Modify: `src/routes.php`
- Modify: `src/VbIntegrationHealthServiceProvider.php`
- Test: `tests/BoardEndpointTest.php`

**Interfaces:**
- Consumes: `IntegrationHealthReader`, `IntegrationHealthRow::toArray()`, `HealthState::needsAttention()` (Task 2).
- Produces: `GET /api/v1/vb-integration-health/board` → `ApiResponse::success(['rows' => [...], 'coverage' => [...]])`; `GET /api/v1/vb-integration-health/summary` → `ApiResponse::success(['needsAttention' => int, 'total' => int])`. Both gated `can:vb-integration-health.board.read.rooftop`.

- [ ] **Step 1: Write the failing test**

Create `tests/BoardEndpointTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\IntegrationRun;
use App\Support\Integration\IntegrationRunStatus;

it('returns the roster in the ApiResponse envelope', function () {
    IntegrationRun::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'conn-1',
        'status' => IntegrationRunStatus::Succeeded,
        'started_at' => now()->subMinutes(5),
        'finished_at' => now()->subMinutes(5),
        'expected_next_at' => now()->addHour(),
    ]);

    $response = $this->getJson('/api/v1/vb-integration-health/board');

    $response->assertOk()
        ->assertJsonStructure(['traceId', 'status', 'data' => ['rows', 'coverage']]);

    expect($response->json('data.rows.0.integrationType'))->toBe('oauth_token_refresh')
        ->and($response->json('data.rows.0.state'))->toBe('healthy');
});

it('never returns error_message or stats', function () {
    IntegrationRun::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'conn-1',
        'status' => IntegrationRunStatus::Failed,
        'started_at' => now()->subMinutes(5),
        'finished_at' => now()->subMinutes(5),
        'expected_next_at' => now()->addHour(),
        'error_message' => 'provider said: leaked-secret-token',
        'stats' => ['internal' => 'do-not-leak'],
    ]);

    $body = $this->getJson('/api/v1/vb-integration-health/board')->getContent();

    expect($body)->not->toContain('leaked-secret-token')
        ->and($body)->not->toContain('do-not-leak')
        ->and($body)->not->toContain('error_message')
        ->and($body)->not->toContain('stats');
});

it('summarises how many integrations need attention', function () {
    IntegrationRun::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'overdue-one',
        'status' => IntegrationRunStatus::Succeeded,
        'started_at' => now()->subHours(3),
        'finished_at' => now()->subHours(3),
        'expected_next_at' => now()->subHours(2),
    ]);
    IntegrationRun::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'healthy-one',
        'status' => IntegrationRunStatus::Succeeded,
        'started_at' => now()->subMinutes(5),
        'finished_at' => now()->subMinutes(5),
        'expected_next_at' => now()->addHour(),
    ]);

    $response = $this->getJson('/api/v1/vb-integration-health/summary');

    $response->assertOk();
    expect($response->json('data.needsAttention'))->toBe(1)
        ->and($response->json('data.total'))->toBe(2);
});

it('reports coverage limits so an empty board is not read as all-healthy', function () {
    $coverage = $this->getJson('/api/v1/vb-integration-health/board')->json('data.coverage');

    expect($coverage['monitoredCount'])->toBe(0)
        ->and($coverage['requiresRecordedRun'])->toBeTrue();
});
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
bash scripts/test-in-app.sh
```

Expected: FAIL with 404 — the routes are not registered yet.

- [ ] **Step 3: Implement the controller**

Replace `src/Http/Controllers/BoardController.php` in full:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Http\Controllers;

use App\Plugins\PluginSettings;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Vctrs\Plugins\VbIntegrationHealth\Support\IntegrationHealthReader;
use Vctrs\Plugins\VbIntegrationHealth\Support\IntegrationHealthRow;

/**
 * Read-only health board.
 *
 * Responses carry identity, status and timing ONLY. error_message and stats are
 * structurally absent — IntegrationHealthRow has no field for either — mirroring
 * core's health sweep, which withholds both deliberately (test-enforced).
 */
class BoardController
{
    public function index(): JsonResponse
    {
        $rows = $this->rows();

        return ApiResponse::success([
            'rows' => $rows->map(fn (IntegrationHealthRow $row) => $row->toArray())->values()->all(),
            'coverage' => [
                'monitoredCount' => $rows->count(),
                // Surfaced so the UI can state the limitation rather than implying
                // full coverage: an integration that has never run, or that never
                // declared a cadence, is invisible to core and therefore to us.
                'requiresRecordedRun' => true,
            ],
        ]);
    }

    public function summary(): JsonResponse
    {
        $rows = $this->rows();

        return ApiResponse::success([
            'needsAttention' => $rows->filter(fn (IntegrationHealthRow $r) => $r->state->needsAttention())->count(),
            'total' => $rows->count(),
        ]);
    }

    /** @return Collection<int, IntegrationHealthRow> */
    private function rows(): Collection
    {
        $settings = app(PluginSettings::class)->resolve('vb-integration-health');

        return (new IntegrationHealthReader(
            (int) ($settings['graceSeconds'] ?? 600),
            (int) ($settings['stuckAfterHours'] ?? 6),
        ))->rows();
    }
}
```

- [ ] **Step 4: Register the routes**

Replace the `->group(function () { ... });` body in `src/routes.php` with:

```php
    ->group(function () {
        Route::get('/board', [BoardController::class, 'index'])
            ->middleware('can:vb-integration-health.board.read.rooftop')
            ->name('board');

        Route::get('/summary', [BoardController::class, 'summary'])
            ->middleware('can:vb-integration-health.board.read.rooftop')
            ->name('summary');
    });
```

Add the import below the existing `use Illuminate\Support\Facades\Route;` line:

```php
use Vctrs\Plugins\VbIntegrationHealth\Http\Controllers\BoardController;
```

- [ ] **Step 5: Implement the widget resolver**

Replace the `widgets()` method in `src/VbIntegrationHealthServiceProvider.php` with:

```php
    public function widgets(): array
    {
        return [
            'vb-integration-health.needsAttention' => [
                'vb-integration-health.board.read.rooftop',
                function (): array {
                    $settings = app(\App\Plugins\PluginSettings::class)->resolve('vb-integration-health');

                    $count = (new Support\IntegrationHealthReader(
                        (int) ($settings['graceSeconds'] ?? 600),
                        (int) ($settings['stuckAfterHours'] ?? 6),
                    ))->rows()
                        ->filter(fn (Support\IntegrationHealthRow $r) => $r->state->needsAttention())
                        ->count();

                    return [
                        'type' => 'metric',
                        'payload' => [
                            'label' => 'Integrations needing attention',
                            'value' => $count,
                        ],
                    ];
                },
            ],
        ];
    }
```

- [ ] **Step 6: Run the tests to verify they pass**

```bash
bash scripts/test-in-app.sh
```

Expected: all `BoardEndpointTest` cases PASS.

- [ ] **Step 7: Prove the core firewall holds**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
```

Expected: EMPTY output.

- [ ] **Step 8: Commit**

```bash
git add -A
git commit -m "feat: add board and summary endpoints plus the widget resolver

Both routes gated on board.read.rooftop. Responses carry identity and timing
only; error_message and stats are structurally absent from the row DTO. Coverage
metadata ships so the UI can state its limits rather than imply full coverage."
```

---

### Task 6: The board UI

**Files:**
- Create: `ui/labels.ts`
- Modify: `ui/entry.tsx`
- Test: `ui/__tests__/board.test.tsx`
- Modify: `ui/__tests__/entry.test.tsx` (only if the scaffold test asserts placeholder copy this task removes)

**Interfaces:**
- Consumes: `GET /api/v1/vb-integration-health/board` shape from Task 5.
- Produces: `ui/labels.ts` exporting `INTEGRATION_LABELS: Record<string, string>`, `labelFor(type: string): string`, `STATE_LABELS: Record<string, string>`, and `formatOverdue(seconds: number | null): string`.

The UI never imports React — the host injects it at mount. Keep that contract.

- [ ] **Step 1: Write the failing test**

Create `ui/__tests__/board.test.tsx`:

```tsx
import { describe, expect, it } from 'vitest';
import { formatOverdue, labelFor, STATE_LABELS } from '../labels';

describe('labelFor', () => {
  it('maps every known writer to a friendly label', () => {
    expect(labelFor('oauth_token_refresh')).toBe('OAuth token refresh');
    expect(labelFor('context_syndication')).toBe('Context syndication');
    expect(labelFor('inventory_feed_poll')).toBe('Inventory feed poll');
  });

  it('falls back to the raw type for an unknown writer', () => {
    expect(labelFor('some_future_writer')).toBe('some_future_writer');
  });
});

describe('STATE_LABELS', () => {
  it('names every state the API can return', () => {
    for (const state of ['healthy', 'running', 'failing', 'overdue', 'stuck', 'no_cadence']) {
      expect(STATE_LABELS[state]).toBeTruthy();
    }
  });

  it('does not call an unmonitored integration healthy', () => {
    expect(STATE_LABELS.no_cadence.toLowerCase()).not.toContain('healthy');
  });
});

describe('formatOverdue', () => {
  it('returns an empty string when not overdue', () => {
    expect(formatOverdue(null)).toBe('');
  });

  it('formats minutes, hours and days', () => {
    expect(formatOverdue(120)).toBe('2m');
    expect(formatOverdue(7200)).toBe('2h');
    expect(formatOverdue(172800)).toBe('2d');
  });
});
```

- [ ] **Step 2: Run the test to verify it fails**

```bash
npm run test
```

Expected: FAIL — `Cannot find module '../labels'`.

- [ ] **Step 3: Write the labels module**

Create `ui/labels.ts`:

```ts
// target_ref is an opaque UUID in every known writer (an OAuth connection id, a
// syndication destination id, a feed source id) and no sanctioned core seam
// resolves it to a human name. So we make the TYPE readable and leave the ref
// short + copyable rather than inventing a name we cannot verify.
export const INTEGRATION_LABELS: Record<string, string> = {
  oauth_token_refresh: 'OAuth token refresh',
  context_syndication: 'Context syndication',
  inventory_feed_poll: 'Inventory feed poll',
};

export function labelFor(type: string): string {
  return INTEGRATION_LABELS[type] ?? type;
}

// "No cadence" deliberately does NOT read as healthy: the integration reported
// but declared no schedule, so nothing is watching it.
export const STATE_LABELS: Record<string, string> = {
  healthy: 'Healthy',
  running: 'Running',
  failing: 'Last run failed',
  overdue: 'Overdue',
  stuck: 'Stuck',
  no_cadence: 'No schedule declared',
};

export function formatOverdue(seconds: number | null): string {
  if (seconds === null || seconds <= 0) return '';
  if (seconds < 3600) return `${Math.floor(seconds / 60)}m`;
  if (seconds < 86400) return `${Math.floor(seconds / 3600)}h`;
  return `${Math.floor(seconds / 86400)}d`;
}
```

- [ ] **Step 4: Run the test to verify it passes**

```bash
npm run test
```

Expected: PASS.

- [ ] **Step 5: Render the board**

Replace the `App()` component body in `ui/entry.tsx` so it fetches the board and renders rows, the coverage footer, and an honest empty state. Keep the existing `mount`/`host` scaffolding and the `api` client already declared at module scope.

```tsx
    function App() {
      const [rows, setRows] = React.useState<any[]>([]);
      const [coverage, setCoverage] = React.useState<any>(null);
      const [error, setError] = React.useState<string | null>(null);
      const [loading, setLoading] = React.useState(true);

      React.useEffect(() => {
        apiGet(api, '/board')
          .then((data: any) => {
            setRows(data.rows ?? []);
            setCoverage(data.coverage ?? null);
          })
          .catch(() => setError('Could not load the integration health board.'))
          .finally(() => setLoading(false));
      }, []);

      if (loading) return <p>Loading integration health…</p>;
      if (error) return <p role="alert">{error}</p>;

      return (
        <div>
          <h1>Integration Health</h1>

          {rows.length === 0 ? (
            // NOT "all healthy" — an empty board means nothing has reported yet,
            // which is a very different fact.
            <p>No integrations have reported yet.</p>
          ) : (
            <table>
              <thead>
                <tr>
                  <th>Integration</th>
                  <th>Reference</th>
                  <th>Status</th>
                  <th>Last run</th>
                  <th>Next due</th>
                  <th>Overdue by</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <tr key={`${row.integrationType}|${row.targetRef}`}>
                    <td>{labelFor(row.integrationType)}</td>
                    <td>
                      {row.targetRef ? (
                        <button
                          type="button"
                          title={row.targetRef}
                          onClick={() => navigator.clipboard?.writeText(row.targetRef)}
                        >
                          {row.targetRef.slice(0, 8)}
                        </button>
                      ) : (
                        '—'
                      )}
                    </td>
                    <td>{STATE_LABELS[row.state] ?? row.state}</td>
                    <td>{row.startedAt ? new Date(row.startedAt).toLocaleString() : '—'}</td>
                    <td>{row.expectedNextAt ? new Date(row.expectedNextAt).toLocaleString() : '—'}</td>
                    <td>{formatOverdue(row.overdueSeconds)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}

          {coverage?.requiresRecordedRun && (
            <p>
              Only integrations that have reported at least once and declared a schedule can
              appear here. An integration that has never run is not visible to this board.
            </p>
          )}
        </div>
      );
    }
```

Add the import at the top of `ui/entry.tsx`, below the existing `client` import:

```ts
import { formatOverdue, labelFor, STATE_LABELS } from './labels';
```

- [ ] **Step 6: Run the UI tests and the build**

```bash
npm run test && npm run build
```

Expected: tests PASS and the build writes `dist/entry.js`. If the scaffold's `ui/__tests__/entry.test.tsx` asserts placeholder copy that Step 5 removed, update that assertion to match the real heading — do not delete the test.

- [ ] **Step 7: Prove the core firewall holds**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
```

Expected: EMPTY output.

- [ ] **Step 8: Commit**

```bash
git add -A
git commit -m "feat: render the health board UI

Friendly type labels with a short copyable target_ref, since no seam resolves
the opaque UUID. Empty state reads 'nothing has reported yet' rather than 'all
healthy', and a coverage footer states the never-ran blind spot."
```

---

### Task 7: Documentation and the full release-readiness gate

**Files:**
- Modify: `README.md`
- Modify: `CHANGELOG.md`

**Interfaces:**
- Consumes: everything.
- Produces: no code API.

- [ ] **Step 1: Write the README**

Replace `README.md` with content covering, in this order: what the plugin does; the explicit statement that core owns detection and this plugin is the surface; the six health states and what each means; the coverage limitation (never-ran integrations are invisible); the deploy caveat (only `oauth_token_refresh` is armed on rc3, so the board is near-empty until rc4 deploys the context-hub and inventory-hub writers); the settings and what they do; the permission keys; and how to run the test gate.

The deploy caveat must be stated plainly, not buried — a near-empty board in production is expected behaviour right now, and an operator who does not know that will file it as a bug.

- [ ] **Step 2: Update the CHANGELOG**

Add an `## [0.1.0] - 2026-08-17` entry summarising: health board over core's integration runs; six derived states including display-only Stuck; per-tenant silence sweep with once-per-episode escalation; task + feed-event escalation; FORCE-RLS episode ledger.

- [ ] **Step 3: Run the FULL gate**

Run all three, whole-suite, in order. Never per-file.

```bash
bash scripts/test-in-app.sh
```

```bash
npm run test
```

```bash
npm run build
```

Expected: Pest fully green including `SignedInstallBootTest` and `SigningByteCompatTest`; vitest green; build writes `dist/entry.js`.

- [ ] **Step 4: Verify RLS coverage independently**

The core "RLS isolation" tests run on a SUPERUSER connection where Postgres RLS is bypassed, so a green isolation test proves the Eloquent `TenantScope`, NOT live RLS. Confirm real RLS separately:

```bash
cd /home/carmelo/Work/VCTRS/vctrbase-php && docker compose exec -T postgres psql -U postgres -d vctrs_test_vb_integration_health -c "SELECT relname, relrowsecurity, relforcerowsecurity, pg_get_userbyid(relowner) AS owner FROM pg_class WHERE relname = 'vb_integration_health_escalations';"
```

Expected: one row, `relrowsecurity = t`, `relforcerowsecurity = t`, `owner = postgres`.

- [ ] **Step 5: Prove the core firewall holds**

```bash
git -C /home/carmelo/Work/VCTRS/vctrbase-php status --porcelain
```

Expected: EMPTY output.

- [ ] **Step 6: Commit**

```bash
git add -A
git commit -m "docs: README and changelog for 0.1.0

States the rc4 deploy caveat plainly — a near-empty board on the current host is
expected, not a bug."
```

- [ ] **Step 7: HALT**

Do NOT merge, push, tag, publish, or submit to the marketplace. Report completion with: the gate output, the core-firewall proof, the rc4 deploy caveat, and any deferred items.

---

## Self-Review

**Spec coverage:** Read model → Task 2. Six states incl. display-only Stuck → Task 2. Ledger + FORCE-RLS + partial unique index + `target_ref` default → Task 1. Sweep, once-per-episode, re-fire on re-break, disarm-is-not-recovery → Task 4. `TaskRequested` + `FeedEventRequested` on silence and recovery → Task 4. Privacy (no `error_message`/`stats`) → enforced structurally in Task 2, asserted in Tasks 2, 4, 5. HTTP board + summary → Task 5. Widget → Task 5. UI labels, copyable ref, empty state, coverage footer → Task 6. Harness pinning + committed pre-migrate → Task 1. Deploy caveat → Task 7. Core firewall → every task.

**Type consistency:** `HealthState`, `IntegrationHealthRow` (property names match `toArray()` keys and the UI's field reads), `IntegrationHealthReader::rows()`, `EscalationLedger::{openEpisode,openEpisodes,resolveEpisode,identityKey}` are defined in Tasks 2-3 and consumed with identical signatures in Tasks 4-6. The identity key is produced by `EscalationLedger::identityKey()` — amended to `json_encode([$type, $ref])`, see Task 3 — and used consistently by the ledger, the sweep's row lookup, and the feed event's `sourceId`. Callers must invoke it rather than reproducing the format.

**Known deviation from the design doc:** the design named `escalationDepartment`/`escalationPriority` as settings; the plan wires both into `TaskRequested` (`department`, `priority`) and leaves `assignedTo` null, since no sanctioned seam resolves a department to an assignee. Assignment is the tasks plugin's job.
