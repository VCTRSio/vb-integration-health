<?php

declare(strict_types=1);

/**
 * The read-side HTTP surface, exercised through a REAL signed install so the
 * routes, the `can:` gates, the tenant fence and the ApiResponse envelope are
 * all proven together rather than in isolation.
 *
 * Two things here are load-bearing and easy to lose:
 *
 *  1. Nothing binds a TenantContext outside an HTTP request, and
 *     integration_runs.tenant_id is NOT NULL — so the fixtures below are seeded
 *     only AFTER pluginBindTenant(). The request itself then re-resolves its own
 *     TenantContext from the acting user's membership (PLUGIN_TEST_TENANT), which
 *     is the same tenant the fixtures were stamped with.
 *  2. The routes only exist once the plugin is installed AND booted AND enabled,
 *     and the caller only holds vb-integration-health.board.read.rooftop because
 *     the manifest's permissionGrants target rooftop_owner on an enabled,
 *     signed plugin. Asserting a 403 would therefore prove nothing about the
 *     payload — every payload assertion below runs against a real 200.
 */

use App\Models\IntegrationRun;
use App\Models\User;
use App\Support\Integration\IntegrationRunStatus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/bootstrap.php';

afterEach(function () {
    // The install extracts to storage/app/plugins/<slug> — a non-transactional
    // on-disk write that survives the test's DB rollback.
    File::deleteDirectory(storage_path('app/plugins/vb-integration-health'));
});

/**
 * Install + boot + enable the signed plugin for PLUGIN_TEST_TENANT and return the
 * acting user, with a TenantContext already bound so fixtures can be seeded.
 *
 * Prefixed and guarded, like vbIntegrationHealthTenant() in IntegrationHealthReaderTest:
 * these files are rsynced into the host's shared test tree, where a bare
 * bootBoard() would be one sibling task away from a redeclare fatal.
 *
 * @param  list<string>  $overrides  membership permission overrides, e.g.
 *                                   ['-vb-integration-health.board.read.rooftop']
 *                                   to model a user the gate must refuse.
 */
if (! function_exists('vbIntegrationHealthBoardUser')) {
    function vbIntegrationHealthBoardUser(array $overrides = []): User
    {
        $user = pluginTestUser('rooftop_owner', $overrides);
        pluginInstallSignedAndBoot(pluginBindTenant($user->id));

        return $user;
    }
}

it('returns the roster in the ApiResponse envelope', function () {
    $user = vbIntegrationHealthBoardUser();

    IntegrationRun::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'conn-1',
        'status' => IntegrationRunStatus::Succeeded,
        'started_at' => now()->subMinutes(5),
        'finished_at' => now()->subMinutes(5),
        'expected_next_at' => now()->addHour(),
    ]);

    $response = $this->actingAs($user)->getJson('/api/v1/vb-integration-health/board');

    $response->assertOk()
        ->assertJsonStructure(['traceId', 'status', 'data' => ['rows', 'coverage']]);

    expect($response->json('data.rows.0.integrationType'))->toBe('oauth_token_refresh')
        ->and($response->json('data.rows.0.state'))->toBe('healthy');
});

it('never returns error_message or stats', function () {
    $user = vbIntegrationHealthBoardUser();

    IntegrationRun::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'conn-1',
        'status' => IntegrationRunStatus::Failed,
        'started_at' => now()->subMinutes(5),
        'finished_at' => now()->subMinutes(5),
        'expected_next_at' => now()->addHour(),
        'error_message' => 'provider said: leaked-secret-token',
        'stats' => ['internal' => 'do-not-leak'],
    ]);

    $response = $this->actingAs($user)->getJson('/api/v1/vb-integration-health/board');

    // Assert against the RAW body, not the decoded structure: a decoded-shape
    // assertion only proves the keys you thought to name are absent, while the
    // raw body catches a leak smuggled anywhere — a nested key, a serialized
    // model, a debug field.
    $body = $response->getContent();

    $response->assertOk();
    expect($body)->not->toContain('leaked-secret-token')
        ->and($body)->not->toContain('do-not-leak')
        ->and($body)->not->toContain('error_message')
        ->and($body)->not->toContain('stats')
        // Pin the guard to a NON-EMPTY payload: an empty board also contains
        // none of the strings above, so without this the whole test would pass
        // even if the board stopped returning rows at all.
        ->and($response->json('data.rows.0.state'))->toBe('failing');
});

it('summarises how many integrations need attention', function () {
    $user = vbIntegrationHealthBoardUser();

    IntegrationRun::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'overdue-one',
        'status' => IntegrationRunStatus::Succeeded,
        'started_at' => now()->subHours(3),
        'finished_at' => now()->subHours(3),
        'expected_next_at' => now()->subHours(2),
    ]);
    IntegrationRun::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'healthy-one',
        'status' => IntegrationRunStatus::Succeeded,
        'started_at' => now()->subMinutes(5),
        'finished_at' => now()->subMinutes(5),
        'expected_next_at' => now()->addHour(),
    ]);

    $response = $this->actingAs($user)->getJson('/api/v1/vb-integration-health/summary');

    $response->assertOk();
    expect($response->json('data.needsAttention'))->toBe(1)
        ->and($response->json('data.total'))->toBe(2);
});

it('reports coverage limits so an empty board is not read as all-healthy', function () {
    $user = vbIntegrationHealthBoardUser();

    $response = $this->actingAs($user)->getJson('/api/v1/vb-integration-health/board');

    // Asserted BEFORE reading the payload: without it a 403/500 makes `json()`
    // return null and the failure surfaces as "trying to access array offset on
    // null" — which names neither the status nor the route that produced it.
    $response->assertOk();

    $coverage = $response->json('data.coverage');

    expect($coverage['monitoredCount'])->toBe(0)
        ->and($coverage['requiresRecordedRun'])->toBeTrue();
});

it('refuses a caller without the board read permission', function () {
    // A `-perm` membership override beats the enable-time plugin grant, which is
    // the only way to model a denied caller: rooftop_owner otherwise holds it.
    $user = vbIntegrationHealthBoardUser(['-vb-integration-health.board.read.rooftop']);

    $this->actingAs($user)->getJson('/api/v1/vb-integration-health/board')->assertForbidden();
    $this->actingAs($user)->getJson('/api/v1/vb-integration-health/summary')->assertForbidden();
});

it('resolves the dashboard widget from the live roster', function () {
    $user = vbIntegrationHealthBoardUser();

    IntegrationRun::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'overdue-one',
        'status' => IntegrationRunStatus::Succeeded,
        'started_at' => now()->subHours(3),
        'finished_at' => now()->subHours(3),
        'expected_next_at' => now()->subHours(2),
    ]);
    IntegrationRun::create([
        'integration_type' => 'oauth_token_refresh',
        'target_ref' => 'healthy-one',
        'status' => IntegrationRunStatus::Succeeded,
        'started_at' => now()->subMinutes(5),
        'finished_at' => now()->subMinutes(5),
        'expected_next_at' => now()->addHour(),
    ]);

    // SignedInstallBootTest proves the widget REGISTRATION (manifest card +
    // resolver) against an empty roster, where a hardcoded 0 is indistinguishable
    // from a real count. This pins the resolver to actual data instead.
    $this->actingAs($user)
        ->getJson('/api/v1/widgets/vb-integration-health.needsAttention')
        ->assertOk()
        ->assertJsonPath('data.type', 'metric')
        ->assertJsonPath('data.payload.value', 1);
});

it('gates every plugin route on a permission', function () {
    vbIntegrationHealthBoardUser();

    // Routes are selected by NAME prefix, not URI prefix. src/routes.php sets
    // ->name('vb-integration-health.api.') on the group, so the name travels with
    // the plugin's registration wherever it is mounted — whereas a URI-prefix
    // filter only ever sees routes under api/v1/vb-integration-health. A future
    // plugin route registered on ANY other prefix (a webhook, a dashboard page, a
    // second api version) would slip straight past a URI filter and out of the
    // only guard that proves every route carries a can: gate.
    $isPluginRoute = fn ($route) => str_starts_with((string) $route->getName(), 'vb-integration-health.');

    $ungated = [];

    foreach (Route::getRoutes() as $route) {
        if (! $isPluginRoute($route)) {
            continue;
        }

        $gated = false;
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'can:vb-integration-health.')) {
                $gated = true;
            }
        }

        if (! $gated) {
            $ungated[] = $route->methods()[0].' '.$route->uri();
        }
    }

    // Non-empty guard: an empty route list is also "all gated", so the sweep
    // would pass against a plugin that registered nothing — or against a naming
    // convention that silently changed out from under this filter.
    expect($ungated)->toBe([])
        ->and(collect(Route::getRoutes())->filter($isPluginRoute))->not->toBeEmpty();
});
