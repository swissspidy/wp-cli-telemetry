<?php
/**
 * Standard JSON HTTP webhook/collector transport.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\Http\HttpClientInterface;
use WP_CLI\Telemetry\Telemetry;

/**
 * Sends batched JSON event payloads to any HTTP(S) collector endpoint
 * (e.g. a Cloudflare Worker, ClickHouse proxy, or custom ingestion API).
 */
final class HttpTransport implements TransportInterface {

	/**
	 * Maximum events per HTTP batch request.
	 */
	private const BATCH_SIZE = 50;

	/**
	 * Constructor.
	 *
	 * @param HttpClientInterface $http_client HTTP client.
	 * @param string              $endpoint    Destination HTTPS endpoint URL.
	 * @param string              $api_key     Optional bearer token for Authorization header.
	 * @param float               $timeout     HTTP timeout in seconds.
	 */
	public function __construct(
		private HttpClientInterface $http_client,
		private string $endpoint,
		private string $api_key = '',
		private float $timeout = 2.0
	) {}

	/**
	 * Return transport name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'http';
	}

	/**
	 * Send events in batches to the configured HTTP endpoint.
	 *
	 * @param array<int, Event> $events Events to deliver.
	 * @return TransportResult
	 */
	public function send( array $events ): TransportResult {
		if ( [] === $events ) {
			return new TransportResult( true, 0 );
		}

		if ( '' === $this->endpoint ) {
			return new TransportResult( false, 0, 0, '', 'HTTP telemetry endpoint is not configured.' );
		}

		$headers = [
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
			'User-Agent'   => 'wp-cli-telemetry/' . Telemetry::VERSION,
		];

		if ( '' !== $this->api_key ) {
			$headers['Authorization'] = 'Bearer ' . $this->api_key;
		}

		$sent_total  = 0;
		$last_status = 0;
		$last_body   = '';
		$chunks      = array_chunk( $events, self::BATCH_SIZE );

		foreach ( $chunks as $chunk ) {
			$body = json_encode( $this->format_payload( $chunk ), JSON_UNESCAPED_SLASHES );
			if ( false === $body ) {
				return new TransportResult( false, $sent_total, $last_status, $last_body, 'Failed to JSON-encode payload.' );
			}

			$response    = $this->http_client->post( $this->endpoint, $body, $headers, $this->timeout );
			$last_status = $response->status_code;
			$last_body   = $response->body;

			if ( ! $response->is_successful() ) {
				$error = '' !== $response->error
					? $response->error
					: sprintf( 'HTTP endpoint responded with status %d.', $response->status_code );

				return new TransportResult( false, $sent_total, $last_status, $last_body, $error );
			}

			$sent_total += count( $chunk );
		}

		return new TransportResult( true, $sent_total, $last_status, $last_body );
	}

	/**
	 * Format events into the standard JSON batch envelope.
	 *
	 * @param array<int, Event> $events Events to format.
	 * @return array<string, mixed>
	 */
	public function format_payload( array $events ): array {
		return [
			'schema_version' => Event::SCHEMA_VERSION,
			'events'         => array_map(
				static fn ( Event $event ): array => $event->to_array(),
				$events
			),
		];
	}
}
