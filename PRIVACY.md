# Privacy & Data Collection Policy

`swissspidy/wp-cli-telemetry` is designed from the ground up to be **opt-in**, **transparent**, and **privacy-first**.

## Opt-in & Opt-out Controls

- **Opt-in by installation (or explicit `require_opt_in`):** Telemetry only runs if you install this package (e.g. via `wp package install`). When pre-installed by a hosting provider with `require_opt_in: true` (`WP_CLI_TELEMETRY_REQUIRE_OPT_IN=1`), nothing is collected or sent until you explicitly run `wp telemetry enable` (or set `WP_CLI_TELEMETRY_ENABLED=1`). Uninstalling the package completely removes all telemetry code.
- **Local-only mode:** Until an OTLP endpoint is configured—or whenever you run `wp telemetry enable --local-only` or set `WP_CLI_TELEMETRY_TRANSPORT=null`—no network requests are sent; events are recorded only in your local rolling history store (`~/.wp-cli/telemetry/history.sqlite` or `history.jsonl`, mode `0600`) so you can inspect `wp telemetry stats` and `wp telemetry log` (with the exception of `WP_CLI_TELEMETRY_TRANSPORT=file`, which also appends JSON Lines to `<storage_dir>/events.jsonl` or the configured `WP_CLI_TELEMETRY_ENDPOINT` file path while still sending no network requests). Note that setting `WP_CLI_TELEMETRY_TRANSPORT=otlp` (with an endpoint) in the environment takes precedence over a saved `--local-only` preference (`wp telemetry enable --local-only` refuses to save opt-in while a conflicting `WP_CLI_TELEMETRY_TRANSPORT` env var is set); setting `WP_CLI_TELEMETRY_TRANSPORT=null` forces the `null` transport and preserves the no-network guarantee.
- **Standard environment opt-outs:** Setting `DO_NOT_TRACK=1` (per [donottrack.sh](https://donottrack.sh/)) or `WP_CLI_TELEMETRY_DISABLED=1` immediately disables upstream export, local recording, and manual `wp telemetry flush` / `wp telemetry test` sends.
- **Per-project or global opt-out:** Set `telemetry: { enabled: false }` in `wp-cli.yml` or `~/.wp-cli/config.yml`, or run `wp telemetry disable`.
- **Full transparency:** Run `wp telemetry preview --wire` to inspect the exact wire payload before sending anything, or `wp telemetry log` to audit recent anonymized events stored locally. When `transport` is `null` (local-only mode), run `WP_CLI_TELEMETRY_TRANSPORT=otlp wp telemetry preview --wire` to inspect the exact OTLP/HTTP JSON payload (including any configured `OTEL_RESOURCE_ATTRIBUTES`) without sending any event.
- **Anonymous identifier rotation:** Run `wp telemetry reset-id` to generate a new random UUIDv4 client ID at any time.

## What Is Collected

Every event uses schema version `1` and contains only the following technical, non-identifying fields (plus optional operator-configured OpenTelemetry resource attributes from `WP_CLI_TELEMETRY_RESOURCE_ATTRIBUTES`, which takes precedence over `OTEL_RESOURCE_ATTRIBUTES` and `telemetry.resource_attributes`; these are filtered by key name to drop sensitive keys like `token`, `secret`, `key`, `password`, or `email`, stripped of control characters, capped in UTF-8 byte length/count, and prevented from overwriting built-in SDK attributes—attribute values themselves are not scanned for personal data, so operators should review inherited attributes before exporting):

### Event Envelope
- `event_id`: Random UUIDv4 unique to the event.
- `client_id`: Random UUIDv4 stored locally in `~/.wp-cli/telemetry/config.json` (mode `0600`). Not derived from hostnames, usernames, MAC addresses, or site URLs.
- `event_name`: `command_executed`, `remote_command_executed`, or `telemetry_test`.
- `timestamp`: UTC ISO 8601 timestamp.

### Command Metadata (`command`)
- `name` / `root` / `origin` / `package`:
  - `origin` classifies the resolved subcommand at the file/package level as `bundled` (WP-CLI core & `wp-cli-bundle`), `official_package` (separately installed `wp-cli/*` packages such as `wp-cli/doctor-command`), or `custom` (plugins, themes, third-party packages).
  - `package` records the official `wp-cli/*` Composer package name when applicable (`null` for custom commands).
  - Third-party/custom commands are replaced with `custom` by default unless `include_custom_commands` is explicitly enabled.
- `positional_arg_count`: Number of positional arguments passed (**values are never collected**).
- `flags`: Sorted list of command flag **names only** (values are never collected). For commands with a declared synopsis, unknown flags are dropped so mistyped secrets are never sent.
- `global_flags`: Sorted list of allowlisted WP-CLI global flag **names** passed at runtime (e.g. `path`, `skip-plugins`).
- `output_format`: Value of `--format` **only** if it matches a fixed WP-CLI constant (`table`, `json`, `csv`, `yaml`, `ids`, `count`, `list`, `summary`).
- `duration_ms`: Command execution time in milliseconds.
- `peak_memory_mb`: Peak PHP memory usage in megabytes (`memory_get_peak_usage(true)`).
- `outcome` / `failure_category`: `success` or `error`, plus a coarse failure enum (`none`, `unknown_command`, `invalid_args`, `wp_not_found`, `php_fatal`, `command_error`)—never raw error text.
- `is_deprecated` / `deprecated_flags`: Whether the command or any used flags are marked `@deprecated`.
- `used_alias` / `autocorrect_used`: Whether a command alias (e.g. `wp post rm`) or WP-CLI typo autocorrection was triggered.
- `has_stdin` / `is_prompted`: Whether stdin piping or `--prompt` was used.
- `help_topic`: For `wp help <cmd>`, the canonical command name **only** when `<cmd>` is a bundled/official WP-CLI command (`custom` for third-party commands).
- `remote_scheme`: Remote transport scheme (`ssh`, `docker`, `docker-compose`, `vagrant`) when using `--ssh` (hostnames, users, and paths are never collected).

### Environment Metadata (`environment`)
- `wp_cli_version`: Sanitized `major.minor.patch` WP-CLI version.
- `wp_cli_install_type`: `phar`, `composer`, `source`, or `unknown`.
- `telemetry_version`: Version of this package.
- `php_version` / `php_minor_version`: Sanitized numeric PHP version (distro build strings stripped).
- `php_sapi`: PHP SAPI name (e.g. `cli`).
- `php_memory_limit`: Normalized memory limit token (e.g. `512M`, `-1`).
- `os` / `os_arch`: `PHP_OS_FAMILY` (`Linux`, `Darwin`, `Windows`) and CPU architecture (`x86_64`, `arm64`).
- `shell`: Shell executable basename only (e.g. `bash`, `zsh`, `fish`).
- `is_interactive`: Whether stdout is attached to an interactive TTY.
- `is_ci` / `ci_provider`: CI detection (`github_actions`, `gitlab_ci`, `circleci`, `generic`, `none`, etc.).
- `is_container` / `dev_environment`: Container and local dev tool detection (`ddev`, `lando`, `wp-env`, `docker`, `wsl`, `codespaces`, `kubernetes`, `none`).
- `installed_packages_count` / `official_packages`: Total count of installed WP-CLI packages plus names of official `wp-cli/*` packages only (third-party package names are never collected).

### WP-CLI Configuration (`config`)
Only booleans and counts are collected:
- `has_global_config`, `has_project_config`, `has_system_config`
- `has_aliases`, `alias_count`, `is_alias_used`
- `skip_plugins`, `skip_themes`, `skip_packages`, `color`, `quiet`, `debug`, `allow_root`
- `context` (allowlisted enum: `auto`, `cli`, `admin`, `frontend`, `custom`)
- `require_count`, `disabled_commands_count`

### WordPress Runtime (`wordpress`)
Only populated when a command actually loads WordPress (this package never triggers WordPress loading):
- `loaded` (boolean)
- `version` (sanitized numeric WordPress version)
- `is_multisite`, `is_subdomain_install`
- `db_type` (`mysql`, `mariadb`, `sqlite`, `unknown`)
- `locale` (e.g. `en_US`, `de_DE`)
- `active_plugins_bucket`: Coarse range (`0`, `1-5`, `6-15`, `16-30`, `31-50`, `50+`)—never plugin names.
- `site_count_bucket`: Coarse multisite range (`1`, `2-10`, `11-100`, `100+`)—only when multisite.

## What Is NEVER Collected

The following data is never collected automatically by this package (note that operator-configured OpenTelemetry resource attribute values from `WP_CLI_TELEMETRY_RESOURCE_ATTRIBUTES`, `OTEL_RESOURCE_ATTRIBUTES`, or `telemetry.resource_attributes` are filtered by key name only and are not scanned for these values—operators should review configured resource attributes before exporting):

- Positional argument values (usernames, emails, URLs, post content, SQL queries, plugin/theme names, option values)
- Flag or option values (passwords, API keys, tokens, file paths, domains)
- File paths, working directories, or `$HOME` paths
- Hostnames, SSH connection strings, alias names, or site URLs
- Custom/third-party command names (unless explicitly opted in via `include_custom_commands`)
- Third-party WP-CLI package names
- `wp telemetry` commands or shell tab-completion invocations (`wp cli completions`)
- Error messages or stack traces
