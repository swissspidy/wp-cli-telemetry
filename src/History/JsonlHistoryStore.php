<?php
/**
 * JSONL fallback local telemetry history store.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\History;

use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Event;

/**
 * Zero-dependency fallback when PDO SQLite is unavailable.
 * Stores anonymized history in `~/.wp-cli/telemetry/history.jsonl` with `flock` and 0600 permissions.
 *
 * @phpstan-import-type HistoryRecord from HistoryStoreInterface
 * @phpstan-import-type StatsSummary from HistoryStoreInterface
 */
final class JsonlHistoryStore implements HistoryStoreInterface {

	private const HISTORY_FILENAME = 'history.jsonl';

	/**
	 * Constructor.
	 *
	 * @param string $directory      Storage directory path.
	 * @param int    $retention_days Maximum age in days before events are pruned.
	 * @param int    $max_events     Maximum events retained on disk.
	 */
	public function __construct(
		private string $directory,
		private int $retention_days = Config::DEFAULT_HISTORY_RETENTION_DAYS,
		private int $max_events = Config::DEFAULT_HISTORY_MAX_EVENTS
	) {}

	/**
	 * Return driver identifier.
	 *
	 * @return string
	 */
	public function get_driver(): string {
		return Config::HISTORY_DRIVER_JSONL;
	}

	/**
	 * Return the JSONL history file path.
	 *
	 * @return string
	 */
	public function get_file_path(): string {
		return rtrim( $this->directory, '/\\' ) . '/' . self::HISTORY_FILENAME;
	}

	/**
	 * Append an anonymized event to `history.jsonl` and prune old/excess entries.
	 *
	 * @param Event $event Anonymized telemetry event.
	 * @param bool  $sent  Whether the event was also sent upstream.
	 * @return bool
	 */
	public function record( Event $event, bool $sent ): bool {
		if ( ! is_dir( $this->directory ) && ! @mkdir( $this->directory, 0700, true ) && ! is_dir( $this->directory ) ) {
			return false;
		}

		$record = [
			'event_id'          => $event->event_id,
			'timestamp'         => $event->timestamp,
			'recorded_at'       => $this->timestamp_to_unix( $event->timestamp ),
			'command_name'      => $event->command['name'],
			'command_root'      => $event->command['root'],
			'command_origin'    => $event->command['origin'],
			'command_package'   => $event->command['package'],
			'flags'             => $event->command['flags'],
			'duration_ms'       => $event->command['duration_ms'],
			'peak_memory_mb'    => $event->command['peak_memory_mb'],
			'outcome'           => $event->command['outcome'],
			'failure_category'  => $event->command['failure_category'],
			'php_minor_version' => $event->environment['php_minor_version'],
			'wp_version'        => $event->wordpress['version'],
			'sent'              => $sent,
			'event'             => $event->to_array(),
		];

		$encoded = json_encode( $record, JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			return false;
		}

		$path = $this->get_file_path();
		$fp   = @fopen( $path, 'c+b' );
		if ( false === $fp ) {
			return false;
		}

		try {
			if ( ! flock( $fp, LOCK_EX ) ) {
				return false;
			}

			$cutoff   = time() - ( $this->retention_days * 86400 );
			$existing = stream_get_contents( $fp );
			$lines    = [];

			if ( is_string( $existing ) && '' !== trim( $existing ) ) {
				foreach ( explode( "\n", trim( $existing ) ) as $line ) {
					$trimmed = trim( $line );
					if ( '' === $trimmed ) {
						continue;
					}
					$decoded = json_decode( $trimmed, true );
					if ( ! is_array( $decoded ) ) {
						continue;
					}
					$recorded_at = isset( $decoded['recorded_at'] ) && is_numeric( $decoded['recorded_at'] )
						? (int) $decoded['recorded_at']
						: 0;
					if ( $recorded_at >= $cutoff ) {
						$lines[] = $trimmed;
					}
				}
			}

			$lines[] = $encoded;

			if ( count( $lines ) > $this->max_events ) {
				$lines = array_slice( $lines, -$this->max_events );
			}

			rewind( $fp );
			ftruncate( $fp, 0 );
			fwrite( $fp, implode( "\n", $lines ) . "\n" );
			fflush( $fp );
			flock( $fp, LOCK_UN );
		} finally {
			fclose( $fp );
		}

		@chmod( $path, 0600 );

		return true;
	}

	/**
	 * Fetch recent history records in reverse chronological order.
	 *
	 * @param int         $limit          Maximum records to return.
	 * @param string|null $command_filter Optional command prefix filter.
	 * @return array<int, HistoryRecord>
	 */
	public function recent( int $limit = 20, ?string $command_filter = null ): array {
		$limit   = max( 1, min( 1000, $limit ) );
		$records = array_reverse( $this->load_all() );

		if ( null !== $command_filter && '' !== trim( $command_filter ) ) {
			$prefix  = strtolower( trim( $command_filter ) );
			$records = array_values(
				array_filter(
					$records,
					static fn ( array $record ): bool => $record['command_name'] === $prefix || str_starts_with( $record['command_name'], $prefix . ' ' )
				)
			);
		}

		return array_slice( $records, 0, $limit );
	}

	/**
	 * Compute aggregate local usage statistics over the given lookback window.
	 *
	 * @param int $days Number of days to include (0 = all retained history).
	 * @param int $top  Maximum top commands and flags to include.
	 * @return StatsSummary
	 */
	public function summarize( int $days = 30, int $top = 10 ): array {
		$records = $this->load_all();

		if ( $days > 0 ) {
			$cutoff  = time() - ( $days * 86400 );
			$records = array_values(
				array_filter(
					$records,
					static fn ( array $record ): bool => $record['recorded_at'] >= $cutoff
				)
			);
		}

		return StatsAggregator::aggregate( $this->get_driver(), $records, $days, $top );
	}

	/**
	 * Return the total number of retained history events.
	 *
	 * @return int
	 */
	public function count(): int {
		return count( $this->load_all() );
	}

	/**
	 * Delete all local history events and return how many were removed.
	 *
	 * @return int
	 */
	public function clear(): int {
		$path = $this->get_file_path();
		if ( ! is_file( $path ) ) {
			return 0;
		}

		$count = $this->count();
		@unlink( $path );

		return $count;
	}

	/**
	 * Load all valid history records from `history.jsonl`.
	 *
	 * @return array<int, HistoryRecord>
	 */
	private function load_all(): array {
		$path = $this->get_file_path();
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return [];
		}

		$contents = @file_get_contents( $path );
		if ( false === $contents || '' === trim( $contents ) ) {
			return [];
		}

		$records = [];
		foreach ( explode( "\n", trim( $contents ) ) as $line ) {
			$trimmed = trim( $line );
			if ( '' === $trimmed ) {
				continue;
			}

			$decoded = json_decode( $trimmed, true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}

			/** @var array<string, mixed> $decoded */
			$records[] = $this->normalize_record( $decoded );
		}

		return $records;
	}

	/**
	 * Normalize a decoded JSONL object into a HistoryRecord.
	 *
	 * @param array<string, mixed> $raw Decoded line.
	 * @return HistoryRecord
	 */
	private function normalize_record( array $raw ): array {
		$flags = [];
		if ( isset( $raw['flags'] ) && is_array( $raw['flags'] ) ) {
			foreach ( $raw['flags'] as $flag ) {
				if ( is_string( $flag ) ) {
					$flags[] = $flag;
				}
			}
		}

		$event = [];
		if ( isset( $raw['event'] ) && is_array( $raw['event'] ) ) {
			/** @var array<string, mixed> $decoded_event */
			$decoded_event = $raw['event'];
			$event         = $decoded_event;
		}

		return [
			'event_id'          => isset( $raw['event_id'] ) && is_string( $raw['event_id'] ) ? $raw['event_id'] : '',
			'timestamp'         => isset( $raw['timestamp'] ) && is_string( $raw['timestamp'] ) ? $raw['timestamp'] : '',
			'recorded_at'       => isset( $raw['recorded_at'] ) && is_numeric( $raw['recorded_at'] ) ? (int) $raw['recorded_at'] : 0,
			'command_name'      => isset( $raw['command_name'] ) && is_string( $raw['command_name'] ) ? $raw['command_name'] : 'unknown',
			'command_root'      => isset( $raw['command_root'] ) && is_string( $raw['command_root'] ) ? $raw['command_root'] : 'unknown',
			'command_origin'    => isset( $raw['command_origin'] ) && is_string( $raw['command_origin'] ) ? $raw['command_origin'] : 'custom',
			'command_package'   => isset( $raw['command_package'] ) && is_string( $raw['command_package'] ) ? $raw['command_package'] : null,
			'flags'             => $flags,
			'duration_ms'       => isset( $raw['duration_ms'] ) && is_numeric( $raw['duration_ms'] ) ? (int) $raw['duration_ms'] : 0,
			'peak_memory_mb'    => isset( $raw['peak_memory_mb'] ) && is_numeric( $raw['peak_memory_mb'] ) ? (float) $raw['peak_memory_mb'] : 0.0,
			'outcome'           => isset( $raw['outcome'] ) && is_string( $raw['outcome'] ) ? $raw['outcome'] : 'error',
			'failure_category'  => isset( $raw['failure_category'] ) && is_string( $raw['failure_category'] ) ? $raw['failure_category'] : 'none',
			'php_minor_version' => isset( $raw['php_minor_version'] ) && is_string( $raw['php_minor_version'] ) ? $raw['php_minor_version'] : 'unknown',
			'wp_version'        => isset( $raw['wp_version'] ) && is_string( $raw['wp_version'] ) ? $raw['wp_version'] : null,
			'sent'              => ! empty( $raw['sent'] ),
			'event'             => $event,
		];
	}

	/**
	 * Convert an ISO 8601 timestamp to Unix epoch seconds.
	 *
	 * @param string $timestamp ISO 8601 timestamp.
	 * @return int
	 */
	private function timestamp_to_unix( string $timestamp ): int {
		try {
			return ( new \DateTimeImmutable( $timestamp ) )->getTimestamp();
		} catch ( \Exception ) {
			return time();
		}
	}
}
