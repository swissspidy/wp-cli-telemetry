<?php
/**
 * JSONL fallback local telemetry history store.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\History;

use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Dispatcher;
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
	private const LOCK_FILENAME    = 'history.jsonl.lock';

	/**
	 * Storage directory path.
	 *
	 * @var string
	 */
	private $directory;

	/**
	 * Maximum age in days before events are pruned.
	 *
	 * @var int
	 */
	private $retention_days;

	/**
	 * Maximum events retained on disk.
	 *
	 * @var int
	 */
	private $max_events;

	/**
	 * Constructor.
	 *
	 * @param string $directory      Storage directory path.
	 * @param int    $retention_days Maximum age in days before events are pruned.
	 * @param int    $max_events     Maximum events retained on disk.
	 */
	public function __construct(
		string $directory,
		int $retention_days = Config::DEFAULT_HISTORY_RETENTION_DAYS,
		int $max_events = Config::DEFAULT_HISTORY_MAX_EVENTS
	) {
		$this->directory      = $directory;
		$this->retention_days = $retention_days;
		$this->max_events     = $max_events;
	}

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
	 * Return the dedicated lock file path used to serialize readers and writers across atomic renames.
	 *
	 * @return string
	 */
	private function get_lock_path(): string {
		return rtrim( $this->directory, '/\\' ) . '/' . self::LOCK_FILENAME;
	}

	/**
	 * Append an anonymized event to `history.jsonl` and prune old/excess entries atomically.
	 *
	 * Writes to a sibling temporary file (restricted to 0600 before writing), verifies complete
	 * write and flush, and atomically renames into place under an exclusive lock on
	 * `history.jsonl.lock` so existing history is preserved if reads or writes fail.
	 *
	 * @param Event  $event           Anonymized telemetry event.
	 * @param string $delivery_status Per-event delivery status (`Dispatcher::STATUS_*`).
	 * @return bool
	 */
	public function record( Event $event, string $delivery_status = Dispatcher::STATUS_LOCAL_ONLY ): bool {
		if ( ! is_dir( $this->directory ) && ! @mkdir( $this->directory, 0700, true ) && ! is_dir( $this->directory ) ) {
			return false;
		}

		$status      = in_array( $delivery_status, Dispatcher::DELIVERY_STATUSES, true )
			? $delivery_status
			: Dispatcher::STATUS_LOCAL_ONLY;
		$recorded_at = $this->timestamp_to_unix( $event->timestamp );

		$record = [
			'event_id'          => $event->event_id,
			'timestamp'         => $event->timestamp,
			'recorded_at'       => $recorded_at,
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
			'delivery_status'   => $status,
			'event'             => $event->to_array(),
		];

		$encoded = json_encode( $record, JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			return false;
		}

		$lock_fp = @fopen( $this->get_lock_path(), 'c+b' );
		if ( false === $lock_fp ) {
			return false;
		}

		try {
			if ( ! flock( $lock_fp, LOCK_EX ) ) {
				return false;
			}

			@chmod( $this->get_lock_path(), 0600 );

			$path = $this->get_file_path();
			clearstatcache( true, $path );

			$existing = '';
			if ( is_file( $path ) ) {
				$raw_existing = @file_get_contents( $path );
				if ( false === $raw_existing ) {
					// Do not overwrite an existing history file when it cannot be read.
					return false;
				}
				$existing = $raw_existing;
			}

			$cutoff  = time() - ( $this->retention_days * 86400 );
			$entries = [];
			$index   = 0;

			if ( '' !== trim( $existing ) ) {
				foreach ( explode( "\n", trim( $existing ) ) as $line ) {
					$trimmed = trim( $line );
					if ( '' === $trimmed ) {
						continue;
					}
					$decoded = json_decode( $trimmed, true );
					if ( ! is_array( $decoded ) ) {
						continue;
					}
					$entry_recorded_at = isset( $decoded['recorded_at'] ) && is_numeric( $decoded['recorded_at'] )
						? (int) $decoded['recorded_at']
						: 0;
					$entry_timestamp   = isset( $decoded['timestamp'] ) && is_string( $decoded['timestamp'] )
						? $decoded['timestamp']
						: '';
					if ( $entry_recorded_at >= $cutoff ) {
						$entries[] = [
							'recorded_at' => $entry_recorded_at,
							'timestamp'   => $entry_timestamp,
							'index'       => $index++,
							'line'        => $trimmed,
						];
					}
				}
			}

			$entries[] = [
				'recorded_at' => $recorded_at,
				'timestamp'   => $event->timestamp,
				'index'       => $index,
				'line'        => $encoded,
			];

			if ( count( $entries ) > $this->max_events ) {
				// Evict oldest events using the same timestamp ordering and tie-breaker as recent().
				usort(
					$entries,
					static function ( array $a, array $b ): int {
						$cmp = $b['recorded_at'] <=> $a['recorded_at'];
						if ( 0 !== $cmp ) {
							return $cmp;
						}

						$ts_cmp = strcmp( $b['timestamp'], $a['timestamp'] );
						if ( 0 !== $ts_cmp ) {
							return $ts_cmp;
						}

						return $b['index'] <=> $a['index'];
					}
				);

				$entries = array_reverse( array_slice( $entries, 0, $this->max_events ) );
			}

			$lines    = array_map(
				static function ( array $entry ): string {
					return $entry['line'];
				},
				$entries
			);
			$payload  = implode( "\n", $lines ) . "\n";
			$tmp_path = $path . '.tmp.' . bin2hex( random_bytes( 6 ) );

			if ( ! $this->write_atomic_replacement( $tmp_path, $path, $payload ) ) {
				return false;
			}

			return true;
		} finally {
			flock( $lock_fp, LOCK_UN );
			fclose( $lock_fp );
		}
	}

	/**
	 * Fetch recent history records in reverse chronological order by event timestamp.
	 *
	 * @param int         $limit          Maximum records to return.
	 * @param string|null $command_filter Optional command prefix filter.
	 * @return array<int, HistoryRecord>
	 */
	public function recent( int $limit = 20, ?string $command_filter = null ): array {
		$limit = max( 1, min( 1000, $limit ) );
		$all   = $this->load_retained();

		$indexed = [];
		foreach ( $all as $index => $record ) {
			$indexed[] = [
				'index'  => $index,
				'record' => $record,
			];
		}

		usort(
			$indexed,
			static function ( array $a, array $b ): int {
				$cmp = $b['record']['recorded_at'] <=> $a['record']['recorded_at'];
				if ( 0 !== $cmp ) {
					return $cmp;
				}

				$ts_cmp = strcmp( $b['record']['timestamp'], $a['record']['timestamp'] );
				if ( 0 !== $ts_cmp ) {
					return $ts_cmp;
				}

				return $b['index'] <=> $a['index'];
			}
		);

		$records = array_map(
			static function ( array $item ): array {
				return $item['record'];
			},
			$indexed
		);

		if ( null !== $command_filter && '' !== trim( $command_filter ) ) {
			$prefix  = strtolower( trim( $command_filter ) );
			$records = array_values(
				array_filter(
					$records,
					static function ( array $record ) use ( $prefix ): bool {
						return $record['command_name'] === $prefix || 0 === strpos( $record['command_name'], $prefix . ' ' );
					}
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
		$records = $this->load_retained();

		if ( $days > 0 ) {
			$cutoff  = time() - ( $days * 86400 );
			$records = array_values(
				array_filter(
					$records,
					static function ( array $record ) use ( $cutoff ): bool {
						return $record['recorded_at'] >= $cutoff;
					}
				)
			);
		}

		return StatsAggregator::aggregate( $this->get_driver(), $records, $days, $top );
	}

	/**
	 * Return the total number of retained history events within the configured retention window.
	 *
	 * @return int
	 */
	public function count(): int {
		return count( $this->load_retained() );
	}

	/**
	 * Load all records within the configured retention window.
	 *
	 * @return array<int, HistoryRecord>
	 */
	private function load_retained(): array {
		$cutoff = time() - ( $this->retention_days * 86400 );

		return array_values(
			array_filter(
				$this->load_all(),
				static function ( array $record ) use ( $cutoff ): bool {
					return $record['recorded_at'] >= $cutoff;
				}
			)
		);
	}

	/**
	 * Delete all local history events and return how many were removed, or false on failure.
	 *
	 * @return int|false
	 */
	public function clear() {
		$path = $this->get_file_path();
		if ( ! is_file( $path ) ) {
			return 0;
		}

		$lock_fp = @fopen( $this->get_lock_path(), 'c+b' );
		if ( false === $lock_fp ) {
			return false;
		}

		try {
			if ( ! flock( $lock_fp, LOCK_EX ) ) {
				return false;
			}

			clearstatcache( true, $path );
			if ( ! is_file( $path ) ) {
				return 0;
			}

			$count = count( $this->read_records_unlocked( $path ) );
			if ( ! @unlink( $path ) ) {
				return false;
			}

			return $count;
		} finally {
			flock( $lock_fp, LOCK_UN );
			fclose( $lock_fp );
		}
	}

	/**
	 * Write a complete payload to a temporary file, flush it, and atomically rename into place.
	 *
	 * @param string $tmp_path  Temporary file path in the same directory.
	 * @param string $dest_path Destination history file path.
	 * @param string $payload   Complete serialized JSONL payload.
	 * @return bool
	 */
	private function write_atomic_replacement( string $tmp_path, string $dest_path, string $payload ): bool {
		$tmp_fp = @fopen( $tmp_path, 'wb' );
		if ( false === $tmp_fp ) {
			return false;
		}

		// Restrict permissions before writing any payload bytes.
		@chmod( $tmp_path, 0600 );

		$written = false;
		$flushed = false;

		try {
			$expected_bytes = strlen( $payload );
			$bytes          = @fwrite( $tmp_fp, $payload );
			$written        = false !== $bytes && $bytes === $expected_bytes;
			if ( $written ) {
				$flushed = @fflush( $tmp_fp );
			}
		} finally {
			fclose( $tmp_fp );
		}

		if ( ! $written || ! $flushed ) {
			@unlink( $tmp_path );
			return false;
		}

		if ( ! @rename( $tmp_path, $dest_path ) ) {
			@unlink( $tmp_path );
			return false;
		}

		return true;
	}

	/**
	 * Load all valid history records from `history.jsonl` under a shared lock.
	 *
	 * @return array<int, HistoryRecord>
	 */
	private function load_all(): array {
		$path = $this->get_file_path();
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return [];
		}

		$lock_path = $this->get_lock_path();
		$lock_fp   = is_dir( $this->directory ) ? @fopen( $lock_path, 'c+b' ) : false;
		if ( false === $lock_fp ) {
			return $this->read_records_unlocked( $path );
		}

		try {
			if ( ! flock( $lock_fp, LOCK_SH ) ) {
				return $this->read_records_unlocked( $path );
			}

			return $this->read_records_unlocked( $path );
		} finally {
			flock( $lock_fp, LOCK_UN );
			fclose( $lock_fp );
		}
	}

	/**
	 * Read and parse all valid history records from disk (caller holds appropriate lock).
	 *
	 * @param string $path History JSONL path.
	 * @return array<int, HistoryRecord>
	 */
	private function read_records_unlocked( string $path ): array {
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

		$delivery_status = isset( $raw['delivery_status'] ) && is_string( $raw['delivery_status'] ) && in_array( $raw['delivery_status'], Dispatcher::DELIVERY_STATUSES, true )
			? $raw['delivery_status']
			: ( ! empty( $raw['sent'] ) ? Dispatcher::STATUS_SENT : Dispatcher::STATUS_LOCAL_ONLY );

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
			'delivery_status'   => $delivery_status,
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
		} catch ( \Exception $e ) {
			return time();
		}
	}
}
