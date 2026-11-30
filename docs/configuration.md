# Configuring Webhooks+

Everything here is per endpoint (a webhook from Settings > Webhooks) unless it says otherwise. Configuration needs the `webhooks-plus.manage` permission.

## Contents

- [Payload paths](#payload-paths)
- [Filters](#filters)
- [Templates](#templates)
- [Delivery options](#delivery-options)
- [Custom headers](#custom-headers)
- [Automatic pausing](#automatic-pausing)
- [Retention](#retention)
- [Replays and test sends](#replays-and-test-sends)

## Payload paths

Filters and templates read the payload Inventoros builds for every event:

```json
{
    "id": "wh_8Kx0...",
    "event": "order.created",
    "timestamp": "2026-10-05T10:00:00+00:00",
    "organization_id": 1,
    "data": { "order": { "order_number": "ORD-2001", "total": "141.78", "items": [ { "sku": "WID-001", "warehouse_id": 1 } ] } }
}
```

A path is dot-separated keys from the top: `event`, `data.order.total`, `data.order.items.0.sku`. `*` stands for every element of a list: `data.order.items.*.warehouse_id`. Keys use letters, digits, `_` and `-`; at most 12 parts and 200 characters. Use the preview on the configuration page, or open a delivery (managers see its payload), to find the paths of an event.

## Filters

A filter applies to one event or to every event (`*`) and has 1 to 20 conditions, matched **all** or **any**. When several active filters apply to an event, all of them must pass. Filtered-out events are not logged or sent to that endpoint; other endpoints are not affected. Test sends skip filters.

| Operator | Holds when |
|----------|------------|
| `eq` / `neq` | equal / not equal. Numbers compare as numbers (`"141.78"` equals `141.78`); text is exact and case sensitive. `eq` with `null` matches a field that is present and null (use `missing` for absent or null). |
| `gt`, `gte`, `lt`, `lte` | both sides are numbers and the comparison holds. Text never matches. |
| `in` / `not_in` | equal to one / none of a list (up to 100 values). |
| `contains` / `not_contains` | a list contains the value, or text contains the text. |
| `starts_with` | text starts with the text. |
| `exists` / `missing` | the field is present and not null / absent or null. |

With `*`, positive operators hold when **any** element matches, negative ones (`neq`, `not_in`, `not_contains`) when **none** does. An unknown operator or invalid path never matches.

## Templates

A template applies to one event or to every event (`*`); an event's own template wins over `*`. Without a template the full payload is sent.

**Choose fields** keeps only the listed paths, with their nesting. `data.order.items.*.sku` keeps the `sku` of every item. Missing fields are left out.

**JSON template** sends the JSON you write, with placeholders in string values:

```json
{
    "external_id": "{{ data.order.order_number }}",
    "total": "{{ data.order.total | float }}",
    "customer": { "email": "{{ data.order.customer_email | lower }}" },
    "lines": "{{ data.order.items }}",
    "channel": "{{ data.order.source | default:\"inventoros\" }}",
    "summary": "Order {{ data.order.order_number }} with {{ data.order.items | count }} lines"
}
```

- A string that is exactly one placeholder becomes the value with its type (number, list, object, `null` when missing).
- A placeholder inside longer text is written as text (lists and objects as JSON, `null` as nothing).
- Object keys and everything that is not a placeholder are copied as written.
- Filters, chained with `|`: `default:<json>` (when null, empty text or empty list), `upper`, `lower`, `trim`, `string`, `int`, `float`, `bool`, `json`, `join:"<separator>"`, `count`, `first`, `last`, `round:<digits>`. Anything else is rejected when you save.

Limits: 64 KB per template, 12 levels, 2,000 values, 500 placeholders, 1 MB rendered.

**Why not Twig or another template engine?** None ships with Inventoros and a plugin cannot add a composer dependency; and even a sandboxed engine is a programming language with its own attack surface. A webhook body only needs field selection and reshaping, so Webhooks+ uses a data-only renderer: placeholders are paths, filters are a fixed list, values are inserted into a PHP structure that `json_encode` writes, and placeholders inside payload values are never evaluated. Payload text therefore cannot break out of a string, add keys or run anything.

If a stored template cannot be rendered when a delivery is sent, the endpoint receives the envelope (`id`, `event`, `timestamp`) with `template_error`, never the full payload, and the problem is logged.

## Delivery options

| Option | Range | Empty means |
|--------|-------|-------------|
| Timeout | 1 to 30 seconds | 30 seconds |
| Attempts | 1 to 10 | 5 |
| Wait between attempts | 10 seconds to 24 hours each, up to 10 values; the last repeats | 1 min, 5 min, 30 min, 2 h, 24 h |
| Signature v2 (Inventoros before 2.6 only; later versions sign every delivery with a timestamp themselves) | on or off | off |
| Pause after failed attempts in a row | 0 (never) to 1,000 | the organization default |

Core enforces the same bounds again when it sends. Attempts and waits apply to deliveries queued after the change.

## Custom headers

Up to 10 headers, names of letters, digits and dashes, values up to 2,048 characters on one line. Values are encrypted in the database and never sent back to the browser: the page shows names only, and a header saved with an empty value keeps its stored value. `X-Webhook-*`, `Host`, `Content-Type`, `Content-Length`, `Cookie`, `User-Agent` and other transport headers are refused.

## Automatic pausing

Each failed attempt (an HTTP error, a timeout, or a refused destination) adds one to the endpoint's count; a success resets it. Test sends do not count. When the count reaches the threshold (organization default 20, per-endpoint override, 0 turns it off) the endpoint is paused through core's own active switch, so the core Webhooks page shows it as inactive and nothing more is sent. People with `webhooks-plus.manage` get an in-app notification (unless turned off), other plugins get the `webhooks_plus_endpoint_disabled` action, and endpoints subscribed to the `webhooks-plus.endpoint_disabled` event receive it. Resume from the endpoint page; that resets the count.

## Retention

Webhooks+ > Settings > **Keep deliveries for** (1 to 365 days, default 30). Every night (`webhooks-plus:prune`, 03:50) Webhooks+ deletes this organization's delivery log rows and its own attempt and replay records older than that. Failed deliveries are kept unless **Also delete failed deliveries** is on. Inventoros's own nightly `webhooks:prune` still removes delivered entries after 30 days, so a longer retention keeps failed deliveries and Webhooks+ records longer, not delivered ones.

## Replays and test sends

- **Replay** sends a past delivery's payload again as a new delivery (the original stays as it was). A replay of a replay resends the original. The same delivery cannot be replayed twice within ten seconds.
- **Replay failed** sends each failed delivery of the chosen period once. A failed replay counts as its original; an original that already has a pending or delivered replay is skipped, so running it twice queues nothing new. At most 500 per run.
- **Send test** sends a made-up payload (`"test": true`) for one of the endpoint's events.
- All three are refused while the endpoint is paused, and when its address is not public.
