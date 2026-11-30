<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Jobs\WebhookDeliveryJob;
use App\Services\WebhookService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryHooks;
use Inventoros\Plugins\WebhooksPlus\Delivery\SignatureV2;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Models\Template;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

/**
 * Templates, custom headers, signature v2, idempotency headers, timeout
 * and retry overrides, all applied through core's delivery job.
 */
final class DeliveryShapingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDeliveryHooks();
        Http::fake(['*' => Http::response('ok', 200)]);
    }

    public function test_a_template_shapes_the_body_and_core_signs_what_is_sent(): void
    {
        $webhook = $this->makeWebhook();
        Template::create([
            'organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'event' => 'order.created', 'mode' => 'map',
            'definition' => ['template' => ['ref' => '{{ data.order.order_number }}', 'total' => '{{ data.order.total | float }}', 'channel' => '{{ data.order.channel | default:"web" }}']],
            'is_active' => true,
        ]);

        WebhookService::dispatch('order.created', ['order' => ['order_number' => 'ORD-9', 'total' => '19.90', 'customer_email' => 'private@example.com']], $this->organization->id);

        Http::assertSent(function (HttpRequest $request) use ($webhook) {
            return $request->body() === '{"ref":"ORD-9","total":19.9,"channel":"web"}'
                && hash_equals(WebhookService::sign($request->body(), $webhook->secret), $request->header('X-Webhook-Signature')[0]);
        });
    }

    public function test_a_template_keeps_the_key_order_it_was_written_in_on_every_database(): void
    {
        $webhook = $this->makeWebhook();
        Template::create([
            'organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'event' => '*', 'mode' => 'map',
            'definition' => ['template' => ['zz_reference_number' => '{{ id }}', 'b' => 1, 'a' => 2]],
            'is_active' => true,
        ]);

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        Http::assertSent(fn (HttpRequest $request) => array_keys(json_decode($request->body(), true)) === ['zz_reference_number', 'b', 'a']);
    }

    public function test_an_event_specific_template_wins_over_the_default_one_and_fields_mode_drops_the_rest(): void
    {
        $webhook = $this->makeWebhook();
        Template::create(['organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'event' => '*', 'mode' => 'fields', 'definition' => ['fields' => ['event']], 'is_active' => true]);
        Template::create(['organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'event' => 'product.created', 'mode' => 'fields', 'definition' => ['fields' => ['id', 'data.product.sku']], 'is_active' => true]);

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P-1', 'price' => '9.00']], $this->organization->id);
        WebhookService::dispatch('order.created', ['order' => ['order_number' => 'ORD-1']], $this->organization->id);

        $bodies = collect(Http::recorded())->map(fn ($pair) => json_decode($pair[0]->body(), true))->all();
        $this->assertSame(['P-1'], [$bodies[0]['data']['product']['sku']]);
        $this->assertSame(['id', 'data'], array_keys($bodies[0]));
        $this->assertSame(['event' => 'order.created'], $bodies[1]);
    }

    public function test_a_broken_template_never_falls_back_to_the_full_payload(): void
    {
        $webhook = $this->makeWebhook();
        Template::create([
            'organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'event' => '*', 'mode' => 'map',
            // Stored invalid (bypassing the controller's validation).
            'definition' => ['template' => ['x' => '{{ data.order | exec:"ls" }}']],
            'is_active' => true,
        ]);

        WebhookService::dispatch('order.created', ['order' => ['customer_email' => 'private@example.com']], $this->organization->id);

        Http::assertSent(function (HttpRequest $request) {
            $body = json_decode($request->body(), true);

            return ! str_contains($request->body(), 'private@example.com')
                && $body['event'] === 'order.created'
                && isset($body['template_error']);
        });
    }

    public function test_custom_headers_are_sent_and_encrypted_at_rest(): void
    {
        $webhook = $this->makeWebhook();
        Endpoint::for($webhook)->update(['headers' => ['Authorization' => 'Bearer s3cret-token', 'X-Tenant' => 'acme']]);

        $raw = DB::table('plg_webhooks_plus_endpoints')->where('webhook_id', $webhook->id)->value('headers');
        $this->assertStringNotContainsString('s3cret-token', (string) $raw);
        $this->assertArrayNotHasKey('headers', Endpoint::for($webhook)->toArray());

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        Http::assertSent(fn (HttpRequest $request) => $request->header('Authorization') === ['Bearer s3cret-token'] && $request->header('X-Tenant') === ['acme']);
    }

    public function test_a_stored_header_cannot_override_core_or_webhooks_plus_headers(): void
    {
        $webhook = $this->makeWebhook();
        Endpoint::for($webhook)->update(['headers' => ['X-Webhook-Signature' => 'forged', 'X-Webhook-Id' => 'forged', 'X-Ok' => '1']]);

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        Http::assertSent(fn (HttpRequest $request) => $request->header('X-Webhook-Signature')[0] !== 'forged'
            && $request->header('X-Webhook-Id')[0] !== 'forged'
            && $request->header('X-Ok') === ['1']);
    }

    public function test_core_signs_every_delivery_and_the_plugin_adds_no_signature_of_its_own(): void
    {
        $this->requireCoreSignatures(true);
        $webhook = $this->makeWebhook();
        Endpoint::for($webhook)->update(['signature_v2' => true]); // set while on an older core
        $this->travelTo(now()->setTimestamp(1_800_000_000));

        $shaped = apply_filters('webhook_delivery_request', ['body' => '{}', 'headers' => [], 'timeout' => 30], $this->makeDelivery($webhook, 'pending'), $webhook);
        $this->assertArrayNotHasKey(SignatureV2::HEADER, $shaped['headers']);
        $this->assertArrayNotHasKey(SignatureV2::TIMESTAMP_HEADER, $shaped['headers']);

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        Http::assertSent(function (HttpRequest $request) use ($webhook) {
            $header = $request->header(SignatureV2::HEADER);
            $timestamp = $request->header(SignatureV2::TIMESTAMP_HEADER);

            return count($header) === 1 && preg_match('/^[0-9a-f]{64}$/', $header[0]) === 1
                && $timestamp === ['1800000000']
                // The documented receiver check accepts what core sends.
                && SignatureV2::verify($request->body(), $header[0], $webhook->secret, 1_800_000_010, timestampHeader: $timestamp[0])
                && ! SignatureV2::verify($request->body(), $header[0], $webhook->secret, 1_800_000_000 + 3600, timestampHeader: $timestamp[0]);
        });
    }

    public function test_core_signs_endpoints_the_plugin_was_never_told_to_sign(): void
    {
        $this->requireCoreSignatures(true);
        $webhook = $this->makeWebhook();

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        Http::assertSent(fn (HttpRequest $request) => SignatureV2::verify(
            $request->body(), $request->header(SignatureV2::HEADER)[0], $webhook->secret, now()->getTimestamp(),
            timestampHeader: $request->header(SignatureV2::TIMESTAMP_HEADER)[0],
        ));
    }

    public function test_signature_v2_verifies_on_the_receiver(): void
    {
        $this->requireCoreSignatures(false);
        $webhook = $this->makeWebhook();
        Endpoint::for($webhook)->update(['signature_v2' => true]);
        $this->travelTo(now()->setTimestamp(1_800_000_000));

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        Http::assertSent(function (HttpRequest $request) use ($webhook) {
            $header = $request->header(SignatureV2::HEADER)[0] ?? '';

            return $request->header(SignatureV2::TIMESTAMP_HEADER) === ['1800000000']
                && SignatureV2::verify($request->body(), $header, $webhook->secret, 1_800_000_010)
                && ! SignatureV2::verify($request->body(), $header, $webhook->secret, 1_800_000_000 + 3600)
                // The receiver snippet from the README, verbatim logic:
                && hash_equals(hash_hmac('sha256', '1800000000.'.$request->body(), $webhook->secret), explode('v1=', $header)[1]);
        });
    }

    public function test_signature_v2_is_off_by_default(): void
    {
        $this->requireCoreSignatures(false);
        $this->makeWebhook();

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        Http::assertSent(fn (HttpRequest $request) => $request->header(SignatureV2::HEADER) === []);
    }

    public function test_every_delivery_carries_the_event_id_as_an_idempotency_key(): void
    {
        $this->makeWebhook();

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);

        Http::assertSent(fn (HttpRequest $request) => $request->header(DeliveryHooks::HEADER_ID)[0] === $request->data()['id']
            && str_starts_with($request->header(DeliveryHooks::HEADER_ID)[0], 'wh_')
            && $request->header(DeliveryHooks::HEADER_REPLAY) === []);
    }

    public function test_retry_policy_and_timeout_overrides_are_bounded(): void
    {
        $webhook = $this->makeWebhook();
        Endpoint::for($webhook)->update(['max_attempts' => 3, 'backoff' => [30, 600], 'timeout_seconds' => 8]);
        $delivery = $this->makeDelivery($webhook, 'pending');

        $job = new WebhookDeliveryJob($delivery);
        $this->assertSame(3, $job->tries);
        $this->assertSame([30, 600], $job->backoff);

        $request = DeliveryHooks::request(['body' => '{}', 'headers' => [], 'timeout' => 30], $delivery, $webhook);
        $this->assertSame(8, $request['timeout']);

        // Out-of-range values stored by hand are clamped again.
        Endpoint::for($webhook)->update(['max_attempts' => 99, 'backoff' => [1, 999999], 'timeout_seconds' => 300]);
        $job = new WebhookDeliveryJob($delivery->fresh());
        $this->assertSame(DeliveryHooks::MAX_ATTEMPTS, $job->tries);
        $this->assertSame([DeliveryHooks::MIN_BACKOFF, DeliveryHooks::MAX_BACKOFF], $job->backoff);
        $this->assertSame(DeliveryHooks::MAX_TIMEOUT, DeliveryHooks::request(['body' => '{}', 'headers' => [], 'timeout' => 30], $delivery, $webhook)['timeout']);
    }

    public function test_endpoints_without_options_keep_core_defaults(): void
    {
        $webhook = $this->makeWebhook();
        $job = new WebhookDeliveryJob($this->makeDelivery($webhook, 'pending'));

        $this->assertSame(5, $job->tries);
        $this->assertSame([60, 300, 1800, 7200, 86400], $job->backoff);
    }
}
