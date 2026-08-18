<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The ledger table name.
 *
 * A function, NOT a global `const`: every plugin test file in this directory is
 * rsynced into the host's shared test tree, where a global unnamespaced constant
 * would be redeclared — and warn — the moment a sibling task reuses this pattern.
 * Guarded so requiring this file twice is safe.
 */
if (! function_exists('vbIntegrationHealthLedger')) {
    function vbIntegrationHealthLedger(): string
    {
        return 'vb_integration_health_escalations';
    }
}

it('enables and forces row level security on the ledger', function () {
    $ledger = vbIntegrationHealthLedger();

    $row = DB::selectOne(
        'SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ?',
        [$ledger]
    );

    expect($row)->not->toBeNull()
        ->and($row->relrowsecurity)->toBeTrue()
        ->and($row->relforcerowsecurity)->toBeTrue();
});

it('carries a tenant isolation policy whose PREDICATE actually fences the tenant', function () {
    // The policy's NAME proves nothing. Rewriting the body to `USING (true)` — the
    // total loss of tenant isolation — leaves the name intact, and tools/plugin-lint.php
    // is no backstop either: it is a substring check over the migration's SOURCE
    // TEXT, so it never sees what Postgres actually installed. This asserts the
    // predicate Postgres is enforcing, read back from the catalog.
    $ledger = vbIntegrationHealthLedger();

    $policy = DB::selectOne(
        'SELECT qual, with_check FROM pg_policies WHERE tablename = ? AND policyname = ?',
        [$ledger, $ledger.'_tenant_isolation']
    );

    expect($policy)->not->toBeNull();

    // Both halves are asserted. USING fences what a tenant can SEE; WITH CHECK
    // fences what it can WRITE. Postgres falls back to USING when WITH CHECK is
    // omitted, so a missing WITH CHECK is not a hole today — but it is an implicit
    // one, and pinning both is what makes a future divergence fail here.
    foreach (['qual' => $policy->qual, 'with_check' => $policy->with_check] as $half => $predicate) {
        expect($predicate)->not->toBeNull("policy is missing its {$half} predicate")
            // The three settings the fence is actually built out of. Losing
            // app.tenant_id alone would let every tenant read every row.
            ->and($predicate)->toContain('app.bypass_rls')
            ->and($predicate)->toContain('app.tenant_type')
            ->and($predicate)->toContain('app.tenant_id')
            // The columns are compared, not merely mentioned.
            ->and($predicate)->toContain('tenant_type')
            ->and($predicate)->toContain('tenant_id')
            // The specific catastrophic rewrite this test exists to catch.
            ->and(trim($predicate))->not->toBe('true');
    }
});

it('is owned by postgres', function () {
    $ledger = vbIntegrationHealthLedger();

    $owner = DB::selectOne(
        'SELECT pg_get_userbyid(relowner) AS owner FROM pg_class WHERE relname = ?',
        [$ledger]
    );

    expect($owner->owner)->toBe('postgres');
});

it('permits only one open episode per integration identity', function () {
    $ledger = vbIntegrationHealthLedger();
    $tenant = ['tenant_type' => 'rooftop', 'tenant_id' => (string) Str::uuid()];
    $identity = ['integration_type' => 'oauth_token_refresh', 'target_ref' => 'conn-1'];

    $insert = fn (?string $resolvedAt) => DB::table($ledger)->insert(array_merge($tenant, $identity, [
        'id' => (string) Str::uuid(),
        'episode_started_at' => now(),
        'escalated_at' => now(),
        'resolved_at' => $resolvedAt,
        'created_at' => now(),
        'updated_at' => now(),
    ]));

    $insert(null);

    // A RESOLVED episode for the same identity is fine — that is a past episode.
    // The index is partial (WHERE resolved_at IS NULL), so it does not see this row.
    expect($insert(now()->toDateTimeString()))->toBeTrue();

    // A second OPEN episode for the same identity must be rejected — even with a
    // resolved episode already present. Asserted LAST on purpose: the suite runs
    // inside a DatabaseTransactions transaction, and a constraint violation puts
    // Postgres into "current transaction is aborted", so any query after this one
    // would fail with 25P02 rather than exercising the schema.
    expect(fn () => $insert(null))->toThrow(Illuminate\Database\QueryException::class);
});

it('permits only one open episode when target_ref is omitted entirely', function () {
    // The composed invariant, and the whole reason target_ref is NOT NULL DEFAULT ''.
    // Postgres treats NULLs as DISTINCT in a unique index, so if an omitted
    // target_ref landed as NULL the partial index would never fire and an identity
    // with no target ref could accumulate unlimited open episodes. Neither the
    // "default exists" test nor the explicit-target_ref test above covers this: only
    // an insert that OMITS the column proves the default and the index compose.
    $ledger = vbIntegrationHealthLedger();
    $tenant = ['tenant_type' => 'rooftop', 'tenant_id' => (string) Str::uuid()];

    $insert = fn () => DB::table($ledger)->insert(array_merge($tenant, [
        'id' => (string) Str::uuid(),
        'integration_type' => 'webhook_delivery',
        // target_ref deliberately ABSENT — the column default has to supply ''.
        'episode_started_at' => now(),
        'escalated_at' => now(),
        'resolved_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]));

    expect($insert())->toBeTrue();

    // Asserted LAST — see the note above about 25P02 after a constraint violation.
    expect(fn () => $insert())->toThrow(Illuminate\Database\QueryException::class);
});

it('defaults target_ref to an empty string rather than null', function () {
    $default = DB::selectOne(
        "SELECT column_default, is_nullable FROM information_schema.columns
         WHERE table_name = ? AND column_name = 'target_ref'",
        [vbIntegrationHealthLedger()]
    );

    expect($default->is_nullable)->toBe('NO')
        ->and($default->column_default)->toContain("''");
});
