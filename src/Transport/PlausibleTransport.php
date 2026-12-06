<?php
/**
 * Plausible Analytics Events API transport.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\Http\HttpClientInterface;
use WP_CLI\Telemetry\Telemetry;

/**
 * Sends cookieless, privacy-focused custom events to Plausible Cloud or a self-hosted instance.
 */
final class PlausibleTransport implements TransportInterface {

	public const DEFAULT_HOST = 'https://plausible.io';

	/**
	 * Maximum custom properties supported by Plausible per event.
	 */
	private const MAX_PROPS = 30;

	/**
	 * Constructor.
	 *
	 * @param HttpClientInterface $http_client HTTP client.
	 * @param string              $domain      Site domain configured in Plausible (e.g. wp-cli.org).
	 * @param string              $host        Plausible server base URL.
	 * @param float               $timeout     HTTP timeout in seconds.
	 */
	public function __construct(
		private HttpClientInterface $http_client,
		private string $domain,
		private string $host = self::DEFAULT_HOST,
		private float $timeout = 2.0
	) {}

	/**
	 * Return transport name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'plausible';
	}

	/**
	 * Deliver events to Plausible's `/api/event` endpoint.
	 *
	 * @param array<int, Event> $events Events to deliver.
	 * @return TransportResult
	 */
	public function send( array $events ): TransportResult {
		if ( [] === $events ) {
			return new TransportResult( true, 0 );
		}

		if ( '' === $this->domain ) {
			return new TransportResult( false, 0, 0, '', 'Plausible transport requires a domain.' );
		}

		$url         = $this->build_request_url();
		$sent_total  = 0;
		$last_status = 0;
		$last_body   = '';

		foreach ( $events as $event ) {
			$payload = $this->format_single_event( $event );
			$body    = json_encode( $payload, JSON_UNESCAPED_SLASHES );
			if ( false === $body ) {
				return new TransportResult( false, $sent_total, $last_status, $last_body, 'Failed to JSON-encode Plausible payload.' );
			}

			$headers = [
				'Content-Type' => 'application/json',
				'User-Agent'   => sprintf(
					'wp-cli-telemetry/%s (%s; PHP/%s)',
					Telemetry::VERSION,
					$event->environment['os'],
					$event->environment['php_minor_version']
				),
			];

			$response    = $this->http_client->post( $url, $body, $headers, $this->timeout );
			$last_status = $response->status_code;
			$last_body   = $response->body;

			if ( ! $response->is_successful() ) {
				$error = '' !== $response->error
					? $response->error
					: sprintf( 'Plausible endpoint responded with status %d.', $response->status_code );

				return new TransportResult( false, $sent_total, $last_status, $last_body, $error );
			}

			++$sent_total;
		}

		return new TransportResult( true, $sent_total, $last_status, $last_body );
	}

	/**
	 * Format events for wire preview.
	 *
	 * @param array<int, Event> $events Events to format.
	 * @return array<string, mixed>
	 */
	public function format_payload( array $events ): array {
		if ( 1 === count( $events ) ) {
			return $this->format_single_event( $events[0] );
		}

		return [
			'requests' => array_map(
				fn ( Event $event ): array => $this->format_single_event( $event ),
				$events
			),
		];
	}

	/**
	 * Build the Plausible `/api/event` URL.
	 *
	 * @return string
	 */
	public function build_request_url(): string {
		$host = '' !== trim( $this->host ) ? rtrim( trim( $this->host ), '/' ) : self::DEFAULT_HOST;

		if ( str_ends_with( $host, '/api/event' ) ) {
			return $host;
		}

		return $host . '/api/event';
	}

	/**
	 * Format a single event for Plausible's Events API.
	 *
	 * @param Event $event Telemetry event.
	 * @return array<string, mixed>
	 */
	private function format_single_event( Event $event ): array {
		$command_slug = implode( '/', array_map( 'rawurlencode', explode( ' ', $event->command['name'] ) ) );

		$props = [];
		foreach ( $event->to_flat_properties() as $key => $value ) {
			if ( count( $props ) >= self::MAX_PROPS ) {
				break;
			}

			if ( is_bool( $value ) ) {
				$props[ $key ] = $value ? 'true' : 'false';
			} else {
				$str = (string) $value;
				if ( '' !== $str ) {
					$props[ $key ] = $str;
				}
			}
		}

		return [
			'domain' => $this->domain,
			'name'   => 'wp_cli_' . $event->event_name,
			'url'    => sprintf( 'https://%s/cli/%s', $this->domain, $command_slug ),
			'props'  => $props,
		];
	}
}
