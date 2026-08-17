<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Models;

use App\Support\Concerns\BelongsToTenant;
use App\Support\Concerns\HasStringUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One silence episode for a single integration identity within a tenant.
 *
 * An episode is OPEN from the moment the integration is first seen overdue
 * (resolved_at IS NULL) until it reports a newer run (resolved_at set). The
 * partial unique index on the open rows is what makes escalation fire once per
 * episode rather than once per sweep tick.
 *
 * @property string $id
 * @property string $tenant_type
 * @property string $tenant_id
 * @property string $integration_type
 * @property string $target_ref
 * @property Carbon $episode_started_at
 * @property Carbon|null $escalated_at
 * @property Carbon|null $resolved_at
 */
class IntegrationHealthEscalation extends Model
{
    use BelongsToTenant;
    use HasStringUuid;

    protected $table = 'vb_integration_health_escalations';

    /** @var list<string> */
    protected $fillable = [
        'integration_type',
        'target_ref',
        'episode_started_at',
        'escalated_at',
        'resolved_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'episode_started_at' => 'datetime',
        'escalated_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    /**
     * Attributes withheld from array/JSON serialization.
     *
     * Controllers in this plugin return models DIRECTLY inside the
     * ApiResponse envelope, so serialization is the API contract:
     * every column NOT listed here is in the response body the moment
     * it exists on the row. Add anything internal — tokens, secrets,
     * raw provider payloads, notes not meant for the caller — here as
     * you add the column, not after someone finds it in a response.
     *
     * @var list<string>
     */
    protected $hidden = [
        //
    ];
}
