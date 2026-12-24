<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use WP_CLI\Telemetry\CommandInspector;
use WP_CLI\Telemetry\Dispatcher;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;
use WP_CLI\Telemetry\HistoryStore;
use WP_CLI\Tests\TestCase;

final class HistoryStoreTest extends TestCase {

	/** @var string */
	private $temp_dir;

	protected function set_up(): void {
		parent::set_up();
		$this->temp_dir = sys_get_temp_dir() . '/wp-cli-telemetry-history-' . bin2hex( random_bytes( 6 ) );
	}

	protected function tear_down(): void {
		$this->remove_directory( $this->temp_dir );
		parent::tear_down();
	}

	public function test_record_query_summarize_and_clear(): void {
		$store = new HistoryStore( $this->temp_dir, 30, 50 );

		$this->assertTrue( $store->record( $this->make_event( 'plugin list', CommandInspector::ORIGIN_BUNDLED, 100, 'success', [ 'format' ] ), Dispatcher::STATUS_SENT ) );
		$this->assertTrue( $store->record( $this->make_event( 'plugin install', CommandInspector::ORIGIN_BUNDLED, 300, 'success', [ 'activate', 'format' ] ), Dispatcher::STATUS_QUEUED ) );
		$this->assertTrue( $store->record( $this->make_event( 'doctor check', CommandInspector::ORIGIN_OFFICIAL_PACKAGE, 500, 'error', [ 'all' ] ), Dispatcher::STATUS_FILE ) );
		$this->assertTrue( $store->record( $this->make_event( 'custom', CommandInspector::ORIGIN_CUSTOM, 200, 'success', [] ), Dispatcher::STATUS_LOCAL_ONLY ) );

		$this->assertSame( 4, $store->count() );

		$recent = $store->query( 2 );
		$this->assertCount( 2, $recent );
		$this->assertSame( 'custom', $recent[0]['command_name'] );
		$this->assertSame( Dispatcher::STATUS_LOCAL_ONLY, $recent[0]['delivery_status'] );
		$this->assertSame( 'doctor check', $recent[1]['command_name'] );

		$plugin_only = $store->query( 10, null, 'plugin' );
		$this->assertCount( 2, $plugin_only );

		$errors_only = $store->query( 10, null, null, 'error' );
		$this->assertCount( 1, $errors_only );
		$this->assertSame( 'doctor check', $errors_only[0]['command_name'] );

		$summary = $store->summarize( 30, 5 );
		$this->assertSame( 4, $summary['total_runs'] );
		$this->assertSame( 3, $summary['success_runs'] );
		$this->assertSame( 1, $summary['error_runs'] );
		$this->assertSame( 75.0, $summary['success_rate'] );
		$this->assertSame( 275.0, $summary['avg_duration_ms'] );
		$this->assertSame( 200, $summary['p50_duration_ms'] );
		$this->assertSame( 500, $summary['p95_duration_ms'] );
		$this->assertSame( 2, $summary['origins'][ CommandInspector::ORIGIN_BUNDLED ] );
		$this->assertSame( 1, $summary['origins'][ CommandInspector::ORIGIN_OFFICIAL_PACKAGE ] );
		$this->assertSame( 1, $summary['origins'][ CommandInspector::ORIGIN_CUSTOM ] );
		$this->assertSame( 1, $summary['delivery'][ Dispatcher::STATUS_SENT ] );
		$this->assertSame( 1, $summary['delivery'][ Dispatcher::STATUS_QUEUED ] );
		$this->assertSame( 1, $summary['delivery'][ Dispatcher::STATUS_FILE ] );
		$this->assertSame( 1, $summary['delivery'][ Dispatcher::STATUS_LOCAL_ONLY ] );
		$this->assertSame( 'format', $summary['top_flags'][0]['flag'] );
		$this->assertSame( 2, $summary['top_flags'][0]['uses'] );

		// Legacy SQLite files are also removed by clear().
		file_put_contents( $this->temp_dir . '/history.sqlite', 'legacy' );
		file_put_contents( $this->temp_dir . '/history.sqlite-wal', 'wal' );
		file_put_contents( $this->temp_dir . '/history.sqlite-shm', 'shm' );

		$this->assertSame( 4, $store->clear() );
		$this->assertSame( 0, $store->count() );
		$this->assertFileDoesNotExist( $this->temp_dir . '/history.sqlite' );
		$this->assertFileDoesNotExist( $this->temp_dir . '/history.sqlite-wal' );
		$this->assertFileDoesNotExist( $this->temp_dir . '/history.sqlite-shm' );
	}

	public function test_max_events_retention_on_read_and_timestamp_ordering(): void {
		$store = new HistoryStore( $this->temp_dir, 30, 10 );

		for ( $i = 1; $i <= 15; $i++ ) {
			$this->assertTrue( $store->record( $this->make_event( 'core version', CommandInspector::ORIGIN_BUNDLED, $i * 10 ), Dispatcher::STATUS_LOCAL_ONLY ) );
		}
		$this->assertSame( 10, $store->count() );

		// Expired record older than retention window is excluded on read even without a new write.
		$expired_arr              = $this->make_event( 'core version', CommandInspector::ORIGIN_BUNDLED, 50 )->to_array();
		$expired_arr['timestamp'] = gmdate( 'Y-m-d\TH:i:s.000000\Z', time() - ( 20 * 86400 ) );
		$expired                  = Event::from_array( $expired_arr );

		$short_dir = $this->temp_dir . '/retention';
		$long      = new HistoryStore( $short_dir, 30, 50 );
		$this->assertTrue( $long->record( $expired, Dispatcher::STATUS_LOCAL_ONLY ) );
		$this->assertSame( 1, $long->count() );

		$short = new HistoryStore( $short_dir, 5, 50 );
		$this->assertSame( 0, $short->count() );
		$this->assertSame( [], $short->query( 5 ) );
		$this->assertSame( 0, $short->summarize( 0 )['total_runs'] );

		// query() sorts by event timestamp descending even if events arrive out of order.
		$order_dir              = $this->temp_dir . '/ordering';
		$order_store            = new HistoryStore( $order_dir, 30, 50 );
		$newer_arr              = $this->make_event( 'plugin list', CommandInspector::ORIGIN_BUNDLED, 50 )->to_array();
		$newer_arr['timestamp'] = gmdate( 'Y-m-d\TH:i:s.000000\Z', time() - 5 );
		$older_arr              = $this->make_event( 'core version', CommandInspector::ORIGIN_BUNDLED, 50 )->to_array();
		$older_arr['timestamp'] = gmdate( 'Y-m-d\TH:i:s.000000\Z', time() - 60 );

		$this->assertTrue( $order_store->record( Event::from_array( $newer_arr ), Dispatcher::STATUS_LOCAL_ONLY ) );
		$this->assertTrue( $order_store->record( Event::from_array( $older_arr ), Dispatcher::STATUS_LOCAL_ONLY ) );
		$this->assertSame( 'plugin list', $order_store->query( 1 )[0]['command_name'] );
	}

	/**
	 * @param array<int, string> $flags
	 */
	private function make_event(
		string $command,
		string $origin,
		int $duration_ms,
		string $outcome = 'success',
		array $flags = []
	): Event {
		$collector  = new EventCollector();
		$assoc_args = [];
		foreach ( $flags as $flag ) {
			$assoc_args[ $flag ] = true;
		}

		return $collector->collect(
			Event::generate_uuid_v4(),
			Event::NAME_COMMAND_EXECUTED,
			$command,
			0,
			$assoc_args,
			$flags,
			$duration_ms,
			$outcome,
			false,
			null,
			[],
			[
				'loaded'  => true,
				'version' => '6.7.1',
			],
			[],
			[
				'origin'         => $origin,
				'peak_memory_mb' => 24.0,
			]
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
