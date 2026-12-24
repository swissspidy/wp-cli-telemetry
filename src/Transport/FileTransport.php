<?php
/**
 * Local JSONL file transport for offline auditing and debugging.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Event;

/**
 * Appends anonymized telemetry events as JSON Lines to a local `0600` file.
 */
final class FileTransport implements TransportInterface {

	/** @var string */
	private $file_path;

	/**
	 * Constructor.
	 *
	 * @param string $file_path Destination JSONL file path.
	 */
	public function __construct( string $file_path ) {
		$this->file_path = $file_path;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return Config::TRANSPORT_FILE;
	}

	/**
	 * {@inheritDoc}
	 */
	public function format_payload( array $events ): array {
		return [
			'events' => array_map(
				static function ( Event $event ): array {
					return $event->to_array();
				},
				$events
			),
		];
	}

	/**
	 * {@inheritDoc}
	 */
	public function send( array $events ): TransportResult {
		if ( [] === $events ) {
			return new TransportResult( true, 0 );
		}

		$dir = dirname( $this->file_path );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
			return new TransportResult( false, 0, 0, '', 'Failed to create telemetry file directory.' );
		}

		$lines = [];
		foreach ( $events as $event ) {
			$encoded = json_encode( $event->to_array(), JSON_UNESCAPED_SLASHES );
			if ( false !== $encoded ) {
				$lines[] = $encoded;
			}
		}

		if ( [] === $lines ) {
			return new TransportResult( false, 0, 0, '', 'Failed to encode telemetry events as JSON.' );
		}

		$written = @file_put_contents( $this->file_path, implode( "\n", $lines ) . "\n", FILE_APPEND | LOCK_EX );
		if ( false === $written ) {
			return new TransportResult( false, 0, 0, '', 'Failed to write telemetry events to file.' );
		}

		@chmod( $this->file_path, 0600 );

		return new TransportResult( true, count( $lines ), 200 );
	}
}
