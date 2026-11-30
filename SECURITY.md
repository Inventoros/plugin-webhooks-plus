# Security policy

## Supported versions

The latest 1.x release of the Webhooks+ plugin receives security fixes.

## Reporting a vulnerability

Please do not open a public issue. Email **security@inventoros.com** with a description, the steps to reproduce and the versions of the plugin and Inventoros you used. We acknowledge reports within three working days and tell you when a fix is released.

## What the plugin guards

- **No outbound HTTP of its own.** Every delivery, replay and test send is a core delivery sent by core's job, which checks at send time that the destination resolves to a public address (DNS rebinding) and does not follow redirects. Replays and test sends are also refused before queueing for private, loopback, link-local, metadata and IPv6 literal destinations. Filters, templates and headers cannot change the URL.
- **Templates run no code.** Paths and a fixed list of filters; values are JSON-encoded, so payload text cannot add keys or break out of strings; placeholders inside payload data are not evaluated; size and depth are limited. A template that fails never falls back to the full payload.
- **Secrets.** Custom header values are encrypted at rest, write-only in the browser and never logged. Signature v2 (on Inventoros before 2.6, where core does not send it itself) uses the endpoint's existing signing secret, which the plugin never displays.
- **Access.** Every page and action checks `webhooks-plus.view`, `.replay` or `.manage` on the server, and `.manage` also needs core's Manage Organization. Payload and response bodies are shown to managers only.
- **Tenancy.** Every query is scoped to the signed-in user's organization; another organization's endpoint or delivery answers 404.
- **Abuse.** Actions are rate limited, a delivery cannot be replayed twice within ten seconds, and bulk replay sends each failed original at most once.
