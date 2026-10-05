<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Models\WebhookDelivery;
use App\Services\WebhookService;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryRefused;
use Inventoros\Plugins\WebhooksPlus\Delivery\ReplayService;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Models\Filter;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

/**
 * A second organization can neither see nor change the first one's
 * endpoints, deliveries, filters or settings, and ids cannot be probed.
 */
final class TenantIsolationTest extends TestCase
{
    public function test_another_organizations_endpoints_and_deliveries_are_404_everywhere(): void
    {
        Http::fake();
        $other = $this->makeOrganization('Globex');
        $theirAdmin = $this->makeUser($other, 'admin');
        $theirs = $this->makeWebhook($other);
        $theirDelivery = $this->makeDelivery($theirs);

        foreach (["/p/webhooks-plus/endpoints/{$theirs->id}", "/p/webhooks-plus/endpoints/{$theirs->id}/configure", "/p/webhooks-plus/deliveries/{$theirDelivery->id}"] as $uri) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->admin)->get($uri)->assertNotFound();
        }

        foreach ([
            "/p/webhooks-plus/actions/endpoints/{$theirs->id}/options" => ['signature_v2' => true],
            "/p/webhooks-plus/actions/endpoints/{$theirs->id}/headers" => ['headers' => [['name' => 'Authorization', 'value' => 'x']]],
            "/p/webhooks-plus/actions/endpoints/{$theirs->id}/filters" => ['filters' => []],
            "/p/webhooks-plus/actions/endpoints/{$theirs->id}/templates" => ['templates' => []],
            "/p/webhooks-plus/actions/endpoints/{$theirs->id}/preview" => ['event' => 'product.created'],
            "/p/webhooks-plus/actions/endpoints/{$theirs->id}/pause" => [],
            "/p/webhooks-plus/actions/endpoints/{$theirs->id}/resume" => [],
            "/p/webhooks-plus/actions/endpoints/{$theirs->id}/test" => ['event' => 'product.created'],
            "/p/webhooks-plus/actions/endpoints/{$theirs->id}/replay-failed" => ['hours' => 24],
            "/p/webhooks-plus/actions/deliveries/{$theirDelivery->id}/replay" => [],
        ] as $uri => $data) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->admin)->postJson($uri, $data)->assertNotFound();
        }

        $this->assertTrue($theirs->fresh()->is_active);
        $this->assertNull(Endpoint::query()->where('webhook_id', $theirs->id)->first());
        $this->assertSame(1, WebhookDelivery::count());
        Http::assertNothingSent();

        // Their own admin is fine.
        $this->page($theirAdmin, "/p/webhooks-plus/endpoints/{$theirs->id}");
    }

    public function test_the_dashboard_lists_only_the_organizations_own_endpoints(): void
    {
        $mine = $this->makeWebhook();
        $other = $this->makeOrganization('Globex');
        $this->makeDelivery($this->makeWebhook($other), 'failed');

        $ids = collect($this->page($this->admin, '/p/webhooks-plus')['props']['endpoints'])->pluck('id')->all();

        $this->assertSame([$mine->id], $ids);
    }

    public function test_a_preview_cannot_read_another_organizations_delivery(): void
    {
        $mine = $this->makeWebhook();
        $other = $this->makeOrganization('Globex');
        $theirDelivery = $this->makeDelivery($this->makeWebhook($other));

        $this->actingAs($this->admin)
            ->postJson("/p/webhooks-plus/actions/endpoints/{$mine->id}/preview", ['event' => 'product.created', 'delivery_id' => $theirDelivery->id])
            ->assertNotFound();
    }

    public function test_the_replay_service_refuses_a_user_of_another_organization(): void
    {
        $other = $this->makeOrganization('Globex');
        $theirDelivery = $this->makeDelivery($this->makeWebhook($other));

        $this->expectException(DeliveryRefused::class);
        app(ReplayService::class)->replay($theirDelivery, $this->admin);
    }

    public function test_filter_rows_only_ever_apply_to_their_own_organizations_webhook(): void
    {
        $this->requireDeliveryHooks();
        Http::fake(['*' => Http::response('ok', 200)]);
        $mine = $this->makeWebhook();
        $other = $this->makeOrganization('Globex');
        $theirs = $this->makeWebhook($other);

        // A row claiming my webhook but another organization's id is ignored.
        Filter::create(['organization_id' => $other->id, 'webhook_id' => $mine->id, 'event' => '*', 'match' => 'all',
            'conditions' => [['path' => 'data.never', 'operator' => 'exists']], 'is_active' => true]);

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        $this->assertSame(1, WebhookDelivery::where('webhook_id', $mine->id)->count());
        $this->assertSame(0, WebhookDelivery::where('webhook_id', $theirs->id)->count(), 'core sends each organization only its own events');
    }
}
