<?php
/**
 * Local telemetry history storage contract.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\History;

use WP_CLI\Telemetry\Dispatcher;
use WP_CLI\Telemetry\Event;

/**
 * Persists anonymized telemetry events locally for personal stats (`wp telemetry stats`)
 * and transparency audit logs (`wp telemetry log`).
 *
 * @phpstan-type HistoryRecord array{
 *     event_id: string,
 *     timestamp: string,
 *     recorded_at: int,
 *     command_name: string,
 *     command_root: string,
 *     command_origin: string,
 *     command_package: string|null,
 *     flags: array<int, string>,
 *     duration_ms: int,
 *     peak_memory_mb: float,
 *     outcome: string,
 *     failure_category: string,
 *     php_minor_version: string,
 *     wp_version: string|null,
 *     delivery_status: string,
 *     event: array<string, mixed>,
 * }
 * @phpstan-type StatsSummary array{
 *     driver: string,
 *     days: int,
 *     total_runs: int,
 *     delivery: array<string, int>,
 *     success_runs: int,
 *     error_runs: int,
 *     success_rate: float,
 *     avg_duration_ms: float,
 *     p50_duration_ms: int,
 *     p95_duration_ms: int,
 *     avg_peak_memory_mb: float,
 *     origins: array<string, int>,
 *     top_commands: array<int, array{command: string, origin: string, runs: int, share_pct: float, avg_duration_ms: float, error_rate: float}>,
 *     top_flags: array<int, array{flag: string, uses: int}>,
 *     php_versions: array<string, int>,
 *     wp_versions: array<string, int>,
 * }
 */
interface HistoryStoreInterface {

	/**
	 * Return the active storage driver identifier ("sqlite" or "jsonl").
	 *
	 * @return string
	 */
	public function get_driver(): string;

	/**
	 * Record a single anonymized event in local history.
	 *
	 * @param Event  $event           Anonymized telemetry event.
	 * @param string $delivery_status Per-event delivery status (`Dispatcher::STATUS_*`).
	 * @return bool
	 */
	public function record( Event $event, string $delivery_status = Dispatcher::STATUS_LOCAL_ONLY ): bool;

	/**
	 * Fetch recent history records in reverse chronological order.
	 *
	 * @param int         $limit          Maximum records to return.
	 * @param string|null $command_filter Optional command prefix filter (e.g. "plugin").
	 * @return array<int, HistoryRecord>
	 */
	public function recent( int $limit = 20, ?string $command_filter = null ): array;

	/**
	 * Compute aggregate local usage statistics over the given lookback window.
	 *
	 * @param int $days Number of days to include (0 = all retained history).
	 * @param int $top  Maximum top commands and flags to include.
	 * @return StatsSummary
	 */
	public function summarize( int $days = 30, int $top = 10 ): array;

	/**
	 * Return the total number of retained local history events.
	 *
	 * @return int
	 */
	public function count(): int;

	/**
	 * Delete all local history events and return how many were removed, or false on failure.
	 *
	 * @return int|false
	 */
	public function clear(): int|false;
}
