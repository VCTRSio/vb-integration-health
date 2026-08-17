<?php

declare(strict_types=1);

/**
 * THE proof: a signed Integration Health artifact installs into the app, boots its server
 * code, and creates its schema — using nothing but plugin.spec.json-derived code.
 *
 * This is the exact regression the vb-native spike caught (uploaded server-code
 * plugins that never boot in a web request → routes 404). The plugin tree is
 * mounted read-only at env PLUGIN_SRC; the keypair comes from env PLUGIN_PRIV /
 * PLUGIN_PUB — never hardcoded, never committed.
 *
 * The schema and widget assertions below are DERIVED FROM YOUR OWN
 * plugin.spec.json at generation time — the first declared model's table and
 * the first declared widget — so this file is a worked example against the
 * plugin you actually asked for, not against the generator's reference spec.
 * It is `seeded`: regeneration never touches it, so widen it by hand (every
 * other model, every other widget) as the plugin grows. If your spec adds a
 * real endpoint to src/routes.php, uncomment and adapt the HTTP assertion
 * below.
 */

use App\Models\Plugin;
use App\Plugins\PluginManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/bootstrap.php';

afterEach(function () {
    File::deleteDirectory(storage_path('app/plugins/vb-integration-health'));
});

it('installs the signed vb-integration-health and boots its server code', function () {
    // Guard: the real key material must be present (harness passes it via env).
    expect(getenv('PLUGIN_PRIV'))->not->toBeFalse();
    expect(is_dir(pluginSrc()))->toBeTrue();

    $user = pluginTestUser('rooftop_owner');
    $ctx = pluginBindTenant($user->id);

    // Signed install → refresh → explicit migrate (core-gap workaround) → boot.
    pluginInstallSignedAndBoot($ctx);

    // The installer persisted the first-party trust tier from the signature.
    expect(Plugin::where('slug', 'vb-integration-health')->value('trust'))->toBe('signed_first_party');

    // The plugin's server code actually executed (register() ran).
    expect(app(PluginManager::class)->serverCodeRan('vb-integration-health'))->toBeTrue();

    // Migrations ran: the first declared model's table exists.
    expect(Schema::hasTable('vb_integration_health_escalations'))->toBeTrue();

    // A widget resolver runs (proves the two-part widget registration is wired
    // up end to end: manifest.json card + VbIntegrationHealthServiceProvider::widgets() resolver).
    $this->actingAs($user)
        ->getJson('/api/v1/widgets/vb-integration-health.needsAttention')
        ->assertOk()
        ->assertJsonPath('data.payload.value', 0);

    // TODO: once src/routes.php declares a real endpoint (see its commented
    // example), prove it resolves (200 + {status:success}) instead of the 404
    // the vb-native spike caught:
    // $this->actingAs($user)
    //     ->getJson('/api/v1/vb-integration-health/overview')
    //     ->assertOk()
    //     ->assertJsonPath('status', 'success');
});
