<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Services;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inventoros\Plugins\WebhooksPlus\Models\Attempt;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Models\Replay;

/**
 * Figures for the delivery dashboard, always for one organization.
 *
 * Delivery outcomes (succeeded, failed, pending) come from core's delivery
 * log, so they are complete even for deliveries sent before Webhooks+ was
 * installed. Latency and attempt counts come from Webhooks+'s attempt log
 * (core's webhook_delivery_attempted hook), so they start when the plugin
 * does.
 */
final class DashboardService
{
    public const WINDOWS = [24, 168, 720];

    private const LATENCY_SAMPLE = 5000;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function overview(int $organizationId, int $hours): array
    {
        $since = now()->subHours($hours);
        $webhooks = Webhook::query()->where('organization_id', $organizationId)->orderBy('name')->get();
        $outcomes = $this->outcomes($organizationId, $since);
        $attempts = $this->attemptTotals($organizationId, $since);
        $latencies = $this->latencies($organizationId, $since);
        $endpoints = Endpoint::query()->forOrganization($organizationId)->get()->keyBy('webhook_id');

        return $webhooks->map(fn (Webhook $webhook) => $this->summary(
            $webhook,
            $outcomes->get($webhook->id, []),
            $attempts->get($webhook->id),
            $endpoints->get($webhook->id),
            $latencies->get($webhook->id),
        ))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function endpoint(Webhook $webhook, int $hours): array
    {
        $since = now()->subHours($hours);
        $organizationId = (int) $webhook->organization_id;

        return $this->summary(
            $webhook,
            $this->outcomes($organizationId, $since, $webhook->id)->get($webhook->id, []),
            $this->attemptTotals($organizationId, $since, $webhook->id)->get($webhook->id),
            Endpoint::query()->where('webhook_id', $webhook->id)->first(),
            $this->latencies($organizationId, $since, $webhook->id)->get($webhook->id),
        );
    }

    /**
     * Most recent failed deliveries with their last error.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recentFailures(Webhook $webhook, int $limit = 10): array
    {
        return WebhookDelivery::query()
            ->where('webhook_id', $webhook->id)
            ->where('organization_id', $webhook->organization_id)
            ->where('status', WebhookDelivery::STATUS_FAILED)
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'event', 'response_status', 'response_body', 'attempts', 'created_at'])
            ->map(fn (WebhookDelivery $delivery) => [
                'id' => $delivery->id,
                'event' => $delivery->event,
                'status_code' => $delivery->response_status,
                'error' => self::errorSummary($delivery->response_status, $delivery->response_body),
                'attempts' => $delivery->attempts,
                'created_at' => $delivery->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * A short, body-free description of why a delivery failed, safe for
     * viewers without the manage permission: the HTTP status, or the kind
     * of refusal, never the receiver's response text.
     */
    public static function errorSummary(?int $status, ?string $body): string
    {
        if ($status !== null && $status >= 300) {
            return 'HTTP '.$status;
        }

        $body = (string) $body;

        if (preg_match('/^Webhook returned (\d{3})$/', $body, $match) === 1) {
            return 'HTTP '.$match[1];
        }

        return match (true) {
            Str::contains($body, ['non-public', 'not allowed', 'no resolvable host', 'did not resolve']) => 'Refused: destination is not a public address',
            Str::contains($body, ['cURL error 28', 'timed out', 'Timeout']) => 'Timed out',
            Str::contains($body, ['cURL error 6', 'Could not resolve']) => 'Host not found',
            Str::contains($body, ['cURL error 7', 'Connection refused', 'Failed to connect']) => 'Connection refused',
            Str::contains($body, ['SSL', 'certificate']) => 'TLS error',
            $body === '' => 'No response',
            default => 'Delivery error',
        };
    }

    /**
     * Webhook id => [status => count].
     *
     * @return Collection<int, array<string, int>>
     */
    private function outcomes(int $organizationId, Carbon $since, ?int $webhookId = null): Collection
    {
        return WebhookDelivery::query()
            ->where('organization_id', $organizationId)
            ->when($webhookId !== null, fn ($q) => $q->where('webhook_id', $webhookId))
            ->where('created_at', '>=', $since)
            ->selectRaw('webhook_id, status, count(*) as aggregate')
            ->groupBy('webhook_id', 'status')
            ->get()
            ->groupBy('webhook_id')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn ($row) => [(string) $row->status => (int) $row->aggregate])->all());
    }

    /**
     * @return Collection<int, object>
     */
    private function attemptTotals(int $organizationId, Carbon $since, ?int $webhookId = null): Collection
    {
        return Attempt::query()
            ->forOrganization($organizationId)
            ->when($webhookId !== null, fn ($q) => $q->where('webhook_id', $webhookId))
            ->where('created_at', '>=', $since)
            ->selectRaw('webhook_id, count(*) as attempts, sum(case when successful then 1 else 0 end) as ok, avg(duration_ms) as avg_ms')
            ->groupBy('webhook_id')
            ->get()
            ->keyBy('webhook_id');
    }

    /**
     * Nearest-rank 95th percentile of each endpoint's newest responses.
     * Rank in SQL so the overview reads one value per endpoint, even when
     * each endpoint has thousands of attempts in the selected window.
     *
     * @return Collection<int, int>
     */
    private function latencies(int $organizationId, Carbon $since, ?int $webhookId = null): Collection
    {
        $recent = Attempt::query()
            ->forOrganization($organizationId)
            ->when($webhookId !== null, fn ($q) => $q->where('webhook_id', $webhookId))
            ->where('created_at', '>=', $since)
            ->whereNotNull('status_code')
            ->select(['webhook_id', 'duration_ms'])
            ->selectRaw('row_number() over (partition by webhook_id order by id desc) as recency');

        $ranked = DB::query()->fromSub($recent, 'recent_attempts')
            ->where('recency', '<=', self::LATENCY_SAMPLE)
            ->select(['webhook_id', 'duration_ms'])
            ->selectRaw('row_number() over (partition by webhook_id order by duration_ms) as latency_rank')
            ->selectRaw('count(*) over (partition by webhook_id) as sample_size');

        return DB::query()->fromSub($ranked, 'ranked_attempts')
            ->whereRaw('latency_rank * 100 >= sample_size * 95')
            ->whereRaw('(latency_rank - 1) * 100 < sample_size * 95')
            ->pluck('duration_ms', 'webhook_id')
            ->map(fn ($ms) => (int) $ms);
    }

    /**
     * @param  array<string, int>  $outcomes
     * @return array<string, mixed>
     */
    private function summary(Webhook $webhook, array $outcomes, ?object $attempts, ?Endpoint $endpoint, ?int $p95): array
    {
        $succeeded = $outcomes[WebhookDelivery::STATUS_SUCCESS] ?? 0;
        $failed = $outcomes[WebhookDelivery::STATUS_FAILED] ?? 0;
        $pending = $outcomes[WebhookDelivery::STATUS_PENDING] ?? 0;
        $settled = $succeeded + $failed;

        return [
            'id' => $webhook->id,
            'name' => $webhook->name,
            'host' => (string) parse_url((string) $webhook->url, PHP_URL_HOST),
            'is_active' => (bool) $webhook->is_active,
            'events' => array_values($webhook->events ?? []),
            'deliveries' => ['succeeded' => $succeeded, 'failed' => $failed, 'pending' => $pending, 'total' => $settled + $pending],
            'success_rate' => $settled === 0 ? null : round($succeeded / $settled * 100, 1),
            'attempts' => (int) ($attempts->attempts ?? 0),
            'avg_ms' => isset($attempts->avg_ms) ? (int) round((float) $attempts->avg_ms) : null,
            'p95_ms' => $p95,
            'consecutive_failures' => (int) ($endpoint->consecutive_failures ?? 0),
            'auto_disabled_at' => $endpoint?->auto_disabled_at?->toIso8601String(),
            'disabled_reason' => $webhook->is_active ? null : $endpoint?->disabled_reason,
            'last_success_at' => $endpoint?->last_success_at?->toIso8601String(),
            'last_failure_at' => $endpoint?->last_failure_at?->toIso8601String(),
        ];
    }

    /**
     * Recent deliveries of one endpoint, newest first, with what Webhooks+
     * knows about each (replay of, test fire, attempts and latency).
     *
     * @return array{data: array<int, array<string, mixed>>, next: ?int}
     */
    public function deliveries(Webhook $webhook, ?string $status, ?int $before, int $limit = 25): array
    {
        $rows = WebhookDelivery::query()
            ->where('webhook_id', $webhook->id)
            ->where('organization_id', $webhook->organization_id)
            ->when(in_array($status, [WebhookDelivery::STATUS_SUCCESS, WebhookDelivery::STATUS_FAILED, WebhookDelivery::STATUS_PENDING], true), fn ($q) => $q->where('status', $status))
            ->when($before !== null, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get(['id', 'event', 'status', 'response_status', 'response_body', 'attempts', 'created_at', 'completed_at']);

        $page = $rows->take($limit);
        $ids = $page->pluck('id');
        $replays = Replay::query()->whereIn('delivery_id', $ids)->get()->keyBy('delivery_id');
        $latency = Attempt::query()->whereIn('delivery_id', $ids)->orderByDesc('id')->get()->groupBy('delivery_id');

        return [
            'data' => $page->map(fn (WebhookDelivery $delivery) => [
                'id' => $delivery->id,
                'event' => $delivery->event,
                'status' => $delivery->status,
                'status_code' => $delivery->response_status,
                'error' => $delivery->status === WebhookDelivery::STATUS_SUCCESS ? null : ($delivery->status === WebhookDelivery::STATUS_FAILED || $delivery->response_status !== null || $delivery->response_body ? self::errorSummary($delivery->response_status, $delivery->response_body) : null),
                'attempts' => $delivery->attempts,
                'duration_ms' => $latency->get($delivery->id)?->first()?->duration_ms,
                'kind' => $replays->get($delivery->id)?->kind,
                'replay_of' => $replays->get($delivery->id)?->original_delivery_id,
                'created_at' => $delivery->created_at?->toIso8601String(),
            ])->values()->all(),
            'next' => $rows->count() > $limit ? $page->last()?->id : null,
        ];
    }
}
