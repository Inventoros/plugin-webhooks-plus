<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Http\Controllers;

use App\Models\WebhookDelivery;
use App\Services\WebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inventoros\Plugins\WebhooksPlus\Delivery\DeliveryHooks;
use Inventoros\Plugins\WebhooksPlus\Delivery\EndpointState;
use Inventoros\Plugins\WebhooksPlus\Delivery\HeaderPolicy;
use Inventoros\Plugins\WebhooksPlus\Delivery\SignatureV2;
use Inventoros\Plugins\WebhooksPlus\Delivery\SamplePayloads;
use Inventoros\Plugins\WebhooksPlus\Models\Endpoint;
use Inventoros\Plugins\WebhooksPlus\Models\Filter;
use Inventoros\Plugins\WebhooksPlus\Models\Template;
use Inventoros\Plugins\WebhooksPlus\Payload\ConditionEvaluator;
use Inventoros\Plugins\WebhooksPlus\Payload\TemplateException;
use Inventoros\Plugins\WebhooksPlus\Payload\TemplateRenderer;
use Inventoros\Plugins\WebhooksPlus\Support\Permissions;
use Inventoros\Plugins\WebhooksPlus\Support\Settings;

/**
 * Endpoint configuration: delivery options, custom headers, filters,
 * templates, preview, pause and resume. Every action needs
 * webhooks-plus.manage and works on the user's organization only.
 */
final class EndpointsController extends Controller
{
    use Responds;

    public function options(Request $request, string $webhook): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);
        $hook = Lookup::webhook($user, $webhook);

        // Where core signs every delivery itself there is nothing to choose.
        $offersSignature = ! SignatureV2::coreSigns();

        $validated = $request->validate([
            'timeout_seconds' => ['nullable', 'integer', 'min:'.DeliveryHooks::MIN_TIMEOUT, 'max:'.DeliveryHooks::MAX_TIMEOUT],
            'max_attempts' => ['nullable', 'integer', 'min:1', 'max:'.DeliveryHooks::MAX_ATTEMPTS],
            'backoff' => ['nullable', 'array', 'max:'.DeliveryHooks::MAX_ATTEMPTS],
            'backoff.*' => ['integer', 'min:'.DeliveryHooks::MIN_BACKOFF, 'max:'.DeliveryHooks::MAX_BACKOFF],
            'signature_v2' => [$offersSignature ? 'required' : 'sometimes', 'boolean'],
            'auto_disable_after' => ['nullable', 'integer', 'min:0', 'max:'.Settings::MAX_AUTO_DISABLE_AFTER],
        ]);

        Endpoint::for($hook)->update([
            'timeout_seconds' => $validated['timeout_seconds'] ?? null,
            'max_attempts' => $validated['max_attempts'] ?? null,
            'backoff' => array_values(array_map('intval', $validated['backoff'] ?? [])) ?: null,
            ...($offersSignature ? ['signature_v2' => (bool) $validated['signature_v2']] : []),
            'auto_disable_after' => $validated['auto_disable_after'] ?? null,
        ]);

        return $this->done($request, __('webhooks-plus::messages.options_saved'));
    }

    /**
     * Replace the custom headers. A header sent with value null keeps its
     * stored value (the browser never sees values); one left out is removed.
     */
    public function headers(Request $request, string $webhook): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);
        $hook = Lookup::webhook($user, $webhook);

        $request->validate([
            'headers' => ['present', 'array', 'max:'.HeaderPolicy::MAX_HEADERS],
            'headers.*.name' => ['required', 'string', 'max:64'],
            'headers.*.value' => ['nullable', 'string', 'max:'.HeaderPolicy::MAX_VALUE_LENGTH],
        ]);

        $endpoint = Endpoint::for($hook);
        $stored = $endpoint->headers ?? [];
        $headers = [];

        foreach ($request->input('headers', []) as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $value = $row['value'] ?? null;

            if ($value === null) {
                $match = collect($stored)->keys()->first(fn ($key) => strcasecmp((string) $key, $name) === 0);
                if ($match === null) {
                    throw ValidationException::withMessages(['headers' => "Give a value for {$name}."]);
                }
                $value = $stored[$match];
            }

            $headers[$name] = (string) $value;
        }

        $errors = HeaderPolicy::errors($headers);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $endpoint->update(['headers' => $headers === [] ? null : $headers]);

        return $this->done($request, __('webhooks-plus::messages.headers_saved'));
    }

    public function filters(Request $request, string $webhook): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);
        $hook = Lookup::webhook($user, $webhook);

        $request->validate([
            'filters' => ['present', 'array', 'max:20'],
            'filters.*.event' => ['required', 'string', 'max:150'],
            'filters.*.match' => ['required', 'in:all,any'],
            'filters.*.conditions' => ['present', 'array'],
            'filters.*.is_active' => ['required', 'boolean'],
        ]);

        $events = ['*', ...WebhookService::availableEvents()];
        $rows = [];

        foreach (array_values($request->input('filters', [])) as $i => $filter) {
            if (! in_array($filter['event'], $events, true)) {
                throw ValidationException::withMessages(["filters.{$i}.event" => 'Unknown event.']);
            }

            $errors = ConditionEvaluator::errors($filter['conditions'] ?? []);

            if ($errors !== []) {
                throw ValidationException::withMessages(collect($errors)->mapWithKeys(fn ($message, $key) => ["filters.{$i}.{$key}" => $message])->all());
            }

            $rows[] = [
                'event' => $filter['event'],
                'match' => $filter['match'],
                'conditions' => array_map(fn ($c) => array_intersect_key($c, array_flip(['path', 'operator', 'value'])), $filter['conditions']),
                'is_active' => (bool) $filter['is_active'],
            ];
        }

        DB::transaction(function () use ($hook, $rows): void {
            Filter::query()->where('webhook_id', $hook->id)->delete();

            foreach ($rows as $row) {
                Filter::create($row + ['organization_id' => $hook->organization_id, 'webhook_id' => $hook->id]);
            }
        });

        return $this->done($request, __('webhooks-plus::messages.filters_saved'));
    }

    public function templates(Request $request, string $webhook): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);
        $hook = Lookup::webhook($user, $webhook);

        $request->validate([
            'templates' => ['present', 'array', 'max:50'],
            'templates.*.event' => ['required', 'string', 'max:150', 'distinct'],
            'templates.*.mode' => ['required', 'in:'.implode(',', TemplateRenderer::MODES)],
            'templates.*.definition' => ['required', 'array'],
            'templates.*.is_active' => ['required', 'boolean'],
        ]);

        $events = ['*', ...WebhookService::availableEvents()];
        $rows = [];

        foreach (array_values($request->input('templates', [])) as $i => $template) {
            if (! in_array($template['event'], $events, true)) {
                throw ValidationException::withMessages(["templates.{$i}.event" => 'Unknown event.']);
            }

            $definition = $template['mode'] === 'fields'
                ? ['fields' => $template['definition']['fields'] ?? null]
                : ['template' => $template['definition']['template'] ?? null];

            if (strlen((string) json_encode($definition)) > 65536) {
                throw ValidationException::withMessages(["templates.{$i}.definition" => 'Templates are at most 64 KB.']);
            }

            $errors = TemplateRenderer::errors($template['mode'], $definition);

            if ($errors !== []) {
                throw ValidationException::withMessages(collect($errors)->mapWithKeys(fn ($message, $key) => ["templates.{$i}.{$key}" => $message])->all());
            }

            $rows[] = ['event' => $template['event'], 'mode' => $template['mode'], 'definition' => $definition, 'is_active' => (bool) $template['is_active']];
        }

        DB::transaction(function () use ($hook, $rows): void {
            Template::query()->where('webhook_id', $hook->id)->delete();

            foreach ($rows as $row) {
                Template::create($row + ['organization_id' => $hook->organization_id, 'webhook_id' => $hook->id]);
            }
        });

        return $this->done($request, __('webhooks-plus::messages.templates_saved'));
    }

    /**
     * Render a template and evaluate filters against a sample payload or a
     * past delivery of this endpoint, without sending anything.
     */
    public function preview(Request $request, string $webhook): JsonResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);
        $hook = Lookup::webhook($user, $webhook);

        $validated = $request->validate([
            'event' => ['required', 'string', 'max:150'],
            'delivery_id' => ['nullable', 'integer'],
            'template' => ['nullable', 'array'],
            'template.mode' => ['required_with:template', 'in:'.implode(',', TemplateRenderer::MODES)],
            'template.definition' => ['required_with:template', 'array'],
            'filters' => ['nullable', 'array', 'max:20'],
        ]);

        if (! empty($validated['delivery_id'])) {
            $delivery = WebhookDelivery::query()
                ->where('organization_id', $user->organization_id)
                ->where('webhook_id', $hook->id)
                ->whereKey($validated['delivery_id'])
                ->first();
            abort_if($delivery === null, 404);
            $payload = is_array($delivery->payload) ? $delivery->payload : [];
        } else {
            $payload = SamplePayloads::envelope($validated['event'], (int) $hook->organization_id);
        }

        $passes = true;
        foreach ($request->input('filters', []) as $filter) {
            if (! is_array($filter) || ! in_array($filter['event'] ?? null, ['*', $payload['event'] ?? $validated['event']], true) || ! ($filter['is_active'] ?? true)) {
                continue;
            }
            if (ConditionEvaluator::errors($filter['conditions'] ?? null) !== []) {
                return response()->json(['message' => 'A filter is not valid yet.'], 422);
            }
            $passes = $passes && ConditionEvaluator::passes($filter['conditions'], ($filter['match'] ?? 'all') === 'any' ? 'any' : 'all', $payload);
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        if (! empty($validated['template'])) {
            try {
                $body = json_encode(json_decode(TemplateRenderer::render($validated['template']['mode'], $validated['template']['definition'], $payload)), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            } catch (TemplateException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        return response()->json([
            'delivers' => $passes,
            'input' => $payload,
            'body' => $body,
        ]);
    }

    public function pause(Request $request, string $webhook): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);
        $hook = Lookup::webhook($user, $webhook);

        app(EndpointState::class)->pause($hook, $user);

        return $this->done($request, __('webhooks-plus::messages.paused'));
    }

    public function resume(Request $request, string $webhook): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        abort_unless(Permissions::allows($user, Permissions::MANAGE), 403);
        $hook = Lookup::webhook($user, $webhook);

        app(EndpointState::class)->resume($hook);

        return $this->done($request, __('webhooks-plus::messages.resumed'));
    }
}
