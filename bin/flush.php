#!/usr/bin/env php
<?php
/**
 * Detached background worker for flushing queued WP-CLI telemetry events.
 *
 * Usage: php bin/flush.php <storage_dir>
 *
 * Exits silently in all cases so background telemetry never interferes with terminal output.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) {
	exit( 0 );
}

$wp_cli_telemetry_storage_dir = isset( $argv[1] ) && is_string( $argv[1] ) ? trim( $argv[1] ) : '';
if ( '' === $wp_cli_telemetry_storage_dir || ! is_dir( $wp_cli_telemetry_storage_dir ) ) {
	exit( 0 );
}

// Register a minimal PSR-4 autoloader for WP_CLI\Telemetry\ so this worker runs cleanly
// regardless of whether the package is installed standalone or inside ~/.wp-cli/packages/.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'WP_CLI\\Telemetry\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$file     = dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

try {
	$wp_cli_telemetry_storage      = new \WP_CLI\Telemetry\Storage( $wp_cli_telemetry_storage_dir );
	$wp_cli_telemetry_local_config = $wp_cli_telemetry_storage->read_config();
	if ( isset( $wp_cli_telemetry_local_config['enabled'] ) && false === $wp_cli_telemetry_local_config['enabled'] ) {
		exit( 0 );
	}

	$wp_cli_telemetry_config = $wp_cli_telemetry_storage->read_worker_config();

	if ( null === $wp_cli_telemetry_config || ! $wp_cli_telemetry_config->is_transport_configured() ) {
		exit( 0 );
	}

	// Re-instantiate storage with the configured max queue size.
	$wp_cli_telemetry_storage    = new \WP_CLI\Telemetry\Storage(
		$wp_cli_telemetry_storage_dir,
		$wp_cli_telemetry_config->max_queue_size
	);
	$wp_cli_telemetry_dispatcher = new \WP_CLI\Telemetry\Dispatcher( $wp_cli_telemetry_storage );
	$wp_cli_telemetry_dispatcher->flush_now( $wp_cli_telemetry_config );
} catch ( \Throwable ) {
	// Never emit unhandled exceptions from background telemetry worker.
	exit( 0 );
}

exit( 0 );
