<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

it('defaults target_ref to an empty string rather than null', function () {
    $default = DB::selectOne(
        "SELECT column_default, is_nullable FROM information_schema.columns
         WHERE table_name = ? AND column_name = 'target_ref'",
        [LEDGER]
    );

    expect($default->is_nullable)->toBe('NO')
        ->and($default->column_default)->toContain("''");
});
