# WP-CLI Telemetry

Opt-in anonymous usage telemetry for [WP-CLI](https://wp-cli.org/).

Installing this WP-CLI package lets users opt in to sharing strictly anonymized usage statistics—commands run, flag names used, execution outcomes, WP-CLI configuration shape, PHP/OS/CI/container environments, and WordPress version metadata—with **zero impact on command latency** and **strict privacy guarantees**.

## Requirements

- PHP `>= 8.0`
- WP-CLI `^2.5 || ^3.0`
- Zero third-party runtime dependencies (uses `ext-curl` when available, with a PHP stream fallback)

## Installation

Install as a WP-CLI package to opt in:

```bash
wp package install swissspidy/wp-cli-telemetry
```

Or via Composer in a project using WP-CLI:

```bash
composer require swissspidy/wp-cli-telemetry
```

Uninstall at any time to opt out completely:

```bash
wp package uninstall swissspidy/wp-cli-telemetry
```

## Choosing a Telemetry Backend

There is no single universal standard for CLI telemetry—different projects choose different tradeoffs between simplicity, cost, privacy, and querying power. This package ships with a pluggable `TransportInterface` and **five built-in transports** so you can connect whichever backend fits best:

| Transport | Best For | Notes |
| --- | --- | --- |
| **`http`** (Recommended for OSS projects) | Self-hosted collector (Cloudflare Worker + Analytics Engine / ClickHouse / Postgres) | Full control of your data, no client-side third-party secrets, full nested JSON schema, native batching. Same pattern used by Astro, Next.js, and Homebrew. |
| **`posthog`** | Turnkey product & CLI analytics (Cloud EU/US or self-hosted) | Industry favorite for modern CLIs. Free generous tier, rich SQL/funnel dashboards, uses public write-only project token (`phc_*`), sets `$process_person_profile: false` for anonymous events. |
| **`ga4`** | Teams already standardized on Google Analytics 4 | Uses GA4 Measurement Protocol v2 (`/mp/collect` & `/debug/mp/collect`). Automatically enforces GA4's 25-event batch limit, 25-param limit, 100-char value limit, and `engagement_time_msec`. Note: requires registering custom dimensions in GA4 Admin to view parameters in Explorations. |
| **`plausible`** | Cookieless, GDPR-first web/CLI analytics (Cloud or self-hosted) | Zero persistent user IDs or cookies; sends custom events + `props` to `/api/event`. |
| **`file`** | Local auditing, debugging, or custom offline ETL pipelines | Appends newline-delimited JSON (`events.jsonl`, mode `0600`) locally. |

### Configuration Examples

Configure via `~/.wp-cli/config.yml`, project `wp-cli.yml`, or environment variables (`WP_CLI_TELEMETRY_*`).

#### 1. Generic JSON HTTP Collector (`http`)

```yaml
# ~/.wp-cli/config.yml or wp-cli.yml
telemetry:
  transport: http
  endpoint: https://telemetry.example.com/v1/events
  api_key: optional-bearer-token
```

Or via environment variables:

```bash
export WP_CLI_TELEMETRY_TRANSPORT=http
export WP_CLI_TELEMETRY_ENDPOINT=https://telemetry.example.com/v1/events
```

#### 2. PostHog (`posthog`)

```yaml
telemetry:
  transport: posthog
  endpoint: https://eu.i.posthog.com # or https://us.i.posthog.com or self-hosted URL
  api_key: phc_your_project_api_key
```

#### 3. Google Analytics 4 (`ga4`)

```yaml
telemetry:
  transport: ga4
  measurement_id: G-XXXXXXXXXX
  api_key: your_measurement_protocol_api_secret
```

Verify your GA4 payload against Google's validation endpoint directly from the terminal:

```bash
wp telemetry test --validate
```

#### 4. Plausible Analytics (`plausible`)

```yaml
telemetry:
  transport: plausible
  domain: wp-cli.org
  endpoint: https://plausible.io # or self-hosted URL
```

#### 5. Local File Audit Log (`file`)

```yaml
telemetry:
  transport: file
  endpoint: /tmp/wp-cli-telemetry.jsonl
```

### Environment Variables Reference

Environment variables take precedence over `wp-cli.yml` and local preferences:

| Variable | Default | Description |
| --- | --- | --- |
| `DO_NOT_TRACK` | _(unset)_ | Set to `1` or `true` to disable telemetry (per [donottrack.sh](https://donottrack.sh/)). |
| `WP_CLI_TELEMETRY_DISABLED` | _(unset)_ | Set to `1` or `true` to disable telemetry. |
| `WP_CLI_TELEMETRY_TRANSPORT` | `http` | Backend transport: `http`, `posthog`, `ga4`, `plausible`, `file`, or `null`. |
| `WP_CLI_TELEMETRY_ENDPOINT` | _(empty)_ | Collector URL, PostHog/Plausible host, or file path. |
| `WP_CLI_TELEMETRY_API_KEY` | _(empty)_ | Bearer token (`http`), Project API key (`posthog`), or API secret (`ga4`). |
| `WP_CLI_TELEMETRY_MEASUREMENT_ID` | _(empty)_ | GA4 Measurement ID (`G-XXXXXXXXXX`). |
| `WP_CLI_TELEMETRY_DOMAIN` | _(empty)_ | Site domain for Plausible Analytics. |
| `WP_CLI_TELEMETRY_MODE` | `async` | `async` (detached background worker) or `sync` (send inline on shutdown). |
| `WP_CLI_TELEMETRY_INCLUDE_CUSTOM_COMMANDS` | `0` | Set to `1` to include non-core command names instead of anonymizing them to `custom`. |
| `WP_CLI_TELEMETRY_TIMEOUT` | `2.0` | HTTP request timeout in seconds (`0.5`–`10.0`). |
| `WP_CLI_TELEMETRY_FLUSH_INTERVAL` | `10` | Minimum seconds between automatic background flushes (`0`–`3600`). |
| `WP_CLI_TELEMETRY_MAX_QUEUE_SIZE` | `500` | Maximum unsent events retained in `~/.wp-cli/telemetry/queue.jsonl`. |
| `WP_CLI_TELEMETRY_DIR` | `~/.wp-cli/telemetry` | Directory for local state (`config.json` and `queue.jsonl`). |
| `WP_CLI_TELEMETRY_DEBUG` | `0` | Enable backend debug/validation mode (e.g. GA4 `/debug/mp/collect`). |

## CLI Commands

```bash
# View active status, transport, client ID, and queue size
wp telemetry status [--format=table|json|yaml]

# Preview an anonymized event payload without sending anything
wp telemetry preview [--command="core update"] [--wire] [--format=json|yaml]

# Send a single synchronous test event to verify your backend
wp telemetry test [--validate]

# Flush any queued events immediately
wp telemetry flush

# Pause or resume local telemetry collection
wp telemetry disable [--clear-queue]
wp telemetry enable

# Rotate your random anonymous client ID
wp telemetry reset-id

# Clear pending events from the local queue
wp telemetry clear
```

## Architecture & Performance

1. **Zero command latency (`async` mode):** On PHP shutdown, the package appends a single anonymized JSON line to `~/.wp-cli/telemetry/queue.jsonl` (using `flock` and `0600` permissions) and spawns a lightweight detached background PHP worker (`bin/flush.php`) that drains and batches the queue without loading WordPress or WP-CLI.
2. **Never breaks WP-CLI:** All collection, file I/O, and HTTP delivery errors are safely isolated and never print to stdout/stderr (preserving piped JSON/CSV output like `wp post list --format=json | jq`).
3. **No secrets in process lists:** Background workers read transport configuration from a `0600` file rather than CLI arguments so API keys never appear in `ps`.
4. **Offline resilience:** If a flush fails (offline or backend unreachable), unsent events are safely re-queued up to `max_queue_size`.

## Privacy

See [PRIVACY.md](PRIVACY.md) for the exact specification of what is and is never collected. In short:
- **Never** sends positional argument values, flag values, file paths, URLs, hostnames, SSH hosts, emails, or custom command names (by default).
- **Never** tracks `wp telemetry` commands or `wp cli completions`.
- **Never** loads WordPress on commands that do not load WordPress themselves.

## Custom Transports

You can also register a custom `WP_CLI\Telemetry\Transport\TransportInterface` programmatically (e.g. via a WP-CLI `--require` file):

```php
use WP_CLI\Telemetry\Telemetry;

Telemetry::instance()->set_custom_transport( new MyCustomTransport() );
```

## Development

```bash
composer install
composer test     # runs lint, phpcs, phpstan (level 9), and phpunit
```

## License

MIT — see [LICENSE](LICENSE).
