# Verifying Webhooks+ deliveries

Every delivery carries core's signature. Since Inventoros 2.6 core also signs every delivery with a timestamp, which stops a captured request from being accepted again later; Webhooks+ adds nothing to it and there is nothing to turn on. On older versions Webhooks+ sends a timestamped signature itself, for endpoints with **signature v2** turned on. Both use the same header with a different format, and the code below accepts either.

| Header | Value |
|--------|-------|
| `X-Webhook-Signature` | Hex HMAC-SHA256 of the raw body with the endpoint's signing secret (core). |
| `X-Webhook-Signature-V2` | Inventoros 2.6 and later (core): `<hex HMAC-SHA256 of "<timestamp>.<raw body>">`, with the timestamp in `X-Webhook-Timestamp`. Before 2.6 (Webhooks+, signature v2 on): `t=<timestamp>,v1=<the same HMAC>`. |
| `X-Webhook-Timestamp` | Unix seconds when this attempt was signed. Each retry gets a new one. |
| `X-Webhook-Id` | The event id (`id` in the Inventoros payload). Unchanged across retries and replays: use it to ignore duplicates. |
| `X-Webhook-Replay` | `true` on a replay, with `X-Webhook-Original-Delivery` set to the original delivery number. |
| `X-Webhook-Test` | `true` on a test send from Webhooks+. |
| `X-Webhook-Event`, `X-Webhook-Delivery` | The event name and the delivery number (core). |

The secret is the endpoint's signing secret from Settings > Webhooks (shown once when the webhook is created or the secret is rotated). Always compute the HMAC over the **raw request body bytes**, before any JSON parsing, and compare in constant time. With a payload template, the body is the rendered template; the signatures cover exactly what was sent.

Recommended receiver checks, in order:

1. Take the timestamp from `X-Webhook-Timestamp` (or from `t` when `X-Webhook-Signature-V2` is in the older `t=...,v1=...` format); reject if it is more than 300 seconds from your clock.
2. Compute `HMAC_SHA256(secret, timestamp + "." + rawBody)` and compare it with `X-Webhook-Signature-V2` (or with each `v1` value).
3. Drop the request if you already processed its `X-Webhook-Id`.

## PHP

```php
// $signature: X-Webhook-Signature-V2, $timestamp: X-Webhook-Timestamp
function verify_inventoros(string $rawBody, string $signature, string $timestamp, string $secret, int $tolerance = 300): bool
{
    $signatures = [$signature];

    // Before Inventoros 2.6: t=<timestamp>,v1=<signature>
    if (str_contains($signature, '=')) {
        $timestamp = '';
        $signatures = [];
        foreach (explode(',', $signature) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }
    }

    if (preg_match('/^\d{1,12}\z/', $timestamp) !== 1 || abs(time() - (int) $timestamp) > $tolerance) {
        return false;
    }

    $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

    foreach ($signatures as $candidate) {
        if (hash_equals($expected, $candidate)) {
            return true;
        }
    }

    return false;
}

// Laravel: verify_inventoros($request->getContent(), $request->header('X-Webhook-Signature-V2', ''), $request->header('X-Webhook-Timestamp', ''), $secret)
```

## Node.js

```js
import crypto from 'node:crypto';

// signature: X-Webhook-Signature-V2, timestamp: X-Webhook-Timestamp
export function verifyInventoros(rawBody, signature, timestamp, secret, tolerance = 300) {
    let signatures = [signature || ''];

    // Before Inventoros 2.6: t=<timestamp>,v1=<signature>
    if (signatures[0].includes('=')) {
        const parts = signatures[0].split(',').map((part) => part.trim().split('='));
        timestamp = parts.find(([key]) => key === 't')?.[1];
        signatures = parts.filter(([key]) => key === 'v1').map(([, value]) => value);
    }

    if (!/^\d{1,12}$/.test(timestamp || '') || Math.abs(Date.now() / 1000 - Number(timestamp)) > tolerance) return false;

    const expected = crypto.createHmac('sha256', secret).update(`${timestamp}.`).update(rawBody).digest();

    return signatures.some((sig) => {
        const given = Buffer.from(sig, 'hex');
        return given.length === expected.length && crypto.timingSafeEqual(given, expected);
    });
}

// Express: app.post('/hook', express.raw({ type: 'application/json' }), (req, res) =>
//     verifyInventoros(req.body, req.get('X-Webhook-Signature-V2'), req.get('X-Webhook-Timestamp'), process.env.INVENTOROS_SECRET) ? res.sendStatus(200) : res.sendStatus(400));
```

## Python

```python
import hashlib
import hmac
import re
import time


# signature: X-Webhook-Signature-V2, timestamp: X-Webhook-Timestamp
def verify_inventoros(raw_body: bytes, signature: str, timestamp: str, secret: str, tolerance: int = 300) -> bool:
    signatures = [signature]

    # Before Inventoros 2.6: t=<timestamp>,v1=<signature>
    if "=" in signature:
        parts = [part.strip().partition("=") for part in signature.split(",")]
        timestamp = next((value for key, _, value in parts if key == "t"), "")
        signatures = [value for key, _, value in parts if key == "v1"]

    if not re.fullmatch(r"[0-9]{1,12}", timestamp) or abs(time.time() - int(timestamp)) > tolerance:
        return False

    expected = hmac.new(secret.encode(), f"{timestamp}.".encode() + raw_body, hashlib.sha256).hexdigest().encode()
    return any(hmac.compare_digest(expected, candidate.encode()) for candidate in signatures)


# Flask: verify_inventoros(request.get_data(), request.headers.get("X-Webhook-Signature-V2", ""), request.headers.get("X-Webhook-Timestamp", ""), SECRET)
```

## Core signature only

Without a timestamped signature (Inventoros before 2.6 with signature v2 off), check `X-Webhook-Signature` against `HMAC_SHA256(secret, rawBody)` the same way, and deduplicate on `X-Webhook-Id`. It has no timestamp, so it cannot reject an old request replayed by a third party: verify `X-Webhook-Signature-V2` where that matters, turning signature v2 on first on those older versions.
