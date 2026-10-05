<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Inventoros\Plugins\WebhooksPlus\Support\Permissions;
use Inventoros\Plugins\WebhooksPlus\Support\Settings;

final class SettingsController extends Controller
{
    use Responds;

    public function update(Request $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();

        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);

        $validated = $request->validate([
            'retention_days' => ['required', 'integer', 'min:'.Settings::MIN_RETENTION_DAYS, 'max:'.Settings::MAX_RETENTION_DAYS],
            'include_failed' => ['required', 'boolean'],
            'auto_disable_after' => ['required', 'integer', 'min:0', 'max:'.Settings::MAX_AUTO_DISABLE_AFTER],
            'notify_on_disable' => ['required', 'boolean'],
        ]);

        Settings::for((int) $user->organization_id)->put([
            'retention_days' => (int) $validated['retention_days'],
            'include_failed' => (bool) $validated['include_failed'],
            'auto_disable_after' => (int) $validated['auto_disable_after'],
            'notify_on_disable' => (bool) $validated['notify_on_disable'],
        ]);

        return $this->done($request, __('webhooks-plus::messages.saved'));
    }
}
