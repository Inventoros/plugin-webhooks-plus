<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\PublicHostGuard;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryRefused;
use Inventoros\Plugins\WebhooksPlus\Delivery\ReplayService;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Replays and test fires are refused for private, loopback, link-local and
 * metadata destinations before anything is queued, and core checks again
 * when it sends (DNS rebinding). Webhooks+ never sends HTTP itself.
 */
final class DestinationSafetyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response('ok', 200)]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function privateDestinations(): array
    {
        return [
            'loopback' => ['http://127.0.0.1/hook'],
            'loopback v6' => ['http://[::1]/hook'],
            'rfc1918 10/8' => ['https://10.0.0.5/hook'],
            'rfc1918 192.168/16' => ['https://192.168.1.20/hook'],
            'rfc1918 172.16/12' => ['https://172.16.4.4/hook'],
            'cloud metadata' => ['http://169.254.169.254/latest/meta-data/'],
            'localhost name' => ['http://localhost/hook'],
            'unspecified' => ['http://0.0.0.0/hook'],
        ];
    }

    /**
     * Stored straight through the model: the core form would refuse most of
     * these, but a URL can also be stored over the API or have been valid
     * when it was saved.
     */
    private function webhookAt(string $url): Webhook
    {
        return $this->makeWebhook(url: $url);
    }

    #[DataProvider('privateDestinations')]
    public function test_replays_to_private_destinations_are_refused_before_queueing(string $url): void
    {
        $webhook = $this->webhookAt($url);
        $original = $this->makeDelivery($webhook, 'failed');

        try {
            app(ReplayService::class)->replay($original, $this->admin);
            $this->fail("Replay to {$url} must be refused.");
        } catch (DeliveryRefused $e) {
            $this->assertStringContainsString('public address', $e->getMessage());
        }

        $this->assertSame(1, WebhookDelivery::count(), 'no new delivery was logged');
        Http::assertNothingSent();
    }

    #[DataProvider('privateDestinations')]
    public function test_test_fires_to_private_destinations_are_refused(string $url): void
    {
        $webhook = $this->webhookAt($url);

        $this->actingAs($this->admin)
            ->post(route('plg.webhooks-plus.actions.test', $webhook->id), ['event' => 'product.created'])
            ->assertSessionHas('error');

        $this->assertSame(0, WebhookDelivery::count());
        Http::assertNothingSent();
    }

    #[DataProvider('privateDestinations')]
    public function test_bulk_replay_to_private_destinations_is_refused(string $url): void
    {
        $webhook = $this->webhookAt($url);
        $this->makeDelivery($webhook, 'failed');

        $this->expectException(DeliveryRefused::class);
        app(ReplayService::class)->replayFailed($webhook, $this->admin, 24);
    }

    /**
     * DNS rebinding: the name looked public when the replay was queued and
     * points at a private address when it is sent. Core's send-time check
     * (PublicHostGuard in WebhookDeliveryJob) refuses it.
     */
    public function test_a_destination_that_turns_private_after_queueing_is_refused_by_core_at_send_time(): void
    {
        $this->trustDestinationsAtQueueTime();
        $webhook = $this->webhookAt('https://10.0.0.5/hook');
        $original = $this->makeDelivery($webhook, 'failed');

        try {
            app(ReplayService::class)->replay($original, $this->admin);
        } catch (\RuntimeException $e) {
            // The sync queue surfaces core's refusal; a worker would log it and retry.
            $this->assertStringContainsString('non-public', $e->getMessage());
        }

        Http::assertNothingSent();
        $replayed = WebhookDelivery::query()->whereKeyNot($original->id)->firstOrFail();
        $this->assertNotSame('success', $replayed->status);
        $this->assertStringContainsString('non-public', (string) $replayed->response_body);
    }

    public function test_a_hostname_that_resolves_to_loopback_is_refused(): void
    {
        // localtest.me is public DNS that answers 127.0.0.1.
        if (PublicHostGuard::resolveHost('localtest.me') === []) {
            $this->markTestSkipped('No DNS in this environment.');
        }

        $webhook = $this->webhookAt('https://localtest.me/hook');
        $original = $this->makeDelivery($webhook, 'failed');

        $this->expectException(DeliveryRefused::class);
        app(ReplayService::class)->replay($original, $this->admin);
    }

    public function test_a_hostname_that_resolves_to_loopback_is_refused_by_core_even_when_queued(): void
    {
        if (PublicHostGuard::resolveHost('localtest.me') === []) {
            $this->markTestSkipped('No DNS in this environment.');
        }

        $this->trustDestinationsAtQueueTime();
        $webhook = $this->webhookAt('https://localtest.me/hook');

        try {
            app(ReplayService::class)->testFire($webhook, 'product.created', $this->admin);
        } catch (\RuntimeException) {
        }

        Http::assertNothingSent();
    }

    public function test_custom_headers_and_templates_cannot_change_the_destination(): void
    {
        $webhook = $this->makeWebhook();
        Endpoint::for($webhook)->update(['headers' => ['X-Forwarded-Host' => '127.0.0.1', 'X-Original-Url' => 'http://169.254.169.254/']]);

        app(ReplayService::class)->testFire($webhook, 'product.created', $this->admin);

        Http::assertSent(fn ($request) => $request->url() === 'https://93.184.215.14/hook');
        Http::assertSentCount(1);
    }

    public function test_non_http_schemes_are_refused(): void
    {
        $webhook = $this->webhookAt('ftp://93.184.215.14/hook');

        $this->expectException(DeliveryRefused::class);
        app(ReplayService::class)->testFire($webhook, 'product.created', $this->admin);
    }
}
