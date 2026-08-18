<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use App\Events\TaskRequested;
use App\Models\IntegrationRun;
use App\Plugins\PluginSettings;
use App\Support\Integration\IntegrationRunStatus;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Event;
use Vctrs\Plugins\VbIntegrationHealth\Jobs\SweepIntegrationHealthJob;
use Vctrs\Plugins\VbIntegrationHealth\Models\IntegrationHealthEscalation;
use Vctrs\Plugins\VbIntegrationHealth\Support\EscalationLedger;

require_once __DIR__.'/bootstrap.php';

/**
 * Every helper here is prefixed and guarded: these files are rsynced into the
 * host's shared test tree, where a bare `runSweep()` would be one sibling task
 * away from a redeclare fatal.
 */
if (! function_exists('vbIntegrationHealthSweepTenant')) {
    /**
     * Bind a real TenantContext.
     *
     * NOT ceremony: nothing binds a TenantContext outside an HTTP request, and
     * both integration_runs and the escalations table have NOT NULL tenant
     * columns, so without this every seed dies on the insert. It is also the only
     * fence in the superuser test harness — TenantScope::apply() returns early
     * when unbound, so an unbound test would read every tenant's runs and prove
     * nothing.
     */
    function vbIntegrationHealthSweepTenant(): void
    {
        pluginBindTenant(pluginTestUser('rooftop_owner')->id);
    }
}

if (! function_exists('vbIntegrationHealthSweepSeedRun')) {
    /**
     * Seed one run. The defaults describe an integration that is already overdue:
     * it last reported two hours ago and was due an hour ago, which is well past
     * the 600s default grace window.
     *
     * @param  array<string, mixed>  $attributes
     */
    function vbIntegrationHealthSweepSeedRun(array $attributes = []): IntegrationRun
    {
        return IntegrationRun::create(array_merge([
            'integration_type' => 'oauth_token_refresh',
            'target_ref' => 'conn-1',
            'status' => IntegrationRunStatus::Succeeded,
            'started_at' => now()->subHours(2),
            'finished_at' => now()->subHours(2),
            'expected_next_at' => now()->subHour(),
        ], $attributes));
    }
}

if (! function_exists('vbIntegrationHealthRunSweep')) {
    /**
     * Run the sweep the way core's PluginScheduleDispatcher runs it in
     * production: a job constructed WITH the tenant it was fanned out for.
     *
     * Constructing it tenant-less would still "work" — PluginScheduledJob::handle()
     * only wraps run() in SystemContext::runAsTenant() when both are non-null, so
     * the reads would silently ride whatever tenant this test bound — but every
     * emitted event would carry an EMPTY tenant, and no assertion here would say
     * so. The tenant assertions in the first test are what pin that down.
     */
    function vbIntegrationHealthRunSweep(): void
    {
        $ctx = app(TenantContext::class);

        (new SweepIntegrationHealthJob($ctx->activeTenantType(), $ctx->activeTenantId()))->handle();
    }
}

if (! function_exists('vbIntegrationHealthStubSettings')) {
    /**
     * Bind a PluginSettings that answers with fixed values FOR THIS PLUGIN ONLY.
     *
     * The real cascade reads the INSTALLED manifest's defaults; these job tests
     * do not install the plugin, so there is no sanctioned seam for writing a
     * tenant override (setOverride() drops any key the manifest does not
     * declare). Stubbing the resolver is the only way to exercise a non-default
     * setting.
     *
     * The slug check is not ceremony: this is a container-WIDE singleton, so a
     * stub that answered for every slug would hand this plugin's settings to any
     * other plugin resolving during the same test — a false result far from its
     * cause. Anything that is not this plugin falls through to the real cascade.
     *
     * @param  array<string, mixed>  $settings
     */
    function vbIntegrationHealthStubSettings(array $settings): void
    {
        app()->instance(PluginSettings::class, new class($settings) extends PluginSettings
        {
            /** @param array<string, mixed> $stub */
            public function __construct(private readonly array $stub) {}

            /** @return array<string, mixed> */
            public function resolve(string $slug): array
            {
                return $slug === 'vb-integration-health'
                    ? $this->stub
                    : parent::resolve($slug);
            }
        });
    }
}

it('opens an episode and requests a task when an integration goes overdue', function () {
    vbIntegrationHealthSweepTenant();
    Event::fake([TaskRequested::class, FeedEventRequested::class]);
    vbIntegrationHealthSweepSeedRun();

    vbIntegrationHealthRunSweep();

    expect(IntegrationHealthEscalation::whereNull('resolved_at')->count())->toBe(1);

    // The tenant on the event is the assertion that the job ran as a real
    // per-tenant dispatch. A tenant-less job would emit empty strings here and
    // every other assertion in this file would still pass.
    Event::assertDispatched(TaskRequested::class, fn (TaskRequested $e) => $e->tenantType === 'rooftop'
        && $e->tenantId === PLUGIN_TEST_TENANT
        && $e->pluginNamespace === 'vb-integration-health'
        && $e->requestedBy === 'system');

    Event::assertDispatched(FeedEventRequested::class, fn (FeedEventRequested $e) => $e->tenantType === 'rooftop'
        && $e->tenantId === PLUGIN_TEST_TENANT
        && $e->eventType === 'integration.silent'
        && $e->sourceId === EscalationLedger::identityKey('oauth_token_refresh', 'conn-1'));
});

it('does not request a second task while the same episode is still open', function () {
    vbIntegrationHealthSweepTenant();
    Event::fake([TaskRequested::class]);
    vbIntegrationHealthSweepSeedRun();

    vbIntegrationHealthRunSweep();
    vbIntegrationHealthRunSweep();
    vbIntegrationHealthRunSweep();

    expect(IntegrationHealthEscalation::count())->toBe(1);
    Event::assertDispatchedTimes(TaskRequested::class, 1);
});

it('closes the episode and announces recovery when a newer run arrives', function () {
    vbIntegrationHealthSweepTenant();
    vbIntegrationHealthSweepSeedRun();
    vbIntegrationHealthRunSweep();

    Event::fake([TaskRequested::class, FeedEventRequested::class]);

    // The integration reports again, arming a future cadence.
    vbIntegrationHealthSweepSeedRun([
        'started_at' => now(),
        'finished_at' => now(),
        'expected_next_at' => now()->addHour(),
    ]);

    vbIntegrationHealthRunSweep();

    expect(IntegrationHealthEscalation::whereNull('resolved_at')->count())->toBe(0)
        ->and(IntegrationHealthEscalation::whereNotNull('resolved_at')->count())->toBe(1);

    Event::assertDispatched(FeedEventRequested::class, fn (FeedEventRequested $e) => $e->eventType === 'integration.recovered');
    Event::assertNotDispatched(TaskRequested::class);
});

it('does NOT close the episode when the cadence is merely disarmed', function () {
    vbIntegrationHealthSweepTenant();
    vbIntegrationHealthSweepSeedRun();
    vbIntegrationHealthRunSweep();

    // A newer run exists but declares NO cadence. The integration left overdue()
    // without recovering — nothing will retry it. The episode must stay open.
    vbIntegrationHealthSweepSeedRun([
        'started_at' => now(),
        'finished_at' => now(),
        'expected_next_at' => null,
    ]);

    vbIntegrationHealthRunSweep();

    expect(IntegrationHealthEscalation::whereNull('resolved_at')->count())->toBe(1);
});

it('does NOT close the episode while a newer run is still in flight', function () {
    vbIntegrationHealthSweepTenant();
    vbIntegrationHealthSweepSeedRun();
    vbIntegrationHealthRunSweep();

    Event::fake([TaskRequested::class, FeedEventRequested::class]);

    // A retry is IN FLIGHT: newer than the open episode, but non-terminal and
    // with no cadence armed yet, so it derives as Running. It is NOT recovery —
    // nothing has reported successfully. If this closed the episode, the run
    // dying without arming a cadence would drop the identity to NoCadence, out
    // of overdue() and therefore out of reach of a NEW episode — after the
    // operator had already been told it was reporting again.
    vbIntegrationHealthSweepSeedRun([
        'status' => IntegrationRunStatus::Running,
        'started_at' => now(),
        'finished_at' => null,
        'expected_next_at' => null,
    ]);

    vbIntegrationHealthRunSweep();

    expect(IntegrationHealthEscalation::whereNull('resolved_at')->count())->toBe(1)
        ->and(IntegrationHealthEscalation::whereNotNull('resolved_at')->count())->toBe(0);

    Event::assertNotDispatched(
        FeedEventRequested::class,
        fn (FeedEventRequested $e) => $e->eventType === 'integration.recovered'
    );
});

it('does NOT close and re-open the episode when the newer run is itself already overdue', function () {
    vbIntegrationHealthSweepTenant();
    Event::fake([TaskRequested::class, FeedEventRequested::class]);

    vbIntegrationHealthSweepSeedRun();
    vbIntegrationHealthRunSweep();

    // A retry landed and failed with a SHORT cadence, so it is newer than the
    // open episode yet already past grace itself. One continuous outage: the
    // episode must stay open, which is what stops openEpisode() from minting a
    // second task for it.
    vbIntegrationHealthSweepSeedRun([
        'status' => IntegrationRunStatus::Failed,
        'started_at' => now()->subMinutes(25),
        'finished_at' => now()->subMinutes(25),
        'expected_next_at' => now()->subMinutes(20),
    ]);

    vbIntegrationHealthRunSweep();

    Event::assertDispatchedTimes(TaskRequested::class, 1);
    Event::assertNotDispatched(
        FeedEventRequested::class,
        fn (FeedEventRequested $e) => $e->eventType === 'integration.recovered'
    );

    expect(IntegrationHealthEscalation::count())->toBe(1)
        ->and(IntegrationHealthEscalation::whereNull('resolved_at')->count())->toBe(1);
});

it('opens a fresh episode and requests a second task when an integration re-breaks', function () {
    vbIntegrationHealthSweepTenant();
    vbIntegrationHealthSweepSeedRun();
    vbIntegrationHealthRunSweep();

    vbIntegrationHealthSweepSeedRun([
        'started_at' => now()->subMinutes(30),
        'finished_at' => now()->subMinutes(30),
        'expected_next_at' => now()->addHour(),
    ]);
    vbIntegrationHealthRunSweep();

    Event::fake([TaskRequested::class]);

    // Overdue by 20 minutes: comfortably past the 600s default grace window, so
    // this is a re-break and not merely a run that is a little late.
    vbIntegrationHealthSweepSeedRun([
        'started_at' => now()->subMinutes(25),
        'finished_at' => now()->subMinutes(25),
        'expected_next_at' => now()->subMinutes(20),
    ]);
    vbIntegrationHealthRunSweep();

    Event::assertDispatchedTimes(TaskRequested::class, 1);
    expect(IntegrationHealthEscalation::count())->toBe(2)
        ->and(IntegrationHealthEscalation::whereNull('resolved_at')->count())->toBe(1);
});

/**
 * This guards the CHOICE OF ESCALATION AUTHORITY, not a branch in the job.
 *
 * The job contains no stuck-handling logic at all. A stuck run is excluded
 * because core's IntegrationRunRecorder::overdue() — the sole authority the job
 * iterates — skips a NULL expected_next_at. This test therefore fails if someone
 * swaps the authority for something that escalates stuck runs (the reader's own
 * Overdue/Stuck derivation, say); no edit to this job's own branches can break it.
 */
it('does not escalate a stuck run', function () {
    vbIntegrationHealthSweepTenant();
    Event::fake([TaskRequested::class]);

    vbIntegrationHealthSweepSeedRun([
        'status' => IntegrationRunStatus::Running,
        'started_at' => now()->subDays(2),
        'finished_at' => null,
        'expected_next_at' => null,
    ]);

    vbIntegrationHealthRunSweep();

    Event::assertNotDispatched(TaskRequested::class);
    expect(IntegrationHealthEscalation::count())->toBe(0);
});

it('never puts error_message or stats in the escalation payload', function () {
    vbIntegrationHealthSweepTenant();
    Event::fake([TaskRequested::class, FeedEventRequested::class]);

    vbIntegrationHealthSweepSeedRun([
        'status' => IntegrationRunStatus::Failed,
        'error_message' => 'provider said: leaked-secret-token',
        'stats' => ['internal' => 'do-not-leak'],
    ]);

    vbIntegrationHealthRunSweep();

    Event::assertDispatched(TaskRequested::class, function (TaskRequested $event) {
        $blob = $event->title.' '.(string) $event->description;

        return ! str_contains($blob, 'leaked-secret-token')
            && ! str_contains($blob, 'do-not-leak');
    });

    Event::assertDispatched(FeedEventRequested::class, function (FeedEventRequested $event) {
        $blob = $event->summary.' '.json_encode($event->detailPayload);

        return ! str_contains($blob, 'leaked-secret-token')
            && ! str_contains($blob, 'do-not-leak');
    });
});

it('escalates nothing when escalation is switched off', function () {
    vbIntegrationHealthSweepTenant();
    vbIntegrationHealthStubSettings(['escalationEnabled' => false]);
    Event::fake([TaskRequested::class]);

    vbIntegrationHealthSweepSeedRun();

    vbIntegrationHealthRunSweep();

    Event::assertNotDispatched(TaskRequested::class);
    expect(IntegrationHealthEscalation::count())->toBe(0);
});

it('carries the configured priority and department onto the task', function () {
    vbIntegrationHealthSweepTenant();
    vbIntegrationHealthStubSettings([
        'escalationPriority' => 'high',
        'escalationDepartment' => 'service',
    ]);
    Event::fake([TaskRequested::class]);

    vbIntegrationHealthSweepSeedRun();

    vbIntegrationHealthRunSweep();

    Event::assertDispatched(TaskRequested::class, fn (TaskRequested $e) => $e->priority === 'high' && $e->department === 'service');
});
