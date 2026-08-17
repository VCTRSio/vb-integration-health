<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Jobs;

use App\Plugins\Scheduling\PluginScheduledJob;

/**
 * Open an escalation episode for each newly-overdue integration (task + feed event), and close episodes whose integration has since reported a newer run. Offset from core's integrations:health-sweep so the two do not contend.
 *
 * Author logic goes in run(), NOT handle(). The base class's handle()
 * re-establishes tenant context via SystemContext::runAsTenant() before
 * calling run(); overriding handle() breaks per-tenant execution.
 */
class SweepIntegrationHealthJob extends PluginScheduledJob
{
    protected function run(): void
    {
        // TODO: implement. $this->tenantType and $this->tenantId are bound.
    }
}
