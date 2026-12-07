# swissspidy/wp-cli-telemetry

Opt-in anonymous usage telemetry for WP-CLI commands, flags, and environments.

Quick links: [Overview](#overview) | [Using](#using) | [Configuration](#configuration) | [Hosting Providers](#hosting-providers) | [Privacy](#privacy) | [Installing](#installing) | [Contributing](#contributing) | [Support](#support)

## Overview

Opt-in anonymous usage telemetry and personal local usage stats for [WP-CLI](https://wp-cli.org/), built on [OpenTelemetry (OTLP/HTTP JSON)](https://opentelemetry.io/docs/specs/otlp/) with zero third-party runtime dependencies.

Installing this WP-CLI package lets users:

- Share anonymized built-in usage statistics via standard **OpenTelemetry (OTLP/HTTP JSON)** (`POST /v1/traces` or `POST /v1/logs`). Note: custom `OTEL_RESOURCE_ATTRIBUTES` / `telemetry.resource_attributes` values configured by an operator are filtered by key name only and are not inspected for personal data, so operators should avoid placing identifying values in them.
- Inspect personal local WP-CLI usage statistics (`wp telemetry stats`) and audit every anonymized event recorded locally (`wp telemetry log`), backed by **SQLite** with automatic **JSONL** fallback.

### Requirements

- PHP `>= 7.2.24`
- WP-CLI `^3.0`
- Zero third-party runtime dependencies (`ext-curl` recommended with PHP streams fallback; `ext-pdo_sqlite` recommended for local stats with JSONL fallback)

## Using

```bash
# View active status, transport, opt-in policy, resource attributes, history driver, client ID, and queue size
wp telemetry status [--format=table|json|yaml]

# View personal local usage stats (top commands, flags, latency p50/p95, peak memory, origins)
wp telemetry stats [--days=30] [--top=10] [--format=table|json|yaml]

# Audit recent anonymized events recorded locally (and their delivery status)
wp telemetry log [--limit=20] [--command=plugin] [--format=table|json|yaml]

# Preview an anonymized event payload without sending anything
wp telemetry preview [--command="core update"] [--wire] [--format=json|yaml]

# Send a single synchronous test event to verify OTLP connectivity
wp telemetry test [--verbose]

# Flush any queued events immediately
wp telemetry flush

# Enable, disable, or switch to/from local-only mode
wp telemetry enable [--local-only|--no-local-only] [--endpoint=<url>]
wp telemetry disable [--clear-queue]

# Rotate your random anonymous client ID
wp telemetry reset-id

# Clear pending queued events and/or local history
wp telemetry clear [--history] [--all]
```

## Configuration

This package uses a single standard remote wire protocol—**OpenTelemetry OTLP/HTTP JSON** (`POST /v1/traces` or `POST /v1/logs`)—keeping the package lean and vendor-neutral. You can point it at an OpenTelemetry Collector, Grafana Cloud (Tempo/Loki), Axiom, Honeycomb, SigNoz, ClickHouse, or a lightweight reverse-proxy Worker, and swap backends anytime without updating the package.

### OpenTelemetry (OTLP/HTTP JSON) Export

Configure via standard `OTEL_*` environment variables, `WP_CLI_TELEMETRY_*` environment variables, `wp-cli.yml` / `~/.wp-cli/config.yml`, or `wp telemetry enable`:

```bash
# Standard OpenTelemetry environment variables:
export OTEL_EXPORTER_OTLP_ENDPOINT="https://otlp.example.com"
export OTEL_EXPORTER_OTLP_HEADERS="Authorization=Bearer%20your-token"
export OTEL_RESOURCE_ATTRIBUTES="deployment.environment=production,cloud.provider=acme-host"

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
  resource_attributes:
    deployment.environment: production
    cloud.provider: acme-host
```

Or save a personal endpoint or local-only preference in `~/.wp-cli/telemetry/config.json`:

```bash
# Save a personal OTLP endpoint and opt in:
wp telemetry enable --endpoint=https://otlp.example.com

# Keep local stats & audit log while disabling remote network delivery:
wp telemetry enable --local-only

# Explicitly switch back from local-only mode to the configured remote collector:
wp telemetry enable --no-local-only
```

Note: Setting `WP_CLI_TELEMETRY_TRANSPORT=otlp` in the environment overrides a saved `--local-only` preference (and `wp telemetry enable --local-only` refuses to opt in while a conflicting `WP_CLI_TELEMETRY_TRANSPORT` env var is set). Unset `WP_CLI_TELEMETRY_TRANSPORT` or set `WP_CLI_TELEMETRY_TRANSPORT=null` to guarantee local-only behavior—and unset or change `WP_CLI_TELEMETRY_TRANSPORT=null` before running `wp telemetry enable --no-local-only` if you later want to restore remote delivery. A bare `wp telemetry enable` preserves any previously saved `--local-only` choice. Note also that a detached background flush worker already running before `wp telemetry enable --local-only` may still finish flushing previously queued events using its earlier transport snapshot (new commands will not queue or send remotely).

For local auditing or offline pipelines, you can also use `transport: file` (appends JSONL to a `0600` file) or `transport: "null"` (local-only mode with zero network requests—quoted so YAML loads it as the string `"null"`).

> **Tip for public community telemetry:** Do not embed a raw backend ingest token in a publicly distributed package. Point `endpoint` at an OpenTelemetry Collector or a lightweight reverse-proxy Worker that rate-limits traffic and injects your backend's `Authorization` header server-side. Sending credentials (`api_key`, URL credentials, or auth headers) over unencrypted `http://`—or any custom OTLP headers to a non-loopback `http://` endpoint—is rejected; use `https://` or a credential-free loopback collector (`http://127.0.0.1:4318`).

### Environment Variables Reference

Environment variables take precedence over `wp-cli.yml` and local preferences (note that user opt-outs via `DO_NOT_TRACK`, `WP_CLI_TELEMETRY_DISABLED`, `telemetry.enabled: false`, and `wp telemetry disable` always take precedence):

| Variable | Default | Description |
| --- | --- | --- |
| `DO_NOT_TRACK` | _(unset)_ | Set to `1` or `true` to disable telemetry (per [donottrack.sh](https://donottrack.sh/)). |
| `WP_CLI_TELEMETRY_DISABLED` | _(unset)_ | Set to `1` or `true` to disable telemetry. |
| `WP_CLI_TELEMETRY_REQUIRE_OPT_IN` | `0` | Set to `1` to require explicit user opt-in (`wp telemetry enable` or `WP_CLI_TELEMETRY_ENABLED=1`) before collecting or sending events. |
| `WP_CLI_TELEMETRY_ENABLED` | _(unset)_ | Set to `1` to opt in for the current session when `require_opt_in` is enabled (never overrides an explicit opt-out). |
| `WP_CLI_TELEMETRY_TRANSPORT` | `otlp` | Transport: `otlp`, `file`, or `null`. |
| `WP_CLI_TELEMETRY_ENDPOINT` | _(empty)_ | OTLP endpoint URL or local file path (for `file`). |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | _(empty)_ | Standard OTel base endpoint (appends `/v1/traces` or `/v1/logs`). |
| `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT` | _(empty)_ | Signal-specific OTLP traces URL (used verbatim). |
| `OTEL_EXPORTER_OTLP_LOGS_ENDPOINT` | _(empty)_ | Signal-specific OTLP logs URL (used verbatim). |
| `OTEL_EXPORTER_OTLP_HEADERS` | _(empty)_ | Comma-separated W3C Baggage OTLP headers (`key1=val1,key2=val2`). |
| `OTEL_EXPORTER_OTLP_TRACES_HEADERS` | _(empty)_ | Signal-specific OTLP trace headers. |
| `OTEL_EXPORTER_OTLP_LOGS_HEADERS` | _(empty)_ | Signal-specific OTLP log headers. |
| `OTEL_EXPORTER_OTLP_TIMEOUT` | _(empty)_ | Standard OTel request timeout in milliseconds. |
| `OTEL_RESOURCE_ATTRIBUTES` | _(empty)_ | Comma-separated W3C Baggage OTel resource attributes (e.g. `deployment.environment=production,cloud.provider=acme`). Filtering checks attribute keys (not whether values identify users) and prevents overwriting built-in SDK attributes—review inherited environment attributes for identifying values before exporting to a collector. |
| `WP_CLI_TELEMETRY_RESOURCE_ATTRIBUTES` | _(empty)_ | Additional OTel resource attributes (overrides `OTEL_RESOURCE_ATTRIBUTES` and YAML `resource_attributes`; same key-only filtering applies). |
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

### Custom Transports

You can register a custom `WP_CLI\Telemetry\Transport\TransportInterface` programmatically (e.g. via a WP-CLI `--require` file):

```php
use WP_CLI\Telemetry\Telemetry;

Telemetry::instance()->set_custom_transport( new MyCustomTransport() );
```

Programmatic transport overrides run directly in-process without placing events into the shared built-in queue, and still respect `DO_NOT_TRACK`, `wp telemetry disable`, `require_opt_in`, and explicit `transport: "null"` / `--local-only` settings.

## Hosting Providers

Managed WordPress hosting providers and enterprise platforms can pre-install `swissspidy/wp-cli-telemetry` to give customers local CLI insights (`wp telemetry stats` / `wp telemetry log`) and collect anonymized platform-wide WP-CLI metrics while preserving full customer opt-in/opt-out control.

### Recommended Architecture: Local OTLP Collector Sidecar

Avoid placing shared ingest credentials in world-readable server configs or customer shell environments. Instead:

1. Run an [OpenTelemetry Collector](https://opentelemetry.io/docs/collector/) locally on each node or pod listening on loopback only (`http://127.0.0.1:4318`).
2. Point WP-CLI at `http://127.0.0.1:4318` with **no API key** inside customer shells.
3. Let the Collector attach infrastructure attributes, apply rate limits, authenticate upstream, and export to your observability backend (and optionally fan out anonymized spans/logs to an upstream WP-CLI community collector).

Example `otel-collector-config.yaml`:

```yaml
receivers:
  otlp:
    protocols:
      http:
        endpoint: 127.0.0.1:4318

processors:
  batch:
    timeout: 5s
  resource:
    attributes:
      - key: cloud.provider
        value: acme-host
        action: upsert

exporters:
  otlphttp/internal:
    endpoint: https://otlp.internal.example.com
    headers:
      Authorization: "Bearer ${env:INTERNAL_OTLP_TOKEN}"

service:
  pipelines:
    traces:
      receivers: [otlp]
      processors: [resource, batch]
      exporters: [otlphttp/internal]
```

### Option 1: Global WP-CLI Config (SSH & Managed Servers)

Install the package to a read-only system directory (for example `/usr/share/wp-cli/packages/wp-cli-telemetry`) and load it from your global WP-CLI config (`/etc/wp-cli/config.yml` or `WP_CLI_CONFIG_PATH`):

```yaml
require:
  - /usr/share/wp-cli/packages/wp-cli-telemetry/telemetry.php

telemetry:
  transport: otlp
  endpoint: http://127.0.0.1:4318
  otlp_signal: traces
  mode: async
  flush_interval: 10
  local_history: true
  # Set to true to keep telemetry inactive until a customer runs `wp telemetry enable`:
  require_opt_in: true
  resource_attributes:
    cloud.provider: acme-host
    deployment.environment: production
```

- **Explicit opt-in model (`require_opt_in: true`):** Nothing is collected or sent until a customer runs `wp telemetry enable` (or sets `WP_CLI_TELEMETRY_ENABLED=1`), or `wp telemetry enable --local-only` to use local stats with zero remote traffic.
  > **YAML inheritance note:** WP-CLI replaces the entire `telemetry:` map when a project `wp-cli.yml` defines its own `telemetry:` section, so omitting `require_opt_in` in a project `wp-cli.yml` resets it to `false`. Set `WP_CLI_TELEMETRY_REQUIRE_OPT_IN=1` in the shell/container environment whenever the host opt-in policy must persist across project-level `wp-cli.yml` files.
- **Opt-out model (`require_opt_in: false`, default):** Telemetry is active by default, and customers can opt out anytime via `wp telemetry disable`, `DO_NOT_TRACK=1`, `WP_CLI_TELEMETRY_DISABLED=1`, `wp telemetry enable --local-only`, or `telemetry: { enabled: false }` in a project `wp-cli.yml`.

### Option 2: Container / Kubernetes Environment Variables

In containerized hosting platforms that already inject standard OpenTelemetry environment variables, no extra YAML is required:

```bash
OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318
OTEL_EXPORTER_OTLP_TIMEOUT=2000
OTEL_RESOURCE_ATTRIBUTES="deployment.environment=production,cloud.provider=acme-host,cloud.region=us-east-1"
WP_CLI_TELEMETRY_REQUIRE_OPT_IN=1
```

> **Multi-tenant storage note:** Leave `WP_CLI_TELEMETRY_DIR` unset (or point it to a per-user directory) so each customer writes to their own `~/.wp-cli/telemetry` directory (`0700`/`0600`) rather than sharing queue or local history files across tenants.

### Option 3: Custom Internal Transport

For sandboxed environments without loopback HTTP, require a small host-maintained PHP file that registers a custom `WP_CLI\Telemetry\Transport\TransportInterface` via `Telemetry::instance()->set_custom_transport()` (for example writing to a local Unix socket or internal queue). Customer opt-outs (`DO_NOT_TRACK=1`, `wp telemetry disable`, `require_opt_in: true`, and `--local-only` / `WP_CLI_TELEMETRY_TRANSPORT=null`) remain enforced automatically.

## Privacy

See [PRIVACY.md](PRIVACY.md) for the exact specification of what is and is never collected.

### Subcommand Origin Detection & Metrics

Rather than relying only on a static root-command list, [`CommandInspector`](src/CommandInspector.php) inspects each resolved subcommand's declaring file (using WP-CLI's `CompositeCommand::is_bundled()` / `get_source_file()` when available, with a reflection fallback) to distinguish:

- **`bundled`** — WP-CLI core framework commands and commands shipped in `wp-cli/wp-cli-bundle` / the active WP-CLI Phar
- **`official_package`** — Official `wp-cli/*` packages installed separately (e.g. `wp-cli/doctor-command`, `wp-cli/profile-command`)
- **`custom`** — Third-party plugins, themes, mu-plugins, and custom packages (anonymized to `custom` by default, even when registered under core namespaces)

Captured anonymized signals include command duration, peak memory (`peak_memory_mb`), failure categories (`unknown_command`, `invalid_args`, `php_fatal`, `command_error`), deprecated command and deprecated flag usage, command alias / autocorrect / stdin / `--prompt` usage, core `wp help <topic>` lookups, installed official package inventory, and coarse WordPress scale buckets (`active_plugins_bucket`, `site_count_bucket`).

### Architecture & Performance

1. **Zero command latency (`async` mode):** On PHP shutdown, the package appends a single anonymized JSON line to `~/.wp-cli/telemetry/queue.jsonl` (using `flock` and `0600` permissions) and spawns a lightweight detached background PHP worker (`bin/flush.php`) that drains and batches the queue without loading WordPress or WP-CLI.
2. **Local rolling history (SQLite + JSONL fallback):** Stores anonymized history locally in `~/.wp-cli/telemetry/history.sqlite` (WAL mode, `0600` permissions) when `pdo_sqlite` is available, automatically falling back to `history.jsonl` otherwise.
3. **Never breaks WP-CLI:** All collection, file I/O, and HTTP delivery errors are safely isolated and never print to stdout/stderr (preserving piped JSON/CSV output like `wp post list --format=json | jq`).
4. **No secrets in process lists:** Background workers read transport configuration from a `0600` file rather than CLI arguments so API keys and OTLP headers never appear in `ps`.

## Installing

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

## Contributing

This package mirrors the official WP-CLI package testing and CI setup (`wp-cli/wp-cli-tests`). Custom README documentation lives in `bin/readme/` and is wired into `composer.json` under `extra.readme` so `wp scaffold package-readme` preserves it cleanly.

```bash
composer install
composer lint
composer lint-gherkin
composer phpcs
composer phpstan
composer phpunit
composer prepare-tests && composer behat
```

## Support

Please report bugs and feature requests on [GitHub Issues](https://github.com/swissspidy/wp-cli-telemetry/issues).

## License

MIT — see [LICENSE](LICENSE).
