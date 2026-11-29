<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use Inventoros\Plugins\WebhooksPlus\Delivery\SignatureV2;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Models\Filter;
use Inventoros\Plugins\WebhooksPlus\Models\Template;
use Inventoros\Plugins\WebhooksPlus\Support\Settings;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

final class ConfigureEndpointTest extends TestCase
{
    private function send(string $uri, array $data)
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->admin)->postJson($uri, $data);
    }

    public function test_delivery_options_are_validated_within_safe_bounds(): void
    {
        $webhook = $this->makeWebhook();
        $uri = "/p/webhooks-plus/actions/endpoints/{$webhook->id}/options";

        $this->send($uri, ['timeout_seconds' => 10, 'max_attempts' => 3, 'backoff' => [30, 300], 'signature_v2' => true, 'auto_disable_after' => 50])->assertOk();

        $endpoint = Endpoint::for($webhook);
        $this->assertSame([10, 3, [30, 300], ! SignatureV2::coreSigns(), 50], [$endpoint->timeout_seconds, $endpoint->max_attempts, $endpoint->backoff, $endpoint->signature_v2, $endpoint->auto_disable_after]);

        $this->send($uri, ['timeout_seconds' => 120, 'signature_v2' => false])->assertUnprocessable()->assertJsonValidationErrors('timeout_seconds');
        $this->send($uri, ['max_attempts' => 50, 'signature_v2' => false])->assertUnprocessable()->assertJsonValidationErrors('max_attempts');
        $this->send($uri, ['backoff' => [1], 'signature_v2' => false])->assertUnprocessable()->assertJsonValidationErrors('backoff.0');
        $this->send($uri, ['auto_disable_after' => -1, 'signature_v2' => false])->assertUnprocessable();

        $this->send($uri, ['signature_v2' => false])->assertOk();
        $this->assertNull(Endpoint::for($webhook)->timeout_seconds, 'empty means core default');
    }

    public function test_signature_v2_is_not_an_option_when_core_signs_every_delivery(): void
    {
        $this->requireCoreSignatures(true);
        $webhook = $this->makeWebhook();
        Endpoint::for($webhook)->update(['signature_v2' => true]);

        $props = $this->page($this->admin, "/p/webhooks-plus/endpoints/{$webhook->id}/configure")['props'];
        $this->assertTrue($props['coreSignsTimestamps']);
        $this->assertArrayNotHasKey('signature_v2', $props['options']);

        $uri = "/p/webhooks-plus/actions/endpoints/{$webhook->id}/options";
        $this->send($uri, ['timeout_seconds' => 12])->assertOk();
        $this->send($uri, ['timeout_seconds' => 12, 'signature_v2' => false])->assertOk();

        $endpoint = Endpoint::for($webhook);
        $this->assertSame(12, $endpoint->timeout_seconds);
        $this->assertTrue($endpoint->signature_v2, 'the choice made on an older core is left alone');
    }

    public function test_signature_v2_is_an_option_when_core_does_not_sign_timestamps(): void
    {
        $this->requireCoreSignatures(false);
        $webhook = $this->makeWebhook();

        $props = $this->page($this->admin, "/p/webhooks-plus/endpoints/{$webhook->id}/configure")['props'];
        $this->assertFalse($props['coreSignsTimestamps']);
        $this->assertFalse($props['options']['signature_v2']);

        $this->send("/p/webhooks-plus/actions/endpoints/{$webhook->id}/options", ['timeout_seconds' => 12])
            ->assertUnprocessable()->assertJsonValidationErrors('signature_v2');
    }

    public function test_header_values_are_write_only(): void
    {
        $webhook = $this->makeWebhook();
        $uri = "/p/webhooks-plus/actions/endpoints/{$webhook->id}/headers";

        $this->send($uri, ['headers' => [['name' => 'Authorization', 'value' => 'Bearer one'], ['name' => 'X-Tenant', 'value' => 'acme']]])->assertOk();

        $props = $this->page($this->admin, "/p/webhooks-plus/endpoints/{$webhook->id}/configure")['props'];
        $this->assertSame(['Authorization', 'X-Tenant'], $props['options']['header_names']);
        $this->assertStringNotContainsString('Bearer one', json_encode($props));

        // null keeps the stored value; a header left out is removed.
        $this->send($uri, ['headers' => [['name' => 'Authorization', 'value' => null]]])->assertOk();
        $this->assertSame(['Authorization' => 'Bearer one'], Endpoint::for($webhook)->headers);

        $this->send($uri, ['headers' => [['name' => 'X-New', 'value' => null]]])->assertUnprocessable();
        $this->send($uri, ['headers' => [['name' => 'X-Webhook-Signature', 'value' => 'x']]])->assertUnprocessable()->assertJsonValidationErrors('headers');
        $this->send($uri, ['headers' => [['name' => 'X-Ok', 'value' => "a\r\nInjected: 1"]]])->assertUnprocessable();

        $this->send($uri, ['headers' => []])->assertOk();
        $this->assertNull(Endpoint::for($webhook)->headers);
    }

    public function test_filters_are_validated_and_replaced(): void
    {
        $webhook = $this->makeWebhook();
        $uri = "/p/webhooks-plus/actions/endpoints/{$webhook->id}/filters";
        $good = ['event' => 'order.created', 'match' => 'all', 'is_active' => true, 'conditions' => [['path' => 'data.order.total', 'operator' => 'gt', 'value' => 100, 'junk' => 'dropped']]];

        $this->send($uri, ['filters' => [$good, $good]])->assertOk();
        $this->send($uri, ['filters' => [$good]])->assertOk();

        $this->assertSame(1, Filter::where('webhook_id', $webhook->id)->count());
        $this->assertEquals([['path' => 'data.order.total', 'operator' => 'gt', 'value' => 100]], Filter::where('webhook_id', $webhook->id)->value('conditions'));

        $this->send($uri, ['filters' => [['event' => 'nope.event'] + $good]])->assertUnprocessable()->assertJsonValidationErrors('filters.0.event');
        $this->send($uri, ['filters' => [['conditions' => [['path' => 'data.x', 'operator' => 'gt', 'value' => 'ten']]] + $good]])->assertUnprocessable()->assertJsonValidationErrors('filters.0.conditions.0.value');
        $this->assertSame(1, Filter::where('webhook_id', $webhook->id)->count(), 'a rejected save changes nothing');
    }

    public function test_templates_are_validated_before_they_are_stored(): void
    {
        $webhook = $this->makeWebhook();
        $uri = "/p/webhooks-plus/actions/endpoints/{$webhook->id}/templates";

        $this->send($uri, ['templates' => [
            ['event' => '*', 'mode' => 'fields', 'is_active' => true, 'definition' => ['fields' => ['id', 'event']]],
            ['event' => 'order.created', 'mode' => 'map', 'is_active' => true, 'definition' => ['template' => ['ref' => '{{ data.order.order_number }}']]],
        ]])->assertOk();
        $this->assertSame(2, Template::where('webhook_id', $webhook->id)->count());

        $this->send($uri, ['templates' => [['event' => '*', 'mode' => 'map', 'is_active' => true, 'definition' => ['template' => ['x' => "{{ system('id') }}"]]]]])
            ->assertUnprocessable()->assertJsonValidationErrors('templates.0.definition.template');
        $this->send($uri, ['templates' => [['event' => '*', 'mode' => 'php', 'is_active' => true, 'definition' => ['template' => []]]]])->assertUnprocessable();
        $this->send($uri, ['templates' => [
            ['event' => '*', 'mode' => 'fields', 'is_active' => true, 'definition' => ['fields' => ['id']]],
            ['event' => '*', 'mode' => 'fields', 'is_active' => true, 'definition' => ['fields' => ['event']]],
        ]])->assertUnprocessable();
        $this->assertSame(2, Template::where('webhook_id', $webhook->id)->count());
    }

    public function test_preview_renders_and_evaluates_without_sending(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $webhook = $this->makeWebhook();
        $uri = "/p/webhooks-plus/actions/endpoints/{$webhook->id}/preview";

        $response = $this->send($uri, [
            'event' => 'order.created',
            'template' => ['mode' => 'map', 'definition' => ['template' => ['ref' => '{{ data.order.order_number }}', 'n' => '{{ data.order.items | count }}']]],
            'filters' => [['event' => 'order.created', 'match' => 'all', 'is_active' => true, 'conditions' => [['path' => 'data.order.total', 'operator' => 'gt', 'value' => 1000]]]],
        ])->assertOk();

        $this->assertFalse($response->json('delivers'));
        $this->assertSame(['ref' => 'ORD-2001', 'n' => 2], json_decode($response->json('body'), true));

        $past = $this->makeDelivery($webhook, 'success', 'product.created', ['product' => ['sku' => 'REAL-1']]);
        $this->assertStringContainsString('REAL-1', $this->send($uri, ['event' => 'product.created', 'delivery_id' => $past->id])->assertOk()->json('body'));

        $this->send($uri, ['event' => 'order.created', 'template' => ['mode' => 'map', 'definition' => ['template' => ['x' => '{{ a | nope }}']]]])->assertUnprocessable();
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_settings_are_validated_and_saved_per_organization(): void
    {
        $this->send('/p/webhooks-plus/actions/settings', ['retention_days' => 14, 'include_failed' => true, 'auto_disable_after' => 5, 'notify_on_disable' => false])->assertOk();

        $this->assertSame(['retention_days' => 14, 'include_failed' => true, 'auto_disable_after' => 5, 'notify_on_disable' => false], Settings::for($this->organization->id)->all());
        $this->assertSame(Settings::DEFAULTS, Settings::for($this->makeOrganization('Other')->id)->all());

        $this->send('/p/webhooks-plus/actions/settings', ['retention_days' => 0, 'include_failed' => true, 'auto_disable_after' => 5, 'notify_on_disable' => false])->assertUnprocessable();
        $this->send('/p/webhooks-plus/actions/settings', ['retention_days' => 400, 'include_failed' => true, 'auto_disable_after' => 5, 'notify_on_disable' => false])->assertUnprocessable();
    }
}
