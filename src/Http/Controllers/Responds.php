<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * One way to answer a successful action: JSON for fetch and API clients, a
 * flash message for Inertia forms.
 */
trait Responds
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function done(Request $request, string $message, array $data = []): RedirectResponse|JsonResponse
    {
        return $request->expectsJson()
            ? response()->json(['message' => $message] + $data)
            : back()->with('success', $message);
    }
}
