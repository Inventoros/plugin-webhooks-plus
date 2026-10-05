<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryRefused;
use Inventoros\Plugins\WebhooksPlus\Delivery\ReplayService;
use Inventoros\Plugins\WebhooksPlus\Support\Permissions;

/**
 * Replay, bulk replay of failed deliveries, and test fires. Each needs
 * webhooks-plus.replay and works on the user's organization only. Nothing
 * is sent from the request: core's queued delivery job sends it.
 */
final class DeliveriesController extends Controller
{
    public function replay(Request $request, string $delivery, ReplayService $replays): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::REPLAY), 403);
        $original = Lookup::delivery($user, $delivery);

        return $this->respond($request, function () use ($replays, $original, $user) {
            $new = $replays->replay($original, $user);

            return [__('webhooks-plus::messages.replayed', ['id' => $new->id]), ['delivery_id' => $new->id]];
        });
    }

    public function replayFailed(Request $request, string $webhook, ReplayService $replays): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::REPLAY), 403);
        $hook = Lookup::webhook($user, $webhook);

        $validated = $request->validate([
            'hours' => ['required', 'integer', 'in:'.implode(',', ReplayService::BULK_WINDOWS)],
        ]);

        return $this->respond($request, function () use ($replays, $hook, $user, $validated) {
            $result = $replays->replayFailed($hook, $user, (int) $validated['hours']);

            return [__('webhooks-plus::messages.bulk_replayed', ['queued' => $result['queued'], 'skipped' => $result['skipped']]), $result];
        });
    }

    public function test(Request $request, string $webhook, ReplayService $replays): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::REPLAY), 403);
        $hook = Lookup::webhook($user, $webhook);

        $validated = $request->validate([
            'event' => ['required', 'string', 'max:150'],
        ]);

        return $this->respond($request, function () use ($replays, $hook, $user, $validated) {
            $delivery = $replays->testFire($hook, $validated['event'], $user);

            return [__('webhooks-plus::messages.test_sent', ['event' => $validated['event']]), ['delivery_id' => $delivery->id]];
        });
    }

    /**
     * @param  callable(): array{0: string, 1: array<string, mixed>}  $action
     */
    private function respond(Request $request, callable $action): RedirectResponse|JsonResponse
    {
        try {
            [$message, $data] = $action();
        } catch (DeliveryRefused $e) {
            return $request->expectsJson()
                ? response()->json(['message' => $e->getMessage()], 422)
                : back()->with('error', $e->getMessage());
        }

        return $request->expectsJson()
            ? response()->json(['message' => $message] + $data)
            : back()->with('success', $message);
    }
}
