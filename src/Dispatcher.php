<?php
/**
 * Non-blocking event dispatcher and queue flusher.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

use WP_CLI\Telemetry\Transport\TransportFactory;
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

	/**
	 * Valid per-event delivery status values.
	 *
	 * @var array<int, string>
	 */
	public const DELIVERY_STATUSES = [
		self::STATUS_SENT,
		self::STATUS_QUEUED,
		self::STATUS_FILE,
		self::STATUS_LOCAL_ONLY,
		self::STATUS_FAILED,
	];

	/**
	 * Constructor.
	 *
	 * @param Storage                 $storage        Local queue and lock storage.
	 * @param TransportInterface|null $transport      Optional explicit transport override.
	 * @param string|null             $worker_script  Optional path to bin/flush.php.
	 * @param string|null             $php_binary     Optional PHP CLI binary path.
	 */
	public function __construct(
		private Storage $storage,
		private ?TransportInterface $transport = null,
		private ?string $worker_script = null,
		private ?string $php_binary = null
	) {}

	/**
	 * Dispatch a single event according to the configured delivery mode.
	 *
	 * Never throws for built-in transports; returns a per-event delivery status:
	 * - `sent`: confirmed delivered in-process (sync/override/fallback flush).
	 * - `queued`: accepted into the local queue for background/deferred delivery.
	 * - `file`: written locally via the `file` transport.
	 * - `local_only`: skipped because telemetry is disabled or no remote/file transport is active.
	 * - `failed`: delivery or queue write failed.
	 *
	 * @param Event  $event  Telemetry event to send.
	 * @param Config $config Active telemetry configuration.
	 * @return string One of `Dispatcher::STATUS_*`.
	 */
	public function dispatch( Event $event, Config $config ): string {
		if ( ! $config->enabled || Config::TRANSPORT_NULL === $config->transport ) {
			return self::STATUS_LOCAL_ONLY;
		}

		// Programmatic transport overrides cannot be reconstructed by the detached worker process,
		// so send directly in-process without placing events into the shared built-in queue.
		if ( null !== $this->transport ) {
			return $this->transport->send( [ $event ] )->success
				? self::STATUS_SENT
				: self::STATUS_FAILED;
		}

		if ( ! $config->is_transport_configured() ) {
			return self::STATUS_LOCAL_ONLY;
		}

		// File transport is local disk I/O only — no need to queue and spawn a worker.
		if ( Config::TRANSPORT_FILE === $config->transport ) {
			return $this->resolve_transport( $config )->send( [ $event ] )->success
				? self::STATUS_FILE
				: self::STATUS_FAILED;
		}

		if ( Config::MODE_SYNC === $config->mode ) {
			if ( ! $this->storage->enqueue( $event ) ) {
				return self::STATUS_FAILED;
			}

			$result = $this->flush_now( $config );
			if ( ! $result->success ) {
				return self::STATUS_FAILED;
			}

			return $result->sent_count > 0 ? self::STATUS_SENT : self::STATUS_QUEUED;
		}

		// Async mode: append to queue and trigger a detached background flush if due.
		if ( ! $this->storage->enqueue( $event ) ) {
			return self::STATUS_FAILED;
		}

		if ( ! $this->should_spawn_worker( $config ) ) {
			return self::STATUS_QUEUED;
		}

		if ( ! $this->spawn_background_worker( $config ) ) {
			// Graceful fallback when proc_open is disabled.
			$result = $this->flush_now( $config );
			if ( ! $result->success ) {
				return self::STATUS_FAILED;
			}

			return $result->sent_count > 0 ? self::STATUS_SENT : self::STATUS_QUEUED;
		}

		return self::STATUS_QUEUED;
	}

	/**
	 * Synchronously drain and deliver all queued events under an exclusive flush lock.
	 *
	 * The shared queue only holds events intended for the built-in configured transport,
	 * so constructor-level custom transport overrides are never used to drain it unless
	 * explicitly passed via the `$transport` parameter. Undelivered events are safely
	 * re-queued for a future retry.
	 *
	 * @param Config                  $config    Active telemetry configuration.
	 * @param TransportInterface|null $transport Optional explicit per-call transport override.
	 * @return TransportResult
	 */
	public function flush_now( Config $config, ?TransportInterface $transport = null ): TransportResult {
		if ( null === $transport ) {
			if ( Config::TRANSPORT_NULL === $config->transport ) {
				return new TransportResult( false, 0, 0, '', 'Telemetry transport is set to "null" (local-only).' );
			}

			if ( ! $config->is_transport_configured() ) {
				return new TransportResult( false, 0, 0, '', 'Telemetry transport is not configured.' );
			}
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

			$active_transport = $transport ?? TransportFactory::create( $config );

			try {
				$result = $active_transport->send( $events );
			} catch ( \Throwable $e ) {
				if ( $this->should_requeue_after_failure( $clear_epoch_before ) ) {
					$this->storage->requeue( $events );
				}
				throw $e;
			}

			if ( $result->success ) {
				$this->storage->record_flush_time();
			} elseif ( $result->sent_count < count( $events ) && $this->should_requeue_after_failure( $clear_epoch_before ) ) {
				$remaining = array_slice( $events, $result->sent_count );
				$this->storage->requeue( $remaining );
			}

			return $result;
		} finally {
			$this->storage->release_flush_lock( $lock );
		}
	}

	/**
	 * Determine whether undelivered events should be returned to the queue after a failed send.
	 *
	 * Preserves events across a plain `wp telemetry disable`, but skips requeuing if the queue
	 * was explicitly purged via `clear_queue()` (e.g. `wp telemetry disable --clear-queue`)
	 * while the flush was in flight.
	 *
	 * @param int $clear_epoch_before Queue clear epoch observed prior to draining.
	 * @return bool
	 */
	private function should_requeue_after_failure( int $clear_epoch_before ): bool {
		return $this->storage->get_queue_clear_epoch() === $clear_epoch_before;
	}

	/**
	 * Resolve the active transport instance.
	 *
	 * Explicit `null` (local-only) transport takes precedence over programmatic overrides.
	 *
	 * @param Config $config Telemetry configuration.
	 * @return TransportInterface
	 */
	public function resolve_transport( Config $config ): TransportInterface {
		if ( null !== $this->transport && Config::TRANSPORT_NULL !== $config->transport ) {
			return $this->transport;
		}

		return TransportFactory::create( $config );
	}

	/**
	 * Determine whether enough time has elapsed since the last flush to spawn a worker.
	 *
	 * @param Config $config Telemetry configuration.
	 * @return bool
	 */
	public function should_spawn_worker( Config $config ): bool {
		if ( $config->flush_interval <= 0 ) {
			return true;
		}

		$last_flush = $this->storage->get_last_flush_at();
		if ( null === $last_flush ) {
			return true;
		}

		return ( time() - $last_flush ) >= $config->flush_interval;
	}

	/**
	 * Spawn the detached background flush worker (`bin/flush.php`).
	 *
	 * Writes transport configuration to a `0600` file rather than passing secrets
	 * in process arguments, and detaches stdin/stdout/stderr so the parent WP-CLI
	 * command returns immediately.
	 *
	 * @param Config $config Active telemetry configuration.
	 * @return bool True if the background worker was launched, false if unavailable.
	 */
	public function spawn_background_worker( Config $config ): bool {
		if ( ! function_exists( 'proc_open' ) || $this->is_function_disabled( 'proc_open' ) ) {
			return false;
		}

		$worker = $this->worker_script ?? dirname( __DIR__ ) . '/bin/flush.php';
		if ( ! is_file( $worker ) ) {
			return false;
		}

		if ( ! $this->storage->write_worker_config( $config ) ) {
			return false;
		}

		$php_bin     = $this->resolve_php_binary();
		$storage_dir = $this->storage->get_directory();

		if ( 'Windows' === PHP_OS_FAMILY ) {
			$cmd = sprintf(
				'start /B "" %s %s %s > NUL 2>&1',
				escapeshellarg( $php_bin ),
				escapeshellarg( $worker ),
				escapeshellarg( $storage_dir )
			);
		} else {
			$cmd = sprintf(
				'%s %s %s </dev/null >/dev/null 2>&1 &',
				escapeshellarg( $php_bin ),
				escapeshellarg( $worker ),
				escapeshellarg( $storage_dir )
			);
		}

		$descriptors = [
			0 => [ 'file', 'Windows' === PHP_OS_FAMILY ? 'NUL' : '/dev/null', 'r' ],
			1 => [ 'file', 'Windows' === PHP_OS_FAMILY ? 'NUL' : '/dev/null', 'w' ],
			2 => [ 'file', 'Windows' === PHP_OS_FAMILY ? 'NUL' : '/dev/null', 'w' ],
		];

		$process = @proc_open( $cmd, $descriptors, $pipes );
		if ( ! is_resource( $process ) ) {
			return false;
		}

		proc_close( $process );

		return true;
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
	private function is_function_disabled( string $function_name ): bool {
		$disabled = ini_get( 'disable_functions' );
		if ( false === $disabled || '' === trim( $disabled ) ) {
			return false;
		}

		$list = array_map( 'trim', explode( ',', strtolower( $disabled ) ) );

		return in_array( strtolower( $function_name ), $list, true );
	}
}
