<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Models\Plugin;
use App\Models\Role;
use App\Models\WebhookDelivery;
use App\Services\PluginService;
use App\Services\WebhookService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inventoros\Plugins\WebhooksPlus\Delivery\EndpointState;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Models\Filter;
use Inventoros\Plugins\WebhooksPlus\Support\Migrations;
use Inventoros\Plugins\WebhooksPlus\Support\Permissions;
use Inventoros\Plugins\WebhooksPlus\Support\Settings;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

final class LifecycleTest extends TestCase
{
    private const TABLES = [
        'plg_webhooks_plus_settings',
        'plg_webhooks_plus_endpoints',
        'plg_webhooks_plus_filters',
        'plg_webhooks_plus_templates',
        'plg_webhooks_plus_attempts',
        'plg_webhooks_plus_replays',
    ];

    public function test_activation_marks_the_plugin_active_and_creates_its_tables(): void
    {
        $this->assertTrue((bool) Plugin::where('slug', 'webhooks-plus')->value('is_active'));

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} should exist after activation");
        }
    }

    public function test_migrations_are_recorded_under_the_plugin_prefix(): void
    {
        $ran = DB::table('migrations')->where('migration', 'like', '%_plg_webhooks_plus_%')->pluck('migration');

        $this->assertCount(count(self::TABLES), $ran);
    }

    public function test_activation_registers_the_outbound_event(): void
    {
        $this->assertContains(EndpointState::DISABLED_EVENT, WebhookService::availableEvents());
    }

    public function test_deactivating_keeps_the_data_and_stops_shaping_deliveries(): void
    {
        $this->requireDeliveryHooks();
        Http::fake(['*' => Http::response('ok', 200)]);
        $webhook = $this->makeWebhook();
        Settings::for($this->organization->id)->put(['retention_days' => 9]);
        Filter::create(['organization_id' => $this->organization->id, 'webhook_id' => $webhook->id, 'event' => '*', 'match' => 'all',
            'conditions' => [['path' => 'data.never', 'operator' => 'exists']], 'is_active' => true]);

        $plugins = app(PluginService::class);
        $plugins->deactivatePlugin('webhooks-plus');
        // Deactivation takes effect from the next request; drop this one's hooks.
        remove_filter('webhook_should_deliver');

        $this->assertFalse((bool) Plugin::where('slug', 'webhooks-plus')->value('is_active'));
        $this->assertSame(9, Settings::for($this->organization->id)->get('retention_days'));

        WebhookService::dispatch('product.created', ['product' => ['sku' => 'P']], $this->organization->id);
        $this->assertSame(1, WebhookDelivery::where('webhook_id', $webhook->id)->count(), 'core delivers normally without the plugin');

        $plugins->activatePlugin('webhooks-plus');

        $this->assertSame(count(self::TABLES), DB::table('migrations')->where('migration', 'like', '%_plg_webhooks_plus_%')->count());
        $this->assertSame(1, Filter::where('webhook_id', $webhook->id)->count());
    }

    public function test_uninstall_removes_only_what_the_plugin_created(): void
    {
        $webhook = $this->makeWebhook();
        $delivery = $this->makeDelivery($webhook);
        Endpoint::for($webhook)->update(['headers' => ['Authorization' => 'x']]);
        Settings::for($this->organization->id)->put(['retention_days' => 3]);

        $role = Role::where('slug', 'system-member')->firstOrFail();
        $role->update(['permissions' => ['view_products', Permissions::MANAGE, Permissions::VIEW]]);

        $coreMigrations = DB::table('migrations')->where('migration', 'not like', '%_plg_webhooks_plus_%')->count();

        $this->runUninstallHook();

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} should be dropped on uninstall");
        }

        $this->assertSame(0, DB::table('migrations')->where('migration', 'like', '%_plg_webhooks_plus_%')->count());
        $this->assertSame($coreMigrations, DB::table('migrations')->count());
        $this->assertSame(['view_products'], $role->fresh()->permissions);
        $this->assertNotNull($webhook->fresh(), 'core webhooks survive uninstall');
        $this->assertNotNull(WebhookDelivery::find($delivery->id), 'the core delivery log survives uninstall');
        $this->assertTrue(Schema::hasTable('webhooks'));
    }

    public function test_uninstall_is_safe_to_run_twice(): void
    {
        $this->runUninstallHook();
        $this->runUninstallHook();

        $this->assertFalse(Schema::hasTable('plg_webhooks_plus_settings'));
    }

    public function test_the_migrations_path_points_at_the_plugin(): void
    {
        $this->assertDirectoryExists(Migrations::path());
        $this->assertCount(count(self::TABLES), glob(Migrations::path().'/*_plg_webhooks_plus_*.php'));
    }

    /**
     * Run hooks/uninstall.php the way PluginService::deletePlugin() does,
     * without deleting the plugin folder the test suite is running from.
     */
    private function runUninstallHook(): void
    {
        (static function (string $file): void {
            require $file;
        })(dirname(__DIR__, 2).'/hooks/uninstall.php');
    }
}
