<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Dispatcher;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;
use WP_CLI\Telemetry\Storage;
use WP_CLI\Telemetry\Transport\OtlpTransport;
use WP_CLI\Telemetry\Transport\TransportInterface;
use WP_CLI\Telemetry\Transport\TransportResult;
use WP_CLI\Tests\TestCase;

final class DispatcherTest extends TestCase {

	/** @var string */
	private $temp_dir;

	protected function set_up(): void {
		parent::set_up();
		$this->temp_dir = sys_get_temp_dir() . '/wp-cli-telemetry-dispatch-' . bin2hex( random_bytes( 6 ) );
	}

	protected function tear_down(): void {
		$this->remove_directory( $this->temp_dir );
		parent::tear_down();
	}

	public function test_disabled_config_does_not_enqueue_or_send(): void {
		$storage    = new Storage( $this->temp_dir );
		$requests   = [];
		$transport  = $this->make_fake_otlp( $requests, [ 200 ] );
		$dispatcher = new Dispatcher( $storage, $transport );

		$config = Config::from_sources(
			[
				'transport' => 'otlp',
				'endpoint'  => 'https://otlp.example.com',
				'mode'      => 'sync',
			],
			[],
			[ 'DO_NOT_TRACK' => '1' ],
			$this->temp_dir
		);

		$dispatcher->dispatch( $this->make_event( $storage ), $config );

		$this->assertSame( 0, $storage->get_queue_count() );
		$this->assertCount( 0, $requests );
	}

	public function test_flush_now_sends_and_clears_queue(): void {
		$storage    = new Storage( $this->temp_dir );
		$requests   = [];
		$transport  = $this->make_fake_otlp( $requests, [ 200 ] );
		$dispatcher = new Dispatcher( $storage );

		$config = Config::from_sources(
			[
				'transport' => 'otlp',
				'endpoint'  => 'https://otlp.example.com',
				'mode'      => 'sync',
			],
			[],
			[],
			$this->temp_dir
		);

		$this->assertTrue( $storage->enqueue( $this->make_event( $storage ) ) );
		$result = $dispatcher->flush_now( $config, $transport );

		$this->assertTrue( $result->success );
		$this->assertSame( 1, $result->sent_count );
		$this->assertCount( 1, $requests );
		$this->assertSame( 0, $storage->get_queue_count() );
		$this->assertNotNull( $storage->get_last_flush_at() );
	}

	public function test_failed_flush_requeues_unsent_events(): void {
		$storage    = new Storage( $this->temp_dir );
		$requests   = [];
		$transport  = $this->make_fake_otlp( $requests, [ 503 ] );
		$dispatcher = new Dispatcher( $storage );

		$config = Config::from_sources(
			[
				'transport' => 'otlp',
				'endpoint'  => 'https://otlp.example.com',
				'mode'      => 'sync',
			],
			[],
			[],
			$this->temp_dir
		);

		$this->assertTrue( $storage->enqueue( $this->make_event( $storage ) ) );
		$result = $dispatcher->flush_now( $config, $transport );

		$this->assertFalse( $result->success );
		$this->assertCount( 1, $requests );
		$this->assertSame( 1, $storage->get_queue_count() );
		$this->assertNull( $storage->get_last_flush_at() );
	}

	public function test_throwing_flush_requeues_drained_events(): void {
		$storage   = new Storage( $this->temp_dir );
		$transport = new class() implements TransportInterface {
			public function get_name(): string {
				return 'throwing';
			}

			public function send( array $events ): TransportResult {
				throw new \RuntimeException( 'boom' );
			}

			public function format_payload( array $events ): array {
				return [];
			}
		};

		$dispatcher = new Dispatcher( $storage );
		$config     = Config::from_sources(
			[
				'transport' => 'otlp',
				'endpoint'  => 'https://otlp.example.com',
				'mode'      => 'sync',
			],
			[],
			[],
			$this->temp_dir
		);

		$this->assertTrue( $storage->enqueue( $this->make_event( $storage ) ) );

		$threw = false;
		try {
			$dispatcher->flush_now( $config, $transport );
		} catch ( \RuntimeException $e ) {
			$threw = 'boom' === $e->getMessage();
		}

		$this->assertTrue( $threw );
		$this->assertSame( 1, $storage->get_queue_count() );
		$this->assertNull( $storage->get_last_flush_at() );
	}

	public function test_flush_interval_throttles_worker_spawning(): void {
		$storage    = new Storage( $this->temp_dir );
		$dispatcher = new Dispatcher( $storage );

		$this->assertTrue( $dispatcher->should_spawn_worker( 60 ) );

		$storage->record_flush_time( time() );
		$this->assertFalse( $dispatcher->should_spawn_worker( 60 ) );

		$storage->record_flush_time( time() - 120 );
		$this->assertTrue( $dispatcher->should_spawn_worker( 60 ) );
	}

	public function test_file_transport_writes_directly_without_queueing(): void {
		$output_file = $this->temp_dir . '/audit.jsonl';
		$storage     = new Storage( $this->temp_dir );
		$dispatcher  = new Dispatcher( $storage );

		$config = Config::from_sources(
			[
				'transport' => 'file',
				'endpoint'  => $output_file,
				'mode'      => 'async',
			],
			[],
			[],
			$this->temp_dir
		);

		$status = $dispatcher->dispatch( $this->make_event( $storage ), $config );

		$this->assertSame( Dispatcher::STATUS_FILE, $status );
		$this->assertSame( 0, $storage->get_queue_count() );
		$this->assertFileExists( $output_file );
		$lines = file( $output_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$this->assertIsArray( $lines );
		$this->assertCount( 1, $lines );
	}

	public function test_programmatic_transport_override_runs_in_process_without_touching_shared_queue(): void {
		$storage    = new Storage( $this->temp_dir );
		$requests   = [];
		$transport  = $this->make_fake_otlp( $requests, [ 200, 503 ] );
		$dispatcher = new Dispatcher( $storage, $transport );

		$config = Config::from_sources(
			[
				'transport' => 'otlp',
				'endpoint'  => '',
				'mode'      => 'async',
			],
			[],
			[],
			$this->temp_dir
		);

		$this->assertTrue( $storage->enqueue( $this->make_event( $storage ) ) );
		$lock = $storage->acquire_flush_lock();
		$this->assertNotNull( $lock );

		try {
			$this->assertSame( Dispatcher::STATUS_SENT, $dispatcher->dispatch( $this->make_event( $storage ), $config ) );
			$this->assertSame( Dispatcher::STATUS_FAILED, $dispatcher->dispatch( $this->make_event( $storage ), $config ) );
			$this->assertCount( 2, $requests );
			$this->assertSame( 1, $storage->get_queue_count() );
		} finally {
			$storage->release_flush_lock( $lock );
		}
	}

	public function test_null_transport_blocks_programmatic_transport_override(): void {
		$storage    = new Storage( $this->temp_dir );
		$requests   = [];
		$transport  = $this->make_fake_otlp( $requests, [ 200 ] );
		$dispatcher = new Dispatcher( $storage, $transport );

		$config = Config::from_sources(
			[
				'transport' => 'null',
				'mode'      => 'async',
			],
			[],
			[],
			$this->temp_dir
		);

		$this->assertSame( Dispatcher::STATUS_LOCAL_ONLY, $dispatcher->dispatch( $this->make_event( $storage ), $config ) );
		$this->assertCount( 0, $requests );
		$this->assertNull( $dispatcher->resolve_transport( $config ) );
	}

	public function test_flush_now_does_not_drain_shared_queue_into_constructor_override(): void {
		$storage    = new Storage( $this->temp_dir );
		$requests   = [];
		$transport  = $this->make_fake_otlp( $requests, [ 200 ] );
		$dispatcher = new Dispatcher( $storage, $transport );

		$unconfigured_otlp = Config::from_sources(
			[
				'transport' => 'otlp',
				'endpoint'  => '',
			],
			[],
			[],
			$this->temp_dir
		);

		$this->assertTrue( $storage->enqueue( $this->make_event( $storage ) ) );

		$this->assertFalse( $dispatcher->flush_now( $unconfigured_otlp )->success );
		$this->assertCount( 0, $requests );
		$this->assertSame( 1, $storage->get_queue_count() );

		$null_config = Config::from_sources( [ 'transport' => 'null' ], [], [], $this->temp_dir );
		$this->assertFalse( $dispatcher->flush_now( $null_config )->success );
		$this->assertCount( 0, $requests );
		$this->assertSame( 1, $storage->get_queue_count() );
	}

	public function test_sync_dispatch_returns_queued_when_flush_lock_is_held(): void {
		$storage    = new Storage( $this->temp_dir );
		$dispatcher = new Dispatcher( $storage );

		$config = Config::from_sources(
			[
				'transport' => 'otlp',
				'endpoint'  => 'https://otlp.example.com',
				'mode'      => 'sync',
			],
			[],
			[],
			$this->temp_dir
		);

		$lock = $storage->acquire_flush_lock();
		$this->assertNotNull( $lock );

		try {
			$this->assertSame( Dispatcher::STATUS_QUEUED, $dispatcher->dispatch( $this->make_event( $storage ), $config ) );
			$this->assertSame( 1, $storage->get_queue_count() );
		} finally {
			$storage->release_flush_lock( $lock );
		}
	}

	public function test_plain_disable_during_failed_flush_preserves_requeued_events(): void {
		$storage    = new Storage( $this->temp_dir );
		$dispatcher = new Dispatcher( $storage );
		$this->assertTrue( $storage->enqueue( $this->make_event( $storage ) ) );

		$config = Config::from_sources(
			[
				'transport' => 'otlp',
				'endpoint'  => 'https://otlp.example.com',
			],
			[],
			[],
			$this->temp_dir
		);

		$transport = new class( $storage ) implements TransportInterface {
			/** @var Storage */
			private $storage;

			public function __construct( Storage $storage ) {
				$this->storage = $storage;
			}

			public function get_name(): string {
				return 'otlp';
			}

			public function format_payload( array $events ): array {
				return [];
			}

			public function send( array $events ): TransportResult {
				$this->storage->set_enabled( false );
				return new TransportResult( false, 0, 503, '', 'Service unavailable' );
			}
		};

		$this->assertFalse( $dispatcher->flush_now( $config, $transport )->success );
		$this->assertSame( 1, $storage->get_queue_count() );
	}

	public function test_clear_queue_during_failed_flush_suppresses_requeue(): void {
		$storage    = new Storage( $this->temp_dir );
		$dispatcher = new Dispatcher( $storage );
		$this->assertTrue( $storage->enqueue( $this->make_event( $storage ) ) );

		$config = Config::from_sources(
			[
				'transport' => 'otlp',
				'endpoint'  => 'https://otlp.example.com',
			],
			[],
			[],
			$this->temp_dir
		);

		$transport = new class( $storage ) implements TransportInterface {
			/** @var Storage */
			private $storage;

			public function __construct( Storage $storage ) {
				$this->storage = $storage;
			}

			public function get_name(): string {
				return 'otlp';
			}

			public function format_payload( array $events ): array {
				return [];
			}

			public function send( array $events ): TransportResult {
				$this->storage->clear_queue();
				return new TransportResult( false, 0, 503, '', 'Service unavailable' );
			}
		};

		$this->assertFalse( $dispatcher->flush_now( $config, $transport )->success );
		$this->assertSame( 0, $storage->get_queue_count() );
	}

	/**
	 * @param array<int, string> $requests
	 * @param array<int, int>    $statuses
	 */
	private function make_fake_otlp( array &$requests, array $statuses ): OtlpTransport {
		$index = 0;

		return new OtlpTransport(
			'https://otlp.example.com',
			[],
			2.0,
			false,
			[],
			static function ( string $url ) use ( &$requests, $statuses, &$index ): array {
				$requests[] = $url;
				$status     = $statuses[ $index ] ?? 200;
				++$index;

				return [
					'status_code' => $status,
					'body'        => 200 === $status ? '{}' : '',
					'error'       => 200 === $status ? '' : 'Service unavailable',
				];
			}
		);
	}

	private function make_event( Storage $storage ): Event {
		$collector = new EventCollector();

		return $collector->collect(
			$storage->get_or_create_client_id(),
			Event::NAME_COMMAND_EXECUTED,
			'plugin list',
			0,
			[ 'format' => 'json' ],
			[ 'format' ],
			50,
			'success',
			false,
			null,
			[],
			[ 'loaded' => false ],
			[]
		);
	}

	private function remove_directory( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = scandir( $dir );
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $dir . '/' . $item;
				if ( is_dir( $path ) ) {
					$this->remove_directory( $path );
				} else {
					unlink( $path );
				}
			}
		}

		rmdir( $dir );
	}
}
