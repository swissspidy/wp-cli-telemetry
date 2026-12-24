<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use WP_CLI\Telemetry\Config;
use WP_CLI\Tests\TestCase;

final class ConfigTest extends TestCase {

	public function test_defaults_are_enabled_with_otlp_async_and_local_history(): void {
		$config = Config::from_sources( [], [], [], '/tmp/wp-telemetry-test' );

		$this->assertTrue( $config->enabled );
		$this->assertNull( $config->disabled_reason );
		$this->assertSame( Config::TRANSPORT_OTLP, $config->transport );
		$this->assertSame( [], $config->otlp_headers );
		$this->assertFalse( $config->otlp_endpoint_is_signal_specific );
		$this->assertSame( Config::MODE_ASYNC, $config->mode );
		$this->assertFalse( $config->include_custom_commands );
		$this->assertTrue( $config->local_history );
		$this->assertSame( '/tmp/wp-telemetry-test', $config->storage_dir );
		$this->assertFalse( $config->is_transport_configured() );
		$this->assertFalse( $config->will_deliver_events() );
	}

	public function test_standard_otel_environment_variables_configure_otlp(): void {
		$config = Config::from_sources(
			[],
			[],
			[
				'OTEL_EXPORTER_OTLP_ENDPOINT' => 'https://otlp.example.com',
				'OTEL_EXPORTER_OTLP_HEADERS'  => 'Authorization=Basic%20abc123,x-dataset=wp-cli',
				'OTEL_EXPORTER_OTLP_TIMEOUT'  => '3500',
			],
			'/tmp/wp-telemetry-test'
		);

		$this->assertSame( Config::TRANSPORT_OTLP, $config->transport );
		$this->assertSame( 'https://otlp.example.com', $config->endpoint );
		$this->assertFalse( $config->otlp_endpoint_is_signal_specific );
		$this->assertSame(
			[
				'Authorization' => 'Basic abc123',
				'x-dataset'     => 'wp-cli',
			],
			$config->otlp_headers
		);
		$this->assertSame( 3.5, $config->timeout );
		$this->assertTrue( $config->is_transport_configured() );
		$this->assertTrue( $config->will_deliver_events() );
	}

	public function test_traces_specific_otel_endpoint_and_headers_take_precedence(): void {
		$config = Config::from_sources(
			[
				'otlp_headers' => [
					'x-source' => 'yaml',
				],
			],
			[],
			[
				'OTEL_EXPORTER_OTLP_ENDPOINT'        => 'https://generic.example.com',
				'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => 'https://tempo.example.com/otlp/v1/traces',
				'OTEL_EXPORTER_OTLP_HEADERS'         => 'x-source=generic,x-team=core',
				'OTEL_EXPORTER_OTLP_TRACES_HEADERS'  => 'x-source=traces-env',
			],
			'/tmp/wp-telemetry-test'
		);

		$this->assertSame( 'https://tempo.example.com/otlp/v1/traces', $config->endpoint );
		$this->assertTrue( $config->otlp_endpoint_is_signal_specific );
		$this->assertSame(
			[
				'x-source' => 'traces-env',
				'x-team'   => 'core',
			],
			$config->otlp_headers
		);
	}

	public function test_opt_out_controls_always_disable_telemetry(): void {
		$dnt = Config::from_sources( [ 'enabled' => true ], [ 'enabled' => true ], [ 'DO_NOT_TRACK' => '1' ], '/tmp/t' );
		$this->assertFalse( $dnt->enabled );
		$this->assertStringContainsString( 'DO_NOT_TRACK', (string) $dnt->disabled_reason );

		$env_off = Config::from_sources( [ 'enabled' => true ], [ 'enabled' => true ], [ 'WP_CLI_TELEMETRY_DISABLED' => 'true' ], '/tmp/t' );
		$this->assertFalse( $env_off->enabled );
		$this->assertStringContainsString( 'WP_CLI_TELEMETRY_DISABLED', (string) $env_off->disabled_reason );

		$yaml_off = Config::from_sources( [ 'enabled' => false ], [ 'enabled' => true ], [], '/tmp/t' );
		$this->assertFalse( $yaml_off->enabled );
		$this->assertStringContainsString( 'wp-cli.yml', (string) $yaml_off->disabled_reason );

		$local_off = Config::from_sources( [], [ 'enabled' => false ], [], '/tmp/t' );
		$this->assertFalse( $local_off->enabled );
		$this->assertStringContainsString( 'wp telemetry disable', (string) $local_off->disabled_reason );
	}

	public function test_env_overrides_yaml_and_clamps_timeout(): void {
		$config = Config::from_sources(
			[
				'transport'     => 'file',
				'endpoint'      => '/tmp/yaml.jsonl',
				'mode'          => 'async',
				'local_history' => true,
			],
			[],
			[
				'WP_CLI_TELEMETRY_TRANSPORT'               => 'otlp',
				'WP_CLI_TELEMETRY_ENDPOINT'                => 'https://otlp.example.com',
				'WP_CLI_TELEMETRY_MODE'                    => 'sync',
				'WP_CLI_TELEMETRY_INCLUDE_CUSTOM_COMMANDS' => '1',
				'WP_CLI_TELEMETRY_LOCAL_HISTORY'           => '0',
				'WP_CLI_TELEMETRY_TIMEOUT'                 => '99',
			],
			'/tmp/wp-telemetry-test'
		);

		$this->assertSame( Config::TRANSPORT_OTLP, $config->transport );
		$this->assertSame( 'https://otlp.example.com', $config->endpoint );
		$this->assertSame( Config::MODE_SYNC, $config->mode );
		$this->assertTrue( $config->include_custom_commands );
		$this->assertFalse( $config->local_history );
		$this->assertSame( 10.0, $config->timeout );
	}

	public function test_unknown_transport_falls_back_to_otlp_and_null_does_not_deliver(): void {
		$unknown = Config::from_sources( [ 'transport' => 'unsupported' ], [], [], '/tmp/t' );
		$this->assertSame( Config::TRANSPORT_OTLP, $unknown->transport );

		$null = Config::from_sources( [ 'transport' => 'null' ], [], [], '/tmp/t' );
		$this->assertTrue( $null->is_transport_configured() );
		$this->assertFalse( $null->will_deliver_events() );

		$file = Config::from_sources( [ 'transport' => 'file' ], [], [], '/tmp/t' );
		$this->assertTrue( $file->is_transport_configured() );
		$this->assertTrue( $file->will_deliver_events() );
	}

	public function test_worker_array_roundtrip(): void {
		$original = Config::from_sources(
			[
				'transport'           => 'otlp',
				'endpoint'            => 'https://otlp.example.com',
				'otlp_headers'        => [
					'Authorization' => 'Bearer abc',
					'x-dataset'     => 'wp-cli',
				],
				'resource_attributes' => [
					'deployment.environment' => 'production',
					'cloud.provider'         => 'acme-host',
				],
				'timeout'             => 4.5,
			],
			[],
			[],
			'/tmp/wp-telemetry-worker'
		);

		$restored = Config::from_worker_array( $original->to_worker_array() );
		$this->assertInstanceOf( Config::class, $restored );

		$this->assertSame( 'otlp', $restored->transport );
		$this->assertSame( 'https://otlp.example.com', $restored->endpoint );
		$this->assertSame(
			[
				'Authorization' => 'Bearer abc',
				'x-dataset'     => 'wp-cli',
			],
			$restored->otlp_headers
		);
		$this->assertSame(
			[
				'deployment.environment' => 'production',
				'cloud.provider'         => 'acme-host',
			],
			$restored->resource_attributes
		);
		$this->assertSame( 4.5, $restored->timeout );
		$this->assertSame( '/tmp/wp-telemetry-worker', $restored->storage_dir );

		// Legacy non-traces or api_key worker snapshots are rejected.
		$legacy_logs = array_merge( $original->to_worker_array(), [ 'otlp_signal' => 'logs' ] );
		$this->assertNull( Config::from_worker_array( $legacy_logs ) );
		$legacy_key = array_merge( $original->to_worker_array(), [ 'api_key' => 'legacy-token' ] );
		$this->assertNull( Config::from_worker_array( $legacy_key ) );

		// YAML comma-separated string syntax for otlp_headers and resource_attributes is preserved.
		$yaml_strings = Config::from_sources(
			[
				'endpoint'            => 'https://otlp.example.com',
				'otlp_headers'        => 'Authorization=Bearer%20yaml-tok,x-env=prod',
				'resource_attributes' => 'deployment.environment=production,cloud.provider=acme',
			],
			[],
			[],
			'/tmp/wp-telemetry-yaml-strings'
		);
		$this->assertSame(
			[
				'Authorization' => 'Bearer yaml-tok',
				'x-env'         => 'prod',
			],
			$yaml_strings->otlp_headers
		);
		$this->assertSame(
			[
				'deployment.environment' => 'production',
				'cloud.provider'         => 'acme',
			],
			$yaml_strings->resource_attributes
		);
	}

	public function test_resource_attributes_merge_and_precedence(): void {
		$config = Config::from_sources(
			[
				'resource_attributes' => [
					' deployment.environment ' => 'staging',
					'cloud.provider'           => 'yaml-host',
				],
			],
			[],
			[
				'OTEL_RESOURCE_ATTRIBUTES'             => 'deployment.environment=production,cloud.region=eu-central-1,auth.token=secret',
				'WP_CLI_TELEMETRY_RESOURCE_ATTRIBUTES' => 'cloud.provider=env-host',
			],
			'/tmp/wp-telemetry-resource'
		);

		$this->assertSame(
			[
				'deployment.environment' => 'production',
				'cloud.provider'         => 'env-host',
				'cloud.region'           => 'eu-central-1',
			],
			$config->resource_attributes
		);
	}

	public function test_require_opt_in_policy_and_local_preferences(): void {
		$pending = Config::from_sources(
			[
				'endpoint'       => 'http://127.0.0.1:4318',
				'require_opt_in' => true,
			],
			[],
			[],
			'/tmp/wp-telemetry-opt-in'
		);
		$this->assertTrue( $pending->require_opt_in );
		$this->assertFalse( $pending->enabled );
		$this->assertStringContainsString( 'Opt-in required', (string) $pending->disabled_reason );

		$opted_in = Config::from_sources(
			[
				'endpoint'       => 'http://127.0.0.1:4318',
				'require_opt_in' => true,
			],
			[ 'enabled' => true ],
			[],
			'/tmp/wp-telemetry-opt-in'
		);
		$this->assertTrue( $opted_in->enabled );
		$this->assertSame( 'http://127.0.0.1:4318', $opted_in->endpoint );

		$opted_in_env = Config::from_sources( [ 'require_opt_in' => true ], [], [ 'WP_CLI_TELEMETRY_ENABLED' => '1' ], '/tmp/t' );
		$this->assertTrue( $opted_in_env->enabled );

		$disabled_local = Config::from_sources( [ 'require_opt_in' => true ], [ 'enabled' => false ], [ 'WP_CLI_TELEMETRY_ENABLED' => '1' ], '/tmp/t' );
		$this->assertFalse( $disabled_local->enabled );

		$local_only = Config::from_sources(
			[
				'transport' => 'otlp',
				'endpoint'  => 'http://127.0.0.1:4318',
			],
			[
				'enabled'    => true,
				'local_only' => true,
			],
			[],
			'/tmp/wp-telemetry-opt-in'
		);
		$this->assertSame( Config::TRANSPORT_NULL, $local_only->transport );
		$this->assertFalse( $local_only->will_deliver_events() );

		$local_endpoint = Config::from_sources(
			[],
			[
				'enabled'  => true,
				'endpoint' => 'https://my-otel.example.com',
			],
			[],
			'/tmp/wp-telemetry-opt-in'
		);
		$this->assertSame( 'https://my-otel.example.com', $local_endpoint->endpoint );
		$this->assertTrue( $local_endpoint->will_deliver_events() );

		// Saved OTLP endpoint must not be reused as a file path when transport is `file`.
		$file_transport = Config::from_sources(
			[ 'transport' => 'file' ],
			[
				'enabled'  => true,
				'endpoint' => 'https://my-otel.example.com',
			],
			[],
			'/tmp/wp-telemetry-opt-in'
		);
		$this->assertSame( Config::TRANSPORT_FILE, $file_transport->transport );
		$this->assertSame( '/tmp/wp-telemetry-opt-in/events.jsonl', $file_transport->endpoint );
	}
}
