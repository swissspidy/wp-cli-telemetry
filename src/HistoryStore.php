<?php
/**
 * Local rolling JSONL history store for `wp telemetry stats` and `wp telemetry log`.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

/**
 * Persists anonymized command summaries in `<storage_dir>/history.jsonl` (mode `0600`)
 * with exclusive file locking, automatic retention/count pruning, and stats aggregation.
 *
 * @phpstan-type HistoryRecord array{
 *     event_id: string,
 *     timestamp: string,
 *     recorded_at: int,
 *     event_name: string,
 *     command_name: string,
 *     command_root: string,
 *     command_origin: string,
 *     command_package: string|null,
 *     duration_ms: int,
 *     peak_memory_mb: float,
 *     outcome: string,
 *     failure_category: string,
 *     flags: array<int, string>,
 *     php_minor_version: string,
 *     wp_version: string|null,
 *     delivery_status: string,
 *     event: array<string, mixed>,
 * }
 * @phpstan-type StatsSummary array{
 *     days: int,
 *     total_runs: int,
 *     delivery: array<string, int>,
 *     success_runs: int,
 *     error_runs: int,
 *     success_rate: float,
 *     avg_duration_ms: float,
 *     p50_duration_ms: int,
 *     p95_duration_ms: int,
 *     avg_peak_memory_mb: float,
 *     origins: array<string, int>,
 *     top_commands: array<int, array{command: string, origin: string, runs: int, share_pct: float, avg_duration_ms: float, error_rate: float}>,
 *     top_flags: array<int, array{flag: string, uses: int}>,
 *     php_versions: array<string, int>,
 *     wp_versions: array<string, int>,
 * }
 */
final class HistoryStore {

	private const FILENAME            = 'history.jsonl';
	private const LOCK_FILENAME       = 'history.lock';
	private const LEGACY_SQLITE_FILES = [
		'history.sqlite',
		'history.sqlite-wal',
		'history.sqlite-shm',
	];

	/** @var string */
	private $directory;

	/** @var int */
	private $retention_days;

	/** @var int */
	private $max_events;

	/**
	 * Constructor.
	 *
	 * @param string $directory      Storage directory path.
	 * @param int    $retention_days Maximum age of retained events in days.
	 * @param int    $max_events     Maximum number of retained events.
	 */
	public function __construct(
		string $directory,
		int $retention_days = Config::HISTORY_RETENTION_DAYS,
		int $max_events = Config::HISTORY_MAX_EVENTS
	) {
		$this->directory      = rtrim( $directory, '/\\' );
		$this->retention_days = max( 1, $retention_days );
		$this->max_events     = max( 10, $max_events );
	}

	/**
	 * Return the path to the JSONL history file.
	 *
	 * @return string
	 */
	public function get_path(): string {
		return $this->directory . '/' . self::FILENAME;
	}

	/**
	 * Record a single telemetry event and prune expired/excess entries atomically.
	 *
	 * @param Event  $event           Anonymized telemetry event.
	 * @param string $delivery_status One of `Dispatcher::STATUS_*`.
	 * @return bool
	 */
	public function record( Event $event, string $delivery_status ): bool {
		if ( ! is_dir( $this->directory ) && ! @mkdir( $this->directory, 0700, true ) && ! is_dir( $this->directory ) ) {
			return false;
		}

		$recorded_at = strtotime( $event->timestamp );
		if ( false === $recorded_at ) {
			$recorded_at = time();
		}

		$record = [
			'event_id'          => $event->event_id,
			'timestamp'         => $event->timestamp,
			'recorded_at'       => $recorded_at,
			'event_name'        => $event->event_name,
			'command_name'      => $event->command['name'],
			'command_root'      => $event->command['root'],
			'command_origin'    => $event->command['origin'],
			'command_package'   => $event->command['package'],
			'duration_ms'       => $event->command['duration_ms'],
			'peak_memory_mb'    => $event->command['peak_memory_mb'],
			'outcome'           => $event->command['outcome'],
			'failure_category'  => $event->command['failure_category'],
			'flags'             => $event->command['flags'],
			'php_minor_version' => $event->environment['php_minor_version'],
			'wp_version'        => $event->wordpress['version'],
			'delivery_status'   => in_array( $delivery_status, Dispatcher::DELIVERY_STATUSES, true ) ? $delivery_status : Dispatcher::STATUS_LOCAL_ONLY,
			'event'             => $event->to_array(),
		];

		$encoded = json_encode( $record, JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			return false;
		}

		return (bool) $this->with_lock(
			LOCK_EX,
			function () use ( $encoded ): bool {
				$path   = $this->get_path();
				$cutoff = time() - ( $this->retention_days * 86400 );
				$lines  = [];

				if ( is_file( $path ) && is_readable( $path ) ) {
					$raw = @file_get_contents( $path );
					if ( false === $raw ) {
						return false;
					}
					if ( '' !== trim( $raw ) ) {
						foreach ( explode( "\n", trim( $raw ) ) as $line ) {
							$decoded = self::decode_record( $line );
							if ( null !== $decoded && $decoded['recorded_at'] >= $cutoff ) {
								$lines[] = trim( $line );
							}
						}
					}
				}

				$lines[] = $encoded;
				if ( count( $lines ) > $this->max_events ) {
					$lines = array_slice( $lines, -$this->max_events );
				}

				return $this->atomic_write( $path, implode( "\n", $lines ) . "\n" );
			},
			false
		);
	}

	/**
	 * Query recent history records in reverse chronological order by event timestamp.
	 *
	 * @param int         $limit   Maximum rows to return.
	 * @param int|null    $days    Optional lookback window in days (null or 0 = full retention window).
	 * @param string|null $command Optional exact command name or prefix filter.
	 * @param string|null $outcome Optional outcome filter ("success" or "error").
	 * @return array<int, HistoryRecord>
	 */
	public function query( int $limit = 20, ?int $days = null, ?string $command = null, ?string $outcome = null ): array {
		$records = $this->read_records( $days, $command, $outcome );
		$indexed = [];
		foreach ( $records as $order => $record ) {
			$indexed[] = [
				'order'  => $order,
				'record' => $record,
			];
		}

		usort(
			$indexed,
			static function ( array $a, array $b ): int {
				$time_cmp = $b['record']['recorded_at'] <=> $a['record']['recorded_at'];
				if ( 0 !== $time_cmp ) {
					return $time_cmp;
				}
				$ts_cmp = strcmp( $b['record']['timestamp'], $a['record']['timestamp'] );
				if ( 0 !== $ts_cmp ) {
					return $ts_cmp;
				}
				return $b['order'] <=> $a['order'];
			}
		);

		$sorted = array_map(
			static function ( array $item ): array {
				return $item['record'];
			},
			$indexed
		);

		return $limit > 0 ? array_slice( $sorted, 0, $limit ) : $sorted;
	}

	/**
	 * Compute aggregated local usage statistics over a lookback window.
	 *
	 * @param int $days Lookback window in days (0 = all retained history).
	 * @param int $top  Maximum rows for top commands and top flags.
	 * @return StatsSummary
	 */
	public function summarize( int $days = 30, int $top = 10 ): array {
		$records = $this->read_records( $days > 0 ? $days : null );
		$total   = count( $records );
		$top     = max( 1, $top );

		$origins = [
			CommandInspector::ORIGIN_BUNDLED          => 0,
			CommandInspector::ORIGIN_OFFICIAL_PACKAGE => 0,
			CommandInspector::ORIGIN_CUSTOM           => 0,
		];

		$delivery = [
			Dispatcher::STATUS_SENT       => 0,
			Dispatcher::STATUS_QUEUED     => 0,
			Dispatcher::STATUS_FILE       => 0,
			Dispatcher::STATUS_LOCAL_ONLY => 0,
			Dispatcher::STATUS_FAILED     => 0,
		];

		if ( 0 === $total ) {
			return [
				'days'               => $days,
				'total_runs'         => 0,
				'delivery'           => $delivery,
				'success_runs'       => 0,
				'error_runs'         => 0,
				'success_rate'       => 0.0,
				'avg_duration_ms'    => 0.0,
				'p50_duration_ms'    => 0,
				'p95_duration_ms'    => 0,
				'avg_peak_memory_mb' => 0.0,
				'origins'            => $origins,
				'top_commands'       => [],
				'top_flags'          => [],
				'php_versions'       => [],
				'wp_versions'        => [],
			];
		}

		$success_runs  = 0;
		$error_runs    = 0;
		$durations     = [];
		$total_memory  = 0.0;
		$command_stats = [];
		$flag_counts   = [];
		$php_versions  = [];
		$wp_versions   = [];

		foreach ( $records as $record ) {
			$status              = $record['delivery_status'];
			$delivery[ $status ] = ( $delivery[ $status ] ?? 0 ) + 1;

			if ( 'success' === $record['outcome'] ) {
				++$success_runs;
			} else {
				++$error_runs;
			}

			$durations[]   = $record['duration_ms'];
			$total_memory += $record['peak_memory_mb'];

			$origin             = $record['command_origin'];
			$origins[ $origin ] = ( $origins[ $origin ] ?? 0 ) + 1;

			$cmd = $record['command_name'];
			if ( ! isset( $command_stats[ $cmd ] ) ) {
				$command_stats[ $cmd ] = [
					'command'        => $cmd,
					'origin'         => $origin,
					'runs'           => 0,
					'errors'         => 0,
					'total_duration' => 0,
				];
			}
			++$command_stats[ $cmd ]['runs'];
			if ( 'error' === $record['outcome'] ) {
				++$command_stats[ $cmd ]['errors'];
			}
			$command_stats[ $cmd ]['total_duration'] += $record['duration_ms'];

			foreach ( $record['flags'] as $flag ) {
				$flag_counts[ $flag ] = ( $flag_counts[ $flag ] ?? 0 ) + 1;
			}

			$php_versions[ $record['php_minor_version'] ] = ( $php_versions[ $record['php_minor_version'] ] ?? 0 ) + 1;
			if ( null !== $record['wp_version'] && '' !== $record['wp_version'] ) {
				$wp_versions[ $record['wp_version'] ] = ( $wp_versions[ $record['wp_version'] ] ?? 0 ) + 1;
			}
		}

		sort( $durations );
		uasort(
			$command_stats,
			static function ( array $a, array $b ): int {
				return $b['runs'] !== $a['runs'] ? ( $b['runs'] <=> $a['runs'] ) : strcmp( $a['command'], $b['command'] );
			}
		);

		$top_commands = [];
		foreach ( array_slice( array_values( $command_stats ), 0, $top ) as $stat ) {
			$top_commands[] = [
				'command'         => $stat['command'],
				'origin'          => $stat['origin'],
				'runs'            => $stat['runs'],
				'share_pct'       => round( ( $stat['runs'] / $total ) * 100, 1 ),
				'avg_duration_ms' => round( $stat['total_duration'] / $stat['runs'], 1 ),
				'error_rate'      => round( ( $stat['errors'] / $stat['runs'] ) * 100, 1 ),
			];
		}

		arsort( $flag_counts );
		$top_flags = [];
		foreach ( array_slice( $flag_counts, 0, $top, true ) as $flag => $uses ) {
			$top_flags[] = [
				'flag' => $flag,
				'uses' => $uses,
			];
		}

		arsort( $php_versions );
		arsort( $wp_versions );

		return [
			'days'               => $days,
			'total_runs'         => $total,
			'delivery'           => $delivery,
			'success_runs'       => $success_runs,
			'error_runs'         => $error_runs,
			'success_rate'       => round( ( $success_runs / $total ) * 100, 1 ),
			'avg_duration_ms'    => round( array_sum( $durations ) / $total, 1 ),
			'p50_duration_ms'    => self::percentile( $durations, 0.50 ),
			'p95_duration_ms'    => self::percentile( $durations, 0.95 ),
			'avg_peak_memory_mb' => round( $total_memory / $total, 1 ),
			'origins'            => $origins,
			'top_commands'       => $top_commands,
			'top_flags'          => $top_flags,
			'php_versions'       => $php_versions,
			'wp_versions'        => $wp_versions,
		];
	}

	/**
	 * Count total retained history records.
	 *
	 * @return int
	 */
	public function count(): int {
		return count( $this->read_records() );
	}

	/**
	 * Delete all stored local history records (including any legacy SQLite files) under an exclusive lock.
	 *
	 * @return int|false Number of deleted records, or false on failure.
	 */
	public function clear() {
		if ( ! is_dir( $this->directory ) ) {
			return 0;
		}

		$result = $this->with_lock(
			LOCK_EX,
			function () {
				$path   = $this->get_path();
				$count  = 0;
				$cutoff = time() - ( $this->retention_days * 86400 );

				if ( is_file( $path ) ) {
					$raw = @file_get_contents( $path );
					if ( is_string( $raw ) && '' !== trim( $raw ) ) {
						foreach ( explode( "\n", trim( $raw ) ) as $line ) {
							$record = self::decode_record( $line );
							if ( null !== $record && $record['recorded_at'] >= $cutoff ) {
								++$count;
							}
						}
					}
					if ( ! @unlink( $path ) && is_file( $path ) ) {
						return false;
					}
				}

				foreach ( self::LEGACY_SQLITE_FILES as $legacy_name ) {
					$legacy_path = $this->directory . '/' . $legacy_name;
					if ( is_file( $legacy_path ) && ! @unlink( $legacy_path ) && is_file( $legacy_path ) ) {
						return false;
					}
				}

				return $count;
			},
			false
		);

		return is_int( $result ) ? $result : false;
	}

	/**
	 * Read and filter history records from disk under a shared lock, always enforcing retention.
	 *
	 * @param int|null    $days    Optional lookback window in days.
	 * @param string|null $command Optional exact command or prefix filter.
	 * @param string|null $outcome Optional outcome filter.
	 * @return array<int, HistoryRecord>
	 */
	private function read_records( ?int $days = null, ?string $command = null, ?string $outcome = null ): array {
		$path = $this->get_path();
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return [];
		}

		$raw = $this->with_lock(
			LOCK_SH,
			static function () use ( $path ) {
				return is_file( $path ) ? @file_get_contents( $path ) : '';
			},
			false
		);
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return [];
		}

		$effective_days = ( null !== $days && $days > 0 ) ? min( $days, $this->retention_days ) : $this->retention_days;
		$cutoff         = time() - ( $effective_days * 86400 );
		$cmd            = null !== $command && '' !== trim( $command ) ? strtolower( trim( $command ) ) : null;
		$out            = null !== $outcome && '' !== trim( $outcome ) ? strtolower( trim( $outcome ) ) : null;
		$records        = [];

		foreach ( explode( "\n", trim( $raw ) ) as $line ) {
			$record = self::decode_record( $line );
			if ( null === $record ) {
				continue;
			}
			if ( $record['recorded_at'] < $cutoff ) {
				continue;
			}
			if ( null !== $cmd && $record['command_name'] !== $cmd && 0 !== strpos( $record['command_name'], $cmd . ' ' ) ) {
				continue;
			}
			if ( null !== $out && $record['outcome'] !== $out ) {
				continue;
			}
			$records[] = $record;
		}

		return $records;
	}

	/**
	 * Run a callback while holding a shared or exclusive flock on the stable history lock file.
	 *
	 * @template T
	 * @param int<0, 7>    $operation `LOCK_SH` or `LOCK_EX`.
	 * @param callable():T $callback  Work to execute while locked.
	 * @param T            $fallback  Value returned if locking fails.
	 * @return T
	 */
	private function with_lock( int $operation, callable $callback, $fallback ) {
		$lock_path = $this->directory . '/' . self::LOCK_FILENAME;
		$fp        = @fopen( $lock_path, 'c+b' );
		if ( false === $fp ) {
			return $fallback;
		}

		@chmod( $lock_path, 0600 );

		$locked = false;
		try {
			if ( ! flock( $fp, $operation ) ) {
				return $fallback;
			}
			$locked = true;
			return $callback();
		} finally {
			if ( $locked ) {
				flock( $fp, LOCK_UN );
			}
			fclose( $fp );
		}
	}

	/**
	 * Atomically write history contents to disk, restricting permissions to 0600 before writing bytes.
	 *
	 * @param string $target_path Final history file path.
	 * @param string $content     Serialized JSONL contents.
	 * @return bool
	 */
	private function atomic_write( string $target_path, string $content ): bool {
		try {
			$suffix = bin2hex( random_bytes( 6 ) );
		} catch ( \Throwable $e ) {
			$suffix = uniqid( '', true );
		}

		$tmp = $target_path . '.tmp.' . $suffix;
		$fp  = @fopen( $tmp, 'x+b' );
		if ( false === $fp ) {
			return false;
		}

		if ( 'Windows' !== PHP_OS_FAMILY && ! @chmod( $tmp, 0600 ) ) {
			fclose( $fp );
			@unlink( $tmp );
			return false;
		}

		$length  = strlen( $content );
		$written = 0;
		$ok      = true;

		while ( $written < $length ) {
			$chunk = fwrite( $fp, substr( $content, $written ) );
			if ( false === $chunk || 0 === $chunk ) {
				$ok = false;
				break;
			}
			$written += $chunk;
		}

		if ( $ok && ! fflush( $fp ) ) {
			$ok = false;
		}

		if ( ! fclose( $fp ) ) {
			$ok = false;
		}

		if ( ! $ok ) {
			@unlink( $tmp );
			return false;
		}

		if ( ! @rename( $tmp, $target_path ) ) {
			if ( 'Windows' === PHP_OS_FAMILY && is_file( $target_path ) ) {
				@unlink( $target_path );
				if ( @rename( $tmp, $target_path ) ) {
					return true;
				}
			}
			@unlink( $tmp );
			return false;
		}

		return true;
	}

	/**
	 * Decode and normalize a single JSONL history line.
	 *
	 * @param string $line Raw line.
	 * @return HistoryRecord|null
	 */
	private static function decode_record( string $line ): ?array {
		$trimmed = trim( $line );
		if ( '' === $trimmed ) {
			return null;
		}

		$decoded = json_decode( $trimmed, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['event_id'], $decoded['timestamp'], $decoded['command_name'] ) ) {
			return null;
		}

		$flags = [];
		if ( isset( $decoded['flags'] ) && is_array( $decoded['flags'] ) ) {
			foreach ( $decoded['flags'] as $flag ) {
				if ( is_string( $flag ) ) {
					$flags[] = $flag;
				}
			}
		}

		$event = [];
		if ( isset( $decoded['event'] ) && is_array( $decoded['event'] ) ) {
			foreach ( $decoded['event'] as $key => $value ) {
				if ( is_string( $key ) ) {
					$event[ $key ] = $value;
				}
			}
		}

		return [
			'event_id'          => is_string( $decoded['event_id'] ) ? $decoded['event_id'] : '',
			'timestamp'         => is_string( $decoded['timestamp'] ) ? $decoded['timestamp'] : '',
			'recorded_at'       => isset( $decoded['recorded_at'] ) && is_int( $decoded['recorded_at'] ) ? $decoded['recorded_at'] : 0,
			'event_name'        => isset( $decoded['event_name'] ) && is_string( $decoded['event_name'] ) ? $decoded['event_name'] : Event::NAME_COMMAND_EXECUTED,
			'command_name'      => is_string( $decoded['command_name'] ) ? $decoded['command_name'] : 'unknown',
			'command_root'      => isset( $decoded['command_root'] ) && is_string( $decoded['command_root'] ) ? $decoded['command_root'] : 'unknown',
			'command_origin'    => isset( $decoded['command_origin'] ) && is_string( $decoded['command_origin'] ) ? $decoded['command_origin'] : CommandInspector::ORIGIN_CUSTOM,
			'command_package'   => isset( $decoded['command_package'] ) && is_string( $decoded['command_package'] ) ? $decoded['command_package'] : null,
			'duration_ms'       => isset( $decoded['duration_ms'] ) && is_int( $decoded['duration_ms'] ) ? $decoded['duration_ms'] : 0,
			'peak_memory_mb'    => isset( $decoded['peak_memory_mb'] ) && is_numeric( $decoded['peak_memory_mb'] ) ? (float) $decoded['peak_memory_mb'] : 0.0,
			'outcome'           => isset( $decoded['outcome'] ) && is_string( $decoded['outcome'] ) ? $decoded['outcome'] : 'success',
			'failure_category'  => isset( $decoded['failure_category'] ) && is_string( $decoded['failure_category'] ) ? $decoded['failure_category'] : 'none',
			'flags'             => $flags,
			'php_minor_version' => isset( $decoded['php_minor_version'] ) && is_string( $decoded['php_minor_version'] ) ? $decoded['php_minor_version'] : 'unknown',
			'wp_version'        => isset( $decoded['wp_version'] ) && is_string( $decoded['wp_version'] ) ? $decoded['wp_version'] : null,
			'delivery_status'   => isset( $decoded['delivery_status'] ) && is_string( $decoded['delivery_status'] ) ? $decoded['delivery_status'] : Dispatcher::STATUS_LOCAL_ONLY,
			'event'             => $event,
		];
	}

	/**
	 * Compute the nearest-rank percentile from a sorted integer list.
	 *
	 * @param array<int, int> $sorted_values Ascending sorted values.
	 * @param float           $quantile      Quantile between 0.0 and 1.0.
	 * @return int
	 */
	private static function percentile( array $sorted_values, float $quantile ): int {
		$count = count( $sorted_values );
		if ( 0 === $count ) {
			return 0;
		}

		$index = max( 0, min( $count - 1, (int) ceil( $quantile * $count ) - 1 ) );

		return $sorted_values[ $index ];
	}
}
