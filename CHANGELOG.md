# Changelog

All notable changes to this plugin are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the plugin uses [semantic versioning](https://semver.org/).

## [Unreleased]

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
