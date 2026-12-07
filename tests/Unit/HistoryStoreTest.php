<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use PDO;
use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\CoreCommands;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;
use WP_CLI\Telemetry\History\HistoryStoreFactory;
use WP_CLI\Telemetry\History\HistoryStoreInterface;
use WP_CLI\Telemetry\History\JsonlHistoryStore;
use WP_CLI\Telemetry\History\SqliteHistoryStore;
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

	public function test_sqlite_history_store_records_filters_summarizes_and_clears(): void {
		if ( ! SqliteHistoryStore::is_supported() ) {
			$this->markTestSkipped( 'PDO SQLite extension is not loaded.' );
		}

		$store = new SqliteHistoryStore( $this->temp_dir . '/sqlite', 90, 50 );
		$this->assertSame( Config::HISTORY_DRIVER_SQLITE, $store->get_driver() );
		$this->assert_store_behavior( $store );
	}

	public function test_jsonl_history_store_records_filters_summarizes_and_clears(): void {
		$store = new JsonlHistoryStore( $this->temp_dir . '/jsonl', 90, 50 );
		$this->assertSame( Config::HISTORY_DRIVER_JSONL, $store->get_driver() );
		$this->assert_store_behavior( $store );
	}

	public function test_history_stores_enforce_max_events_cap(): void {
		$jsonl = new JsonlHistoryStore( $this->temp_dir . '/cap-jsonl', 90, 3 );
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertTrue( $jsonl->record( $this->make_event( 'plugin list', CoreCommands::ORIGIN_BUNDLED, $i * 10 ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );
		}
		$this->assertSame( 3, $jsonl->count() );

		if ( SqliteHistoryStore::is_supported() ) {
			$sqlite = new SqliteHistoryStore( $this->temp_dir . '/cap-sqlite', 90, 3 );
			for ( $i = 1; $i <= 5; $i++ ) {
				$this->assertTrue( $sqlite->record( $this->make_event( 'plugin list', CoreCommands::ORIGIN_BUNDLED, $i * 10 ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );
			}
			$this->assertSame( 3, $sqlite->count() );
		}
	}

	public function test_factory_selects_expected_driver(): void {
		$jsonl_config = Config::from_sources(
			[ 'history_driver' => 'jsonl' ],
			[],
			[],
			$this->temp_dir
		);
		$this->assertInstanceOf( JsonlHistoryStore::class, HistoryStoreFactory::create( $jsonl_config ) );

		$auto_config = Config::from_sources( [], [], [], $this->temp_dir );
		$auto_store  = HistoryStoreFactory::create( $auto_config );
		if ( SqliteHistoryStore::is_supported() ) {
			$this->assertInstanceOf( SqliteHistoryStore::class, $auto_store );
		} else {
			$this->assertInstanceOf( JsonlHistoryStore::class, $auto_store );
		}
	}

	public function test_jsonl_recent_orders_by_event_timestamp_over_append_order(): void {
		$store = new JsonlHistoryStore( $this->temp_dir . '/jsonl-order' );

		$newer_base = $this->make_event( 'plugin list', CoreCommands::ORIGIN_BUNDLED, 50 );
		$older_base = $this->make_event( 'core version', CoreCommands::ORIGIN_BUNDLED, 50 );

		$newer_arr              = $newer_base->to_array();
		$newer_arr['timestamp'] = gmdate( 'Y-m-d\TH:i:s.000000\Z', time() - 10 );
		$older_arr              = $older_base->to_array();
		$older_arr['timestamp'] = gmdate( 'Y-m-d\TH:i:s.000000\Z', time() - 60 );

		// Append newer first, then older second (simulating concurrent processes finishing out of order).
		$this->assertTrue( $store->record( Event::from_array( $newer_arr ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );
		$this->assertTrue( $store->record( Event::from_array( $older_arr ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );

		$recent = $store->recent( 1 );
		$this->assertCount( 1, $recent );
		$this->assertSame( 'plugin list', $recent[0]['command_name'] );
	}

	public function test_jsonl_evicts_oldest_event_by_timestamp_when_full(): void {
		$store = new JsonlHistoryStore( $this->temp_dir . '/jsonl-cap', 90, 1 );

		$newer_arr              = $this->make_event( 'plugin list', CoreCommands::ORIGIN_BUNDLED, 50 )->to_array();
		$newer_arr['timestamp'] = gmdate( 'Y-m-d\TH:i:s.000000\Z', time() - 10 );

		$older_arr              = $this->make_event( 'core version', CoreCommands::ORIGIN_BUNDLED, 50 )->to_array();
		$older_arr['timestamp'] = gmdate( 'Y-m-d\TH:i:s.000000\Z', time() - 60 );

		$this->assertTrue( $store->record( Event::from_array( $newer_arr ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );
		$this->assertTrue( $store->record( Event::from_array( $older_arr ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );

		$recent = $store->recent( 5 );
		$this->assertCount( 1, $recent );
		$this->assertSame( 'plugin list', $recent[0]['command_name'] );
	}

	public function test_factory_clear_all_clears_both_sqlite_and_jsonl_history(): void {
		$dir    = $this->temp_dir . '/multi-driver';
		$jsonl  = new JsonlHistoryStore( $dir );
		$sqlite = new SqliteHistoryStore( $dir );

		$this->assertTrue( $jsonl->record( $this->make_event( 'cli version', CoreCommands::ORIGIN_BUNDLED, 10 ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );
		$expected = 1;

		if ( SqliteHistoryStore::is_supported() ) {
			$this->assertTrue( $sqlite->record( $this->make_event( 'plugin list', CoreCommands::ORIGIN_BUNDLED, 20 ), \WP_CLI\Telemetry\Dispatcher::STATUS_SENT ) );
			++$expected;
		}

		$config  = Config::from_sources( [ 'history_driver' => 'auto' ], [], [], $dir );
		$cleared = HistoryStoreFactory::clear_all( $config );

		$this->assertSame( $expected, $cleared );
		$this->assertSame( 0, $jsonl->count() );
		if ( SqliteHistoryStore::is_supported() ) {
			$this->assertSame( 0, $sqlite->count() );
		}
	}

	public function test_factory_clear_all_removes_orphaned_sqlite_sidecars_and_reports_unlink_failure(): void {
		$dir = $this->temp_dir . '/orphaned-sidecars';
		mkdir( $dir, 0700, true );

		$wal_path = $dir . '/history.sqlite-wal';
		$shm_path = $dir . '/history.sqlite-shm';
		file_put_contents( $wal_path, 'wal-data' );
		file_put_contents( $shm_path, 'shm-data' );

		$config = Config::from_sources( [ 'history_driver' => 'auto' ], [], [], $dir );
		$this->assertSame( 0, HistoryStoreFactory::clear_all( $config ) );
		$this->assertFileDoesNotExist( $wal_path );
		$this->assertFileDoesNotExist( $shm_path );

		// When an existing -wal sidecar cannot be unlinked, clear_all() must report false.
		if ( 'Windows' !== PHP_OS_FAMILY && function_exists( 'posix_geteuid' ) && 0 !== posix_geteuid() ) {
			file_put_contents( $wal_path, 'wal-data' );
			chmod( $dir, 0500 );

			try {
				$this->assertFalse( HistoryStoreFactory::clear_all( $config ) );
				$this->assertFileExists( $wal_path );
			} finally {
				chmod( $dir, 0700 );
			}
		}
	}

	public function test_read_paths_exclude_records_beyond_retention_window(): void {
		$dir   = $this->temp_dir . '/retention-reads';
		$jsonl = new JsonlHistoryStore( $dir, 30, 50 );

		$fresh_arr              = $this->make_event( 'plugin list', CoreCommands::ORIGIN_BUNDLED, 50 )->to_array();
		$fresh_arr['timestamp'] = gmdate( 'Y-m-d\TH:i:s.000000\Z', time() - 3600 );

		$expired_arr              = $this->make_event( 'core version', CoreCommands::ORIGIN_BUNDLED, 50 )->to_array();
		$expired_arr['timestamp'] = gmdate( 'Y-m-d\TH:i:s.000000\Z', time() - ( 10 * 86400 ) );

		// Record both with a 30-day store so neither is pruned on write, then read through a 5-day retention store.
		$this->assertTrue( $jsonl->record( Event::from_array( $fresh_arr ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );
		$this->assertTrue( $jsonl->record( Event::from_array( $expired_arr ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );

		$short_jsonl = new JsonlHistoryStore( $dir, 5, 50 );
		$this->assertSame( 1, $short_jsonl->count() );
		$this->assertCount( 1, $short_jsonl->recent( 10 ) );
		$this->assertSame( 'plugin list', $short_jsonl->recent( 10 )[0]['command_name'] );
		$this->assertSame( 1, $short_jsonl->summarize( 0 )['total_runs'] );
		$this->assertSame( 1, $short_jsonl->summarize( 30 )['total_runs'] );

		if ( SqliteHistoryStore::is_supported() ) {
			$sqlite = new SqliteHistoryStore( $dir, 30, 50 );
			$this->assertTrue( $sqlite->record( Event::from_array( $fresh_arr ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );
			$this->assertTrue( $sqlite->record( Event::from_array( $expired_arr ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );

			$short_sqlite = new SqliteHistoryStore( $dir, 5, 50 );
			$this->assertSame( 1, $short_sqlite->count() );
			$this->assertCount( 1, $short_sqlite->recent( 10 ) );
			$this->assertSame( 'plugin list', $short_sqlite->recent( 10 )[0]['command_name'] );
			$this->assertSame( 1, $short_sqlite->summarize( 0 )['total_runs'] );
			$this->assertSame( 1, $short_sqlite->summarize( 30 )['total_runs'] );
		}
	}

	public function test_sqlite_migrates_legacy_schema_without_delivery_status(): void {
		if ( ! SqliteHistoryStore::is_supported() ) {
			$this->markTestSkipped( 'pdo_sqlite extension is not installed.' );
		}

		$dir = $this->temp_dir . '/legacy-sqlite';
		mkdir( $dir, 0700, true );

		$db_path = $dir . '/history.sqlite';
		$pdo     = new PDO( 'sqlite:' . $db_path );
		$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$pdo->exec(
			'CREATE TABLE telemetry_events (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				event_id TEXT NOT NULL,
				timestamp TEXT NOT NULL,
				recorded_at INTEGER NOT NULL,
				command_name TEXT NOT NULL,
				command_root TEXT NOT NULL,
				command_origin TEXT NOT NULL,
				command_package TEXT NULL,
				flags_json TEXT NOT NULL,
				duration_ms INTEGER NOT NULL,
				peak_memory_mb REAL NOT NULL,
				outcome TEXT NOT NULL,
				failure_category TEXT NOT NULL,
				php_minor_version TEXT NOT NULL,
				wp_version TEXT NULL,
				sent INTEGER NOT NULL DEFAULT 0,
				payload_json TEXT NOT NULL
			)'
		);

		$now  = time();
		$stmt = $pdo->prepare(
			'INSERT INTO telemetry_events (
				event_id, timestamp, recorded_at, command_name, command_root, command_origin,
				command_package, flags_json, duration_ms, peak_memory_mb, outcome,
				failure_category, php_minor_version, wp_version, sent, payload_json
			) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
		);
		$stmt->execute( [ 'id-1', gmdate( 'Y-m-d\TH:i:s.000000\Z', $now - 60 ), $now - 60, 'plugin list', 'plugin', CoreCommands::ORIGIN_BUNDLED, null, '[]', 100, 20.0, 'success', 'none', '8.3', '6.7.1', 1, '{}' ] );
		$stmt->execute( [ 'id-2', gmdate( 'Y-m-d\TH:i:s.000000\Z', $now - 30 ), $now - 30, 'core version', 'core', CoreCommands::ORIGIN_BUNDLED, null, '[]', 50, 15.0, 'success', 'none', '8.3', '6.7.1', 0, '{}' ] );
		$pdo = null;

		$store   = new SqliteHistoryStore( $dir );
		$records = $store->recent( 10 );

		$this->assertCount( 2, $records );
		$this->assertSame( 'core version', $records[0]['command_name'] );
		$this->assertSame( \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY, $records[0]['delivery_status'] );
		$this->assertSame( 'plugin list', $records[1]['command_name'] );
		$this->assertSame( \WP_CLI\Telemetry\Dispatcher::STATUS_SENT, $records[1]['delivery_status'] );
	}

	private function assert_store_behavior( HistoryStoreInterface $store ): void {
		$this->assertSame( 0, $store->count() );
		$this->assertSame( [], $store->recent() );

		$this->assertTrue( $store->record( $this->make_event( 'plugin list', CoreCommands::ORIGIN_BUNDLED, 100, 'success', [ 'format' ] ), \WP_CLI\Telemetry\Dispatcher::STATUS_SENT ) );
		$this->assertTrue( $store->record( $this->make_event( 'plugin install', CoreCommands::ORIGIN_BUNDLED, 300, 'success', [ 'activate', 'format' ] ), \WP_CLI\Telemetry\Dispatcher::STATUS_QUEUED ) );
		$this->assertTrue( $store->record( $this->make_event( 'doctor check', CoreCommands::ORIGIN_OFFICIAL_PACKAGE, 500, 'error', [ 'all' ] ), \WP_CLI\Telemetry\Dispatcher::STATUS_FILE ) );
		$this->assertTrue( $store->record( $this->make_event( 'custom', CoreCommands::ORIGIN_CUSTOM, 200, 'success', [] ), \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ) );

		$this->assertSame( 4, $store->count() );

		// Recent returns reverse chronological order and supports prefix filtering.
		$recent = $store->recent( 2 );
		$this->assertCount( 2, $recent );
		$this->assertSame( 'custom', $recent[0]['command_name'] );
		$this->assertSame( 'doctor check', $recent[1]['command_name'] );

		$plugin_only = $store->recent( 10, 'plugin' );
		$this->assertCount( 2, $plugin_only );

		// Summary aggregates counts, percentiles, origins, top commands, and top flags.
		$summary = $store->summarize( 30, 5 );
		$this->assertSame( 4, $summary['total_runs'] );
		$this->assertSame( 1, $summary['delivery'][ \WP_CLI\Telemetry\Dispatcher::STATUS_SENT ] );
		$this->assertSame( 1, $summary['delivery'][ \WP_CLI\Telemetry\Dispatcher::STATUS_QUEUED ] );
		$this->assertSame( 1, $summary['delivery'][ \WP_CLI\Telemetry\Dispatcher::STATUS_FILE ] );
		$this->assertSame( 1, $summary['delivery'][ \WP_CLI\Telemetry\Dispatcher::STATUS_LOCAL_ONLY ] );
		$this->assertSame( 0, $summary['delivery'][ \WP_CLI\Telemetry\Dispatcher::STATUS_FAILED ] );
		$this->assertSame( 3, $summary['success_runs'] );
		$this->assertSame( 1, $summary['error_runs'] );
		$this->assertSame( 75.0, $summary['success_rate'] );
		$this->assertSame( 275.0, $summary['avg_duration_ms'] );
		$this->assertSame( 200, $summary['p50_duration_ms'] );
		$this->assertSame( 500, $summary['p95_duration_ms'] );
		$this->assertSame( 2, $summary['origins'][ CoreCommands::ORIGIN_BUNDLED ] );
		$this->assertSame( 1, $summary['origins'][ CoreCommands::ORIGIN_OFFICIAL_PACKAGE ] );
		$this->assertSame( 1, $summary['origins'][ CoreCommands::ORIGIN_CUSTOM ] );
		$this->assertSame( 'format', $summary['top_flags'][0]['flag'] );
		$this->assertSame( 2, $summary['top_flags'][0]['uses'] );

		$cleared = $store->clear();
		$this->assertSame( 4, $cleared );
		$this->assertSame( 0, $store->count() );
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
				'peak_memory_mb' => 28.5,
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
