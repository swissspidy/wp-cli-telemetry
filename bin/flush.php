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
	return;
}

$wp_cli_telemetry_storage_dir = isset( $argv[1] ) && is_string( $argv[1] ) ? trim( $argv[1] ) : '';
if ( '' === $wp_cli_telemetry_storage_dir || ! is_dir( $wp_cli_telemetry_storage_dir ) ) {
	return;
}

// Register a minimal PSR-4 autoloader so this worker runs without loading WP-CLI.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'WP_CLI\\Telemetry\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$file = dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

try {
	$wp_cli_telemetry_is_truthy = static function ( string $env_name ): bool {
		$value = getenv( $env_name );
		return false !== $value && in_array( strtolower( trim( $value ) ), [ '1', 'true', 'yes', 'on' ], true );
	};

	if ( $wp_cli_telemetry_is_truthy( 'DO_NOT_TRACK' ) || $wp_cli_telemetry_is_truthy( 'WP_CLI_TELEMETRY_DISABLED' ) ) {
		return;
	}

	$wp_cli_telemetry_storage      = new \WP_CLI\Telemetry\Storage( $wp_cli_telemetry_storage_dir );
	$wp_cli_telemetry_local_config = $wp_cli_telemetry_storage->read_config();
	if ( isset( $wp_cli_telemetry_local_config['enabled'] ) && false === $wp_cli_telemetry_local_config['enabled'] ) {
		return;
	}

	if (
		$wp_cli_telemetry_is_truthy( 'WP_CLI_TELEMETRY_REQUIRE_OPT_IN' )
		&& true !== ( $wp_cli_telemetry_local_config['enabled'] ?? null )
		&& ! $wp_cli_telemetry_is_truthy( 'WP_CLI_TELEMETRY_ENABLED' )
	) {
		return;
	}

	// Enforce saved local-only preference using Config::from_sources() precedence.
	$wp_cli_telemetry_env_transport = getenv( 'WP_CLI_TELEMETRY_TRANSPORT' );
	if ( false !== $wp_cli_telemetry_env_transport && '' !== trim( $wp_cli_telemetry_env_transport ) ) {
		if ( \WP_CLI\Telemetry\Config::TRANSPORT_NULL === strtolower( trim( $wp_cli_telemetry_env_transport ) ) ) {
			return;
		}
	} elseif ( isset( $wp_cli_telemetry_local_config['local_only'] ) && true === $wp_cli_telemetry_local_config['local_only'] ) {
		return;
	}

	$wp_cli_telemetry_config = $wp_cli_telemetry_storage->read_worker_config();
	if ( null === $wp_cli_telemetry_config || ! $wp_cli_telemetry_config->is_transport_configured() ) {
		return;
	}

	$wp_cli_telemetry_dispatcher = new \WP_CLI\Telemetry\Dispatcher( $wp_cli_telemetry_storage );
	$wp_cli_telemetry_dispatcher->flush_now( $wp_cli_telemetry_config );
} catch ( \Throwable $e ) {
	// Never emit unhandled exceptions from background telemetry worker.
	return;
}
