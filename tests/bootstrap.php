<?php
/**
 * PHPUnit bootstrap for swissspidy/wp-cli-telemetry.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

$wp_cli_telemetry_tests_bootstrap = dirname( __DIR__ ) . '/vendor/wp-cli/wp-cli-tests/tests/bootstrap.php';
if ( file_exists( $wp_cli_telemetry_tests_bootstrap ) ) {
	require_once $wp_cli_telemetry_tests_bootstrap;
} else {
	require_once dirname( __DIR__ ) . '/vendor/autoload.php';
}
