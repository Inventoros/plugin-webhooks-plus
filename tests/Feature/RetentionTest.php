<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Inventoros\Plugins\WebhooksPlus\Models\Attempt;
use Inventoros\Plugins\WebhooksPlus\Models\Replay;
use Inventoros\Plugins\WebhooksPlus\Services\RetentionService;
use Inventoros\Plugins\WebhooksPlus\Support\Settings;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

final class RetentionTest extends TestCase
{
    public function test_old_rows_are_pruned_per_organization_and_failed_ones_are_kept_by_default(): void
    {
        Settings::for($this->organization->id)->put(['retention_days' => 7]);
        $webhook = $this->makeWebhook();
        $oldOk = $this->makeDelivery($webhook, 'success', createdAt: now()->subDays(10)->toDateTimeString());
        $oldFailed = $this->makeDelivery($webhook, 'failed', createdAt: now()->subDays(10)->toDateTimeString());
        $recent = $this->makeDelivery($webhook, 'success', createdAt: now()->subDays(2)->toDateTimeString());
        Attempt::create(['organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'delivery_id' => $recent->id, 'attempt' => 1, 'successful' => true, 'status_code' => 200, 'duration_ms' => 5, 'created_at' => now()->subDays(8)]);
        Replay::create(['organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'delivery_id' => $recent->id, 'kind' => 'test', 'created_at' => now()->subDays(8)]);

        $other = $this->makeOrganization('Other');
        $theirOld = $this->makeDelivery($this->makeWebhook($other), 'success', createdAt: now()->subDays(10)->toDateTimeString());

        $result = app(RetentionService::class)->prune($this->organization->id);

        $this->assertSame(['deliveries' => 1, 'attempts' => 1, 'replays' => 1], $result);
        $this->assertNull(WebhookDelivery::find($oldOk->id));
        $this->assertNotNull(WebhookDelivery::find($oldFailed->id));
        $this->assertNotNull(WebhookDelivery::find($recent->id));
        $this->assertNotNull(WebhookDelivery::find($theirOld->id), 'another organization is untouched');
    }

    public function test_include_failed_prunes_failed_deliveries_too(): void
    {
        Settings::for($this->organization->id)->put(['retention_days' => 7, 'include_failed' => true]);
        $webhook = $this->makeWebhook();
        $oldFailed = $this->makeDelivery($webhook, 'failed', createdAt: now()->subDays(10)->toDateTimeString());

        app(RetentionService::class)->prune($this->organization->id);

        $this->assertNull(WebhookDelivery::find($oldFailed->id));
    }

    public function test_the_command_prunes_every_organization_with_webhooks(): void
    {
        Settings::for($this->organization->id)->put(['retention_days' => 1]);
        $old = $this->makeDelivery($this->makeWebhook(), 'success', createdAt: now()->subDays(3)->toDateTimeString());

        $this->artisan('webhooks-plus:prune')->assertSuccessful();

        $this->assertNull(WebhookDelivery::find($old->id));
        $this->assertTrue(Webhook::query()->exists(), 'webhooks themselves are never pruned');
    }

    public function test_the_prune_is_scheduled_nightly(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'webhooks-plus:prune'));

        $this->assertCount(1, $events);
        $this->assertSame('50 3 * * *', $events->first()->expression);
    }
}
