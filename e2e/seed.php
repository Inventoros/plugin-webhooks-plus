<?php

/**
 * Seeds the README screenshots: run from the Inventoros root after
 * `php artisan db:seed --class=E2ETestSeeder` and activating the plugin.
 *
 *     php plugins/webhooks-plus/e2e/seed.php
 *
 * Adds three webhooks to the E2E organization with a month of made-up
 * deliveries and attempts (no HTTP is sent), a filter, a template, custom
 * headers and one endpoint paused by the circuit breaker. Prints the ids the
 * screenshot spec opens as JSON. Safe to run again.
 */

declare(strict_types=1);

use App\Models\Auth\Organization;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;
use Inventoros\Plugins\WebhooksPlus\Delivery\SamplePayloads;
use Inventoros\Plugins\WebhooksPlus\Models\Attempt;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Models\Filter;
use Inventoros\Plugins\WebhooksPlus\Models\Replay;
use Inventoros\Plugins\WebhooksPlus\Models\Template;

$root = getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

App\Models\System\SystemSetting::set('installed', true, 'boolean');

$admin = User::where('email', 'e2e-test@inventoros.test')->firstOrFail();
$organization = Organization::findOrFail($admin->organization_id);

Webhook::query()->where('organization_id', $organization->id)->whereIn('name', ['ERP order sync', 'Warehouse 3 Slack relay', 'Legacy BI collector'])->delete();

mt_srand(42);

$make = static function (string $name, string $url, array $events, bool $active) use ($organization, $admin): Webhook {
    return Webhook::create([
        'organization_id' => $organization->id,
        'name' => $name,
        'url' => $url,
        'events' => $events,
        'is_active' => $active,
        'created_by' => $admin->id,
    ]);
};

$erp = $make('ERP order sync', 'https://erp.example.com/hooks/inventoros', ['order.created', 'order.status_changed', 'purchase_order.received'], true);
$relay = $make('Warehouse 3 Slack relay', 'https://relay.example.net/inventory', ['stock.adjusted', 'product.low_stock', 'order.created'], true);
$legacy = $make('Legacy BI collector', 'https://bi.example.org/ingest', ['product.updated', 'order.created'], false);

$deliveries = [];

$log = static function (Webhook $webhook, int $count, float $failRate, array $latency, int $hours) use ($organization, &$deliveries): void {
    for ($i = 0; $i < $count; $i++) {
        $event = $webhook->events[$i % count($webhook->events)];
        $created = now()->subMinutes(mt_rand(5, $hours * 60));
        $failed = mt_rand(0, 1000) / 1000 < $failRate;
        $pending = ! $failed && $i % 37 === 0;
        $status = $failed ? 'failed' : ($pending ? 'pending' : 'success');
        $code = $failed ? [500, 502, 503, 504, 429][mt_rand(0, 4)] : ($pending ? null : 200);

        $delivery = WebhookDelivery::create([
            'webhook_id' => $webhook->id,
            'organization_id' => $organization->id,
            'event' => $event,
            'payload' => [
                'id' => 'wh_'.Str::random(24),
                'event' => $event,
                'timestamp' => $created->toIso8601String(),
                'organization_id' => $organization->id,
                'data' => SamplePayloads::data($event),
            ],
            'status' => $status,
            'attempts' => $failed ? 5 : ($pending ? 1 : 1),
            'response_status' => $code,
            'response_body' => $failed ? "Webhook returned {$code}" : ($pending ? 'Webhook returned 503' : '{"ok":true}'),
            'completed_at' => $status === 'success' ? $created : null,
        ]);
        $delivery->forceFill(['created_at' => $created])->save();

        $tries = $failed ? 5 : 1;
        for ($a = 1; $a <= $tries; $a++) {
            $ok = ! $failed && ! $pending;
            Attempt::create([
                'organization_id' => $organization->id,
                'webhook_id' => $webhook->id,
                'delivery_id' => $delivery->id,
                'attempt' => $a,
                'successful' => $ok,
                'status_code' => $ok ? 200 : ($code ?? 503),
                'duration_ms' => mt_rand($latency[0], $latency[1]) * ($ok ? 1 : 3),
                'error' => $ok ? null : 'Webhook returned '.($code ?? 503),
                'created_at' => $created->copy()->addMinutes([0, 1, 5, 30, 120][$a - 1]),
            ]);
        }

        $deliveries[$webhook->id][] = $delivery;
    }
};

$log($erp, 180, 0.02, [80, 260], 24 * 7);
$log($relay, 120, 0.12, [40, 140], 24 * 7);
$log($legacy, 60, 0.6, [900, 2800], 24 * 7);

// A successful replay of one ERP failure.
$erpFailed = collect($deliveries[$erp->id])->firstWhere('status', 'failed');
if ($erpFailed !== null) {
    $replay = WebhookDelivery::create([
        'webhook_id' => $erp->id, 'organization_id' => $organization->id, 'event' => $erpFailed->event,
        'payload' => $erpFailed->payload, 'status' => 'success', 'attempts' => 1, 'response_status' => 200, 'response_body' => '{"ok":true}', 'completed_at' => now(),
    ]);
    Replay::create(['organization_id' => $organization->id, 'webhook_id' => $erp->id, 'delivery_id' => $replay->id, 'original_delivery_id' => $erpFailed->id, 'kind' => 'replay', 'requested_by' => $admin->id, 'created_at' => now()]);
    Attempt::create(['organization_id' => $organization->id, 'webhook_id' => $erp->id, 'delivery_id' => $replay->id, 'attempt' => 1, 'successful' => true, 'status_code' => 200, 'duration_ms' => 142, 'created_at' => now()]);
}

Endpoint::for($erp)->update([
    'timeout_seconds' => 10,
    'max_attempts' => 6,
    'backoff' => [30, 120, 600, 3600],
    'signature_v2' => true,
    'headers' => ['Authorization' => 'Bearer example-token', 'X-Erp-Tenant' => 'acme-eu'],
    'auto_disable_after' => 50,
    'last_success_at' => now()->subMinutes(3),
]);

Filter::create([
    'organization_id' => $organization->id, 'webhook_id' => $erp->id, 'event' => 'order.created', 'match' => 'all', 'is_active' => true,
    'conditions' => [
        ['path' => 'data.order.items.*.warehouse_id', 'operator' => 'in', 'value' => [1, 2]],
        ['path' => 'data.order.total', 'operator' => 'gt', 'value' => 100],
        ['path' => 'data.order.status', 'operator' => 'not_in', 'value' => ['cancelled', 'draft']],
    ],
]);

Template::create([
    'organization_id' => $organization->id, 'webhook_id' => $erp->id, 'event' => 'order.created', 'mode' => 'map', 'is_active' => true,
    'definition' => ['template' => [
        'external_id' => '{{ data.order.order_number }}',
        'total' => '{{ data.order.total | float }}',
        'customer' => ['name' => '{{ data.order.customer_name }}', 'email' => '{{ data.order.customer_email | lower }}'],
        'lines' => '{{ data.order.items }}',
        'channel' => '{{ data.order.source | default:"inventoros" }}',
    ]],
]);
Template::create([
    'organization_id' => $organization->id, 'webhook_id' => $erp->id, 'event' => '*', 'mode' => 'fields', 'is_active' => true,
    'definition' => ['fields' => ['id', 'event', 'timestamp', 'data']],
]);

Endpoint::for($legacy)->update([
    'consecutive_failures' => 20,
    'auto_disabled_at' => now()->subHours(2),
    'disabled_reason' => 'Paused automatically after 20 consecutive failed attempts (last: HTTP 503).',
    'last_failure_at' => now()->subHours(2),
]);
Endpoint::for($relay)->update(['consecutive_failures' => 2, 'last_failure_at' => now()->subMinutes(14)]);

$failedRelay = collect($deliveries[$relay->id])->firstWhere('status', 'failed');

echo json_encode([
    'erp' => $erp->id,
    'relay' => $relay->id,
    'legacy' => $legacy->id,
    'delivery' => $erpFailed?->id,
    'relayFailed' => $failedRelay?->id,
], JSON_PRETTY_PRINT), PHP_EOL;
