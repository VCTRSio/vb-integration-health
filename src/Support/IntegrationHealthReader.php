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
