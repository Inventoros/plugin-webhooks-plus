<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Support;

use App\Models\User;
use App\Services\PluginUIService;

/**
 * The plugin's three permissions, and the core permission each one also
 * needs.
 *
 *  - view: the delivery dashboard, endpoint stats, delivery status, timing
 *    and error summaries. Payload and response bodies stay hidden.
 *  - replay: replay one delivery, bulk replay failed ones, and test fire
 *    sample payloads. Sends only to endpoints an administrator configured.
 *  - manage: filters, templates, custom headers, retry and timeout
 *    overrides, signature v2, pause and resume, retention settings, and
 *    reading payload and response bodies. Core guards webhooks with
 *    manage_organization, so manage also needs it: a plugin permission
 *    never grants more than core does.
 *
 * On a core without register_permission() every ability falls back to
 * manage_organization, the permission core's webhook pages use.
 */
final class Permissions
{
    public const VIEW = 'webhooks-plus.view';

    public const REPLAY = 'webhooks-plus.replay';

    public const MANAGE = 'webhooks-plus.manage';

    public const FALLBACK = 'manage_organization';

    /**
     * Plugin permission => core permissions required alongside it.
     *
     * @var array<string, array<int, string>>
     */
    public const CORE = [
        self::VIEW => [],
        self::REPLAY => [],
        self::MANAGE => ['manage_organization'],
    ];

    public static function canRegister(): bool
    {
        return function_exists('register_permission');
    }

    /**
     * @return array<string, array{0: string, 1: string}> name => [label, description]
     */
    public static function definitions(): array
    {
        return [
            self::VIEW => ['View webhook deliveries', 'See the Webhooks+ delivery dashboard: success rates, latency, delivery status and recent failures (payload bodies stay hidden)'],
            self::REPLAY => ['Replay webhook deliveries', 'Replay a delivery, bulk replay failed deliveries and send test payloads to configured endpoints'],
            self::MANAGE => ['Manage Webhooks+', 'Configure filters, payload templates, custom headers, retries, signatures, pausing and retention, and read payloads (also needs Manage Organization)'],
        ];
    }

    /**
     * Whether the user holds a plugin permission and the core permissions
     * that go with it. Manage implies replay and view; replay implies view.
     */
    public static function allows(?User $user, string $permission): bool
    {
        if ($user === null) {
            return false;
        }

        if (! self::canRegister()) {
            return $user->hasPermission(self::FALLBACK);
        }

        $implied = match ($permission) {
            self::VIEW => [self::VIEW, self::REPLAY, self::MANAGE],
            self::REPLAY => [self::REPLAY, self::MANAGE],
            default => [$permission],
        };

        foreach ($implied as $candidate) {
            if (! PluginUIService::allows($user, $candidate)) {
                continue;
            }

            foreach (self::CORE[$candidate] ?? [] as $core) {
                if (! $user->hasPermission($core)) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * The permission a page or menu item needs: any of the given plugin
     * permissions (each page and action checks again with allows()).
     *
     * @param  array<int, string>  $permissions
     * @return string|array<int, string>
     */
    public static function any(array $permissions): string|array
    {
        return self::canRegister() ? $permissions : self::FALLBACK;
    }

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [self::VIEW, self::REPLAY, self::MANAGE];
    }
}
