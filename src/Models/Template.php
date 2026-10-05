<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A payload template for one endpoint and one event ("*" for every event).
 *
 * @property int $id
 * @property int $organization_id
 * @property int $webhook_id
 * @property string $event
 * @property string $mode fields|map
 * @property array<mixed> $definition
 * @property bool $is_active
 */
final class Template extends Model
{
    protected $table = 'plg_webhooks_plus_templates';

    protected $fillable = ['organization_id', 'webhook_id', 'event', 'mode', 'definition', 'is_active'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'webhook_id' => 'integer',
            'definition' => 'array',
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
