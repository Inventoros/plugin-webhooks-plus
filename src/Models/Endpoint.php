<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Models;

use App\Models\Webhook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Webhooks+ options of one core webhook.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $webhook_id
 * @property int|null $timeout_seconds
 * @property int|null $max_attempts
 * @property array<int, int>|null $backoff
 * @property bool $signature_v2
 * @property array<string, string>|null $headers Encrypted at rest; never sent to the browser
 * @property int|null $auto_disable_after
 * @property int $consecutive_failures
 * @property Carbon|null $auto_disabled_at
 * @property string|null $disabled_reason
 * @property Carbon|null $last_success_at
 * @property Carbon|null $last_failure_at
 * @property-read Webhook $webhook
 */
final class Endpoint extends Model
{
    protected $table = 'plg_webhooks_plus_endpoints';

    protected $fillable = [
        'organization_id',
        'webhook_id',
        'timeout_seconds',
        'max_attempts',
        'backoff',
        'signature_v2',
        'headers',
        'auto_disable_after',
        'consecutive_failures',
        'auto_disabled_at',
        'disabled_reason',
        'last_success_at',
        'last_failure_at',
    ];

    protected $hidden = ['headers'];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'webhook_id' => 'integer',
            'timeout_seconds' => 'integer',
            'max_attempts' => 'integer',
            'backoff' => 'array',
            'signature_v2' => 'boolean',
            'headers' => 'encrypted:array',
            'auto_disable_after' => 'integer',
            'consecutive_failures' => 'integer',
            'auto_disabled_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Webhook, $this>
     */
    public function webhook(): BelongsTo
    {
        return $this->belongsTo(Webhook::class);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForOrganization(Builder $query, int $organizationId): Builder
    {
        return $query->where('organization_id', $organizationId);
    }

    /**
     * The options row of a webhook, created with defaults on first use.
     */
    public static function for(Webhook $webhook): self
    {
        return self::query()->firstOrCreate(
            ['webhook_id' => $webhook->id],
            ['organization_id' => $webhook->organization_id],
        );
    }

    /**
     * Header names only, for the browser. Values never leave the server.
     *
     * @return array<int, string>
     */
    public function headerNames(): array
    {
        return array_keys($this->headers ?? []);
    }
}
