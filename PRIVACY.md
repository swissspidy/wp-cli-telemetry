# Privacy & Data Collection Policy

`swissspidy/wp-cli-telemetry` is designed from the ground up to be **opt-in**, **transparent**, and **privacy-first**.

## Opt-in & Opt-out Controls

- **Opt-in by installation:** Telemetry only runs if you explicitly install this package (e.g. via `wp package install`). Uninstalling the package completely removes all telemetry code.
- **Standard environment opt-outs:** Setting `DO_NOT_TRACK=1` (per [donottrack.sh](https://donottrack.sh/)) or `WP_CLI_TELEMETRY_DISABLED=1` immediately disables collection.
- **Per-project or global opt-out:** Set `telemetry: { enabled: false }` in `wp-cli.yml` or `~/.wp-cli/config.yml`, or run `wp telemetry disable`.
- **Full transparency:** Run `wp telemetry preview` (or `wp telemetry preview --wire`) at any time to inspect the exact JSON payload before anything is sent.
- **Anonymous identifier rotation:** Run `wp telemetry reset-id` to generate a new random UUIDv4 client ID at any time.

## What Is Collected

Every event uses schema version `1` and contains only the following technical, non-identifying fields:

### Event Envelope
- `event_id`: Random UUIDv4 unique to the event.
- `client_id`: Random UUIDv4 stored locally in `~/.wp-cli/telemetry/config.json` (mode `0600`). Not derived from hostnames, usernames, MAC addresses, or site URLs.
- `event_name`: `command_executed`, `remote_command_executed`, or `telemetry_test`.
- `timestamp`: UTC ISO 8601 timestamp.

### Command Metadata (`command`)
- `name` / `root` / `type`: Canonical command path for bundled/official WP-CLI commands (e.g. `plugin install`, `core update`). Third-party/custom commands are replaced with `custom` by default unless `include_custom_commands` is explicitly enabled.
- `positional_arg_count`: Number of positional arguments passed (**values are never collected**).
- `flags`: Sorted list of command flag **names only** (values are never collected). For commands with a declared synopsis, unknown flags are dropped so mistyped secrets are never sent.
- `global_flags`: Sorted list of allowlisted WP-CLI global flag **names** passed at runtime (e.g. `path`, `skip-plugins`).
- `output_format`: Value of `--format` **only** if it matches a fixed WP-CLI constant (`table`, `json`, `csv`, `yaml`, `ids`, `count`, `list`, `summary`).
- `duration_ms`: Command execution time in milliseconds.
- `outcome`: `success` or `error`.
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

## What Is NEVER Collected

- Positional argument values (usernames, emails, URLs, post content, SQL queries, plugin/theme names, option values)
- Flag or option values (passwords, API keys, tokens, file paths, domains)
- File paths, working directories, or `$HOME` paths
- Hostnames, SSH connection strings, alias names, or site URLs
- Custom/third-party command names (unless you explicitly opt in via `include_custom_commands: true`)
- `wp telemetry` commands or shell tab-completion invocations (`wp cli completions`)
- Error messages or stack traces
