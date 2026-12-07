# WP-CLI Telemetry

Opt-in anonymous usage telemetry and personal local usage stats for [WP-CLI](https://wp-cli.org/), built on [OpenTelemetry (OTLP/HTTP JSON)](https://opentelemetry.io/docs/specs/otlp/) with zero third-party runtime dependencies.

Installing this WP-CLI package lets users:
- Share strictly anonymized usage statistics via standard **OpenTelemetry (OTLP/HTTP JSON)** (`POST /v1/traces` or `POST /v1/logs`).
- Inspect personal local WP-CLI usage statistics (`wp telemetry stats`) and audit every anonymized event recorded locally (`wp telemetry log`), backed by **SQLite** with automatic **JSONL** fallback.

## Requirements

- PHP `>= 8.0`
- WP-CLI `^3.0`
- Zero third-party runtime dependencies (`ext-curl` recommended with PHP streams fallback; `ext-pdo_sqlite` recommended for local stats with JSONL fallback)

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

## OpenTelemetry (OTLP/HTTP JSON) Export

This package uses a single standard remote wire protocol—**OpenTelemetry OTLP/HTTP JSON** (`POST /v1/traces` or `POST /v1/logs`)—keeping the package lean and vendor-neutral. You can point it at an OpenTelemetry Collector, Grafana Cloud (Tempo/Loki), Axiom, Honeycomb, SigNoz, ClickHouse, or a lightweight reverse-proxy Worker, and swap backends anytime without updating the package.

### Configuration Examples

Configure via standard `OTEL_EXPORTER_OTLP_*` environment variables, `WP_CLI_TELEMETRY_*` environment variables, or `wp-cli.yml` / `~/.wp-cli/config.yml`:

```bash
# Standard OpenTelemetry environment variables:
export OTEL_EXPORTER_OTLP_ENDPOINT="https://otlp.example.com"
export OTEL_EXPORTER_OTLP_HEADERS="Authorization=Bearer%20your-token"

# Optional: emit OTLP LogRecords / Events (/v1/logs) instead of Traces (/v1/traces):
export WP_CLI_TELEMETRY_OTLP_SIGNAL="logs"
```

Or via `~/.wp-cli/config.yml` or project `wp-cli.yml`:

```yaml
telemetry:
  transport: otlp
  endpoint: https://otlp.example.com
  otlp_signal: traces # or "logs"
  otlp_headers:
    Authorization: Bearer your-token
```

For local auditing or offline pipelines, you can also use `transport: file` (appends JSONL to a `0600` file) or `transport: "null"` (local-only mode with zero network requests — quoted so YAML loads it as the string `"null"`).

> **Tip for public community telemetry:** Don't embed a raw backend ingest token in a publicly distributed package. Point `endpoint` at an OpenTelemetry Collector or a lightweight reverse-proxy Worker that rate-limits traffic and injects your backend's `Authorization` header server-side.

### Environment Variables Reference

Environment variables take precedence over `wp-cli.yml` and local preferences:

| Variable | Default | Description |
| --- | --- | --- |
| `DO_NOT_TRACK` | _(unset)_ | Set to `1` or `true` to disable telemetry (per [donottrack.sh](https://donottrack.sh/)). |
| `WP_CLI_TELEMETRY_DISABLED` | _(unset)_ | Set to `1` or `true` to disable telemetry. |
| `WP_CLI_TELEMETRY_TRANSPORT` | `otlp` | Transport: `otlp`, `file`, or `null`. |
| `WP_CLI_TELEMETRY_ENDPOINT` | _(empty)_ | OTLP endpoint URL or local file path (for `file`). |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | _(empty)_ | Standard OTel base endpoint (appends `/v1/traces` or `/v1/logs`). |
| `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT` | _(empty)_ | Signal-specific OTLP traces URL (used verbatim). |
| `OTEL_EXPORTER_OTLP_LOGS_ENDPOINT` | _(empty)_ | Signal-specific OTLP logs URL (used verbatim). |
| `OTEL_EXPORTER_OTLP_HEADERS` | _(empty)_ | Comma-separated W3C Baggage OTLP headers (`key1=val1,key2=val2`). |
| `OTEL_EXPORTER_OTLP_TRACES_HEADERS` | _(empty)_ | Signal-specific OTLP trace headers. |
| `OTEL_EXPORTER_OTLP_LOGS_HEADERS` | _(empty)_ | Signal-specific OTLP log headers. |
| `OTEL_EXPORTER_OTLP_TIMEOUT` | _(empty)_ | Standard OTel request timeout in milliseconds. |
| `WP_CLI_TELEMETRY_OTLP_SIGNAL` | `traces` | OTLP signal type: `traces` (`/v1/traces`) or `logs` (`/v1/logs`). |
| `WP_CLI_TELEMETRY_OTLP_HEADERS` | _(empty)_ | Additional OTLP headers (overrides `OTEL_EXPORTER_OTLP_*_HEADERS`). |
| `WP_CLI_TELEMETRY_API_KEY` | _(empty)_ | Optional Bearer token fallback when no `Authorization` header is set. |
| `WP_CLI_TELEMETRY_MODE` | `async` | `async` (detached background worker) or `sync` (send inline on shutdown). |
| `WP_CLI_TELEMETRY_INCLUDE_CUSTOM_COMMANDS` | `0` | Set to `1` to include non-official command names instead of anonymizing them to `custom`. |
| `WP_CLI_TELEMETRY_LOCAL_HISTORY` | `1` | Enable local rolling history for `wp telemetry stats` and `wp telemetry log`. |
| `WP_CLI_TELEMETRY_HISTORY_DRIVER` | `auto` | Local history backend: `auto` (SQLite with JSONL fallback), `sqlite`, or `jsonl`. |
| `WP_CLI_TELEMETRY_HISTORY_RETENTION_DAYS` | `90` | Days to retain local history events (`1`–`3650`). |
| `WP_CLI_TELEMETRY_HISTORY_MAX_EVENTS` | `10000` | Maximum events retained in local history (`10`–`100000`). |
| `WP_CLI_TELEMETRY_TIMEOUT` | `2.0` | HTTP request timeout in seconds (`0.5`–`10.0`). |
| `WP_CLI_TELEMETRY_FLUSH_INTERVAL` | `10` | Minimum seconds between automatic background flushes (`0`–`3600`). |
| `WP_CLI_TELEMETRY_MAX_QUEUE_SIZE` | `500` | Maximum unsent events retained in `~/.wp-cli/telemetry/queue.jsonl`. |
| `WP_CLI_TELEMETRY_DIR` | `~/.wp-cli/telemetry` | Directory for local state (`config.json`, `queue.jsonl`, `history.sqlite`). |

## CLI Commands

```bash
# View active status, transport, history driver, client ID, and queue size
wp telemetry status [--format=table|json|yaml]

# View personal local usage stats (top commands, flags, latency p50/p95, peak memory, origins)
wp telemetry stats [--days=30] [--top=10] [--format=table|json|yaml]

# Audit recent anonymized events recorded locally (and whether each was sent upstream)
wp telemetry log [--limit=20] [--command=plugin] [--format=table|json|yaml]

# Preview an anonymized event payload without sending anything
wp telemetry preview [--command="core update"] [--wire] [--format=json|yaml]

# Send a single synchronous test event to verify OTLP connectivity
wp telemetry test [--verbose]

# Flush any queued events immediately
wp telemetry flush

# Pause or resume local telemetry collection
wp telemetry disable [--clear-queue]
wp telemetry enable

# Rotate your random anonymous client ID
wp telemetry reset-id

# Clear pending queued events and/or local history
wp telemetry clear [--history] [--all]
```

## Subcommand Origin Detection & Metrics

Rather than relying only on a static root-command list, [`CommandInspector`](src/CommandInspector.php) inspects each resolved subcommand's declaring file (using WP-CLI's `CompositeCommand::is_bundled()` / `get_source_file()` when available, with a reflection fallback on WP-CLI 2.5–3.0.x) to distinguish:

- **`bundled`** — WP-CLI core framework commands and commands shipped in `wp-cli/wp-cli-bundle` / the active WP-CLI Phar
- **`official_package`** — Official `wp-cli/*` packages installed separately (e.g., `wp-cli/doctor-command`, `wp-cli/profile-command`)
- **`custom`** — Third-party plugins, themes, mu-plugins, and custom packages (anonymized to `custom` by default, even when registered under core namespaces)

Captured anonymized signals include command duration, peak memory (`peak_memory_mb`), failure categories (`unknown_command`, `invalid_args`, `php_fatal`, `command_error`), deprecated command & deprecated flag usage, command alias / autocorrect / stdin / `--prompt` usage, core `wp help <topic>` lookups, installed official package inventory, and coarse WordPress scale buckets (`active_plugins_bucket`, `site_count_bucket`).

## Architecture & Performance

1. **Zero command latency (`async` mode):** On PHP shutdown, the package appends a single anonymized JSON line to `~/.wp-cli/telemetry/queue.jsonl` (using `flock` and `0600` permissions) and spawns a lightweight detached background PHP worker (`bin/flush.php`) that drains and batches the queue without loading WordPress or WP-CLI.
2. **Local rolling history (SQLite + JSONL fallback):** Stores anonymized history locally in `~/.wp-cli/telemetry/history.sqlite` (WAL mode, `0600` permissions) when `pdo_sqlite` is available, automatically falling back to `history.jsonl` otherwise.
3. **Never breaks WP-CLI:** All collection, file I/O, and HTTP delivery errors are safely isolated and never print to stdout/stderr (preserving piped JSON/CSV output like `wp post list --format=json | jq`).
4. **No secrets in process lists:** Background workers read transport configuration from a `0600` file rather than CLI arguments so API keys and OTLP headers never appear in `ps`.

## Privacy

See [PRIVACY.md](PRIVACY.md) for the exact specification of what is and is never collected.

## Custom Transports

You can register a custom `WP_CLI\Telemetry\Transport\TransportInterface` programmatically (e.g. via a WP-CLI `--require` file):

```php
use WP_CLI\Telemetry\Telemetry;

Telemetry::instance()->set_custom_transport( new MyCustomTransport() );
```

## Development & Testing

This package mirrors the official WP-CLI package testing and CI setup (`wp-cli/wp-cli-tests`):

```bash
composer install
composer lint
composer lint-gherkin
composer phpcs
composer phpstan
composer phpunit
composer prepare-tests && composer behat
```

## License

MIT — see [LICENSE](LICENSE).
