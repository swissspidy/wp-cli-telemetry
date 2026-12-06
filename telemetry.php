<?php
/**
 * WP-CLI Telemetry package entrypoint.
 *
 * Loaded automatically by WP-CLI via Composer's `autoload.files` directive.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

if ( ! class_exists( 'WP_CLI' ) || defined( 'WP_CLI_TELEMETRY_LOADED' ) ) {
	return;
}

define( 'WP_CLI_TELEMETRY_LOADED', true );

if ( file_exists( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
}

WP_CLI::add_command( 'telemetry', WP_CLI\Telemetry\TelemetryCommand::class );
WP_CLI\Telemetry\Telemetry::instance()->bootstrap();
