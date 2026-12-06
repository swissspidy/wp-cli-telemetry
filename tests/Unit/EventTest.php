<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;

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
				'loaded'       => true,
				'version'      => '6.7.1',
				'is_multisite' => false,
				'db_type'      => 'mariadb',
				'locale'       => 'en_US',
			],
			[ 'SHELL' => '/bin/bash' ]
		);

		$array    = $event->to_array();
		$restored = Event::from_array( $array );

		$this->assertSame( $array, $restored->to_array() );

		$flat = $restored->to_flat_properties();
		$this->assertSame( 'plugin list', $flat['command'] );
		$this->assertSame( 'plugin', $flat['command_root'] );
		$this->assertSame( 'core', $flat['command_type'] );
		$this->assertSame( 'format,status', $flat['flags'] );
		$this->assertSame( 'json', $flat['output_format'] );
		$this->assertSame( 250, $flat['duration_ms'] );
		$this->assertSame( '6.7.1', $flat['wp_version'] );
		$this->assertSame( 'mariadb', $flat['wp_db_type'] );
		$this->assertSame( 'en_US', $flat['wp_locale'] );
	}

	public function test_from_array_throws_on_malformed_payload(): void {
		$this->expectException( InvalidArgumentException::class );

		Event::from_array( [ 'event_id' => 'only-partial' ] );
	}
}
