<?php
/**
 * Telemetry transport contract.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

use WP_CLI\Telemetry\Event;

/**
 * Interface for analytics/telemetry backends.
 */
interface TransportInterface {

	/**
	 * Return the short identifier for this transport (e.g. "http", "ga4", "posthog", "plausible", "file", "null").
	 *
	 * @return string
	 */
	public function get_name(): string;

	/**
	 * Deliver one or more telemetry events to the backend.
	 *
	 * Implementations MUST handle network errors gracefully and return a TransportResult.
	 *
	 * @param array<int, Event> $events Events to deliver.
	 * @return TransportResult
	 */
	public function send( array $events ): TransportResult;

	/**
	 * Format events into the transport's wire payload structure (used for `wp telemetry preview --wire`).
	 *
	 * @param array<int, Event> $events Events to format.
	 * @return array<string, mixed>
	 */
	public function format_payload( array $events ): array;
}
