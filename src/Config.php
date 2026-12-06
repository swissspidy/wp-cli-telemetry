<?php
/**
 * Telemetry configuration resolution.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

/**
 * Resolves telemetry settings from environment variables, wp-cli.yml, local config, and defaults.
 *
 * Precedence (highest to lowest):
 * 1. Environment variables (DO_NOT_TRACK, WP_CLI_TELEMETRY_*)
 * 2. WP-CLI YAML configuration (`telemetry:` key in wp-cli.yml / ~/.wp-cli/config.yml)
 * 3. Local user preferences (`~/.wp-cli/telemetry/config.json`, managed by `wp telemetry enable|disable`)
 * 4. Package defaults
 */
final class Config {

	public const MODE_ASYNC = 'async';
	public const MODE_SYNC  = 'sync';

	public const TRANSPORT_HTTP      = 'http';
	public const TRANSPORT_GA4       = 'ga4';
	public const TRANSPORT_POSTHOG   = 'posthog';
	public const TRANSPORT_PLAUSIBLE = 'plausible';
	public const TRANSPORT_FILE      = 'file';
	public const TRANSPORT_NULL      = 'null';

	/**
	 * Default transport used when none is configured.
	 *
	 * Maintainers can point DEFAULT_TRANSPORT + DEFAULT_ENDPOINT at a production
	 * ingestion collector once deployed.
	 */
	public const DEFAULT_TRANSPORT = self::TRANSPORT_HTTP;

	/**
	 * Default collector endpoint (empty until a hosted collector is configured).
	 */
	public const DEFAULT_ENDPOINT = '';

	/**
	 * Default HTTP timeout in seconds.
	 */
	public const DEFAULT_TIMEOUT = 2.0;

	/**
	 * Minimum seconds between automatic background flushes to avoid spawning
	 * workers repeatedly during tight shell loops.
	 */
	public const DEFAULT_FLUSH_INTERVAL = 10;

	/**
	 * Maximum events retained in the local queue.
	 */
	public const DEFAULT_MAX_QUEUE_SIZE = 500;

	/**
	 * Constructor.
	 *
	 * @param bool        $enabled                 Whether telemetry collection is enabled.
	 * @param string|null $disabled_reason         Human-readable reason when disabled.
	 * @param string      $transport               Transport identifier (http, ga4, posthog, plausible, file, null).
	 * @param string      $endpoint                Endpoint URL, host, or file path depending on transport.
	 * @param string      $api_key                 API key, bearer token, or GA4 API secret.
	 * @param string      $measurement_id          GA4 Measurement ID (G-XXXXXXXXXX).
	 * @param string      $domain                  Plausible site domain.
	 * @param string      $mode                    Delivery mode ("async" or "sync").
	 * @param bool        $include_custom_commands Whether to send third-party/custom command names.
	 * @param bool        $debug                   Whether debug/validation mode is enabled.
	 * @param string      $storage_dir             Directory used for config.json and queue.jsonl.
	 * @param float       $timeout                 HTTP timeout in seconds.
	 * @param int         $flush_interval          Minimum seconds between background flushes.
	 * @param int         $max_queue_size          Maximum events retained in local queue.
	 */
	public function __construct(
		public bool $enabled,
		public ?string $disabled_reason,
		public string $transport,
		public string $endpoint,
		public string $api_key,
		public string $measurement_id,
		public string $domain,
		public string $mode,
		public bool $include_custom_commands,
		public bool $debug,
		public string $storage_dir,
		public float $timeout = self::DEFAULT_TIMEOUT,
		public int $flush_interval = self::DEFAULT_FLUSH_INTERVAL,
		public int $max_queue_size = self::DEFAULT_MAX_QUEUE_SIZE
	) {}

	/**
	 * Build a Config instance from runtime sources.
	 *
	 * @param array<string, mixed>       $yaml_config  The `telemetry` section from WP-CLI extra_config.
	 * @param array<string, mixed>       $local_config Decoded local `~/.wp-cli/telemetry/config.json`.
	 * @param array<string, string>|null $env          Optional environment override map (uses getenv() when null).
	 * @param string|null                $default_dir  Default storage directory.
	 * @return self
	 */
	public static function from_sources(
		array $yaml_config = [],
		array $local_config = [],
		?array $env = null,
		?string $default_dir = null
	): self {
		$get_env = static function ( string $name ) use ( $env ): ?string {
			if ( null !== $env ) {
				return array_key_exists( $name, $env ) ? $env[ $name ] : null;
			}

			$val = getenv( $name );
			return false === $val ? null : $val;
		};

		$storage_dir = self::resolve_string(
			$get_env( 'WP_CLI_TELEMETRY_DIR' ),
			$yaml_config['storage_dir'] ?? null,
			$default_dir ?? self::detect_default_storage_dir()
		);

		$transport = strtolower(
			self::resolve_string(
				$get_env( 'WP_CLI_TELEMETRY_TRANSPORT' ),
				$yaml_config['transport'] ?? null,
				self::DEFAULT_TRANSPORT
			)
		);

		$valid_transports = [
			self::TRANSPORT_HTTP,
			self::TRANSPORT_GA4,
			self::TRANSPORT_POSTHOG,
			self::TRANSPORT_PLAUSIBLE,
			self::TRANSPORT_FILE,
			self::TRANSPORT_NULL,
		];
		if ( ! in_array( $transport, $valid_transports, true ) ) {
			$transport = self::DEFAULT_TRANSPORT;
		}

		$endpoint = self::resolve_string(
			$get_env( 'WP_CLI_TELEMETRY_ENDPOINT' ),
			$yaml_config['endpoint'] ?? null,
			self::DEFAULT_ENDPOINT
		);

		$api_key = self::resolve_string(
			$get_env( 'WP_CLI_TELEMETRY_API_KEY' ),
			$yaml_config['api_key'] ?? null,
			''
		);

		$measurement_id = self::resolve_string(
			$get_env( 'WP_CLI_TELEMETRY_MEASUREMENT_ID' ),
			$yaml_config['measurement_id'] ?? null,
			''
		);

		$domain = self::resolve_string(
			$get_env( 'WP_CLI_TELEMETRY_DOMAIN' ),
			$yaml_config['domain'] ?? null,
			''
		);

		$mode = strtolower(
			self::resolve_string(
				$get_env( 'WP_CLI_TELEMETRY_MODE' ),
				$yaml_config['mode'] ?? null,
				self::MODE_ASYNC
			)
		);
		if ( ! in_array( $mode, [ self::MODE_ASYNC, self::MODE_SYNC ], true ) ) {
			$mode = self::MODE_ASYNC;
		}

		$include_custom = self::resolve_bool(
			$get_env( 'WP_CLI_TELEMETRY_INCLUDE_CUSTOM_COMMANDS' ),
			$yaml_config['include_custom_commands'] ?? null,
			false
		);

		$debug = self::resolve_bool(
			$get_env( 'WP_CLI_TELEMETRY_DEBUG' ),
			$yaml_config['debug'] ?? null,
			false
		);

		$timeout_raw = $get_env( 'WP_CLI_TELEMETRY_TIMEOUT' ) ?? ( $yaml_config['timeout'] ?? self::DEFAULT_TIMEOUT );
		$timeout     = is_numeric( $timeout_raw )
			? max( 0.5, min( 10.0, (float) $timeout_raw ) )
			: self::DEFAULT_TIMEOUT;

		$interval_raw   = $get_env( 'WP_CLI_TELEMETRY_FLUSH_INTERVAL' ) ?? ( $yaml_config['flush_interval'] ?? self::DEFAULT_FLUSH_INTERVAL );
		$flush_interval = is_numeric( $interval_raw )
			? max( 0, min( 3600, (int) $interval_raw ) )
			: self::DEFAULT_FLUSH_INTERVAL;

		$max_queue_raw  = $get_env( 'WP_CLI_TELEMETRY_MAX_QUEUE_SIZE' ) ?? ( $yaml_config['max_queue_size'] ?? self::DEFAULT_MAX_QUEUE_SIZE );
		$max_queue_size = is_numeric( $max_queue_raw )
			? max( 1, min( 5000, (int) $max_queue_raw ) )
			: self::DEFAULT_MAX_QUEUE_SIZE;

		// Determine enabled state and reason.
		$enabled         = true;
		$disabled_reason = null;

		$dnt = $get_env( 'DO_NOT_TRACK' );
		if ( null !== $dnt && self::is_truthy( $dnt ) ) {
			$enabled         = false;
			$disabled_reason = 'Disabled via DO_NOT_TRACK environment variable.';
		}

		$env_disabled = $get_env( 'WP_CLI_TELEMETRY_DISABLED' );
		if ( $enabled && null !== $env_disabled && self::is_truthy( $env_disabled ) ) {
			$enabled         = false;
			$disabled_reason = 'Disabled via WP_CLI_TELEMETRY_DISABLED environment variable.';
		}

		if ( $enabled && array_key_exists( 'enabled', $yaml_config ) && false === self::to_bool( $yaml_config['enabled'] ) ) {
			$enabled         = false;
			$disabled_reason = 'Disabled in WP-CLI configuration (wp-cli.yml).';
		}

		if ( $enabled && array_key_exists( 'enabled', $local_config ) && false === self::to_bool( $local_config['enabled'] ) ) {
			$enabled         = false;
			$disabled_reason = 'Disabled locally via `wp telemetry disable`.';
		}

		return new self(
			$enabled,
			$disabled_reason,
			$transport,
			$endpoint,
			$api_key,
			$measurement_id,
			$domain,
			$mode,
			$include_custom,
			$debug,
			$storage_dir,
			$timeout,
			$flush_interval,
			$max_queue_size
		);
	}

	/**
	 * Check whether the selected transport has all required destination settings.
	 *
	 * @return bool
	 */
	public function is_transport_configured(): bool {
		return match ( $this->transport ) {
			self::TRANSPORT_HTTP      => '' !== $this->endpoint,
			self::TRANSPORT_GA4       => '' !== $this->measurement_id && '' !== $this->api_key,
			self::TRANSPORT_POSTHOG   => '' !== $this->api_key,
			self::TRANSPORT_PLAUSIBLE => '' !== $this->domain,
			self::TRANSPORT_FILE      => true,
			self::TRANSPORT_NULL      => true,
			default                   => false,
		};
	}

	/**
	 * Return a safe array representation suitable for passing to the background worker
	 * via a restricted-permission (0600) file.
	 *
	 * @return array<string, mixed>
	 */
	public function to_worker_array(): array {
		return [
			'transport'      => $this->transport,
			'endpoint'       => $this->endpoint,
			'api_key'        => $this->api_key,
			'measurement_id' => $this->measurement_id,
			'domain'         => $this->domain,
			'debug'          => $this->debug,
			'storage_dir'    => $this->storage_dir,
			'timeout'        => $this->timeout,
			'max_queue_size' => $this->max_queue_size,
		];
	}

	/**
	 * Reconstruct a Config from worker runtime data.
	 *
	 * @param array<string, mixed> $data Decoded worker configuration array.
	 * @return self
	 */
	public static function from_worker_array( array $data ): self {
		return new self(
			true,
			null,
			isset( $data['transport'] ) && is_string( $data['transport'] ) ? $data['transport'] : self::DEFAULT_TRANSPORT,
			isset( $data['endpoint'] ) && is_string( $data['endpoint'] ) ? $data['endpoint'] : '',
			isset( $data['api_key'] ) && is_string( $data['api_key'] ) ? $data['api_key'] : '',
			isset( $data['measurement_id'] ) && is_string( $data['measurement_id'] ) ? $data['measurement_id'] : '',
			isset( $data['domain'] ) && is_string( $data['domain'] ) ? $data['domain'] : '',
			self::MODE_SYNC,
			false,
			isset( $data['debug'] ) && (bool) $data['debug'],
			isset( $data['storage_dir'] ) && is_string( $data['storage_dir'] ) ? $data['storage_dir'] : self::detect_default_storage_dir(),
			isset( $data['timeout'] ) && is_numeric( $data['timeout'] ) ? (float) $data['timeout'] : self::DEFAULT_TIMEOUT,
			0,
			isset( $data['max_queue_size'] ) && is_numeric( $data['max_queue_size'] ) ? (int) $data['max_queue_size'] : self::DEFAULT_MAX_QUEUE_SIZE
		);
	}

	/**
	 * Detect the default local storage directory (~/.wp-cli/telemetry).
	 *
	 * @return string
	 */
	public static function detect_default_storage_dir(): string {
		if ( class_exists( \WP_CLI\Path::class ) ) {
			return rtrim( \WP_CLI\Path::get_home_dir(), '/\\' ) . '/.wp-cli/telemetry';
		}

		$home = getenv( 'HOME' );
		if ( false !== $home && '' !== $home ) {
			return rtrim( $home, '/\\' ) . '/.wp-cli/telemetry';
		}

		$userprofile = getenv( 'USERPROFILE' );
		if ( false !== $userprofile && '' !== $userprofile ) {
			return rtrim( $userprofile, '/\\' ) . '/.wp-cli/telemetry';
		}

		return rtrim( sys_get_temp_dir(), '/\\' ) . '/wp-cli-telemetry';
	}

	/**
	 * Resolve a string option with precedence: env > yaml > default.
	 *
	 * @param string|null $env_val     Environment variable value.
	 * @param mixed       $yaml_val    YAML config value.
	 * @param string      $default_val Fallback default.
	 * @return string
	 */
	private static function resolve_string( ?string $env_val, mixed $yaml_val, string $default_val ): string {
		if ( null !== $env_val && '' !== trim( $env_val ) ) {
			return trim( $env_val );
		}

		if ( is_string( $yaml_val ) && '' !== trim( $yaml_val ) ) {
			return trim( $yaml_val );
		}

		return $default_val;
	}

	/**
	 * Resolve a boolean option with precedence: env > yaml > default.
	 *
	 * @param string|null $env_val     Environment variable value.
	 * @param mixed       $yaml_val    YAML config value.
	 * @param bool        $default_val Fallback default.
	 * @return bool
	 */
	private static function resolve_bool( ?string $env_val, mixed $yaml_val, bool $default_val ): bool {
		if ( null !== $env_val && '' !== trim( $env_val ) ) {
			return self::is_truthy( $env_val );
		}

		if ( null !== $yaml_val ) {
			return self::to_bool( $yaml_val );
		}

		return $default_val;
	}

	/**
	 * Determine whether a string environment value represents a truthy flag.
	 *
	 * @param string $value Raw string value.
	 * @return bool
	 */
	private static function is_truthy( string $value ): bool {
		return in_array( strtolower( trim( $value ) ), [ '1', 'true', 'yes', 'on' ], true );
	}

	/**
	 * Normalize a mixed config value to boolean.
	 *
	 * @param mixed $value Raw config value.
	 * @return bool
	 */
	private static function to_bool( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 !== (int) $value;
		}

		if ( is_string( $value ) ) {
			return self::is_truthy( $value );
		}

		return false;
	}
}
