<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Delivery;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\HookRegistry;
use Illuminate\Support\Facades\Log;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Models\Filter;
use Inventoros\Plugins\WebhooksPlus\Models\Replay;
use Inventoros\Plugins\WebhooksPlus\Models\Template;
use Inventoros\Plugins\WebhooksPlus\Payload\ConditionEvaluator;
use Inventoros\Plugins\WebhooksPlus\Payload\TemplateException;
use Inventoros\Plugins\WebhooksPlus\Payload\TemplateRenderer;
use Throwable;

/**
 * Connects Webhooks+ to core's outbound webhook delivery.
 *
 * Core keeps the delivery: it builds the envelope, writes the delivery log,
 * queues the job, checks the destination is public at send time (DNS
 * included), refuses redirects, signs the final body and retries. Webhooks+
 * only answers core's hooks:
 *
 *  - webhook_should_deliver: the endpoint's filters for this event.
 *  - webhook_delivery_request: payload template, custom headers, timeout
 *    and the idempotency headers, and signature v2 on cores that do not
 *    sign a timestamp themselves.
 *  - webhook_delivery_retry_policy: the endpoint's tries and back-off.
 *  - webhook_delivery_attempted: the attempt log and the auto-disable
 *    circuit breaker.
 *
 * On a core without these hooks (before Inventoros#253) none of them fire;
 * replay, test fire, pause and resume, retention and the dashboard (from
 * core's delivery log) still work. available() tells the UI which it is.
 */
final class DeliveryHooks
{
    public const HEADER_ID = 'X-Webhook-Id';

    public const HEADER_REPLAY = 'X-Webhook-Replay';

    public const HEADER_ORIGINAL = 'X-Webhook-Original-Delivery';

    public const HEADER_TEST = 'X-Webhook-Test';

    public const MIN_TIMEOUT = 1;

    public const MAX_TIMEOUT = 30;

    public const MAX_ATTEMPTS = 10;

    public const MIN_BACKOFF = 10;

    public const MAX_BACKOFF = 86400;

    public static function available(): bool
    {
        return array_key_exists('webhook_delivery_request', HookRegistry::getFilters())
            && array_key_exists('webhook_delivery_attempted', HookRegistry::getActions());
    }

    public static function register(): void
    {
        add_filter('webhook_should_deliver', [self::class, 'shouldDeliver'], 20);
        // Late, so the body Webhooks+ signs (v2) is the body that is sent.
        add_filter('webhook_delivery_request', [self::class, 'request'], 1000);
        add_filter('webhook_delivery_retry_policy', [self::class, 'retryPolicy'], 20);
        add_action('webhook_delivery_attempted', [self::class, 'attempted'], 20);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function shouldDeliver(bool $deliver, Webhook $webhook, string $event, array $payload): bool
    {
        if (! $deliver) {
            return false;
        }

        $filters = Filter::query()
            ->where('webhook_id', $webhook->id)
            ->where('organization_id', $webhook->organization_id)
            ->where('is_active', true)
            ->whereIn('event', ['*', $event])
            ->get();

        foreach ($filters as $filter) {
            if (! ConditionEvaluator::passes($filter->conditions ?? [], $filter->match, $payload)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array{body: string, headers: array<string, string>, timeout: int}  $request
     * @return array{body: string, headers: array<string, string>, timeout: int}
     */
    public static function request(array $request, WebhookDelivery $delivery, Webhook $webhook): array
    {
        $payload = is_array($delivery->payload) ? $delivery->payload : [];
        $endpoint = Endpoint::query()->where('webhook_id', $webhook->id)->first();

        $template = Template::query()
            ->where('webhook_id', $webhook->id)
            ->where('organization_id', $webhook->organization_id)
            ->where('is_active', true)
            ->whereIn('event', [$delivery->event, '*'])
            ->get()
            ->sortBy(fn (Template $t) => $t->event === '*' ? 1 : 0)
            ->first();

        if ($template !== null) {
            try {
                $request['body'] = TemplateRenderer::render($template->mode, $template->definition ?? [], $payload);
            } catch (TemplateException $e) {
                // Never fall back to the full payload: the template exists to
                // keep fields out. Send the envelope and the reason instead.
                Log::warning('Webhooks+ template failed; sending the envelope only', [
                    'webhook_id' => $webhook->id,
                    'delivery_id' => $delivery->id,
                    'error' => $e->getMessage(),
                ]);
                $request['body'] = (string) json_encode([
                    'id' => $payload['id'] ?? null,
                    'event' => $delivery->event,
                    'timestamp' => $payload['timestamp'] ?? null,
                    'template_error' => 'The payload template for this endpoint could not be rendered.',
                ], JSON_UNESCAPED_SLASHES);
            }
        }

        $headers = $request['headers'] ?? [];

        foreach (($endpoint?->headers ?? []) as $name => $value) {
            if (is_string($name) && is_string($value) && ! HeaderPolicy::isReserved($name)) {
                $headers[$name] = $value;
            }
        }

        if (isset($payload['id']) && is_string($payload['id'])) {
            $headers[self::HEADER_ID] = $payload['id'];
        }

        $replay = Replay::query()->where('delivery_id', $delivery->id)->first();

        if ($replay?->kind === Replay::KIND_REPLAY) {
            $headers[self::HEADER_REPLAY] = 'true';
            if ($replay->original_delivery_id !== null) {
                $headers[self::HEADER_ORIGINAL] = (string) $replay->original_delivery_id;
            }
        } elseif ($replay?->kind === Replay::KIND_TEST) {
            $headers[self::HEADER_TEST] = 'true';
        }

        if ($endpoint?->signature_v2 && ! SignatureV2::coreSigns()) {
            $timestamp = now()->getTimestamp();
            $headers[SignatureV2::HEADER] = SignatureV2::sign($request['body'], (string) $webhook->secret, $timestamp);
            $headers[SignatureV2::TIMESTAMP_HEADER] = (string) $timestamp;
        }

        if ($endpoint?->timeout_seconds !== null) {
            $request['timeout'] = max(self::MIN_TIMEOUT, min(self::MAX_TIMEOUT, (int) $endpoint->timeout_seconds));
        }

        $request['headers'] = $headers;

        return $request;
    }

    /**
     * @param  array{tries: int, backoff: array<int, int>}  $policy
     * @return array{tries: int, backoff: array<int, int>}
     */
    public static function retryPolicy(array $policy, WebhookDelivery $delivery, Webhook $webhook): array
    {
        $endpoint = Endpoint::query()->where('webhook_id', $webhook->id)->first();

        if ($endpoint === null) {
            return $policy;
        }

        if ($endpoint->max_attempts !== null) {
            $policy['tries'] = max(1, min(self::MAX_ATTEMPTS, (int) $endpoint->max_attempts));
        }

        if (is_array($endpoint->backoff) && $endpoint->backoff !== []) {
            $policy['backoff'] = array_map(
                fn ($seconds) => max(self::MIN_BACKOFF, min(self::MAX_BACKOFF, (int) $seconds)),
                array_slice(array_values($endpoint->backoff), 0, self::MAX_ATTEMPTS),
            );
        }

        return $policy;
    }

    /**
     * @param  array{successful: bool, status: ?int, duration_ms: int, error: ?string, attempt: int, will_retry: bool}  $result
     */
    public static function attempted(WebhookDelivery $delivery, Webhook $webhook, array $result): void
    {
        try {
            app(AttemptRecorder::class)->record($delivery, $webhook, $result);
        } catch (Throwable $e) {
            Log::warning('Webhooks+ could not record a delivery attempt', [
                'delivery_id' => $delivery->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
