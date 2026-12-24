This package uses a single standard remote wire protocol—**OpenTelemetry OTLP/HTTP JSON** (`POST /v1/traces`)—keeping the package lean and vendor-neutral. You can point it at an OpenTelemetry Collector, Grafana Cloud (Tempo), Axiom, Honeycomb, SigNoz, ClickHouse, or a lightweight reverse-proxy Worker, and swap backends anytime without updating the package.

### OpenTelemetry (OTLP/HTTP JSON) Export

Configure via standard `OTEL_*` environment variables, `WP_CLI_TELEMETRY_*` environment variables, `wp-cli.yml` / `~/.wp-cli/config.yml`, or `wp telemetry enable`:

```bash
# Standard OpenTelemetry environment variables:
export OTEL_EXPORTER_OTLP_ENDPOINT="https://otlp.example.com"
export OTEL_EXPORTER_OTLP_HEADERS="Authorization=Bearer%20your-token"
export OTEL_RESOURCE_ATTRIBUTES="deployment.environment=production,cloud.provider=acme-host"
```

Or via `~/.wp-cli/config.yml` or project `wp-cli.yml`:

```yaml
telemetry:
  transport: otlp
  endpoint: https://otlp.example.com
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

> **Tip for public community telemetry:** Do not embed a raw backend ingest token in a publicly distributed package. Point `endpoint` at an OpenTelemetry Collector or a lightweight reverse-proxy Worker that rate-limits traffic and injects your backend's `Authorization` header server-side. Sending credentials (URL credentials or auth headers) over unencrypted `http://`—or any custom OTLP headers to a non-loopback `http://` endpoint—is rejected; use `https://` or a credential-free loopback collector (`http://127.0.0.1:4318`).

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
| `OTEL_EXPORTER_OTLP_ENDPOINT` | _(empty)_ | Standard OTel base endpoint (appends `/v1/traces`). |
| `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT` | _(empty)_ | Signal-specific OTLP traces URL (used verbatim). |
| `OTEL_EXPORTER_OTLP_HEADERS` | _(empty)_ | Comma-separated W3C Baggage OTLP headers (`key1=val1,key2=val2`). |
| `OTEL_EXPORTER_OTLP_TRACES_HEADERS` | _(empty)_ | Signal-specific OTLP trace headers. |
| `OTEL_EXPORTER_OTLP_TIMEOUT` | _(empty)_ | Standard OTel request timeout in milliseconds. |
| `OTEL_RESOURCE_ATTRIBUTES` | _(empty)_ | Comma-separated W3C Baggage OTel resource attributes (e.g. `deployment.environment=production,cloud.provider=acme`). Filtering checks attribute keys (not whether values identify users) and prevents overwriting built-in SDK attributes—review inherited environment attributes for identifying values before exporting to a collector. |
| `WP_CLI_TELEMETRY_RESOURCE_ATTRIBUTES` | _(empty)_ | Additional OTel resource attributes (overrides `OTEL_RESOURCE_ATTRIBUTES` and YAML `resource_attributes`; same key-only filtering applies). |
| `WP_CLI_TELEMETRY_OTLP_HEADERS` | _(empty)_ | Additional OTLP headers (overrides `OTEL_EXPORTER_OTLP_*_HEADERS`). |
| `WP_CLI_TELEMETRY_MODE` | `async` | `async` (detached background worker) or `sync` (send inline on shutdown). |
| `WP_CLI_TELEMETRY_INCLUDE_CUSTOM_COMMANDS` | `0` | Set to `1` to include non-official command names instead of anonymizing them to `custom`. |
| `WP_CLI_TELEMETRY_LOCAL_HISTORY` | `1` | Enable local rolling history for `wp telemetry stats` and `wp telemetry log`. |
| `WP_CLI_TELEMETRY_TIMEOUT` | `2.0` | HTTP request timeout in seconds (`0.5`–`10.0`). |
| `WP_CLI_TELEMETRY_DIR` | `~/.wp-cli/telemetry` | Directory for local state (`config.json`, `queue.jsonl`, `history.jsonl`). |

### Custom Transports

You can register a custom `WP_CLI\Telemetry\Transport\TransportInterface` programmatically (e.g. via a WP-CLI `--require` file):

```php
use WP_CLI\Telemetry\Telemetry;

Telemetry::instance()->set_custom_transport( new MyCustomTransport() );
```

Programmatic transport overrides run directly in-process without placing events into the shared built-in queue, and still respect `DO_NOT_TRACK`, `wp telemetry disable`, `require_opt_in`, and explicit `transport: "null"` / `--local-only` settings.
