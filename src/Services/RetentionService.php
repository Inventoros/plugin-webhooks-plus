<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Services;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Inventoros\Plugins\WebhooksPlus\Models\Attempt;
use Inventoros\Plugins\WebhooksPlus\Models\Replay;
use Inventoros\Plugins\WebhooksPlus\Support\Settings;

/**
 * Applies each organization's delivery log retention.
 *
 * Deletes, for one organization: Webhooks+ attempt and replay records, and
 * the organization's own core delivery log rows (webhook_deliveries of its
 * webhooks) older than retention_days. Failed deliveries are kept unless
 * include_failed is on. Core's nightly webhooks:prune still removes
 * successful rows after 30 days on its own, so a longer retention keeps
 * failed deliveries and Webhooks+ records longer, not successful ones.
 */
final class RetentionService
{
    private const CHUNK = 1000;

    /**
     * @return array{deliveries: int, attempts: int, replays: int}
     */
    public function prune(int $organizationId): array
    {
        $settings = Settings::for($organizationId);
        $days = max(Settings::MIN_RETENTION_DAYS, min(Settings::MAX_RETENTION_DAYS, (int) $settings->get('retention_days')));
        $cutoff = now()->subDays($days);

        $attempts = Attempt::query()->forOrganization($organizationId)->where('created_at', '<', $cutoff)->delete();
        $replays = Replay::query()->forOrganization($organizationId)->where('created_at', '<', $cutoff)->delete();

        $deliveries = 0;
        $webhookIds = Webhook::query()->where('organization_id', $organizationId)->pluck('id');

        do {
            $query = WebhookDelivery::query()
                ->where('organization_id', $organizationId)
                ->whereIn('webhook_id', $webhookIds)
                ->where('created_at', '<', $cutoff);

            if (! (bool) $settings->get('include_failed')) {
                $query->where('status', '!=', WebhookDelivery::STATUS_FAILED);
            }

            $ids = $query->orderBy('id')->limit(self::CHUNK)->pluck('id');
            $deliveries += $ids->isEmpty() ? 0 : WebhookDelivery::query()->whereIn('id', $ids)->delete();
        } while ($ids->count() === self::CHUNK);

        return ['deliveries' => $deliveries, 'attempts' => $attempts, 'replays' => $replays];
    }

    /**
     * Every organization that has a webhook.
     *
     * @return array<int, int>
     */
    public function organizations(): array
    {
        return Webhook::query()->distinct()->orderBy('organization_id')->pluck('organization_id')->map(fn ($id) => (int) $id)->all();
    }
}
