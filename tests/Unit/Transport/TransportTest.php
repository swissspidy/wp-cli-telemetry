<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit\Transport;

use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;
use WP_CLI\Telemetry\Http\HttpResponse;
use WP_CLI\Telemetry\Tests\FakeHttpClient;
use WP_CLI\Telemetry\Transport\FileTransport;
use WP_CLI\Telemetry\Transport\GoogleAnalyticsTransport;
use WP_CLI\Telemetry\Transport\HttpTransport;
use WP_CLI\Telemetry\Transport\NullTransport;
use WP_CLI\Telemetry\Transport\OtlpTransport;
use WP_CLI\Telemetry\Transport\PlausibleTransport;
use WP_CLI\Telemetry\Transport\PostHogTransport;
use WP_CLI\Telemetry\Transport\TransportFactory;
use WP_CLI\Tests\TestCase;

final class TransportTest extends TestCase {

	private string $temp_dir;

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

	public function test_otlp_transport_exports_traces_with_semantic_conventions(): void {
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
		$this->assertSame( [ 'stringValue' => 'php' ], $resource_attrs['process.runtime.name'] );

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
		$this->assertIsString( $span['traceId'] );
		$this->assertIsString( $span['spanId'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $span['traceId'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $span['spanId'] );
		$this->assertIsNumeric( $span['startTimeUnixNano'] );
		$this->assertIsNumeric( $span['endTimeUnixNano'] );
		$this->assertGreaterThanOrEqual( (int) $span['startTimeUnixNano'], (int) $span['endTimeUnixNano'] );

		$this->assertIsArray( $span['attributes'] );
		$span_attrs = $this->index_otlp_attributes( $span['attributes'] );
		$this->assertSame( [ 'stringValue' => 'plugin install' ], $span_attrs['wp_cli.command.name'] );
		$this->assertSame( [ 'intValue' => '125' ], $span_attrs['wp_cli.command.duration_ms'] );
		$this->assertSame( [ 'boolValue' => true ], $span_attrs['wordpress.loaded'] );
		$this->assertSame(
			[
				'arrayValue' => [
					'values' => [
						[ 'stringValue' => 'activate' ],
						[ 'stringValue' => 'format' ],
					],
				],
			],
			$span_attrs['wp_cli.command.flags']
		);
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
		// Explicit Authorization header takes precedence over api_key bearer fallback.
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

	public function test_http_transport_sends_json_batch_with_bearer_auth(): void {
		$http      = new FakeHttpClient( [ new HttpResponse( 202, '{"ok":true}' ) ] );
		$transport = new HttpTransport( $http, 'https://telemetry.example.com/ingest', 'secret-token', 3.0 );

		$result = $transport->send( [ $this->make_event() ] );

		$this->assertTrue( $result->success );
		$this->assertSame( 1, $result->sent_count );
		$this->assertSame( 202, $result->status_code );
		$this->assertCount( 1, $http->requests );
		$this->assertSame( 'https://telemetry.example.com/ingest', $http->requests[0]['url'] );
		$this->assertSame( 'Bearer secret-token', $http->requests[0]['headers']['Authorization'] );

		$body = json_decode( $http->requests[0]['body'], true );
		$this->assertIsArray( $body );
		$this->assertSame( Event::SCHEMA_VERSION, $body['schema_version'] );
		$this->assertIsArray( $body['events'] );
		$this->assertCount( 1, $body['events'] );
	}

	public function test_ga4_transport_enforces_limits_and_formats_measurement_protocol(): void {
		$http      = new FakeHttpClient( [ new HttpResponse( 204 ) ] );
		$transport = new GoogleAnalyticsTransport( $http, 'G-WPCLITEST', 'api-secret-123', false );

		$event  = $this->make_event();
		$result = $transport->send( [ $event ] );

		$this->assertTrue( $result->success );
		$this->assertSame( 1, $result->sent_count );
		$this->assertCount( 1, $http->requests );
		$this->assertStringContainsString( 'https://www.google-analytics.com/mp/collect?', $http->requests[0]['url'] );
		$this->assertStringContainsString( 'measurement_id=G-WPCLITEST', $http->requests[0]['url'] );
		$this->assertStringContainsString( 'api_secret=api-secret-123', $http->requests[0]['url'] );

		$payload = json_decode( $http->requests[0]['body'], true );
		$this->assertIsArray( $payload );
		$this->assertSame( $event->client_id, $payload['client_id'] );
		$this->assertArrayHasKey( 'timestamp_micros', $payload );
		$this->assertIsArray( $payload['events'] );
		$this->assertCount( 1, $payload['events'] );
		$this->assertIsArray( $payload['events'][0] );
		$this->assertSame( 'wp_cli_command', $payload['events'][0]['name'] );

		$params = $payload['events'][0]['params'];
		$this->assertIsArray( $params );
		$this->assertLessThanOrEqual( 25, count( $params ) );
		$this->assertSame( 125, $params['engagement_time_msec'] );
		$this->assertSame( 'plugin install', $params['command'] );
		$this->assertSame( 1, $params['wp_loaded'] );
	}

	public function test_ga4_debug_mode_surfaces_validation_messages(): void {
		$debug_response = json_encode(
			[
				'validationMessages' => [
					[ 'description' => 'Invalid event parameter value.' ],
				],
			]
		);

		$http      = new FakeHttpClient( [ new HttpResponse( 200, (string) $debug_response ) ] );
		$transport = new GoogleAnalyticsTransport( $http, 'G-WPCLITEST', 'api-secret-123', true );

		$result = $transport->send( [ $this->make_event() ] );

		$this->assertFalse( $result->success );
		$this->assertStringContainsString( '/debug/mp/collect', $http->requests[0]['url'] );
		$this->assertStringContainsString( 'Invalid event parameter value.', $result->error );
	}

	public function test_ga4_batches_max_25_events_per_request(): void {
		$http      = new FakeHttpClient( [ new HttpResponse( 204 ), new HttpResponse( 204 ) ] );
		$transport = new GoogleAnalyticsTransport( $http, 'G-WPCLITEST', 'secret' );

		$client_id = Event::generate_uuid_v4();
		$events    = [];
		for ( $i = 0; $i < 30; $i++ ) {
			$events[] = $this->make_event( $client_id );
		}

		$result = $transport->send( $events );

		$this->assertTrue( $result->success );
		$this->assertSame( 30, $result->sent_count );
		$this->assertCount( 2, $http->requests );
	}

	public function test_posthog_transport_sets_anonymous_person_profile_flag(): void {
		$http      = new FakeHttpClient( [ new HttpResponse( 200, '{"status":1}' ) ] );
		$transport = new PostHogTransport( $http, 'phc_test_key', 'https://eu.i.posthog.com' );

		$event  = $this->make_event();
		$result = $transport->send( [ $event ] );

		$this->assertTrue( $result->success );
		$this->assertSame( 'https://eu.i.posthog.com/batch/', $http->requests[0]['url'] );

		$payload = json_decode( $http->requests[0]['body'], true );
		$this->assertIsArray( $payload );
		$this->assertSame( 'phc_test_key', $payload['api_key'] );
		$this->assertIsArray( $payload['batch'] );
		$this->assertCount( 1, $payload['batch'] );
		$this->assertIsArray( $payload['batch'][0] );
		$this->assertSame( 'wp_cli_command_executed', $payload['batch'][0]['event'] );
		$this->assertSame( $event->client_id, $payload['batch'][0]['distinct_id'] );
		$this->assertIsArray( $payload['batch'][0]['properties'] );
		$this->assertFalse( $payload['batch'][0]['properties']['$process_person_profile'] );
	}

	public function test_plausible_transport_formats_event_url_and_string_props(): void {
		$http      = new FakeHttpClient( [ new HttpResponse( 202, 'ok' ) ] );
		$transport = new PlausibleTransport( $http, 'wp-cli.org', 'https://plausible.example.com' );

		$result = $transport->send( [ $this->make_event() ] );

		$this->assertTrue( $result->success );
		$this->assertSame( 'https://plausible.example.com/api/event', $http->requests[0]['url'] );

		$payload = json_decode( $http->requests[0]['body'], true );
		$this->assertIsArray( $payload );
		$this->assertSame( 'wp-cli.org', $payload['domain'] );
		$this->assertSame( 'wp_cli_command_executed', $payload['name'] );
		$this->assertSame( 'https://wp-cli.org/cli/plugin/install', $payload['url'] );
		$this->assertIsArray( $payload['props'] );
		$this->assertSame( 'true', $payload['props']['wp_loaded'] );
		$this->assertSame( 'plugin install', $payload['props']['command'] );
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
			Config::TRANSPORT_OTLP      => OtlpTransport::class,
			Config::TRANSPORT_HTTP      => HttpTransport::class,
			Config::TRANSPORT_GA4       => GoogleAnalyticsTransport::class,
			Config::TRANSPORT_POSTHOG   => PostHogTransport::class,
			Config::TRANSPORT_PLAUSIBLE => PlausibleTransport::class,
			Config::TRANSPORT_FILE      => FileTransport::class,
			Config::TRANSPORT_NULL      => NullTransport::class,
		];

		foreach ( $cases as $name => $expected_class ) {
			$config = Config::from_sources(
				[
					'transport'      => $name,
					'endpoint'       => 'https://example.com/collect',
					'api_key'        => 'key',
					'measurement_id' => 'G-123',
					'domain'         => 'wp-cli.org',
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
				'loaded'       => true,
				'version'      => '6.7.1',
				'is_multisite' => false,
				'db_type'      => 'mysql',
				'locale'       => 'en_US',
			],
			[ 'SHELL' => '/bin/bash' ]
		);
	}
}
