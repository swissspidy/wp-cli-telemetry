<?php
/**
 * Immutable transport delivery result value object.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

/**
 * Represents the result of sending one or more telemetry events via a transport.
 */
final class TransportResult {

	/**
	 * Constructor.
	 *
	 * @param bool   $success       Whether all events were delivered cleanly.
	 * @param int    $sent_count    Number of events accepted by the destination.
	 * @param int    $status_code   Last HTTP status code (0 if non-HTTP or network error).
	 * @param string $response_body Last response body, if any.
	 * @param string $error         Error message, if delivery failed.
	 */
	public function __construct(
		public bool $success,
		public int $sent_count = 0,
		public int $status_code = 0,
		public string $response_body = '',
		public string $error = ''
	) {}
}
