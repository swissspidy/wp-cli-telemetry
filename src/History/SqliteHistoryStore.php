<?php
/**
 * SQLite-backed local telemetry history store.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\History;

use PDO;
use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Dispatcher;
use WP_CLI\Telemetry\Event;

/**
 * Stores anonymized local telemetry history in `~/.wp-cli/telemetry/history.sqlite`
 * using PDO SQLite with WAL mode, busy_timeout, 0600 permissions, and rolling retention.
 *
 * @phpstan-import-type HistoryRecord from HistoryStoreInterface
 * @phpstan-import-type StatsSummary from HistoryStoreInterface
 */
final class SqliteHistoryStore implements HistoryStoreInterface {

	private const DB_FILENAME = 'history.sqlite';

	/**
	 * Lazily initialized PDO connection.
	 *
	 * @var PDO|null
	 */
	private $pdo = null;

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
	 * Maximum rows retained in SQLite.
	 *
	 * @var int
	 */
	private $max_events;

	/**
	 * Constructor.
	 *
	 * @param string $directory      Storage directory path.
	 * @param int    $retention_days Maximum age in days before events are pruned.
	 * @param int    $max_events     Maximum rows retained in SQLite.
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
		return Config::HISTORY_DRIVER_SQLITE;
	}

	/**
	 * Return the SQLite database file path.
	 *
	 * @return string
	 */
	public function get_db_path(): string {
		return rtrim( $this->directory, '/\\' ) . '/' . self::DB_FILENAME;
	}

	/**
	 * Check whether PDO SQLite is available in the current PHP runtime.
	 *
	 * @return bool
	 */
	public static function is_supported(): bool {
		return extension_loaded( 'pdo_sqlite' ) && class_exists( PDO::class );
	}

	/**
	 * Record an anonymized event in SQLite and prune old entries.
	 *
	 * @param Event  $event           Anonymized telemetry event.
	 * @param string $delivery_status Per-event delivery status (`Dispatcher::STATUS_*`).
	 * @return bool
	 */
	public function record( Event $event, string $delivery_status = Dispatcher::STATUS_LOCAL_ONLY ): bool {
		$status = in_array( $delivery_status, Dispatcher::DELIVERY_STATUSES, true )
			? $delivery_status
			: Dispatcher::STATUS_LOCAL_ONLY;

		try {
			$pdo          = $this->connect();
			$payload_json = json_encode( $event->to_array(), JSON_UNESCAPED_SLASHES );
			$flags_json   = json_encode( $event->command['flags'], JSON_UNESCAPED_SLASHES );
			if ( false === $payload_json || false === $flags_json ) {
				return false;
			}

			$recorded_at = $this->timestamp_to_unix( $event->timestamp );

			$pdo->beginTransaction();

			try {
				$stmt = $pdo->prepare(
					'INSERT OR REPLACE INTO telemetry_events (
						event_id,
						timestamp,
						recorded_at,
						command_name,
						command_root,
						command_origin,
						command_package,
						flags_json,
						duration_ms,
						peak_memory_mb,
						outcome,
						failure_category,
						php_minor_version,
						wp_version,
						sent,
						delivery_status,
						payload_json
					) VALUES (
						:event_id,
						:timestamp,
						:recorded_at,
						:command_name,
						:command_root,
						:command_origin,
						:command_package,
						:flags_json,
						:duration_ms,
						:peak_memory_mb,
						:outcome,
						:failure_category,
						:php_minor_version,
						:wp_version,
						:sent,
						:delivery_status,
						:payload_json
					)'
				);

				$stmt->execute(
					[
						':event_id'          => $event->event_id,
						':timestamp'         => $event->timestamp,
						':recorded_at'       => $recorded_at,
						':command_name'      => $event->command['name'],
						':command_root'      => $event->command['root'],
						':command_origin'    => $event->command['origin'],
						':command_package'   => $event->command['package'],
						':flags_json'        => $flags_json,
						':duration_ms'       => $event->command['duration_ms'],
						':peak_memory_mb'    => $event->command['peak_memory_mb'],
						':outcome'           => $event->command['outcome'],
						':failure_category'  => $event->command['failure_category'],
						':php_minor_version' => $event->environment['php_minor_version'],
						':wp_version'        => $event->wordpress['version'],
						':sent'              => Dispatcher::STATUS_SENT === $status ? 1 : 0,
						':delivery_status'   => $status,
						':payload_json'      => $payload_json,
					]
				);

				$this->prune( $pdo );
				$pdo->commit();
			} catch ( \Throwable $e ) {
				if ( $pdo->inTransaction() ) {
					$pdo->rollBack();
				}
				throw $e;
			}

			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Fetch recent history records in reverse chronological order.
	 *
	 * @param int         $limit          Maximum records to return.
	 * @param string|null $command_filter Optional command prefix filter.
	 * @return array<int, HistoryRecord>
	 */
	public function recent( int $limit = 20, ?string $command_filter = null ): array {
		if ( ! is_file( $this->get_db_path() ) ) {
			return [];
		}

		$limit  = max( 1, min( 1000, $limit ) );
		$cutoff = time() - ( $this->retention_days * 86400 );

		try {
			$pdo = $this->connect();

			if ( null !== $command_filter && '' !== trim( $command_filter ) ) {
				$prefix = strtolower( trim( $command_filter ) );
				$stmt   = $pdo->prepare(
					'SELECT * FROM telemetry_events
					 WHERE recorded_at >= :cutoff
					   AND (command_name = :exact OR command_name LIKE :prefix)
					 ORDER BY recorded_at DESC, timestamp DESC, id DESC
					 LIMIT :limit'
				);
				$stmt->bindValue( ':cutoff', $cutoff, PDO::PARAM_INT );
				$stmt->bindValue( ':exact', $prefix, PDO::PARAM_STR );
				$stmt->bindValue( ':prefix', $prefix . ' %', PDO::PARAM_STR );
				$stmt->bindValue( ':limit', $limit, PDO::PARAM_INT );
				$stmt->execute();
			} else {
				$stmt = $pdo->prepare(
					'SELECT * FROM telemetry_events
					 WHERE recorded_at >= :cutoff
					 ORDER BY recorded_at DESC, timestamp DESC, id DESC
					 LIMIT :limit'
				);
				$stmt->bindValue( ':cutoff', $cutoff, PDO::PARAM_INT );
				$stmt->bindValue( ':limit', $limit, PDO::PARAM_INT );
				$stmt->execute();
			}

			$rows    = $stmt->fetchAll( PDO::FETCH_ASSOC );
			$records = [];
			foreach ( $rows as $row ) {
				if ( is_array( $row ) ) {
					/** @var array<string, mixed> $row */
					$records[] = $this->row_to_record( $row );
				}
			}

			return $records;
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * Compute aggregate local usage statistics over the given lookback window.
	 *
	 * @param int $days Number of days to include (0 = all retained history).
	 * @param int $top  Maximum top commands and flags to include.
	 * @return StatsSummary
	 */
	public function summarize( int $days = 30, int $top = 10 ): array {
		if ( ! is_file( $this->get_db_path() ) ) {
			return StatsAggregator::aggregate( $this->get_driver(), [], $days, $top );
		}

		try {
			$pdo              = $this->connect();
			$retention_cutoff = time() - ( $this->retention_days * 86400 );
			$cutoff           = $days > 0
				? max( $retention_cutoff, time() - ( $days * 86400 ) )
				: $retention_cutoff;

			$stmt = $pdo->prepare(
				'SELECT * FROM telemetry_events WHERE recorded_at >= :cutoff ORDER BY recorded_at DESC, timestamp DESC, id DESC'
			);
			$stmt->bindValue( ':cutoff', $cutoff, PDO::PARAM_INT );
			$stmt->execute();

			$rows    = $stmt->fetchAll( PDO::FETCH_ASSOC );
			$records = [];
			foreach ( $rows as $row ) {
				if ( is_array( $row ) ) {
					/** @var array<string, mixed> $row */
					$records[] = $this->row_to_record( $row );
				}
			}

			return StatsAggregator::aggregate( $this->get_driver(), $records, $days, $top );
		} catch ( \Throwable $e ) {
			return StatsAggregator::aggregate( $this->get_driver(), [], $days, $top );
		}
	}

	/**
	 * Return the total number of retained events in SQLite within the retention window.
	 *
	 * @return int
	 */
	public function count(): int {
		if ( ! is_file( $this->get_db_path() ) ) {
			return 0;
		}

		try {
			$pdo    = $this->connect();
			$cutoff = time() - ( $this->retention_days * 86400 );
			$stmt   = $pdo->prepare( 'SELECT COUNT(*) FROM telemetry_events WHERE recorded_at >= :cutoff' );
			$stmt->bindValue( ':cutoff', $cutoff, PDO::PARAM_INT );
			$stmt->execute();

			$val = $stmt->fetchColumn();
			return is_numeric( $val ) ? (int) $val : 0;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Clear all events from the SQLite history table.
	 *
	 * @return int|false Number of deleted records, or false on failure.
	 */
	public function clear() {
		if ( ! is_file( $this->get_db_path() ) ) {
			return 0;
		}

		try {
			$pdo     = $this->connect();
			$deleted = $pdo->exec( 'DELETE FROM telemetry_events' );
			return false !== $deleted ? $deleted : false;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Open (and initialize if needed) the SQLite database connection.
	 *
	 * @return PDO
	 */
	private function connect(): PDO {
		if ( null !== $this->pdo ) {
			return $this->pdo;
		}

		if ( ! is_dir( $this->directory ) ) {
			@mkdir( $this->directory, 0700, true );
		}

		$db_path = $this->get_db_path();
		$is_new  = ! is_file( $db_path );

		$pdo = new PDO( 'sqlite:' . $db_path );
		$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$pdo->exec( 'PRAGMA busy_timeout = 1000' );
		$pdo->exec( 'PRAGMA journal_mode = WAL' );
		$pdo->exec(
			'CREATE TABLE IF NOT EXISTS telemetry_events (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				event_id TEXT NOT NULL UNIQUE,
				timestamp TEXT NOT NULL,
				recorded_at INTEGER NOT NULL,
				command_name TEXT NOT NULL,
				command_root TEXT NOT NULL,
				command_origin TEXT NOT NULL,
				command_package TEXT NULL,
				flags_json TEXT NOT NULL,
				duration_ms INTEGER NOT NULL,
				peak_memory_mb REAL NOT NULL,
				outcome TEXT NOT NULL,
				failure_category TEXT NOT NULL,
				php_minor_version TEXT NOT NULL,
				wp_version TEXT NULL,
				sent INTEGER NOT NULL DEFAULT 0,
				delivery_status TEXT NOT NULL DEFAULT \'local_only\',
				payload_json TEXT NOT NULL
			)'
		);
		$this->ensure_delivery_status_column( $pdo );
		$pdo->exec( 'CREATE INDEX IF NOT EXISTS idx_telemetry_recorded_at ON telemetry_events (recorded_at)' );
		$pdo->exec( 'CREATE INDEX IF NOT EXISTS idx_telemetry_command_name ON telemetry_events (command_name)' );

		if ( $is_new ) {
			@chmod( $db_path, 0600 );
		}

		$this->pdo = $pdo;

		return $pdo;
	}

	/**
	 * Ensure pre-existing SQLite databases have the `delivery_status` column,
	 * running the schema check, column addition, and legacy backfill atomically
	 * inside a `BEGIN IMMEDIATE` transaction to prevent concurrent migration races.
	 *
	 * @param PDO $pdo Active PDO connection.
	 * @return void
	 */
	private function ensure_delivery_status_column( PDO $pdo ): void {
		if ( $this->has_delivery_status_column( $pdo ) ) {
			return;
		}

		$this->migrate_delivery_status_column( $pdo );
	}

	/**
	 * Add and backfill the `delivery_status` column inside a `BEGIN IMMEDIATE` transaction.
	 *
	 * @param PDO $pdo Active PDO connection.
	 * @return void
	 */
	private function migrate_delivery_status_column( PDO $pdo ): void {
		$pdo->exec( 'BEGIN IMMEDIATE' );

		try {
			if ( ! $this->has_delivery_status_column( $pdo ) ) {
				$pdo->exec( "ALTER TABLE telemetry_events ADD COLUMN delivery_status TEXT NOT NULL DEFAULT 'local_only'" );
				$pdo->exec( "UPDATE telemetry_events SET delivery_status = 'sent' WHERE sent = 1" );
			}

			$pdo->exec( 'COMMIT' );
		} catch ( \Throwable $e ) {
			try {
				$pdo->exec( 'ROLLBACK' );
			} catch ( \Throwable $rollback_error ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Ignore rollback failures so the original exception propagates.
			}
			throw $e;
		}
	}

	/**
	 * Check whether the `telemetry_events` table already has the `delivery_status` column.
	 *
	 * @param PDO $pdo Active PDO connection.
	 * @return bool
	 */
	private function has_delivery_status_column( PDO $pdo ): bool {
		$stmt = $pdo->query( 'PRAGMA table_info(telemetry_events)' );
		if ( false === $stmt ) {
			return true;
		}

		foreach ( $stmt->fetchAll( PDO::FETCH_ASSOC ) as $column ) {
			if ( is_array( $column ) && isset( $column['name'] ) && 'delivery_status' === $column['name'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Prune rows older than retention_days or exceeding max_events.
	 *
	 * @param PDO $pdo Active PDO connection.
	 * @return void
	 */
	private function prune( PDO $pdo ): void {
		$cutoff = time() - ( $this->retention_days * 86400 );
		$stmt   = $pdo->prepare( 'DELETE FROM telemetry_events WHERE recorded_at < :cutoff' );
		$stmt->bindValue( ':cutoff', $cutoff, PDO::PARAM_INT );
		$stmt->execute();

		$cap_stmt = $pdo->prepare(
			'DELETE FROM telemetry_events
			 WHERE id NOT IN (
				SELECT id FROM telemetry_events ORDER BY recorded_at DESC, timestamp DESC, id DESC LIMIT :max_events
			 )'
		);
		$cap_stmt->bindValue( ':max_events', $this->max_events, PDO::PARAM_INT );
		$cap_stmt->execute();
	}

	/**
	 * Convert a SQLite row into a typed HistoryRecord.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return HistoryRecord
	 */
	private function row_to_record( array $row ): array {
		$flags = [];
		if ( isset( $row['flags_json'] ) && is_string( $row['flags_json'] ) ) {
			$decoded_flags = json_decode( $row['flags_json'], true );
			if ( is_array( $decoded_flags ) ) {
				foreach ( $decoded_flags as $flag ) {
					if ( is_string( $flag ) ) {
						$flags[] = $flag;
					}
				}
			}
		}

		$event = [];
		if ( isset( $row['payload_json'] ) && is_string( $row['payload_json'] ) ) {
			$decoded_event = json_decode( $row['payload_json'], true );
			if ( is_array( $decoded_event ) ) {
				/** @var array<string, mixed> $decoded_event */
				$event = $decoded_event;
			}
		}

		$delivery_status = isset( $row['delivery_status'] ) && is_string( $row['delivery_status'] ) && in_array( $row['delivery_status'], Dispatcher::DELIVERY_STATUSES, true )
			? $row['delivery_status']
			: ( ! empty( $row['sent'] ) ? Dispatcher::STATUS_SENT : Dispatcher::STATUS_LOCAL_ONLY );

		return [
			'event_id'          => isset( $row['event_id'] ) && is_string( $row['event_id'] ) ? $row['event_id'] : '',
			'timestamp'         => isset( $row['timestamp'] ) && is_string( $row['timestamp'] ) ? $row['timestamp'] : '',
			'recorded_at'       => isset( $row['recorded_at'] ) && is_numeric( $row['recorded_at'] ) ? (int) $row['recorded_at'] : 0,
			'command_name'      => isset( $row['command_name'] ) && is_string( $row['command_name'] ) ? $row['command_name'] : 'unknown',
			'command_root'      => isset( $row['command_root'] ) && is_string( $row['command_root'] ) ? $row['command_root'] : 'unknown',
			'command_origin'    => isset( $row['command_origin'] ) && is_string( $row['command_origin'] ) ? $row['command_origin'] : 'custom',
			'command_package'   => isset( $row['command_package'] ) && is_string( $row['command_package'] ) ? $row['command_package'] : null,
			'flags'             => $flags,
			'duration_ms'       => isset( $row['duration_ms'] ) && is_numeric( $row['duration_ms'] ) ? (int) $row['duration_ms'] : 0,
			'peak_memory_mb'    => isset( $row['peak_memory_mb'] ) && is_numeric( $row['peak_memory_mb'] ) ? (float) $row['peak_memory_mb'] : 0.0,
			'outcome'           => isset( $row['outcome'] ) && is_string( $row['outcome'] ) ? $row['outcome'] : 'error',
			'failure_category'  => isset( $row['failure_category'] ) && is_string( $row['failure_category'] ) ? $row['failure_category'] : 'none',
			'php_minor_version' => isset( $row['php_minor_version'] ) && is_string( $row['php_minor_version'] ) ? $row['php_minor_version'] : 'unknown',
			'wp_version'        => isset( $row['wp_version'] ) && is_string( $row['wp_version'] ) ? $row['wp_version'] : null,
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
