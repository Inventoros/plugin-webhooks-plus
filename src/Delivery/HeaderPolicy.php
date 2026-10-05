<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Delivery;

/**
 * Which custom headers an endpoint may carry.
 *
 * Custom headers are for authenticating to the receiver (Authorization,
 * X-Api-Key, ...). They may not imitate the headers core or Webhooks+ set,
 * or transport headers that change where or how the request goes. Core
 * enforces the same rule again when it sends (webhook_delivery_request).
 */
final class HeaderPolicy
{
    public const MAX_HEADERS = 10;

    public const MAX_VALUE_LENGTH = 2048;

    private const RESERVED = [
        // Core
        'x-webhook-signature', 'x-webhook-event', 'x-webhook-delivery',
        // Webhooks+
        'x-webhook-id', 'x-webhook-signature-v2', 'x-webhook-timestamp',
        'x-webhook-replay', 'x-webhook-original-delivery', 'x-webhook-test',
        // Transport
        'host', 'content-type', 'content-length', 'transfer-encoding', 'connection',
        'expect', 'te', 'upgrade', 'proxy-authorization', 'cookie', 'user-agent',
    ];

    public static function isReserved(string $name): bool
    {
        return in_array(strtolower($name), self::RESERVED, true);
    }

    /**
     * Validation errors for header name => value pairs; empty when fine.
     *
     * @param  array<mixed>  $headers
     * @return array<string, string>
     */
    public static function errors(array $headers): array
    {
        if (count($headers) > self::MAX_HEADERS) {
            return ['headers' => 'At most '.self::MAX_HEADERS.' custom headers.'];
        }

        $seen = [];

        foreach ($headers as $name => $value) {
            $name = (string) $name;

            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/', $name) !== 1) {
                return ['headers' => "\"{$name}\" is not a valid header name (letters, digits and dashes)."];
            }

            if (self::isReserved($name)) {
                return ['headers' => "{$name} is set by Inventoros and cannot be overridden."];
            }

            if (isset($seen[strtolower($name)])) {
                return ['headers' => "{$name} is listed twice."];
            }

            $seen[strtolower($name)] = true;

            if (! is_string($value) || $value === '' || strlen($value) > self::MAX_VALUE_LENGTH || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
                return ['headers' => "The value of {$name} must be 1 to ".self::MAX_VALUE_LENGTH.' characters on one line.'];
            }
        }

        return [];
    }
}
