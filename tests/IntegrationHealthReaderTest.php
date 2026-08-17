<?php

declare(strict_types=1);

use App\Models\IntegrationRun;
use App\Support\Integration\IntegrationRunRecorder;
use App\Support\Integration\IntegrationRunStatus;
use Vctrs\Plugins\VbIntegrationHealth\Support\HealthState;
use Vctrs\Plugins\VbIntegrationHealth\Support\IntegrationHealthReader;

require_once __DIR__.'/bootstrap.php';

/**
 * Bind a real TenantContext for this test.
 *
 * NOT optional ceremony, and NOT supplied by any ambient hook: nothing binds a
 * TenantContext outside an HTTP request (core's ResolveTenantContext middleware),
 * so without this call BelongsToTenant's `creating` hook stamps nothing, and
 * integration_runs.tenant_type / tenant_id are NOT NULL — every seed would die on
 * the insert. It is also what gives the reader something to fence against: the
 * same TenantScope that fences core's overdue().
 *
 * Prefixed and guarded, like vbIntegrationHealthLedger() in LedgerSchemaTest:
 * these files are rsynced into the host's shared test tree, where a bare
 * `seedRun()` would be one sibling task away from a redeclare fatal.
 */
if (! function_exists('vbIntegrationHealthTenant')) {
    function vbIntegrationHealthTenant(): void
    {
        pluginBindTenant(pluginTestUser('rooftop_owner')->id);
    }
}

/**
 * Seed one run. Every field is explicit because the derived state depends on the
 * exact combination of status / finished_at / expected_next_at.
 */
if (! function_exists('vbIntegrationHealthSeedRun')) {
    function vbIntegrationHealthSeedRun(array $attributes = []): IntegrationRun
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
}

if (! function_exists('vbIntegrationHealthRows')) {
    function vbIntegrationHealthRows(int $grace = 0, int $stuckAfterHours = 6): Illuminate\Support\Collection
    {
        return (new IntegrationHealthReader($grace, $stuckAfterHours))->rows();
    }
}

it('reports a succeeded run with a future cadence as healthy', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun();

    expect(vbIntegrationHealthRows()->first()->state)->toBe(HealthState::Healthy);
});

it('reports a run past its expected_next_at as overdue', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun(['expected_next_at' => now()->subMinutes(30)]);

    $row = vbIntegrationHealthRows()->first();

    expect($row->state)->toBe(HealthState::Overdue)
        ->and($row->overdueSeconds)->toBeGreaterThan(1500);
});

it('honours the grace period before calling a run overdue', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun(['expected_next_at' => now()->subMinutes(5)]);

    expect(vbIntegrationHealthRows(grace: 3600)->first()->state)->toBe(HealthState::Healthy);
});

it('reports no overdue duration for a row still inside the grace window', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun(['expected_next_at' => now()->subMinutes(5)]);

    $row = vbIntegrationHealthRows(grace: 3600)->first();

    // Grace means "not overdue yet". A row reading Healthy while also carrying
    // "overdue by 5m" contradicts itself, and every consumer would have to
    // remember to suppress it — so the duration is withheld at the DTO instead.
    expect($row->state)->toBe(HealthState::Healthy)
        ->and($row->overdueSeconds)->toBeNull();
});

it('reports no overdue duration for a stuck row with no cadence', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun([
        'status' => IntegrationRunStatus::Running,
        'started_at' => now()->subHours(9),
        'finished_at' => null,
        'expected_next_at' => null,
    ]);

    $row = vbIntegrationHealthRows()->first();

    expect($row->state)->toBe(HealthState::Stuck)
        ->and($row->overdueSeconds)->toBeNull();
});

it('reports a failed run whose next attempt is not yet due as failing', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun([
        'status' => IntegrationRunStatus::Failed,
        'expected_next_at' => now()->addHour(),
    ]);

    expect(vbIntegrationHealthRows()->first()->state)->toBe(HealthState::Failing);
});

it('prefers overdue over failing when a failed run is also past due', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun([
        'status' => IntegrationRunStatus::Failed,
        'expected_next_at' => now()->subHour(),
    ]);

    expect(vbIntegrationHealthRows()->first()->state)->toBe(HealthState::Overdue);
});

it('reports a terminal run with no cadence as no_cadence', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun(['expected_next_at' => null]);

    expect(vbIntegrationHealthRows()->first()->state)->toBe(HealthState::NoCadence);
});

it('prefers no_cadence over failing for a failed run that armed no cadence', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun([
        'status' => IntegrationRunStatus::Failed,
        'expected_next_at' => null,
    ]);

    expect(vbIntegrationHealthRows()->first()->state)->toBe(HealthState::NoCadence);
});

it('reports a long-running run as stuck', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun([
        'status' => IntegrationRunStatus::Running,
        'started_at' => now()->subHours(9),
        'finished_at' => null,
        'expected_next_at' => null,
    ]);

    expect(vbIntegrationHealthRows()->first()->state)->toBe(HealthState::Stuck);
});

it('reports a recently started run as running, not stuck', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun([
        'status' => IntegrationRunStatus::Running,
        'started_at' => now()->subMinutes(2),
        'finished_at' => null,
        'expected_next_at' => null,
    ]);

    expect(vbIntegrationHealthRows()->first()->state)->toBe(HealthState::Running);
});

it('returns only the latest run per identity', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun(['started_at' => now()->subHours(3), 'expected_next_at' => now()->subHour()]);
    vbIntegrationHealthSeedRun(['started_at' => now()->subMinutes(2), 'expected_next_at' => now()->addHour()]);

    $rows = vbIntegrationHealthRows();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->state)->toBe(HealthState::Healthy);
});

it('treats a null target_ref as an empty string so identities are stable', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun(['target_ref' => null]);

    expect(vbIntegrationHealthRows()->first()->targetRef)->toBe('');
});

it('sorts rows by integration type then target ref', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun(['integration_type' => 'syndication', 'target_ref' => 'dest-1']);
    vbIntegrationHealthSeedRun(['integration_type' => 'oauth_token_refresh', 'target_ref' => 'conn-2']);
    vbIntegrationHealthSeedRun(['integration_type' => 'oauth_token_refresh', 'target_ref' => 'conn-1']);

    $keys = vbIntegrationHealthRows()
        ->map(fn ($r) => $r->integrationType.'/'.$r->targetRef)
        ->all();

    expect($keys)->toBe([
        'oauth_token_refresh/conn-1',
        'oauth_token_refresh/conn-2',
        'syndication/dest-1',
    ]);
});

it('fences rows to the active tenant', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun();

    // A different tenant sees none of it — the reader inherits TenantScope through
    // the Eloquent sub-select, which is the ONLY fence in the superuser harness.
    pluginBindTenant(pluginTestUser('rooftop_owner')->id, (string) Illuminate\Support\Str::uuid());

    expect(vbIntegrationHealthRows())->toHaveCount(0);
});

it('agrees with core overdue() about which identities are overdue', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun(['target_ref' => 'conn-overdue', 'expected_next_at' => now()->subHour()]);
    vbIntegrationHealthSeedRun(['target_ref' => 'conn-healthy', 'expected_next_at' => now()->addHour()]);
    vbIntegrationHealthSeedRun(['target_ref' => 'conn-nocadence', 'expected_next_at' => null]);

    $readerOverdue = vbIntegrationHealthRows()
        ->filter(fn ($r) => $r->state === HealthState::Overdue)
        ->pluck('targetRef')->sort()->values()->all();

    $coreOverdue = app(IntegrationRunRecorder::class)->overdue()
        ->map(fn ($r) => (string) $r->target_ref)->sort()->values()->all();

    expect($readerOverdue)->toBe($coreOverdue)
        // Pin the agreement to a NON-EMPTY set: two empty lists are also "equal",
        // so without this the assertion above would pass even if the reader
        // stopped deriving Overdue at all.
        ->and($readerOverdue)->toBe(['conn-overdue']);
});

it('never exposes error_message or stats', function () {
    vbIntegrationHealthTenant();
    vbIntegrationHealthSeedRun([
        'status' => IntegrationRunStatus::Failed,
        'error_message' => 'provider said: bad_token secret-value-here',
        'stats' => ['provider' => 'acme', 'internal' => 'do-not-leak'],
    ]);

    $encoded = json_encode(vbIntegrationHealthRows()->first()->toArray());

    expect($encoded)->not->toContain('secret-value-here')
        ->and($encoded)->not->toContain('do-not-leak')
        ->and($encoded)->not->toContain('error_message')
        ->and($encoded)->not->toContain('stats');
});
