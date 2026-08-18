<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Support;

use App\Support\Integration\IntegrationRunRecorder;
use App\Support\Integration\IntegrationRunStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The full-roster read model behind the health board.
 *
 * Core's IntegrationRunRecorder::overdue() returns ONLY the broken rows, so it
 * cannot render a board — there are no healthy rows and no "last succeeded 4
 * minutes ago". Core's latestPerIdentity() answers that wider question: the
 * latest run per (integration_type, target_ref), with no cadence or status
 * filter, fenced to the current tenant by BelongsToTenant's TenantScope (and by
 * Postgres RLS at runtime — the scope is the ONLY fence in the superuser test
 * harness). Both methods narrow the same shared query inside core, so they
 * cannot drift about what "the latest run" means.
 *
 * This class owns only the derivation: raw runs in, health states out. It reads
 * core through the seam and never touches App\Models directly — importing a core
 * Eloquent model would bypass the seam and trips tools/plugin-lint.php.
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
        // The seam's return order is explicitly NOT contractual — it falls out of
        // the subquery's DISTINCT ON sort — so this sort is load-bearing, not
        // redundant with anything core promises.
        return app(IntegrationRunRecorder::class)->latestPerIdentity()
            ->map(fn (object $run) => $this->toRow($run))
            ->sortBy([['integrationType', 'asc'], ['targetRef', 'asc']])
            ->values();
    }

    /**
     * Map one core run onto a board row.
     *
     * @param  object  $run  An \App\Models\IntegrationRun from the seam. Typed as
     *                       `object` deliberately: naming the model in a `use` would
     *                       bypass the seam boundary that tools/plugin-lint.php
     *                       enforces. These are HYDRATED models, so the casts core
     *                       declares are already applied — `status` arrives as an
     *                       IntegrationRunStatus enum and the timestamps as Carbon
     *                       instances, NOT as strings.
     */
    private function toRow(object $run): IntegrationHealthRow
    {
        $startedAt = $run->started_at?->toImmutable();
        $finishedAt = $run->finished_at?->toImmutable();
        $expectedNextAt = $run->expected_next_at?->toImmutable();
        $status = $run->status;

        $state = $this->deriveState($status, $startedAt, $expectedNextAt);

        // ONLY an Overdue row carries a duration. Inside the grace window a row is
        // deliberately not overdue, so a payload reading state=healthy alongside
        // "overdue by 5m" would contradict itself — and the board, the widget, and
        // every future consumer would each have to remember to suppress it.
        // Withholding it here keeps the one serialization boundary self-consistent.
        $overdueSeconds = $state === HealthState::Overdue && $expectedNextAt !== null
            ? now()->getTimestamp() - $expectedNextAt->getTimestamp()
            : null;

        return new IntegrationHealthRow(
            integrationType: $run->integration_type,
            // NULL collapses to '' so an identity has one stable key everywhere —
            // the board, the ledger, and the partial unique index all agree. The
            // seam confirms a NULL target_ref forms its own stable identity, so
            // cadence-less integrations are not silently merged or dropped.
            targetRef: $run->target_ref ?? '',
            state: $state,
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
     *
     * ASSUMPTION, load-bearing for 1–2: a NON-TERMINAL (running) row never carries an
     * armed expected_next_at. The non-terminal branch is checked FIRST, so if one ever
     * did, it would derive Running/Stuck while core's overdue() — which filters on
     * expected_next_at alone and ignores status — would return that same row as
     * overdue, and the board would contradict the escalation authority. This holds
     * because every known writer arms its cadence only on the terminal transition:
     * IntegrationRunRecorder::start() opens a run with status=running and NO
     * expected_next_at, and succeed()/fail() are what set it. A future writer that
     * armed a cadence at start() would break this precedence, not merely bend it.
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
