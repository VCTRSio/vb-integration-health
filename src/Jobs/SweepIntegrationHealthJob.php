<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Jobs;

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use App\Plugins\PluginSettings;
use App\Plugins\Scheduling\PluginScheduledJob;
use App\Support\Integration\IntegrationRunRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Vctrs\Plugins\VbIntegrationHealth\Support\EscalationLedger;
use Vctrs\Plugins\VbIntegrationHealth\Support\HealthState;
use Vctrs\Plugins\VbIntegrationHealth\Support\IntegrationHealthReader;
use Vctrs\Plugins\VbIntegrationHealth\Support\IntegrationHealthRow;

/**
 * Per-tenant silence sweep: open an escalation episode for each newly-overdue
 * integration (task + feed event), and close episodes whose integration has
 * since reported a newer run. Offset from core's integrations:health-sweep so
 * the two do not contend.
 *
 * Author logic goes in run(), NOT handle(). The base class's handle()
 * re-establishes tenant context via SystemContext::runAsTenant() before
 * calling run(); overriding handle() breaks per-tenant execution.
 *
 * Escalation authority is core's IntegrationRunRecorder::overdue() — the
 * per-tenant method. overdueAcrossTenants() is deliberately NOT used: it is
 * cross-tenant, so it would escalate every OTHER tenant's silent integrations
 * into this tenant's task list and feed, once per tenant the sweep fans out to.
 *
 * Nothing here runs inside a sweep-wide transaction. openEpisode() leans on the
 * partial unique index and opens its own SAVEPOINT per insert; wrapping the tick
 * would leave a concurrent sweep blocked on this one's uncommitted row for the
 * rest of the tick rather than just for the insert.
 */
class SweepIntegrationHealthJob extends PluginScheduledJob
{
    private const SLUG = 'vb-integration-health';

    protected function run(): void
    {
        $settings = app(PluginSettings::class)->resolve(self::SLUG);

        $grace = (int) ($settings['graceSeconds'] ?? 600);
        $stuckAfterHours = (int) ($settings['stuckAfterHours'] ?? 6);
        $ledger = new EscalationLedger;

        // Snapshot of every identity's latest run — used to decide RECOVERY.
        $rows = (new IntegrationHealthReader($grace, $stuckAfterHours))->rows()
            ->keyBy(fn (IntegrationHealthRow $row) => EscalationLedger::identityKey(
                $row->integrationType,
                $row->targetRef,
            ));

        // Recovery is announced even when escalation is switched off: an episode
        // opened while it was on must still be closed, or the identity is
        // permanently barred from earning a task if escalation is switched back on.
        $recoveredKeys = $this->closeRecoveredEpisodes($ledger, $rows);

        if (($settings['escalationEnabled'] ?? true) === false) {
            return;
        }

        // THE TWO-CLOCK HAZARD. This tick reads the wall clock TWICE and the two
        // reads disagree: the roster snapshot above resolved now() when it derived
        // each row's state, and overdue() below resolves now() again to build its
        // own threshold. Between those two instants the clock moves.
        //
        // An identity whose expected_next_at falls INSIDE that gap is judged by both
        // halves, and they reach opposite verdicts on one continuous outage:
        //
        //   1. the snapshot says it is still within grace  → RECOVERED
        //      → the episode is resolved and `integration.recovered` is announced;
        //   2. overdue() says it is now past grace         → OVERDUE
        //      → the identity has no open episode any more (step 1 just closed it),
        //        so the partial unique index no longer blocks it, a FRESH episode
        //        opens and a SECOND TaskRequested fires.
        //
        // Net effect: the operator is told an integration recovered and then
        // immediately re-broke, and gets a duplicate task, for an outage that never
        // actually ended. The window is small but it is real, and it is widest
        // exactly when the roster is large (the gap is the roster query's own
        // duration) — i.e. on the busiest tenants.
        //
        // Fix: an identity resolved by THIS tick is not eligible to open a new
        // episode in the SAME tick. It stays escalatable on every later tick — by
        // then both halves see a clock past expected_next_at and agree.
        $this->openNewEpisodes($ledger, $settings, $grace, $recoveredKeys);
    }

    /**
     * Close episodes whose integration has genuinely RECOVERED.
     *
     * "No longer in overdue()" alone is NOT recovery: an identity also leaves that
     * set by having its cadence disarmed (expected_next_at set to NULL), which
     * means nothing will retry it — the opposite of recovery.
     *
     * So recovery requires two things: a strictly newer run, AND a state that
     * implies a TERMINAL run with an ARMED cadence. That second half is an
     * ALLOWLIST (Healthy, Failing) and must stay one — do NOT "simplify" it back
     * to a denylist over HealthState. HealthState has six cases, and the three it
     * excludes are each a way to leave overdue() WITHOUT recovering:
     *
     *   - NoCadence — terminal but nothing will retry it (the disarm hole).
     *   - Running   — a retry is still IN FLIGHT. Nothing has reported yet. If it
     *                 dies without arming a cadence the identity falls to
     *                 NoCadence, leaves overdue(), and can never earn a new
     *                 episode — after the operator was told it recovered.
     *   - Stuck     — a hung run. Same shape as Running, only worse.
     *   - Overdue   — a newer run that is itself already past grace. One
     *                 continuous outage; closing it here would resolve and
     *                 immediately re-open, earning a SECOND task for one outage.
     *
     * Failing IS recovery for this job's purpose: the run reached a terminal state
     * and armed a next attempt, so the integration is reporting and monitored. The
     * failure itself is the board's story to tell, not the silence sweep's.
     *
     * @param  Collection<string, IntegrationHealthRow>  $rows
     * @return array<string, true>  Identity keys resolved by THIS tick, as a set.
     *                              Returned (not discarded) so openNewEpisodes()
     *                              can skip them — see the two-clock hazard note
     *                              in run().
     */
    private function closeRecoveredEpisodes(EscalationLedger $ledger, Collection $rows): array
    {
        $recoveredKeys = [];

        foreach ($ledger->openEpisodes() as $key => $episode) {
            $row = $rows->get($key);

            if ($row === null || $row->startedAt === null) {
                continue;
            }

            $hasNewerRun = $row->startedAt->greaterThan(
                CarbonImmutable::parse($episode->episode_started_at)
            );

            $recovered = $hasNewerRun
                && ($row->state === HealthState::Healthy || $row->state === HealthState::Failing);

            if (! $recovered) {
                continue;
            }

            $ledger->resolveEpisode($episode);
            $recoveredKeys[$key] = true;

            $this->announce(
                $episode->integration_type,
                $episode->target_ref,
                'integration.recovered',
                sprintf(
                    '%s is reporting again.',
                    $this->identityLabel($episode->integration_type, $episode->target_ref)
                ),
                'normal',
            );
        }

        return $recoveredKeys;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, true>  $recoveredKeys  Identities this tick already
     *                                              resolved; see run()'s two-clock note.
     */
    private function openNewEpisodes(
        EscalationLedger $ledger,
        array $settings,
        int $grace,
        array $recoveredKeys = [],
    ): void {
        foreach (app(IntegrationRunRecorder::class)->overdue($grace) as $run) {
            $integrationType = (string) $run->integration_type;
            // NULL collapses to '' so an identity keys the same way here, in the
            // reader, and in the ledger's partial unique index.
            $targetRef = (string) ($run->target_ref ?? '');

            // Two-clock guard. This tick already announced this identity as
            // recovered, so re-escalating it HERE would report one continuous
            // outage as recovered-then-re-broken and mint a duplicate task. Skipping
            // only suppresses the SAME tick: if the integration really is still
            // silent, the next tick sees it consistently and escalates properly.
            if (isset($recoveredKeys[EscalationLedger::identityKey($integrationType, $targetRef)])) {
                continue;
            }

            $episodeStartedAt = $run->expected_next_at !== null
                ? CarbonImmutable::parse($run->expected_next_at)
                : CarbonImmutable::now();

            // Returns null when an episode is already open — already escalated.
            if ($ledger->openEpisode($integrationType, $targetRef, $episodeStartedAt) === null) {
                continue;
            }

            $label = $this->identityLabel($integrationType, $targetRef);

            // NOTE: identity + timing only. error_message and stats are NEVER
            // included — core's sweep withholds both deliberately and error_message
            // is unaudited free-form provider text.
            event(new TaskRequested(
                pluginNamespace: self::SLUG,
                tenantType: (string) $this->tenantType,
                tenantId: (string) $this->tenantId,
                requestedBy: 'system',
                title: sprintf('Integration has gone silent: %s', $label),
                // The timestamp is when the run was DUE (expected_next_at), not
                // when it last reported — say "due by", not "last reported at",
                // or an operator reads the outage as an hour shorter than it is.
                description: sprintf(
                    '%s was due to report by %s and has not. '
                    .'Check the Integration Health board for details.',
                    $label,
                    $episodeStartedAt->toIso8601String(),
                ),
                // Both settings are cast the same way, for the same reason: they
                // arrive from PluginSettings as `mixed` (a JSON round-trip through
                // data_json), and TaskRequested types them `string` / `?string`.
                // department keeps its null — an unset department means "no
                // department", and (string) null would send an empty one instead.
                priority: (string) ($settings['escalationPriority'] ?? 'normal'),
                department: isset($settings['escalationDepartment'])
                    ? (string) $settings['escalationDepartment']
                    : null,
            ));

            $this->announce(
                $integrationType,
                $targetRef,
                'integration.silent',
                sprintf('%s has gone silent.', $label),
                'high',
            );
        }
    }

    private function announce(
        string $integrationType,
        string $targetRef,
        string $eventType,
        string $summary,
        string $priority,
    ): void {
        event(new FeedEventRequested(
            tenantType: (string) $this->tenantType,
            tenantId: (string) $this->tenantId,
            actorType: 'system',
            actorId: 'system',
            sourceType: 'integration',
            // The identity key, NOT a short id: it is JSON over two unvalidated
            // varchar(255) columns, so it can run to ~517 characters (longer once
            // json_encode escapes). Deliberately not truncated — truncating would
            // re-introduce the collisions the key exists to avoid.
            sourceId: EscalationLedger::identityKey($integrationType, $targetRef),
            pluginNamespace: self::SLUG,
            eventType: $eventType,
            summary: $summary,
            priority: $priority,
        ));
    }

    /**
     * A human-readable identity. target_ref is an opaque UUID in every known
     * writer and no sanctioned seam resolves it to a name, so it is shortened
     * rather than expanded.
     */
    private function identityLabel(string $integrationType, string $targetRef): string
    {
        if ($targetRef === '') {
            return $integrationType;
        }

        return $integrationType.' ('.substr($targetRef, 0, 8).')';
    }
}
