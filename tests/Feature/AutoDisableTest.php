<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Jobs\WebhookDeliveryJob;
use App\Models\Notification;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\WebhooksPlus\Delivery\EndpointState;
use Inventoros\Plugins\WebhooksPlus\Models\Attempt;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Models\Replay;
use Inventoros\Plugins\WebhooksPlus\Support\Permissions;
use Inventoros\Plugins\WebhooksPlus\Support\Settings;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

/**
 * The circuit breaker: N consecutive failed attempts pause the endpoint
 * (core's is_active switch), tell the managers, and stop further sends.
 */
final class AutoDisableTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDeliveryHooks();
    }

    private function attemptDelivery(Webhook $webhook): void
    {
        $delivery = $this->makeDelivery($webhook, 'pending');

        try {
            (new WebhookDeliveryJob($delivery))->handle();
        } catch (\Throwable) {
            // A failed attempt throws so the queue retries it.
        }
    }

    public function test_consecutive_failures_pause_the_endpoint_and_notify_managers(): void
    {
        Http::fake(['*' => Http::response('down', 503)]);
        Settings::for($this->organization->id)->put(['auto_disable_after' => 3]);
        $webhook = $this->makeWebhook();
        $disabled = [];
        add_action('webhooks_plus_endpoint_disabled', function ($hook, $reason) use (&$disabled) {
            $disabled[] = [$hook->id, $reason];
        });

        $this->attemptDelivery($webhook);
        $this->attemptDelivery($webhook);
        $this->assertTrue($webhook->fresh()->is_active);
        $this->assertSame(2, Endpoint::for($webhook)->consecutive_failures);

        $this->attemptDelivery($webhook);

        $this->assertFalse($webhook->fresh()->is_active);
        $endpoint = Endpoint::for($webhook);
        $this->assertNotNull($endpoint->auto_disabled_at);
        $this->assertStringContainsString('3 consecutive failed attempts (last: HTTP 503)', $endpoint->disabled_reason);
        $this->assertCount(1, $disabled);

        $notified = Notification::where('type', 'webhooks_plus_endpoint_disabled')->pluck('user_id')->all();
        $this->assertSame([$this->admin->id], $notified, 'admins hold webhooks-plus.manage and manage_organization; members do not');
        $this->assertSame('/p/webhooks-plus/endpoints/'.$webhook->id, Notification::where('type', 'webhooks_plus_endpoint_disabled')->value('action_url'), 'the notification opens the endpoint page');

        // Paused: core sends nothing more.
        $this->attemptDelivery($webhook);
        Http::assertSentCount(3);
        $this->assertSame(3, Attempt::where('webhook_id', $webhook->id)->count());
    }

    public function test_a_success_resets_the_count(): void
    {
        Http::fake(['*' => Http::sequence()->push('down', 500)->push('down', 500)->push('ok', 200)->push('down', 500)->push('down', 500)]);
        Settings::for($this->organization->id)->put(['auto_disable_after' => 3]);
        $webhook = $this->makeWebhook();

        for ($i = 0; $i < 5; $i++) {
            $this->attemptDelivery($webhook);
        }

        $this->assertTrue($webhook->fresh()->is_active);
        $this->assertSame(2, Endpoint::for($webhook)->consecutive_failures);
        $this->assertNotNull(Endpoint::for($webhook)->last_success_at);
    }

    public function test_the_endpoint_threshold_overrides_the_default_and_zero_turns_it_off(): void
    {
        Http::fake(['*' => Http::response('down', 500)]);
        $off = $this->makeWebhook();
        Endpoint::for($off)->update(['auto_disable_after' => 0]);
        $quick = $this->makeWebhook();
        Endpoint::for($quick)->update(['auto_disable_after' => 1]);

        for ($i = 0; $i < 25; $i++) {
            $this->attemptDelivery($off);
        }
        $this->attemptDelivery($quick);

        $this->assertTrue($off->fresh()->is_active);
        $this->assertFalse($quick->fresh()->is_active);
    }

    public function test_failed_test_fires_do_not_count(): void
    {
        Http::fake(['*' => Http::response('down', 500)]);
        $webhook = $this->makeWebhook();
        Endpoint::for($webhook)->update(['auto_disable_after' => 1]);
        $delivery = $this->makeDelivery($webhook, 'pending');
        Replay::create(['organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'delivery_id' => $delivery->id, 'kind' => 'test', 'created_at' => now()]);

        try {
            (new WebhookDeliveryJob($delivery))->handle();
        } catch (\Throwable) {
        }

        $this->assertTrue($webhook->fresh()->is_active);
        $this->assertSame(0, Endpoint::for($webhook)->consecutive_failures);
    }

    public function test_only_one_worker_trips_the_breaker(): void
    {
        $webhook = $this->makeWebhook();
        $state = app(EndpointState::class);

        $this->assertTrue($state->autoDisable($webhook, 20, 'HTTP 500'));
        $this->assertFalse($state->autoDisable($webhook->fresh(), 21, 'HTTP 500'));
        $this->assertSame(1, Notification::where('type', 'webhooks_plus_endpoint_disabled')->count());
    }

    public function test_the_pause_is_announced_to_other_endpoints_as_a_webhook_event(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $failing = $this->makeWebhook();
        $watcher = $this->makeWebhook(events: [EndpointState::DISABLED_EVENT]);

        app(EndpointState::class)->autoDisable($failing, 20, 'HTTP 500');

        $this->assertSame(1, WebhookDelivery::where('webhook_id', $watcher->id)->where('event', EndpointState::DISABLED_EVENT)->count());
        Http::assertSent(fn ($request) => $request->data()['data']['webhook']['id'] === $failing->id && ! str_contains($request->body(), $failing->url));
    }

    public function test_resume_restarts_deliveries_and_clears_the_count(): void
    {
        $webhook = $this->makeWebhook();
        Endpoint::for($webhook)->update(['consecutive_failures' => 20]);
        app(EndpointState::class)->autoDisable($webhook, 20, 'HTTP 500');

        $this->actingAs($this->admin)->post(route('plg.webhooks-plus.actions.resume', $webhook->id))->assertSessionHas('success');

        $this->assertTrue($webhook->fresh()->is_active);
        $endpoint = Endpoint::for($webhook);
        $this->assertSame(0, $endpoint->consecutive_failures);
        $this->assertNull($endpoint->auto_disabled_at);
        $this->assertNull($endpoint->disabled_reason);
    }

    public function test_manual_pause_records_who_paused_it(): void
    {
        $webhook = $this->makeWebhook();

        $this->actingAs($this->admin)->post(route('plg.webhooks-plus.actions.pause', $webhook->id))->assertSessionHas('success');

        $this->assertFalse($webhook->fresh()->is_active);
        $this->assertSame('Paused by '.$this->admin->name, Endpoint::for($webhook)->disabled_reason);
    }

    public function test_notifications_can_be_turned_off(): void
    {
        Settings::for($this->organization->id)->put(['notify_on_disable' => false]);

        app(EndpointState::class)->autoDisable($this->makeWebhook(), 20, 'HTTP 500');

        $this->assertSame(0, Notification::count());
        $this->assertTrue(Permissions::allows($this->admin, Permissions::MANAGE));
    }
}
