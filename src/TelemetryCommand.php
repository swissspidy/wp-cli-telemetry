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
 * Inspects, tests, and manages anonymous WP-CLI telemetry and local usage stats.
 *
 * ## EXAMPLES
 *
 *     # View current telemetry status and configuration.
 *     $ wp telemetry status
 *
 *     # View personal local WP-CLI usage statistics.
 *     $ wp telemetry stats
 *
 *     # Audit recent anonymized telemetry events recorded locally.
 *     $ wp telemetry log
 *
 *     # Preview an anonymized payload without sending anything.
 *     $ wp telemetry preview --wire
 *
 *     # Temporarily pause telemetry collection.
 *     $ wp telemetry disable
 *
 * @when before_wp_load
 */
final class TelemetryCommand extends WP_CLI_Command {

	/**
	 * Display current telemetry status, configuration, queue, and local history details.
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
		$history   = $telemetry->create_history_store( $config );

		$last_flush = $storage->get_last_flush_at();
		$endpoint   = '' !== $config->endpoint ? $this->redact_endpoint_credentials( $config->endpoint ) : '(not set)';

		$rows = $this->kv_rows(
			[
				'enabled'                 => $config->enabled ? 'yes' : 'no',
				'require_opt_in'          => $config->require_opt_in ? 'yes' : 'no',
				'status'                  => $this->describe_status( $config ),
				'transport'               => $config->transport,
				'endpoint'                => $endpoint,
				'otlp_headers'            => $this->format_masked_headers( $config->otlp_headers ),
				'resource_attributes'     => $this->format_resource_attributes( $config->resource_attributes ),
				'delivery_mode'           => $config->mode,
				'include_custom_commands' => $config->include_custom_commands ? 'yes' : 'no',
				'local_history'           => $config->local_history ? 'yes' : 'no',
				'history_events'          => (string) $history->count(),
				'client_id'               => $storage->get_or_create_client_id(),
				'storage_dir'             => $storage->get_directory(),
				'queued_events'           => (string) $storage->get_queue_count(),
				'last_flush'              => null !== $last_flush ? gmdate( 'Y-m-d\TH:i:s\Z', $last_flush ) : 'never',
				'package_version'         => Telemetry::VERSION,
			],
			'setting',
			'value'
		);

		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );
		Utils\format_items( is_string( $format ) ? $format : 'table', $rows, [ 'setting', 'value' ] );
	}

	/**
	 * Display personal local WP-CLI usage statistics from the rolling local history store.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Lookback window in days (use 0 for all retained history).
	 * ---
	 * default: 30
	 * ---
	 *
	 * [--top=<number>]
	 * : Number of top commands and flags to display.
	 * ---
	 * default: 10
	 * ---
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
	 *     $ wp telemetry stats
	 *     $ wp telemetry stats --days=7 --top=5
	 *     $ wp telemetry stats --format=json
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function stats( array $args, array $assoc_args ): void {
		$telemetry = Telemetry::instance();
		$config    = $telemetry->resolve_config();
		$history   = $telemetry->create_history_store( $config );

		$days_raw = Utils\get_flag_value( $assoc_args, 'days', '30' );
		$days     = is_numeric( $days_raw ) ? max( 0, (int) $days_raw ) : 30;

		$top_raw = Utils\get_flag_value( $assoc_args, 'top', '10' );
		$top     = is_numeric( $top_raw ) ? max( 1, min( 100, (int) $top_raw ) ) : 10;

		$format  = Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$summary = $history->summarize( $days, $top );

		if ( 'json' === $format ) {
			$encoded = json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			if ( false === $encoded ) {
				WP_CLI::error( 'Failed to encode stats as JSON.' );
			}
			WP_CLI::line( $encoded );
			return;
		}

		if ( 'yaml' === $format ) {
			WP_CLI::line( \Mustangostang\Spyc::YAMLDump( $summary, 2, 0 ) );
			return;
		}

		if ( 0 === $summary['total_runs'] ) {
			WP_CLI::log(
				sprintf(
					'No local telemetry events recorded yet (window: %s).',
					$days > 0 ? sprintf( 'last %d day(s)', $days ) : 'all time'
				)
			);
			return;
		}

		$window_label = $days > 0 ? sprintf( 'Last %d day(s)', $days ) : 'All retained history';
		$overview     = $this->kv_rows(
			[
				'Window'                     => $window_label,
				'Total runs'                 => (string) $summary['total_runs'],
				'Delivery'                   => sprintf(
					'sent: %d, queued: %d, file: %d, local_only: %d, failed: %d',
					$summary['delivery'][ Dispatcher::STATUS_SENT ] ?? 0,
					$summary['delivery'][ Dispatcher::STATUS_QUEUED ] ?? 0,
					$summary['delivery'][ Dispatcher::STATUS_FILE ] ?? 0,
					$summary['delivery'][ Dispatcher::STATUS_LOCAL_ONLY ] ?? 0,
					$summary['delivery'][ Dispatcher::STATUS_FAILED ] ?? 0
				),
				'Success rate'               => sprintf( '%.1f%% (%d ok / %d error)', $summary['success_rate'], $summary['success_runs'], $summary['error_runs'] ),
				'Duration (avg / p50 / p95)' => sprintf( '%.1f ms / %d ms / %d ms', $summary['avg_duration_ms'], $summary['p50_duration_ms'], $summary['p95_duration_ms'] ),
				'Avg peak memory'            => sprintf( '%.1f MB', $summary['avg_peak_memory_mb'] ),
				'Command origins'            => sprintf(
					'bundled: %d, official_package: %d, custom: %d',
					$summary['origins'][ CommandInspector::ORIGIN_BUNDLED ] ?? 0,
					$summary['origins'][ CommandInspector::ORIGIN_OFFICIAL_PACKAGE ] ?? 0,
					$summary['origins'][ CommandInspector::ORIGIN_CUSTOM ] ?? 0
				),
			],
			'metric',
			'value'
		);

		Utils\format_items( 'table', $overview, [ 'metric', 'value' ] );

		if ( [] !== $summary['top_commands'] ) {
			WP_CLI::line( '' );
			WP_CLI::line( 'Top Commands:' );
			Utils\format_items(
				'table',
				$summary['top_commands'],
				[ 'command', 'origin', 'runs', 'share_pct', 'avg_duration_ms', 'error_rate' ]
			);
		}

		if ( [] !== $summary['top_flags'] ) {
			WP_CLI::line( '' );
			WP_CLI::line( 'Top Flags:' );
			Utils\format_items( 'table', $summary['top_flags'], [ 'flag', 'uses' ] );
		}
	}

	/**
	 * Audit recent anonymized telemetry events stored locally.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Maximum number of recent events to display.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--command=<command>]
	 * : Filter events by command name or prefix (e.g. "plugin").
	 *
	 * [--fields=<fields>]
	 * : Limit the output to specific table fields (comma-separated).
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
	 *     $ wp telemetry log
	 *     $ wp telemetry log --limit=5 --format=json
	 *     $ wp telemetry log --command=plugin --fields=command,origin,outcome
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function log( array $args, array $assoc_args ): void {
		$telemetry = Telemetry::instance();
		$config    = $telemetry->resolve_config();
		$history   = $telemetry->create_history_store( $config );

		$limit_raw = Utils\get_flag_value( $assoc_args, 'limit', '20' );
		$limit     = is_numeric( $limit_raw ) ? max( 1, min( 500, (int) $limit_raw ) ) : 20;

		$cmd_filter = Utils\get_flag_value( $assoc_args, 'command', null );
		$filter     = is_string( $cmd_filter ) && '' !== trim( $cmd_filter ) ? trim( $cmd_filter ) : null;

		$format  = Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$records = $history->query( $limit, null, $filter );

		if ( 'json' === $format ) {
			$payload = array_map(
				static function ( array $record ): array {
					return [
						'delivery_status' => $record['delivery_status'],
						'event'           => $record['event'],
					];
				},
				$records
			);
			$encoded = json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			if ( false === $encoded ) {
				WP_CLI::error( 'Failed to encode telemetry log as JSON.' );
			}
			WP_CLI::line( $encoded );
			return;
		}

		if ( 'yaml' === $format ) {
			WP_CLI::line( \Mustangostang\Spyc::YAMLDump( $records, 2, 0 ) );
			return;
		}

		if ( [] === $records ) {
			WP_CLI::log( 'No matching local telemetry events found.' );
			return;
		}

		$default_fields = [ 'timestamp', 'command', 'origin', 'flags', 'duration_ms', 'memory_mb', 'outcome', 'delivery' ];
		$fields_raw     = Utils\get_flag_value( $assoc_args, 'fields', null );
		$fields         = $default_fields;
		if ( is_string( $fields_raw ) && '' !== trim( $fields_raw ) ) {
			$requested = array_values(
				array_filter(
					array_map( 'trim', explode( ',', $fields_raw ) ),
					static function ( string $f ): bool {
						return '' !== $f;
					}
				)
			);
			$valid     = array_values( array_intersect( $requested, $default_fields ) );
			if ( [] !== $valid ) {
				$fields = $valid;
			}
		}

		$rows = array_map(
			static function ( array $record ): array {
				return [
					'timestamp'   => $record['timestamp'],
					'command'     => $record['command_name'],
					'origin'      => $record['command_origin'],
					'flags'       => implode( ',', $record['flags'] ),
					'duration_ms' => (string) $record['duration_ms'],
					'memory_mb'   => sprintf( '%.1f', $record['peak_memory_mb'] ),
					'outcome'     => $record['outcome'],
					'delivery'    => $record['delivery_status'],
				];
			},
			$records
		);

		Utils\format_items( 'table', $rows, $fields );
	}

	/**
	 * Enable anonymous telemetry collection locally.
	 *
	 * ## OPTIONS
	 *
	 * [--local-only]
	 * : Enable local stats and audit logging only, without sending events remotely. Use `--no-local-only` to switch back to remote delivery.
	 *
	 * [--endpoint=<url>]
	 * : Save an OTLP/HTTP collector endpoint URL in local preferences (`~/.wp-cli/telemetry/config.json`) and switch out of local-only mode.
	 *
	 * ## EXAMPLES
	 *
	 *     # Enable telemetry while preserving any existing local-only preference.
	 *     $ wp telemetry enable
	 *
	 *     # Opt in to local stats and audit logging without remote network delivery.
	 *     $ wp telemetry enable --local-only
	 *
	 *     # Switch back from local-only mode to the configured remote collector.
	 *     $ wp telemetry enable --no-local-only
	 *
	 *     # Opt in and save a personal OTLP collector endpoint.
	 *     $ wp telemetry enable --endpoint=https://otlp.example.com
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function enable( array $args, array $assoc_args ): void {
		$telemetry  = Telemetry::instance();
		$storage    = $telemetry->create_storage();
		$local_only = Utils\get_flag_value( $assoc_args, 'local-only', null );
		$endpoint   = Utils\get_flag_value( $assoc_args, 'endpoint', null );

		if ( true === $local_only && null !== $endpoint ) {
			WP_CLI::error( 'Cannot combine `--local-only` with `--endpoint`.' );
		}

		// Refuse to save opt-in for `--local-only` when the environment explicitly forces a remote/file transport.
		if ( true === $local_only ) {
			$env_transport = getenv( 'WP_CLI_TELEMETRY_TRANSPORT' );
			if ( false !== $env_transport && '' !== trim( $env_transport ) && Config::TRANSPORT_NULL !== strtolower( trim( $env_transport ) ) ) {
				WP_CLI::error(
					sprintf(
						'Cannot enable `--local-only` while `WP_CLI_TELEMETRY_TRANSPORT` is set to "%s". Unset `WP_CLI_TELEMETRY_TRANSPORT` or set it to `null` first.',
						trim( $env_transport )
					)
				);
			}
		}

		$updates    = [ 'enabled' => true ];
		$unset_keys = [];

		if ( true === $local_only ) {
			$updates['local_only'] = true;
		} elseif ( false === $local_only || null !== $endpoint ) {
			$unset_keys[] = 'local_only';
		}

		$requested_endpoint = null;
		if ( null !== $endpoint ) {
			$trimmed = is_string( $endpoint ) ? trim( $endpoint ) : '';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Command runs @when before_wp_load before WordPress is loaded.
			$scheme = strtolower( (string) parse_url( $trimmed, PHP_URL_SCHEME ) );
			if ( '' === $trimmed || ! in_array( $scheme, [ 'http', 'https' ], true ) || false === filter_var( $trimmed, FILTER_VALIDATE_URL ) ) {
				WP_CLI::error( 'Invalid `--endpoint` URL. Expected an `http://` or `https://` URL.' );
			}

			$current_config = $telemetry->resolve_config();
			if ( \WP_CLI\Telemetry\Transport\OtlpTransport::is_insecure_credentialed_request( $trimmed, $current_config->otlp_headers ) ) {
				WP_CLI::error( 'Refusing to save an unencrypted `http://` endpoint while OTLP credentials or custom headers are configured. Use `https://` or a credential-free local collector.' );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Command runs @when before_wp_load before WordPress is loaded.
			if ( '' !== (string) parse_url( $trimmed, PHP_URL_USER ) || '' !== (string) parse_url( $trimmed, PHP_URL_PASS ) ) {
				WP_CLI::error( 'Refusing to save an `--endpoint` URL with embedded credentials. Pass credentials via `OTEL_EXPORTER_OTLP_HEADERS` instead.' );
			}

			$requested_endpoint  = $trimmed;
			$updates['endpoint'] = $trimmed;
		}

		if ( ! $storage->update_config( $updates, $unset_keys ) ) {
			WP_CLI::error( 'Failed to write telemetry configuration file.' );
		}

		if ( true === $local_only ) {
			$storage->clear_worker_config();
		}

		$config = $telemetry->resolve_config();
		if ( ! $config->enabled && null !== $config->disabled_reason ) {
			WP_CLI::warning( 'Telemetry enabled locally, but still overridden: ' . $config->disabled_reason );
			return;
		}

		if ( null !== $requested_endpoint && $config->endpoint !== $requested_endpoint ) {
			WP_CLI::warning(
				sprintf(
					'Saved local endpoint "%s", but higher-precedence configuration currently sets endpoint to "%s".',
					$this->redact_endpoint_credentials( $requested_endpoint ),
					'' !== $config->endpoint ? $this->redact_endpoint_credentials( $config->endpoint ) : '(not set)'
				)
			);
		}

		if ( Config::TRANSPORT_NULL === $config->transport ) {
			if ( ! $config->local_history ) {
				WP_CLI::warning( 'Local history is disabled by configuration, so no local stats or audit log entries will be recorded.' );
			}

			WP_CLI::success( 'Anonymous WP-CLI telemetry is enabled in local-only mode (no remote delivery).' );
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

		$storage->clear_worker_config();

		$clear_queue = (bool) Utils\get_flag_value( $assoc_args, 'clear-queue', false );
		if ( $clear_queue ) {
			$cleared = $storage->clear_queue();
			if ( false === $cleared ) {
				WP_CLI::warning( 'Failed to clear queued telemetry events.' );
			} else {
				WP_CLI::log( sprintf( 'Cleared %d queued event(s).', $cleared ) );
			}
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
	 * : Show the transport-specific wire payload (e.g. OTLP/HTTP JSON) instead of the canonical event schema.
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

		$origin  = 'plugin list' === strtolower( $command ) ? CommandInspector::ORIGIN_BUNDLED : CommandInspector::ORIGIN_CUSTOM;
		$package = CommandInspector::ORIGIN_BUNDLED === $origin ? 'wp-cli/wp-cli' : null;
		if ( class_exists( 'WP_CLI' ) ) {
			$probe   = preg_split( '/\s+/', $command );
			$node    = WP_CLI::get_root_command();
			$matched = null;
			if ( is_array( $probe ) ) {
				while ( [] !== $probe && $node instanceof \WP_CLI\Dispatcher\CompositeCommand && $node->can_have_subcommands() ) {
					$sub = $node->find_subcommand( $probe );
					if ( false === $sub ) {
						break;
					}
					$node    = $sub;
					$matched = $sub;
				}
			}
			if ( null !== $matched ) {
				$inspected = CommandInspector::inspect( $matched );
				$origin    = $inspected['origin'];
				$package   = $inspected['package'];
			}
		}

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
			$config->include_custom_commands,
			null,
			null,
			null,
			null,
			[
				'origin'         => $origin,
				'package'        => $package,
				'peak_memory_mb' => 24.0,
			]
		);

		if ( $wire ) {
			$transport = $telemetry->create_dispatcher( $config )->resolve_transport( $config );
			$payload   = null !== $transport ? $transport->format_payload( [ $event ] ) : [];
		} else {
			$payload = $event->to_array();
		}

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

		if ( ! $config->enabled ) {
			WP_CLI::error(
				sprintf( 'Telemetry is disabled (%s).', $config->disabled_reason ?? 'opted out' )
			);
		}

		if ( Config::TRANSPORT_NULL === $config->transport ) {
			WP_CLI::error( 'Telemetry transport is set to "null" (local-only); queued events cannot be flushed remotely.' );
		}

		if ( ! $config->is_transport_configured() ) {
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
	 * [--verbose]
	 * : Print the raw backend response body if present.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp telemetry test
	 *     $ wp telemetry test --verbose
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function test( array $args, array $assoc_args ): void {
		$telemetry = Telemetry::instance();
		$config    = $telemetry->resolve_config();
		$verbose   = (bool) Utils\get_flag_value( $assoc_args, 'verbose', false );

		if ( ! $config->enabled ) {
			WP_CLI::error(
				sprintf( 'Telemetry is disabled (%s).', $config->disabled_reason ?? 'opted out' )
			);
		}

		if ( ! $config->is_transport_configured() && null === $telemetry->get_custom_transport() ) {
			WP_CLI::error(
				sprintf( 'Telemetry transport "%s" is not configured. Check `wp telemetry status`.', $config->transport )
			);
		}

		$transport = $telemetry->create_dispatcher( $config )->resolve_transport( $config );
		if ( null === $transport ) {
			WP_CLI::success( 'Telemetry transport is set to "null" (local-only); no remote test event sent.' );
			return;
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
			$config->include_custom_commands,
			null,
			null,
			null,
			null,
			[
				'origin'  => CommandInspector::ORIGIN_BUNDLED,
				'package' => 'wp-cli/wp-cli',
			]
		);

		$result = $transport->send( [ $event ] );

		if ( $verbose && '' !== $result->response_body ) {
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
	 * Clear unsent queued events and/or local telemetry history.
	 *
	 * ## OPTIONS
	 *
	 * [--history]
	 * : Clear local telemetry history (used by `wp telemetry stats` and `wp telemetry log`) instead of the send queue.
	 *
	 * [--all]
	 * : Clear both the pending send queue and local telemetry history.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp telemetry clear
	 *     $ wp telemetry clear --history
	 *     $ wp telemetry clear --all
	 *
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function clear( array $args, array $assoc_args ): void {
		$telemetry     = Telemetry::instance();
		$config        = $telemetry->resolve_config();
		$clear_history = (bool) Utils\get_flag_value( $assoc_args, 'history', false );
		$clear_all     = (bool) Utils\get_flag_value( $assoc_args, 'all', false );

		$clear_history_fn = static function () use ( $telemetry, $config ) {
			$store = $telemetry->create_history_store( $config );
			$count = $store->count();
			return $store->clear() ? $count : false;
		};

		if ( $clear_all ) {
			$queued  = $telemetry->create_storage( $config )->clear_queue();
			$history = $clear_history_fn();
			if ( false === $queued && false === $history ) {
				WP_CLI::error( 'Failed to clear queued telemetry events and local telemetry history.' );
			}
			if ( false === $queued ) {
				WP_CLI::error( sprintf( 'Cleared %d local history event(s), but failed to clear queued telemetry events.', (int) $history ) );
			}
			if ( false === $history ) {
				WP_CLI::error( sprintf( 'Cleared %d queued event(s), but failed to clear local telemetry history.', $queued ) );
			}
			WP_CLI::success( sprintf( 'Cleared %d queued event(s) and %d local history event(s).', $queued, $history ) );
			return;
		}

		if ( $clear_history ) {
			$history = $clear_history_fn();
			if ( false === $history ) {
				WP_CLI::error( 'Failed to clear local telemetry history.' );
			}
			WP_CLI::success( sprintf( 'Cleared %d local history event(s).', $history ) );
			return;
		}

		$cleared = $telemetry->create_storage( $config )->clear_queue();
		if ( false === $cleared ) {
			WP_CLI::error( 'Failed to clear queued telemetry events.' );
		}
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

		if ( Config::TRANSPORT_NULL === $config->transport ) {
			return $config->local_history
				? 'Local-only (transport set to "null"; recording local history only)'
				: 'Local-only (transport set to "null")';
		}

		if ( null === Telemetry::instance()->get_custom_transport() && ! $config->will_deliver_events() ) {
			if ( $config->local_history ) {
				return 'Local-only (no OTLP endpoint configured; recording local history only)';
			}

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

	/**
	 * Format custom OpenTelemetry resource attributes for terminal display.
	 *
	 * @param array<string, string> $attributes Sanitized resource attributes.
	 * @return string
	 */
	private function format_resource_attributes( array $attributes ): string {
		if ( [] === $attributes ) {
			return '(none)';
		}

		$parts = [];
		foreach ( $attributes as $name => $value ) {
			$parts[] = $name . '=' . $value;
		}

		return implode( ', ', $parts );
	}

	/**
	 * Redact embedded userinfo credentials from an endpoint URL before terminal display.
	 *
	 * @param string $endpoint Endpoint URL or file path.
	 * @return string
	 */
	private function redact_endpoint_credentials( string $endpoint ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Command runs @when before_wp_load before WordPress is loaded.
		$parts = parse_url( $endpoint );
		if ( ! is_array( $parts ) || ( ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) ) ) {
			return $endpoint;
		}

		$sanitized = '';
		if ( isset( $parts['scheme'] ) ) {
			$sanitized .= $parts['scheme'] . '://';
		}

		$sanitized .= '***@';

		if ( isset( $parts['host'] ) ) {
			$sanitized .= $parts['host'];
		}

		if ( isset( $parts['port'] ) ) {
			$sanitized .= ':' . $parts['port'];
		}

		if ( isset( $parts['path'] ) ) {
			$sanitized .= $parts['path'];
		}

		if ( isset( $parts['query'] ) ) {
			$sanitized .= '?' . $parts['query'];
		}

		if ( isset( $parts['fragment'] ) ) {
			$sanitized .= '#' . $parts['fragment'];
		}

		return $sanitized;
	}

	/**
	 * Convert a key-value map into WP-CLI `format_items()` table rows.
	 *
	 * @param array<string, string> $map     Associative key-value pairs.
	 * @param string                $key_col Key column name.
	 * @param string                $val_col Value column name.
	 * @return array<int, array<string, string>>
	 */
	private function kv_rows( array $map, string $key_col, string $val_col ): array {
		$rows = [];
		foreach ( $map as $k => $v ) {
			$rows[] = [
				$key_col => $k,
				$val_col => $v,
			];
		}

		return $rows;
	}
}
