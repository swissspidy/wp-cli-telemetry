<?php
/**
 * Minimal HTTP client interface for sending telemetry payloads.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Http;

/**
 * Abstraction for sending HTTP POST requests without external runtime dependencies.
 */
interface HttpClientInterface {

	/**
	 * Send an HTTP POST request with a raw body.
	 *
	 * Implementations MUST NOT throw on network errors; return an HttpResponse
	 * with status_code 0 and an error message instead.
	 *
	 * @param string                $url     Destination URL.
	 * @param string                $body    Raw request payload (typically JSON).
	 * @param array<string, string> $headers Key-value HTTP headers.
	 * @param float                 $timeout Request timeout in seconds.
	 * @return HttpResponse
	 */
	public function post( string $url, string $body, array $headers = [], float $timeout = 2.0 ): HttpResponse;
}
