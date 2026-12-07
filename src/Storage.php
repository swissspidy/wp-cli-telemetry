<?php
/**
 * Local file storage for anonymous client ID, preferences, and event queue.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

/**
 * Manages persistent state under `~/.wp-cli/telemetry/` using restricted file permissions (0600)
 * and atomic advisory file locking (`flock`) to avoid race conditions across concurrent CLI runs.
 */
final class Storage {

	private const CONFIG_FILENAME      = 'config.json';
	private const CONFIG_LOCK_FILENAME = 'config.lock';
	private const QUEUE_FILENAME       = 'queue.jsonl';
	private const LOCK_FILENAME        = 'flush.lock';
	private const WORKER_FILENAME      = 'worker-config.json';

	/**
	 * Storage directory path.
	 *
	 * @var string
	 */
	private $directory;

	/**
	 * Maximum number of queued events retained on disk.
	 *
	 * @var int
	 */
	private $max_queue_size;

	/**
	 * Constructor.
	 *
	 * @param string $directory      Storage directory path.
	 * @param int    $max_queue_size Maximum number of queued events retained on disk.
	 */
	public function __construct(
		string $directory,
		int $max_queue_size = Config::DEFAULT_MAX_QUEUE_SIZE
	) {
		$this->directory      = $directory;
		$this->max_queue_size = $max_queue_size;
	}

	/**
	 * Return the storage directory path.
	 *
	 * @return string
	 */
	public function get_directory(): string {
		return $this->directory;
	}

	/**
	 * Return the path to the local config.json file.
	 *
	 * @return string
	 */
	public function get_config_path(): string {
		return rtrim( $this->directory, '/\\' ) . '/' . self::CONFIG_FILENAME;
	}

	/**
	 * Return the path to the local config.json lock file.
	 *
	 * @return string
	 */
	public function get_config_lock_path(): string {
		return rtrim( $this->directory, '/\\' ) . '/' . self::CONFIG_LOCK_FILENAME;
	}

	/**
	 * Return the path to the local queue.jsonl file.
	 *
	 * @return string
	 */
	public function get_queue_path(): string {
		return rtrim( $this->directory, '/\\' ) . '/' . self::QUEUE_FILENAME;
	}

	/**
	 * Return the path to the flush lock file.
	 *
	 * @return string
	 */
	public function get_lock_path(): string {
		return rtrim( $this->directory, '/\\' ) . '/' . self::LOCK_FILENAME;
	}

	/**
	 * Return the path to the restricted worker runtime configuration file.
	 *
	 * @return string
	 */
	public function get_worker_config_path(): string {
		return rtrim( $this->directory, '/\\' ) . '/' . self::WORKER_FILENAME;
	}

	/**
	 * Read the local config.json file as an associative array.
	 *
	 * @return array<string, mixed>
	 */
	public function read_config(): array {
		$path = $this->get_config_path();
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return [];
		}

		$contents = @file_get_contents( $path );
		if ( false === $contents || '' === trim( $contents ) ) {
			return [];
		}

		$decoded = json_decode( $contents, true );
		if ( ! is_array( $decoded ) ) {
			return [];
		}

		/** @var array<string, mixed> $decoded */
		return $decoded;
	}

	/**
	 * Write the local config.json file atomically with 0600 permissions.
	 *
	 * @param array<string, mixed> $data Configuration data to persist.
	 * @return bool
	 */
	public function write_config( array $data ): bool {
		if ( ! $this->ensure_directory() ) {
			return false;
		}

		$encoded = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			return false;
		}

		return $this->atomic_write( $this->get_config_path(), $encoded . "\n" );
	}

	/**
	 * Get or generate the persistent anonymous random UUIDv4 client ID.
	 *
	 * @return string
	 */
	public function get_or_create_client_id(): string {
		$config = $this->read_config();
		if ( $this->has_valid_client_id( $config ) ) {
			/** @var string $existing_id */
			$existing_id = $config['client_id'];
			return $existing_id;
		}

		$client_id = Event::generate_uuid_v4();

		$this->mutate_config(
			function ( array $current ) use ( &$client_id ): array {
				if ( $this->has_valid_client_id( $current ) ) {
					/** @var string $existing */
					$existing  = $current['client_id'];
					$client_id = $existing;
					return $current;
				}

				$current['client_id'] = $client_id;
				return $current;
			}
		);

		return $client_id;
	}

	/**
	 * Replace the stored anonymous client ID with a fresh UUIDv4.
	 *
	 * @return string The new client ID.
	 */
	public function reset_client_id(): string {
		$client_id = Event::generate_uuid_v4();

		$this->mutate_config(
			static function ( array $current ) use ( $client_id ): array {
				$current['client_id'] = $client_id;
				return $current;
			}
		);

		return $client_id;
	}

	/**
	 * Persist the local enabled/disabled user preference.
	 *
	 * @param bool $enabled Desired enabled state.
	 * @return bool
	 */
	public function set_enabled( bool $enabled ): bool {
		return $this->update_config( [ 'enabled' => $enabled ] );
	}

	/**
	 * Atomically merge updated keys and remove unset keys in local config.json
	 * under an exclusive file lock to prevent lost updates across concurrent processes.
	 *
	 * @param array<string, mixed> $updates    Key-value pairs to merge into config.json.
	 * @param array<int, string>   $unset_keys Keys to remove from config.json.
	 * @return bool
	 */
	public function update_config( array $updates, array $unset_keys = [] ): bool {
		return $this->mutate_config(
			static function ( array $config ) use ( $updates, $unset_keys ): array {
				foreach ( $unset_keys as $key ) {
					unset( $config[ $key ] );
				}

				foreach ( $updates as $key => $value ) {
					$config[ $key ] = $value;
				}

				return $config;
			}
		);
	}

	/**
	 * Return the Unix timestamp of the last successful flush, or null if never flushed.
	 *
	 * @return int|null
	 */
	public function get_last_flush_at(): ?int {
		$config = $this->read_config();
		if ( isset( $config['last_flush_at'] ) && is_int( $config['last_flush_at'] ) ) {
			return $config['last_flush_at'];
		}

		return null;
	}

	/**
	 * Record the Unix timestamp of a flush attempt without overwriting concurrent preference updates.
	 *
	 * @param int|null $timestamp Unix timestamp (defaults to current time).
	 * @return bool
	 */
	public function record_flush_time( ?int $timestamp = null ): bool {
		return $this->update_config( [ 'last_flush_at' => $timestamp ?? time() ] );
	}

	/**
	 * Return the monotonic epoch counter incremented each time clear_queue() runs.
	 *
	 * @return int
	 */
	public function get_queue_clear_epoch(): int {
		$config = $this->read_config();
		if ( isset( $config['queue_clear_epoch'] ) && is_int( $config['queue_clear_epoch'] ) ) {
			return $config['queue_clear_epoch'];
		}

		return 0;
	}

	/**
	 * Write the temporary worker configuration JSON with 0600 permissions so secrets
	 * are never exposed in process command-line arguments.
	 *
	 * @param Config $config Active telemetry configuration.
	 * @return bool
	 */
	public function write_worker_config( Config $config ): bool {
		if ( ! $this->ensure_directory() ) {
			return false;
		}

		$encoded = json_encode( $config->to_worker_array(), JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			return false;
		}

		return $this->atomic_write( $this->get_worker_config_path(), $encoded );
	}

	/**
	 * Remove the persisted worker configuration snapshot if present.
	 *
	 * @return void
	 */
	public function clear_worker_config(): void {
		$path = $this->get_worker_config_path();
		if ( is_file( $path ) ) {
			@unlink( $path );
		}
	}

	/**
	 * Read the restricted worker configuration file.
	 *
	 * @return Config|null
	 */
	public function read_worker_config(): ?Config {
		$path = $this->get_worker_config_path();
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		$contents = @file_get_contents( $path );
		if ( false === $contents || '' === trim( $contents ) ) {
			return null;
		}

		$decoded = json_decode( $contents, true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}

		/** @var array<string, mixed> $decoded */
		return Config::from_worker_array( $decoded );
	}

	/**
	 * Execute a read-modify-write update on config.json while holding an exclusive lock.
	 *
	 * @param callable(array<string, mixed>): array<string, mixed> $mutator Transformation callback.
	 * @return bool
	 */
	private function mutate_config( callable $mutator ): bool {
		if ( ! $this->ensure_directory() ) {
			return false;
		}

		$lock_path = $this->get_config_lock_path();
		$fp        = @fopen( $lock_path, 'c+b' );
		if ( false === $fp ) {
			return false;
		}

		@chmod( $lock_path, 0600 );

		try {
			if ( ! flock( $fp, LOCK_EX ) ) {
				return false;
			}

			$current = $this->read_config();
			$updated = $mutator( $current );

			return $this->write_config( $updated );
		} finally {
			flock( $fp, LOCK_UN );
			fclose( $fp );
		}
	}

	/**
	 * Check whether a decoded config array contains a valid UUIDv4 client_id.
	 *
	 * @param array<string, mixed> $config Decoded config.json array.
	 * @return bool
	 */
	private function has_valid_client_id( array $config ): bool {
		return isset( $config['client_id'] )
			&& is_string( $config['client_id'] )
			&& 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $config['client_id'] );
	}

	/**
	 * Append a single event to the local JSONL queue, trimming oldest events if over capacity.
	 *
	 * @param Event $event Telemetry event to enqueue.
	 * @return bool
	 */
	public function enqueue( Event $event ): bool {
		if ( ! $this->ensure_directory() ) {
			return false;
		}

		$encoded = json_encode( $event->to_array(), JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			return false;
		}

		$path = $this->get_queue_path();
		$fp   = @fopen( $path, 'c+b' );
		if ( false === $fp ) {
			return false;
		}

		try {
			if ( ! flock( $fp, LOCK_EX ) ) {
				return false;
			}

			$existing = stream_get_contents( $fp );
			$lines    = [];
			if ( is_string( $existing ) && '' !== trim( $existing ) ) {
				$lines = array_values(
					array_filter(
						explode( "\n", trim( $existing ) ),
						static function ( string $line ): bool {
							return '' !== trim( $line );
						}
					)
				);
			}

			$lines[] = $encoded;

			if ( count( $lines ) > $this->max_queue_size ) {
				$lines = array_slice( $lines, -$this->max_queue_size );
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
	 * Atomically drain all valid events from the local queue and truncate the file.
	 *
	 * @return array<int, Event>
	 */
	public function drain_queue(): array {
		return $this->drain_queue_with_epoch()['events'];
	}

	/**
	 * Atomically capture the queue clear epoch and drain all valid events under the same queue lock.
	 *
	 * Coordinates with clear_queue() (which bumps queue_clear_epoch under the same queue LOCK_EX)
	 * so post-clear events can never be tagged with a pre-clear epoch.
	 *
	 * @return array{events: array<int, Event>, clear_epoch: int}
	 */
	public function drain_queue_with_epoch(): array {
		$path = $this->get_queue_path();
		if ( ! is_file( $path ) ) {
			return [
				'events'      => [],
				'clear_epoch' => $this->get_queue_clear_epoch(),
			];
		}

		$fp = @fopen( $path, 'r+b' );
		if ( false === $fp ) {
			return [
				'events'      => [],
				'clear_epoch' => $this->get_queue_clear_epoch(),
			];
		}

		$events      = [];
		$clear_epoch = 0;

		try {
			if ( ! flock( $fp, LOCK_EX ) ) {
				return [
					'events'      => [],
					'clear_epoch' => $this->get_queue_clear_epoch(),
				];
			}

			$clear_epoch = $this->get_queue_clear_epoch();
			$contents    = stream_get_contents( $fp );
			rewind( $fp );
			ftruncate( $fp, 0 );
			fflush( $fp );
			flock( $fp, LOCK_UN );

			if ( is_string( $contents ) && '' !== trim( $contents ) ) {
				foreach ( explode( "\n", trim( $contents ) ) as $line ) {
					$trimmed = trim( $line );
					if ( '' === $trimmed ) {
						continue;
					}

					$decoded = json_decode( $trimmed, true );
					if ( ! is_array( $decoded ) ) {
						continue;
					}

					try {
						/** @var array<string, mixed> $decoded */
						$events[] = Event::from_array( $decoded );
					} catch ( \InvalidArgumentException $e ) {
						// Skip corrupted lines silently.
						continue;
					}
				}
			}
		} finally {
			fclose( $fp );
		}

		return [
			'events'      => $events,
			'clear_epoch' => $clear_epoch,
		];
	}

	/**
	 * Re-prepend undelivered events back into the queue (respecting max_queue_size).
	 *
	 * When `$expected_clear_epoch` is provided, verifies under the same exclusive queue lock
	 * used by `clear_queue()` that no purge occurred since the batch was drained; if the epoch
	 * changed, skips requeuing so purged events are never restored.
	 *
	 * @param array<int, Event> $events               Events that could not be delivered.
	 * @param int|null          $expected_clear_epoch Optional queue clear epoch observed when draining.
	 * @return bool
	 */
	public function requeue( array $events, ?int $expected_clear_epoch = null ): bool {
		if ( [] === $events ) {
			return true;
		}

		if ( ! $this->ensure_directory() ) {
			return false;
		}

		$path = $this->get_queue_path();
		$fp   = @fopen( $path, 'c+b' );
		if ( false === $fp ) {
			return false;
		}

		$locked = false;

		try {
			if ( ! flock( $fp, LOCK_EX ) ) {
				return false;
			}
			$locked = true;

			if ( null !== $expected_clear_epoch && $this->get_queue_clear_epoch() !== $expected_clear_epoch ) {
				return true;
			}

			$existing_raw   = stream_get_contents( $fp );
			$existing_lines = [];
			if ( is_string( $existing_raw ) && '' !== trim( $existing_raw ) ) {
				$existing_lines = array_values(
					array_filter(
						explode( "\n", trim( $existing_raw ) ),
						static function ( string $line ): bool {
							return '' !== trim( $line );
						}
					)
				);
			}

			$requeued_lines = [];
			foreach ( $events as $event ) {
				$encoded = json_encode( $event->to_array(), JSON_UNESCAPED_SLASHES );
				if ( false !== $encoded ) {
					$requeued_lines[] = $encoded;
				}
			}

			$merged = array_merge( $requeued_lines, $existing_lines );
			if ( count( $merged ) > $this->max_queue_size ) {
				$merged = array_slice( $merged, -$this->max_queue_size );
			}

			rewind( $fp );
			ftruncate( $fp, 0 );
			if ( [] !== $merged ) {
				fwrite( $fp, implode( "\n", $merged ) . "\n" );
			}
			fflush( $fp );
		} finally {
			if ( $locked ) {
				flock( $fp, LOCK_UN );
			}
			fclose( $fp );
		}

		@chmod( $path, 0600 );

		return true;
	}

	/**
	 * Count the number of currently queued events without modifying the queue.
	 *
	 * @return int
	 */
	public function get_queue_count(): int {
		$path = $this->get_queue_path();
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return 0;
		}

		$contents = @file_get_contents( $path );
		if ( false === $contents || '' === trim( $contents ) ) {
			return 0;
		}

		$lines = array_filter(
			explode( "\n", trim( $contents ) ),
			static function ( string $line ): bool {
				return '' !== trim( $line );
			}
		);

		return count( $lines );
	}

	/**
	 * Clear all pending events from the local queue.
	 *
	 * @return int|false Number of cleared events, or false if the queue file could not be cleared.
	 */
	public function clear_queue() {
		$path = $this->get_queue_path();
		if ( ! is_file( $path ) ) {
			if ( is_dir( $this->directory ) && ! $this->bump_queue_clear_epoch() ) {
				return false;
			}

			return 0;
		}

		$fp = @fopen( $path, 'r+b' );
		if ( false === $fp ) {
			return false;
		}

		$cleared = 0;

		try {
			if ( ! flock( $fp, LOCK_EX ) ) {
				return false;
			}

			$contents = stream_get_contents( $fp );
			if ( false === $contents ) {
				return false;
			}

			// Persist the clear epoch under the queue lock before truncating so any concurrent
			// drain_queue_with_epoch() is strictly ordered and epoch persistence failure aborts cleanly.
			if ( ! $this->bump_queue_clear_epoch() ) {
				return false;
			}

			if ( ! rewind( $fp ) || ! ftruncate( $fp, 0 ) || ! fflush( $fp ) ) {
				return false;
			}

			if ( '' !== trim( $contents ) ) {
				foreach ( explode( "\n", trim( $contents ) ) as $line ) {
					$trimmed = trim( $line );
					if ( '' === $trimmed ) {
						continue;
					}

					$decoded = json_decode( $trimmed, true );
					if ( ! is_array( $decoded ) ) {
						continue;
					}

					try {
						/** @var array<string, mixed> $decoded */
						Event::from_array( $decoded );
						++$cleared;
					} catch ( \InvalidArgumentException $e ) {
						continue;
					}
				}
			}
		} finally {
			flock( $fp, LOCK_UN );
			fclose( $fp );
		}

		return $cleared;
	}

	/**
	 * Atomically increment the queue_clear_epoch counter in config.json.
	 *
	 * @return bool
	 */
	private function bump_queue_clear_epoch(): bool {
		return $this->mutate_config(
			static function ( array $config ): array {
				$current                     = isset( $config['queue_clear_epoch'] ) && is_int( $config['queue_clear_epoch'] )
					? $config['queue_clear_epoch']
					: 0;
				$config['queue_clear_epoch'] = $current + 1;

				return $config;
			}
		);
	}

	/**
	 * Attempt to acquire an exclusive non-blocking flush lock.
	 *
	 * Returns the open file handle on success (caller MUST pass it to release_flush_lock()),
	 * or null if another worker already holds the lock.
	 *
	 * @return resource|null
	 */
	public function acquire_flush_lock() {
		if ( ! $this->ensure_directory() ) {
			return null;
		}

		$fp = @fopen( $this->get_lock_path(), 'c+b' );
		if ( false === $fp ) {
			return null;
		}

		if ( ! flock( $fp, LOCK_EX | LOCK_NB ) ) {
			fclose( $fp );
			return null;
		}

		@chmod( $this->get_lock_path(), 0600 );

		return $fp;
	}

	/**
	 * Release a previously acquired flush lock handle.
	 *
	 * @param resource $handle Lock file handle from acquire_flush_lock().
	 * @return void
	 */
	public function release_flush_lock( $handle ): void {
		flock( $handle, LOCK_UN );
		fclose( $handle );
	}

	/**
	 * Ensure the storage directory exists with owner-only permissions (0700).
	 *
	 * @return bool
	 */
	private function ensure_directory(): bool {
		if ( is_dir( $this->directory ) ) {
			return true;
		}

		return @mkdir( $this->directory, 0700, true ) || is_dir( $this->directory );
	}

	/**
	 * Write a file atomically via temporary file + rename with 0600 permissions.
	 *
	 * @param string $target_path Final destination file path.
	 * @param string $content     File content.
	 * @return bool
	 */
	private function atomic_write( string $target_path, string $content ): bool {
		$tmp_path = $target_path . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		if ( false === @file_put_contents( $tmp_path, $content, LOCK_EX ) ) {
			return false;
		}

		@chmod( $tmp_path, 0600 );

		if ( ! @rename( $tmp_path, $target_path ) ) {
			@unlink( $tmp_path );
			return false;
		}

		return true;
	}
}
