<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests;

use App\Models\Auth\Organization;
use App\Models\Role;
use App\Models\System\SystemSetting;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\PluginService;
use App\Support\PluginPageRoutes;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryHooks;
use Inventoros\Plugins\WebhooksPlus\Delivery\DestinationGuard;
use Inventoros\Plugins\WebhooksPlus\Delivery\SignatureV2;
use Inventoros\Plugins\WebhooksPlus\WebhooksPlusPlugin;
use Inventoros\Plugins\WebhooksPlus\Support\Migrations;
use Tests\TestCase as InventorosTestCase;

/**
 * Boots Inventoros with the plugin activated through the real lifecycle.
 *
 * At runtime an active plugin is loaded while the application boots, before
 * routes/web.php adds plugin pages. In a test the database (and so the
 * plugins table) only exists after boot, so the plugin is activated here and
 * its pages and console commands are added the way boot would have added
 * them.
 */
abstract class TestCase extends InventorosTestCase
{
    use RefreshDatabase {
        migrateDatabases as migrateCoreDatabases;
    }

    protected Organization $organization;

    protected User $admin;

    protected User $member;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::set('installed', true, 'boolean');

        $this->activatePlugin();

        $this->organization = $this->makeOrganization('Acme');
        $this->admin = $this->makeUser($this->organization, 'admin');
        $this->member = $this->makeUser($this->organization, 'member');

        Role::firstOrCreate(['slug' => 'system-member'], [
            'name' => 'Member', 'is_system' => true, 'permissions' => ['view_products'],
        ]);
    }

    /**
     * Create the plugin's tables right after the core schema, before
     * RefreshDatabase opens its per-test transaction. MySQL commits DDL
     * implicitly, so creating them inside the transaction would end it.
     *
     * afterRefreshingDatabase() runs AFTER that transaction has begun, so on
     * MySQL it silently turned every test into autocommit and rollbacks to
     * savepoints failed. Migrating here keeps the DDL outside it.
     */
    protected function migrateDatabases()
    {
        $this->migrateCoreDatabases();

        Migrations::run();
    }

    protected function activatePlugin(): void
    {
        app(PluginService::class)->activatePlugin(WebhooksPlusPlugin::SLUG);

        PluginPageRoutes::register();
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();

        $kernel = $this->app->make(Kernel::class);
        foreach (WebhooksPlusPlugin::commands() as $command) {
            $kernel->registerCommand($this->app->make($command));
        }
    }

    protected function makeOrganization(string $name): Organization
    {
        // Unique per process: on MySQL a test that runs DDL (uninstall)
        // commits its rows, so names and emails must not repeat.
        $suffix = bin2hex(random_bytes(4));

        return Organization::create([
            'name' => $name,
            'email' => strtolower($name).'-'.$suffix.'@example.com',
            'currency' => 'USD',
            'timezone' => 'UTC',
        ]);
    }

    protected function makeUser(Organization $organization, string $role): User
    {
        $n = bin2hex(random_bytes(4));

        return User::create([
            'name' => ucfirst($role).' '.$n,
            'email' => "{$role}-{$n}@example.com",
            'password' => bcrypt('password'),
            'organization_id' => $organization->id,
            'role' => $role,
        ]);
    }

    /**
     * Give the member role a permission (by name).
     */
    protected function grantToMembers(string $permission): void
    {
        $role = Role::where('slug', 'system-member')->firstOrFail();
        $role->grantPermission($permission);
    }

    /**
     * A webhook of the organization, at a public IP literal so no DNS
     * lookup is needed (core checks the destination when sending).
     *
     * @param  array<int, string>  $events
     */
    protected function makeWebhook(?Organization $organization = null, array $events = ['product.created', 'order.created'], string $url = 'https://93.184.215.14/hook'): Webhook
    {
        $organization ??= $this->organization;

        return Webhook::create([
            'organization_id' => $organization->id,
            'name' => 'Receiver '.bin2hex(random_bytes(2)),
            'url' => $url,
            'events' => $events,
            'is_active' => true,
        ]);
    }

    /**
     * A logged delivery, as core writes it.
     *
     * @param  array<string, mixed>  $data
     */
    protected function makeDelivery(Webhook $webhook, string $status = 'failed', string $event = 'product.created', array $data = ['product' => ['sku' => 'A-1']], ?string $createdAt = null): WebhookDelivery
    {
        $delivery = WebhookDelivery::create([
            'webhook_id' => $webhook->id,
            'organization_id' => $webhook->organization_id,
            'event' => $event,
            'payload' => [
                'id' => 'wh_'.bin2hex(random_bytes(12)),
                'event' => $event,
                'timestamp' => now()->toIso8601String(),
                'organization_id' => $webhook->organization_id,
                'data' => $data,
            ],
            'status' => $status,
            'attempts' => $status === 'pending' ? 0 : 5,
            'response_status' => $status === 'failed' ? 500 : ($status === 'success' ? 200 : null),
            'response_body' => $status === 'failed' ? 'Internal error with secret customer details' : 'ok',
        ]);

        if ($createdAt !== null) {
            $delivery->forceFill(['created_at' => $createdAt])->save();
        }

        return $delivery;
    }

    /**
     * Tests of filtering, shaping and attempt logging need core's delivery
     * hooks (Inventoros#253). On a core without them they are skipped; the
     * rest of the plugin still works there.
     */
    protected function requireDeliveryHooks(): void
    {
        if (! DeliveryHooks::available()) {
            $this->markTestSkipped('This Inventoros has no webhook delivery hooks (Inventoros#253).');
        }
    }

    /**
     * Tests of core's own timestamped signature (since Inventoros 2.6) and
     * of the plugin's signature on cores without it.
     */
    protected function requireCoreSignatures(bool $signed): void
    {
        if (SignatureV2::coreSigns() !== $signed) {
            $this->markTestSkipped($signed ? 'This Inventoros does not sign a timestamp itself.' : 'This Inventoros signs a timestamp itself.');
        }
    }

    /**
     * Make the queue-time destination check pass, as if DNS had answered
     * with a public address. Core still checks again when it sends.
     */
    protected function trustDestinationsAtQueueTime(): void
    {
        $this->app->instance(DestinationGuard::class, new class extends DestinationGuard
        {
            public function assertDeliverable(string $url): void {}
        });
    }

    /**
     * The Inertia page object of a plugin page, as the given user.
     *
     * @return array{component: string, props: array<string, mixed>}
     */
    protected function page(User $user, string $uri): array
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user)->get($uri)->assertOk()->viewData('page');
    }
}
