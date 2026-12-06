<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP_CLI\Telemetry\Telemetry;

final class TelemetryTest extends TestCase {

	public function test_extract_synopsis_flags_parses_explicit_flags_and_assoc_args(): void {
		$synopsis = '<plugin>... [--version=<version>] [--force] [--activate] [--activate-network] [--insecure]';
		$flags    = Telemetry::extract_synopsis_flags( $synopsis );

		$this->assertSame(
			[ 'version', 'force', 'activate', 'activate-network', 'insecure' ],
			$flags
		);
	}

	public function test_extract_synopsis_flags_returns_null_for_generic_synopses(): void {
		$synopsis = '[--<field>=<value>] [--format=<format>]';

		$this->assertNull( Telemetry::extract_synopsis_flags( $synopsis ) );
	}

	public function test_extract_synopsis_flags_returns_null_for_empty_synopsis(): void {
		$this->assertNull( Telemetry::extract_synopsis_flags( '' ) );
	}
}
