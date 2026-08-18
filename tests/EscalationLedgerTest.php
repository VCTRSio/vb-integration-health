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

    // The literal pins the on-the-wire format, not just "some key": this string
    // is also the FeedEventRequested sourceId, so changing it is a contract
    // change, and a Postgres text column has to be able to hold it (no NULs).
    expect($open->keys()->all())->toBe(['["oauth_token_refresh","conn-1"]']);
});

it('pins the escaping of the identity key, not merely its shape', function () {
    // The assertion above uses values with NOTHING escapable in them, so it pins
    // the JSON shape but not the ENCODER FLAGS. json_encode escapes `/` as `\/` by
    // default; adding JSON_UNESCAPED_SLASHES (or JSON_PRETTY_PRINT, or a swap to a
    // different encoder) would silently rewrite every persisted sourceId and every
    // openEpisodes() key while leaving that test green.
    //
    // A `/` is not contrived: target_ref is copied unvalidated off integration_runs
    // and a URL-shaped or path-shaped ref is entirely plausible from a future writer.
    $ledger = vbIntegrationHealthEscalationLedger();
    $ledger->openEpisode('webhook_delivery', 'https://example.test/hooks/9', CarbonImmutable::now());

    expect(EscalationLedger::identityKey('webhook_delivery', 'https://example.test/hooks/9'))
        ->toBe('["webhook_delivery","https:\/\/example.test\/hooks\/9"]')
        // And the SAME string is what the ledger keys by, so the wire format and
        // the lookup key cannot drift apart.
        ->and($ledger->openEpisodes()->keys()->all())
        ->toBe(['["webhook_delivery","https:\/\/example.test\/hooks\/9"]']);
});

it('produces distinct identity keys for pairs that a separator would collide', function () {
    // ('oauth|x', 'y') and ('oauth', 'x|y') both flatten to `oauth|x|y` under a
    // `|` join. Nothing validates either column — both are copied straight off
    // integration_runs — so `|` is not structurally excluded from target_ref.
    expect(EscalationLedger::identityKey('oauth|x', 'y'))
        ->not->toBe(EscalationLedger::identityKey('oauth', 'x|y'));
});

it('keeps both colliding identities in openEpisodes', function () {
    // The consequence of a non-injective key, and the reason it matters. The
    // database keeps both rows either way (its index is on the two columns
    // separately); it is keyBy() that silently drops one — and a dropped open
    // episode is never resolved, so it blocks that identity from ever earning
    // another task on a re-break.
    $ledger = vbIntegrationHealthEscalationLedger();
    $ledger->openEpisode('oauth|x', 'y', CarbonImmutable::now());
    $ledger->openEpisode('oauth', 'x|y', CarbonImmutable::now());

    $open = $ledger->openEpisodes();

    $first = EscalationLedger::identityKey('oauth|x', 'y');
    $second = EscalationLedger::identityKey('oauth', 'x|y');

    expect($open)->toHaveCount(2)
        ->and($open->get($first)?->target_ref)->toBe('y')
        ->and($open->get($second)?->target_ref)->toBe('x|y');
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
    // swallows exactly this exception — but it IS wrapped in a transaction of
    // its own. Postgres aborts the whole transaction on a constraint violation,
    // so a bare create here would leave the enclosing DatabaseTransactions
    // transaction poisoned and any later query in this test would die with
    // 25P02. The savepoint confines it; the count assertion below both proves
    // that and keeps the file safe for the next assertion someone appends.
    $ledger = vbIntegrationHealthEscalationLedger();
    $ledger->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now());

    $code = null;
    $message = '';

    try {
        IntegrationHealthEscalation::query()->getConnection()->transaction(
            fn () => IntegrationHealthEscalation::create([
                'integration_type' => 'oauth_token_refresh',
                'target_ref' => 'conn-1',
                'episode_started_at' => now(),
            ])
        );
    } catch (QueryException $e) {
        $code = $e->getCode();
        $message = $e->getMessage();
    }

    // The index NAME is pinned too: openEpisode() matches it alongside the
    // SQLSTATE so a future second unique constraint on this table cannot be
    // laundered into "already escalated". If Postgres ever stopped naming the
    // violated constraint, that matcher would stop matching and escalation
    // would start throwing — this assertion is what would say why.
    expect($code)->toBe('23505')
        ->and($message)->toContain('_one_open_episode')
        ->and(IntegrationHealthEscalation::count())->toBe(1);
});

it('re-throws a query exception that is not the one-open-episode violation', function () {
    // The stated safety property of openEpisode()'s catch: it swallows ONLY the
    // partial index's violation. integration_type is varchar(255), so an
    // over-long value raises SQLSTATE 22001 — a real fault, which must surface
    // rather than be reported as "an episode is already open" (which would make
    // the sweep silently stop escalating for that identity, forever).
    $ledger = vbIntegrationHealthEscalationLedger();

    $caught = null;

    try {
        $ledger->openEpisode(str_repeat('x', 300), 'conn-1', CarbonImmutable::now());
    } catch (QueryException $e) {
        $caught = $e;
    }

    // The count runs AFTER the propagated exception on purpose: openEpisode()
    // must confine a re-thrown failure to its savepoint just as carefully as a
    // swallowed one, or the caller's transaction is poisoned on the way out.
    expect($caught)->toBeInstanceOf(QueryException::class)
        ->and($caught->getCode())->not->toBe('23505')
        ->and(IntegrationHealthEscalation::count())->toBe(0);
});

it('keeps the original resolved_at when an episode is resolved twice', function () {
    // resolved_at records when the integration actually recovered. A second
    // sweep (or a re-run tick) calling resolveEpisode() again must not overwrite
    // it with a later "now" and lose that.
    //
    // The episode is set up as resolved an hour ago rather than by calling
    // resolveEpisode() twice in a row: both calls would stamp the same wall
    // clock second, and a datetime column cannot tell them apart, so an
    // overwrite would pass unnoticed. An hour's gap makes it visible.
    $ledger = vbIntegrationHealthEscalationLedger();
    $episode = $ledger->openEpisode('oauth_token_refresh', 'conn-1', CarbonImmutable::now()->subDay());
    $episode->resolved_at = CarbonImmutable::now()->subHour();
    $episode->save();

    $recoveredAt = $episode->resolved_at;

    $ledger->resolveEpisode($episode);

    expect($episode->resolved_at->equalTo($recoveredAt))->toBeTrue()
        ->and($episode->fresh()->resolved_at->equalTo($recoveredAt))->toBeTrue();
});
