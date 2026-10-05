<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Delivery;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Str;
use Inventoros\Plugins\WebhooksPlus\Models\Attempt;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Models\Replay;
use Inventoros\Plugins\WebhooksPlus\Support\Settings;

/**
 * Logs each attempt core reports and drives the auto-disable circuit
 * breaker: N consecutive failed attempts (test fires excluded) pause the
 * endpoint; one success resets the count.
 */
final class AttemptRecorder
{
    public function __construct(private readonly EndpointState $state) {}

    /**
     * @param  array{successful: bool, status: ?int, duration_ms: int, error: ?string, attempt: int, will_retry: bool}  $result
     */
    public function record(WebhookDelivery $delivery, Webhook $webhook, array $result): void
    {
        $successful = (bool) ($result['successful'] ?? false);

        Attempt::create([
            'organization_id' => $webhook->organization_id,
            'webhook_id' => $webhook->id,
            'delivery_id' => $delivery->id,
            'attempt' => max(1, (int) ($result['attempt'] ?? 1)),
            'successful' => $successful,
            'status_code' => isset($result['status']) ? (int) $result['status'] : null,
            'duration_ms' => max(0, (int) ($result['duration_ms'] ?? 0)),
            'error' => isset($result['error']) ? Str::limit((string) $result['error'], 990) : null,
            'created_at' => now(),
        ]);

        $endpoint = Endpoint::for($webhook);

        if ($successful) {
            Endpoint::query()->whereKey($endpoint->id)->update([
                'consecutive_failures' => 0,
                'last_success_at' => now(),
            ]);

            return;
        }

        $isTest = Replay::query()
            ->where('delivery_id', $delivery->id)
            ->where('kind', Replay::KIND_TEST)
            ->exists();

        Endpoint::query()->whereKey($endpoint->id)->update(['last_failure_at' => now()]);

        if ($isTest) {
            return;
        }

        Endpoint::query()->whereKey($endpoint->id)->increment('consecutive_failures');
        $failures = (int) Endpoint::query()->whereKey($endpoint->id)->value('consecutive_failures');

        $threshold = $endpoint->auto_disable_after
            ?? (int) Settings::for((int) $webhook->organization_id)->get('auto_disable_after');

        if ($threshold > 0 && $failures >= $threshold) {
            $last = isset($result['status']) ? 'HTTP '.$result['status'] : Str::limit((string) ($result['error'] ?? 'no response'), 120);

            $this->state->autoDisable($webhook, $failures, $last);
        }
    }
}
