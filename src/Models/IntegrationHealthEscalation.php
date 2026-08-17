<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbIntegrationHealth\Models;

use Illuminate\Database\Eloquent\Model;

class IntegrationHealthEscalation extends Model
{
    protected $table = 'vb_integration_health_escalations';

    /** @var list<string> */
    protected $fillable = [
        'integration_type',
        'target_ref',
        'episode_started_at',
        'escalated_at',
        'resolved_at',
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
