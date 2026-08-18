<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbIntegrationHealth\Http\Controllers\BoardController;

// Session-authed browser surface for the extracted vb-integration-health plugin.
//
// The ESM UI (dist/entry.js) fetches these as the logged-in user via the
// `session-api` group (auth:sanctum + tenant). Every handler must return the
// canonical ApiResponse envelope {traceId, data, status} so the vendored axios
// client kit can unwrap it.
Route::middleware(['web', 'session-api'])
    ->prefix('api/v1/vb-integration-health')
    ->name('vb-integration-health.api.')
    ->group(function () {
        // Every route MUST carry a can: gate. Permissions are declared in
        // manifest.json and follow vb-integration-health.<resource>.<action>.<scope>.
        // A sweep in tests/BoardEndpointTest.php fails the suite if one is added
        // without a gate.
        Route::get('/board', [BoardController::class, 'index'])
            ->middleware('can:vb-integration-health.board.read.rooftop')
            ->name('board');

        Route::get('/summary', [BoardController::class, 'summary'])
            ->middleware('can:vb-integration-health.board.read.rooftop')
            ->name('summary');
    });
