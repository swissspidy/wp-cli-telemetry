<?php
/**
 * Non-blocking event dispatcher and queue flusher.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

use WP_CLI\Telemetry\Transport\FileTransport;
use WP_CLI\Telemetry\Transport\OtlpTransport;
use WP_CLI\Telemetry\Transport\TransportInterface;
use WP_CLI\Telemetry\Transport\TransportResult;

/**
 * Coordinates queuing events and delivering them via detached background workers
 * (default) or synchronously (fallback / explicit flush).
 */
final class Dispatcher {

	public const STATUS_SENT       = 'sent';
	public const STATUS_QUEUED     = 'queued';
	public const STATUS_FILE       = 'file';
	public const STATUS_LOCAL_ONLY = 'local_only';
	public const STATUS_FAILED     = 'failed';

	/** @var array<int, string> */
	public const DELIVERY_STATUSES = [
		self::STATUS_SENT,
		self::STATUS_QUEUED,
		self::STATUS_FILE,
		self::STATUS_LOCAL_ONLY,
		self::STATUS_FAILED,
	];

	/** @var Storage */
	private $storage;

	/** @var TransportInterface|null */
	private $transport;

	/** @var string|null */
	private $worker_script;

	/** @var string|null */
	private $php_binary;

	/**
	 * Constructor.
	 *
	 * @param Storage                 $storage       Local queue and lock storage.
	 * @param TransportInterface|null $transport     Optional explicit transport override.
	 * @param string|null             $worker_script Optional path to bin/flush.php.
	 * @param string|null             $php_binary    Optional PHP CLI binary path.
	 */
	public function __construct(
		Storage $storage,
		?TransportInterface $transport = null,
		?string $worker_script = null,
		?string $php_binary = null
	) {
		$this->storage       = $storage;
		$this->transport     = $transport;
		$this->worker_script = $worker_script;
		$this->php_binary    = $php_binary;
	}

	/**
	 * Dispatch a single event according to the configured delivery mode.
	 *
	 * @param Event  $event  Telemetry event to send.
	 * @param Config $config Active telemetry configuration.
	 * @return string One of `Dispatcher::STATUS_*`.
	 */
	public function dispatch( Event $event, Config $config ): string {
		if ( ! $config->enabled || Config::TRANSPORT_NULL === $config->transport ) {
			return self::STATUS_LOCAL_ONLY;
		}

		// Programmatic overrides run in-process without touching the shared queue.
		if ( null !== $this->transport ) {
			return $this->transport->send( [ $event ] )->success ? self::STATUS_SENT : self::STATUS_FAILED;
		}

		if ( ! $config->is_transport_configured() ) {
			return self::STATUS_LOCAL_ONLY;
		}

		if ( Config::TRANSPORT_FILE === $config->transport ) {
			$file_transport = self::create_transport( $config );
			return null !== $file_transport && $file_transport->send( [ $event ] )->success
				? self::STATUS_FILE
				: self::STATUS_FAILED;
		}

		if ( ! $this->storage->enqueue( $event ) ) {
			return self::STATUS_FAILED;
		}

		if ( Config::MODE_SYNC === $config->mode ) {
			return $this->flush_to_status( $config );
		}

		if ( ! $this->should_spawn_worker() ) {
			return self::STATUS_QUEUED;
		}

		return $this->spawn_background_worker( $config )
			? self::STATUS_QUEUED
			: $this->flush_to_status( $config );
	}

	/**
	 * Synchronously drain and deliver all queued events under an exclusive flush lock.
	 *
	 * @param Config                  $config    Active telemetry configuration.
	 * @param TransportInterface|null $transport Optional explicit per-call transport override.
	 * @return TransportResult
	 */
	public function flush_now( Config $config, ?TransportInterface $transport = null ): TransportResult {
		$active_transport = $transport ?? self::create_transport( $config );
		if ( null === $active_transport ) {
			return new TransportResult( false, 0, 0, '', 'Telemetry transport is set to "null" (local-only).' );
		}

		if ( null === $transport && ! $config->is_transport_configured() ) {
			return new TransportResult( false, 0, 0, '', 'Telemetry transport is not configured.' );
		}

		$lock = $this->storage->acquire_flush_lock();
		if ( null === $lock ) {
			return new TransportResult( true, 0, 0, '', 'Another flush process is already running.' );
		}

		try {
			$drained            = $this->storage->drain_queue_with_epoch();
			$clear_epoch_before = $drained['clear_epoch'];
			$events             = $drained['events'];
			if ( [] === $events ) {
				return new TransportResult( true, 0 );
			}

			try {
				$result = $active_transport->send( $events );
			} catch ( \Throwable $e ) {
				$this->storage->requeue( $events, $clear_epoch_before );
				throw $e;
			}

			if ( $result->success ) {
				$this->storage->record_flush_time();
			} elseif ( $result->sent_count < count( $events ) ) {
				$this->storage->requeue( array_slice( $events, $result->sent_count ), $clear_epoch_before );
			}

			return $result;
		} finally {
			$this->storage->release_flush_lock( $lock );
		}
	}

	/**
	 * Resolve the active transport instance, or null for `null` (local-only) transport.
	 *
	 * @param Config $config Telemetry configuration.
	 * @return TransportInterface|null
	 */
	public function resolve_transport( Config $config ): ?TransportInterface {
		if ( Config::TRANSPORT_NULL === $config->transport ) {
			return null;
		}

		return $this->transport ?? self::create_transport( $config );
	}

	/**
	 * Instantiate the built-in transport for a Config (or null for local-only mode).
	 *
	 * @param Config $config Telemetry configuration.
	 * @return TransportInterface|null
	 */
	public static function create_transport( Config $config ): ?TransportInterface {
		if ( Config::TRANSPORT_NULL === $config->transport ) {
			return null;
		}

		if ( Config::TRANSPORT_FILE === $config->transport ) {
			$path = '' !== $config->endpoint ? $config->endpoint : rtrim( $config->storage_dir, '/\\' ) . '/events.jsonl';
			return new FileTransport( $path );
		}

		return new OtlpTransport(
			$config->endpoint,
			$config->otlp_headers,
			$config->timeout,
			$config->otlp_endpoint_is_signal_specific,
			$config->resource_attributes
		);
	}

	/**
	 * Determine whether enough time has elapsed since the last flush to spawn a worker.
	 *
	 * @param int $flush_interval Minimum seconds between background flushes.
	 * @return bool
	 */
	public function should_spawn_worker( int $flush_interval = Config::FLUSH_INTERVAL ): bool {
		if ( $flush_interval <= 0 ) {
			return true;
		}

		$last_flush = $this->storage->get_last_flush_at();
		return null === $last_flush || ( time() - $last_flush ) >= $flush_interval;
	}

	/**
	 * Spawn the detached background flush worker (`bin/flush.php`).
	 *
	 * @param Config $config Active telemetry configuration.
	 * @return bool
	 */
	public function spawn_background_worker( Config $config ): bool {
		if ( ! function_exists( 'proc_open' ) || self::is_function_disabled( 'proc_open' ) ) {
			return false;
		}

		$worker = $this->worker_script ?? dirname( __DIR__ ) . '/bin/flush.php';
		if ( ! is_file( $worker ) || ! $this->storage->write_worker_config( $config ) ) {
			return false;
		}

		$php_bin     = $this->resolve_php_binary();
		$storage_dir = $this->storage->get_directory();
		$is_windows  = 'Windows' === PHP_OS_FAMILY;
		$null_device = $is_windows ? 'NUL' : '/dev/null';

		$cmd = $is_windows
			? sprintf( 'start /B "" %s %s %s > NUL 2>&1', escapeshellarg( $php_bin ), escapeshellarg( $worker ), escapeshellarg( $storage_dir ) )
			: sprintf( '%s %s %s </dev/null >/dev/null 2>&1 &', escapeshellarg( $php_bin ), escapeshellarg( $worker ), escapeshellarg( $storage_dir ) );

		$process = @proc_open(
			$cmd,
			[
				0 => [ 'file', $null_device, 'r' ],
				1 => [ 'file', $null_device, 'w' ],
				2 => [ 'file', $null_device, 'w' ],
			],
			$pipes
		);
		if ( ! is_resource( $process ) ) {
			return false;
		}

		proc_close( $process );

		return true;
	}

	/**
	 * Flush synchronously and map the result to a delivery status.
	 *
	 * @param Config $config Active telemetry configuration.
	 * @return string
	 */
	private function flush_to_status( Config $config ): string {
		$result = $this->flush_now( $config );
		if ( ! $result->success ) {
			return self::STATUS_FAILED;
		}

		return $result->sent_count > 0 ? self::STATUS_SENT : self::STATUS_QUEUED;
	}

	/**
	 * Resolve the PHP CLI binary path.
	 *
	 * @return string
	 */
	private function resolve_php_binary(): string {
		if ( null !== $this->php_binary && '' !== $this->php_binary ) {
			return $this->php_binary;
		}

		if ( function_exists( 'WP_CLI\Utils\get_php_binary' ) ) {
			$detected = \WP_CLI\Utils\get_php_binary();
			if ( is_string( $detected ) && '' !== $detected ) {
				return $detected;
			}
		}

		return PHP_BINARY;
	}

	/**
	 * Check whether a PHP function is listed in `disable_functions`.
	 *
	 * @param string $function_name Function name to check.
	 * @return bool
	 */
	private static function is_function_disabled( string $function_name ): bool {
		$disabled = ini_get( 'disable_functions' );
		if ( false === $disabled || '' === trim( $disabled ) ) {
			return false;
		}

		return in_array( strtolower( $function_name ), array_map( 'trim', explode( ',', strtolower( $disabled ) ) ), true );
	}
}
