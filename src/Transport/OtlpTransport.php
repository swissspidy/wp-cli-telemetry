<?php
/**
 * OpenTelemetry OTLP/HTTP JSON traces transport (`/v1/traces`).
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\PrivacySanitizer;
use WP_CLI\Telemetry\Telemetry;

/**
 * Ships anonymized WP-CLI telemetry batches over OTLP/HTTP JSON (`POST /v1/traces`)
 * with zero third-party SDK dependencies (cURL with PHP stream fallback).
 */
final class OtlpTransport implements TransportInterface {

	private const PATH_TRACES    = '/v1/traces';
	private const MAX_BATCH_SIZE = 50;

	/** @var string */
	private $endpoint;

	/** @var array<string, string> */
	private $headers;

	/** @var float */
	private $timeout;

	/** @var bool */
	private $endpoint_is_signal_specific;

	/** @var array<string, string> */
	private $resource_attributes;

	/**
	 * Optional HTTP POST sender override for unit tests.
	 *
	 * @var (callable(string, string, array<string, string>, float): array{status_code: int, body: string, error: string})|null
	 */
	private $http_sender;

	/**
	 * Constructor.
	 *
	 * @param string                $endpoint                    OTLP base URL or explicit `/v1/traces` URL.
	 * @param array<string, string> $headers                     Additional HTTP headers.
	 * @param float                 $timeout                     HTTP timeout in seconds.
	 * @param bool                  $endpoint_is_signal_specific True when URL came from `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT`.
	 * @param array<string, string> $resource_attributes         Sanitized custom OTel resource attributes.
	 * @param (callable(string, string, array<string, string>, float): array{status_code: int, body: string, error: string})|null $http_sender Optional test sender.
	 */
	public function __construct(
		string $endpoint,
		array $headers = [],
		float $timeout = Config::DEFAULT_TIMEOUT,
		bool $endpoint_is_signal_specific = false,
		array $resource_attributes = [],
		?callable $http_sender = null
	) {
		$this->endpoint                    = trim( $endpoint );
		$this->headers                     = $headers;
		$this->timeout                     = $timeout;
		$this->endpoint_is_signal_specific = $endpoint_is_signal_specific;
		$this->resource_attributes         = PrivacySanitizer::sanitize_resource_attributes( $resource_attributes );
		$this->http_sender                 = $http_sender;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return Config::TRANSPORT_OTLP;
	}

	/**
	 * {@inheritDoc}
	 */
	public function send( array $events ): TransportResult {
		if ( [] === $events ) {
			return new TransportResult( true, 0 );
		}

		$url = $this->build_request_url();
		if ( '' === $url ) {
			return new TransportResult( false, 0, 0, '', 'Missing OTLP endpoint URL.' );
		}

		if ( self::is_insecure_credentialed_request( $url, $this->headers ) ) {
			return new TransportResult(
				false,
				0,
				0,
				'',
				'Refusing to send OTLP credentials or custom headers over unencrypted HTTP. Use HTTPS or a credential-free local collector.'
			);
		}

		$headers = array_merge(
			[
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
				'User-Agent'   => 'wp-cli-telemetry/' . Telemetry::VERSION,
			],
			$this->headers
		);

		$total_sent  = 0;
		$last_status = 0;
		$last_body   = '';

		foreach ( array_chunk( $events, self::MAX_BATCH_SIZE ) as $batch ) {
			$body = json_encode( $this->format_payload( $batch ), JSON_UNESCAPED_SLASHES );
			if ( false === $body ) {
				return new TransportResult( false, $total_sent, $last_status, $last_body, 'Failed to encode OTLP JSON payload.' );
			}

			$response = null !== $this->http_sender
				? ( $this->http_sender )( $url, $body, $headers, $this->timeout )
				: self::send_http_post( $url, $body, $headers, $this->timeout );

			$last_status = $response['status_code'];
			$last_body   = $response['body'];

			if ( '' !== $response['error'] || $last_status < 200 || $last_status >= 300 ) {
				return new TransportResult(
					false,
					$total_sent,
					$last_status,
					$last_body,
					'' !== $response['error'] ? $response['error'] : sprintf( 'HTTP %d', $last_status )
				);
			}

			$total_sent += count( $batch );
		}

		return new TransportResult( true, $total_sent, $last_status, $last_body );
	}

	/**
	 * {@inheritDoc}
	 */
	public function format_payload( array $events ): array {
		$resource_spans = [];

		foreach ( $this->group_by_resource( $events ) as $group ) {
			$spans = [];

			foreach ( $group['events'] as $event ) {
				$end_nano   = self::timestamp_to_unix_nano( $event->timestamp );
				$start_nano = self::subtract_ms_from_nano( $end_nano, $event->command['duration_ms'] );
				$is_error   = 'error' === $event->command['outcome'];

				$spans[] = [
					'traceId'           => self::event_id_to_trace_id( $event->event_id ),
					'spanId'            => substr( self::event_id_to_trace_id( $event->event_id ), 0, 16 ),
					'name'              => 'wp ' . $event->command['name'],
					'kind'              => 1,
					'startTimeUnixNano' => $start_nano,
					'endTimeUnixNano'   => $end_nano,
					'attributes'        => $this->build_span_attributes( $event ),
					'status'            => $is_error
						? [
							'code'    => 2,
							'message' => $event->command['failure_category'],
						]
						: [ 'code' => 1 ],
				];
			}

			$resource_spans[] = [
				'resource'   => [
					'attributes' => $this->build_resource_attributes( $group['representative'] ),
				],
				'scopeSpans' => [
					[
						'scope' => [
							'name'    => 'wp-cli-telemetry',
							'version' => Telemetry::VERSION,
						],
						'spans' => $spans,
					],
				],
			];
		}

		return [ 'resourceSpans' => $resource_spans ];
	}

	/**
	 * Resolve the final OTLP/HTTP `/v1/traces` request URL.
	 *
	 * @return string
	 */
	public function build_request_url(): string {
		if ( '' === $this->endpoint ) {
			return '';
		}

		if ( $this->endpoint_is_signal_specific ) {
			return $this->endpoint;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs in standalone worker without WordPress.
		$path = parse_url( $this->endpoint, PHP_URL_PATH );
		if ( is_string( $path ) && self::PATH_TRACES === substr( rtrim( $path, '/' ), -strlen( self::PATH_TRACES ) ) ) {
			$split = strcspn( $this->endpoint, '?#' );
			return rtrim( substr( $this->endpoint, 0, $split ), '/' ) . substr( $this->endpoint, $split );
		}

		return rtrim( $this->endpoint, '/' ) . self::PATH_TRACES;
	}

	/**
	 * Parse a W3C Baggage key=value string (`key1=val1,key2=val2`) with URL-decoded values.
	 *
	 * @param string $raw Raw header/attribute string.
	 * @return array<string, string>
	 */
	public static function parse_headers_string( string $raw ): array {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return [];
		}

		$headers = [];
		foreach ( explode( ',', $trimmed ) as $pair ) {
			$eq_pos = strpos( $pair, '=' );
			if ( false === $eq_pos ) {
				continue;
			}

			$name  = trim( substr( $pair, 0, $eq_pos ) );
			$value = trim( rawurldecode( substr( $pair, $eq_pos + 1 ) ) );
			if ( '' !== $name && '' !== $value ) {
				$headers[ $name ] = $value;
			}
		}

		return $headers;
	}

	/**
	 * Reject plaintext `http://` when URL credentials, sensitive headers, or any custom header
	 * on a non-loopback host are configured (allowing HTTPS and credential-free loopback collectors).
	 *
	 * @param string                $url     Target endpoint URL.
	 * @param array<string, string> $headers Custom OTLP headers.
	 * @return bool
	 */
	public static function is_insecure_credentialed_request( string $url, array $headers ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs in standalone worker without WordPress.
		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		if ( 'http' !== $scheme ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs in standalone worker without WordPress.
		if ( '' !== (string) parse_url( $url, PHP_URL_USER ) || '' !== (string) parse_url( $url, PHP_URL_PASS ) ) {
			return true;
		}

		if ( [] !== $headers && ! self::is_loopback_url( $url ) ) {
			return true;
		}

		foreach ( array_keys( $headers ) as $header_name ) {
			$lower = strtolower( trim( $header_name ) );
			if (
				'authorization' === $lower
				|| 'proxy-authorization' === $lower
				|| 'x-honeycomb-team' === $lower
				|| PrivacySanitizer::looks_sensitive_key( $lower )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether a URL points to a loopback interface (`localhost`, `127.0.0.0/8`, or `::1`).
	 *
	 * @param string $url Target endpoint URL.
	 * @return bool
	 */
	public static function is_loopback_url( string $url ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs in standalone worker without WordPress.
		$host = strtolower( trim( (string) parse_url( $url, PHP_URL_HOST ), '[] ' ) );

		if ( 'localhost' === $host || '::1' === $host ) {
			return true;
		}

		return 0 === strpos( $host, '127.' ) && false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
	}

	/**
	 * Send an HTTP POST request via cURL, falling back to PHP stream wrappers.
	 *
	 * @param string                $url     Destination URL.
	 * @param string                $body    JSON request body.
	 * @param array<string, string> $headers Request headers.
	 * @param float                 $timeout Request timeout in seconds.
	 * @return array{status_code: int, body: string, error: string}
	 */
	private static function send_http_post( string $url, string $body, array $headers, float $timeout ): array {
		$header_lines = [];
		foreach ( $headers as $name => $value ) {
			$header_lines[] = $name . ': ' . $value;
		}

		if ( function_exists( 'curl_init' ) ) {
			// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init,WordPress.WP.AlternativeFunctions.curl_curl_setopt_array,WordPress.WP.AlternativeFunctions.curl_curl_exec,WordPress.WP.AlternativeFunctions.curl_curl_getinfo,WordPress.WP.AlternativeFunctions.curl_curl_error,WordPress.WP.AlternativeFunctions.curl_curl_close -- Standalone worker runs without WordPress HTTP API.
			$ch = curl_init( $url );
			if ( false === $ch ) {
				return [
					'status_code' => 0,
					'body'        => '',
					'error'       => 'Failed to initialize cURL.',
				];
			}

			$timeout_ms = max( 100, (int) round( $timeout * 1000 ) );
			curl_setopt_array(
				$ch,
				[
					CURLOPT_POST              => true,
					CURLOPT_POSTFIELDS        => $body,
					CURLOPT_HTTPHEADER        => $header_lines,
					CURLOPT_RETURNTRANSFER    => true,
					CURLOPT_CONNECTTIMEOUT_MS => $timeout_ms,
					CURLOPT_TIMEOUT_MS        => $timeout_ms,
					CURLOPT_FOLLOWLOCATION    => false,
					CURLOPT_SSL_VERIFYPEER    => true,
					CURLOPT_SSL_VERIFYHOST    => 2,
				]
			);

			$result = curl_exec( $ch );
			$status = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
			$error  = curl_error( $ch );
			// phpcs:enable

			if ( false === $result ) {
				return [
					'status_code' => 0,
					'body'        => '',
					'error'       => '' !== $error ? $error : 'Unknown cURL error.',
				];
			}

			return [
				'status_code' => $status,
				'body'        => is_string( $result ) ? $result : '',
				'error'       => $error,
			];
		}

		$context = stream_context_create(
			[
				'http' => [
					'method'          => 'POST',
					'header'          => implode( "\r\n", $header_lines ),
					'content'         => $body,
					'timeout'         => $timeout,
					'ignore_errors'   => true,
					'follow_location' => 0,
				],
				'ssl'  => [
					'verify_peer'      => true,
					'verify_peer_name' => true,
				],
			]
		);

		$error_message = '';
		set_error_handler(
			static function ( int $errno, string $errstr ) use ( &$error_message ): bool {
				$error_message = $errstr;
				return true;
			}
		);

		$http_response_header = [];
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Standalone worker fallback when cURL is unavailable.
			$result = file_get_contents( $url, false, $context );
		} finally {
			restore_error_handler();
		}

		if ( false === $result ) {
			return [
				'status_code' => 0,
				'body'        => '',
				'error'       => '' !== $error_message ? $error_message : 'HTTP stream request failed.',
			];
		}

		$status = 0;
		if ( isset( $http_response_header[0] ) && 1 === preg_match( '#^HTTP/\S+\s+(\d{3})#', $http_response_header[0], $m ) ) {
			$status = (int) $m[1];
		}

		return [
			'status_code' => $status,
			'body'        => $result,
			'error'       => '',
		];
	}

	/**
	 * Group events by client + runtime environment fingerprint for compact OTLP batching.
	 *
	 * @param array<int, Event> $events Telemetry events.
	 * @return array<string, array{representative: Event, events: array<int, Event>}>
	 */
	private function group_by_resource( array $events ): array {
		$groups = [];
		foreach ( $events as $event ) {
			$key = md5( $event->client_id . '|' . (string) json_encode( $event->environment ) );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = [
					'representative' => $event,
					'events'         => [],
				];
			}
			$groups[ $key ]['events'][] = $event;
		}

		return $groups;
	}

	/**
	 * Map Event environment metadata (plus sanitized custom resource attributes) to OTLP attributes.
	 *
	 * Built-in SDK attributes take precedence over custom resource attributes on key conflict.
	 *
	 * @param Event $event Representative event.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_resource_attributes( Event $event ): array {
		$env = $event->environment;

		return self::encode_attributes(
			array_merge(
				$this->resource_attributes,
				[
					'service.name'                    => 'wp-cli',
					'service.version'                 => $env['wp_cli_version'],
					'service.instance.id'             => $event->client_id,
					'telemetry.sdk.name'              => 'wp-cli-telemetry',
					'telemetry.sdk.language'          => 'php',
					'telemetry.sdk.version'           => $env['telemetry_version'],
					'process.runtime.name'            => 'php',
					'process.runtime.version'         => $env['php_version'],
					'os.type'                         => strtolower( $env['os'] ),
					'host.arch'                       => $env['os_arch'],
					'wp_cli.install_type'             => $env['wp_cli_install_type'],
					'wp_cli.shell'                    => $env['shell'],
					'wp_cli.is_interactive'           => $env['is_interactive'],
					'wp_cli.ci.enabled'               => $env['is_ci'],
					'wp_cli.ci.provider'              => $env['ci_provider'],
					'wp_cli.container'                => $env['is_container'],
					'wp_cli.dev_environment'          => $env['dev_environment'],
					'wp_cli.packages.installed_count' => $env['installed_packages_count'],
					'wp_cli.packages.official'        => $env['official_packages'],
					'php.minor_version'               => $env['php_minor_version'],
					'php.sapi'                        => $env['php_sapi'],
					'php.memory_limit'                => $env['php_memory_limit'],
				]
			)
		);
	}

	/**
	 * Map command, WP-CLI config, and WordPress metadata to OTLP Span attributes.
	 *
	 * @param Event $event Telemetry event.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_span_attributes( Event $event ): array {
		$cmd = $event->command;
		$cfg = $event->config;
		$wp  = $event->wordpress;

		return self::encode_attributes(
			[
				'wp_cli.schema_version'            => $event->schema_version,
				'wp_cli.event.id'                  => $event->event_id,
				'wp_cli.event.name'                => $event->event_name,
				'wp_cli.command.name'              => $cmd['name'],
				'wp_cli.command.root'              => $cmd['root'],
				'wp_cli.command.origin'            => $cmd['origin'],
				'wp_cli.command.package'           => $cmd['package'],
				'wp_cli.command.positional_args'   => $cmd['positional_arg_count'],
				'wp_cli.command.flags'             => $cmd['flags'],
				'wp_cli.command.global_flags'      => $cmd['global_flags'],
				'wp_cli.command.output_format'     => $cmd['output_format'],
				'wp_cli.command.duration_ms'       => $cmd['duration_ms'],
				'wp_cli.command.peak_memory_mb'    => $cmd['peak_memory_mb'],
				'wp_cli.command.outcome'           => $cmd['outcome'],
				'wp_cli.command.failure_category'  => $cmd['failure_category'],
				'wp_cli.command.is_deprecated'     => $cmd['is_deprecated'],
				'wp_cli.command.deprecated_flags'  => $cmd['deprecated_flags'],
				'wp_cli.command.used_alias'        => $cmd['used_alias'],
				'wp_cli.command.autocorrect_used'  => $cmd['autocorrect_used'],
				'wp_cli.command.has_stdin'         => $cmd['has_stdin'],
				'wp_cli.command.is_prompted'       => $cmd['is_prompted'],
				'wp_cli.command.help_topic'        => $cmd['help_topic'],
				'wp_cli.command.remote_scheme'     => $cmd['remote_scheme'],
				'wp_cli.config.has_global_config'  => $cfg['has_global_config'],
				'wp_cli.config.has_project_config' => $cfg['has_project_config'],
				'wp_cli.config.has_system_config'  => $cfg['has_system_config'],
				'wp_cli.config.has_aliases'        => $cfg['has_aliases'],
				'wp_cli.config.alias_count'        => $cfg['alias_count'],
				'wp_cli.config.is_alias_used'      => $cfg['is_alias_used'],
				'wp_cli.config.skip_plugins'       => $cfg['skip_plugins'],
				'wp_cli.config.skip_themes'        => $cfg['skip_themes'],
				'wp_cli.config.skip_packages'      => $cfg['skip_packages'],
				'wp_cli.config.color'              => $cfg['color'],
				'wp_cli.config.quiet'              => $cfg['quiet'],
				'wp_cli.config.debug'              => $cfg['debug'],
				'wp_cli.config.allow_root'         => $cfg['allow_root'],
				'wp_cli.config.context'            => $cfg['context'],
				'wp_cli.config.require_count'      => $cfg['require_count'],
				'wp_cli.config.disabled_commands'  => $cfg['disabled_commands_count'],
				'wordpress.loaded'                 => $wp['loaded'],
				'wordpress.version'                => $wp['version'],
				'wordpress.is_multisite'           => $wp['is_multisite'],
				'wordpress.is_subdomain_install'   => $wp['is_subdomain_install'],
				'wordpress.db_type'                => $wp['db_type'],
				'wordpress.locale'                 => $wp['locale'],
				'wordpress.active_plugins_bucket'  => $wp['active_plugins_bucket'],
				'wordpress.site_count_bucket'      => $wp['site_count_bucket'],
			]
		);
	}

	/**
	 * Convert a PHP key-value map into OTLP JSON KeyValue objects (skipping nulls).
	 *
	 * @param array<string, mixed> $attributes Raw attributes map.
	 * @return array<int, array<string, mixed>>
	 */
	private static function encode_attributes( array $attributes ): array {
		$encoded = [];
		foreach ( $attributes as $key => $value ) {
			if ( null === $value ) {
				continue;
			}

			if ( is_bool( $value ) ) {
				$any = [ 'boolValue' => $value ];
			} elseif ( is_int( $value ) ) {
				$any = [ 'intValue' => (string) $value ];
			} elseif ( is_float( $value ) ) {
				$any = [ 'doubleValue' => $value ];
			} elseif ( is_array( $value ) ) {
				$items = [];
				foreach ( $value as $item ) {
					if ( is_string( $item ) ) {
						$items[] = [ 'stringValue' => $item ];
					} elseif ( is_int( $item ) ) {
						$items[] = [ 'intValue' => (string) $item ];
					} elseif ( is_bool( $item ) ) {
						$items[] = [ 'boolValue' => $item ];
					}
				}
				$any = [ 'arrayValue' => [ 'values' => $items ] ];
			} elseif ( is_string( $value ) ) {
				$any = [ 'stringValue' => $value ];
			} else {
				continue;
			}

			$encoded[] = [
				'key'   => $key,
				'value' => $any,
			];
		}

		return $encoded;
	}

	/**
	 * Derive a 32-character lowercase hex OTLP traceId from an event UUIDv4.
	 *
	 * @param string $event_id Event UUIDv4.
	 * @return string
	 */
	private static function event_id_to_trace_id( string $event_id ): string {
		$hex = strtolower( (string) preg_replace( '/[^0-9a-f]/i', '', $event_id ) );
		return 32 === strlen( $hex ) ? $hex : md5( $event_id );
	}

	/**
	 * Convert an ISO 8601 UTC timestamp to a decimal Unix nanosecond string.
	 *
	 * @param string $timestamp ISO 8601 UTC timestamp.
	 * @return string
	 */
	private static function timestamp_to_unix_nano( string $timestamp ): string {
		try {
			$dt = new \DateTimeImmutable( $timestamp );
			return $dt->format( 'U' ) . str_pad( $dt->format( 'u' ), 6, '0', STR_PAD_LEFT ) . '000';
		} catch ( \Throwable $e ) {
			return (string) time() . '000000000';
		}
	}

	/**
	 * Subtract a millisecond duration from a Unix nanosecond timestamp string.
	 *
	 * @param string $end_nano    End timestamp in Unix nanoseconds.
	 * @param int    $duration_ms Duration in milliseconds.
	 * @return string
	 */
	private static function subtract_ms_from_nano( string $end_nano, int $duration_ms ): string {
		if ( $duration_ms <= 0 || strlen( $end_nano ) <= 9 ) {
			return $end_nano;
		}

		$secs  = (int) substr( $end_nano, 0, -9 );
		$nanos = (int) substr( $end_nano, -9 );

		$delta_secs  = intdiv( $duration_ms, 1000 );
		$delta_nanos = ( $duration_ms % 1000 ) * 1000000;

		$secs  -= $delta_secs;
		$nanos -= $delta_nanos;
		if ( $nanos < 0 ) {
			--$secs;
			$nanos += 1000000000;
		}

		return max( 0, $secs ) . str_pad( (string) $nanos, 9, '0', STR_PAD_LEFT );
	}
}
