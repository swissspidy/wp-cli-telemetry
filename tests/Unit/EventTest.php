<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use InvalidArgumentException;
use WP_CLI\Telemetry\CoreCommands;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;
use WP_CLI\Tests\TestCase;

final class EventTest extends TestCase {

	public function test_generate_uuid_v4_produces_valid_unique_uuids(): void {
		$first  = Event::generate_uuid_v4();
		$second = Event::generate_uuid_v4();

		$pattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
		$this->assertMatchesRegularExpression( $pattern, $first );
		$this->assertMatchesRegularExpression( $pattern, $second );
		$this->assertNotSame( $first, $second );
	}

	public function test_to_array_and_from_array_roundtrip(): void {
		$collector = new EventCollector();
		$event     = $collector->collect(
			Event::generate_uuid_v4(),
			Event::NAME_COMMAND_EXECUTED,
			'plugin list',
			0,
			[
				'format' => 'json',
				'status' => 'active',
			],
			[ 'format', 'status' ],
			250,
			'success',
			false,
			null,
			[],
			[
				'loaded'               => true,
				'version'              => '6.7.1',
				'is_multisite'         => false,
				'db_type'              => 'mariadb',
				'locale'               => 'en_US',
				'active_plugins_count' => 12,
			],
			[ 'SHELL' => '/bin/bash' ],
			[
				'origin'         => CoreCommands::ORIGIN_BUNDLED,
				'package'        => 'wp-cli/extension-command',
				'peak_memory_mb' => 32.5,
			]
		);

		$array    = $event->to_array();
		$restored = Event::from_array( $array );

		$this->assertSame( $array, $restored->to_array() );
		$this->assertSame( CoreCommands::ORIGIN_BUNDLED, $restored->command['origin'] );
		$this->assertSame( 'wp-cli/extension-command', $restored->command['package'] );
		$this->assertSame( 32.5, $restored->command['peak_memory_mb'] );
		$this->assertSame( '6-15', $restored->wordpress['active_plugins_bucket'] );
	}

	public function test_from_array_throws_on_malformed_payload(): void {
		$this->expectException( InvalidArgumentException::class );

		Event::from_array( [ 'event_id' => 'only-partial' ] );
	}

	public function test_from_array_backfills_legacy_queued_event_for_otlp_flush(): void {
		$legacy = [
			'schema_version' => 1,
			'event_id'       => Event::generate_uuid_v4(),
			'client_id'      => Event::generate_uuid_v4(),
			'event_name'     => Event::NAME_COMMAND_EXECUTED,
			'timestamp'      => '2026-01-01T00:00:00.000000Z',
			'command'        => [
				'name'                 => 'plugin list',
				'root'                 => 'plugin',
				'type'                 => 'core',
				'positional_arg_count' => 0,
				'flags'                => [ 'format' ],
				'global_flags'         => [],
				'output_format'        => 'json',
				'duration_ms'          => 120,
				'outcome'              => 'success',
				'remote_scheme'        => null,
			],
			'environment'    => [
				'wp_cli_version'      => '2.11.0',
				'wp_cli_install_type' => 'phar',
				'telemetry_version'   => '0.1.0',
				'php_version'         => '8.3.0',
				'php_minor_version'   => '8.3',
				'php_sapi'            => 'cli',
				'php_memory_limit'    => '512M',
				'os'                  => 'Linux',
				'os_arch'             => 'x86_64',
				'shell'               => 'bash',
				'is_interactive'      => false,
				'is_ci'               => false,
				'ci_provider'         => 'none',
				'is_container'        => false,
				'dev_environment'     => 'none',
			],
			'config'         => [
				'has_global_config'       => false,
				'has_project_config'      => false,
				'has_system_config'       => false,
				'has_aliases'             => false,
				'alias_count'             => 0,
				'is_alias_used'           => false,
				'skip_plugins'            => false,
				'skip_themes'             => false,
				'skip_packages'           => false,
				'color'                   => false,
				'quiet'                   => false,
				'debug'                   => false,
				'allow_root'              => false,
				'context'                 => 'auto',
				'require_count'           => 0,
				'disabled_commands_count' => 0,
			],
			'wordpress'      => [
				'loaded'               => false,
				'version'              => null,
				'is_multisite'         => null,
				'is_subdomain_install' => null,
				'db_type'              => null,
				'locale'               => null,
			],
		];

		$restored = Event::from_array( $legacy );
		$this->assertSame( CoreCommands::ORIGIN_BUNDLED, $restored->command['origin'] );
		$this->assertNull( $restored->command['package'] );
		$this->assertSame( 0, $restored->environment['installed_packages_count'] );
		$this->assertSame( [], $restored->environment['official_packages'] );

		$otlp    = new \WP_CLI\Telemetry\Transport\OtlpTransport(
			new \WP_CLI\Telemetry\Http\CurlHttpClient(),
			'https://otlp.example.com'
		);
		$payload = $otlp->format_payload( [ $restored ] );
		$this->assertArrayHasKey( 'resourceSpans', $payload );
	}
}
