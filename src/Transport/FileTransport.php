<?php
/**
 * Local JSONL file telemetry transport.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

use WP_CLI\Telemetry\Event;

/**
 * Appends anonymized telemetry events as newline-delimited JSON to a local file.
 * Useful for auditing, debugging, and custom offline collection pipelines.
 */
final class FileTransport implements TransportInterface {

	/**
	 * Absolute path to the JSONL output file.
	 *
	 * @var string
	 */
	private $file_path;

	/**
	 * Constructor.
	 *
	 * @param string $file_path Absolute path to the JSONL output file.
	 */
	public function __construct( string $file_path ) {
		$this->file_path = $file_path;
	}

	/**
	 * Return transport name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'file';
	}

	/**
	 * Append events to the target JSONL file.
	 *
	 * @param array<int, Event> $events Events to write.
	 * @return TransportResult
	 */
	public function send( array $events ): TransportResult {
		if ( [] === $events ) {
			return new TransportResult( true, 0 );
		}

		$directory = dirname( $this->file_path );
		if ( ! is_dir( $directory ) && ! @mkdir( $directory, 0700, true ) && ! is_dir( $directory ) ) {
			return new TransportResult( false, 0, 0, '', sprintf( 'Unable to create directory: %s', $directory ) );
		}

		$lines = [];
		foreach ( $events as $event ) {
			$encoded = json_encode( $event->to_array(), JSON_UNESCAPED_SLASHES );
			if ( false === $encoded ) {
				return new TransportResult( false, 0, 0, '', 'Failed to encode telemetry event as JSON.' );
			}
			$lines[] = $encoded;
		}

		$payload = implode( "\n", $lines ) . "\n";
		$written = @file_put_contents( $this->file_path, $payload, FILE_APPEND | LOCK_EX );

		if ( false === $written ) {
			return new TransportResult( false, 0, 0, '', sprintf( 'Unable to write to file: %s', $this->file_path ) );
		}

		@chmod( $this->file_path, 0600 );

		return new TransportResult( true, count( $events ) );
	}

	/**
	 * Format events for preview.
	 *
	 * @param array<int, Event> $events Events to format.
	 * @return array<string, mixed>
	 */
	public function format_payload( array $events ): array {
		return [
			'file_path' => $this->file_path,
			'events'    => array_map(
				static function ( Event $event ): array {
					return $event->to_array();
				},
				$events
			),
		];
	}
}
