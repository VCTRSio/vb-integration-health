<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Support;

/**
 * The derived health of a single integration identity, computed from its LATEST
 * recorded run. Derived for display; it is NOT a competing detection mechanism —
 * IntegrationRunRecorder::overdue() remains the sole authority for escalation.
 */
enum HealthState: string
{
    case Healthy = 'healthy';
    case Running = 'running';
    case Failing = 'failing';
    case Overdue = 'overdue';
    case Stuck = 'stuck';
    case NoCadence = 'no_cadence';

    /**
     * Whether this state should be counted on the "needs attention" widget.
     *
     * Failing is deliberately excluded: a failed run whose next attempt is still
     * in the future is self-healing by design, and counting it would make the
     * widget cry wolf on every transient provider error.
     */
    public function needsAttention(): bool
    {
        return $this === self::Overdue || $this === self::Stuck;
    }
}
