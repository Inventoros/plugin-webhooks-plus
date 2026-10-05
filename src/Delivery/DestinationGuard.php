<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Delivery;

use App\Support\PublicHostGuard;
use RuntimeException;

/**
 * Refuses replays and test fires to private, loopback, link-local and
 * metadata destinations before anything is queued, with core's own
 * PublicHostGuard (DNS resolved now).
 *
 * This is the early, user-visible check. It is not the only one: every
 * replay and test fire is sent by core's WebhookDeliveryJob, which resolves
 * the host again at send time (so a name that rebinds to a private address
 * after this check is still refused) and does not follow redirects.
 * Webhooks+ never sends HTTP itself.
 */
class DestinationGuard
{
    /**
     * @throws RuntimeException When the destination is not public
     */
    public function assertDeliverable(string $url): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('Webhook URL must use http or https.');
        }

        // parse_url keeps the brackets of an IPv6 literal ("[::1]"), which
        // then fails both the IP check and DNS; outside production core's
        // guard lets an empty DNS answer through. Check the literal here.
        $host = (string) parse_url($url, PHP_URL_HOST);

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $ip = substr($host, 1, -1);

            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) || ! PublicHostGuard::isPublicIp($ip)) {
                throw new RuntimeException("Webhook URL host '{$host}' is not a public address");
            }
        }

        PublicHostGuard::assertPublic($url);
    }
}
