<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A delivery Webhooks+ created: a replay of a past delivery or a test fire.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $webhook_id
 * @property int $delivery_id
 * @property int|null $original_delivery_id
 * @property string $kind replay|test
 * @property string|null $batch
 * @property int|null $requested_by
 * @property \Illuminate\Support\Carbon $created_at
 */
final class Replay extends Model
{
    protected $table = 'plg_webhooks_plus_replays';

    public const KIND_REPLAY = 'replay';

    public const KIND_TEST = 'test';

    public $timestamps = false;

    protected $fillable = ['organization_id', 'webhook_id', 'delivery_id', 'original_delivery_id', 'kind', 'batch', 'requested_by', 'created_at'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'webhook_id' => 'integer',
            'delivery_id' => 'integer',
            'original_delivery_id' => 'integer',
            'requested_by' => 'integer',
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
