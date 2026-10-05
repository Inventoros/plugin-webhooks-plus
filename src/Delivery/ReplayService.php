<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Delivery;

use App\Jobs\WebhookDeliveryJob;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\WebhookService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inventoros\Plugins\WebhooksPlus\Models\Replay;
use RuntimeException;

/**
 * Replays past deliveries and fires test deliveries.
 *
 * Each one is a new core delivery row (so it shows in the core delivery
 * log too) sent by core's WebhookDeliveryJob: same signing, same send-time
 * private-address check, same retries. A replay carries the original
 * envelope unchanged, including its "id", which Webhooks+ also sends as
 * X-Webhook-Id: receivers deduplicate on it. X-Webhook-Replay and
 * X-Webhook-Original-Delivery say it is a replay.
 */
final class ReplayService
{
    public const MAX_BULK = 500;

    public const BULK_WINDOWS = [24, 168, 720];

    public function __construct(private readonly DestinationGuard $guard) {}

    /**
     * Replay one delivery. A second replay of the same delivery within ten
     * seconds is refused (double submits).
     *
     * @throws DeliveryRefused
     */
    public function replay(WebhookDelivery $delivery, User $user, ?string $batch = null): WebhookDelivery
    {
        $webhook = $delivery->webhook;

        if ($webhook === null || (int) $webhook->organization_id !== (int) $user->organization_id) {
            throw new DeliveryRefused('This delivery does not belong to your organization.');
        }

        $root = $this->root($delivery);

        $this->assertReady($webhook);

        if (! Cache::lock('plg:webhooks-plus:replay:'.$root->id, 10)->get()) {
            throw new DeliveryRefused('This delivery was just replayed. Wait a few seconds before replaying it again.');
        }

        return $this->queue($webhook, $root->event, $root->payload ?? [], Replay::KIND_REPLAY, $root->id, $batch, $user);
    }

    /**
     * Replay the failed deliveries of the last $hours hours, each original
     * once: a delivery whose replay is pending or succeeded is skipped, and a
     * failed replay counts as its original. Running it twice queues nothing
     * the second time.
     *
     * @return array{queued: int, skipped: int, batch: string}
     *
     * @throws DeliveryRefused
     */
    public function replayFailed(Webhook $webhook, User $user, int $hours): array
    {
        if ((int) $webhook->organization_id !== (int) $user->organization_id) {
            throw new DeliveryRefused('This webhook does not belong to your organization.');
        }

        $this->assertReady($webhook);

        $lock = Cache::lock('plg:webhooks-plus:bulk:'.$webhook->id, 120);

        if (! $lock->get()) {
            throw new DeliveryRefused('Failed deliveries of this endpoint are already being replayed.');
        }

        try {
            return $this->replayFailedLocked($webhook, $user, $hours);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{queued: int, skipped: int, batch: string}
     */
    private function replayFailedLocked(Webhook $webhook, User $user, int $hours): array
    {
        $batch = (string) Str::uuid();
        $failed = WebhookDelivery::query()
            ->where('webhook_id', $webhook->id)
            ->where('organization_id', $webhook->organization_id)
            ->where('status', WebhookDelivery::STATUS_FAILED)
            ->where('created_at', '>=', now()->subHours($hours))
            ->orderBy('id')
            ->limit(self::MAX_BULK * 2)
            ->pluck('id');

        $ours = Replay::query()->whereIn('delivery_id', $failed)->get()->keyBy('delivery_id');
        $roots = [];

        foreach ($failed as $id) {
            $replay = $ours->get($id);

            if ($replay?->kind === Replay::KIND_TEST) {
                continue;
            }

            $root = $replay === null ? $id : $replay->original_delivery_id;

            if ($root !== null) {
                $roots[(int) $root] = true;
            }
        }

        $roots = array_keys($roots);

        $settled = Replay::query()
            ->join('webhook_deliveries', 'webhook_deliveries.id', '=', 'plg_webhooks_plus_replays.delivery_id')
            ->whereIn('plg_webhooks_plus_replays.original_delivery_id', $roots)
            ->whereIn('webhook_deliveries.status', [WebhookDelivery::STATUS_PENDING, WebhookDelivery::STATUS_SUCCESS])
            ->pluck('plg_webhooks_plus_replays.original_delivery_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $todo = array_slice(array_values(array_diff($roots, $settled)), 0, self::MAX_BULK);
        $originals = WebhookDelivery::query()
            ->whereIn('id', $todo)
            ->where('organization_id', $webhook->organization_id)
            ->orderBy('id')
            ->get();

        foreach ($originals as $original) {
            $this->queue($webhook, $original->event, $original->payload ?? [], Replay::KIND_REPLAY, $original->id, $batch, $user);
        }

        return ['queued' => $originals->count(), 'skipped' => count($roots) - $originals->count(), 'batch' => $batch];
    }

    /**
     * Send a sample payload for one event to one endpoint, through core's
     * delivery (template, headers and signatures apply; filters do not, so
     * the sample always goes out).
     *
     * @throws DeliveryRefused
     */
    public function testFire(Webhook $webhook, string $event, User $user): WebhookDelivery
    {
        if ((int) $webhook->organization_id !== (int) $user->organization_id) {
            throw new DeliveryRefused('This webhook does not belong to your organization.');
        }

        if (! in_array($event, WebhookService::availableEvents(), true)) {
            throw new DeliveryRefused('Unknown event.');
        }

        $this->assertReady($webhook);

        return $this->queue($webhook, $event, SamplePayloads::envelope($event, (int) $webhook->organization_id), Replay::KIND_TEST, null, null, $user);
    }

    /**
     * The delivery a replay should resend: for a replay, its original.
     */
    private function root(WebhookDelivery $delivery): WebhookDelivery
    {
        $replay = Replay::query()->where('delivery_id', $delivery->id)->first();

        if ($replay?->kind === Replay::KIND_REPLAY && $replay->original_delivery_id !== null) {
            $original = WebhookDelivery::query()
                ->whereKey($replay->original_delivery_id)
                ->where('organization_id', $delivery->organization_id)
                ->first();

            if ($original !== null) {
                return $original;
            }
        }

        return $delivery;
    }

    /**
     * @throws DeliveryRefused
     */
    private function assertReady(Webhook $webhook): void
    {
        if (! $webhook->is_active) {
            throw new DeliveryRefused('This endpoint is paused. Resume it before replaying or testing.');
        }

        try {
            $this->guard->assertDeliverable((string) $webhook->url);
        } catch (RuntimeException $e) {
            throw new DeliveryRefused('Refused: the endpoint URL does not resolve to a public address. '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function queue(Webhook $webhook, string $event, array $payload, string $kind, ?int $originalId, ?string $batch, User $user): WebhookDelivery
    {
        $delivery = DB::transaction(function () use ($webhook, $event, $payload, $kind, $originalId, $batch, $user): WebhookDelivery {
            $delivery = WebhookDelivery::create([
                'webhook_id' => $webhook->id,
                'organization_id' => $webhook->organization_id,
                'event' => $event,
                'payload' => $payload,
                'status' => WebhookDelivery::STATUS_PENDING,
                'attempts' => 0,
            ]);

            Replay::create([
                'organization_id' => $webhook->organization_id,
                'webhook_id' => $webhook->id,
                'delivery_id' => $delivery->id,
                'original_delivery_id' => $originalId,
                'kind' => $kind,
                'batch' => $batch,
                'requested_by' => $user->id,
                'created_at' => now(),
            ]);

            return $delivery;
        });

        WebhookDeliveryJob::dispatch($delivery);

        return $delivery;
    }
}
