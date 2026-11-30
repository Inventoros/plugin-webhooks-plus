<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Http\Controllers;

use App\Jobs\WebhookDeliveryJob;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\WebhookService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryHooks;
use Inventoros\Plugins\WebhooksPlus\Delivery\HeaderPolicy;
use Inventoros\Plugins\WebhooksPlus\Delivery\SignatureV2;
use Inventoros\Plugins\WebhooksPlus\Models\Attempt;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Models\Filter;
use Inventoros\Plugins\WebhooksPlus\Models\Replay;
use Inventoros\Plugins\WebhooksPlus\Models\Template;
use Inventoros\Plugins\WebhooksPlus\Payload\ConditionEvaluator;
use Inventoros\Plugins\WebhooksPlus\Payload\TemplateRenderer;
use Inventoros\Plugins\WebhooksPlus\Services\DashboardService;
use Inventoros\Plugins\WebhooksPlus\Support\Permissions;
use Inventoros\Plugins\WebhooksPlus\Support\Settings;
use Inventoros\Plugins\WebhooksPlus\WebhooksPlusPlugin;

/**
 * Props of the plugin's pages. register_page() calls these per request, only
 * for users who passed the page's permission check; each one checks the
 * finer rules (organization, ability) itself.
 */
final class PagesController
{
    private const R = WebhooksPlusPlugin::ROUTE;

    /**
     * @return array<string, mixed>
     */
    public static function dashboard(Request $request, User $user): array
    {
        abort_unless(Permissions::allows($user, Permissions::VIEW), 403);

        $hours = self::window($request);

        return [
            'endpoints' => app(DashboardService::class)->overview((int) $user->organization_id, $hours),
            'window' => $hours,
            'windows' => DashboardService::WINDOWS,
            'hooksAvailable' => DeliveryHooks::available(),
            'can' => self::can($user),
            'urls' => [
                'self' => route(self::R.'dashboard'),
                'endpoint' => route(self::R.'endpoint', ['webhook' => '__ID__']),
                'settings' => Permissions::allows($user, Permissions::MANAGE) ? route(self::R.'settings') : null,
                'coreWebhooks' => $user->hasPermission('manage_organization') && Route::has('webhooks.index') ? route('webhooks.index') : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function endpoint(Request $request, User $user): array
    {
        abort_unless(Permissions::allows($user, Permissions::VIEW), 403);

        $webhook = Lookup::webhook($user, $request->route('webhook'));
        $hours = self::window($request);
        $dashboard = app(DashboardService::class);
        $status = $request->query('status');
        $before = $request->query('before');
        $can = self::can($user);

        return [
            'endpoint' => $dashboard->endpoint($webhook, $hours),
            'failures' => $dashboard->recentFailures($webhook),
            'deliveries' => $dashboard->deliveries($webhook, is_string($status) ? $status : null, is_numeric($before) ? (int) $before : null),
            'filters' => ['status' => is_string($status) ? $status : '', 'before' => is_numeric($before) ? (int) $before : null],
            'events' => self::subscribedEvents($webhook),
            'window' => $hours,
            'windows' => DashboardService::WINDOWS,
            'bulkWindows' => \Inventoros\Plugins\WebhooksPlus\Delivery\ReplayService::BULK_WINDOWS,
            'hooksAvailable' => DeliveryHooks::available(),
            'can' => $can,
            'urls' => [
                'self' => route(self::R.'endpoint', $webhook->id),
                'back' => route(self::R.'dashboard'),
                'delivery' => route(self::R.'delivery', ['delivery' => '__ID__']),
                'configure' => $can['manage'] ? route(self::R.'configure', $webhook->id) : null,
                'pause' => $can['manage'] ? route(self::R.'actions.pause', $webhook->id) : null,
                'resume' => $can['manage'] ? route(self::R.'actions.resume', $webhook->id) : null,
                'test' => $can['replay'] ? route(self::R.'actions.test', $webhook->id) : null,
                'replayFailed' => $can['replay'] ? route(self::R.'actions.replay-failed', $webhook->id) : null,
                'replay' => $can['replay'] ? route(self::R.'actions.replay', ['delivery' => '__ID__']) : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function configure(Request $request, User $user): array
    {
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);

        $webhook = Lookup::webhook($user, $request->route('webhook'));
        $endpoint = Endpoint::query()->where('webhook_id', $webhook->id)->first();

        return [
            'webhook' => ['id' => $webhook->id, 'name' => $webhook->name, 'host' => (string) parse_url((string) $webhook->url, PHP_URL_HOST), 'is_active' => (bool) $webhook->is_active],
            'options' => [
                'timeout_seconds' => $endpoint?->timeout_seconds,
                'max_attempts' => $endpoint?->max_attempts,
                'backoff' => $endpoint?->backoff ?? [],
                ...(SignatureV2::coreSigns() ? [] : ['signature_v2' => (bool) ($endpoint?->signature_v2 ?? false)]),
                'auto_disable_after' => $endpoint?->auto_disable_after,
                'header_names' => $endpoint?->headerNames() ?? [],
            ],
            'filters' => Filter::query()->where('webhook_id', $webhook->id)->orderBy('id')->get()
                ->map(fn (Filter $f) => ['id' => $f->id, 'event' => $f->event, 'match' => $f->match, 'conditions' => $f->conditions ?? [], 'is_active' => $f->is_active])->all(),
            'templates' => Template::query()->where('webhook_id', $webhook->id)->orderBy('id')->get()
                ->map(fn (Template $t) => ['id' => $t->id, 'event' => $t->event, 'mode' => $t->mode, 'definition' => $t->definition, 'is_active' => $t->is_active])->all(),
            'coreSignsTimestamps' => SignatureV2::coreSigns(),
            'events' => self::subscribedEvents($webhook),
            'operators' => ConditionEvaluator::OPERATORS,
            'templateFilters' => TemplateRenderer::FILTERS,
            'bounds' => [
                'timeout' => [DeliveryHooks::MIN_TIMEOUT, DeliveryHooks::MAX_TIMEOUT],
                'attempts' => [1, DeliveryHooks::MAX_ATTEMPTS],
                'backoff' => [DeliveryHooks::MIN_BACKOFF, DeliveryHooks::MAX_BACKOFF],
                'headers' => HeaderPolicy::MAX_HEADERS,
                'autoDisable' => [0, Settings::MAX_AUTO_DISABLE_AFTER],
            ],
            'defaults' => [
                'timeout_seconds' => WebhookDeliveryJob::TIMEOUT_SECONDS,
                'max_attempts' => WebhookDeliveryJob::MAX_TRIES,
                'backoff' => [60, 300, 1800, 7200, 86400],
                'auto_disable_after' => (int) Settings::for((int) $user->organization_id)->get('auto_disable_after'),
            ],
            'hooksAvailable' => DeliveryHooks::available(),
            'urls' => [
                'back' => route(self::R.'endpoint', $webhook->id),
                'options' => route(self::R.'actions.options', $webhook->id),
                'headers' => route(self::R.'actions.headers', $webhook->id),
                'filters' => route(self::R.'actions.filters', $webhook->id),
                'templates' => route(self::R.'actions.templates', $webhook->id),
                'preview' => route(self::R.'actions.preview', $webhook->id),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function delivery(Request $request, User $user): array
    {
        abort_unless(Permissions::allows($user, Permissions::VIEW), 403);

        $delivery = Lookup::delivery($user, $request->route('delivery'));
        $webhook = $delivery->webhook;
        $can = self::can($user);
        $replay = Replay::query()->where('delivery_id', $delivery->id)->first();

        $replays = Replay::query()
            ->where('original_delivery_id', $delivery->id)
            ->where('organization_id', $user->organization_id)
            ->orderBy('id')
            ->get()
            ->map(function (Replay $r) {
                $d = WebhookDelivery::query()->find($r->delivery_id, ['id', 'status', 'created_at']);

                return ['id' => $r->delivery_id, 'status' => $d?->status, 'created_at' => $d?->created_at?->toIso8601String(), 'batch' => $r->batch];
            })
            ->all();

        return [
            'delivery' => [
                'id' => $delivery->id,
                'event' => $delivery->event,
                'event_id' => is_array($delivery->payload) ? ($delivery->payload['id'] ?? null) : null,
                'status' => $delivery->status,
                'status_code' => $delivery->response_status,
                'error' => $delivery->status === WebhookDelivery::STATUS_SUCCESS ? null : DashboardService::errorSummary($delivery->response_status, $delivery->response_body),
                'attempts' => $delivery->attempts,
                'created_at' => $delivery->created_at?->toIso8601String(),
                'completed_at' => $delivery->completed_at?->toIso8601String(),
                'next_retry_at' => $delivery->next_retry_at?->toIso8601String(),
                'kind' => $replay?->kind,
                'replay_of' => $replay?->original_delivery_id,
                // Bodies only for managers: core shows them to Manage Organization only.
                'payload' => $can['manage'] ? $delivery->payload : null,
                'response_body' => $can['manage'] ? Str::limit((string) $delivery->response_body, 5000) : null,
            ],
            'webhook' => ['id' => $webhook->id, 'name' => $webhook->name, 'host' => (string) parse_url((string) $webhook->url, PHP_URL_HOST), 'is_active' => (bool) $webhook->is_active],
            'timeline' => Attempt::query()->where('delivery_id', $delivery->id)->orderBy('id')->get()
                ->map(fn (Attempt $a) => [
                    'attempt' => $a->attempt,
                    'successful' => $a->successful,
                    'status_code' => $a->status_code,
                    'duration_ms' => $a->duration_ms,
                    'error' => $a->successful ? null : DashboardService::errorSummary($a->status_code, $a->error),
                    'at' => $a->created_at?->toIso8601String(),
                ])->all(),
            'replays' => $replays,
            'can' => $can,
            'urls' => [
                'back' => route(self::R.'endpoint', $webhook->id),
                'delivery' => route(self::R.'delivery', ['delivery' => '__ID__']),
                'replay' => $can['replay'] ? route(self::R.'actions.replay', $delivery->id) : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function settings(User $user): array
    {
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);

        return [
            'settings' => Settings::for((int) $user->organization_id)->all(),
            'bounds' => [
                'retention' => [Settings::MIN_RETENTION_DAYS, Settings::MAX_RETENTION_DAYS],
                'autoDisable' => [0, Settings::MAX_AUTO_DISABLE_AFTER],
            ],
            'urls' => [
                'back' => route(self::R.'dashboard'),
                'update' => route(self::R.'actions.settings'),
            ],
        ];
    }

    /**
     * @return array{view: bool, replay: bool, manage: bool}
     */
    private static function can(User $user): array
    {
        return [
            'view' => Permissions::allows($user, Permissions::VIEW),
            'replay' => Permissions::allows($user, Permissions::REPLAY),
            'manage' => Permissions::allows($user, Permissions::MANAGE),
        ];
    }

    private static function window(Request $request): int
    {
        $hours = (int) $request->query('window', 24);

        return in_array($hours, DashboardService::WINDOWS, true) ? $hours : 24;
    }

    /**
     * The endpoint's subscribed events that still exist (a deactivated
     * plugin's events drop out), for the test fire and filter pickers.
     *
     * @return array<int, array{name: string, description: ?string}>
     */
    private static function subscribedEvents(Webhook $webhook): array
    {
        $available = WebhookService::availableEvents();

        return collect($webhook->events ?? [])
            ->filter(fn ($event) => in_array($event, $available, true))
            ->values()
            ->map(fn (string $event) => ['name' => $event, 'description' => WebhookService::getEventDescription($event)])
            ->all();
    }
}
