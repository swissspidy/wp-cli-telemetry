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
 * Resolves telemetry settings from environment variables, wp-cli.yml, local config, and defaults.
 *
 * Precedence (highest to lowest):
 * 1. Environment variables (DO_NOT_TRACK, WP_CLI_TELEMETRY_*, OTEL_EXPORTER_OTLP_*)
 * 2. WP-CLI YAML configuration (`telemetry:` key in wp-cli.yml / ~/.wp-cli/config.yml)
 * 3. Local user preferences (`~/.wp-cli/telemetry/config.json`, managed by `wp telemetry enable|disable`)
 * 4. Package defaults
 */
final class Config {

	public const MODE_ASYNC = 'async';
	public const MODE_SYNC  = 'sync';

	public const TRANSPORT_OTLP = 'otlp';
	public const TRANSPORT_FILE = 'file';
	public const TRANSPORT_NULL = 'null';

	public const HISTORY_DRIVER_AUTO   = 'auto';
	public const HISTORY_DRIVER_SQLITE = 'sqlite';
	public const HISTORY_DRIVER_JSONL  = 'jsonl';

	/**
	 * Default transport used when none is configured.
	 */
	public const DEFAULT_TRANSPORT = self::TRANSPORT_OTLP;

	/**
	 * Default OTLP signal type ("traces" or "logs").
	 */
	public const DEFAULT_OTLP_SIGNAL = OtlpTransport::SIGNAL_TRACES;

	/**
	 * Default collector endpoint (empty until a hosted collector is configured).
	 */
	public const DEFAULT_ENDPOINT = '';

	/**
	 * Default HTTP timeout in seconds.
	 */
	public const DEFAULT_TIMEOUT = 2.0;

	/**
	 * Minimum seconds between automatic background flushes.
	 */
	public const DEFAULT_FLUSH_INTERVAL = 10;

	/**
	 * Maximum events retained in the local send queue.
	 */
	public const DEFAULT_MAX_QUEUE_SIZE = 500;

	/**
	 * Default local history retention window in days.
	 */
	public const DEFAULT_HISTORY_RETENTION_DAYS = 90;

	/**
	 * Default maximum events retained in local history.
	 */
	public const DEFAULT_HISTORY_MAX_EVENTS = 10000;

	/**
	 * Whether telemetry collection is enabled.
	 *
	 * @var bool
	 */
	public $enabled;

	/**
	 * Human-readable reason when disabled.
	 *
	 * @var string|null
	 */
	public $disabled_reason;

	/**
	 * Transport identifier (otlp, file, null).
	 *
	 * @var string
	 */
	public $transport;

	/**
	 * OTLP endpoint URL or local file path.
	 *
	 * @var string
	 */
	public $endpoint;

	/**
	 * Optional bearer token fallback for OTLP.
	 *
	 * @var string
	 */
	public $api_key;

	/**
	 * Delivery mode ("async" or "sync").
	 *
	 * @var string
	 */
	public $mode;

	/**
	 * Whether to record third-party/custom command names.
	 *
	 * @var bool
	 */
	public $include_custom_commands;

	/**
	 * Directory used for config, queue, and local history.
	 *
	 * @var string
	 */
	public $storage_dir;

	/**
	 * HTTP timeout in seconds.
	 *
	 * @var float
	 */
	public $timeout;

	/**
	 * Minimum seconds between background flushes.
	 *
	 * @var int
	 */
	public $flush_interval;

	/**
	 * Maximum events retained in local queue.
	 *
	 * @var int
	 */
	public $max_queue_size;

	/**
	 * OTLP signal type ("traces" or "logs").
	 *
	 * @var string
	 */
	public $otlp_signal;

	/**
	 * Additional HTTP headers for OTLP requests.
	 *
	 * @var array<string, string>
	 */
	public $otlp_headers;

	/**
	 * Whether endpoint came from a signal-specific OTel env var.
	 *
	 * @var bool
	 */
	public $otlp_endpoint_is_signal_specific;

	/**
	 * Whether to record anonymized events to local history for stats/audit log.
	 *
	 * @var bool
	 */
	public $local_history;

	/**
	 * Local history backend ("auto", "sqlite", or "jsonl").
	 *
	 * @var string
	 */
	public $history_driver;

	/**
	 * Number of days to retain local history events.
	 *
	 * @var int
	 */
	public $history_retention_days;

	/**
	 * Maximum events retained in local history.
	 *
	 * @var int
	 */
	public $history_max_events;

	/**
	 * Custom OpenTelemetry resource attributes (e.g. from OTEL_RESOURCE_ATTRIBUTES).
	 *
	 * @var array<string, string>
	 */
	public $resource_attributes;

	/**
	 * Whether explicit user opt-in is required before collecting or sending telemetry.
	 *
	 * @var bool
	 */
	public $require_opt_in;

	/**
	 * Constructor.
	 *
	 * @param bool                  $enabled                          Whether telemetry collection is enabled.
	 * @param string|null           $disabled_reason                  Human-readable reason when disabled.
	 * @param string                $transport                        Transport identifier (otlp, file, null).
	 * @param string                $endpoint                         OTLP endpoint URL or local file path.
	 * @param string                $api_key                          Optional bearer token fallback for OTLP.
	 * @param string                $mode                             Delivery mode ("async" or "sync").
	 * @param bool                  $include_custom_commands          Whether to record third-party/custom command names.
	 * @param string                $storage_dir                      Directory used for config, queue, and local history.
	 * @param float                 $timeout                          HTTP timeout in seconds.
	 * @param int                   $flush_interval                   Minimum seconds between background flushes.
	 * @param int                   $max_queue_size                   Maximum events retained in local queue.
	 * @param string                $otlp_signal                      OTLP signal type ("traces" or "logs").
	 * @param array<string, string> $otlp_headers                     Additional HTTP headers for OTLP requests.
	 * @param bool                  $otlp_endpoint_is_signal_specific Whether endpoint came from a signal-specific OTel env var.
	 * @param bool                  $local_history                    Whether to record anonymized events to local history for stats/audit log.
	 * @param string                $history_driver                   Local history backend ("auto", "sqlite", or "jsonl").
	 * @param int                   $history_retention_days           Number of days to retain local history events.
	 * @param int                   $history_max_events               Maximum events retained in local history.
	 * @param array<string, string> $resource_attributes              Custom OpenTelemetry resource attributes (e.g. from OTEL_RESOURCE_ATTRIBUTES).
	 * @param bool                  $require_opt_in                   Whether explicit user opt-in is required before collecting or sending telemetry.
	 */
	public function __construct(
		bool $enabled,
		?string $disabled_reason,
		string $transport,
		string $endpoint,
		string $api_key,
		string $mode,
		bool $include_custom_commands,
		string $storage_dir,
		float $timeout = self::DEFAULT_TIMEOUT,
		int $flush_interval = self::DEFAULT_FLUSH_INTERVAL,
		int $max_queue_size = self::DEFAULT_MAX_QUEUE_SIZE,
		string $otlp_signal = self::DEFAULT_OTLP_SIGNAL,
		array $otlp_headers = [],
		bool $otlp_endpoint_is_signal_specific = false,
		bool $local_history = true,
		string $history_driver = self::HISTORY_DRIVER_AUTO,
		int $history_retention_days = self::DEFAULT_HISTORY_RETENTION_DAYS,
		int $history_max_events = self::DEFAULT_HISTORY_MAX_EVENTS,
		array $resource_attributes = [],
		bool $require_opt_in = false
	) {
		$this->enabled                          = $enabled;
		$this->disabled_reason                  = $disabled_reason;
		$this->transport                        = $transport;
		$this->endpoint                         = $endpoint;
		$this->api_key                          = $api_key;
		$this->mode                             = $mode;
		$this->include_custom_commands          = $include_custom_commands;
		$this->storage_dir                      = $storage_dir;
		$this->timeout                          = $timeout;
		$this->flush_interval                   = $flush_interval;
		$this->max_queue_size                   = $max_queue_size;
		$this->otlp_signal                      = $otlp_signal;
		$this->otlp_headers                     = $otlp_headers;
		$this->otlp_endpoint_is_signal_specific = $otlp_endpoint_is_signal_specific;
		$this->local_history                    = $local_history;
		$this->history_driver                   = $history_driver;
		$this->history_retention_days           = $history_retention_days;
		$this->history_max_events               = $history_max_events;
		$this->resource_attributes              = $resource_attributes;
		$this->require_opt_in                   = $require_opt_in;
	}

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

		$env_transport = $get_env( 'WP_CLI_TELEMETRY_TRANSPORT' );
		if ( null !== $env_transport && '' !== trim( $env_transport ) ) {
			$transport = strtolower( trim( $env_transport ) );
		} elseif ( array_key_exists( 'local_only', $local_config ) && self::to_bool( $local_config['local_only'] ) ) {
			$transport = self::TRANSPORT_NULL;
		} else {
			$transport = strtolower(
				self::resolve_string(
					null,
					$yaml_config['transport'] ?? null,
					self::DEFAULT_TRANSPORT
				)
			);
		}

		if ( ! in_array( $transport, [ self::TRANSPORT_OTLP, self::TRANSPORT_FILE, self::TRANSPORT_NULL ], true ) ) {
			$transport = self::DEFAULT_TRANSPORT;
		}

		$otlp_signal = strtolower(
			self::resolve_string(
				$get_env( 'WP_CLI_TELEMETRY_OTLP_SIGNAL' ),
				$yaml_config['otlp_signal'] ?? null,
				self::DEFAULT_OTLP_SIGNAL
			)
		);
		if ( ! in_array( $otlp_signal, [ OtlpTransport::SIGNAL_TRACES, OtlpTransport::SIGNAL_LOGS ], true ) ) {
			$otlp_signal = self::DEFAULT_OTLP_SIGNAL;
		}

		$otlp_endpoint_is_signal_specific = false;
		$env_endpoint                     = $get_env( 'WP_CLI_TELEMETRY_ENDPOINT' );

		if ( self::TRANSPORT_OTLP === $transport && ( null === $env_endpoint || '' === trim( $env_endpoint ) ) ) {
			$signal_endpoint_var = OtlpTransport::SIGNAL_LOGS === $otlp_signal
				? 'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT'
				: 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT';

			$signal_endpoint = $get_env( $signal_endpoint_var );
			if ( null !== $signal_endpoint && '' !== trim( $signal_endpoint ) ) {
				$env_endpoint                     = $signal_endpoint;
				$otlp_endpoint_is_signal_specific = true;
			} else {
				$generic_otel_endpoint = $get_env( 'OTEL_EXPORTER_OTLP_ENDPOINT' );
				if ( null !== $generic_otel_endpoint && '' !== trim( $generic_otel_endpoint ) ) {
					$env_endpoint = $generic_otel_endpoint;
				}
			}
		}

		$local_endpoint = self::TRANSPORT_OTLP === $transport
			&& isset( $local_config['endpoint'] )
			&& is_string( $local_config['endpoint'] )
			&& '' !== trim( $local_config['endpoint'] )
			? trim( $local_config['endpoint'] )
			: self::DEFAULT_ENDPOINT;

		$endpoint = self::resolve_string(
			$env_endpoint,
			$yaml_config['endpoint'] ?? null,
			$local_endpoint
		);

		$otlp_headers        = self::resolve_otlp_headers( $get_env, $yaml_config, $otlp_signal );
		$resource_attributes = self::resolve_resource_attributes( $get_env, $yaml_config );

		$api_key = self::resolve_string(
			$get_env( 'WP_CLI_TELEMETRY_API_KEY' ),
			$yaml_config['api_key'] ?? null,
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

		$timeout_raw = $get_env( 'WP_CLI_TELEMETRY_TIMEOUT' );
		if ( null === $timeout_raw || '' === trim( $timeout_raw ) ) {
			$otel_timeout_ms = self::TRANSPORT_OTLP === $transport ? $get_env( 'OTEL_EXPORTER_OTLP_TIMEOUT' ) : null;
			if ( null !== $otel_timeout_ms && is_numeric( $otel_timeout_ms ) ) {
				$timeout_raw = (string) ( ( (float) $otel_timeout_ms ) / 1000.0 );
			} else {
				$timeout_raw = $yaml_config['timeout'] ?? self::DEFAULT_TIMEOUT;
			}
		}
		$timeout = is_numeric( $timeout_raw )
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

		$local_history = self::resolve_bool(
			$get_env( 'WP_CLI_TELEMETRY_LOCAL_HISTORY' ),
			$yaml_config['local_history'] ?? null,
			true
		);

		$history_driver = strtolower(
			self::resolve_string(
				$get_env( 'WP_CLI_TELEMETRY_HISTORY_DRIVER' ),
				$yaml_config['history_driver'] ?? null,
				self::HISTORY_DRIVER_AUTO
			)
		);
		if ( ! in_array( $history_driver, [ self::HISTORY_DRIVER_AUTO, self::HISTORY_DRIVER_SQLITE, self::HISTORY_DRIVER_JSONL ], true ) ) {
			$history_driver = self::HISTORY_DRIVER_AUTO;
		}

		$retention_raw          = $get_env( 'WP_CLI_TELEMETRY_HISTORY_RETENTION_DAYS' ) ?? ( $yaml_config['history_retention_days'] ?? self::DEFAULT_HISTORY_RETENTION_DAYS );
		$history_retention_days = is_numeric( $retention_raw )
			? max( 1, min( 3650, (int) $retention_raw ) )
			: self::DEFAULT_HISTORY_RETENTION_DAYS;

		$max_history_raw    = $get_env( 'WP_CLI_TELEMETRY_HISTORY_MAX_EVENTS' ) ?? ( $yaml_config['history_max_events'] ?? self::DEFAULT_HISTORY_MAX_EVENTS );
		$history_max_events = is_numeric( $max_history_raw )
			? max( 10, min( 100000, (int) $max_history_raw ) )
			: self::DEFAULT_HISTORY_MAX_EVENTS;

		$require_opt_in = self::resolve_bool(
			$get_env( 'WP_CLI_TELEMETRY_REQUIRE_OPT_IN' ),
			$yaml_config['require_opt_in'] ?? null,
			false
		);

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

		if ( $enabled && $require_opt_in ) {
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
			$api_key,
			$mode,
			$include_custom,
			$storage_dir,
			$timeout,
			$flush_interval,
			$max_queue_size,
			$otlp_signal,
			$otlp_headers,
			$otlp_endpoint_is_signal_specific,
			$local_history,
			$history_driver,
			$history_retention_days,
			$history_max_events,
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
		switch ( $this->transport ) {
			case self::TRANSPORT_OTLP:
				return '' !== $this->endpoint;

			case self::TRANSPORT_FILE:
			case self::TRANSPORT_NULL:
				return true;

			default:
				return false;
		}
	}

	/**
	 * Return whether upstream remote/file delivery is active (as opposed to local-only mode).
	 *
	 * @return bool
	 */
	public function will_deliver_events(): bool {
		return $this->enabled
			&& self::TRANSPORT_NULL !== $this->transport
			&& $this->is_transport_configured();
	}

	/**
	 * Return a safe array representation suitable for passing to the background worker
	 * via a restricted-permission (0600) file.
	 *
	 * @return array<string, mixed>
	 */
	public function to_worker_array(): array {
		return [
			'transport'                        => $this->transport,
			'endpoint'                         => $this->endpoint,
			'api_key'                          => $this->api_key,
			'storage_dir'                      => $this->storage_dir,
			'timeout'                          => $this->timeout,
			'max_queue_size'                   => $this->max_queue_size,
			'otlp_signal'                      => $this->otlp_signal,
			'otlp_headers'                     => $this->otlp_headers,
			'otlp_endpoint_is_signal_specific' => $this->otlp_endpoint_is_signal_specific,
			'resource_attributes'              => $this->resource_attributes,
		];
	}

	/**
	 * Reconstruct a Config from worker runtime data.
	 *
	 * @param array<string, mixed> $data Decoded worker configuration array.
	 * @return self
	 */
	public static function from_worker_array( array $data ): self {
		$otlp_headers = [];
		if ( isset( $data['otlp_headers'] ) && is_array( $data['otlp_headers'] ) ) {
			foreach ( $data['otlp_headers'] as $name => $value ) {
				if ( is_string( $name ) && is_string( $value ) ) {
					$otlp_headers[ $name ] = $value;
				}
			}
		}

		$resource_attributes = [];
		if ( isset( $data['resource_attributes'] ) && is_array( $data['resource_attributes'] ) ) {
			/** @var array<string, mixed> $raw_resource_attrs */
			$raw_resource_attrs  = $data['resource_attributes'];
			$resource_attributes = PrivacySanitizer::sanitize_resource_attributes( $raw_resource_attrs );
		}

		return new self(
			true,
			null,
			isset( $data['transport'] ) && is_string( $data['transport'] ) ? $data['transport'] : self::DEFAULT_TRANSPORT,
			isset( $data['endpoint'] ) && is_string( $data['endpoint'] ) ? $data['endpoint'] : '',
			isset( $data['api_key'] ) && is_string( $data['api_key'] ) ? $data['api_key'] : '',
			self::MODE_SYNC,
			false,
			isset( $data['storage_dir'] ) && is_string( $data['storage_dir'] ) ? $data['storage_dir'] : self::detect_default_storage_dir(),
			isset( $data['timeout'] ) && is_numeric( $data['timeout'] ) ? (float) $data['timeout'] : self::DEFAULT_TIMEOUT,
			0,
			isset( $data['max_queue_size'] ) && is_numeric( $data['max_queue_size'] ) ? (int) $data['max_queue_size'] : self::DEFAULT_MAX_QUEUE_SIZE,
			isset( $data['otlp_signal'] ) && is_string( $data['otlp_signal'] ) ? $data['otlp_signal'] : self::DEFAULT_OTLP_SIGNAL,
			$otlp_headers,
			isset( $data['otlp_endpoint_is_signal_specific'] ) && (bool) $data['otlp_endpoint_is_signal_specific'],
			true,
			self::HISTORY_DRIVER_AUTO,
			self::DEFAULT_HISTORY_RETENTION_DAYS,
			self::DEFAULT_HISTORY_MAX_EVENTS,
			$resource_attributes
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
	 * Resolve OTLP HTTP headers from YAML and OTel/WP-CLI environment variables.
	 *
	 * @param callable(string): ?string $get_env     Environment variable getter.
	 * @param array<string, mixed>      $yaml_config YAML telemetry section.
	 * @param string                    $otlp_signal Active OTLP signal ("traces" or "logs").
	 * @return array<string, string>
	 */
	private static function resolve_otlp_headers( callable $get_env, array $yaml_config, string $otlp_signal ): array {
		$headers = [];

		if ( isset( $yaml_config['otlp_headers'] ) ) {
			if ( is_string( $yaml_config['otlp_headers'] ) ) {
				$headers = array_merge( $headers, OtlpTransport::parse_headers_string( $yaml_config['otlp_headers'] ) );
			} elseif ( is_array( $yaml_config['otlp_headers'] ) ) {
				foreach ( $yaml_config['otlp_headers'] as $name => $value ) {
					if ( is_string( $name ) && is_scalar( $value ) && '' !== trim( $name ) ) {
						$headers[ trim( $name ) ] = trim( (string) $value );
					}
				}
			}
		}

		$generic_otel_headers = $get_env( 'OTEL_EXPORTER_OTLP_HEADERS' );
		if ( null !== $generic_otel_headers && '' !== trim( $generic_otel_headers ) ) {
			$headers = array_merge( $headers, OtlpTransport::parse_headers_string( $generic_otel_headers ) );
		}

		$signal_headers_var = OtlpTransport::SIGNAL_LOGS === $otlp_signal
			? 'OTEL_EXPORTER_OTLP_LOGS_HEADERS'
			: 'OTEL_EXPORTER_OTLP_TRACES_HEADERS';

		$signal_headers = $get_env( $signal_headers_var );
		if ( null !== $signal_headers && '' !== trim( $signal_headers ) ) {
			$headers = array_merge( $headers, OtlpTransport::parse_headers_string( $signal_headers ) );
		}

		$wp_cli_headers = $get_env( 'WP_CLI_TELEMETRY_OTLP_HEADERS' );
		if ( null !== $wp_cli_headers && '' !== trim( $wp_cli_headers ) ) {
			$headers = array_merge( $headers, OtlpTransport::parse_headers_string( $wp_cli_headers ) );
		}

		return $headers;
	}

	/**
	 * Resolve sanitized OpenTelemetry resource attributes from YAML and environment variables.
	 *
	 * Precedence (highest to lowest):
	 * 1. `WP_CLI_TELEMETRY_RESOURCE_ATTRIBUTES`
	 * 2. `OTEL_RESOURCE_ATTRIBUTES`
	 * 3. `telemetry.resource_attributes` in `wp-cli.yml`
	 *
	 * @param callable(string): ?string $get_env     Environment variable getter.
	 * @param array<string, mixed>      $yaml_config YAML telemetry section.
	 * @return array<string, string>
	 */
	private static function resolve_resource_attributes( callable $get_env, array $yaml_config ): array {
		$attributes = [];

		if ( isset( $yaml_config['resource_attributes'] ) ) {
			if ( is_string( $yaml_config['resource_attributes'] ) ) {
				$attributes = array_merge( $attributes, OtlpTransport::parse_headers_string( $yaml_config['resource_attributes'] ) );
			} elseif ( is_array( $yaml_config['resource_attributes'] ) ) {
				foreach ( $yaml_config['resource_attributes'] as $name => $value ) {
					if ( is_string( $name ) && is_scalar( $value ) ) {
						$trimmed_name = trim( $name );
						if ( '' !== $trimmed_name ) {
							$attributes[ $trimmed_name ] = (string) $value;
						}
					}
				}
			}
		}

		$otel_resource = $get_env( 'OTEL_RESOURCE_ATTRIBUTES' );
		if ( null !== $otel_resource && '' !== trim( $otel_resource ) ) {
			$attributes = array_merge( $attributes, OtlpTransport::parse_headers_string( $otel_resource ) );
		}

		$wp_cli_resource = $get_env( 'WP_CLI_TELEMETRY_RESOURCE_ATTRIBUTES' );
		if ( null !== $wp_cli_resource && '' !== trim( $wp_cli_resource ) ) {
			$attributes = array_merge( $attributes, OtlpTransport::parse_headers_string( $wp_cli_resource ) );
		}

		return PrivacySanitizer::sanitize_resource_attributes( $attributes );
	}

	/**
	 * Resolve a string option with precedence: env > yaml > default.
	 *
	 * @param string|null $env_val     Environment variable value.
	 * @param mixed       $yaml_val    YAML config value.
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
	 * Resolve a boolean option with precedence: env > yaml > default.
	 *
	 * @param string|null $env_val     Environment variable value.
	 * @param mixed       $yaml_val    YAML config value.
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
	private static function to_bool( $value ): bool {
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
