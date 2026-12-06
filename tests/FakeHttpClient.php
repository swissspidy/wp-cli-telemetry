<?php
/**
 * Fake HTTP client for unit testing telemetry transports.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests;

use WP_CLI\Telemetry\Http\HttpClientInterface;
use WP_CLI\Telemetry\Http\HttpResponse;

/**
 * Records outgoing POST requests and replays preconfigured HttpResponse objects.
 */
final class FakeHttpClient implements HttpClientInterface {

	/**
	 * Recorded requests.
	 *
	 * @var array<int, array{url: string, body: string, headers: array<string, string>, timeout: float}>
	 */
	public array $requests = [];

	/**
	 * Queue of responses to return for subsequent requests.
	 *
	 * @var array<int, HttpResponse>
	 */
	private array $responses;

	/**
	 * Constructor.
	 *
	 * @param array<int, HttpResponse> $responses Preconfigured responses.
	 */
	public function __construct( array $responses = [] ) {
		$this->responses = array_values( $responses );
	}

	/**
	 * Record a POST request and return the next queued response (or 204 if empty).
	 *
	 * @param string                $url     Destination URL.
	 * @param string                $body    Raw request payload.
	 * @param array<string, string> $headers Request headers.
	 * @param float                 $timeout Request timeout.
	 * @return HttpResponse
	 */
	public function post( string $url, string $body, array $headers = [], float $timeout = 2.0 ): HttpResponse {
		$this->requests[] = [
			'url'     => $url,
			'body'    => $body,
			'headers' => $headers,
			'timeout' => $timeout,
		];

		if ( [] !== $this->responses ) {
			return array_shift( $this->responses );
		}

		return new HttpResponse( 204 );
	}
}
