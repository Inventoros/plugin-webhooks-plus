# Webhooks+ for Inventoros

<img src="assets/icon.svg" alt="" width="72" height="72" align="right">

**Control, inspect and replay outbound webhooks.** An Inventoros Official plugin (free, AGPL-3.0-or-later).

Configure advanced outbound webhooks for Inventoros events. Filter what each endpoint receives and use payload templates to shape the data you send.

Review deliveries in a dashboard and replay webhook deliveries when needed. Set secrets and retry behavior per endpoint to manage each connection separately.

## Contents

- [What it adds to Inventoros](#what-it-adds-to-inventoros)
- [Features](#features)
- [Screenshots](#screenshots)
- [Install](#install)
- [Configure](#configure)
- [Permissions](#permissions)
- [Security](#security)
- [Compatibility](#compatibility)
- [Develop and test](#develop-and-test)
- [FAQ](#faq)
- [License](#license)

## What it adds to Inventoros

Inventoros already sends signed webhooks (Settings > Webhooks) for products, stock, orders, payments, shipments, purchase orders, customers, returns, transfers, work orders, stock audits and plugin events, with retries, private-address checks and a delivery log. Webhooks+ works on those same endpoints and adds what that list does not have. It never sends HTTP itself: every delivery, replay and test goes through core's delivery job, so core's signing, retries and send-time destination checks always apply.

## Features

- **Event filters** per endpoint and event: conditions on payload fields (`data.order.total` greater than 100, `data.order.items.*.warehouse_id` is one of 1, 2, status not in cancelled). Filtered-out events are not logged or sent.
- **Payload templates**: keep only chosen fields, or write the JSON to send with `{{ path | filter }}` placeholders. Data only, no code runs ([why](docs/configuration.md#templates)).
- **Custom headers** per endpoint (for example `Authorization`), encrypted at rest and write-only in the browser.
- **Retry and timeout overrides** per endpoint: 1 to 10 attempts, waits from 10 seconds to 24 hours, timeouts up to 30 seconds.
- **Signature v2**: a timestamped HMAC so receivers can reject replayed requests ([verification code in PHP, Node.js and Python](docs/signatures.md)). Inventoros 2.6 and later send it on every delivery; on older versions Webhooks+ adds it to the endpoints you choose.
- **Idempotency**: every delivery carries `X-Webhook-Id`, unchanged across retries and replays.
- **Delivery dashboard**: success rate, average and p95 latency, failures and paused endpoints over 24 hours, 7 days or 30 days; a delivery log per endpoint and an attempt timeline per delivery.
- **Replay** any past delivery, or **bulk replay** the failed ones of a period (each original once, safe to run twice).
- **Test sends** with realistic sample payloads for every event type, through the endpoint's template and headers.
- **Pause and resume** endpoints, and **automatic pausing** after N failed attempts in a row, with an in-app notification and a `webhooks-plus.endpoint_disabled` event.
- **Delivery log retention** per organization.

## Screenshots

| Dashboard | Endpoint |
|-----------|----------|
| ![Delivery dashboard](docs/screenshots/dashboard.png) | ![Endpoint with delivery log](docs/screenshots/endpoint.png) |
| **Configuration** | **Delivery** |
| ![Filters, templates and preview](docs/screenshots/configure.png) | ![Attempt timeline and payload](docs/screenshots/delivery.png) |

More: [paused endpoint](docs/screenshots/endpoint-paused.png), [settings](docs/screenshots/settings.png), [phone](docs/screenshots/dashboard-mobile.png).

## Install

1. Download `webhooks-plus-X.Y.Z.zip` from the [latest release](https://github.com/Inventoros/plugin-webhooks-plus/releases) (or install from the inventoros.com marketplace).
2. In Inventoros, go to **Plugins > Upload**, choose the ZIP and activate it. Activation creates the plugin's tables; nothing in core changes.
3. Open **Webhooks+** in the menu. Your existing webhooks are listed; create new ones in Settings > Webhooks.

Deactivating keeps everything; core webhooks keep sending plain deliveries. Deleting the plugin drops its tables and permissions and leaves core webhooks and their delivery log in place (an endpoint paused at that moment stays paused).

## Configure

Open an endpoint and choose **Configure**: delivery options, custom headers, filters and templates, with a preview that renders a sample or past delivery and sends nothing. Organization settings (retention, automatic pausing, notifications) are under **Webhooks+ > Settings**. The full reference for paths, operators, template filters and limits is in [docs/configuration.md](docs/configuration.md).

## Permissions

| Permission | Allows | Also needs |
|------------|--------|------------|
| `webhooks-plus.view` | Dashboard, endpoint and delivery pages: status, timing and error summaries. Payload and response bodies stay hidden. | |
| `webhooks-plus.replay` | Replay, bulk replay and test sends (includes view). | |
| `webhooks-plus.manage` | Configuration, pause and resume, settings, reading payloads (includes replay and view). | Manage Organization, as core's webhook pages require |

Administrators have all three. On an Inventoros without plugin permissions, everything needs Manage Organization.

## Security

- Replays and test sends are refused before anything is queued when the endpoint resolves to a private, loopback, link-local or cloud metadata address (including IPv6 literals); core checks the address again when it sends (DNS rebinding) and does not follow redirects. Filters, templates and headers cannot change the destination.
- Templates are rendered by a data-only renderer: values are JSON-encoded, payload text cannot add keys, and placeholders inside payload data are never evaluated. A broken template sends the envelope with an error flag, never the full payload.
- Custom header values are encrypted, never returned to the browser, and cannot override Inventoros or transport headers.
- Every page and action checks the permission and the organization on the server; another organization's ids answer 404.

See [SECURITY.md](SECURITY.md) to report a vulnerability.

## Compatibility

- On cores with organization memberships (Inventoros#257) members who joined from another organization are included; older cores use the home organization only.
- Inventoros 2.0.0 or later, PHP 8.4 or later. SQLite, MySQL and PostgreSQL.
- **Filters, templates, custom headers, retry and timeout overrides, signature v2, latency and automatic pausing need core's webhook delivery hooks** (`webhook_should_deliver`, `webhook_delivery_request`, `webhook_delivery_retry_policy`, `webhook_delivery_attempted`), added in [Inventoros#253](https://github.com/Inventoros/Inventoros/pull/253). The plugin detects them; on an Inventoros without them it still installs, and replay, bulk replay, test sends, pause and resume, retention and the dashboard's delivery outcomes work, while the configuration pages show a notice.
- Uses `register_permission()` and `register_webhook_event()` when available.
- Since Inventoros 2.6 core sends `X-Webhook-Signature-V2` (bare hex) and `X-Webhook-Timestamp` on every delivery. Webhooks+ then adds no signature of its own and does not offer the option. Receivers written for the older `t=...,v1=...` format must also accept core's: see [docs/signatures.md](docs/signatures.md).
- Routes follow the plugin route namespace: names `plg.webhooks-plus.*`, pages and actions under `/p/webhooks-plus/` (the dashboard moved from `/webhooks-plus` to `/p/webhooks-plus` in 1.0.1). Endpoint-paused notifications created by 1.0.0 still link to the old address; open the endpoint from the dashboard instead.
- The sidebar item is translated on cores that translate plugin menu items (`label_key`).

## Develop and test

```bash
# Inventoros checkout with composer install done
git clone https://github.com/Inventoros/plugin-webhooks-plus plugins/webhooks-plus
(cd plugins/webhooks-plus/ui && npm ci && npm run build)
vendor/bin/phpunit -c plugins/webhooks-plus/phpunit.xml        # SQLite
vendor/bin/phpunit -c plugins/webhooks-plus/phpunit.mysql.xml  # or .pgsql.xml
```

HTTP is always faked in tests. Screenshots: see `e2e/playwright.config.ts`. CI runs the suite on SQLite, MySQL and PostgreSQL and installs the release ZIP into a fresh Inventoros. Conventions: [docs/CONVENTIONS.md](docs/CONVENTIONS.md).

## FAQ

**Does a filtered-out event show up in the delivery log?** No. Core asks the filter before it logs, so nothing is stored or sent for that endpoint.

**Will a replay create a duplicate on my side?** It carries the original `X-Webhook-Id` (the payload `id`). Store processed ids and ignore repeats; `X-Webhook-Replay: true` marks replays.

**What happens to events while an endpoint is paused?** They are not sent and not queued for later. Use bulk replay for the failed deliveries of a period after you resume.

**Can a template call functions or read other data?** No. Placeholders read paths of the payload being sent and pass them through a fixed list of filters.

## License

[AGPL-3.0-or-later](LICENSE). Inventoros is AGPL-3.0.
