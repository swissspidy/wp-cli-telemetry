<?php
/**
 * Transport delivery result value object.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

/**
 * Represents the outcome of delivering a batch of telemetry events.
 */
final class TransportResult {

	/** @var bool */
	public $success;

	/** @var int */
	public $sent_count;

	/** @var int */
	public $status_code;

	/** @var string */
	public $response_body;

	/** @var string */
	public $error;

	/**
	 * Constructor.
	 *
	 * @param bool   $success       Whether delivery succeeded.
	 * @param int    $sent_count    Number of events delivered.
	 * @param int    $status_code   HTTP status code (0 for non-HTTP / network error).
	 * @param string $response_body Optional response body.
	 * @param string $error         Optional error message.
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
