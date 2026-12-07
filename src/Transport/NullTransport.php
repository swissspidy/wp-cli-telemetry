<?php
/**
 * No-op telemetry transport.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

use WP_CLI\Telemetry\Event;

/**
 * Discards events without network or disk I/O (used when no backend is configured or in dry-run mode).
 */
final class NullTransport implements TransportInterface {

	/**
	 * Return transport name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'null';
	}

	/**
	 * No-op delivery.
	 *
	 * @param array<int, Event> $events Events to ignore.
	 * @return TransportResult
	 */
	public function send( array $events ): TransportResult {
		return new TransportResult( true, count( $events ), 0, '', '' );
	}

	/**
	 * Format events for preview.
	 *
	 * @param array<int, Event> $events Events to format.
	 * @return array<string, mixed>
	 */
	public function format_payload( array $events ): array {
		return [
			'transport' => 'null',
			'events'    => array_map(
				static function ( Event $event ): array {
					return $event->to_array();
				},
				$events
			),
		];
	}
}
