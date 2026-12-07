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
