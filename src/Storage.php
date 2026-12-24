<?php
/**
 * Local file storage for anonymous client ID, preferences, and event queue.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

/**
 * Manages persistent state under `~/.wp-cli/telemetry/` with `0600` permissions,
 * exclusive file locking, and atomic temp+rename writes.
 */
final class Storage {

	private const CONFIG_FILENAME      = 'config.json';
	private const CONFIG_LOCK_FILENAME = 'config.lock';
	private const QUEUE_FILENAME       = 'queue.jsonl';
	private const LOCK_FILENAME        = 'flush.lock';
	private const WORKER_FILENAME      = 'worker-config.json';

	/** @var string */
	private $directory;

	/** @var int */
	private $max_queue_size;

	/**
	 * Constructor.
	 *
	 * @param string $directory      Storage directory path.
	 * @param int    $max_queue_size Maximum number of queued events retained on disk.
	 */
	public function __construct( string $directory, int $max_queue_size = Config::MAX_QUEUE_SIZE ) {
		$this->directory      = rtrim( $directory, '/\\' );
		$this->max_queue_size = $max_queue_size;
	}

	/** @return string */
	public function get_directory(): string {
		return $this->directory;
	}

	/** @return string */
	public function get_config_path(): string {
		return $this->directory . '/' . self::CONFIG_FILENAME;
	}

	/** @return string */
	public function get_config_lock_path(): string {
		return $this->directory . '/' . self::CONFIG_LOCK_FILENAME;
	}

	/** @return string */
	public function get_queue_path(): string {
		return $this->directory . '/' . self::QUEUE_FILENAME;
	}

	/** @return string */
	public function get_lock_path(): string {
		return $this->directory . '/' . self::LOCK_FILENAME;
	}

	/** @return string */
	public function get_worker_config_path(): string {
		return $this->directory . '/' . self::WORKER_FILENAME;
	}

	/**
	 * Read local `config.json` as an associative array.
	 *
	 * @return array<string, mixed>
	 */
	public function read_config(): array {
		return $this->read_json_file( $this->get_config_path() );
	}

	/**
	 * Write local `config.json` atomically with `0600` permissions.
	 *
	 * @param array<string, mixed> $data Configuration data to persist.
	 * @return bool
	 */
	public function write_config( array $data ): bool {
		if ( ! $this->ensure_directory() ) {
			return false;
		}

		$encoded = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		return false !== $encoded && $this->atomic_write( $this->get_config_path(), $encoded . "\n" );
	}

	/**
	 * Get or generate the persistent anonymous random UUIDv4 client ID.
	 *
	 * @return string
	 */
	public function get_or_create_client_id(): string {
		$config = $this->read_config();
		if ( self::has_valid_client_id( $config ) ) {
			/** @var string $existing_id */
			$existing_id = $config['client_id'];
			return $existing_id;
		}

		$client_id = Event::generate_uuid_v4();
		$this->mutate_config(
			static function ( array $current ) use ( &$client_id ): array {
				if ( self::has_valid_client_id( $current ) ) {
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
	 * @return string
	 */
	public function reset_client_id(): string {
		$client_id = Event::generate_uuid_v4();
		$this->update_config( [ 'client_id' => $client_id ] );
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
	 * Atomically merge updated keys and remove unset keys in `config.json` under `config.lock`.
	 *
	 * @param array<string, mixed> $updates    Key-value pairs to merge.
	 * @param array<int, string>   $unset_keys Keys to remove.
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
		return isset( $config['last_flush_at'] ) && is_int( $config['last_flush_at'] ) ? $config['last_flush_at'] : null;
	}

	/**
	 * Record the Unix timestamp of a flush attempt without overwriting concurrent updates.
	 *
	 * @param int|null $timestamp Unix timestamp (defaults to current time).
	 * @return bool
	 */
	public function record_flush_time( ?int $timestamp = null ): bool {
		return $this->update_config( [ 'last_flush_at' => $timestamp ?? time() ] );
	}

	/**
	 * Return the monotonic epoch counter incremented each time `clear_queue()` runs.
	 *
	 * @return int
	 */
	public function get_queue_clear_epoch(): int {
		$config = $this->read_config();
		return isset( $config['queue_clear_epoch'] ) && is_int( $config['queue_clear_epoch'] ) ? $config['queue_clear_epoch'] : 0;
	}

	/**
	 * Write the `0600` worker configuration snapshot so secrets stay out of CLI arguments.
	 *
	 * @param Config $config Active telemetry configuration.
	 * @return bool
	 */
	public function write_worker_config( Config $config ): bool {
		if ( ! $this->ensure_directory() ) {
			return false;
		}

		$encoded = json_encode( $config->to_worker_array(), JSON_UNESCAPED_SLASHES );
		return false !== $encoded && $this->atomic_write( $this->get_worker_config_path(), $encoded );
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
		$decoded = $this->read_json_file( $this->get_worker_config_path() );
		return [] !== $decoded ? Config::from_worker_array( $decoded ) : null;
	}

	/**
	 * Append a single event to the local JSONL queue, trimming oldest events over capacity.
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

		return $this->with_queue_lock(
			'c+b',
			function ( $fp ) use ( $encoded ): bool {
				$lines   = self::split_lines( stream_get_contents( $fp ) );
				$lines[] = $encoded;
				if ( count( $lines ) > $this->max_queue_size ) {
					$lines = array_slice( $lines, -$this->max_queue_size );
				}

				rewind( $fp );
				ftruncate( $fp, 0 );
				fwrite( $fp, implode( "\n", $lines ) . "\n" );
				fflush( $fp );
				return true;
			},
			false,
			true
		);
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
	 * Atomically capture `queue_clear_epoch` and drain all valid events under the same queue lock.
	 *
	 * @return array{events: array<int, Event>, clear_epoch: int}
	 */
	public function drain_queue_with_epoch(): array {
		if ( ! is_file( $this->get_queue_path() ) ) {
			return [
				'events'      => [],
				'clear_epoch' => $this->get_queue_clear_epoch(),
			];
		}

		return $this->with_queue_lock(
			'r+b',
			function ( $fp ): array {
				$clear_epoch = $this->get_queue_clear_epoch();
				$contents    = stream_get_contents( $fp );
				rewind( $fp );
				ftruncate( $fp, 0 );
				fflush( $fp );

				return [
					'events'      => self::decode_events( $contents ),
					'clear_epoch' => $clear_epoch,
				];
			},
			[
				'events'      => [],
				'clear_epoch' => $this->get_queue_clear_epoch(),
			]
		);
	}

	/**
	 * Re-prepend undelivered events back into the queue (skipping if `queue_clear_epoch` changed).
	 *
	 * @param array<int, Event> $events               Events that could not be delivered.
	 * @param int|null          $expected_clear_epoch Optional epoch observed when draining.
	 * @return bool
	 */
	public function requeue( array $events, ?int $expected_clear_epoch = null ): bool {
		if ( [] === $events ) {
			return true;
		}
		if ( ! $this->ensure_directory() ) {
			return false;
		}

		return $this->with_queue_lock(
			'c+b',
			function ( $fp ) use ( $events, $expected_clear_epoch ): bool {
				if ( null !== $expected_clear_epoch && $this->get_queue_clear_epoch() !== $expected_clear_epoch ) {
					return true;
				}

				$requeued = [];
				foreach ( $events as $event ) {
					$encoded = json_encode( $event->to_array(), JSON_UNESCAPED_SLASHES );
					if ( false !== $encoded ) {
						$requeued[] = $encoded;
					}
				}

				$merged = array_merge( $requeued, self::split_lines( stream_get_contents( $fp ) ) );
				if ( count( $merged ) > $this->max_queue_size ) {
					$merged = array_slice( $merged, -$this->max_queue_size );
				}

				rewind( $fp );
				ftruncate( $fp, 0 );
				if ( [] !== $merged ) {
					fwrite( $fp, implode( "\n", $merged ) . "\n" );
				}
				fflush( $fp );
				return true;
			},
			false,
			true
		);
	}

	/**
	 * Count currently queued events without modifying the queue.
	 *
	 * @return int
	 */
	public function get_queue_count(): int {
		$path = $this->get_queue_path();
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return 0;
		}

		return count( self::split_lines( @file_get_contents( $path ) ) );
	}

	/**
	 * Clear all pending events from the local queue and increment `queue_clear_epoch`.
	 *
	 * @return int|false Number of cleared events, or false on failure.
	 */
	public function clear_queue() {
		if ( ! is_file( $this->get_queue_path() ) ) {
			if ( is_dir( $this->directory ) && ! $this->bump_queue_clear_epoch() ) {
				return false;
			}
			return 0;
		}

		return $this->with_queue_lock(
			'r+b',
			function ( $fp ) {
				$contents = stream_get_contents( $fp );
				if ( false === $contents || ! $this->bump_queue_clear_epoch() ) {
					return false;
				}
				if ( ! rewind( $fp ) || ! ftruncate( $fp, 0 ) || ! fflush( $fp ) ) {
					return false;
				}

				return count( self::decode_events( $contents ) );
			},
			false
		);
	}

	/**
	 * Attempt to acquire an exclusive non-blocking flush lock.
	 *
	 * @return resource|null Lock file handle, or null if another flush holds it.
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
	 * @param resource $handle Lock file handle from `acquire_flush_lock()`.
	 * @return void
	 */
	public function release_flush_lock( $handle ): void {
		flock( $handle, LOCK_UN );
		fclose( $handle );
	}

	/**
	 * Run a callback while holding `LOCK_EX` on `queue.jsonl`.
	 *
	 * @template T
	 * @param string               $mode       fopen() mode.
	 * @param callable(resource):T $callback   Callback receiving the locked file handle.
	 * @param T                    $fallback   Value returned if locking fails.
	 * @param bool                 $chmod_0600 Whether to enforce 0600 permissions after closing.
	 * @return T
	 */
	private function with_queue_lock( string $mode, callable $callback, $fallback, bool $chmod_0600 = false ) {
		$path = $this->get_queue_path();
		$fp   = @fopen( $path, $mode );
		if ( false === $fp ) {
			return $fallback;
		}

		$locked = false;
		try {
			if ( ! flock( $fp, LOCK_EX ) ) {
				return $fallback;
			}
			$locked = true;
			$result = $callback( $fp );
		} finally {
			if ( $locked ) {
				flock( $fp, LOCK_UN );
			}
			fclose( $fp );
		}

		if ( $chmod_0600 ) {
			@chmod( $path, 0600 );
		}

		return $result;
	}

	/**
	 * Execute a read-modify-write update on `config.json` while holding `config.lock`.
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

		$locked = false;
		try {
			if ( ! flock( $fp, LOCK_EX ) ) {
				return false;
			}
			$locked = true;
			return $this->write_config( $mutator( $this->read_config() ) );
		} finally {
			if ( $locked ) {
				flock( $fp, LOCK_UN );
			}
			fclose( $fp );
		}
	}

	/**
	 * Atomically increment `queue_clear_epoch` in `config.json`.
	 *
	 * @return bool
	 */
	private function bump_queue_clear_epoch(): bool {
		return $this->mutate_config(
			static function ( array $config ): array {
				$current                     = isset( $config['queue_clear_epoch'] ) && is_int( $config['queue_clear_epoch'] ) ? $config['queue_clear_epoch'] : 0;
				$config['queue_clear_epoch'] = $current + 1;
				return $config;
			}
		);
	}

	/**
	 * Read and decode a JSON object file as an associative array.
	 *
	 * @param string $path File path.
	 * @return array<string, mixed>
	 */
	private function read_json_file( string $path ): array {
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
	 * Split raw file contents into non-empty trimmed lines.
	 *
	 * @param string|false $raw Raw file contents.
	 * @return array<int, string>
	 */
	private static function split_lines( $raw ): array {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return [];
		}

		return array_values(
			array_filter(
				explode( "\n", trim( $raw ) ),
				static function ( string $line ): bool {
					return '' !== trim( $line );
				}
			)
		);
	}

	/**
	 * Decode valid `Event` objects from raw JSONL queue contents.
	 *
	 * @param string|false $raw Raw queue contents.
	 * @return array<int, Event>
	 */
	private static function decode_events( $raw ): array {
		$events = [];
		foreach ( self::split_lines( $raw ) as $line ) {
			$decoded = json_decode( trim( $line ), true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}
			try {
				/** @var array<string, mixed> $decoded */
				$events[] = Event::from_array( $decoded );
			} catch ( \InvalidArgumentException $e ) {
				continue;
			}
		}

		return $events;
	}

	/**
	 * Check whether a decoded config array contains a valid UUIDv4 `client_id`.
	 *
	 * @param array<string, mixed> $config Decoded config array.
	 * @return bool
	 */
	private static function has_valid_client_id( array $config ): bool {
		return isset( $config['client_id'] )
			&& is_string( $config['client_id'] )
			&& 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $config['client_id'] );
	}

	/**
	 * Ensure the storage directory exists with `0700` permissions.
	 *
	 * @return bool
	 */
	private function ensure_directory(): bool {
		return is_dir( $this->directory ) || @mkdir( $this->directory, 0700, true ) || is_dir( $this->directory );
	}

	/**
	 * Write a file atomically via temp file + rename with `0600` permissions.
	 *
	 * @param string $target_path Final destination path.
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
