<?php
/**
 * WP-CLI management commands for inspecting and controlling telemetry.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

use WP_CLI;
use WP_CLI\Utils;
use WP_CLI_Command;

/**
 * Inspects, tests, and manages anonymous WP-CLI telemetry.
 *
 * ## EXAMPLES
 *
 *     # View current telemetry status and configuration.
 *     $ wp telemetry status
 *
 *     # Preview the exact anonymized payload without sending anything.
 *     $ wp telemetry preview
 *
 *     # Temporarily pause telemetry collection.
 *     $ wp telemetry disable
 *
 *     # Resume telemetry collection.
 *     $ wp telemetry enable
 *
 * @when before_wp_load
 */
final class TelemetryCommand extends WP_CLI_Command {

	/**
	 * Display current telemetry status, configuration, and queue details.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp telemetry status
	 *     $ wp telemetry status --format=json
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function status( array $args, array $assoc_args ): void {
		$telemetry = Telemetry::instance();
		$config    = $telemetry->resolve_config();
		$storage   = $telemetry->create_storage( $config );

		$last_flush = $storage->get_last_flush_at();
		$endpoint   = '' !== $config->endpoint ? $config->endpoint : '(default / not set)';

		$rows = [
			[
				'setting' => 'enabled',
				'value'   => $config->enabled ? 'yes' : 'no',
			],
			[
				'setting' => 'status',
				'value'   => $this->describe_status( $config ),
			],
			[
				'setting' => 'transport',
				'value'   => $config->transport,
			],
			[
				'setting' => 'endpoint',
				'value'   => $endpoint,
			],
			[
				'setting' => 'otlp_signal',
				'value'   => $config->otlp_signal,
			],
			[
				'setting' => 'otlp_headers',
				'value'   => $this->format_masked_headers( $config->otlp_headers ),
			],
			[
				'setting' => 'api_key',
				'value'   => PrivacySanitizer::mask_secret( $config->api_key ),
			],
			[
				'setting' => 'measurement_id',
				'value'   => '' !== $config->measurement_id ? $config->measurement_id : '(not set)',
			],
			[
				'setting' => 'domain',
				'value'   => '' !== $config->domain ? $config->domain : '(not set)',
			],
			[
				'setting' => 'delivery_mode',
				'value'   => $config->mode,
			],
			[
				'setting' => 'include_custom_commands',
				'value'   => $config->include_custom_commands ? 'yes' : 'no',
			],
			[
				'setting' => 'client_id',
				'value'   => $storage->get_or_create_client_id(),
			],
			[
				'setting' => 'storage_dir',
				'value'   => $storage->get_directory(),
			],
			[
				'setting' => 'queued_events',
				'value'   => (string) $storage->get_queue_count(),
			],
			[
				'setting' => 'last_flush',
				'value'   => null !== $last_flush ? gmdate( 'Y-m-d\TH:i:s\Z', $last_flush ) : 'never',
			],
			[
				'setting' => 'package_version',
				'value'   => Telemetry::VERSION,
			],
		];

		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );
		Utils\format_items( is_string( $format ) ? $format : 'table', $rows, [ 'setting', 'value' ] );
	}

	/**
	 * Enable anonymous telemetry collection locally.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp telemetry enable
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function enable( array $args, array $assoc_args ): void {
		$telemetry = Telemetry::instance();
		$storage   = $telemetry->create_storage();

		if ( ! $storage->set_enabled( true ) ) {
			WP_CLI::error( 'Failed to write telemetry configuration file.' );
		}

		$config = $telemetry->resolve_config();
		if ( ! $config->enabled && null !== $config->disabled_reason ) {
			WP_CLI::warning( 'Telemetry enabled locally, but still overridden: ' . $config->disabled_reason );
			return;
		}

		WP_CLI::success( 'Anonymous WP-CLI telemetry is enabled.' );
	}

	/**
	 * Disable anonymous telemetry collection locally.
	 *
	 * ## OPTIONS
	 *
	 * [--clear-queue]
	 * : Also clear any pending queued events that have not been sent yet.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp telemetry disable
	 *     $ wp telemetry disable --clear-queue
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function disable( array $args, array $assoc_args ): void {
		$telemetry = Telemetry::instance();
		$storage   = $telemetry->create_storage();

		if ( ! $storage->set_enabled( false ) ) {
			WP_CLI::error( 'Failed to write telemetry configuration file.' );
		}

		$clear_queue = (bool) Utils\get_flag_value( $assoc_args, 'clear-queue', false );
		if ( $clear_queue ) {
			$cleared = $storage->clear_queue();
			WP_CLI::log( sprintf( 'Cleared %d queued event(s).', $cleared ) );
		}

		WP_CLI::success( 'Anonymous WP-CLI telemetry is disabled.' );
	}

	/**
	 * Preview an example anonymized telemetry payload without sending any data.
	 *
	 * ## OPTIONS
	 *
	 * [--command=<command>]
	 * : Example command path to simulate in the preview.
	 * ---
	 * default: plugin list
	 * ---
	 *
	 * [--wire]
	 * : Show the transport-specific wire payload (e.g. GA4, PostHog, Plausible, HTTP) instead of the canonical event schema.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp telemetry preview
	 *     $ wp telemetry preview --command="core update" --wire
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function preview( array $args, array $assoc_args ): void {
		$telemetry = Telemetry::instance();
		$config    = $telemetry->resolve_config();
		$storage   = $telemetry->create_storage( $config );

		$raw_command = Utils\get_flag_value( $assoc_args, 'command', 'plugin list' );
		$command     = is_string( $raw_command ) && '' !== trim( $raw_command ) ? trim( $raw_command ) : 'plugin list';
		$wire        = (bool) Utils\get_flag_value( $assoc_args, 'wire', false );
		$format      = Utils\get_flag_value( $assoc_args, 'format', 'json' );

		$event = $telemetry->get_collector()->collect(
			$storage->get_or_create_client_id(),
			Event::NAME_COMMAND_EXECUTED,
			$command,
			1,
			[
				'format' => 'json',
				'status' => 'active',
			],
			[ 'format', 'status' ],
			142,
			'success',
			$config->include_custom_commands
		);

		$payload = $wire
			? $telemetry->create_dispatcher( $config )->resolve_transport( $config )->format_payload( [ $event ] )
			: $event->to_array();

		if ( 'yaml' === $format ) {
			WP_CLI::line( \Mustangostang\Spyc::YAMLDump( $payload, 2, 0 ) );
			return;
		}

		$encoded = json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			WP_CLI::error( 'Failed to encode preview payload as JSON.' );
		}

		WP_CLI::line( $encoded );
	}

	/**
	 * Immediately flush all queued telemetry events synchronously.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp telemetry flush
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function flush( array $args, array $assoc_args ): void {
		$telemetry = Telemetry::instance();
		$config    = $telemetry->resolve_config();

		if ( ! $config->is_transport_configured() && null === $telemetry->get_custom_transport() ) {
			WP_CLI::error(
				sprintf( 'Telemetry transport "%s" is not configured. Check `wp telemetry status`.', $config->transport )
			);
		}

		$storage = $telemetry->create_storage( $config );
		$pending = $storage->get_queue_count();
		if ( 0 === $pending ) {
			WP_CLI::success( 'Telemetry queue is already empty.' );
			return;
		}

		$dispatcher = $telemetry->create_dispatcher( $config );
		$result     = $dispatcher->flush_now( $config );

		if ( ! $result->success ) {
			WP_CLI::error(
				sprintf(
					'Failed to flush telemetry queue (%d/%d sent): %s',
					$result->sent_count,
					$pending,
					$result->error
				)
			);
		}

		WP_CLI::success( sprintf( 'Flushed %d queued telemetry event(s) via %s.', $result->sent_count, $config->transport ) );
	}

	/**
	 * Send a single anonymized test event synchronously to verify backend connectivity.
	 *
	 * ## OPTIONS
	 *
	 * [--validate]
	 * : Enable backend validation mode (e.g. GA4 `/debug/mp/collect`) and print raw response details.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp telemetry test
	 *     $ wp telemetry test --validate
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function test( array $args, array $assoc_args ): void {
		$telemetry = Telemetry::instance();
		$config    = $telemetry->resolve_config();

		$validate_flag = (bool) Utils\get_flag_value( $assoc_args, 'validate', false );
		if ( $validate_flag && ! $config->debug ) {
			$config = new Config(
				$config->enabled,
				$config->disabled_reason,
				$config->transport,
				$config->endpoint,
				$config->api_key,
				$config->measurement_id,
				$config->domain,
				Config::MODE_SYNC,
				$config->include_custom_commands,
				true,
				$config->storage_dir,
				$config->timeout,
				$config->flush_interval,
				$config->max_queue_size,
				$config->otlp_signal,
				$config->otlp_headers,
				$config->otlp_endpoint_is_signal_specific
			);
		}

		if ( ! $config->is_transport_configured() && null === $telemetry->get_custom_transport() ) {
			WP_CLI::error(
				sprintf( 'Telemetry transport "%s" is not configured. Check `wp telemetry status`.', $config->transport )
			);
		}

		$storage = $telemetry->create_storage( $config );
		$event   = $telemetry->get_collector()->collect(
			$storage->get_or_create_client_id(),
			Event::NAME_TELEMETRY_TEST,
			'cli info',
			0,
			[],
			[],
			1,
			'success',
			$config->include_custom_commands
		);

		$transport = $telemetry->create_dispatcher( $config )->resolve_transport( $config );
		$result    = $transport->send( [ $event ] );

		if ( $validate_flag && '' !== $result->response_body ) {
			WP_CLI::log( 'Response body: ' . $result->response_body );
		}

		if ( ! $result->success ) {
			WP_CLI::error(
				sprintf(
					'Telemetry test failed via %s (HTTP %d): %s',
					$transport->get_name(),
					$result->status_code,
					$result->error
				)
			);
		}

		WP_CLI::success(
			sprintf(
				'Sent test telemetry event via %s (HTTP %d).',
				$transport->get_name(),
				$result->status_code
			)
		);
	}

	/**
	 * Rotate the local anonymous client ID to a new random UUIDv4.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp telemetry reset-id
	 *
	 * @subcommand reset-id
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function reset_id( array $args, array $assoc_args ): void {
		$storage = Telemetry::instance()->create_storage();
		$new_id  = $storage->reset_client_id();

		WP_CLI::success( sprintf( 'Generated new anonymous client ID: %s', $new_id ) );
	}

	/**
	 * Clear all unsent events from the local telemetry queue.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp telemetry clear
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function clear( array $args, array $assoc_args ): void {
		$storage = Telemetry::instance()->create_storage();
		$cleared = $storage->clear_queue();

		WP_CLI::success( sprintf( 'Cleared %d queued telemetry event(s).', $cleared ) );
	}

	/**
	 * Build a human-readable status summary string.
	 *
	 * @param Config $config Resolved configuration.
	 * @return string
	 */
	private function describe_status( Config $config ): string {
		if ( ! $config->enabled ) {
			return $config->disabled_reason ?? 'Disabled';
		}

		if ( ! $config->is_transport_configured() && null === Telemetry::instance()->get_custom_transport() ) {
			return sprintf( 'Enabled, but transport "%s" is missing required configuration.', $config->transport );
		}

		return 'Active';
	}

	/**
	 * Format OTLP headers with masked values for safe terminal display.
	 *
	 * @param array<string, string> $headers Configured OTLP headers.
	 * @return string
	 */
	private function format_masked_headers( array $headers ): string {
		if ( [] === $headers ) {
			return '(none)';
		}

		$parts = [];
		foreach ( $headers as $name => $value ) {
			$parts[] = $name . '=' . PrivacySanitizer::mask_secret( $value );
		}

		return implode( ', ', $parts );
	}
}
