<?php
/**
 * Google Analytics 4 (GA4) Measurement Protocol v2 transport.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\Http\HttpClientInterface;
use WP_CLI\Telemetry\Telemetry;

/**
 * Sends telemetry events to Google Analytics 4 via the Measurement Protocol v2 API.
 *
 * Automatically enforces GA4 limits:
 * - Up to 25 events per HTTP request
 * - Up to 25 parameters per event (prioritizing core CLI dimensions)
 * - Event names <= 40 chars, snake_case
 * - String parameter values <= 100 chars
 * - Includes `engagement_time_msec` so GA4 counts active users and sessions
 */
final class GoogleAnalyticsTransport implements TransportInterface {

	public const DEFAULT_ENDPOINT = 'https://www.google-analytics.com/mp/collect';
	public const DEBUG_ENDPOINT   = 'https://www.google-analytics.com/debug/mp/collect';

	/**
	 * GA4 Measurement Protocol allows at most 25 events per request.
	 */
	private const MAX_EVENTS_PER_REQUEST = 25;

	/**
	 * GA4 Measurement Protocol allows at most 25 custom parameters per event.
	 */
	private const MAX_PARAMS_PER_EVENT = 25;

	/**
	 * GA4 string parameter value character limit.
	 */
	private const MAX_PARAM_VALUE_LENGTH = 100;

	/**
	 * Ordered list of prioritized parameters to stay within GA4's 25-param limit.
	 *
	 * @var array<int, string>
	 */
	private const PRIORITY_PARAMS = [
		'command',
		'command_root',
		'command_type',
		'positional_arg_count',
		'flags',
		'global_flags',
		'output_format',
		'duration_ms',
		'outcome',
		'remote_scheme',
		'wp_cli_version',
		'wp_cli_install_type',
		'php_version',
		'php_minor_version',
		'php_memory_limit',
		'os',
		'os_arch',
		'shell',
		'is_interactive',
		'is_ci',
		'ci_provider',
		'dev_environment',
		'wp_loaded',
		'wp_version',
	];

	/**
	 * Constructor.
	 *
	 * @param HttpClientInterface $http_client    HTTP client.
	 * @param string              $measurement_id GA4 Measurement ID (e.g. G-XXXXXXXXXX).
	 * @param string              $api_secret     GA4 Measurement Protocol API secret.
	 * @param bool                $debug          Use GA4 validation endpoint (/debug/mp/collect).
	 * @param string              $endpoint       Optional custom endpoint override.
	 * @param float               $timeout        HTTP timeout in seconds.
	 */
	public function __construct(
		private HttpClientInterface $http_client,
		private string $measurement_id,
		private string $api_secret,
		private bool $debug = false,
		private string $endpoint = '',
		private float $timeout = 2.0
	) {}

	/**
	 * Return transport name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'ga4';
	}

	/**
	 * Deliver events to GA4 Measurement Protocol.
	 *
	 * @param array<int, Event> $events Events to deliver.
	 * @return TransportResult
	 */
	public function send( array $events ): TransportResult {
		if ( [] === $events ) {
			return new TransportResult( true, 0 );
		}

		if ( '' === $this->measurement_id || '' === $this->api_secret ) {
			return new TransportResult(
				false,
				0,
				0,
				'',
				'GA4 transport requires both measurement_id and api_secret.'
			);
		}

		$url     = $this->build_request_url();
		$headers = [
			'Content-Type' => 'application/json',
			'User-Agent'   => 'wp-cli-telemetry/' . Telemetry::VERSION,
		];

		// Group events by client_id since GA4 payloads are scoped to a single client_id.
		$grouped = [];
		foreach ( $events as $event ) {
			$grouped[ $event->client_id ][] = $event;
		}

		$sent_total  = 0;
		$last_status = 0;
		$last_body   = '';

		foreach ( $grouped as $client_events ) {
			$chunks = array_chunk( $client_events, self::MAX_EVENTS_PER_REQUEST );

			foreach ( $chunks as $chunk ) {
				$payload = $this->format_payload( $chunk );
				$body    = json_encode( $payload, JSON_UNESCAPED_SLASHES );
				if ( false === $body ) {
					return new TransportResult( false, $sent_total, $last_status, $last_body, 'Failed to JSON-encode GA4 payload.' );
				}

				$response    = $this->http_client->post( $url, $body, $headers, $this->timeout );
				$last_status = $response->status_code;
				$last_body   = $response->body;

				if ( ! $response->is_successful() ) {
					$error = '' !== $response->error
						? $response->error
						: sprintf( 'GA4 endpoint responded with status %d.', $response->status_code );

					return new TransportResult( false, $sent_total, $last_status, $last_body, $error );
				}

				if ( $this->debug ) {
					$validation_error = $this->extract_debug_validation_errors( $response->body );
					if ( '' !== $validation_error ) {
						return new TransportResult( false, $sent_total, $last_status, $last_body, $validation_error );
					}
				}

				$sent_total += count( $chunk );
			}
		}

		return new TransportResult( true, $sent_total, $last_status, $last_body );
	}

	/**
	 * Format events into a GA4 Measurement Protocol JSON payload.
	 *
	 * @param array<int, Event> $events Events to format (assumes shared client_id or uses first event's client_id).
	 * @return array<string, mixed>
	 */
	public function format_payload( array $events ): array {
		$client_id = [] !== $events ? $events[0]->client_id : Event::generate_uuid_v4();

		$ga_events = [];
		foreach ( $events as $event ) {
			$ga_events[] = [
				'name'   => $this->map_event_name( $event->event_name ),
				'params' => $this->build_event_params( $event ),
			];
		}

		$payload = [
			'client_id' => $client_id,
			'events'    => $ga_events,
		];

		if ( [] !== $events ) {
			$micros = $this->timestamp_to_micros( $events[0]->timestamp );
			if ( null !== $micros ) {
				$payload['timestamp_micros'] = $micros;
			}
		}

		return $payload;
	}

	/**
	 * Build the GA4 endpoint URL with measurement_id and api_secret query parameters.
	 *
	 * @return string
	 */
	public function build_request_url(): string {
		$base = '' !== $this->endpoint
			? $this->endpoint
			: ( $this->debug ? self::DEBUG_ENDPOINT : self::DEFAULT_ENDPOINT );

		$separator = str_contains( $base, '?' ) ? '&' : '?';

		return $base . $separator . http_build_query(
			[
				'measurement_id' => $this->measurement_id,
				'api_secret'     => $this->api_secret,
			],
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Map internal event names to GA4-compliant snake_case names (<= 40 chars).
	 *
	 * @param string $event_name Internal event name.
	 * @return string
	 */
	private function map_event_name( string $event_name ): string {
		return match ( $event_name ) {
			Event::NAME_COMMAND_EXECUTED        => 'wp_cli_command',
			Event::NAME_REMOTE_COMMAND_EXECUTED => 'wp_cli_remote_command',
			Event::NAME_TELEMETRY_TEST          => 'wp_cli_telemetry_test',
			default                             => substr(
				'wp_cli_' . (string) preg_replace( '/[^a-zA-Z0-9_]/', '_', $event_name ),
				0,
				40
			),
		};
	}

	/**
	 * Build a GA4-compliant params map (max 25 params, scalars only, strings <= 100 chars).
	 *
	 * @param Event $event Telemetry event.
	 * @return array<string, int|float|string>
	 */
	private function build_event_params( Event $event ): array {
		$flat = $event->to_flat_properties();

		// GA4 requires engagement_time_msec > 0 to report active users properly.
		$params = [
			'engagement_time_msec' => max( 1, $event->command['duration_ms'] ),
		];

		foreach ( self::PRIORITY_PARAMS as $key ) {
			if ( count( $params ) >= self::MAX_PARAMS_PER_EVENT ) {
				break;
			}

			if ( ! array_key_exists( $key, $flat ) ) {
				continue;
			}

			$value = $flat[ $key ];
			if ( is_bool( $value ) ) {
				$params[ $key ] = $value ? 1 : 0;
			} elseif ( is_int( $value ) || is_float( $value ) ) {
				$params[ $key ] = $value;
			} else {
				$str_value = (string) $value;
				if ( '' !== $str_value ) {
					$params[ $key ] = substr( $str_value, 0, self::MAX_PARAM_VALUE_LENGTH );
				}
			}
		}

		return $params;
	}

	/**
	 * Convert an ISO 8601 timestamp to Unix epoch microseconds as a string.
	 *
	 * @param string $timestamp ISO 8601 timestamp.
	 * @return string|null
	 */
	private function timestamp_to_micros( string $timestamp ): ?string {
		try {
			$dt = new \DateTimeImmutable( $timestamp );
		} catch ( \Exception ) {
			return null;
		}

		return $dt->format( 'U' ) . $dt->format( 'u' );
	}

	/**
	 * Inspect GA4 `/debug/mp/collect` response body for validation messages.
	 *
	 * @param string $body Response JSON body.
	 * @return string Empty string if valid, otherwise human-readable validation errors.
	 */
	private function extract_debug_validation_errors( string $body ): string {
		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) || empty( $decoded['validationMessages'] ) || ! is_array( $decoded['validationMessages'] ) ) {
			return '';
		}

		$messages = [];
		foreach ( $decoded['validationMessages'] as $item ) {
			if ( is_array( $item ) && isset( $item['description'] ) && is_string( $item['description'] ) ) {
				$messages[] = $item['description'];
			}
		}

		return [] !== $messages ? 'GA4 validation failed: ' . implode( '; ', $messages ) : '';
	}
}
