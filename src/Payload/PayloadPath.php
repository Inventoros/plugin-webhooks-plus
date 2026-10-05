<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Payload;

/**
 * Dot paths into a webhook payload, for filters and templates.
 *
 * A path is dot-separated keys from the envelope root: "event",
 * "data.order.status", "data.order.items.0.sku". "*" matches every element
 * of a list or object: "data.order.items.*.warehouse_id". Nothing else is
 * interpreted: a path is data, never code.
 */
final class PayloadPath
{
    public const MAX_LENGTH = 200;

    public const MAX_SEGMENTS = 12;

    private const SEGMENT = '/^(\*|[A-Za-z0-9_-]{1,64})$/';

    public static function isValid(string $path): bool
    {
        if ($path === '' || strlen($path) > self::MAX_LENGTH) {
            return false;
        }

        $segments = explode('.', $path);

        if (count($segments) > self::MAX_SEGMENTS) {
            return false;
        }

        foreach ($segments as $segment) {
            if (preg_match(self::SEGMENT, $segment) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every value the path reaches (several when it has a "*"). An empty
     * list means the field is missing.
     *
     * @param  array<mixed>  $payload
     * @return array<int, mixed>
     */
    public static function values(array $payload, string $path): array
    {
        if (! self::isValid($path)) {
            return [];
        }

        $current = [$payload];

        foreach (explode('.', $path) as $segment) {
            $next = [];

            foreach ($current as $node) {
                if (! is_array($node)) {
                    continue;
                }

                if ($segment === '*') {
                    foreach ($node as $child) {
                        $next[] = $child;
                    }

                    continue;
                }

                if (array_key_exists($segment, $node)) {
                    $next[] = $node[$segment];
                }
            }

            $current = $next;
        }

        return $current;
    }

    /**
     * The value a template placeholder reads: the single value for a plain
     * path, the list of values for a path with "*", or null when missing.
     *
     * @param  array<mixed>  $payload
     * @return array{0: bool, 1: mixed} [found, value]
     */
    public static function get(array $payload, string $path): array
    {
        $values = self::values($payload, $path);

        if (str_contains($path, '*')) {
            return [$values !== [], $values];
        }

        return $values === [] ? [false, null] : [true, $values[0]];
    }
}
