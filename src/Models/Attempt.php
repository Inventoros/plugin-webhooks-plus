<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One delivery attempt as core reported it.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $webhook_id
 * @property int $delivery_id
 * @property int $attempt
 * @property bool $successful
 * @property int|null $status_code
 * @property int $duration_ms
 * @property string|null $error
 * @property \Illuminate\Support\Carbon $created_at
 */
final class Attempt extends Model
{
    protected $table = 'plg_webhooks_plus_attempts';

    public $timestamps = false;

    protected $fillable = ['organization_id', 'webhook_id', 'delivery_id', 'attempt', 'successful', 'status_code', 'duration_ms', 'error', 'created_at'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'webhook_id' => 'integer',
            'delivery_id' => 'integer',
            'attempt' => 'integer',
            'successful' => 'boolean',
            'status_code' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForOrganization(Builder $query, int $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }
}
