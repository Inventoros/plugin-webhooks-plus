<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Http\Controllers;

use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;

/**
 * Finds webhooks and deliveries for the signed-in user's organization only.
 * Another organization's id is a 404, never a 403, so ids cannot be probed.
 */
final class Lookup
{
    public static function webhook(User $user, mixed $id): Webhook
    {
        abort_unless(is_numeric($id), 404);

        $webhook = Webhook::query()
            ->where('organization_id', $user->organization_id)
            ->whereKey((int) $id)
            ->first();

        abort_if($webhook === null, 404);

        return $webhook;
    }

    public static function delivery(User $user, mixed $id): WebhookDelivery
    {
        abort_unless(is_numeric($id), 404);

        $delivery = WebhookDelivery::query()
            ->where('organization_id', $user->organization_id)
            ->whereKey((int) $id)
            ->whereHas('webhook', fn ($q) => $q->where('organization_id', $user->organization_id))
            ->first();

        abort_if($delivery === null, 404);

        return $delivery;
    }
}
