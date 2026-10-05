<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A delivery filter: conditions on payload fields for one endpoint and one
 * event ("*" for every event).
 *
 * @property int $id
 * @property int $organization_id
 * @property int $webhook_id
 * @property string $event
 * @property string $match all|any
 * @property array<int, array{path: string, operator: string, value?: mixed}> $conditions
 * @property bool $is_active
 */
final class Filter extends Model
{
    protected $table = 'plg_webhooks_plus_filters';

    protected $fillable = ['organization_id', 'webhook_id', 'event', 'match', 'conditions', 'is_active'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'webhook_id' => 'integer',
            'conditions' => 'array',
            'is_active' => 'boolean',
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
