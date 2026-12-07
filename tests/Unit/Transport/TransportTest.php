<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit\Transport;

use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\CoreCommands;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;
use WP_CLI\Telemetry\Http\HttpResponse;
use WP_CLI\Telemetry\Tests\FakeHttpClient;
use WP_CLI\Telemetry\Transport\FileTransport;
use WP_CLI\Telemetry\Transport\NullTransport;
use WP_CLI\Telemetry\Transport\OtlpTransport;
use WP_CLI\Telemetry\Transport\TransportFactory;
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
			$files = scandir( $this->temp_dir );
			if ( is_array( $files ) ) {
				foreach ( $files as $file ) {
					if ( '.' !== $file && '..' !== $file ) {
						unlink( $this->temp_dir . '/' . $file );
					}
				}
			}
			rmdir( $this->temp_dir );
		}
		parent::tear_down();
	}

	public function test_otlp_transport_exports_traces_with_expanded_attributes(): void {
		$http      = new FakeHttpClient( [ new HttpResponse( 200, '{}' ) ] );
		$transport = new OtlpTransport(
			$http,
			'https://otlp.example.com',
			OtlpTransport::SIGNAL_TRACES,
			[ 'x-honeycomb-dataset' => 'wp-cli' ],
			'otlp-bearer-token',
			3.0
		);

		$event  = $this->make_event();
		$result = $transport->send( [ $event ] );

		$this->assertTrue( $result->success );
		$this->assertSame( 1, $result->sent_count );
		$this->assertCount( 1, $http->requests );
		$this->assertSame( 'https://otlp.example.com/v1/traces', $http->requests[0]['url'] );
		$this->assertSame( 'Bearer otlp-bearer-token', $http->requests[0]['headers']['Authorization'] );
		$this->assertSame( 'wp-cli', $http->requests[0]['headers']['x-honeycomb-dataset'] );

		$payload = json_decode( $http->requests[0]['body'], true );
		$this->assertIsArray( $payload );
		$this->assertArrayHasKey( 'resourceSpans', $payload );
		$this->assertIsArray( $payload['resourceSpans'] );
		$this->assertCount( 1, $payload['resourceSpans'] );

		$resource_span = $payload['resourceSpans'][0];
		$this->assertIsArray( $resource_span );
		$this->assertIsArray( $resource_span['resource'] );
		$this->assertIsArray( $resource_span['resource']['attributes'] );
		$resource_attrs = $this->index_otlp_attributes( $resource_span['resource']['attributes'] );
		$this->assertSame( [ 'stringValue' => 'wp-cli' ], $resource_attrs['service.name'] );
		$this->assertSame( [ 'stringValue' => $event->client_id ], $resource_attrs['service.instance.id'] );
		$this->assertSame( [ 'intValue' => '0' ], $resource_attrs['wp_cli.packages.installed_count'] );

		$this->assertIsArray( $resource_span['scopeSpans'] );
		$scope_span = $resource_span['scopeSpans'][0];
		$this->assertIsArray( $scope_span );
		$this->assertIsArray( $scope_span['spans'] );
		$span = $scope_span['spans'][0];
		$this->assertIsArray( $span );
		$this->assertSame( 'wp plugin install', $span['name'] );
		$this->assertSame( 1, $span['kind'] );
		$this->assertIsArray( $span['status'] );
		$this->assertSame( 1, $span['status']['code'] );

		$this->assertIsArray( $span['attributes'] );
		$span_attrs = $this->index_otlp_attributes( $span['attributes'] );
		$this->assertSame( [ 'stringValue' => 'plugin install' ], $span_attrs['wp_cli.command.name'] );
		$this->assertSame( [ 'stringValue' => CoreCommands::ORIGIN_BUNDLED ], $span_attrs['wp_cli.command.origin'] );
		$this->assertSame( [ 'stringValue' => 'wp-cli/extension-command' ], $span_attrs['wp_cli.command.package'] );
		$this->assertSame( [ 'intValue' => '125' ], $span_attrs['wp_cli.command.duration_ms'] );
		$this->assertSame( [ 'doubleValue' => 36.5 ], $span_attrs['wp_cli.command.peak_memory_mb'] );
		$this->assertSame( [ 'stringValue' => 'none' ], $span_attrs['wp_cli.command.failure_category'] );
		$this->assertSame( [ 'boolValue' => true ], $span_attrs['wordpress.loaded'] );
		$this->assertSame( [ 'stringValue' => '6-15' ], $span_attrs['wordpress.active_plugins_bucket'] );
	}

	public function test_otlp_transport_exports_logs_and_respects_signal_specific_url(): void {
		$http      = new FakeHttpClient( [ new HttpResponse( 200, '{}' ) ] );
		$transport = new OtlpTransport(
			$http,
			'https://logs.example.com/custom/ingest',
			OtlpTransport::SIGNAL_LOGS,
			[ 'Authorization' => 'Basic custom123' ],
			'ignored-bearer',
			2.0,
			true
		);

		$event  = $this->make_event( null, 'error' );
		$result = $transport->send( [ $event ] );

		$this->assertTrue( $result->success );
		$this->assertSame( 'https://logs.example.com/custom/ingest', $http->requests[0]['url'] );
		$this->assertSame( 'Basic custom123', $http->requests[0]['headers']['Authorization'] );

		$payload = json_decode( $http->requests[0]['body'], true );
		$this->assertIsArray( $payload );
		$this->assertArrayHasKey( 'resourceLogs', $payload );
		$this->assertIsArray( $payload['resourceLogs'] );

		$resource_log = $payload['resourceLogs'][0];
		$this->assertIsArray( $resource_log );
		$this->assertIsArray( $resource_log['scopeLogs'] );
		$scope_log = $resource_log['scopeLogs'][0];
		$this->assertIsArray( $scope_log );
		$this->assertIsArray( $scope_log['logRecords'] );
		$record = $scope_log['logRecords'][0];
		$this->assertIsArray( $record );
		$this->assertSame( 'wp_cli.command_executed', $record['eventName'] );
		$this->assertSame( 17, $record['severityNumber'] );
		$this->assertSame( 'ERROR', $record['severityText'] );
		$this->assertSame( [ 'stringValue' => 'wp plugin install' ], $record['body'] );
	}

	public function test_otlp_parse_headers_string_decodes_w3c_baggage_pairs(): void {
		$parsed = OtlpTransport::parse_headers_string( 'Authorization=Basic%20dXNlcjpwYXNz, x-team=wp-cli , invalid-no-equals' );

		$this->assertSame(
			[
				'Authorization' => 'Basic dXNlcjpwYXNz',
				'x-team'        => 'wp-cli',
			],
			$parsed
		);
	}

	public function test_otlp_includes_custom_resource_attributes_without_overriding_sdk_identity(): void {
		$http      = new FakeHttpClient();
		$transport = new OtlpTransport(
			$http,
			'https://otlp.example.com',
			OtlpTransport::SIGNAL_TRACES,
			[],
			'',
			2.0,
			false,
			[
				'deployment.environment' => 'production',
				'cloud.provider'         => 'acme-host',
				'service.name'           => 'spoofed-service',
				'auth.token'             => 'should-be-dropped',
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

	public function test_otlp_refuses_credentials_over_plaintext_http(): void {
		$http = new FakeHttpClient(
			[
				new HttpResponse( 200, '{}' ),
				new HttpResponse( 200, '{}' ),
				new HttpResponse( 200, '{}' ),
			]
		);

		$with_api_key = new OtlpTransport( $http, 'http://collector.example.com', OtlpTransport::SIGNAL_TRACES, [], 'secret-token' );
		$res_api_key  = $with_api_key->send( [ $this->make_event() ] );
		$this->assertFalse( $res_api_key->success );
		$this->assertCount( 0, $http->requests );

		$with_auth_header = new OtlpTransport(
			$http,
			'http://collector.example.com',
			OtlpTransport::SIGNAL_TRACES,
			[ 'Authorization' => 'Bearer secret-token' ]
		);
		$res_auth_header  = $with_auth_header->send( [ $this->make_event() ] );
		$this->assertFalse( $res_auth_header->success );
		$this->assertCount( 0, $http->requests );

		// Any custom header (such as X-Signature) is also rejected over non-loopback http://.
		$with_custom_header = new OtlpTransport(
			$http,
			'http://collector.example.com',
			OtlpTransport::SIGNAL_TRACES,
			[ 'X-Signature' => 'sig-123' ]
		);
		$res_custom_header  = $with_custom_header->send( [ $this->make_event() ] );
		$this->assertFalse( $res_custom_header->success );
		$this->assertCount( 0, $http->requests );

		// Credential-free loopback HTTP collector remains allowed (including non-sensitive headers).
		$loopback     = new OtlpTransport( $http, 'http://127.0.0.1:4318' );
		$res_loopback = $loopback->send( [ $this->make_event() ] );
		$this->assertTrue( $res_loopback->success );
		$this->assertCount( 1, $http->requests );

		$loopback_custom     = new OtlpTransport( $http, 'http://127.0.0.1:4318', OtlpTransport::SIGNAL_TRACES, [ 'X-Env' => 'local' ] );
		$res_loopback_custom = $loopback_custom->send( [ $this->make_event() ] );
		$this->assertTrue( $res_loopback_custom->success );
		$this->assertCount( 2, $http->requests );

		// Custom headers over HTTPS are allowed.
		$https_custom     = new OtlpTransport( $http, 'https://collector.example.com', OtlpTransport::SIGNAL_TRACES, [ 'X-Signature' => 'sig-123' ] );
		$res_https_custom = $https_custom->send( [ $this->make_event() ] );
		$this->assertTrue( $res_https_custom->success );
		$this->assertCount( 3, $http->requests );
	}

	public function test_file_and_null_transports(): void {
		$file_path = $this->temp_dir . '/events.jsonl';
		$file      = new FileTransport( $file_path );

		$result = $file->send( [ $this->make_event(), $this->make_event() ] );
		$this->assertTrue( $result->success );
		$this->assertSame( 2, $result->sent_count );
		$this->assertFileExists( $file_path );

		$lines = file( $file_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		$this->assertIsArray( $lines );
		$this->assertCount( 2, $lines );

		$null        = new NullTransport();
		$null_result = $null->send( [ $this->make_event() ] );
		$this->assertTrue( $null_result->success );
		$this->assertSame( 1, $null_result->sent_count );
	}

	public function test_transport_factory_instantiates_expected_classes(): void {
		$http = new FakeHttpClient();

		$cases = [
			Config::TRANSPORT_OTLP => OtlpTransport::class,
			Config::TRANSPORT_FILE => FileTransport::class,
			Config::TRANSPORT_NULL => NullTransport::class,
		];

		foreach ( $cases as $name => $expected_class ) {
			$config = Config::from_sources(
				[
					'transport' => $name,
					'endpoint'  => 'https://example.com',
				],
				[],
				[],
				$this->temp_dir
			);

			$transport = TransportFactory::create( $config, $http );
			$this->assertInstanceOf( $expected_class, $transport );
			$this->assertSame( $name, $transport->get_name() );
		}
	}

	/**
	 * Index an OTLP KeyValue list by key for assertions.
	 *
	 * @param array<mixed> $attributes OTLP attributes.
	 * @return array<string, mixed>
	 */
	private function index_otlp_attributes( array $attributes ): array {
		$indexed = [];
		foreach ( $attributes as $attr ) {
			if ( is_array( $attr ) && isset( $attr['key'] ) && is_string( $attr['key'] ) ) {
				$indexed[ $attr['key'] ] = $attr['value'] ?? null;
			}
		}

		return $indexed;
	}

	private function make_event( ?string $client_id = null, string $outcome = 'success' ): Event {
		$collector = new EventCollector();

		return $collector->collect(
			$client_id ?? Event::generate_uuid_v4(),
			Event::NAME_COMMAND_EXECUTED,
			'plugin install',
			1,
			[
				'activate' => true,
				'format'   => 'json',
			],
			[ 'activate', 'format' ],
			125,
			$outcome,
			false,
			null,
			[],
			[
				'loaded'               => true,
				'version'              => '6.7.1',
				'is_multisite'         => false,
				'db_type'              => 'mysql',
				'locale'               => 'en_US',
				'active_plugins_count' => 10,
			],
			[ 'SHELL' => '/bin/bash' ],
			[
				'origin'         => CoreCommands::ORIGIN_BUNDLED,
				'package'        => 'wp-cli/extension-command',
				'peak_memory_mb' => 36.5,
			]
		);
	}
}
