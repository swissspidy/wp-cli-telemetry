<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit\Transport;

use WP_CLI\Telemetry\CommandInspector;
use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Dispatcher;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;
use WP_CLI\Telemetry\Transport\FileTransport;
use WP_CLI\Telemetry\Transport\OtlpTransport;
use WP_CLI\Tests\TestCase;

final class TransportTest extends TestCase {

	/** @var string */
	private $temp_dir;

	protected function set_up(): void {
		parent::set_up();
		$this->temp_dir = sys_get_temp_dir() . '/wp-cli-telemetry-transport-' . bin2hex( random_bytes( 6 ) );
	}

	protected function tear_down(): void {
		if ( is_dir( $this->temp_dir ) ) {
			$files = glob( $this->temp_dir . '/*' );
			if ( is_array( $files ) ) {
				foreach ( $files as $file ) {
					unlink( $file );
				}
			}
			rmdir( $this->temp_dir );
		}
		parent::tear_down();
	}

	public function test_otlp_traces_transport_formats_and_sends_valid_otlp_json(): void {
		$requests = [];
		$sender   = static function ( string $url, string $body, array $headers, float $timeout ) use ( &$requests ): array {
			$requests[] = [
				'url'     => $url,
				'body'    => $body,
				'headers' => $headers,
				'timeout' => $timeout,
			];
			return [
				'status_code' => 200,
				'body'        => '{}',
				'error'       => '',
			];
		};

		$transport = new OtlpTransport(
			'https://otlp.example.com',
			[
				'Authorization' => 'Bearer secret-token',
				'x-dataset'     => 'wp-cli',
			],
			2.0,
			false,
			[],
			$sender
		);

		$result = $transport->send( [ $this->make_event() ] );

		$this->assertTrue( $result->success );
		$this->assertSame( 1, $result->sent_count );
		$this->assertCount( 1, $requests );
		$this->assertSame( 'https://otlp.example.com/v1/traces', $requests[0]['url'] );
		$this->assertSame( 'Bearer secret-token', $requests[0]['headers']['Authorization'] );
		$this->assertSame( 'wp-cli', $requests[0]['headers']['x-dataset'] );

		$payload = json_decode( $requests[0]['body'], true );
		$this->assertIsArray( $payload );
		$this->assertIsArray( $payload['resourceSpans'] );
		$this->assertCount( 1, $payload['resourceSpans'] );

		$resource_span = $payload['resourceSpans'][0];
		$this->assertIsArray( $resource_span );
		$this->assertIsArray( $resource_span['resource'] );
		$this->assertIsArray( $resource_span['resource']['attributes'] );

		$resource_attrs = $this->index_otlp_attributes( $resource_span['resource']['attributes'] );
		$this->assertSame( [ 'stringValue' => 'wp-cli' ], $resource_attrs['service.name'] );
		$this->assertSame( [ 'stringValue' => 'wp-cli-telemetry' ], $resource_attrs['telemetry.sdk.name'] );

		$this->assertIsArray( $resource_span['scopeSpans'] );
		$scope_span = $resource_span['scopeSpans'][0];
		$this->assertIsArray( $scope_span );
		$this->assertIsArray( $scope_span['spans'] );
		$span = $scope_span['spans'][0];
		$this->assertIsArray( $span );
		$this->assertSame( 'wp plugin install', $span['name'] );
		$this->assertIsString( $span['traceId'] );
		$this->assertSame( 32, strlen( $span['traceId'] ) );
		$this->assertIsArray( $span['status'] );
		$this->assertSame( 1, $span['status']['code'] );

		$this->assertIsArray( $span['attributes'] );
		$span_attrs = $this->index_otlp_attributes( $span['attributes'] );
		$this->assertSame( [ 'stringValue' => 'plugin install' ], $span_attrs['wp_cli.command.name'] );
		$this->assertSame( [ 'stringValue' => CommandInspector::ORIGIN_BUNDLED ], $span_attrs['wp_cli.command.origin'] );
		$this->assertSame( [ 'stringValue' => 'wp-cli/extension-command' ], $span_attrs['wp_cli.command.package'] );
		$this->assertSame( [ 'intValue' => '250' ], $span_attrs['wp_cli.command.duration_ms'] );
		$this->assertSame( [ 'doubleValue' => 42.5 ], $span_attrs['wp_cli.command.peak_memory_mb'] );
	}

	public function test_otlp_signal_specific_url_is_used_verbatim_and_headers_parser(): void {
		$transport = new OtlpTransport( 'https://collector.example.com/custom/traces/', [], 2.0, true );
		$this->assertSame( 'https://collector.example.com/custom/traces/', $transport->build_request_url() );

		$generic_trailing = new OtlpTransport( 'https://collector.example.com/v1/traces/', [], 2.0, false );
		$this->assertSame( 'https://collector.example.com/v1/traces', $generic_trailing->build_request_url() );

		$generic_query = new OtlpTransport( 'https://collector.example.com/v1/traces/?cb=https://example.com/#frag/', [], 2.0, false );
		$this->assertSame( 'https://collector.example.com/v1/traces?cb=https://example.com/#frag/', $generic_query->build_request_url() );

		// A transport error must fail even if the response also carried a 2xx HTTP status.
		$errored_200 = new OtlpTransport(
			'https://collector.example.com',
			[],
			2.0,
			false,
			[],
			static function (): array {
				return [
					'status_code' => 200,
					'body'        => '',
					'error'       => 'transfer closed prematurely',
				];
			}
		);
		$result      = $errored_200->send( [ $this->make_event() ] );
		$this->assertFalse( $result->success );
		$this->assertSame( 0, $result->sent_count );

		// Events are sent in batches of at most 50 per HTTP request.
		$batch_sizes = [];
		$batched     = new OtlpTransport(
			'https://collector.example.com',
			[],
			2.0,
			false,
			[],
			static function ( string $url, string $body ) use ( &$batch_sizes ): array {
				$decoded = json_decode( $body, true );
				$count   = 0;
				if ( is_array( $decoded ) && isset( $decoded['resourceSpans'] ) && is_array( $decoded['resourceSpans'] ) ) {
					foreach ( $decoded['resourceSpans'] as $rs ) {
						if ( is_array( $rs ) && isset( $rs['scopeSpans'] ) && is_array( $rs['scopeSpans'] ) && isset( $rs['scopeSpans'][0] ) && is_array( $rs['scopeSpans'][0] ) && isset( $rs['scopeSpans'][0]['spans'] ) && is_array( $rs['scopeSpans'][0]['spans'] ) ) {
							$count += count( $rs['scopeSpans'][0]['spans'] );
						}
					}
				}
				$batch_sizes[] = $count;
				return [
					'status_code' => 200,
					'body'        => '{}',
					'error'       => '',
				];
			}
		);
		$many        = [];
		for ( $i = 0; $i < 65; $i++ ) {
			$many[] = $this->make_event();
		}
		$batch_result = $batched->send( $many );
		$this->assertTrue( $batch_result->success );
		$this->assertSame( 65, $batch_result->sent_count );
		$this->assertSame( [ 50, 15 ], $batch_sizes );

		$this->assertSame(
			[
				'Authorization' => 'Bearer my token',
				'x-dataset'     => 'wp-cli',
			],
			OtlpTransport::parse_headers_string( 'Authorization=Bearer%20my%20token, x-dataset=wp-cli' )
		);
	}

	public function test_otlp_merges_custom_resource_attributes_without_overwriting_built_ins(): void {
		$transport = new OtlpTransport(
			'https://otlp.example.com',
			[],
			2.0,
			false,
			[
				'deployment.environment' => 'production',
				'cloud.provider'         => 'acme-host',
				'service.name'           => 'attempted-override',
				'auth.token'             => 'must-be-dropped',
			]
		);

		$payload = $transport->format_payload( [ $this->make_event() ] );
		$this->assertIsArray( $payload['resourceSpans'] );
		$resource_span = $payload['resourceSpans'][0];
		$this->assertIsArray( $resource_span );
		$this->assertIsArray( $resource_span['resource'] );
		$this->assertIsArray( $resource_span['resource']['attributes'] );

		$attrs = $this->index_otlp_attributes( $resource_span['resource']['attributes'] );
		$this->assertSame( [ 'stringValue' => 'production' ], $attrs['deployment.environment'] ?? null );
		$this->assertSame( [ 'stringValue' => 'acme-host' ], $attrs['cloud.provider'] ?? null );
		$this->assertSame( [ 'stringValue' => 'wp-cli' ], $attrs['service.name'] ?? null );
		$this->assertArrayNotHasKey( 'auth.token', $attrs );
	}

	public function test_otlp_refuses_credentials_and_custom_headers_over_plaintext_http(): void {
		$requests = [];
		$sender   = static function ( string $url ) use ( &$requests ): array {
			$requests[] = $url;
			return [
				'status_code' => 200,
				'body'        => '{}',
				'error'       => '',
			];
		};

		$with_url_creds = new OtlpTransport( 'http://user:pass@collector.example.com', [], 2.0, false, [], $sender );
		$this->assertFalse( $with_url_creds->send( [ $this->make_event() ] )->success );
		$this->assertCount( 0, $requests );

		$with_auth_header = new OtlpTransport( 'http://collector.example.com', [ 'Authorization' => 'Bearer secret-token' ], 2.0, false, [], $sender );
		$this->assertFalse( $with_auth_header->send( [ $this->make_event() ] )->success );
		$this->assertCount( 0, $requests );

		$with_custom_header = new OtlpTransport( 'http://collector.example.com', [ 'X-Signature' => 'sig-123' ], 2.0, false, [], $sender );
		$this->assertFalse( $with_custom_header->send( [ $this->make_event() ] )->success );
		$this->assertCount( 0, $requests );

		// Credential-free loopback HTTP collector remains allowed (including non-sensitive headers).
		$loopback = new OtlpTransport( 'http://127.0.0.1:4318', [], 2.0, false, [], $sender );
		$this->assertTrue( $loopback->send( [ $this->make_event() ] )->success );
		$this->assertCount( 1, $requests );

		$loopback_custom = new OtlpTransport( 'http://127.0.0.1:4318', [ 'X-Env' => 'local' ], 2.0, false, [], $sender );
		$this->assertTrue( $loopback_custom->send( [ $this->make_event() ] )->success );
		$this->assertCount( 2, $requests );

		// Custom headers over HTTPS are allowed.
		$https_custom = new OtlpTransport( 'https://collector.example.com', [ 'X-Signature' => 'sig-123' ], 2.0, false, [], $sender );
		$this->assertTrue( $https_custom->send( [ $this->make_event() ] )->success );
		$this->assertCount( 3, $requests );
	}

	public function test_file_transport_and_dispatcher_transport_creation(): void {
		$file_path = $this->temp_dir . '/events.jsonl';
		$file      = new FileTransport( $file_path );

		$result = $file->send( [ $this->make_event(), $this->make_event() ] );
		$this->assertTrue( $result->success );
		$this->assertSame( 2, $result->sent_count );
		$this->assertFileExists( $file_path );

		$lines = file( $file_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$this->assertIsArray( $lines );
		$this->assertCount( 2, $lines );

		$otlp_cfg = Config::from_sources(
			[
				'transport' => Config::TRANSPORT_OTLP,
				'endpoint'  => 'https://example.com',
			],
			[],
			[],
			$this->temp_dir
		);
		$file_cfg = Config::from_sources( [ 'transport' => Config::TRANSPORT_FILE ], [], [], $this->temp_dir );
		$null_cfg = Config::from_sources( [ 'transport' => Config::TRANSPORT_NULL ], [], [], $this->temp_dir );

		$this->assertInstanceOf( OtlpTransport::class, Dispatcher::create_transport( $otlp_cfg ) );
		$this->assertInstanceOf( FileTransport::class, Dispatcher::create_transport( $file_cfg ) );
		$this->assertNull( Dispatcher::create_transport( $null_cfg ) );
	}

	/**
	 * @param array<mixed, mixed> $attributes
	 * @return array<string, mixed>
	 */
	private function index_otlp_attributes( array $attributes ): array {
		$indexed = [];
		foreach ( $attributes as $attr ) {
			if ( is_array( $attr ) && isset( $attr['key'], $attr['value'] ) && is_string( $attr['key'] ) ) {
				$indexed[ $attr['key'] ] = $attr['value'];
			}
		}

		return $indexed;
	}

	private function make_event(): Event {
		$collector = new EventCollector();

		return $collector->collect(
			Event::generate_uuid_v4(),
			Event::NAME_COMMAND_EXECUTED,
			'plugin install',
			1,
			[ 'activate' => true ],
			[ 'activate' ],
			250,
			'success',
			false,
			null,
			[],
			[
				'loaded'  => true,
				'version' => '6.7.1',
			],
			[],
			[
				'origin'         => CommandInspector::ORIGIN_BUNDLED,
				'package'        => 'wp-cli/extension-command',
				'peak_memory_mb' => 42.5,
			]
		);
	}
}
