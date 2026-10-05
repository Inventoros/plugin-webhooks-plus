<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus;

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Inventoros\Plugins\WebhooksPlus\Console\PruneCommand;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryHooks;
use Inventoros\Plugins\WebhooksPlus\Delivery\EndpointState;
use Inventoros\Plugins\WebhooksPlus\Http\Controllers\DeliveriesController;
use Inventoros\Plugins\WebhooksPlus\Http\Controllers\EndpointsController;
use Inventoros\Plugins\WebhooksPlus\Http\Controllers\PagesController;
use Inventoros\Plugins\WebhooksPlus\Http\Controllers\SettingsController;
use Inventoros\Plugins\WebhooksPlus\Support\Permissions;

/**
 * Everything the plugin registers with Inventoros, in one place.
 *
 * Called once per application by the closure Plugin.php returns. Nothing here
 * may query the database at registration time: this runs on every request,
 * and before the installer has created any tables.
 *
 * Core owns /webhooks and the webhooks.* and webhook-deliveries.* route
 * names (Settings > Webhooks); every URI and route name here starts with
 * webhooks-plus.
 *
 * Hooks this plugin fires (for other plugins):
 *   webhooks_plus_endpoint_disabled ($webhook, $reason)
 * Outbound webhook event it adds (register_webhook_event):
 *   webhooks-plus.endpoint_disabled
 */
final class WebhooksPlusPlugin
{
    public const SLUG = 'webhooks-plus';

    /**
     * Prefix of every route name the plugin registers (core never uses plg.*).
     */
    public const ROUTE = 'plg.'.self::SLUG.'.';

    /**
     * URI of the plugin's pages and web routes (core never uses /p/).
     */
    public const URI = 'p/'.self::SLUG;

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function __construct(
        private readonly string $slug,
        private readonly array $manifest,
        private readonly string $path,
    ) {}

    public function register(): void
    {
        $this->registerTranslations();
        $this->registerPermissions();
        $this->registerDelivery();
        $this->registerRoutes();
        $this->registerPages();
        $this->registerNavigation();
        $this->registerCommands();
        $this->registerSchedule();
    }

    /**
     * Server strings live in lang/{locale}/messages.php:
     * __('webhooks-plus::messages.key').
     */
    private function registerTranslations(): void
    {
        app('translator')->addNamespace(self::SLUG, $this->path.'/lang');
    }

    private function registerPermissions(): void
    {
        if (! Permissions::canRegister()) {
            return;
        }

        foreach (Permissions::definitions() as $name => [$label, $description]) {
            register_permission($name, $label, $description, 'Webhooks+');
        }
    }

    /**
     * Core's delivery hooks (Inventoros#253). On older cores they never
     * fire, and the configuration page says so.
     */
    private function registerDelivery(): void
    {
        DeliveryHooks::register();

        if (function_exists('register_webhook_event')) {
            register_webhook_event(EndpointState::DISABLED_EVENT, 'When Webhooks+ pauses an endpoint after repeated failed deliveries', 'Webhooks+');
        }
    }

    /**
     * Write routes in the `web` group (session, CSRF, two-factor, locale)
     * under /p/webhooks-plus/actions, so they never share a URI with a page.
     * Each action checks its own permission and organization.
     */
    private function registerRoutes(): void
    {
        Route::middleware(['web', 'auth', 'throttle:120,1'])
            ->prefix(self::URI.'/actions')
            ->name(self::ROUTE.'actions.')
            ->group(function (): void {
                Route::post('endpoints/{webhook}/options', [EndpointsController::class, 'options'])->whereNumber('webhook')->name('options');
                Route::post('endpoints/{webhook}/headers', [EndpointsController::class, 'headers'])->whereNumber('webhook')->name('headers');
                Route::post('endpoints/{webhook}/filters', [EndpointsController::class, 'filters'])->whereNumber('webhook')->name('filters');
                Route::post('endpoints/{webhook}/templates', [EndpointsController::class, 'templates'])->whereNumber('webhook')->name('templates');
                Route::post('endpoints/{webhook}/preview', [EndpointsController::class, 'preview'])->whereNumber('webhook')->name('preview');
                Route::post('endpoints/{webhook}/pause', [EndpointsController::class, 'pause'])->whereNumber('webhook')->name('pause');
                Route::post('endpoints/{webhook}/resume', [EndpointsController::class, 'resume'])->whereNumber('webhook')->name('resume');
                Route::post('endpoints/{webhook}/test', [DeliveriesController::class, 'test'])->whereNumber('webhook')->name('test');
                Route::post('endpoints/{webhook}/replay-failed', [DeliveriesController::class, 'replayFailed'])->whereNumber('webhook')->name('replay-failed');
                Route::post('deliveries/{delivery}/replay', [DeliveriesController::class, 'replay'])->whereNumber('delivery')->name('replay');
                Route::post('settings', [SettingsController::class, 'update'])->name('settings');
            });
    }

    private function registerPages(): void
    {
        $viewers = Permissions::any(Permissions::all());
        $managers = Permissions::any([Permissions::MANAGE]);

        $pages = [
            'dashboard' => ['Dashboard', '', 'Webhooks+', $viewers, fn ($request, $user) => PagesController::dashboard($request, $user)],
            'endpoint' => ['Endpoint', '/endpoints/{webhook}', 'Webhook endpoint', $viewers, fn ($request, $user) => PagesController::endpoint($request, $user)],
            'configure' => ['Configure', '/endpoints/{webhook}/configure', 'Configure endpoint', $managers, fn ($request, $user) => PagesController::configure($request, $user)],
            'delivery' => ['Delivery', '/deliveries/{delivery}', 'Webhook delivery', $viewers, fn ($request, $user) => PagesController::delivery($request, $user)],
            'settings' => ['Settings', '/settings', 'Webhooks+ settings', $managers, fn ($request, $user) => PagesController::settings($user)],
        ];

        foreach ($pages as $name => [$component, $uri, $title, $permission, $props]) {
            register_page(self::ROUTE.$name, 'Plugin::'.self::SLUG.'/'.$component, [
                'uri' => self::URI.$uri,
                'title' => $title,
                'permission' => $permission,
                'props' => $props,
            ]);
        }
    }

    private function registerNavigation(): void
    {
        register_menu_item([
            'label' => 'Webhooks+',
            'label_key' => 'plugins.'.self::SLUG.'.nav.title',
            'route' => self::ROUTE.'dashboard',
            'permission' => Permissions::any(Permissions::all()),
            'position' => 905,
        ]);
    }

    private function registerCommands(): void
    {
        if (! app()->runningInConsole()) {
            return;
        }

        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands(self::commands());
        });
    }

    /**
     * @return array<int, class-string>
     */
    public static function commands(): array
    {
        return [PruneCommand::class];
    }

    /**
     * Nightly retention, from the core scheduler (cron on cPanel, the
     * scheduler container in Docker). After core's own webhooks:prune
     * (03:30).
     */
    private function registerSchedule(): void
    {
        $define = static function (Schedule $schedule): void {
            $schedule->command('webhooks-plus:prune')
                ->dailyAt('03:50')
                ->withoutOverlapping();
        };

        if (app()->resolved(Schedule::class)) {
            $define(app(Schedule::class));

            return;
        }

        app()->afterResolving(Schedule::class, $define);
    }
}
