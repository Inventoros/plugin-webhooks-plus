<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Support;

use Inventoros\Plugins\WebhooksPlus\Models\Setting;

/**
 * Per-organization settings, stored in the plugin's own table so uninstalling
 * the plugin removes them with the table.
 */
final class Settings
{
    /**
     * Every setting and its default. Unknown keys are never stored.
     *
     *  - retention_days: delivery log (core rows of this organization's
     *    webhooks) and Webhooks+ attempt and replay records older than this
     *    are deleted nightly.
     *  - include_failed: also delete failed deliveries past retention (core
     *    keeps failed rows until someone deletes them).
     *  - auto_disable_after: consecutive failed attempts before an endpoint
     *    is paused; 0 turns the circuit breaker off. Endpoints may override.
     *  - notify_on_disable: tell Webhooks+ managers in the app when an
     *    endpoint is paused automatically.
     *
     * @var array<string, mixed>
     */
    public const DEFAULTS = [
        'retention_days' => 30,
        'include_failed' => false,
        'auto_disable_after' => 20,
        'notify_on_disable' => true,
    ];

    public const MIN_RETENTION_DAYS = 1;

    public const MAX_RETENTION_DAYS = 365;

    public const MAX_AUTO_DISABLE_AFTER = 1000;

    private function __construct(private readonly int $organizationId) {}

    public static function for(int $organizationId): self
    {
        return new self($organizationId);
    }

    public function get(string $key): mixed
    {
        if (! array_key_exists($key, self::DEFAULTS)) {
            throw new \InvalidArgumentException("Unknown Webhooks+ setting \"{$key}\".");
        }

        $row = Setting::query()
            ->where('organization_id', $this->organizationId)
            ->where('key', $key)
            ->first();

        return $row === null ? self::DEFAULTS[$key] : $row->value;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $stored = Setting::query()
            ->where('organization_id', $this->organizationId)
            ->get()
            ->mapWithKeys(fn (Setting $row) => [$row->key => $row->value])
            ->all();

        return array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function put(array $values): void
    {
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            Setting::query()->updateOrCreate(
                ['organization_id' => $this->organizationId, 'key' => $key],
                ['value' => $value],
            );
        }
    }
}
