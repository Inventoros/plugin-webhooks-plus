<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Models\WebhookDelivery;
use App\Services\WebhookService;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\WebhooksPlus\Models\Filter;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

/**
 * Filters decide, per endpoint and event, whether core sends an event at
 * all. A filtered-out event leaves no delivery row and makes no request.
 */
final class DeliveryFiltersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDeliveryHooks();
        Http::fake(['*' => Http::response('ok', 200)]);
    }

    private function order(int $warehouse, string $total, string $status = 'processing'): array
    {
        return ['order' => [
            'status' => $status,
            'total' => $total,
            'items' => [['sku' => 'A', 'warehouse_id' => $warehouse]],
        ]];
    }

    public function test_an_event_that_matches_the_filters_is_delivered_and_one_that_does_not_is_skipped(): void
    {
        $webhook = $this->makeWebhook();
        Filter::create([
            'organization_id' => $this->organization->id,
            'webhook_id' => $webhook->id,
            'event' => 'order.created',
            'match' => 'all',
            'conditions' => [
                ['path' => 'data.order.items.*.warehouse_id', 'operator' => 'eq', 'value' => 3],
                ['path' => 'data.order.total', 'operator' => 'gt', 'value' => 100],
                ['path' => 'data.order.status', 'operator' => 'in', 'value' => ['processing', 'shipped']],
            ],
            'is_active' => true,
        ]);

        WebhookService::dispatch('order.created', $this->order(3, '250.00'), $this->organization->id);
        WebhookService::dispatch('order.created', $this->order(1, '250.00'), $this->organization->id);
        WebhookService::dispatch('order.created', $this->order(3, '99.99'), $this->organization->id);
        WebhookService::dispatch('order.created', $this->order(3, '250.00', 'cancelled'), $this->organization->id);

        $this->assertSame(1, WebhookDelivery::where('webhook_id', $webhook->id)->count());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->data()['data']['order']['items'][0]['warehouse_id'] === 3);
    }

    public function test_a_filter_for_one_event_does_not_touch_other_events(): void
    {
        $webhook = $this->makeWebhook();
        Filter::create([
            'organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'event' => 'order.created', 'match' => 'all',
            'conditions' => [['path' => 'data.order.total', 'operator' => 'gt', 'value' => 1000]], 'is_active' => true,
        ]);

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        $this->assertSame(1, WebhookDelivery::where('webhook_id', $webhook->id)->where('event', 'product.created')->count());
    }

    public function test_a_wildcard_filter_applies_to_every_event_and_any_mode_needs_one_condition(): void
    {
        $webhook = $this->makeWebhook();
        Filter::create([
            'organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'event' => '*', 'match' => 'any',
            'conditions' => [
                ['path' => 'data.product.sku', 'operator' => 'starts_with', 'value' => 'VIP-'],
                ['path' => 'data.order.total', 'operator' => 'gte', 'value' => 500],
            ],
            'is_active' => true,
        ]);

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'VIP-1']], $this->organization->id);
        WebhookService::dispatch('product.created', ['product' => ['sku' => 'STD-1']], $this->organization->id);
        WebhookService::dispatch('order.created', $this->order(1, '500'), $this->organization->id);

        $this->assertSame(['product.created', 'order.created'], WebhookDelivery::where('webhook_id', $webhook->id)->orderBy('id')->pluck('event')->all());
    }

    public function test_an_inactive_filter_is_ignored(): void
    {
        $webhook = $this->makeWebhook();
        Filter::create([
            'organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'event' => '*', 'match' => 'all',
            'conditions' => [['path' => 'data.never', 'operator' => 'exists']], 'is_active' => false,
        ]);

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        $this->assertSame(1, WebhookDelivery::where('webhook_id', $webhook->id)->count());
    }

    public function test_filters_belong_to_one_endpoint_only(): void
    {
        $filtered = $this->makeWebhook();
        $plain = $this->makeWebhook();
        Filter::create([
            'organization_id' => $this->organization->id, 'webhook_id' => $filtered->id, 'event' => '*', 'match' => 'all',
            'conditions' => [['path' => 'data.never', 'operator' => 'exists']], 'is_active' => true,
        ]);

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        $this->assertSame(0, WebhookDelivery::where('webhook_id', $filtered->id)->count());
        $this->assertSame(1, WebhookDelivery::where('webhook_id', $plain->id)->count());
    }
}
