<?php

declare(strict_types=1);

/**
 * The model half of the ledger contract: the two CORE tenant traits and the
 * datetime casts. Both traits are load-bearing, not stylistic —
 * HasStringUuid mints the uuid primary key in a `creating` hook and the
 * migration declares NO database default for it, so without the trait every
 * insert fails outright.
 */

use Vctrs\Plugins\VbIntegrationHealth\Models\IntegrationHealthEscalation;

require_once __DIR__.'/bootstrap.php';

it('mints a uuid key and stamps the tenant on create', function () {
    $user = pluginTestUser('rooftop_owner');
    $ctx = pluginBindTenant($user->id);

    $episode = IntegrationHealthEscalation::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'conn-1',
        'episode_started_at' => now(),
    ]);

    // HasStringUuid: no DB default exists, so a key here proves the trait ran.
    expect($episode->id)->toBeString()->not->toBeEmpty()
        ->and($episode->getIncrementing())->toBeFalse()
        ->and($episode->getKeyType())->toBe('string');

    // BelongsToTenant: the row is stamped from the bound TenantContext.
    expect($episode->tenant_type)->toBe($ctx->activeTenantType())
        ->and($episode->tenant_id)->toBe($ctx->activeTenantId());
});

it('casts the episode timestamps to Carbon', function () {
    pluginBindTenant(pluginTestUser('rooftop_owner')->id);

    $episode = IntegrationHealthEscalation::create([
        'integration_type' => 'inventory_feed',
        'target_ref' => 'feed-1',
        'episode_started_at' => '2026-08-17 09:00:00',
        'escalated_at' => '2026-08-17 09:15:00',
    ]);

    expect($episode->episode_started_at)->toBeInstanceOf(Illuminate\Support\Carbon::class)
        ->and($episode->escalated_at)->toBeInstanceOf(Illuminate\Support\Carbon::class)
        ->and($episode->resolved_at)->toBeNull();
});

it('fences reads to the active tenant', function () {
    $ctx = pluginBindTenant(pluginTestUser('rooftop_owner')->id);

    IntegrationHealthEscalation::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'conn-1',
        'episode_started_at' => now(),
    ]);

    // A different tenant sees none of it — TenantScope, not just RLS.
    pluginBindTenant(pluginTestUser('rooftop_owner')->id, (string) Illuminate\Support\Str::uuid());
    expect(IntegrationHealthEscalation::count())->toBe(0);

    // Back on the original tenant the row is visible again.
    pluginBindTenant($ctx->userId(), $ctx->activeTenantId());
    expect(IntegrationHealthEscalation::count())->toBe(1);
});
