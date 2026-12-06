<?php
/**
 * PostHog Capture & Batch API transport.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\Http\HttpClientInterface;
use WP_CLI\Telemetry\Telemetry;

/**
 * Sends anonymous telemetry events to PostHog Cloud (US/EU) or a self-hosted PostHog instance.
 *
 * Sets `$process_person_profile => false` so events are captured anonymously without
 * creating person profiles.
 */
final class PostHogTransport implements TransportInterface {

	public const DEFAULT_HOST = 'https://us.i.posthog.com';

	/**
	 * Maximum events per PostHog `/batch/` request.
	 */
	private const BATCH_SIZE = 50;

	/**
	 * Constructor.
	 *
	 * @param HttpClientInterface $http_client HTTP client.
	 * @param string              $api_key     PostHog Project API key (e.g. phc_...).
	 * @param string              $host        PostHog ingestion host (US, EU, or self-hosted).
	 * @param float               $timeout     HTTP timeout in seconds.
	 */
	public function __construct(
		private HttpClientInterface $http_client,
		private string $api_key,
		private string $host = self::DEFAULT_HOST,
		private float $timeout = 2.0
	) {}

	/**
	 * Return transport name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'posthog';
	}

	/**
	 * Deliver events to PostHog via `/batch/`.
	 *
	 * @param array<int, Event> $events Events to deliver.
	 * @return TransportResult
	 */
	public function send( array $events ): TransportResult {
		if ( [] === $events ) {
			return new TransportResult( true, 0 );
		}

		if ( '' === $this->api_key ) {
			return new TransportResult( false, 0, 0, '', 'PostHog transport requires an api_key (project token).' );
		}

		$url     = $this->build_request_url();
		$headers = [
			'Content-Type' => 'application/json',
			'User-Agent'   => 'wp-cli-telemetry/' . Telemetry::VERSION,
		];

		$sent_total  = 0;
		$last_status = 0;
		$last_body   = '';
		$chunks      = array_chunk( $events, self::BATCH_SIZE );

		foreach ( $chunks as $chunk ) {
			$body = json_encode( $this->format_payload( $chunk ), JSON_UNESCAPED_SLASHES );
			if ( false === $body ) {
				return new TransportResult( false, $sent_total, $last_status, $last_body, 'Failed to JSON-encode PostHog payload.' );
			}

			$response    = $this->http_client->post( $url, $body, $headers, $this->timeout );
			$last_status = $response->status_code;
			$last_body   = $response->body;

			if ( ! $response->is_successful() ) {
				$error = '' !== $response->error
					? $response->error
					: sprintf( 'PostHog endpoint responded with status %d.', $response->status_code );

				return new TransportResult( false, $sent_total, $last_status, $last_body, $error );
			}

			$sent_total += count( $chunk );
		}

		return new TransportResult( true, $sent_total, $last_status, $last_body );
	}

	/**
	 * Format events into PostHog's `/batch/` JSON payload.
	 *
	 * @param array<int, Event> $events Events to format.
	 * @return array<string, mixed>
	 */
	public function format_payload( array $events ): array {
		$batch = [];

		foreach ( $events as $event ) {
			$properties = array_merge(
				[
					'$process_person_profile' => false,
					'$lib'                    => 'wp-cli-telemetry',
					'$lib_version'            => Telemetry::VERSION,
				],
				$event->to_flat_properties()
			);

			$batch[] = [
				'event'       => 'wp_cli_' . $event->event_name,
				'distinct_id' => $event->client_id,
				'timestamp'   => $event->timestamp,
				'uuid'        => $event->event_id,
				'properties'  => $properties,
			];
		}

		return [
			'api_key' => $this->api_key,
			'batch'   => $batch,
		];
	}

	/**
	 * Build the PostHog batch ingestion URL.
	 *
	 * @return string
	 */
	public function build_request_url(): string {
		$host = '' !== trim( $this->host ) ? rtrim( trim( $this->host ), '/' ) : self::DEFAULT_HOST;

		if ( str_ends_with( $host, '/batch' ) || str_ends_with( $host, '/i/v0/e' ) ) {
			return $host . '/';
		}

		return $host . '/batch/';
	}
}
