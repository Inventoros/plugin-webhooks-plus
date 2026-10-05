<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inventoros\Plugins\WebhooksPlus\Support\Permissions;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

/**
 * Server-side permission checks on every page and action: view, replay and
 * manage, with manage also needing core's manage_organization.
 */
final class PermissionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response('ok', 200)]);
    }

    /**
     * A member whose role has exactly these permissions.
     *
     * @param  array<int, string>  $permissions
     */
    private function memberWith(array $permissions): User
    {
        $role = Role::create([
            'name' => 'Role '.bin2hex(random_bytes(3)),
            'slug' => 'role-'.bin2hex(random_bytes(3)),
            'organization_id' => $this->organization->id,
            'permissions' => $permissions,
        ]);
        $user = $this->makeUser($this->organization, 'member');
        $user->roles()->attach($role->id);

        return $user->fresh();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function actions(int $webhook, int $delivery): array
    {
        return [
            'options' => ['manage', "/p/webhooks-plus/actions/endpoints/{$webhook}/options", ['signature_v2' => true]],
            'headers' => ['manage', "/p/webhooks-plus/actions/endpoints/{$webhook}/headers", ['headers' => []]],
            'filters' => ['manage', "/p/webhooks-plus/actions/endpoints/{$webhook}/filters", ['filters' => []]],
            'templates' => ['manage', "/p/webhooks-plus/actions/endpoints/{$webhook}/templates", ['templates' => []]],
            'preview' => ['manage', "/p/webhooks-plus/actions/endpoints/{$webhook}/preview", ['event' => 'product.created']],
            'pause' => ['manage', "/p/webhooks-plus/actions/endpoints/{$webhook}/pause", []],
            'resume' => ['manage', "/p/webhooks-plus/actions/endpoints/{$webhook}/resume", []],
            'settings' => ['manage', '/p/webhooks-plus/actions/settings', ['retention_days' => 10, 'include_failed' => false, 'auto_disable_after' => 5, 'notify_on_disable' => true]],
            'test' => ['replay', "/p/webhooks-plus/actions/endpoints/{$webhook}/test", ['event' => 'product.created']],
            'replay-failed' => ['replay', "/p/webhooks-plus/actions/endpoints/{$webhook}/replay-failed", ['hours' => 24]],
            'replay' => ['replay', "/p/webhooks-plus/actions/deliveries/{$delivery}/replay", []],
        ];
    }

    public function test_guests_are_sent_to_login(): void
    {
        $webhook = $this->makeWebhook();

        $this->get('/p/webhooks-plus')->assertRedirect();
        $this->post("/p/webhooks-plus/actions/endpoints/{$webhook->id}/pause")->assertRedirect();
        $this->assertTrue($webhook->fresh()->is_active);
    }

    public function test_a_member_without_webhooks_plus_permissions_is_refused_everywhere(): void
    {
        $webhook = $this->makeWebhook();
        $delivery = $this->makeDelivery($webhook);
        $nobody = $this->memberWith(['view_products']);

        foreach (['/p/webhooks-plus', "/p/webhooks-plus/endpoints/{$webhook->id}", "/p/webhooks-plus/endpoints/{$webhook->id}/configure", "/p/webhooks-plus/deliveries/{$delivery->id}", '/p/webhooks-plus/settings'] as $uri) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($nobody)->get($uri)->assertForbidden();
        }

        foreach ($this->actions($webhook->id, $delivery->id) as $name => [, $uri, $data]) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($nobody)->postJson($uri, $data)->assertForbidden();
        }

        $this->assertTrue($webhook->fresh()->is_active);
        Http::assertNothingSent();
    }

    public function test_view_sees_the_dashboard_but_not_payloads_and_cannot_act(): void
    {
        $webhook = $this->makeWebhook();
        $delivery = $this->makeDelivery($webhook);
        $viewer = $this->memberWith([Permissions::VIEW]);

        $this->assertNotEmpty($this->page($viewer, '/p/webhooks-plus')['props']['endpoints']);
        $endpoint = $this->page($viewer, "/p/webhooks-plus/endpoints/{$webhook->id}")['props'];
        $this->assertNull($endpoint['urls']['replay']);
        $this->assertNull($endpoint['urls']['configure']);

        $detail = $this->page($viewer, "/p/webhooks-plus/deliveries/{$delivery->id}")['props'];
        $this->assertNull($detail['delivery']['payload']);
        $this->assertNull($detail['delivery']['response_body']);
        $this->assertSame('HTTP 500', $detail['delivery']['error']);

        $this->app['auth']->forgetGuards();
        $this->actingAs($viewer)->get("/p/webhooks-plus/endpoints/{$webhook->id}/configure")->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($viewer)->get('/p/webhooks-plus/settings')->assertForbidden();

        foreach ($this->actions($webhook->id, $delivery->id) as [, $uri, $data]) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($viewer)->postJson($uri, $data)->assertForbidden();
        }
    }

    public function test_replay_can_replay_and_test_but_not_configure(): void
    {
        $webhook = $this->makeWebhook();
        $delivery = $this->makeDelivery($webhook);
        $replayer = $this->memberWith([Permissions::REPLAY]);

        foreach ($this->actions($webhook->id, $delivery->id) as $name => [$needs, $uri, $data]) {
            $this->app['auth']->forgetGuards();
            $response = $this->actingAs($replayer)->postJson($uri, $data);

            if ($needs === 'replay') {
                $response->assertOk();
            } else {
                $response->assertForbidden();
            }
        }

        $this->assertNotEmpty($this->page($replayer, '/p/webhooks-plus')['props']['endpoints'], 'replay implies view');
    }

    public function test_manage_also_needs_core_manage_organization(): void
    {
        $webhook = $this->makeWebhook();
        $without = $this->memberWith([Permissions::MANAGE]);
        $with = $this->memberWith([Permissions::MANAGE, 'manage_organization']);

        $this->actingAs($without)->postJson("/p/webhooks-plus/actions/endpoints/{$webhook->id}/pause")->assertForbidden();
        $this->assertTrue($webhook->fresh()->is_active);

        $this->app['auth']->forgetGuards();
        $this->actingAs($with)->postJson("/p/webhooks-plus/actions/endpoints/{$webhook->id}/pause")->assertOk();
        $this->assertFalse($webhook->fresh()->is_active);

        $this->assertNotNull($this->page($with, "/p/webhooks-plus/deliveries/{$this->makeDelivery($webhook)->id}")['props']['delivery']['payload']);
    }

    public function test_admins_can_do_everything(): void
    {
        $webhook = $this->makeWebhook();
        $delivery = $this->makeDelivery($webhook);

        foreach (['/p/webhooks-plus', "/p/webhooks-plus/endpoints/{$webhook->id}", "/p/webhooks-plus/endpoints/{$webhook->id}/configure", "/p/webhooks-plus/deliveries/{$delivery->id}", '/p/webhooks-plus/settings'] as $uri) {
            $this->page($this->admin, $uri);
        }

        $this->assertTrue(Permissions::allows($this->admin, Permissions::MANAGE));
        $this->assertTrue(Permissions::allows($this->admin, Permissions::REPLAY));
    }

    public function test_the_permissions_are_registered_with_inventoros(): void
    {
        $this->assertTrue(Permissions::canRegister());
        $names = app(\App\Services\Plugins\PluginPermissionRegistry::class)->names();

        foreach (Permissions::all() as $permission) {
            $this->assertContains($permission, $names);
        }
    }
}
