<?php
/**
 * Anonymized telemetry event collector.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

/**
 * Collects strictly anonymized command, environment, WP-CLI config, and WordPress metadata.
 *
 * @phpstan-import-type CommandPayload from Event
 * @phpstan-import-type EnvironmentPayload from Event
 * @phpstan-import-type ConfigPayload from Event
 * @phpstan-import-type WordPressPayload from Event
 */
final class EventCollector {

	/**
	 * Build a complete anonymized Event.
	 *
	 * @param string                     $client_id               Anonymous persistent client UUIDv4.
	 * @param string                     $event_name              Event type identifier.
	 * @param string                     $command_path            Canonical command path (e.g. "plugin install").
	 * @param int                        $positional_arg_count    Number of positional arguments (values discarded).
	 * @param array<string, mixed>       $assoc_args              Associative arguments (only sanitized keys kept).
	 * @param array<int, string>|null    $allowed_synopsis_keys   Allowed flag names from synopsis, or null when generic.
	 * @param int                        $duration_ms             Execution duration in milliseconds.
	 * @param string                     $outcome                 Execution outcome ("success" or "error").
	 * @param bool                       $include_custom_commands Whether to retain custom command names.
	 * @param string|null                $remote_scheme           Remote SSH/Docker scheme if applicable.
	 * @param array<string, mixed>|null  $runner_snapshot         Optional WP-CLI runner metadata override.
	 * @param array<string, mixed>|null  $wp_snapshot             Optional WordPress runtime metadata override.
	 * @param array<string, string>|null $env                     Optional environment variables override.
	 * @param array<string, mixed>       $command_meta            Optional extra command metadata (origin, package, peak_memory_mb, failure_category, is_deprecated, deprecated_flags, used_alias, autocorrect_used, has_stdin, is_prompted, help_topic).
	 * @return Event
	 */
	public function collect(
		string $client_id,
		string $event_name,
		string $command_path,
		int $positional_arg_count,
		array $assoc_args,
		?array $allowed_synopsis_keys,
		int $duration_ms,
		string $outcome,
		bool $include_custom_commands = false,
		?string $remote_scheme = null,
		?array $runner_snapshot = null,
		?array $wp_snapshot = null,
		?array $env = null,
		array $command_meta = []
	): Event {
		$runner_data = $runner_snapshot ?? $this->capture_runner_snapshot();
		$raw_origin  = isset( $command_meta['origin'] ) && is_string( $command_meta['origin'] )
			? $command_meta['origin']
			: null;

		$sanitized   = PrivacySanitizer::sanitize_command( $command_path, $raw_origin, $include_custom_commands );
		$is_official = CommandInspector::is_official_origin( $sanitized['origin'] );

		$raw_package = isset( $command_meta['package'] ) && is_string( $command_meta['package'] )
			? $command_meta['package']
			: null;
		$package     = $is_official ? PrivacySanitizer::sanitize_official_package_name( $raw_package ) : null;

		$runtime_config = isset( $runner_data['runtime_config'] ) && is_array( $runner_data['runtime_config'] )
			? $runner_data['runtime_config']
			: [];
		/** @var array<string, mixed> $runtime_config */

		$safe_outcome = in_array( $outcome, [ 'success', 'error' ], true ) ? $outcome : 'error';

		$raw_failure      = isset( $command_meta['failure_category'] ) && is_string( $command_meta['failure_category'] )
			? $command_meta['failure_category']
			: ( 'success' === $safe_outcome ? 'none' : 'command_error' );
		$failure_category = 'success' === $safe_outcome
			? 'none'
			: PrivacySanitizer::sanitize_failure_category( $raw_failure );

		$peak_memory_mb = isset( $command_meta['peak_memory_mb'] ) && is_numeric( $command_meta['peak_memory_mb'] )
			? max( 0.0, round( (float) $command_meta['peak_memory_mb'], 1 ) )
			: round( memory_get_peak_usage( true ) / 1048576, 1 );

		$deprecated_flags = [];
		if ( ( $is_official || $include_custom_commands ) && isset( $command_meta['deprecated_flags'] ) && is_array( $command_meta['deprecated_flags'] ) ) {
			foreach ( $command_meta['deprecated_flags'] as $flag ) {
				if ( is_string( $flag ) && '' !== trim( $flag ) && 1 === preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,49}$/', $flag ) ) {
					$deprecated_flags[] = $flag;
				}
			}
			$deprecated_flags = array_values( array_unique( $deprecated_flags ) );
			sort( $deprecated_flags );
		}

		$help_topic = null;
		if ( isset( $command_meta['help_topic'] ) && is_string( $command_meta['help_topic'] ) && '' !== trim( $command_meta['help_topic'] ) ) {
			$help_topic = trim( $command_meta['help_topic'] );
		}

		$is_prompted = isset( $command_meta['is_prompted'] )
			? (bool) $command_meta['is_prompted']
			: ! empty( $runtime_config['prompt'] );

		$command_payload = [
			'name'                 => $sanitized['name'],
			'root'                 => $sanitized['root'],
			'origin'               => $sanitized['origin'],
			'package'              => $package,
			'positional_arg_count' => max( 0, $positional_arg_count ),
			'flags'                => PrivacySanitizer::sanitize_flag_names(
				$assoc_args,
				$allowed_synopsis_keys,
				$is_official || $include_custom_commands
			),
			'global_flags'         => PrivacySanitizer::sanitize_global_flags( $runtime_config ),
			'output_format'        => PrivacySanitizer::sanitize_output_format( $assoc_args ),
			'duration_ms'          => max( 0, $duration_ms ),
			'peak_memory_mb'       => $peak_memory_mb,
			'outcome'              => $safe_outcome,
			'failure_category'     => $failure_category,
			'is_deprecated'        => ! empty( $command_meta['is_deprecated'] ),
			'deprecated_flags'     => $deprecated_flags,
			'used_alias'           => ! empty( $command_meta['used_alias'] ),
			'autocorrect_used'     => ! empty( $command_meta['autocorrect_used'] ),
			'has_stdin'            => ! empty( $command_meta['has_stdin'] ),
			'is_prompted'          => $is_prompted,
			'help_topic'           => $help_topic,
			'remote_scheme'        => $remote_scheme,
		];

		$packages_dir        = isset( $runner_data['packages_dir'] ) && is_string( $runner_data['packages_dir'] )
			? $runner_data['packages_dir']
			: null;
		$environment_payload = $this->collect_environment( $env, $packages_dir );
		$config_payload      = $this->collect_config( $runner_data );
		$wordpress_payload   = $this->collect_wordpress( $wp_snapshot );

		return new Event(
			Event::generate_uuid_v4(),
			$client_id,
			$event_name,
			Event::current_timestamp(),
			$command_payload,
			$environment_payload,
			$config_payload,
			$wordpress_payload
		);
	}

	/**
	 * Collect anonymized PHP, OS, shell, CI, container, and installed-packages metadata.
	 *
	 * @param array<string, string>|null $env          Optional environment map override for testing.
	 * @param string|null                $packages_dir Optional WP-CLI packages directory path.
	 * @return EnvironmentPayload
	 */
	public function collect_environment( ?array $env = null, ?string $packages_dir = null ): array {
		$get_env = static function ( string $name ) use ( $env ) {
			if ( null !== $env ) {
				return array_key_exists( $name, $env ) ? $env[ $name ] : false;
			}

			return getenv( $name );
		};

		$wp_cli_version = defined( 'WP_CLI_VERSION' ) && is_string( WP_CLI_VERSION )
			? PrivacySanitizer::sanitize_version( WP_CLI_VERSION )
			: 'unknown';

		$shell_raw = $get_env( 'SHELL' );
		if ( false === $shell_raw || '' === $shell_raw ) {
			$shell_raw = $get_env( 'ComSpec' );
		}

		$ci_provider  = $this->detect_ci_provider( $get_env );
		$is_ci        = 'none' !== $ci_provider;
		$dev_env      = $this->detect_dev_environment( $get_env );
		$is_container = $this->detect_container( $get_env, $dev_env );
		$pkg_stats    = $this->collect_installed_packages( $packages_dir );

		return [
			'wp_cli_version'           => $wp_cli_version,
			'wp_cli_install_type'      => $this->detect_install_type(),
			'telemetry_version'        => Telemetry::VERSION,
			'php_version'              => PrivacySanitizer::sanitize_version( PHP_VERSION ),
			'php_minor_version'        => PrivacySanitizer::extract_minor_version( PHP_VERSION ),
			'php_sapi'                 => PHP_SAPI,
			'php_memory_limit'         => PrivacySanitizer::sanitize_memory_limit( ini_get( 'memory_limit' ) ),
			'os'                       => PHP_OS_FAMILY,
			'os_arch'                  => php_uname( 'm' ),
			'shell'                    => PrivacySanitizer::sanitize_shell( $shell_raw ),
			'is_interactive'           => $this->detect_interactive(),
			'is_ci'                    => $is_ci,
			'ci_provider'              => $ci_provider,
			'is_container'             => $is_container,
			'dev_environment'          => $dev_env,
			'installed_packages_count' => $pkg_stats['installed_count'],
			'official_packages'        => $pkg_stats['official_packages'],
		];
	}

	/**
	 * Collect anonymized WP-CLI configuration flags (booleans and counts only).
	 *
	 * @param array<string, mixed> $runner_data Snapshot of WP-CLI runner state.
	 * @return ConfigPayload
	 */
	public function collect_config( array $runner_data ): array {
		$config = isset( $runner_data['config'] ) && is_array( $runner_data['config'] )
			? $runner_data['config']
			: [];

		$aliases           = isset( $runner_data['aliases'] ) && is_array( $runner_data['aliases'] ) ? $runner_data['aliases'] : [];
		$require           = isset( $config['require'] ) && is_array( $config['require'] ) ? $config['require'] : [];
		$disabled_commands = isset( $config['disabled_commands'] ) && is_array( $config['disabled_commands'] ) ? $config['disabled_commands'] : [];

		$has_global_config  = ! empty( $runner_data['global_config_path'] );
		$has_project_config = ! empty( $runner_data['project_config_path'] );
		$has_system_config  = ! empty( $runner_data['system_config_path'] );
		$alias_count        = count( $aliases );
		$is_alias_used      = ! empty( $runner_data['alias'] );

		return [
			'has_global_config'       => $has_global_config,
			'has_project_config'      => $has_project_config,
			'has_system_config'       => $has_system_config,
			'has_aliases'             => $alias_count > 0,
			'alias_count'             => $alias_count,
			'is_alias_used'           => $is_alias_used,
			'skip_plugins'            => ! empty( $config['skip-plugins'] ),
			'skip_themes'             => ! empty( $config['skip-themes'] ),
			'skip_packages'           => ! empty( $config['skip-packages'] ),
			'color'                   => ! empty( $runner_data['colorize'] ),
			'quiet'                   => ! empty( $config['quiet'] ),
			'debug'                   => ! empty( $config['debug'] ),
			'allow_root'              => ! empty( $config['allow-root'] ),
			'context'                 => PrivacySanitizer::sanitize_context( $config['context'] ?? 'auto' ),
			'require_count'           => count( $require ),
			'disabled_commands_count' => count( $disabled_commands ),
		];
	}

	/**
	 * Collect anonymized WordPress runtime details when WordPress has been loaded.
	 *
	 * @param array<string, mixed>|null $wp_snapshot Optional snapshot override for testing.
	 * @return WordPressPayload
	 */
	public function collect_wordpress( ?array $wp_snapshot = null ): array {
		if ( null !== $wp_snapshot ) {
			$loaded = ! empty( $wp_snapshot['loaded'] );
			if ( ! $loaded ) {
				return $this->empty_wordpress_payload();
			}

			$version = isset( $wp_snapshot['version'] ) && is_string( $wp_snapshot['version'] )
				? PrivacySanitizer::sanitize_version( $wp_snapshot['version'] )
				: null;

			$is_multisite = isset( $wp_snapshot['is_multisite'] ) ? (bool) $wp_snapshot['is_multisite'] : null;
			$is_subdomain = true === $is_multisite && isset( $wp_snapshot['is_subdomain_install'] )
				? (bool) $wp_snapshot['is_subdomain_install']
				: null;

			$db_type = isset( $wp_snapshot['db_type'] ) && is_string( $wp_snapshot['db_type'] )
				? $this->normalize_db_type( $wp_snapshot['db_type'] )
				: null;

			$locale = isset( $wp_snapshot['locale'] ) && is_string( $wp_snapshot['locale'] )
				? PrivacySanitizer::sanitize_locale( $wp_snapshot['locale'] )
				: null;

			$active_plugins_bucket = isset( $wp_snapshot['active_plugins_count'] ) && is_numeric( $wp_snapshot['active_plugins_count'] )
				? PrivacySanitizer::bucket_active_plugins( (int) $wp_snapshot['active_plugins_count'] )
				: null;

			$site_count_bucket = true === $is_multisite && isset( $wp_snapshot['site_count'] ) && is_numeric( $wp_snapshot['site_count'] )
				? PrivacySanitizer::bucket_site_count( (int) $wp_snapshot['site_count'] )
				: null;

			return [
				'loaded'                => true,
				'version'               => $version,
				'is_multisite'          => $is_multisite,
				'is_subdomain_install'  => $is_subdomain,
				'db_type'               => $db_type,
				'locale'                => $locale,
				'active_plugins_bucket' => $active_plugins_bucket,
				'site_count_bucket'     => $site_count_bucket,
			];
		}

		// Never trigger WordPress loading — only inspect if already loaded.
		if ( ! defined( 'ABSPATH' ) || ! function_exists( 'get_bloginfo' ) ) {
			return $this->empty_wordpress_payload();
		}

		global $wp_version, $wpdb;

		$version = is_string( $wp_version )
			? PrivacySanitizer::sanitize_version( $wp_version )
			: null;

		$is_multisite = function_exists( 'is_multisite' ) ? (bool) is_multisite() : null;
		$is_subdomain = true === $is_multisite && function_exists( 'is_subdomain_install' )
			? (bool) is_subdomain_install()
			: null;

		$db_type = $this->detect_db_type( $wpdb ?? null );

		$locale = function_exists( 'get_locale' )
			? PrivacySanitizer::sanitize_locale( (string) get_locale() )
			: null;

		$active_plugins_bucket = $this->detect_active_plugins_bucket( true === $is_multisite );
		$site_count_bucket     = true === $is_multisite ? $this->detect_site_count_bucket() : null;

		return [
			'loaded'                => true,
			'version'               => $version,
			'is_multisite'          => $is_multisite,
			'is_subdomain_install'  => $is_subdomain,
			'db_type'               => $db_type,
			'locale'                => $locale,
			'active_plugins_bucket' => $active_plugins_bucket,
			'site_count_bucket'     => $site_count_bucket,
		];
	}

	/**
	 * Capture safe metadata from WP-CLI's active Runner instance.
	 *
	 * @return array<string, mixed>
	 */
	public function capture_runner_snapshot(): array {
		if ( ! class_exists( 'WP_CLI' ) ) {
			return [];
		}

		try {
			$runner = \WP_CLI::get_runner();
		} catch ( \Throwable $e ) {
			return [];
		}

		$packages_dir = null;
		if ( method_exists( $runner, 'get_packages_dir_path' ) ) {
			$dir = $runner->get_packages_dir_path();
			if ( is_string( $dir ) && '' !== $dir ) {
				$packages_dir = $dir;
			}
		}

		return [
			'config'              => is_array( $runner->config ) ? $runner->config : [],
			'runtime_config'      => is_array( $runner->runtime_config ) ? $runner->runtime_config : [],
			'aliases'             => is_array( $runner->aliases ) ? $runner->aliases : [],
			'alias'               => $runner->alias,
			'colorize'            => (bool) $runner->colorize,
			'global_config_path'  => $runner->global_config_path,
			'project_config_path' => $runner->project_config_path,
			'system_config_path'  => $runner->system_config_path,
			'packages_dir'        => $packages_dir,
		];
	}

	/**
	 * Read installed package counts and official `wp-cli/*` package names from
	 * WP-CLI's packages `composer.json` (never collects third-party package names).
	 *
	 * @param string|null $packages_dir Path to WP-CLI packages directory.
	 * @return array{installed_count: int, official_packages: array<int, string>}
	 */
	public function collect_installed_packages( ?string $packages_dir ): array {
		if ( null === $packages_dir || '' === trim( $packages_dir ) ) {
			return [
				'installed_count'   => 0,
				'official_packages' => [],
			];
		}

		$composer_path = rtrim( $packages_dir, '/\\' ) . '/composer.json';
		if ( ! is_file( $composer_path ) || ! is_readable( $composer_path ) ) {
			return [
				'installed_count'   => 0,
				'official_packages' => [],
			];
		}

		$raw = @file_get_contents( $composer_path );
		if ( false === $raw || '' === trim( $raw ) ) {
			return [
				'installed_count'   => 0,
				'official_packages' => [],
			];
		}

		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['require'] ) || ! is_array( $decoded['require'] ) ) {
			return [
				'installed_count'   => 0,
				'official_packages' => [],
			];
		}

		$installed_count   = 0;
		$official_packages = [];

		foreach ( array_keys( $decoded['require'] ) as $pkg ) {
			if ( ! is_string( $pkg ) || false === strpos( $pkg, '/' ) ) {
				continue;
			}

			++$installed_count;

			$official = PrivacySanitizer::sanitize_official_package_name( $pkg );
			if ( null !== $official ) {
				$official_packages[] = $official;
			}
		}

		sort( $official_packages );

		return [
			'installed_count'   => $installed_count,
			'official_packages' => array_values( array_unique( $official_packages ) ),
		];
	}

	/**
	 * Return an unloaded WordPress payload.
	 *
	 * @return WordPressPayload
	 */
	private function empty_wordpress_payload(): array {
		return [
			'loaded'                => false,
			'version'               => null,
			'is_multisite'          => null,
			'is_subdomain_install'  => null,
			'db_type'               => null,
			'locale'                => null,
			'active_plugins_bucket' => null,
			'site_count_bucket'     => null,
		];
	}

	/**
	 * Detect coarse active plugins bucket when WordPress is loaded.
	 *
	 * @param bool $is_multisite Whether WordPress is running in multisite mode.
	 * @return string|null
	 */
	private function detect_active_plugins_bucket( bool $is_multisite ): ?string {
		if ( ! function_exists( 'get_option' ) ) {
			return null;
		}

		try {
			$active = get_option( 'active_plugins', [] );
			$count  = is_array( $active ) ? count( $active ) : 0;

			if ( $is_multisite && function_exists( 'get_site_option' ) ) {
				$network_active = get_site_option( 'active_sitewide_plugins', [] );
				if ( is_array( $network_active ) ) {
					$count += count( $network_active );
				}
			}

			return PrivacySanitizer::bucket_active_plugins( $count );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Detect coarse multisite network site count bucket when WordPress is loaded.
	 *
	 * @return string|null
	 */
	private function detect_site_count_bucket(): ?string {
		if ( ! function_exists( 'get_blog_count' ) ) {
			return null;
		}

		try {
			return PrivacySanitizer::bucket_site_count( (int) get_blog_count() );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Detect whether WP-CLI is running from a Phar archive, Composer vendor install, or source checkout.
	 *
	 * @return string
	 */
	private function detect_install_type(): string {
		if ( class_exists( \WP_CLI\Path::class ) && \WP_CLI\Path::inside_phar() ) {
			return 'phar';
		}

		if ( defined( 'WP_CLI_ROOT' ) && is_string( WP_CLI_ROOT ) ) {
			if ( 0 === strpos( WP_CLI_ROOT, 'phar://' ) ) {
				return 'phar';
			}

			if ( false !== strpos( str_replace( '\\', '/', WP_CLI_ROOT ), '/vendor/wp-cli/wp-cli' ) ) {
				return 'composer';
			}

			return 'source';
		}

		return 'unknown';
	}

	/**
	 * Detect whether the current CLI process is attached to an interactive TTY.
	 *
	 * @return bool
	 */
	private function detect_interactive(): bool {
		if ( function_exists( 'WP_CLI\Utils\is_interactive' ) ) {
			return (bool) \WP_CLI\Utils\is_interactive();
		}

		if ( function_exists( 'stream_isatty' ) && defined( 'STDOUT' ) ) {
			return @stream_isatty( STDOUT );
		}

		if ( function_exists( 'posix_isatty' ) && defined( 'STDOUT' ) ) {
			return @posix_isatty( STDOUT );
		}

		return false;
	}

	/**
	 * Detect well-known CI/CD providers from standard environment variables.
	 *
	 * @param callable(string): (string|false) $get_env Environment lookup function.
	 * @return string
	 */
	private function detect_ci_provider( callable $get_env ): string {
		$providers = [
			'GITHUB_ACTIONS'     => 'github_actions',
			'GITLAB_CI'          => 'gitlab_ci',
			'CIRCLECI'           => 'circleci',
			'TRAVIS'             => 'travis',
			'JENKINS_URL'        => 'jenkins',
			'BITBUCKET_PIPELINE' => 'bitbucket',
			'BUILDKITE'          => 'buildkite',
			'TF_BUILD'           => 'azure_pipelines',
			'CODEBUILD_BUILD_ID' => 'aws_codebuild',
			'DRONE'              => 'drone',
			'TEAMCITY_VERSION'   => 'teamcity',
		];

		foreach ( $providers as $env_var => $name ) {
			$val = $get_env( $env_var );
			if ( false !== $val && '' !== $val && '0' !== $val && 'false' !== strtolower( $val ) ) {
				return $name;
			}
		}

		$generic_ci = $get_env( 'CI' );
		if ( false !== $generic_ci && '' !== $generic_ci && '0' !== $generic_ci && 'false' !== strtolower( $generic_ci ) ) {
			return 'generic';
		}

		return 'none';
	}

	/**
	 * Detect popular WordPress / PHP local development environments from non-PII marker env vars.
	 *
	 * @param callable(string): (string|false) $get_env Environment lookup function.
	 * @return string
	 */
	private function detect_dev_environment( callable $get_env ): string {
		if ( false !== $get_env( 'DDEV_SITENAME' ) || false !== $get_env( 'IS_DDEV_PROJECT' ) ) {
			return 'ddev';
		}

		if ( false !== $get_env( 'LANDO' ) || false !== $get_env( 'LANDO_INFO' ) ) {
			return 'lando';
		}

		if ( false !== $get_env( 'CODESPACES' ) ) {
			return 'codespaces';
		}

		if ( false !== $get_env( 'GITPOD_WORKSPACE_ID' ) ) {
			return 'gitpod';
		}

		if ( false !== $get_env( 'WP_ENV_HOME' ) || false !== $get_env( 'WORDPRESS_ENV' ) ) {
			return 'wp-env';
		}

		if ( false !== $get_env( 'WSL_DISTRO_NAME' ) || false !== $get_env( 'WSL_INTEROP' ) ) {
			return 'wsl';
		}

		if ( false !== $get_env( 'KUBERNETES_SERVICE_HOST' ) ) {
			return 'kubernetes';
		}

		if ( is_file( '/.dockerenv' ) ) {
			return 'docker';
		}

		return 'none';
	}

	/**
	 * Detect whether the CLI is running inside a container.
	 *
	 * @param callable(string): (string|false) $get_env Environment lookup function.
	 * @param string                           $dev_env Detected dev environment.
	 * @return bool
	 */
	private function detect_container( callable $get_env, string $dev_env ): bool {
		if ( in_array( $dev_env, [ 'ddev', 'lando', 'docker', 'kubernetes', 'codespaces', 'gitpod' ], true ) ) {
			return true;
		}

		return false !== $get_env( 'container' ) || is_file( '/.dockerenv' ) || is_file( '/run/.containerenv' );
	}

	/**
	 * Detect database engine type safely from `$wpdb` or WP-CLI utilities.
	 *
	 * @param mixed $wpdb Global WordPress database object.
	 * @return string
	 */
	private function detect_db_type( $wpdb ): string {
		if ( is_object( $wpdb ) ) {
			$class_name = strtolower( get_class( $wpdb ) );
			if ( false !== strpos( $class_name, 'sqlite' ) ) {
				return 'sqlite';
			}

			if ( method_exists( $wpdb, 'db_server_info' ) ) {
				$server_info = $wpdb->db_server_info();
				if ( is_string( $server_info ) && '' !== $server_info ) {
					return $this->normalize_db_type( $server_info );
				}
			}
		}

		if ( defined( 'DB_ENGINE' ) && is_string( DB_ENGINE ) ) {
			return $this->normalize_db_type( DB_ENGINE );
		}

		return 'unknown';
	}

	/**
	 * Normalize a database server string to a standard enum.
	 *
	 * @param string $raw Raw database type or server info string.
	 * @return string
	 */
	private function normalize_db_type( string $raw ): string {
		$lower = strtolower( trim( $raw ) );

		if ( false !== strpos( $lower, 'sqlite' ) ) {
			return 'sqlite';
		}

		if ( false !== strpos( $lower, 'mariadb' ) ) {
			return 'mariadb';
		}

		if ( false !== strpos( $lower, 'mysql' ) || 1 === preg_match( '/^\d+\.\d+/', $lower ) ) {
			return 'mysql';
		}

		return 'unknown';
	}
}
