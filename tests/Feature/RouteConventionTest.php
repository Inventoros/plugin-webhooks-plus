<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\WebhooksPlus\WebhooksPlusPlugin;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

/**
 * Every route the plugin adds lives in its own namespace, which core never
 * uses: names plg.{slug}.*, URIs under /p/{slug}/, /api/v1/plugins/{slug}/
 * or /webhooks/plugins/{slug}/. Core refuses to activate a plugin whose
 * routes collide with the application's, so this is what keeps it
 * installable next to any core version and any other plugin.
 */
final class RouteConventionTest extends TestCase
{
    /**
     * @return array<string, RoutingRoute> name => route
     */
    private function pluginRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            $controller = (string) ($route->getAction('controller') ?? '');

            if (str_starts_with($name, 'plg.'.WebhooksPlusPlugin::SLUG.'.')
                || str_starts_with($controller, 'Inventoros\\Plugins\\WebhooksPlus\\')) {
                $routes[$name] = $route;
            }
        }

        ksort($routes);

        return $routes;
    }

    public function test_the_plugin_registers_exactly_these_routes(): void
    {
        $uris = array_map(
            fn (RoutingRoute $route) => implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri(),
            $this->pluginRoutes(),
        );

        $this->assertSame([
        'plg.webhooks-plus.actions.filters' => 'POST p/webhooks-plus/actions/endpoints/{webhook}/filters',
        'plg.webhooks-plus.actions.headers' => 'POST p/webhooks-plus/actions/endpoints/{webhook}/headers',
        'plg.webhooks-plus.actions.options' => 'POST p/webhooks-plus/actions/endpoints/{webhook}/options',
        'plg.webhooks-plus.actions.pause' => 'POST p/webhooks-plus/actions/endpoints/{webhook}/pause',
        'plg.webhooks-plus.actions.preview' => 'POST p/webhooks-plus/actions/endpoints/{webhook}/preview',
        'plg.webhooks-plus.actions.replay' => 'POST p/webhooks-plus/actions/deliveries/{delivery}/replay',
        'plg.webhooks-plus.actions.replay-failed' => 'POST p/webhooks-plus/actions/endpoints/{webhook}/replay-failed',
        'plg.webhooks-plus.actions.resume' => 'POST p/webhooks-plus/actions/endpoints/{webhook}/resume',
        'plg.webhooks-plus.actions.settings' => 'POST p/webhooks-plus/actions/settings',
        'plg.webhooks-plus.actions.templates' => 'POST p/webhooks-plus/actions/endpoints/{webhook}/templates',
        'plg.webhooks-plus.actions.test' => 'POST p/webhooks-plus/actions/endpoints/{webhook}/test',
        'plg.webhooks-plus.configure' => 'GET p/webhooks-plus/endpoints/{webhook}/configure',
        'plg.webhooks-plus.dashboard' => 'GET p/webhooks-plus',
        'plg.webhooks-plus.delivery' => 'GET p/webhooks-plus/deliveries/{delivery}',
        'plg.webhooks-plus.endpoint' => 'GET p/webhooks-plus/endpoints/{webhook}',
        'plg.webhooks-plus.settings' => 'GET p/webhooks-plus/settings',
        ], $uris);
    }

    public function test_every_plugin_route_is_named_and_placed_in_the_plugin_namespace(): void
    {
        $slug = WebhooksPlusPlugin::SLUG;
        $namespaces = ["p/{$slug}/", "api/v1/plugins/{$slug}/", "webhooks/plugins/{$slug}/"];

        $this->assertNotEmpty($this->pluginRoutes());

        foreach ($this->pluginRoutes() as $name => $route) {
            $this->assertStringStartsWith("plg.{$slug}.", $name, 'route names are plg.{slug}.*');

            $uri = trim($route->uri(), '/').'/';
            $this->assertTrue(
                collect($namespaces)->contains(fn (string $prefix) => str_starts_with($uri, $prefix)),
                "/{$route->uri()} must sit under /p/{$slug}/, /api/v1/plugins/{$slug}/ or /webhooks/plugins/{$slug}/",
            );
        }
    }

    public function test_nothing_is_left_at_the_old_unprefixed_uris(): void
    {
        $this->actingAs($this->admin)->get('/'.WebhooksPlusPlugin::SLUG)->assertNotFound();

        foreach (array_keys($this->pluginRoutes()) as $name) {
            $this->assertFalse(Route::has(substr($name, strlen('plg.'))), "the old route name {$name} without plg. is gone");
        }
    }

    public function test_the_menu_items_carry_translation_keys_every_locale_defines(): void
    {
        $prefix = 'plugins.'.WebhooksPlusPlugin::SLUG.'.';

        $items = collect($this->actingAs($this->admin)->get(route('dashboard'))->viewData('page')['props']['pluginMenuItems'])
            ->filter(fn (array $item) => str_starts_with((string) ($item['route'] ?? ''), 'plg.'.WebhooksPlusPlugin::SLUG.'.'))
            ->values();

        $this->assertNotEmpty($items, 'the plugin adds a menu item');

        foreach (glob(dirname(__DIR__, 2).'/ui/src/locales/*.json') as $file) {
            $messages = json_decode((string) file_get_contents($file), true);

            foreach ($items as $item) {
                $this->assertStringStartsWith($prefix, (string) ($item['label_key'] ?? ''), "{$item['label']} has a label_key under {$prefix}");
                $this->assertIsString(
                    data_get($messages, substr($item['label_key'], strlen($prefix))),
                    "{$item['label_key']} is missing from ".basename($file),
                );
            }
        }
    }
}
