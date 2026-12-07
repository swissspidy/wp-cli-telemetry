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
