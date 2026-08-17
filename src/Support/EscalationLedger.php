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
            if ($e->getCode() === self::UNIQUE_VIOLATION) {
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
