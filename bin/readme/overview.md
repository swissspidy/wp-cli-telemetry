Opt-in anonymous usage telemetry and personal local usage stats for [WP-CLI](https://wp-cli.org/), built on [OpenTelemetry (OTLP/HTTP JSON)](https://opentelemetry.io/docs/specs/otlp/) with zero third-party runtime dependencies.

Installing this WP-CLI package lets users:

- Share strictly anonymized usage statistics via standard **OpenTelemetry (OTLP/HTTP JSON)** (`POST /v1/traces` or `POST /v1/logs`).
- Inspect personal local WP-CLI usage statistics (`wp telemetry stats`) and audit every anonymized event recorded locally (`wp telemetry log`), backed by **SQLite** with automatic **JSONL** fallback.

### Requirements

- PHP `>= 8.0`
- WP-CLI `^3.0`
- Zero third-party runtime dependencies (`ext-curl` recommended with PHP streams fallback; `ext-pdo_sqlite` recommended for local stats with JSONL fallback)
