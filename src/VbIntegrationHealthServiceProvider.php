<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth;

use App\Plugins\Contracts\PluginModule;
use App\Plugins\Contracts\ProvidesScheduledTasks;
use App\Plugins\PluginManifest;
use App\Plugins\PluginSettings;
use App\Plugins\Scheduling\PluginScheduledJob;
use Illuminate\Support\Facades\Route;

/**
 * Integration Health — plugin module contract.
 *
 * Constructed by the host as new self(PluginManifest $manifest, string $dir).
 *
 * WIDGET CONTRACT: every key returned by widgets() must also appear in
 * manifest.json widgets[], and vice versa. The manifest puts the CARD on the
 * dashboard; this method supplies the RESOLVER. Declare one without the other
 * and the card renders, then 404s. Both are generated from plugin.spec.json, so
 * do not hand-edit one without the other.
 *
 * Resolvers return ['type' => 'metric'|'list'|'chart', 'payload' => [...]].
 * The host renders nothing else, and 'chart' is donut-only.
 */
class VbIntegrationHealthServiceProvider implements PluginModule, ProvidesScheduledTasks
{
    public function __construct(
        private readonly PluginManifest $manifest,
        private readonly string $dir,
    ) {}

    public function manifest(): PluginManifest
    {
        return $this->manifest;
    }

    public function register(): void
    {
        Route::group([], $this->dir.'/src/routes.php');
    }

    public function navItems(): array
    {
        return $this->manifest->nav;
    }

    public function widgets(): array
    {
        return [
            'vb-integration-health.needsAttention' => [
                'vb-integration-health.board.read.rooftop',
                function (): array {
                    // Same reader construction as BoardController::rows(). Two call
                    // sites do not earn an abstraction; the manifest defaults are
                    // repeated literally so each side reads on its own.
                    $settings = app(PluginSettings::class)->resolve('vb-integration-health');

                    $count = (new Support\IntegrationHealthReader(
                        (int) ($settings['graceSeconds'] ?? 600),
                        (int) ($settings['stuckAfterHours'] ?? 6),
                    ))->rows()
                        ->filter(fn (Support\IntegrationHealthRow $r) => $r->state->needsAttention())
                        ->count();

                    return [
                        'type' => 'metric',
                        'payload' => [
                            'label' => 'Integrations needing attention',
                            'value' => $count,
                        ],
                    ];
                },
            ],
        ];
    }

    public function permissions(): array
    {
        return [];
    }

    /**
     * @return array<int, array{key: string, cron: string, perTenant: bool, job: class-string<PluginScheduledJob>}>
     */
    public function scheduledTasks(): array
    {
        return [
            [
                'key' => 'vb-integration-health/sweep-integration-health',
                'cron' => '5,20,35,50 * * * *',
                'perTenant' => true,
                'job' => Jobs\SweepIntegrationHealthJob::class,
            ],
        ];
    }
}
