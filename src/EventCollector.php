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
	 * @param string                    $client_id               Anonymous persistent client UUIDv4.
	 * @param string                    $event_name              Event type identifier.
	 * @param string                    $command_path            Canonical command path (e.g. "plugin install").
	 * @param int                       $positional_arg_count    Number of positional arguments (values discarded).
	 * @param array<string, mixed>      $assoc_args              Associative arguments (only sanitized keys kept).
	 * @param array<int, string>|null   $allowed_synopsis_keys   Allowed flag names from synopsis, or null when generic.
	 * @param int                       $duration_ms             Execution duration in milliseconds.
	 * @param string                    $outcome                 Execution outcome ("success" or "error").
	 * @param bool                      $include_custom_commands Whether to retain custom command names.
	 * @param string|null               $remote_scheme           Remote SSH/Docker scheme if applicable.
	 * @param array<string, mixed>|null $runner_snapshot         Optional WP-CLI runner metadata override.
	 * @param array<string, mixed>|null $wp_snapshot             Optional WordPress runtime metadata override.
	 * @param array<string, string>|null $env                    Optional environment variables override.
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
		?array $env = null
	): Event {
		$runner_data = $runner_snapshot ?? $this->capture_runner_snapshot();
		$sanitized   = PrivacySanitizer::sanitize_command( $command_path, $include_custom_commands );
		$is_core     = 'core' === $sanitized['type'];

		$runtime_config = isset( $runner_data['runtime_config'] ) && is_array( $runner_data['runtime_config'] )
			? $runner_data['runtime_config']
			: [];
		/** @var array<string, mixed> $runtime_config */

		$command_payload = [
			'name'                 => $sanitized['name'],
			'root'                 => $sanitized['root'],
			'type'                 => $sanitized['type'],
			'positional_arg_count' => max( 0, $positional_arg_count ),
			'flags'                => PrivacySanitizer::sanitize_flag_names(
				$assoc_args,
				$allowed_synopsis_keys,
				$is_core || $include_custom_commands
			),
			'global_flags'         => PrivacySanitizer::sanitize_global_flags( $runtime_config ),
			'output_format'        => PrivacySanitizer::sanitize_output_format( $assoc_args ),
			'duration_ms'          => max( 0, $duration_ms ),
			'outcome'              => in_array( $outcome, [ 'success', 'error' ], true ) ? $outcome : 'error',
			'remote_scheme'        => $remote_scheme,
		];

		$environment_payload = $this->collect_environment( $env );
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
	 * Collect anonymized PHP, OS, shell, CI, and container environment metadata.
	 *
	 * @param array<string, string>|null $env Optional environment map override for testing.
	 * @return EnvironmentPayload
	 */
	public function collect_environment( ?array $env = null ): array {
		$get_env = static function ( string $name ) use ( $env ): string|false {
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

		return [
			'wp_cli_version'      => $wp_cli_version,
			'wp_cli_install_type' => $this->detect_install_type(),
			'telemetry_version'   => Telemetry::VERSION,
			'php_version'         => PrivacySanitizer::sanitize_version( PHP_VERSION ),
			'php_minor_version'   => PrivacySanitizer::extract_minor_version( PHP_VERSION ),
			'php_sapi'            => PHP_SAPI,
			'php_memory_limit'    => PrivacySanitizer::sanitize_memory_limit( ini_get( 'memory_limit' ) ),
			'os'                  => PHP_OS_FAMILY,
			'os_arch'             => php_uname( 'm' ),
			'shell'               => PrivacySanitizer::sanitize_shell( $shell_raw ),
			'is_interactive'      => $this->detect_interactive(),
			'is_ci'               => $is_ci,
			'ci_provider'         => $ci_provider,
			'is_container'        => $is_container,
			'dev_environment'     => $dev_env,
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

			return [
				'loaded'               => true,
				'version'              => $version,
				'is_multisite'         => $is_multisite,
				'is_subdomain_install' => $is_subdomain,
				'db_type'              => $db_type,
				'locale'               => $locale,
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

		return [
			'loaded'               => true,
			'version'              => $version,
			'is_multisite'         => $is_multisite,
			'is_subdomain_install' => $is_subdomain,
			'db_type'              => $db_type,
			'locale'               => $locale,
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
		} catch ( \Throwable ) {
			return [];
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
		];
	}

	/**
	 * Return an unloaded WordPress payload.
	 *
	 * @return WordPressPayload
	 */
	private function empty_wordpress_payload(): array {
		return [
			'loaded'               => false,
			'version'              => null,
			'is_multisite'         => null,
			'is_subdomain_install' => null,
			'db_type'              => null,
			'locale'               => null,
		];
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
			if ( str_starts_with( WP_CLI_ROOT, 'phar://' ) ) {
				return 'phar';
			}

			if ( str_contains( str_replace( '\\', '/', WP_CLI_ROOT ), '/vendor/wp-cli/wp-cli' ) ) {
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
	private function detect_db_type( mixed $wpdb ): string {
		if ( is_object( $wpdb ) ) {
			$class_name = strtolower( $wpdb::class );
			if ( str_contains( $class_name, 'sqlite' ) ) {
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

		if ( str_contains( $lower, 'sqlite' ) ) {
			return 'sqlite';
		}

		if ( str_contains( $lower, 'mariadb' ) ) {
			return 'mariadb';
		}

		if ( str_contains( $lower, 'mysql' ) || 1 === preg_match( '/^\d+\.\d+/', $lower ) ) {
			return 'mysql';
		}

		return 'unknown';
	}
}
