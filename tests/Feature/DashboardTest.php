<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Jobs\WebhookDeliveryJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\WebhooksPlus\Models\Attempt;
use Inventoros\Plugins\WebhooksPlus\Services\DashboardService;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

final class DashboardTest extends TestCase
{
    private function attemptRow(int $webhookId, int $deliveryId, bool $ok, int $ms, ?int $status = 200, string $at = 'now'): void
    {
        Attempt::create([
            'organization_id' => $this->organization->id, 'webhook_id' => $webhookId, 'delivery_id' => $deliveryId,
            'attempt' => 1, 'successful' => $ok, 'status_code' => $status, 'duration_ms' => $ms, 'error' => null,
            'created_at' => $at === 'now' ? now() : $at,
        ]);
    }

    public function test_latency_query_count_is_independent_of_the_number_of_endpoints(): void
    {
        $dashboard = app(DashboardService::class);
        $first = $this->makeWebhook();
        $this->attemptRow($first->id, $this->makeDelivery($first, 'success')->id, true, 123);
        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $dashboard->overview($this->organization->id, 24);
            $queries = count(DB::getQueryLog());

            $second = $this->makeWebhook();
            $empty = $this->makeWebhook();
            foreach (range(1, 20) as $i) {
                $this->attemptRow($second->id, $this->makeDelivery($second, 'success')->id, true, $i);
            }
            DB::flushQueryLog();
            $rows = collect($dashboard->overview($this->organization->id, 24))->keyBy('id');
            $this->assertSame($queries, count(DB::getQueryLog()));
            $this->assertSame(123, $rows[$first->id]['p95_ms']);
            $this->assertSame(19, $rows[$second->id]['p95_ms']);
            $this->assertNull($rows[$empty->id]['p95_ms']);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_success_rate_latency_and_counts_per_endpoint(): void
    {
        $webhook = $this->makeWebhook();
        foreach (range(1, 8) as $i) {
            $d = $this->makeDelivery($webhook, 'success');
            $this->attemptRow($webhook->id, $d->id, true, $i * 10);
        }
        foreach (range(1, 2) as $i) {
            $d = $this->makeDelivery($webhook, 'failed');
            $this->attemptRow($webhook->id, $d->id, false, 1000, 500);
        }
        $this->makeDelivery($webhook, 'pending');
        $this->makeDelivery($webhook, 'failed', createdAt: now()->subDays(3)->toDateTimeString());

        $row = collect(app(DashboardService::class)->overview($this->organization->id, 24))->firstWhere('id', $webhook->id);

        $this->assertSame(['succeeded' => 8, 'failed' => 2, 'pending' => 1, 'total' => 11], $row['deliveries']);
        $this->assertSame(80.0, $row['success_rate']);
        $this->assertSame(10, $row['attempts']);
        $this->assertSame((int) round((360 + 2000) / 10), $row['avg_ms']);
        $this->assertSame(1000, $row['p95_ms']);
        $this->assertSame('93.184.215.14', $row['host']);

        $week = collect(app(DashboardService::class)->overview($this->organization->id, 168))->firstWhere('id', $webhook->id);
        $this->assertSame(3, $week['deliveries']['failed']);
    }

    public function test_attempts_are_recorded_from_core_with_latency(): void
    {
        $this->requireDeliveryHooks();
        Http::fake(['*' => Http::response('ok', 201)]);
        $webhook = $this->makeWebhook();
        $delivery = $this->makeDelivery($webhook, 'pending');

        (new WebhookDeliveryJob($delivery))->handle();

        $attempt = Attempt::where('delivery_id', $delivery->id)->firstOrFail();
        $this->assertTrue($attempt->successful);
        $this->assertSame(201, $attempt->status_code);
        $this->assertSame(1, $attempt->attempt);
        $this->assertGreaterThanOrEqual(0, $attempt->duration_ms);
    }

    public function test_failure_summaries_never_include_the_receiver_response(): void
    {
        $webhook = $this->makeWebhook();
        $this->makeDelivery($webhook, 'failed');

        $failures = app(DashboardService::class)->recentFailures($webhook);

        $this->assertSame('HTTP 500', $failures[0]['error']);
        $this->assertStringNotContainsString('secret customer', json_encode($failures));
        $this->assertSame('Refused: destination is not a public address', DashboardService::errorSummary(null, "Webhook URL host '10.0.0.1' resolves to non-public address 10.0.0.1"));
        $this->assertSame('Timed out', DashboardService::errorSummary(null, 'cURL error 28: Operation timed out'));
    }

    public function test_the_dashboard_page_renders_for_viewers(): void
    {
        $webhook = $this->makeWebhook();
        $this->makeDelivery($webhook, 'success');

        $page = $this->page($this->admin, '/p/webhooks-plus?window=168');

        $this->assertSame('Plugin::webhooks-plus/Dashboard', $page['component']);
        $this->assertSame(168, $page['props']['window']);
        $this->assertCount(1, $page['props']['endpoints']);
        $this->assertSame($webhook->id, $page['props']['endpoints'][0]['id']);
        $this->assertTrue($page['props']['can']['manage']);
    }

    public function test_the_endpoint_page_lists_deliveries_with_filters_and_paging(): void
    {
        $webhook = $this->makeWebhook();
        foreach (range(1, 30) as $i) {
            $this->makeDelivery($webhook, $i % 3 === 0 ? 'failed' : 'success');
        }

        $failed = $this->page($this->admin, "/p/webhooks-plus/endpoints/{$webhook->id}?status=failed")['props'];
        $this->assertCount(10, $failed['deliveries']['data']);
        $this->assertNull($failed['deliveries']['next']);
        $this->assertCount(10, $failed['failures']);

        $all = $this->page($this->admin, "/p/webhooks-plus/endpoints/{$webhook->id}")['props'];
        $this->assertCount(25, $all['deliveries']['data']);
        $this->assertNotNull($all['deliveries']['next']);

        $next = $this->page($this->admin, "/p/webhooks-plus/endpoints/{$webhook->id}?before={$all['deliveries']['next']}")['props'];
        $this->assertCount(5, $next['deliveries']['data']);
    }
}
