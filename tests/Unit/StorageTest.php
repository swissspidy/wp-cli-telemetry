<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;
use WP_CLI\Telemetry\Storage;
use WP_CLI\Tests\TestCase;

final class StorageTest extends TestCase {

	/** @var string */
	private $temp_dir;

	protected function set_up(): void {
		parent::set_up();
		$this->temp_dir = sys_get_temp_dir() . '/wp-cli-telemetry-test-' . bin2hex( random_bytes( 6 ) );
	}

	protected function tear_down(): void {
		$this->remove_directory( $this->temp_dir );
		parent::tear_down();
	}

	public function test_client_id_is_persisted_and_rotatable(): void {
		$storage = new Storage( $this->temp_dir );

		$id1 = $storage->get_or_create_client_id();
		$id2 = $storage->get_or_create_client_id();

		$this->assertSame( $id1, $id2 );
		$this->assertFileExists( $storage->get_config_path() );

		$rotated = $storage->reset_client_id();
		$this->assertNotSame( $id1, $rotated );
		$this->assertSame( $rotated, $storage->get_or_create_client_id() );
	}

	public function test_enabled_preference_and_flush_time_persistence(): void {
		$storage = new Storage( $this->temp_dir );

		$this->assertNull( $storage->get_last_flush_at() );
		$this->assertTrue( $storage->set_enabled( false ) );
		$this->assertFalse( $storage->read_config()['enabled'] ?? null );

		$this->assertTrue( $storage->record_flush_time( 1700000000 ) );
		$this->assertSame( 1700000000, $storage->get_last_flush_at() );
		// Previous keys remain preserved.
		$this->assertFalse( $storage->read_config()['enabled'] ?? null );
	}

	public function test_queue_enqueue_drain_requeue_and_max_cap(): void {
		$storage   = new Storage( $this->temp_dir, 3 );
		$collector = new EventCollector();
		$client_id = $storage->get_or_create_client_id();

		for ( $i = 1; $i <= 5; $i++ ) {
			$event = $collector->collect(
				$client_id,
				Event::NAME_COMMAND_EXECUTED,
				'plugin list',
				$i,
				[],
				[],
				$i * 10,
				'success',
				false,
				null,
				[],
				[ 'loaded' => false ],
				[]
			);
			$this->assertTrue( $storage->enqueue( $event ) );
		}

		// Max queue size is 3, so only the newest 3 events (3, 4, 5) are retained.
		$this->assertSame( 3, $storage->get_queue_count() );

		$drained = $storage->drain_queue();
		$this->assertCount( 3, $drained );
		$this->assertSame(
			[ 3, 4, 5 ],
			array_map(
				static function ( Event $e ): int {
					return $e->command['positional_arg_count'];
				},
				$drained
			)
		);
		$this->assertSame( 0, $storage->get_queue_count() );

		// Requeue failed events.
		$this->assertTrue( $storage->requeue( array_slice( $drained, 0, 2 ) ) );
		$this->assertSame( 2, $storage->get_queue_count() );
		$this->assertSame( 2, $storage->clear_queue() );
		$this->assertSame( 0, $storage->get_queue_count() );
	}

	public function test_drain_skips_corrupted_queue_lines(): void {
		$storage = new Storage( $this->temp_dir );
		$storage->get_or_create_client_id();
		file_put_contents( $storage->get_queue_path(), "not-json\n{\"incomplete\":true}\n" );

		$drained = $storage->drain_queue();
		$this->assertSame( [], $drained );
		$this->assertSame( 0, $storage->get_queue_count() );
	}

	public function test_non_blocking_flush_lock_prevents_concurrent_flush(): void {
		$storage = new Storage( $this->temp_dir );
		$lock1   = $storage->acquire_flush_lock();
		$this->assertNotNull( $lock1 );

		$lock2 = $storage->acquire_flush_lock();
		$this->assertNull( $lock2 );

		$storage->release_flush_lock( $lock1 );

		$lock3 = $storage->acquire_flush_lock();
		$this->assertNotNull( $lock3 );
		$storage->release_flush_lock( $lock3 );
	}

	public function test_worker_config_write_and_read(): void {
		$storage = new Storage( $this->temp_dir );
		$config  = Config::from_sources(
			[
				'transport'   => 'otlp',
				'api_key'     => 'otlp_worker_secret',
				'endpoint'    => 'https://otlp.example.com',
				'otlp_signal' => 'logs',
			],
			[],
			[],
			$this->temp_dir
		);

		$this->assertTrue( $storage->write_worker_config( $config ) );

		$restored = $storage->read_worker_config();
		$this->assertNotNull( $restored );
		$this->assertSame( 'otlp', $restored->transport );
		$this->assertSame( 'otlp_worker_secret', $restored->api_key );
		$this->assertSame( 'https://otlp.example.com', $restored->endpoint );
		$this->assertSame( 'logs', $restored->otlp_signal );

		$storage->clear_worker_config();
		$this->assertNull( $storage->read_worker_config() );
	}

	public function test_clear_queue_fails_without_truncating_when_epoch_cannot_be_persisted(): void {
		$storage   = new Storage( $this->temp_dir );
		$collector = new EventCollector();
		$event     = $collector->collect(
			$storage->get_or_create_client_id(),
			Event::NAME_COMMAND_EXECUTED,
			'plugin list',
			0,
			[],
			[],
			10,
			'success',
			false,
			null,
			[],
			[ 'loaded' => false ],
			[]
		);

		$this->assertTrue( $storage->enqueue( $event ) );
		$this->assertSame( 1, $storage->get_queue_count() );

		// Force config.lock opening to fail by replacing it with a directory.
		$config_lock = $storage->get_config_lock_path();
		if ( is_file( $config_lock ) ) {
			unlink( $config_lock );
		}
		mkdir( $config_lock, 0700 );

		try {
			$this->assertFalse( $storage->clear_queue() );
			$this->assertSame( 1, $storage->get_queue_count() );
			$this->assertSame( 0, $storage->get_queue_clear_epoch() );
		} finally {
			rmdir( $config_lock );
		}

		// Once config.lock is writable again, clear_queue() succeeds and increments epoch.
		$this->assertSame( 1, $storage->clear_queue() );
		$this->assertSame( 0, $storage->get_queue_count() );
		$this->assertSame( 1, $storage->get_queue_clear_epoch() );

		// Subsequent drain_queue_with_epoch() observes the updated epoch atomically.
		$this->assertTrue( $storage->enqueue( $event ) );
		$drained = $storage->drain_queue_with_epoch();
		$this->assertCount( 1, $drained['events'] );
		$this->assertSame( 1, $drained['clear_epoch'] );

		// Requeue with a stale pre-clear epoch (0) is ignored; matching epoch (1) succeeds.
		$this->assertTrue( $storage->requeue( $drained['events'], 0 ) );
		$this->assertSame( 0, $storage->get_queue_count() );
		$this->assertTrue( $storage->requeue( $drained['events'], 1 ) );
		$this->assertSame( 1, $storage->get_queue_count() );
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
