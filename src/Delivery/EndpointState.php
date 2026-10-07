<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Delivery;

use App\Models\Notification;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Support\Members;
use Inventoros\Plugins\WebhooksPlus\Support\Permissions;
use Inventoros\Plugins\WebhooksPlus\Support\Settings;
use Inventoros\Plugins\WebhooksPlus\WebhooksPlusPlugin;
use Throwable;

/**
 * Pausing and resuming endpoints.
 *
 * A pause is core's own switch (webhooks.is_active = false), so the core
 * Webhooks page shows it, core sends nothing to the endpoint, and it stays
 * paused if Webhooks+ is removed. Webhooks+ records why and when.
 */
final class EndpointState
{
    public const DISABLED_EVENT = 'webhooks-plus.endpoint_disabled';

    public function pause(Webhook $webhook, User $user): void
    {
        DB::transaction(function () use ($webhook, $user): void {
            $webhook->forceFill(['is_active' => false])->save();

            Endpoint::for($webhook)->update([
                'disabled_reason' => 'Paused by '.$user->name,
                'auto_disabled_at' => null,
            ]);
        });
    }

    public function resume(Webhook $webhook): void
    {
        DB::transaction(function () use ($webhook): void {
            $webhook->forceFill(['is_active' => true])->save();

            Endpoint::for($webhook)->update([
                'consecutive_failures' => 0,
                'auto_disabled_at' => null,
                'disabled_reason' => null,
            ]);
        });
    }

    /**
     * Trip the circuit breaker. Only the worker whose update flips the
     * webhook from active to paused notifies, so concurrent failures send
     * one notification.
     */
    public function autoDisable(Webhook $webhook, int $failures, string $last): bool
    {
        $flipped = Webhook::query()
            ->whereKey($webhook->id)
            ->where('is_active', true)
            ->update(['is_active' => false]);

        if ($flipped !== 1) {
            return false;
        }

        $webhook->is_active = false;
        $reason = "Paused automatically after {$failures} consecutive failed attempts (last: {$last}).";

        Endpoint::for($webhook)->update([
            'auto_disabled_at' => now(),
            'disabled_reason' => $reason,
        ]);

        $this->announce($webhook, $failures, $reason);

        return true;
    }

    private function announce(Webhook $webhook, int $failures, string $reason): void
    {
        $organizationId = (int) $webhook->organization_id;

        try {
            if ((bool) Settings::for($organizationId)->get('notify_on_disable')) {
                // Members from other organizations included, each checked
                // with the permissions they hold in this one.
                Members::all($organizationId)
                    ->filter(fn (User $user) => Permissions::allows($user, Permissions::MANAGE))
                    ->each(fn (User $user) => Notification::create([
                        'organization_id' => $organizationId,
                        'user_id' => $user->id,
                        'type' => 'webhooks_plus_endpoint_disabled',
                        'title' => 'Webhook paused: '.$webhook->name,
                        'message' => $reason,
                        'data' => ['webhook_id' => $webhook->id, 'failures' => $failures],
                        'action_url' => '/'.WebhooksPlusPlugin::URI.'/endpoints/'.$webhook->id,
                        'priority' => 'high',
                    ]));
            }

            do_action('webhooks_plus_endpoint_disabled', $webhook, $reason);

            if (function_exists('dispatch_webhook_event') && in_array(self::DISABLED_EVENT, \App\Services\WebhookService::availableEvents(), true)) {
                dispatch_webhook_event(self::DISABLED_EVENT, [
                    'webhook' => ['id' => $webhook->id, 'name' => $webhook->name],
                    'consecutive_failures' => $failures,
                    'reason' => $reason,
                ], $organizationId);
            }
        } catch (Throwable $e) {
            Log::warning('Webhooks+ could not announce a paused endpoint', [
                'webhook_id' => $webhook->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
