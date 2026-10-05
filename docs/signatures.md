# Verifying Webhooks+ deliveries

Every delivery carries core's signature. Endpoints with **signature v2** turned on also carry a timestamped signature that stops a captured request from being accepted again later.

| Header | Value |
|--------|-------|
| `X-Webhook-Signature` | Hex HMAC-SHA256 of the raw body with the endpoint's signing secret (core). |
| `X-Webhook-Signature-V2` | `t=<unix seconds>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">` (signature v2). |
| `X-Webhook-Timestamp` | The same `<t>` (signature v2). |
| `X-Webhook-Id` | The event id (`id` in the Inventoros payload). Unchanged across retries and replays: use it to ignore duplicates. |
| `X-Webhook-Replay` | `true` on a replay, with `X-Webhook-Original-Delivery` set to the original delivery number. |
| `X-Webhook-Test` | `true` on a test send from Webhooks+. |
| `X-Webhook-Event`, `X-Webhook-Delivery` | The event name and the delivery number (core). |

The secret is the endpoint's signing secret from Settings > Webhooks (shown once when the webhook is created or the secret is rotated). Always compute the HMAC over the **raw request body bytes**, before any JSON parsing, and compare in constant time. With a payload template, the body is the rendered template; the signatures cover exactly what was sent.

Recommended receiver checks, in order:

1. Parse `X-Webhook-Signature-V2`; reject if `t` is more than 300 seconds from your clock.
2. Compute `HMAC_SHA256(secret, t + "." + rawBody)` and compare it with each `v1` value.
3. Drop the request if you already processed its `X-Webhook-Id`.

## PHP

```php
function verify_inventoros(string $rawBody, string $header, string $secret, int $tolerance = 300): bool
{
    $timestamp = null;
    $signatures = [];

    foreach (explode(',', $header) as $part) {
        [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($key === 't' && ctype_digit($value)) {
            $timestamp = (int) $value;
        } elseif ($key === 'v1') {
            $signatures[] = $value;
        }
    }

    if ($timestamp === null || abs(time() - $timestamp) > $tolerance) {
        return false;
    }

    $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

    foreach ($signatures as $signature) {
        if (hash_equals($expected, $signature)) {
            return true;
        }
    }

    return false;
}

// Laravel: verify_inventoros($request->getContent(), $request->header('X-Webhook-Signature-V2', ''), $secret)
```

## Node.js

```js
import crypto from 'node:crypto';

export function verifyInventoros(rawBody, header, secret, tolerance = 300) {
    let t = null;
    const signatures = [];
    for (const part of (header || '').split(',')) {
        const [key, value = ''] = part.trim().split('=');
        if (key === 't' && /^\d+$/.test(value)) t = Number(value);
        if (key === 'v1') signatures.push(value);
    }
    if (t === null || Math.abs(Date.now() / 1000 - t) > tolerance) return false;

    const expected = crypto.createHmac('sha256', secret).update(`${t}.`).update(rawBody).digest();

    return signatures.some((sig) => {
        const given = Buffer.from(sig, 'hex');
        return given.length === expected.length && crypto.timingSafeEqual(given, expected);
    });
}

// Express: app.post('/hook', express.raw({ type: 'application/json' }), (req, res) =>
//     verifyInventoros(req.body, req.get('X-Webhook-Signature-V2'), process.env.INVENTOROS_SECRET) ? res.sendStatus(200) : res.sendStatus(400));
```

## Python

```python
import hashlib
import hmac
import time


def verify_inventoros(raw_body: bytes, header: str, secret: str, tolerance: int = 300) -> bool:
    timestamp, signatures = None, []
    for part in (header or "").split(","):
        key, _, value = part.strip().partition("=")
        if key == "t" and value.isdigit():
            timestamp = int(value)
        elif key == "v1":
            signatures.append(value)

    if timestamp is None or abs(time.time() - timestamp) > tolerance:
        return False

    expected = hmac.new(secret.encode(), f"{timestamp}.".encode() + raw_body, hashlib.sha256).hexdigest()
    return any(hmac.compare_digest(expected, sig) for sig in signatures)


# Flask: verify_inventoros(request.get_data(), request.headers.get("X-Webhook-Signature-V2", ""), SECRET)
```

## Core signature only

Without signature v2, check `X-Webhook-Signature` against `HMAC_SHA256(secret, rawBody)` the same way, and deduplicate on `X-Webhook-Id`. It has no timestamp, so it cannot reject an old request replayed by a third party: turn on signature v2 where that matters.
