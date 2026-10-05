<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Models\WebhookDelivery;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryHooks;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryRefused;
use Inventoros\Plugins\WebhooksPlus\Delivery\ReplayService;
use Inventoros\Plugins\WebhooksPlus\Models\Replay;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

final class ReplayTest extends TestCase
{
    /** @var callable|null */
    private $responder = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn ($request) => $this->responder !== null ? ($this->responder)($request) : Http::response('ok', 200));
    }

    private function replays(): ReplayService
    {
        return app(ReplayService::class);
    }

    public function test_a_replay_resends_the_original_envelope_as_a_new_core_delivery(): void
    {
        $webhook = $this->makeWebhook();
        $original = $this->makeDelivery($webhook, 'failed');

        $new = $this->replays()->replay($original, $this->admin);

        $this->assertNotSame($original->id, $new->id);
        $this->assertEquals($original->payload, $new->fresh()->payload, 'MySQL JSON columns may reorder keys');
        $this->assertSame('success', $new->fresh()->status);
        $this->assertSame('failed', $original->fresh()->status, 'the original stays as it was');
        $this->assertDatabaseHas('plg_webhooks_plus_replays', ['delivery_id' => $new->id, 'original_delivery_id' => $original->id, 'kind' => 'replay', 'requested_by' => $this->admin->id]);
        Http::assertSentCount(1);
    }

    public function test_a_replay_carries_the_same_idempotency_key_and_says_it_is_a_replay(): void
    {
        $this->requireDeliveryHooks();
        $webhook = $this->makeWebhook();
        $original = $this->makeDelivery($webhook, 'failed');

        $this->replays()->replay($original, $this->admin);

        Http::assertSent(fn (HttpRequest $request) => $request->header(DeliveryHooks::HEADER_ID) === [$original->payload['id']]
            && $request->header(DeliveryHooks::HEADER_REPLAY) === ['true']
            && $request->header(DeliveryHooks::HEADER_ORIGINAL) === [(string) $original->id]
            && $request->header('X-Webhook-Delivery')[0] !== (string) $original->id);
    }

    public function test_replaying_a_replay_resends_the_original(): void
    {
        $webhook = $this->makeWebhook();
        $original = $this->makeDelivery($webhook, 'failed');
        $first = $this->replays()->replay($original, $this->admin);
        Cache::lock('plg:webhooks-plus:replay:'.$original->id)->forceRelease();

        $second = $this->replays()->replay($first, $this->admin);

        $this->assertSame($original->id, Replay::where('delivery_id', $second->id)->value('original_delivery_id'));
    }

    public function test_a_double_submitted_replay_is_refused(): void
    {
        $webhook = $this->makeWebhook();
        $original = $this->makeDelivery($webhook, 'failed');

        $this->replays()->replay($original, $this->admin);

        $this->expectException(DeliveryRefused::class);
        $this->replays()->replay($original, $this->admin);
    }

    public function test_a_paused_endpoint_is_not_replayed_to(): void
    {
        $webhook = $this->makeWebhook();
        $original = $this->makeDelivery($webhook, 'failed');
        $webhook->update(['is_active' => false]);

        try {
            $this->replays()->replay($original, $this->admin);
            $this->fail('A paused endpoint must refuse replays.');
        } catch (DeliveryRefused $e) {
            $this->assertStringContainsString('paused', $e->getMessage());
        }

        $this->assertSame(1, WebhookDelivery::count());
        Http::assertNothingSent();
    }

    public function test_bulk_replay_resends_each_failed_original_once_and_is_idempotent(): void
    {
        $webhook = $this->makeWebhook();
        $failedA = $this->makeDelivery($webhook, 'failed');
        $failedB = $this->makeDelivery($webhook, 'failed');
        $this->makeDelivery($webhook, 'success');
        $old = $this->makeDelivery($webhook, 'failed', createdAt: now()->subDays(3)->toDateTimeString());
        $otherWebhook = $this->makeWebhook();
        $this->makeDelivery($otherWebhook, 'failed');

        $first = $this->replays()->replayFailed($webhook, $this->admin, 24);

        $this->assertSame(2, $first['queued']);
        $this->assertEqualsCanonicalizing([$failedA->id, $failedB->id], Replay::where('batch', $first['batch'])->pluck('original_delivery_id')->all());
        $this->assertNull(Replay::where('original_delivery_id', $old->id)->first(), 'outside the window');

        $second = $this->replays()->replayFailed($webhook, $this->admin, 24);

        $this->assertSame(0, $second['queued']);
        $this->assertSame(2, $second['skipped']);
        Http::assertSentCount(2);
    }

    public function test_bulk_replay_retries_an_original_whose_replay_also_failed_but_not_both(): void
    {
        $this->responder = Http::sequence()->push('down', 503)->push('ok', 200);
        $webhook = $this->makeWebhook();
        $original = $this->makeDelivery($webhook, 'failed');

        try {
            $this->replays()->replay($original, $this->admin);
        } catch (\Throwable) {
            // sync queue: the failed send surfaces here; the delivery is marked failed
        }
        $failedReplay = Replay::where('original_delivery_id', $original->id)->value('delivery_id');
        $this->assertSame('failed', WebhookDelivery::find($failedReplay)->status);

        $result = $this->replays()->replayFailed($webhook, $this->admin, 24);

        $this->assertSame(1, $result['queued'], 'the original and its failed replay are one original');
        $this->assertSame(2, Replay::where('original_delivery_id', $original->id)->count());
    }

    public function test_bulk_replay_skips_test_fires(): void
    {
        $webhook = $this->makeWebhook();
        $test = $this->makeDelivery($webhook, 'failed');
        Replay::create(['organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'delivery_id' => $test->id, 'kind' => 'test', 'created_at' => now()]);

        $this->assertSame(0, $this->replays()->replayFailed($webhook, $this->admin, 24)['queued']);
    }

    public function test_replay_actions_over_http(): void
    {
        $webhook = $this->makeWebhook();
        $original = $this->makeDelivery($webhook, 'failed');

        $this->actingAs($this->admin)
            ->post(route('plg.webhooks-plus.actions.replay', $original->id))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($this->admin)
            ->postJson(route('plg.webhooks-plus.actions.replay-failed', $webhook->id), ['hours' => 24])
            ->assertOk()
            ->assertJson(['queued' => 0, 'skipped' => 1]);

        $this->actingAs($this->admin)
            ->postJson(route('plg.webhooks-plus.actions.replay-failed', $webhook->id), ['hours' => 5])
            ->assertUnprocessable();
    }
}
