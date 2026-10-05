<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Models\WebhookDelivery;
use App\Services\WebhookService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryHooks;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryRefused;
use Inventoros\Plugins\WebhooksPlus\Delivery\ReplayService;
use Inventoros\Plugins\WebhooksPlus\Delivery\SamplePayloads;
use Inventoros\Plugins\WebhooksPlus\Models\Filter;
use Inventoros\Plugins\WebhooksPlus\Models\Template;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

final class TestFireTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response('ok', 200)]);
    }

    public function test_every_available_event_has_a_sample_payload(): void
    {
        foreach (WebhookService::availableEvents() as $event) {
            $envelope = SamplePayloads::envelope($event, $this->organization->id);

            $this->assertSame($event, $envelope['event']);
            $this->assertTrue($envelope['test']);
            $this->assertNotEmpty($envelope['data'], $event);
        }

        $this->assertArrayHasKey('order', SamplePayloads::data('order.created'));
        $this->assertArrayHasKey('items', SamplePayloads::data('order.created')['order']);
        $this->assertArrayHasKey('purchase_order', SamplePayloads::data('purchase_order.received'));
    }

    public function test_a_test_fire_sends_a_sample_marked_as_a_test(): void
    {
        $webhook = $this->makeWebhook();

        $delivery = app(ReplayService::class)->testFire($webhook, 'order.created', $this->admin);

        $this->assertSame('success', $delivery->fresh()->status);
        $this->assertDatabaseHas('plg_webhooks_plus_replays', ['delivery_id' => $delivery->id, 'kind' => 'test', 'original_delivery_id' => null]);
        Http::assertSent(fn (HttpRequest $request) => $request->data()['test'] === true
            && $request->data()['event'] === 'order.created'
            && $request->data()['data']['order']['order_number'] === 'ORD-2001');
    }

    public function test_a_test_fire_is_labelled_and_goes_through_the_template_but_not_the_filters(): void
    {
        $this->requireDeliveryHooks();
        $webhook = $this->makeWebhook();
        Filter::create(['organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'event' => '*', 'match' => 'all',
            'conditions' => [['path' => 'data.never', 'operator' => 'exists']], 'is_active' => true]);
        Template::create(['organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'event' => '*', 'mode' => 'fields',
            'definition' => ['fields' => ['event', 'test']], 'is_active' => true]);

        app(ReplayService::class)->testFire($webhook, 'product.created', $this->admin);

        Http::assertSent(fn (HttpRequest $request) => $request->body() === '{"event":"product.created","test":true}'
            && $request->header(DeliveryHooks::HEADER_TEST) === ['true']);
    }

    public function test_unknown_events_are_refused(): void
    {
        $webhook = $this->makeWebhook();

        $this->expectException(DeliveryRefused::class);
        app(ReplayService::class)->testFire($webhook, 'product.exploded', $this->admin);
    }

    public function test_test_fire_over_http(): void
    {
        $webhook = $this->makeWebhook();

        $this->actingAs($this->admin)
            ->postJson(route('plg.webhooks-plus.actions.test', $webhook->id), ['event' => 'product.created'])
            ->assertOk()
            ->assertJsonStructure(['message', 'delivery_id']);

        $this->assertSame(1, WebhookDelivery::where('webhook_id', $webhook->id)->count());
    }
}
