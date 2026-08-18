<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Http\Controllers;

use App\Plugins\PluginSettings;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Vctrs\Plugins\VbIntegrationHealth\Support\IntegrationHealthReader;
use Vctrs\Plugins\VbIntegrationHealth\Support\IntegrationHealthRow;

/**
 * Read-only health board.
 *
 * Responses carry identity, status and timing ONLY. error_message and stats are
 * structurally absent — IntegrationHealthRow has no field for either — mirroring
 * core's health sweep, which withholds both deliberately (test-enforced against
 * the raw response body, not the decoded shape).
 *
 * Both handlers return the canonical ApiResponse envelope {traceId, data, status}
 * so the vendored axios client kit (ui/plugin-ui/client.ts) can unwrap it.
 */
class BoardController
{
    public function index(): JsonResponse
    {
        $rows = $this->rows();

        return ApiResponse::success([
            'rows' => $rows->map(fn (IntegrationHealthRow $row) => $row->toArray())->values()->all(),
            'coverage' => [
                'monitoredCount' => $rows->count(),
                // Surfaced so the UI can state the limitation rather than implying
                // full coverage: an integration that has never run, or that never
                // declared a cadence, is invisible to core and therefore to us.
                'requiresRecordedRun' => true,
            ],
        ]);
    }

    public function summary(): JsonResponse
    {
        $rows = $this->rows();

        return ApiResponse::success([
            'needsAttention' => $rows->filter(fn (IntegrationHealthRow $r) => $r->state->needsAttention())->count(),
            'total' => $rows->count(),
        ]);
    }

    /**
     * The tenant's roster, read with the tenant's configured thresholds.
     *
     * The widget resolver in VbIntegrationHealthServiceProvider builds the reader
     * the same way. Two call sites is not enough to earn an abstraction, and the
     * defaults are the manifest's — kept literal here so a reader can see what
     * the endpoint does without chasing another class.
     *
     * @return Collection<int, IntegrationHealthRow>
     */
    private function rows(): Collection
    {
        $settings = app(PluginSettings::class)->resolve('vb-integration-health');

        return (new IntegrationHealthReader(
            (int) ($settings['graceSeconds'] ?? 600),
            (int) ($settings['stuckAfterHours'] ?? 6),
        ))->rows();
    }
}
