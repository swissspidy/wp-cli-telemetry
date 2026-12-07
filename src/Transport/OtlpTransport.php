<?php
/**
 * OpenTelemetry Protocol (OTLP/HTTP JSON) transport.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\Http\HttpClientInterface;
use WP_CLI\Telemetry\PrivacySanitizer;
use WP_CLI\Telemetry\Telemetry;

/**
 * Exports anonymized WP-CLI telemetry events as standard OTLP/HTTP JSON
 * (`POST /v1/traces` or `POST /v1/logs`) with zero third-party SDK dependencies.
 *
 * Compatible with any OTLP/HTTP JSON collector or backend:
 * OpenTelemetry Collector, Grafana Cloud (Tempo / Loki), Axiom, Honeycomb,
 * SigNoz, ClickHouse, Datadog, or a reverse-proxy Worker.
 */
final class OtlpTransport implements TransportInterface {

	public const SIGNAL_TRACES = 'traces';
	public const SIGNAL_LOGS   = 'logs';

	/**
	 * Maximum events per OTLP batch request.
	 */
	private const BATCH_SIZE = 50;

	/**
	 * OTLP SpanKind::SPAN_KIND_INTERNAL.
	 */
	private const SPAN_KIND_INTERNAL = 1;

	/**
	 * OTLP StatusCode::STATUS_CODE_OK.
	 */
	private const STATUS_CODE_OK = 1;

	/**
	 * OTLP StatusCode::STATUS_CODE_ERROR.
	 */
	private const STATUS_CODE_ERROR = 2;

	/**
	 * OTLP SeverityNumber::SEVERITY_NUMBER_INFO.
	 */
	private const SEVERITY_INFO = 9;

	/**
	 * OTLP SeverityNumber::SEVERITY_NUMBER_ERROR.
	 */
	private const SEVERITY_ERROR = 17;

	/**
	 * HTTP client.
	 *
	 * @var HttpClientInterface
	 */
	private $http_client;

	/**
	 * OTLP endpoint URL.
	 *
	 * @var string
	 */
	private $endpoint;

	/**
	 * OTLP signal type ("traces" or "logs").
	 *
	 * @var string
	 */
	private $signal;

	/**
	 * Additional OTLP headers.
	 *
	 * @var array<string, string>
	 */
	private $headers;

	/**
	 * Optional bearer token fallback when Authorization header is unset.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * HTTP timeout in seconds.
	 *
	 * @var float
	 */
	private $timeout;

	/**
	 * Whether endpoint already includes the exact signal path.
	 *
	 * @var bool
	 */
	private $endpoint_is_signal_specific;

	/**
	 * Sanitized custom OpenTelemetry resource attributes.
	 *
	 * @var array<string, string>
	 */
	private $resource_attributes;

	/**
	 * Constructor.
	 *
	 * @param HttpClientInterface   $http_client                 HTTP client.
	 * @param string                $endpoint                    OTLP endpoint URL.
	 * @param string                $signal                      OTLP signal type ("traces" or "logs").
	 * @param array<string, string> $headers                     Additional OTLP headers (e.g. from OTEL_EXPORTER_OTLP_HEADERS).
	 * @param string                $api_key                     Optional bearer token fallback when Authorization header is unset.
	 * @param float                 $timeout                     HTTP timeout in seconds.
	 * @param bool                  $endpoint_is_signal_specific Whether endpoint already includes the exact signal path.
	 * @param array<string, string> $resource_attributes         Additional sanitized OTel resource attributes (e.g. from OTEL_RESOURCE_ATTRIBUTES).
	 */
	public function __construct(
		HttpClientInterface $http_client,
		string $endpoint,
		string $signal = self::SIGNAL_TRACES,
		array $headers = [],
		string $api_key = '',
		float $timeout = 2.0,
		bool $endpoint_is_signal_specific = false,
		array $resource_attributes = []
	) {
		$this->http_client                 = $http_client;
		$this->endpoint                    = $endpoint;
		$this->signal                      = $signal;
		$this->headers                     = $headers;
		$this->api_key                     = $api_key;
		$this->timeout                     = $timeout;
		$this->endpoint_is_signal_specific = $endpoint_is_signal_specific;
		$this->resource_attributes         = PrivacySanitizer::sanitize_resource_attributes( $resource_attributes );
	}

	/**
	 * Return transport name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'otlp';
	}

	/**
	 * Deliver events as OTLP/HTTP JSON batches.
	 *
	 * @param array<int, Event> $events Events to deliver.
	 * @return TransportResult
	 */
	public function send( array $events ): TransportResult {
		if ( [] === $events ) {
			return new TransportResult( true, 0 );
		}

		if ( '' === trim( $this->endpoint ) ) {
			return new TransportResult( false, 0, 0, '', 'OTLP endpoint is not configured.' );
		}

		$url = $this->build_request_url();
		if ( self::is_insecure_credentialed_request( $url, $this->headers, $this->api_key ) ) {
			return new TransportResult(
				false,
				0,
				0,
				'',
				'Refusing to send OTLP credentials over unencrypted HTTP. Use HTTPS or a credential-free local collector.'
			);
		}

		$headers     = $this->build_request_headers();
		$sent_total  = 0;
		$last_status = 0;
		$last_body   = '';
		$chunks      = array_chunk( $events, self::BATCH_SIZE );

		foreach ( $chunks as $chunk ) {
			$body = json_encode( $this->format_payload( $chunk ), JSON_UNESCAPED_SLASHES );
			if ( false === $body ) {
				return new TransportResult( false, $sent_total, $last_status, $last_body, 'Failed to JSON-encode OTLP payload.' );
			}

			$response    = $this->http_client->post( $url, $body, $headers, $this->timeout );
			$last_status = $response->status_code;
			$last_body   = $response->body;

			if ( ! $response->is_successful() ) {
				$error = '' !== $response->error
					? $response->error
					: sprintf( 'OTLP endpoint responded with status %d.', $response->status_code );

				return new TransportResult( false, $sent_total, $last_status, $last_body, $error );
			}

			$sent_total += count( $chunk );
		}

		return new TransportResult( true, $sent_total, $last_status, $last_body );
	}

	/**
	 * Format events into an OTLP/HTTP JSON ExportTraceServiceRequest or ExportLogsServiceRequest.
	 *
	 * @param array<int, Event> $events Events to format.
	 * @return array<string, mixed>
	 */
	public function format_payload( array $events ): array {
		if ( self::SIGNAL_LOGS === $this->signal ) {
			return $this->format_logs_payload( $events );
		}

		return $this->format_traces_payload( $events );
	}

	/**
	 * Resolve the final OTLP/HTTP URL following OpenTelemetry signal path conventions.
	 *
	 * @return string
	 */
	public function build_request_url(): string {
		$trimmed = rtrim( trim( $this->endpoint ), '/' );
		if ( '' === $trimmed ) {
			return '';
		}

		$signal_suffix = self::SIGNAL_LOGS === $this->signal ? '/v1/logs' : '/v1/traces';

		if (
			$this->endpoint_is_signal_specific
			|| '/v1/traces' === substr( $trimmed, -10 )
			|| '/v1/logs' === substr( $trimmed, -8 )
		) {
			return $trimmed;
		}

		return $trimmed . $signal_suffix;
	}

	/**
	 * Parse an OpenTelemetry `OTEL_EXPORTER_OTLP_HEADERS` comma-separated header string
	 * (`key1=value1,key2=value2`, URL-decoded per W3C Baggage / OTel specification).
	 *
	 * @param string $raw Raw comma-separated header string.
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
	 * Determine whether sending credentials or custom headers to the given URL would transmit them over plaintext HTTP.
	 *
	 * Rejects `http://` destinations whenever a bearer `api_key`, embedded URL credentials,
	 * sensitive/authentication headers, or any custom header on a non-loopback `http://` host
	 * are configured (while keeping HTTPS and credential-free loopback collectors allowed).
	 *
	 * @param string                $url     Target endpoint URL.
	 * @param array<string, string> $headers Custom OTLP headers.
	 * @param string                $api_key Optional bearer API key.
	 * @return bool
	 */
	public static function is_insecure_credentialed_request( string $url, array $headers, string $api_key ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs in standalone worker without WordPress.
		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		if ( 'http' !== $scheme ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Runs in standalone worker without WordPress.
		if ( '' !== (string) parse_url( $url, PHP_URL_USER ) || '' !== (string) parse_url( $url, PHP_URL_PASS ) ) {
			return true;
		}

		if ( '' !== trim( $api_key ) ) {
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
	 * Build outgoing HTTP headers combining OTLP defaults, custom headers, and optional bearer token.
	 *
	 * @return array<string, string>
	 */
	private function build_request_headers(): array {
		$headers = [
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
			'User-Agent'   => 'wp-cli-telemetry/' . Telemetry::VERSION,
		];

		$has_authorization = false;
		foreach ( $this->headers as $name => $value ) {
			if ( 'authorization' === strtolower( $name ) ) {
				$has_authorization = true;
			}
			$headers[ $name ] = $value;
		}

		if ( ! $has_authorization && '' !== $this->api_key ) {
			$headers['Authorization'] = 'Bearer ' . $this->api_key;
		}

		return $headers;
	}

	/**
	 * Build an OTLP ExportTraceServiceRequest (`resourceSpans`).
	 *
	 * @param array<int, Event> $events Telemetry events.
	 * @return array<string, mixed>
	 */
	private function format_traces_payload( array $events ): array {
		$groups = $this->group_by_resource( $events );

		$resource_spans = [];
		foreach ( $groups as $group ) {
			$spans = [];
			foreach ( $group['events'] as $event ) {
				$end_ns   = $this->timestamp_to_unix_nano( $event->timestamp );
				$start_ns = $this->subtract_milliseconds_from_nano( $end_ns, $event->command['duration_ms'] );
				$is_error = 'error' === $event->command['outcome'];

				$spans[] = [
					'traceId'           => $this->event_id_to_trace_id( $event->event_id ),
					'spanId'            => bin2hex( random_bytes( 8 ) ),
					'name'              => 'wp ' . $event->command['name'],
					'kind'              => self::SPAN_KIND_INTERNAL,
					'startTimeUnixNano' => $start_ns,
					'endTimeUnixNano'   => $end_ns,
					'attributes'        => $this->build_signal_attributes( $event ),
					'status'            => [
						'code' => $is_error ? self::STATUS_CODE_ERROR : self::STATUS_CODE_OK,
					],
				];
			}

			$resource_spans[] = [
				'resource'   => [
					'attributes' => $group['resource_attributes'],
				],
				'scopeSpans' => [
					[
						'scope' => [
							'name'    => 'swissspidy/wp-cli-telemetry',
							'version' => Telemetry::VERSION,
						],
						'spans' => $spans,
					],
				],
			];
		}

		return [
			'resourceSpans' => $resource_spans,
		];
	}

	/**
	 * Build an OTLP ExportLogsServiceRequest (`resourceLogs`).
	 *
	 * @param array<int, Event> $events Telemetry events.
	 * @return array<string, mixed>
	 */
	private function format_logs_payload( array $events ): array {
		$groups = $this->group_by_resource( $events );

		$resource_logs = [];
		foreach ( $groups as $group ) {
			$log_records = [];
			foreach ( $group['events'] as $event ) {
				$time_ns  = $this->timestamp_to_unix_nano( $event->timestamp );
				$is_error = 'error' === $event->command['outcome'];

				$log_records[] = [
					'timeUnixNano'         => $time_ns,
					'observedTimeUnixNano' => $time_ns,
					'severityNumber'       => $is_error ? self::SEVERITY_ERROR : self::SEVERITY_INFO,
					'severityText'         => $is_error ? 'ERROR' : 'INFO',
					'eventName'            => 'wp_cli.' . $event->event_name,
					'body'                 => [
						'stringValue' => 'wp ' . $event->command['name'],
					],
					'attributes'           => $this->build_signal_attributes( $event ),
				];
			}

			$resource_logs[] = [
				'resource'  => [
					'attributes' => $group['resource_attributes'],
				],
				'scopeLogs' => [
					[
						'scope'      => [
							'name'    => 'swissspidy/wp-cli-telemetry',
							'version' => Telemetry::VERSION,
						],
						'logRecords' => $log_records,
					],
				],
			];
		}

		return [
			'resourceLogs' => $resource_logs,
		];
	}

	/**
	 * Group events sharing identical OTel resource attributes to keep batched payloads compact.
	 *
	 * @param array<int, Event> $events Telemetry events.
	 * @return array<string, array{resource_attributes: array<int, array<string, mixed>>, events: array<int, Event>}>
	 */
	private function group_by_resource( array $events ): array {
		$groups = [];

		foreach ( $events as $event ) {
			$resource_attrs = $this->build_resource_attributes( $event );
			$key            = md5( (string) json_encode( $resource_attrs ) );

			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = [
					'resource_attributes' => $resource_attrs,
					'events'              => [],
				];
			}

			$groups[ $key ]['events'][] = $event;
		}

		return $groups;
	}

	/**
	 * Map environment metadata to OpenTelemetry Resource Attributes following semantic conventions.
	 *
	 * @param Event $event Telemetry event.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_resource_attributes( Event $event ): array {
		$env = $event->environment;

		$raw = array_merge(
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
		);

		return $this->encode_attributes( $raw );
	}

	/**
	 * Map command, WP-CLI config, and WordPress metadata to OTLP Span/Log attributes.
	 *
	 * @param Event $event Telemetry event.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_signal_attributes( Event $event ): array {
		$cmd = $event->command;
		$cfg = $event->config;
		$wp  = $event->wordpress;

		$raw = [
			'wp_cli.schema_version'            => $event->schema_version,
			'wp_cli.event.id'                  => $event->event_id,
			'wp_cli.event.name'                => $event->event_name,
			'wp_cli.command.name'              => $cmd['name'],
			'wp_cli.command.root'              => $cmd['root'],
			'wp_cli.command.origin'            => $cmd['origin'],
			'wp_cli.command.positional_args'   => $cmd['positional_arg_count'],
			'wp_cli.command.flags'             => $cmd['flags'],
			'wp_cli.command.global_flags'      => $cmd['global_flags'],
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
		];

		if ( null !== $cmd['package'] ) {
			$raw['wp_cli.command.package'] = $cmd['package'];
		}

		if ( null !== $cmd['output_format'] ) {
			$raw['wp_cli.command.output_format'] = $cmd['output_format'];
		}

		if ( null !== $cmd['help_topic'] ) {
			$raw['wp_cli.command.help_topic'] = $cmd['help_topic'];
		}

		if ( null !== $cmd['remote_scheme'] ) {
			$raw['wp_cli.command.remote_scheme'] = $cmd['remote_scheme'];
		}

		if ( null !== $wp['version'] ) {
			$raw['wordpress.version'] = $wp['version'];
		}

		if ( null !== $wp['is_multisite'] ) {
			$raw['wordpress.is_multisite'] = $wp['is_multisite'];
		}

		if ( null !== $wp['is_subdomain_install'] ) {
			$raw['wordpress.is_subdomain_install'] = $wp['is_subdomain_install'];
		}

		if ( null !== $wp['db_type'] ) {
			$raw['wordpress.db_type'] = $wp['db_type'];
		}

		if ( null !== $wp['locale'] ) {
			$raw['wordpress.locale'] = $wp['locale'];
		}

		if ( null !== $wp['active_plugins_bucket'] ) {
			$raw['wordpress.active_plugins_bucket'] = $wp['active_plugins_bucket'];
		}

		if ( null !== $wp['site_count_bucket'] ) {
			$raw['wordpress.site_count_bucket'] = $wp['site_count_bucket'];
		}

		return $this->encode_attributes( $raw );
	}

	/**
	 * Convert a PHP key-value map into OTLP JSON KeyValue objects.
	 *
	 * @param array<string, mixed> $attributes Raw attributes map.
	 * @return array<int, array<string, mixed>>
	 */
	private function encode_attributes( array $attributes ): array {
		$encoded = [];

		foreach ( $attributes as $key => $value ) {
			if ( is_bool( $value ) ) {
				$encoded[] = [
					'key'   => $key,
					'value' => [ 'boolValue' => $value ],
				];
			} elseif ( is_int( $value ) ) {
				// OTLP protobuf-JSON encodes int64 values as decimal strings.
				$encoded[] = [
					'key'   => $key,
					'value' => [ 'intValue' => (string) $value ],
				];
			} elseif ( is_float( $value ) ) {
				$encoded[] = [
					'key'   => $key,
					'value' => [ 'doubleValue' => $value ],
				];
			} elseif ( is_array( $value ) ) {
				$items = [];
				foreach ( $value as $item ) {
					if ( is_scalar( $item ) ) {
						$items[] = [ 'stringValue' => (string) $item ];
					}
				}
				$encoded[] = [
					'key'   => $key,
					'value' => [
						'arrayValue' => [
							'values' => $items,
						],
					],
				];
			} elseif ( is_string( $value ) ) {
				$encoded[] = [
					'key'   => $key,
					'value' => [ 'stringValue' => $value ],
				];
			}
		}

		return $encoded;
	}

	/**
	 * Derive a 32-char lowercase hex OTel traceId from a UUIDv4 event ID.
	 *
	 * @param string $event_id UUIDv4 event ID.
	 * @return string
	 */
	private function event_id_to_trace_id( string $event_id ): string {
		$hex = strtolower( str_replace( '-', '', $event_id ) );
		if ( 1 === preg_match( '/^[0-9a-f]{32}$/', $hex ) && str_repeat( '0', 32 ) !== $hex ) {
			return $hex;
		}

		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Convert an ISO 8601 UTC timestamp into a Unix epoch nanosecond decimal string.
	 *
	 * @param string $timestamp ISO 8601 timestamp.
	 * @return string
	 */
	private function timestamp_to_unix_nano( string $timestamp ): string {
		try {
			$dt = new \DateTimeImmutable( $timestamp );
		} catch ( \Exception $e ) {
			$dt = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		}

		return $dt->format( 'U' ) . $dt->format( 'u' ) . '000';
	}

	/**
	 * Subtract a duration in milliseconds from a Unix nanosecond string safely.
	 *
	 * @param string $end_nano    End timestamp in Unix nanoseconds.
	 * @param int    $duration_ms Duration in milliseconds.
	 * @return string
	 */
	private function subtract_milliseconds_from_nano( string $end_nano, int $duration_ms ): string {
		if ( $duration_ms <= 0 ) {
			return $end_nano;
		}

		$end_int   = (int) $end_nano;
		$delta_ns  = $duration_ms * 1000000;
		$start_int = max( 0, $end_int - $delta_ns );

		return (string) $start_int;
	}
}
