<?php
/**
 * Shared statistical aggregator for local telemetry history records.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\History;

use WP_CLI\Telemetry\CoreCommands;
use WP_CLI\Telemetry\Dispatcher;

/**
 * Computes summary metrics, percentiles, and top command/flag rankings from HistoryRecord lists.
 *
 * @phpstan-import-type HistoryRecord from HistoryStoreInterface
 * @phpstan-import-type StatsSummary from HistoryStoreInterface
 */
final class StatsAggregator {

	/**
	 * Aggregate a set of history records into a StatsSummary structure.
	 *
	 * @param string                    $driver  Active driver identifier ("sqlite" or "jsonl").
	 * @param array<int, HistoryRecord> $records Filtered history records.
	 * @param int                       $days    Lookback window in days.
	 * @param int                       $top     Maximum rows for top commands/flags.
	 * @return StatsSummary
	 */
	public static function aggregate( string $driver, array $records, int $days, int $top ): array {
		$total = count( $records );
		$top   = max( 1, $top );

		$origins = [
			CoreCommands::ORIGIN_BUNDLED          => 0,
			CoreCommands::ORIGIN_OFFICIAL_PACKAGE => 0,
			CoreCommands::ORIGIN_CUSTOM           => 0,
		];

		$delivery = [
			Dispatcher::STATUS_SENT       => 0,
			Dispatcher::STATUS_QUEUED     => 0,
			Dispatcher::STATUS_FILE       => 0,
			Dispatcher::STATUS_LOCAL_ONLY => 0,
			Dispatcher::STATUS_FAILED     => 0,
		];

		if ( 0 === $total ) {
			return [
				'driver'             => $driver,
				'days'               => $days,
				'total_runs'         => 0,
				'delivery'           => $delivery,
				'success_runs'       => 0,
				'error_runs'         => 0,
				'success_rate'       => 0.0,
				'avg_duration_ms'    => 0.0,
				'p50_duration_ms'    => 0,
				'p95_duration_ms'    => 0,
				'avg_peak_memory_mb' => 0.0,
				'origins'            => $origins,
				'top_commands'       => [],
				'top_flags'          => [],
				'php_versions'       => [],
				'wp_versions'        => [],
			];
		}

		$success_runs  = 0;
		$error_runs    = 0;
		$durations     = [];
		$total_memory  = 0.0;
		$command_stats = [];
		$flag_counts   = [];
		$php_versions  = [];
		$wp_versions   = [];

		foreach ( $records as $record ) {
			$status              = $record['delivery_status'];
			$delivery[ $status ] = ( $delivery[ $status ] ?? 0 ) + 1;

			if ( 'success' === $record['outcome'] ) {
				++$success_runs;
			} else {
				++$error_runs;
			}

			$durations[]   = $record['duration_ms'];
			$total_memory += $record['peak_memory_mb'];

			$origin             = $record['command_origin'];
			$origins[ $origin ] = ( $origins[ $origin ] ?? 0 ) + 1;

			$cmd_name = $record['command_name'];
			if ( ! isset( $command_stats[ $cmd_name ] ) ) {
				$command_stats[ $cmd_name ] = [
					'command'        => $cmd_name,
					'origin'         => $origin,
					'runs'           => 0,
					'errors'         => 0,
					'total_duration' => 0,
				];
			}
			++$command_stats[ $cmd_name ]['runs'];
			if ( 'error' === $record['outcome'] ) {
				++$command_stats[ $cmd_name ]['errors'];
			}
			$command_stats[ $cmd_name ]['total_duration'] += $record['duration_ms'];

			foreach ( $record['flags'] as $flag ) {
				$flag_counts[ $flag ] = ( $flag_counts[ $flag ] ?? 0 ) + 1;
			}

			$php_ver                  = $record['php_minor_version'];
			$php_versions[ $php_ver ] = ( $php_versions[ $php_ver ] ?? 0 ) + 1;

			if ( null !== $record['wp_version'] && '' !== $record['wp_version'] ) {
				$wp_ver                 = $record['wp_version'];
				$wp_versions[ $wp_ver ] = ( $wp_versions[ $wp_ver ] ?? 0 ) + 1;
			}
		}

		sort( $durations );
		$avg_duration = round( array_sum( $durations ) / $total, 1 );
		$p50_duration = self::percentile( $durations, 0.50 );
		$p95_duration = self::percentile( $durations, 0.95 );
		$avg_memory   = round( $total_memory / $total, 1 );
		$success_rate = round( ( $success_runs / $total ) * 100, 1 );

		uasort(
			$command_stats,
			static function ( array $a, array $b ): int {
				if ( $b['runs'] !== $a['runs'] ) {
					return $b['runs'] <=> $a['runs'];
				}

				return strcmp( $a['command'], $b['command'] );
			}
		);

		$top_commands = [];
		foreach ( array_slice( array_values( $command_stats ), 0, $top ) as $stat ) {
			$top_commands[] = [
				'command'         => $stat['command'],
				'origin'          => $stat['origin'],
				'runs'            => $stat['runs'],
				'share_pct'       => round( ( $stat['runs'] / $total ) * 100, 1 ),
				'avg_duration_ms' => round( $stat['total_duration'] / $stat['runs'], 1 ),
				'error_rate'      => round( ( $stat['errors'] / $stat['runs'] ) * 100, 1 ),
			];
		}

		arsort( $flag_counts );
		$top_flags = [];
		foreach ( array_slice( $flag_counts, 0, $top, true ) as $flag => $uses ) {
			$top_flags[] = [
				'flag' => $flag,
				'uses' => $uses,
			];
		}

		arsort( $php_versions );
		arsort( $wp_versions );

		return [
			'driver'             => $driver,
			'days'               => $days,
			'total_runs'         => $total,
			'delivery'           => $delivery,
			'success_runs'       => $success_runs,
			'error_runs'         => $error_runs,
			'success_rate'       => $success_rate,
			'avg_duration_ms'    => $avg_duration,
			'p50_duration_ms'    => $p50_duration,
			'p95_duration_ms'    => $p95_duration,
			'avg_peak_memory_mb' => $avg_memory,
			'origins'            => $origins,
			'top_commands'       => $top_commands,
			'top_flags'          => $top_flags,
			'php_versions'       => $php_versions,
			'wp_versions'        => $wp_versions,
		];
	}

	/**
	 * Compute the nearest-rank percentile from a sorted non-empty integer list.
	 *
	 * @param array<int, int> $sorted_values Ascending sorted values.
	 * @param float           $quantile      Quantile between 0.0 and 1.0.
	 * @return int
	 */
	private static function percentile( array $sorted_values, float $quantile ): int {
		$count = count( $sorted_values );
		if ( 0 === $count ) {
			return 0;
		}

		$index = (int) ceil( $quantile * $count ) - 1;
		$index = max( 0, min( $count - 1, $index ) );

		return $sorted_values[ $index ];
	}
}
