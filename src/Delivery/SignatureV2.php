<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Delivery;

use App\Services\WebhookService;

/**
 * Timestamped signature ("v2"), sent next to X-Webhook-Signature.
 *
 * Since Inventoros 2.6 core sends it itself on every delivery and does not
 * let plugins set it, so the plugin adds nothing there (coreSigns()):
 *
 *     X-Webhook-Signature-V2: 5f2b...e9
 *     X-Webhook-Timestamp: 1767225600
 *
 * On older cores the plugin signs the endpoints that turn it on:
 *
 *     X-Webhook-Signature-V2: t=1767225600,v1=5f2b...e9
 *     X-Webhook-Timestamp: 1767225600
 *
 * Both are hex HMAC-SHA256 over "{timestamp}.{raw body}" with the endpoint's
 * signing secret (the same secret as X-Webhook-Signature). Because the timestamp is
 * signed, a receiver that rejects timestamps older than a few minutes
 * cannot be fed a captured request again later. Each retry is signed with
 * a new timestamp.
 */
final class SignatureV2
{
    public const HEADER = 'X-Webhook-Signature-V2';

    public const TIMESTAMP_HEADER = 'X-Webhook-Timestamp';

    public const DEFAULT_TOLERANCE = 300;

    /**
     * Whether core signs every delivery with a timestamp itself.
     */
    public static function coreSigns(): bool
    {
        return method_exists(WebhookService::class, 'signWithTimestamp');
    }

    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * Receiver-side check, also used by the tests and documented in
     * docs/signatures.md: the header parses (core's format with the
     * X-Webhook-Timestamp header, or the plugin's own), the timestamp is
     * within the tolerance, and a signature matches (constant-time
     * comparison).
     */
    public static function verify(string $body, string $header, string $secret, int $now, int $tolerance = self::DEFAULT_TOLERANCE, string $timestampHeader = ''): bool
    {
        $timestamp = null;
        $signatures = [];

        if (! str_contains($header, '=')) {
            $timestamp = ctype_digit($timestampHeader) ? (int) $timestampHeader : null;
            $signatures = $header === '' ? [] : [$header];
        }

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
