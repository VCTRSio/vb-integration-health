<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Support;

use Carbon\CarbonImmutable;

/**
 * One board row: a single integration identity and its derived health.
 *
 * This DTO is the serialization boundary. It deliberately has NO field for
 * error_message or stats — core's health sweep withholds both (test-enforced),
 * and reproducing that omission structurally means no controller, widget, or
 * future edit can leak them by forgetting to strip a field.
 */
final readonly class IntegrationHealthRow
{
    public function __construct(
        public string $integrationType,
        public string $targetRef,
        public HealthState $state,
        public string $lastStatus,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $finishedAt,
        public ?CarbonImmutable $expectedNextAt,
        public ?int $overdueSeconds,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'integrationType' => $this->integrationType,
            'targetRef' => $this->targetRef,
            'state' => $this->state->value,
            'needsAttention' => $this->state->needsAttention(),
            'lastStatus' => $this->lastStatus,
            'startedAt' => $this->startedAt?->toIso8601String(),
            'finishedAt' => $this->finishedAt?->toIso8601String(),
            'expectedNextAt' => $this->expectedNextAt?->toIso8601String(),
            'overdueSeconds' => $this->overdueSeconds,
        ];
    }
}
