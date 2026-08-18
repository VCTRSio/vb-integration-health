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
 * Uniqueness is enforced by the database (the partial unique index over the OPEN
 * rows), not by a read-then-write check here, so two sweeps racing on the same
 * tenant cannot both open an episode.
 */
final class EscalationLedger
{
    /** Postgres unique_violation — the partial index rejecting a second open episode. */
    private const UNIQUE_VIOLATION = '23505';

    /**
     * Suffix of the partial unique index name, as it appears in the Postgres
     * error text: ...violates unique constraint
     * "vb_integration_health_escalations_one_open_episode".
     */
    private const ONE_OPEN_EPISODE_INDEX = '_one_open_episode';

    /**
     * A collision-free key for one integration identity.
     *
     * JSON, not `type|ref`: neither column is validated or enum-backed (both are
     * copied straight off integration_runs), so a separator that can legally
     * occur INSIDE a value is not injective — ('oauth|x', 'y') and ('oauth',
     * 'x|y') would both key to `oauth|x|y`. The database keeps both rows (its
     * index is on the two columns separately), so the collision surfaces in
     * openEpisodes(), where keyBy() is last-write-wins: one open episode drops
     * out of the collection, is never resolved, stays open forever, and thereby
     * permanently blocks that identity from earning a task on its next re-break.
     *
     * json_encode escapes every byte that could act as a separator (a NUL comes
     * back as the six characters backslash-u-0-0-0-0), so the result is
     * injective AND safe to persist in a Postgres text column — which matters
     * because this key is also the FeedEventRequested sourceId. A raw NUL
     * separator would be injective too, but Postgres text cannot store it.
     */
    public static function identityKey(string $integrationType, string $targetRef): string
    {
        return json_encode([$integrationType, $targetRef], JSON_THROW_ON_ERROR);
    }

    /**
     * Open an episode, or return null if one is already open for this identity.
     *
     * The INSERT is allowed to fail: the partial unique index is the arbiter, and
     * catching its violation is what makes this safe under concurrency. Any other
     * QueryException is a real fault and re-thrown.
     *
     * The insert runs inside its own transaction so that a rejected one is
     * confined. Postgres aborts the WHOLE transaction on a constraint violation —
     * once the sweep wraps its tick in a transaction (and every test does, via
     * DatabaseTransactions), a bare try/catch would return null having silently
     * poisoned the caller's transaction, and the next statement would die with
     * SQLSTATE 25P02 far from the cause. Nested, this opens a SAVEPOINT and rolls
     * back only to it; unnested, it is a plain single-statement transaction.
     */
    public function openEpisode(
        string $integrationType,
        string $targetRef,
        CarbonImmutable $episodeStartedAt,
    ): ?IntegrationHealthEscalation {
        $connection = IntegrationHealthEscalation::query()->getConnection();

        try {
            return $connection->transaction(fn () => IntegrationHealthEscalation::create([
                'integration_type' => $integrationType,
                'target_ref' => $targetRef,
                'episode_started_at' => $episodeStartedAt,
                'escalated_at' => now(),
                'resolved_at' => null,
            ]));
        } catch (QueryException $e) {
            // An episode is already open for this identity: nothing to do.
            //
            // The index name is matched alongside the SQLSTATE on purpose. "Any
            // unique violation on this table" is only equivalent to "an episode
            // is already open" for as long as the partial index is the only
            // realistic unique constraint on it; the day a second one is added,
            // a bare SQLSTATE check would launder a real fault into
            // "already escalated" and the sweep would silently stop escalating.
            if ($e->getCode() === self::UNIQUE_VIOLATION
                && str_contains($e->getMessage(), self::ONE_OPEN_EPISODE_INDEX)) {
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

    /**
     * Mark an episode recovered, preserving an existing resolved_at.
     *
     * resolved_at is the record of when the integration actually recovered, so a
     * re-resolution must not overwrite it with a later "now" and lose the real
     * recovery time.
     *
     * The guard is NOT race protection, and must not be read as any. It tests the
     * IN-MEMORY model, so it only defends against re-resolving the SAME instance
     * (a re-run tick, or a second pass over one collection). Two concurrent sweeps
     * holding SEPARATE instances both read resolved_at as NULL and both write; the
     * later write wins and resolved_at drifts by however far apart the two sweeps
     * ran. Making this genuinely atomic would need a conditional UPDATE
     * (`WHERE resolved_at IS NULL`) rather than a read-then-save.
     *
     * That drift is tolerated deliberately: the blast radius is the accuracy of an
     * audit timestamp. It cannot cause re-escalation — the episode is resolved
     * either way, so the partial unique index frees the identity exactly once, and
     * a duplicate task would require a whole new episode to be opened.
     */
    public function resolveEpisode(IntegrationHealthEscalation $episode): void
    {
        if ($episode->resolved_at !== null) {
            return;
        }

        $episode->resolved_at = now();
        $episode->save();
    }
}
