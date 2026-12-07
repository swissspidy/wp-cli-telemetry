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
	 * Never throws; any failure is silently swallowed so WP-CLI execution is unaffected.
	 *
	 * @param Event  $event  Telemetry event to send.
	 * @param Config $config Active telemetry configuration.
	 * @return bool True if delivered (sync/file) or queued for background delivery (async), false otherwise.
	 */
	public function dispatch( Event $event, Config $config ): bool {
		if ( ! $config->enabled || ( null === $this->transport && ! $config->is_transport_configured() ) ) {
			return false;
		}

		if ( Config::TRANSPORT_NULL === $config->transport && null === $this->transport ) {
			return false;
		}

		// File transport is local disk I/O only — no need to queue and spawn a worker.
		if ( Config::TRANSPORT_FILE === $config->transport && null === $this->transport ) {
			return $this->resolve_transport( $config )->send( [ $event ] )->success;
		}

		if ( Config::MODE_SYNC === $config->mode ) {
			if ( ! $this->storage->enqueue( $event ) ) {
				return false;
			}

			return $this->flush_now( $config )->success;
		}

		// Async mode: append to queue and trigger a detached background flush if due.
		if ( ! $this->storage->enqueue( $event ) ) {
			return false;
		}

		if ( ! $this->should_spawn_worker( $config ) ) {
			return true;
		}

		if ( ! $this->spawn_background_worker( $config ) ) {
			// Graceful fallback when proc_open is disabled.
			return $this->flush_now( $config )->success;
		}

		return true;
	}

	/**
	 * Synchronously drain and deliver all queued events under an exclusive flush lock.
	 *
	 * Undelivered events are safely re-queued for a future retry.
	 *
	 * @param Config                  $config    Active telemetry configuration.
	 * @param TransportInterface|null $transport Optional transport override.
	 * @return TransportResult
	 */
	public function flush_now( Config $config, ?TransportInterface $transport = null ): TransportResult {
		if ( ! $config->is_transport_configured() ) {
			return new TransportResult( false, 0, 0, '', 'Telemetry transport is not configured.' );
		}

		$lock = $this->storage->acquire_flush_lock();
		if ( null === $lock ) {
			return new TransportResult( true, 0, 0, '', 'Another flush process is already running.' );
		}

		try {
			$events = $this->storage->drain_queue();
			if ( [] === $events ) {
				return new TransportResult( true, 0 );
			}

			$active_transport = $transport ?? $this->resolve_transport( $config );
			$result           = $active_transport->send( $events );

			if ( $result->success ) {
				$this->storage->record_flush_time();
			} elseif ( $result->sent_count < count( $events ) ) {
				$remaining = array_slice( $events, $result->sent_count );
				$this->storage->requeue( $remaining );
			}

			return $result;
		} finally {
			$this->storage->release_flush_lock( $lock );
		}
	}

	/**
	 * Resolve the active transport instance.
	 *
	 * @param Config $config Telemetry configuration.
	 * @return TransportInterface
	 */
	public function resolve_transport( Config $config ): TransportInterface {
		if ( null !== $this->transport ) {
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
