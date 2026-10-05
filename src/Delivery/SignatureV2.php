<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Delivery;

/**
 * Timestamped signature ("v2"), sent next to core's X-Webhook-Signature.
 *
 *     X-Webhook-Signature-V2: t=1767225600,v1=5f2b...e9
 *     X-Webhook-Timestamp: 1767225600
 *
 * v1 is hex HMAC-SHA256 over "{t}.{raw body}" with the endpoint's signing
 * secret (the same secret as core's signature). Because the timestamp is
 * signed, a receiver that rejects timestamps older than a few minutes
 * cannot be fed a captured request again later. Each retry is signed with
 * a new timestamp.
 */
final class SignatureV2
{
    public const HEADER = 'X-Webhook-Signature-V2';

    public const TIMESTAMP_HEADER = 'X-Webhook-Timestamp';

    public const DEFAULT_TOLERANCE = 300;

    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * Receiver-side check, also used by the tests and documented in the
     * README: the header parses, the timestamp is within the tolerance, and
     * one of the v1 signatures matches (constant-time comparison).
     */
    public static function verify(string $body, string $header, string $secret, int $now, int $tolerance = self::DEFAULT_TOLERANCE): bool
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === [] || abs($now - $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
