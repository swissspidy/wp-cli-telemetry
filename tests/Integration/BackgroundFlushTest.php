<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Integration;

use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Dispatcher;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;
use WP_CLI\Telemetry\Storage;
use WP_CLI\Tests\TestCase;

final class BackgroundFlushTest extends TestCase {

	/** @var string */
	private $temp_dir;

	protected function set_up(): void {
		parent::set_up();
		$this->temp_dir = sys_get_temp_dir() . '/wp-cli-telemetry-int-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->temp_dir, 0700, true );
	}

	protected function tear_down(): void {
		$this->remove_directory( $this->temp_dir );
		parent::tear_down();
	}

	public function test_detached_background_worker_delivers_otlp_trace_to_live_http_server(): void {
		$capture_file = $this->temp_dir . '/captured.json';
		$router_file  = $this->temp_dir . '/router.php';

		file_put_contents(
			$router_file,
			sprintf(
				'<?php file_put_contents(%s, json_encode(["uri" => $_SERVER["REQUEST_URI"] ?? "", "body" => file_get_contents("php://input")])); http_response_code(200); echo "{}";',
				var_export( $capture_file, true )
			)
		);

		$port = $this->find_free_port();
		$cmd  = sprintf(
			'%s -S 127.0.0.1:%d %s',
			escapeshellarg( PHP_BINARY ),
			$port,
			escapeshellarg( $router_file )
		);

		$server = proc_open(
			$cmd,
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes
		);
		$this->assertIsResource( $server );

		try {
			// Wait briefly for PHP built-in server to bind.
			$ready = $this->wait_for_port( $port, 3.0 );
			$this->assertTrue( $ready, 'Test HTTP server failed to start.' );

			$storage_dir = $this->temp_dir . '/state';
			$storage     = new Storage( $storage_dir );
			$dispatcher  = new Dispatcher( $storage );

			$config = Config::from_sources(
				[
					'transport'      => 'otlp',
					'endpoint'       => sprintf( 'http://127.0.0.1:%d', $port ),
					'mode'           => 'async',
					'flush_interval' => 0,
					'timeout'        => 2.0,
				],
				[],
				[],
				$storage_dir
			);

			$collector = new EventCollector();
			$event     = $collector->collect(
				$storage->get_or_create_client_id(),
				Event::NAME_COMMAND_EXECUTED,
				'core version',
				0,
				[ 'extra' => true ],
				[ 'extra' ],
				42,
				'success',
				false,
				null,
				[],
				[ 'loaded' => false ],
				[ 'SHELL' => '/bin/bash' ]
			);

			$start = microtime( true );
			$dispatcher->dispatch( $event, $config );
			$elapsed = microtime( true ) - $start;

			// Parent dispatch must return quickly (non-blocking).
			$this->assertLessThan( 1.0, $elapsed );

			// Poll briefly for background worker completion.
			$deadline = microtime( true ) + 5.0;
			while ( ! is_file( $capture_file ) && microtime( true ) < $deadline ) {
				usleep( 50000 );
			}

			$this->assertFileExists( $capture_file, 'Background worker did not deliver payload to HTTP server.' );

			$envelope = json_decode( (string) file_get_contents( $capture_file ), true );
			$this->assertIsArray( $envelope );
			$this->assertSame( '/v1/traces', $envelope['uri'] );
			$this->assertIsString( $envelope['body'] );

			$decoded = json_decode( $envelope['body'], true );
			$this->assertIsArray( $decoded );
			$this->assertArrayHasKey( 'resourceSpans', $decoded );
			$this->assertIsArray( $decoded['resourceSpans'] );
			$this->assertCount( 1, $decoded['resourceSpans'] );
			$resource_span = $decoded['resourceSpans'][0];
			$this->assertIsArray( $resource_span );
			$this->assertIsArray( $resource_span['scopeSpans'] );
			$scope_span = $resource_span['scopeSpans'][0];
			$this->assertIsArray( $scope_span );
			$this->assertIsArray( $scope_span['spans'] );
			$span = $scope_span['spans'][0];
			$this->assertIsArray( $span );
			$this->assertSame( 'wp core version', $span['name'] );
			$this->assertSame( 0, $storage->get_queue_count() );
		} finally {
			proc_terminate( $server );
			foreach ( $pipes as $pipe ) {
				fclose( $pipe );
			}
			proc_close( $server );
		}
	}

	public function test_background_worker_respects_local_only_and_env_transport_precedence(): void {
		$storage_dir = $this->temp_dir . '/local-only-worker';
		$output_file = $this->temp_dir . '/worker-output.jsonl';
		$storage     = new Storage( $storage_dir );

		$config = Config::from_sources(
			[
				'transport' => 'file',
				'endpoint'  => $output_file,
				'mode'      => 'async',
			],
			[],
			[],
			$storage_dir
		);

		$collector = new EventCollector();
		$event     = $collector->collect(
			$storage->get_or_create_client_id(),
			Event::NAME_COMMAND_EXECUTED,
			'core version',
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
		$this->assertTrue( $storage->write_worker_config( $config ) );
		$this->assertTrue(
			$storage->update_config(
				[
					'enabled'    => true,
					'local_only' => true,
				]
			)
		);

		$worker     = dirname( __DIR__, 2 ) . '/bin/flush.php';
		$worker_cmd = sprintf( '%s %s %s', escapeshellarg( PHP_BINARY ), escapeshellarg( $worker ), escapeshellarg( $storage_dir ) );
		$env        = $this->get_base_env(
			[
				'WP_CLI_TELEMETRY_TRANSPORT',
				'DO_NOT_TRACK',
				'WP_CLI_TELEMETRY_DISABLED',
				'WP_CLI_TELEMETRY_REQUIRE_OPT_IN',
				'WP_CLI_TELEMETRY_ENABLED',
			]
		);

		// With saved local_only=true and no WP_CLI_TELEMETRY_TRANSPORT env override, worker must NOT flush.
		$proc = proc_open(
			$worker_cmd,
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes,
			null,
			$env
		);
		$this->assertIsResource( $proc );
		fclose( $pipes[0] );
		stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$this->assertSame( 0, proc_close( $proc ), $stderr );
		$this->assertFileDoesNotExist( $output_file );
		$this->assertSame( 1, $storage->get_queue_count() );

		// With explicit WP_CLI_TELEMETRY_TRANSPORT env override, env takes precedence over saved local_only=true.
		$env_override                               = $env;
		$env_override['WP_CLI_TELEMETRY_TRANSPORT'] = 'file';

		$proc2 = proc_open(
			$worker_cmd,
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes2,
			null,
			$env_override
		);
		$this->assertIsResource( $proc2 );
		fclose( $pipes2[0] );
		stream_get_contents( $pipes2[1] );
		$stderr2 = (string) stream_get_contents( $pipes2[2] );
		fclose( $pipes2[1] );
		fclose( $pipes2[2] );
		$this->assertSame( 0, proc_close( $proc2 ), $stderr2 );
		$this->assertFileExists( $output_file );
		$this->assertSame( 0, $storage->get_queue_count() );
	}

	public function test_wp_cli_end_to_end_command_tracking_and_management_commands(): void {
		$wp_bin       = dirname( __DIR__, 2 ) . '/vendor/wp-cli/wp-cli/php/boot-fs.php';
		$entrypoint   = dirname( __DIR__, 2 ) . '/telemetry.php';
		$storage_dir  = $this->temp_dir . '/wp-cli-state';
		$events_jsonl = $this->temp_dir . '/recorded-events.jsonl';

		$env = array_merge(
			$this->get_base_env(
				[
					'WP_CLI_TELEMETRY_DIR',
					'WP_CLI_TELEMETRY_TRANSPORT',
					'WP_CLI_TELEMETRY_ENDPOINT',
					'WP_CLI_TELEMETRY_MODE',
					'DO_NOT_TRACK',
					'WP_CLI_TELEMETRY_DISABLED',
					'WP_CLI_TELEMETRY_REQUIRE_OPT_IN',
					'WP_CLI_TELEMETRY_ENABLED',
					'WP_CLI_TELEMETRY_LOCAL_HISTORY',
					'WP_CLI_TELEMETRY_HISTORY_DRIVER',
					'WP_CLI_TELEMETRY_HISTORY_RETENTION_DAYS',
					'WP_CLI_TELEMETRY_HISTORY_MAX_EVENTS',
				]
			),
			[
				'WP_CLI_TELEMETRY_DIR'       => $storage_dir,
				'WP_CLI_TELEMETRY_TRANSPORT' => 'file',
				'WP_CLI_TELEMETRY_ENDPOINT'  => $events_jsonl,
				'WP_CLI_TELEMETRY_MODE'      => 'sync',
			]
		);

		// 1. Verify `wp telemetry status --format=json` works and does NOT track itself.
		$status_result = $this->run_wp( $wp_bin, $entrypoint, [ 'telemetry', 'status', '--format=json' ], $env );
		$this->assertSame( 0, $status_result['exit_code'], $status_result['stderr'] );
		$status_rows = json_decode( $status_result['stdout'], true );
		$this->assertIsArray( $status_rows );
		$this->assertFileDoesNotExist( $events_jsonl );

		// 2. Verify `wp telemetry preview` outputs valid canonical JSON without writing events.
		$preview_result = $this->run_wp( $wp_bin, $entrypoint, [ 'telemetry', 'preview', '--command=core update' ], $env );
		$this->assertSame( 0, $preview_result['exit_code'], $preview_result['stderr'] );
		$preview = json_decode( $preview_result['stdout'], true );
		$this->assertIsArray( $preview );
		$this->assertIsArray( $preview['command'] );
		$this->assertSame( 'core update', $preview['command']['name'] );
		$this->assertFileDoesNotExist( $events_jsonl );

		// 3. Run a real core WP-CLI command (`wp cli version`) and verify an event is captured cleanly.
		$cli_result = $this->run_wp( $wp_bin, $entrypoint, [ 'cli', 'version' ], $env );
		$this->assertSame( 0, $cli_result['exit_code'], $cli_result['stderr'] );
		$this->assertStringContainsString( 'WP-CLI', $cli_result['stdout'] );
		$this->assertSame( '', trim( $cli_result['stderr'] ) );

		$this->assertFileExists( $events_jsonl );
		$lines = file( $events_jsonl, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$this->assertIsArray( $lines );
		$this->assertCount( 1, $lines );

		$recorded = json_decode( $lines[0], true );
		$this->assertIsArray( $recorded );
		$this->assertIsArray( $recorded['command'] );
		$this->assertIsArray( $recorded['wordpress'] );
		$this->assertSame( 'cli version', $recorded['command']['name'] );
		$this->assertSame( 'bundled', $recorded['command']['origin'] );
		$this->assertSame( 'success', $recorded['command']['outcome'] );
		$this->assertFalse( $recorded['wordpress']['loaded'] );

		// 3b. Verify `wp telemetry stats --format=json` and `wp telemetry log --format=json` reflect the run.
		$stats_result = $this->run_wp( $wp_bin, $entrypoint, [ 'telemetry', 'stats', '--format=json' ], $env );
		$this->assertSame( 0, $stats_result['exit_code'], $stats_result['stderr'] );
		$stats = json_decode( $stats_result['stdout'], true );
		$this->assertIsArray( $stats );
		$this->assertSame( 1, $stats['total_runs'] );
		$this->assertIsArray( $stats['delivery'] );
		$this->assertSame( 1, $stats['delivery']['file'] );
		$this->assertSame( 0, $stats['delivery']['sent'] );

		$log_result = $this->run_wp( $wp_bin, $entrypoint, [ 'telemetry', 'log', '--format=json' ], $env );
		$this->assertSame( 0, $log_result['exit_code'], $log_result['stderr'] );
		$log_entries = json_decode( $log_result['stdout'], true );
		$this->assertIsArray( $log_entries );
		$this->assertCount( 1, $log_entries );
		$this->assertIsArray( $log_entries[0] );
		$this->assertSame( 'file', $log_entries[0]['delivery_status'] );

		// 4. Disable telemetry via `wp telemetry disable` and ensure subsequent commands are NOT recorded.
		$disable_result = $this->run_wp( $wp_bin, $entrypoint, [ 'telemetry', 'disable' ], $env );
		$this->assertSame( 0, $disable_result['exit_code'], $disable_result['stderr'] );

		$cli_result_2 = $this->run_wp( $wp_bin, $entrypoint, [ 'cli', 'version' ], $env );
		$this->assertSame( 0, $cli_result_2['exit_code'], $cli_result_2['stderr'] );

		$lines_after = file( $events_jsonl, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$this->assertIsArray( $lines_after );
		$this->assertCount( 1, $lines_after );
	}

	/**
	 * @param array<int, string>    $args
	 * @param array<string, mixed>  $env
	 * @return array{exit_code: int, stdout: string, stderr: string}
	 */
	private function run_wp( string $wp_bin, string $entrypoint, array $args, array $env ): array {
		$cmd_parts = array_merge(
			[
				escapeshellarg( PHP_BINARY ),
				escapeshellarg( $wp_bin ),
				escapeshellarg( '--require=' . $entrypoint ),
				'--no-color',
			],
			array_map( 'escapeshellarg', $args )
		);

		$clean_env = [];
		foreach ( $env as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$clean_env[ (string) $k ] = (string) $v;
			}
		}

		// Ensure PATH is available for sub-processes.
		if ( ! isset( $clean_env['PATH'] ) && false !== getenv( 'PATH' ) ) {
			$clean_env['PATH'] = (string) getenv( 'PATH' );
		}

		$process = proc_open(
			implode( ' ', $cmd_parts ),
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes,
			dirname( __DIR__, 2 ),
			$clean_env
		);
		$this->assertIsResource( $process );

		fclose( $pipes[0] );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );

		return [
			'exit_code' => $exit_code,
			'stdout'    => $stdout,
			'stderr'    => $stderr,
		];
	}

	/**
	 * Build a child-process environment inherited from the OS environment.
	 *
	 * Uses `getenv()` rather than `$_ENV` so Windows runs (where `variables_order`
	 * typically omits `E`) still preserve `SystemRoot`, `PATH`, `OPENSSL_CONF`, etc.
	 *
	 * @param array<int, string> $unset_keys Environment variable names to exclude (case-insensitive).
	 * @return array<string, string>
	 */
	private function get_base_env( array $unset_keys = [] ): array {
		$env = getenv();

		foreach ( $_ENV as $key => $value ) {
			if ( is_scalar( $value ) && ! array_key_exists( (string) $key, $env ) ) {
				$env[ (string) $key ] = (string) $value;
			}
		}

		if ( [] !== $unset_keys ) {
			$unset_lookup = array_map( 'strtoupper', $unset_keys );
			foreach ( array_keys( $env ) as $key ) {
				if ( in_array( strtoupper( $key ), $unset_lookup, true ) ) {
					unset( $env[ $key ] );
				}
			}
		}

		return $env;
	}

	private function find_free_port(): int {
		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		$this->assertIsResource( $socket );
		$name = (string) stream_socket_get_name( $socket, false );
		fclose( $socket );

		$parts = explode( ':', $name );
		return (int) end( $parts );
	}

	private function wait_for_port( int $port, float $timeout ): bool {
		$deadline = microtime( true ) + $timeout;
		while ( microtime( true ) < $deadline ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Polling for local test server readiness.
			$fp = @fsockopen( '127.0.0.1', $port, $errno, $errstr, 0.1 );
			if ( is_resource( $fp ) ) {
				fclose( $fp );
				return true;
			}
			usleep( 50000 );
		}

		return false;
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
