<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Vctrs\Plugins\VbIntegrationHealth\Models\IntegrationHealthEscalation;
use Vctrs\Plugins\VbIntegrationHealth\Support\EscalationLedger;

require_once __DIR__.'/bootstrap.php';

/**
 * Bind a real TenantContext and hand back a ledger that writes into it.
 *
 * The binding is folded into the factory on purpose. Nothing binds a
 * TenantContext outside an HTTP request (core's ResolveTenantContext middleware),
 * and the ledger's tenant_type / tenant_id columns are NOT NULL, so a test that
 * merely did `new EscalationLedger` would die on the first insert with a 23502
 * not-null violation rather than exercising anything. It is also what gives
 * openEpisodes() a tenant to be fenced to.
 *
 * Prefixed and guarded, like vbIntegrationHealthLedger() in LedgerSchemaTest:
 * these files are rsynced into the host's shared test tree, where a bare
 * `ledger()` would be one sibling task away from a redeclare fatal.
 */
if (! function_exists('vbIntegrationHealthEscalationLedger')) {
    function vbIntegrationHealthEscalationLedger(): EscalationLedger
    {
        pluginBindTenant(pluginTestUser('rooftop_owner')->id);

        return new EscalationLedger;
    }
}

it('opens an episode and returns it', function () {
    $episode = vbIntegrationHealthEscalationLedger()
        ->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());

    expect($episode)->not->toBeNull()
        ->and($episode->integration_type)->toBe('oauth_token_refresh')
        ->and($episode->resolved_at)->toBeNull()
        ->and($episode->escalated_at)->not->toBeNull();
});

it('returns null instead of opening a second episode for the same identity', function () {
    $ledger = vbIntegrationHealthEscalationLedger();
    $ledger->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());

    $second = $ledger->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());

    // The count AFTER the rejected insert is the real assertion here: it only
    // runs if openEpisode() confined the unique violation to a savepoint. A bare
    // try/catch would leave the surrounding transaction aborted and this query
    // would die with 25P02 instead.
    expect($second)->toBeNull()
        ->and(IntegrationHealthEscalation::count())->toBe(1);
});

it('opens separate episodes for different identities', function () {
    $ledger = vbIntegrationHealthEscalationLedger();
    $ledger->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());
    $ledger->openEpisode('oauth_token_refresh', 'conn-2', CarbonImmutable::now());
    $ledger->openEpisode('inventory_feed_poll', 'conn-1', CarbonImmutable::now());

    expect(IntegrationHealthEscalation::count())->toBe(3);
});

it('opens a fresh episode after the previous one resolved', function () {
    $ledger = vbIntegrationHealthEscalationLedger();
    $first = $ledger->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now()->subDay());
    $ledger->resolveEpisode($first);

    $second = $ledger->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());

    expect($second)->not->toBeNull()
        ->and($second->id)->not->toBe($first->id)
        ->and(IntegrationHealthEscalation::count())->toBe(2);
});

it('indexes open episodes by identity key', function () {
    $ledger = vbIntegrationHealthEscalationLedger();
    $ledger->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());
    $resolved = $ledger->openEpisode('inventory_feed_poll', 'src-9', CarbonImmutable::now());
    $ledger->resolveEpisode($resolved);

    $open = $ledger->openEpisodes();

    expect($open->keys()->all())->toBe(['oauth_token_refresh|conn-1']);
});

it('treats an empty target_ref as a valid identity', function () {
    $ledger = vbIntegrationHealthEscalationLedger();
    $episode = $ledger->openEpisode('some_integration', '', CarbonImmutable::now());
    $second = $ledger->openEpisode('some_integration', '', CarbonImmutable::now());

    expect($episode)->not->toBeNull()
        ->and($second)->toBeNull();
});

it('reports a duplicate open episode as SQLSTATE 23505', function () {
    // Pins the exact value openEpisode() branches on. QueryException copies the
    // PDO SQLSTATE through as a *string*, and the whole "already escalated" path
    // hangs off `=== '23505'` — if that ever became an int, or a different code,
    // the ledger would re-throw and every sweep tick would blow up instead of
    // quietly skipping an episode that is already open. The tests above would
    // still catch it, but only as an inscrutable insert failure; this names it.
    //
    // The raw create is deliberately NOT routed through openEpisode(), which
    // swallows exactly this exception. It is also asserted LAST: an uncaught
    // constraint violation aborts the surrounding test transaction, so no query
    // may follow it (25P02).
    $ledger = vbIntegrationHealthEscalationLedger();
    $ledger->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());

    $code = null;

    try {
        IntegrationHealthEscalation::create([
            'integration_type' => 'oauth_token_refresh',
            'target_ref' => 'conn-1',
            'episode_started_at' => now(),
        ]);
    } catch (QueryException $e) {
        $code = $e->getCode();
    }

    expect($code)->toBe('23505');
});
