<?php
/**
 * Factory selecting SQLite (preferred) or JSONL (fallback) for local telemetry history.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\History;

use WP_CLI\Telemetry\Config;

/**
 * Resolves the appropriate HistoryStoreInterface implementation for the current PHP environment.
 */
final class HistoryStoreFactory {

	/**
	 * Create a HistoryStoreInterface for the given configuration.
	 *
	 * Prefers SQLite when `pdo_sqlite` is available, falling back automatically to JSONL.
	 *
	 * @param Config $config Active telemetry configuration.
	 * @return HistoryStoreInterface
	 */
	public static function create( Config $config ): HistoryStoreInterface {
		$use_sqlite = match ( $config->history_driver ) {
			Config::HISTORY_DRIVER_JSONL  => false,
			Config::HISTORY_DRIVER_SQLITE => SqliteHistoryStore::is_supported(),
			default                       => SqliteHistoryStore::is_supported(),
		};

		if ( $use_sqlite ) {
			return new SqliteHistoryStore(
				$config->storage_dir,
				$config->history_retention_days,
				$config->history_max_events
			);
		}

		return new JsonlHistoryStore(
			$config->storage_dir,
			$config->history_retention_days,
			$config->history_max_events
		);
	}

	/**
	 * Clear local history across any existing storage backends (SQLite and/or JSONL)
	 * in the configured directory without creating unused backend files.
	 *
	 * @param Config $config Active telemetry configuration.
	 * @return int|false Total number of cleared events, or false if clearing any existing store failed.
	 */
	public static function clear_all( Config $config ): int|false {
		$total  = 0;
		$failed = false;

		$sqlite   = new SqliteHistoryStore(
			$config->storage_dir,
			$config->history_retention_days,
			$config->history_max_events
		);
		$db_path  = $sqlite->get_db_path();
		$wal_path = $db_path . '-wal';
		$shm_path = $db_path . '-shm';

		if ( SqliteHistoryStore::is_supported() && is_file( $db_path ) ) {
			$cleared = $sqlite->clear();
			if ( false === $cleared ) {
				$failed = true;
			} else {
				$total += $cleared;
			}
		} elseif ( is_file( $db_path ) || is_file( $wal_path ) || is_file( $shm_path ) ) {
			if ( ! self::unlink_if_exists( $db_path ) ) {
				$failed = true;
			} else {
				if ( ! self::unlink_if_exists( $wal_path ) ) {
					$failed = true;
				}
				if ( ! self::unlink_if_exists( $shm_path ) ) {
					$failed = true;
				}
			}
		}

		$jsonl = new JsonlHistoryStore(
			$config->storage_dir,
			$config->history_retention_days,
			$config->history_max_events
		);
		if ( is_file( $jsonl->get_file_path() ) ) {
			$cleared = $jsonl->clear();
			if ( false === $cleared ) {
				$failed = true;
			} else {
				$total += $cleared;
			}
		}

		return $failed ? false : $total;
	}

	/**
	 * Remove a file if it exists, returning false when an existing file cannot be deleted.
	 *
	 * @param string $path File path.
	 * @return bool
	 */
	private static function unlink_if_exists( string $path ): bool {
		if ( ! is_file( $path ) ) {
			return true;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Caller checks return value to report partial cleanup failure.
		return @unlink( $path );
	}
}
