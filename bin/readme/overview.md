Opt-in anonymous usage telemetry and personal local usage stats for [WP-CLI](https://wp-cli.org/), built on [OpenTelemetry (OTLP/HTTP JSON)](https://opentelemetry.io/docs/specs/otlp/) with zero third-party runtime dependencies.

Installing this WP-CLI package lets users:

- Share anonymized built-in usage statistics via standard **OpenTelemetry (OTLP/HTTP JSON)** (`POST /v1/traces` or `POST /v1/logs`). Note: custom `OTEL_RESOURCE_ATTRIBUTES` / `telemetry.resource_attributes` values configured by an operator are filtered by key name only and are not inspected for personal data, so operators should avoid placing identifying values in them.
- Inspect personal local WP-CLI usage statistics (`wp telemetry stats`) and audit every anonymized event recorded locally (`wp telemetry log`), backed by **SQLite** with automatic **JSONL** fallback.

### Requirements

- PHP `>= 7.2.24`
- WP-CLI `^3.0`
- Zero third-party runtime dependencies (`ext-curl` recommended with PHP streams fallback; `ext-pdo_sqlite` recommended for local stats with JSONL fallback)
