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
	 * Whether all events were delivered cleanly.
	 *
	 * @var bool
	 */
	public $success;

	/**
	 * Number of events accepted by the destination.
	 *
	 * @var int
	 */
	public $sent_count;

	/**
	 * Last HTTP status code (0 if non-HTTP or network error).
	 *
	 * @var int
	 */
	public $status_code;

	/**
	 * Last response body, if any.
	 *
	 * @var string
	 */
	public $response_body;

	/**
	 * Error message, if delivery failed.
	 *
	 * @var string
	 */
	public $error;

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
		bool $success,
		int $sent_count = 0,
		int $status_code = 0,
		string $response_body = '',
		string $error = ''
	) {
		$this->success       = $success;
		$this->sent_count    = $sent_count;
		$this->status_code   = $status_code;
		$this->response_body = $response_body;
		$this->error         = $error;
	}
}
