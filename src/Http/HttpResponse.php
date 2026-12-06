<?php
/**
 * Immutable HTTP response value object.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Http;

/**
 * Represents the outcome of an outgoing HTTP request.
 */
final class HttpResponse {

	/**
	 * Constructor.
	 *
	 * @param int    $status_code HTTP status code (0 on network/transport failure).
	 * @param string $body        Response body, if any.
	 * @param string $error       Transport error message, if any.
	 */
	public function __construct(
		public int $status_code,
		public string $body = '',
		public string $error = ''
	) {}

	/**
	 * Determine whether the HTTP request succeeded with a 2xx status.
	 *
	 * @return bool
	 */
	public function is_successful(): bool {
		return '' === $this->error && $this->status_code >= 200 && $this->status_code < 300;
	}
}
