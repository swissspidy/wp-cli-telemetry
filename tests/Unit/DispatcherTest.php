<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Dispatcher;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;
use WP_CLI\Telemetry\Http\HttpResponse;
use WP_CLI\Telemetry\Storage;
use WP_CLI\Telemetry\Tests\FakeHttpClient;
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
		$http       = new FakeHttpClient();
		$transport  = new OtlpTransport( $http, 'https://otlp.example.com' );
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
		$this->assertCount( 0, $http->requests );
	}

	public function test_flush_now_sends_and_clears_queue(): void {
		$storage    = new Storage( $this->temp_dir );
		$http       = new FakeHttpClient( [ new HttpResponse( 200, '{}' ) ] );
		$transport  = new OtlpTransport( $http, 'https://otlp.example.com' );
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
		$this->assertCount( 1, $http->requests );
		$this->assertSame( 0, $storage->get_queue_count() );
		$this->assertNotNull( $storage->get_last_flush_at() );
	}

	public function test_failed_flush_requeues_unsent_events(): void {
		$storage    = new Storage( $this->temp_dir );
		$http       = new FakeHttpClient( [ new HttpResponse( 503, '', 'Service unavailable' ) ] );
		$transport  = new OtlpTransport( $http, 'https://otlp.example.com' );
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
		$this->assertCount( 1, $http->requests );
		$this->assertSame( 1, $storage->get_queue_count() );
		$this->assertNull( $storage->get_last_flush_at() );
	}

	public function test_throwing_flush_requeues_drained_events(): void {
		$storage   = new Storage( $this->temp_dir );
		$transport = new class() implements \WP_CLI\Telemetry\Transport\TransportInterface {
			public function get_name(): string {
				return 'throwing';
			}

			public function send( array $events ): \WP_CLI\Telemetry\Transport\TransportResult {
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

		$config = Config::from_sources(
			[
				'transport'      => 'otlp',
				'endpoint'       => 'https://otlp.example.com',
				'flush_interval' => 60,
			],
			[],
			[],
			$this->temp_dir
		);

		$this->assertTrue( $dispatcher->should_spawn_worker( $config ) );

		$storage->record_flush_time( time() );
		$this->assertFalse( $dispatcher->should_spawn_worker( $config ) );

		$storage->record_flush_time( time() - 120 );
		$this->assertTrue( $dispatcher->should_spawn_worker( $config ) );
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
		$http       = new FakeHttpClient(
			[
				new HttpResponse( 200, '{}' ),
				new HttpResponse( 503, '', 'Service unavailable' ),
			]
		);
		$transport  = new OtlpTransport( $http, 'https://otlp.example.com' );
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

		// Even when another worker holds the flush lock and another event is queued for the
		// built-in transport, override-routed events stay strictly out of the shared queue.
		$this->assertTrue( $storage->enqueue( $this->make_event( $storage ) ) );
		$lock = $storage->acquire_flush_lock();
		$this->assertNotNull( $lock );

		try {
			$ok_status = $dispatcher->dispatch( $this->make_event( $storage ), $config );
			$this->assertSame( Dispatcher::STATUS_SENT, $ok_status );

			$fail_status = $dispatcher->dispatch( $this->make_event( $storage ), $config );
			$this->assertSame( Dispatcher::STATUS_FAILED, $fail_status );

			$this->assertCount( 2, $http->requests );
			$this->assertSame( 1, $storage->get_queue_count() );
		} finally {
			$storage->release_flush_lock( $lock );
		}
	}

	public function test_null_transport_blocks_programmatic_transport_override(): void {
		$storage    = new Storage( $this->temp_dir );
		$http       = new FakeHttpClient( [ new HttpResponse( 200, '{}' ) ] );
		$transport  = new OtlpTransport( $http, 'https://otlp.example.com' );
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

		$status = $dispatcher->dispatch( $this->make_event( $storage ), $config );

		$this->assertSame( Dispatcher::STATUS_LOCAL_ONLY, $status );
		$this->assertCount( 0, $http->requests );
		$this->assertSame( 'null', $dispatcher->resolve_transport( $config )->get_name() );
	}

	public function test_flush_now_does_not_drain_shared_queue_into_constructor_override(): void {
		$storage    = new Storage( $this->temp_dir );
		$http       = new FakeHttpClient( [ new HttpResponse( 200, '{}' ) ] );
		$transport  = new OtlpTransport( $http, 'https://otlp.example.com' );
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

		$result = $dispatcher->flush_now( $unconfigured_otlp );

		$this->assertFalse( $result->success );
		$this->assertCount( 0, $http->requests );
		$this->assertSame( 1, $storage->get_queue_count() );

		$null_config = Config::from_sources(
			[
				'transport' => 'null',
			],
			[],
			[],
			$this->temp_dir
		);

		$null_result = $dispatcher->flush_now( $null_config );

		$this->assertFalse( $null_result->success );
		$this->assertCount( 0, $http->requests );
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
			$status = $dispatcher->dispatch( $this->make_event( $storage ), $config );
			$this->assertSame( Dispatcher::STATUS_QUEUED, $status );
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
			/**
			 * Storage instance mutated during send.
			 *
			 * @var Storage
			 */
			private $storage;

			/**
			 * Constructor.
			 *
			 * @param Storage $storage Storage instance.
			 */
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

		$result = $dispatcher->flush_now( $config, $transport );

		$this->assertFalse( $result->success );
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
			/**
			 * Storage instance mutated during send.
			 *
			 * @var Storage
			 */
			private $storage;

			/**
			 * Constructor.
			 *
			 * @param Storage $storage Storage instance.
			 */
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

		$result = $dispatcher->flush_now( $config, $transport );

		$this->assertFalse( $result->success );
		$this->assertSame( 0, $storage->get_queue_count() );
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
