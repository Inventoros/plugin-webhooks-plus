# Changelog

All notable changes to this plugin are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the plugin uses [semantic versioning](https://semver.org/).

## [Unreleased]

### Fixed

- The delivery dashboard now calculates 95th percentile latency for all endpoints in one query, keeping the newest 5,000 responses per endpoint.

- Saving a template now checks that round takes 0 to 10 decimal places, join has a text separator, and filters without parameters receive none. Existing templates keep rendering.

- Numeric conditions distinguish adjacent 64-bit integer IDs, including in lists.

## [1.0.3] - 2026-12-28

### Fixed

- The documented verification code rejected every delivery on Inventoros 2.6 and later. Core sends `X-Webhook-Signature-V2` itself there, as a bare hex signature with the time in `X-Webhook-Timestamp`, and drops the plugin's header of the same name. Webhooks+ now leaves the signature to core on those versions, and the PHP, Node.js and Python samples accept core's format as well as the older `t=...,v1=...` one. Receivers that copied the earlier samples need the new ones.

### Changed

- On Inventoros 2.6 and later the endpoint page no longer offers the signature v2 option, which had no effect there, and says that core signs every delivery. Older versions keep the option and the header as they were.

## [1.0.2] - 2026-10-07

### Fixed

- The "endpoint paused" notification reaches members who belong to the organization through a membership rather than as their home organization, checked against the permissions they hold in this organization.

## [1.0.1] - 2026-10-05

### Changed

- Route names are now `plg.webhooks-plus.*`, and the pages and write actions sit under `/p/webhooks-plus/` (the dashboard moves from `/webhooks-plus` to `/p/webhooks-plus`). Newer cores reserve unprefixed URIs for the application and refuse plugins that use them; update bookmarks after upgrading. Endpoint-paused notifications now link to the new endpoint page; notifications created by 1.0.0 keep the old link.
- The sidebar item is translated in all 14 languages on cores that translate plugin menu items.

### Fixed

- CI installs the core's dependencies before placing the plugin in `plugins/`, so composer no longer warns about the plugin's classes.

## [1.0.0] - 2026-10-05

### Added

- Event filters per endpoint and event: conditions on payload paths (with `*` over lists) using eq, neq, gt, gte, lt, lte, in, not_in, contains, not_contains, starts_with, exists and missing, matched all or any.
- Payload templates: keep chosen fields, or a JSON template with `{{ path | filter }}` placeholders rendered by a data-only renderer.
- Custom headers per endpoint, encrypted and write-only.
- Retry (attempts and waits) and timeout overrides per endpoint within safe bounds.
- Signature v2 (`X-Webhook-Signature-V2`, timestamped HMAC) with verification code for PHP, Node.js and Python; `X-Webhook-Id` idempotency header on every delivery; replay and test markers.
- Delivery dashboard (success rate, average and p95 latency, failures, paused endpoints), per-endpoint delivery log, per-delivery attempt timeline.
- Replay of any delivery, bulk replay of failed deliveries (each original once), test sends with sample payloads for every event type, with destination checks before queueing.
- Pause and resume, automatic pausing after failed attempts in a row with in-app notification, a plugin action and the `webhooks-plus.endpoint_disabled` webhook event.
- Delivery log retention per organization (`webhooks-plus:prune`, nightly).
- Permissions `webhooks-plus.view`, `webhooks-plus.replay` and `webhooks-plus.manage`.
- Translations in the 14 languages Inventoros ships.
- Tests inside Inventoros on SQLite, PostgreSQL and MySQL, CI, packaging and release workflows.

### Requires

- Inventoros 2.0.0. Filters, templates, headers, retry and timeout overrides, signature v2, latency and automatic pausing need the webhook delivery hooks from Inventoros#253 and are detected at runtime.
