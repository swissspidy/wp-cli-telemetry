<?php
/**
 * Telemetry configuration resolution.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

use WP_CLI\Telemetry\Transport\OtlpTransport;

/**
 * Resolves telemetry settings across environment variables, WP-CLI YAML config,
 * local user preferences (`~/.wp-cli/telemetry/config.json`), and defaults.
 *
 * Opt-out controls (`DO_NOT_TRACK`, `WP_CLI_TELEMETRY_DISABLED`, YAML `enabled: false`,
 * and `wp telemetry disable`) always take precedence.
 */
final class Config {

	public const TRANSPORT_OTLP = 'otlp';
	public const TRANSPORT_FILE = 'file';
	public const TRANSPORT_NULL = 'null';

	public const MODE_ASYNC = 'async';
	public const MODE_SYNC  = 'sync';

	public const DEFAULT_TIMEOUT        = 2.0;
	public const FLUSH_INTERVAL         = 10;
	public const MAX_QUEUE_SIZE         = 500;
	public const HISTORY_RETENTION_DAYS = 90;
	public const HISTORY_MAX_EVENTS     = 10000;

	/** @var bool */
	public $enabled;

	/** @var string|null */
	public $disabled_reason;

	/** @var string */
	public $transport;

	/** @var string */
	public $endpoint;

	/** @var string */
	public $mode;

	/** @var bool */
	public $include_custom_commands;

	/** @var string */
	public $storage_dir;

	/** @var float */
	public $timeout;

	/** @var array<string, string> */
	public $otlp_headers;

	/** @var bool */
	public $otlp_endpoint_is_signal_specific;

	/** @var bool */
	public $local_history;

	/** @var array<string, string> */
	public $resource_attributes;

	/** @var bool */
	public $require_opt_in;

	/**
	 * Constructor.
	 *
	 * @param bool                  $enabled                          Whether telemetry is enabled.
	 * @param string|null           $disabled_reason                  Human-readable reason when disabled.
	 * @param string                $transport                        Transport identifier (otlp, file, null).
	 * @param string                $endpoint                         OTLP endpoint URL or local file path.
	 * @param string                $mode                             Delivery mode ("async" or "sync").
	 * @param bool                  $include_custom_commands          Whether to record custom command names.
	 * @param string                $storage_dir                      Directory for local config, queue, and history.
	 * @param float                 $timeout                          HTTP timeout in seconds.
	 * @param array<string, string> $otlp_headers                     Additional HTTP headers for OTLP requests.
	 * @param bool                  $otlp_endpoint_is_signal_specific Whether endpoint came from a signal-specific env var.
	 * @param bool                  $local_history                    Whether to record local rolling history.
	 * @param array<string, string> $resource_attributes              Custom OpenTelemetry resource attributes.
	 * @param bool                  $require_opt_in                   Whether explicit opt-in is required.
	 */
	public function __construct(
		bool $enabled,
		?string $disabled_reason,
		string $transport,
		string $endpoint,
		string $mode,
		bool $include_custom_commands,
		string $storage_dir,
		float $timeout = self::DEFAULT_TIMEOUT,
		array $otlp_headers = [],
		bool $otlp_endpoint_is_signal_specific = false,
		bool $local_history = true,
		array $resource_attributes = [],
		bool $require_opt_in = false
	) {
		$this->enabled                          = $enabled;
		$this->disabled_reason                  = $disabled_reason;
		$this->transport                        = $transport;
		$this->endpoint                         = $endpoint;
		$this->mode                             = $mode;
		$this->include_custom_commands          = $include_custom_commands;
		$this->storage_dir                      = $storage_dir;
		$this->timeout                          = $timeout;
		$this->otlp_headers                     = $otlp_headers;
		$this->otlp_endpoint_is_signal_specific = $otlp_endpoint_is_signal_specific;
		$this->local_history                    = $local_history;
		$this->resource_attributes              = $resource_attributes;
		$this->require_opt_in                   = $require_opt_in;
	}

	/**
	 * Build a Config instance from runtime sources.
	 *
	 * @param array<string, mixed>       $yaml_config  The `telemetry` section from WP-CLI extra_config.
	 * @param array<string, mixed>       $local_config Decoded local `~/.wp-cli/telemetry/config.json`.
	 * @param array<string, string>|null $env          Optional environment map (uses getenv() when null).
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

		$env_transport = $get_env( 'WP_CLI_TELEMETRY_TRANSPORT' );
		if ( null !== $env_transport && '' !== trim( $env_transport ) ) {
			$transport = strtolower( trim( $env_transport ) );
		} elseif ( array_key_exists( 'local_only', $local_config ) && self::to_bool( $local_config['local_only'] ) ) {
			$transport = self::TRANSPORT_NULL;
		} else {
			$transport = strtolower( self::resolve_string( null, $yaml_config['transport'] ?? null, self::TRANSPORT_OTLP ) );
		}

		if ( ! in_array( $transport, [ self::TRANSPORT_OTLP, self::TRANSPORT_FILE, self::TRANSPORT_NULL ], true ) ) {
			$transport = self::TRANSPORT_OTLP;
		}

		$endpoint                         = '';
		$otlp_endpoint_is_signal_specific = false;
		$local_endpoint                   = isset( $local_config['endpoint'] ) && is_string( $local_config['endpoint'] ) ? trim( $local_config['endpoint'] ) : '';

		if ( self::TRANSPORT_OTLP === $transport ) {
			$env_explicit = $get_env( 'WP_CLI_TELEMETRY_ENDPOINT' );
			$env_traces   = $get_env( 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' );
			$env_base     = $get_env( 'OTEL_EXPORTER_OTLP_ENDPOINT' );

			if ( null !== $env_explicit && '' !== trim( $env_explicit ) ) {
				$endpoint = trim( $env_explicit );
			} elseif ( null !== $env_traces && '' !== trim( $env_traces ) ) {
				$endpoint                         = trim( $env_traces );
				$otlp_endpoint_is_signal_specific = true;
			} elseif ( null !== $env_base && '' !== trim( $env_base ) ) {
				$endpoint = trim( $env_base );
			} else {
				$endpoint = self::resolve_string( null, $yaml_config['endpoint'] ?? null, $local_endpoint );
			}
		} else {
			$endpoint = self::resolve_string(
				$get_env( 'WP_CLI_TELEMETRY_ENDPOINT' ),
				$yaml_config['endpoint'] ?? null,
				self::TRANSPORT_FILE === $transport ? rtrim( $storage_dir, '/\\' ) . '/events.jsonl' : ''
			);
		}

		$mode = strtolower( self::resolve_string( $get_env( 'WP_CLI_TELEMETRY_MODE' ), $yaml_config['mode'] ?? null, self::MODE_ASYNC ) );
		if ( ! in_array( $mode, [ self::MODE_ASYNC, self::MODE_SYNC ], true ) ) {
			$mode = self::MODE_ASYNC;
		}

		$include_custom = self::resolve_bool( $get_env( 'WP_CLI_TELEMETRY_INCLUDE_CUSTOM_COMMANDS' ), $yaml_config['include_custom_commands'] ?? null, false );
		$local_history  = self::resolve_bool( $get_env( 'WP_CLI_TELEMETRY_LOCAL_HISTORY' ), $yaml_config['local_history'] ?? null, true );
		$require_opt_in = self::resolve_bool( $get_env( 'WP_CLI_TELEMETRY_REQUIRE_OPT_IN' ), $yaml_config['require_opt_in'] ?? null, false );

		$timeout          = self::DEFAULT_TIMEOUT;
		$env_timeout      = $get_env( 'WP_CLI_TELEMETRY_TIMEOUT' );
		$env_otel_timeout = $get_env( 'OTEL_EXPORTER_OTLP_TIMEOUT' );
		if ( null !== $env_timeout && is_numeric( $env_timeout ) ) {
			$timeout = (float) $env_timeout;
		} elseif ( null !== $env_otel_timeout && is_numeric( $env_otel_timeout ) ) {
			$timeout = ( (float) $env_otel_timeout ) / 1000.0;
		} elseif ( isset( $yaml_config['timeout'] ) && is_numeric( $yaml_config['timeout'] ) ) {
			$timeout = (float) $yaml_config['timeout'];
		}
		$timeout = max( 0.5, min( 10.0, $timeout ) );

		$otlp_headers        = self::resolve_key_value_map( $yaml_config['otlp_headers'] ?? null, [ $get_env( 'OTEL_EXPORTER_OTLP_HEADERS' ), $get_env( 'OTEL_EXPORTER_OTLP_TRACES_HEADERS' ), $get_env( 'WP_CLI_TELEMETRY_OTLP_HEADERS' ) ] );
		$resource_attributes = PrivacySanitizer::sanitize_resource_attributes(
			self::resolve_key_value_map( $yaml_config['resource_attributes'] ?? null, [ $get_env( 'OTEL_RESOURCE_ATTRIBUTES' ), $get_env( 'WP_CLI_TELEMETRY_RESOURCE_ATTRIBUTES' ) ] )
		);

		// Opt-out controls always take precedence over opt-in settings.
		$enabled         = true;
		$disabled_reason = null;

		$dnt          = $get_env( 'DO_NOT_TRACK' );
		$env_disabled = $get_env( 'WP_CLI_TELEMETRY_DISABLED' );
		if ( null !== $dnt && self::is_truthy( $dnt ) ) {
			$enabled         = false;
			$disabled_reason = 'Disabled via DO_NOT_TRACK environment variable.';
		} elseif ( null !== $env_disabled && self::is_truthy( $env_disabled ) ) {
			$enabled         = false;
			$disabled_reason = 'Disabled via WP_CLI_TELEMETRY_DISABLED environment variable.';
		} elseif ( array_key_exists( 'enabled', $yaml_config ) && false === self::to_bool( $yaml_config['enabled'] ) ) {
			$enabled         = false;
			$disabled_reason = 'Disabled in WP-CLI configuration (wp-cli.yml).';
		} elseif ( array_key_exists( 'enabled', $local_config ) && false === self::to_bool( $local_config['enabled'] ) ) {
			$enabled         = false;
			$disabled_reason = 'Disabled locally via `wp telemetry disable`.';
		} elseif ( $require_opt_in ) {
			$env_enabled   = $get_env( 'WP_CLI_TELEMETRY_ENABLED' );
			$opted_in_env  = null !== $env_enabled && self::is_truthy( $env_enabled );
			$opted_in_file = array_key_exists( 'enabled', $local_config ) && true === self::to_bool( $local_config['enabled'] );
			if ( ! $opted_in_env && ! $opted_in_file ) {
				$enabled         = false;
				$disabled_reason = 'Opt-in required. Run `wp telemetry enable` to opt in.';
			}
		}

		return new self(
			$enabled,
			$disabled_reason,
			$transport,
			$endpoint,
			$mode,
			$include_custom,
			$storage_dir,
			$timeout,
			$otlp_headers,
			$otlp_endpoint_is_signal_specific,
			$local_history,
			$resource_attributes,
			$require_opt_in
		);
	}

	/**
	 * Check whether the selected transport has all required destination settings.
	 *
	 * @return bool
	 */
	public function is_transport_configured(): bool {
		if ( self::TRANSPORT_OTLP === $this->transport ) {
			return '' !== $this->endpoint;
		}

		return self::TRANSPORT_FILE === $this->transport || self::TRANSPORT_NULL === $this->transport;
	}

	/**
	 * Return whether upstream remote/file delivery is active (as opposed to local-only mode).
	 *
	 * @return bool
	 */
	public function will_deliver_events(): bool {
		return $this->enabled && self::TRANSPORT_NULL !== $this->transport && $this->is_transport_configured();
	}

	/**
	 * Serialize transport-only settings for the detached background flush worker.
	 *
	 * @return array<string, mixed>
	 */
	public function to_worker_array(): array {
		return [
			'transport'                        => $this->transport,
			'endpoint'                         => $this->endpoint,
			'storage_dir'                      => $this->storage_dir,
			'timeout'                          => $this->timeout,
			'otlp_headers'                     => $this->otlp_headers,
			'otlp_endpoint_is_signal_specific' => $this->otlp_endpoint_is_signal_specific,
			'resource_attributes'              => $this->resource_attributes,
		];
	}

	/**
	 * Reconstruct a Config for the detached background flush worker.
	 *
	 * @param array<string, mixed> $data Decoded worker-config.json array.
	 * @return self|null
	 */
	public static function from_worker_array( array $data ): ?self {
		if ( isset( $data['otlp_signal'] ) && is_string( $data['otlp_signal'] ) && 'traces' !== strtolower( trim( $data['otlp_signal'] ) ) ) {
			return null;
		}
		if ( isset( $data['api_key'] ) && is_string( $data['api_key'] ) && '' !== trim( $data['api_key'] ) ) {
			return null;
		}

		$headers = [];
		if ( isset( $data['otlp_headers'] ) && is_array( $data['otlp_headers'] ) ) {
			foreach ( $data['otlp_headers'] as $name => $value ) {
				if ( is_string( $name ) && is_scalar( $value ) ) {
					$headers[ $name ] = (string) $value;
				}
			}
		}

		$raw_attrs = [];
		if ( isset( $data['resource_attributes'] ) && is_array( $data['resource_attributes'] ) ) {
			foreach ( $data['resource_attributes'] as $name => $value ) {
				if ( is_string( $name ) && is_scalar( $value ) ) {
					$raw_attrs[ $name ] = (string) $value;
				}
			}
		}

		return new self(
			true,
			null,
			isset( $data['transport'] ) && is_string( $data['transport'] ) ? $data['transport'] : self::TRANSPORT_OTLP,
			isset( $data['endpoint'] ) && is_string( $data['endpoint'] ) ? $data['endpoint'] : '',
			self::MODE_SYNC,
			false,
			isset( $data['storage_dir'] ) && is_string( $data['storage_dir'] ) ? $data['storage_dir'] : self::detect_default_storage_dir(),
			isset( $data['timeout'] ) && is_numeric( $data['timeout'] ) ? (float) $data['timeout'] : self::DEFAULT_TIMEOUT,
			$headers,
			isset( $data['otlp_endpoint_is_signal_specific'] ) && (bool) $data['otlp_endpoint_is_signal_specific'],
			false,
			PrivacySanitizer::sanitize_resource_attributes( $raw_attrs ),
			false
		);
	}

	/**
	 * Detect the default `~/.wp-cli/telemetry` storage directory.
	 *
	 * @return string
	 */
	public static function detect_default_storage_dir(): string {
		$home = getenv( 'HOME' );
		if ( false === $home || '' === $home ) {
			$home = getenv( 'USERPROFILE' );
		}
		if ( false === $home || '' === $home ) {
			$home = sys_get_temp_dir();
		}

		return rtrim( $home, '/\\' ) . '/.wp-cli/telemetry';
	}

	/**
	 * Merge a YAML associative map or W3C Baggage string with ordered env var strings (later wins).
	 *
	 * @param mixed                   $yaml_map YAML key-value map or comma-separated string.
	 * @param array<int, string|null> $env_vars Ordered env strings (lowest to highest precedence).
	 * @return array<string, string>
	 */
	private static function resolve_key_value_map( $yaml_map, array $env_vars ): array {
		$result = [];

		if ( is_array( $yaml_map ) ) {
			foreach ( $yaml_map as $name => $value ) {
				if ( is_string( $name ) && is_scalar( $value ) && '' !== trim( $name ) && '' !== trim( (string) $value ) ) {
					$result[ trim( $name ) ] = trim( (string) $value );
				}
			}
		} elseif ( is_string( $yaml_map ) && '' !== trim( $yaml_map ) ) {
			$result = OtlpTransport::parse_headers_string( $yaml_map );
		}

		foreach ( $env_vars as $raw ) {
			if ( null !== $raw && '' !== trim( $raw ) ) {
				$result = array_merge( $result, OtlpTransport::parse_headers_string( $raw ) );
			}
		}

		return $result;
	}

	/**
	 * Resolve a string setting with env > yaml > default precedence.
	 *
	 * @param string|null $env_val     Environment variable value.
	 * @param mixed       $yaml_val    YAML configuration value.
	 * @param string      $default_val Fallback default.
	 * @return string
	 */
	private static function resolve_string( ?string $env_val, $yaml_val, string $default_val ): string {
		if ( null !== $env_val && '' !== trim( $env_val ) ) {
			return trim( $env_val );
		}

		if ( is_string( $yaml_val ) && '' !== trim( $yaml_val ) ) {
			return trim( $yaml_val );
		}

		return $default_val;
	}

	/**
	 * Resolve a boolean setting with env > yaml > default precedence.
	 *
	 * @param string|null $env_val     Environment variable value.
	 * @param mixed       $yaml_val    YAML configuration value.
	 * @param bool        $default_val Fallback default.
	 * @return bool
	 */
	private static function resolve_bool( ?string $env_val, $yaml_val, bool $default_val ): bool {
		if ( null !== $env_val && '' !== trim( $env_val ) ) {
			return self::is_truthy( $env_val );
		}

		if ( null !== $yaml_val ) {
			return self::to_bool( $yaml_val );
		}

		return $default_val;
	}

	/**
	 * Check whether an env var string represents boolean true.
	 *
	 * @param string $value Raw string value.
	 * @return bool
	 */
	private static function is_truthy( string $value ): bool {
		return in_array( strtolower( trim( $value ) ), [ '1', 'true', 'yes', 'on' ], true );
	}

	/**
	 * Normalize arbitrary YAML/JSON boolean-ish values.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	private static function to_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return 0 !== $value;
		}
		if ( is_string( $value ) ) {
			return self::is_truthy( $value );
		}

		return false;
	}
}
