<?php
/**
 * Main telemetry lifecycle orchestrator for WP-CLI.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

use WP_CLI;
use WP_CLI\Dispatcher\CompositeCommand;
use WP_CLI\Dispatcher\Subcommand;
use WP_CLI\SynopsisParser;
use WP_CLI\Telemetry\History\HistoryStoreFactory;
use WP_CLI\Telemetry\History\HistoryStoreInterface;
use WP_CLI\Telemetry\Transport\TransportInterface;
use WP_CLI\Utils;

/**
 * Hooks into WP-CLI's command lifecycle to collect and dispatch anonymized usage telemetry
 * and maintain optional local usage history.
 */
final class Telemetry {

	public const VERSION = '0.1.0';

	/**
	 * Singleton instance used during a WP-CLI run.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Optional custom transport registered programmatically.
	 *
	 * @var TransportInterface|null
	 */
	private $custom_transport = null;

	/**
	 * Whether WP-CLI hooks have been registered.
	 *
	 * @var bool
	 */
	private $bootstrapped = false;

	/**
	 * Whether a primary command invocation is currently being recorded.
	 *
	 * @var bool
	 */
	private $recording = false;

	/**
	 * Whether WordPress completed loading during this process.
	 *
	 * @var bool
	 */
	private $wp_loaded = false;

	/**
	 * Whether the invoked command reached its `after_invoke` hook cleanly.
	 *
	 * @var bool
	 */
	private $completed_cleanly = false;

	/**
	 * Whether the command existed in WP-CLI's command tree.
	 *
	 * @var bool
	 */
	private $command_found = true;

	/**
	 * Whether the invoked command entered its `before_invoke` hook.
	 *
	 * @var bool
	 */
	private $command_invoked = false;

	/**
	 * High-resolution start timestamp in nanoseconds (`hrtime(true)` on PHP 7.3+ or `microtime(true)` fallback).
	 *
	 * @var float
	 */
	private $started_at_ns = 0.0;

	/**
	 * Pending event type (`command_executed` or `remote_command_executed`).
	 *
	 * @var string
	 */
	private $event_name = Event::NAME_COMMAND_EXECUTED;

	/**
	 * Resolved canonical command path for the active invocation.
	 *
	 * @var string
	 */
	private $command_path = '';

	/**
	 * Classified command origin (`bundled`, `official_package`, or `custom`).
	 *
	 * @var string
	 */
	private $command_origin = CoreCommands::ORIGIN_CUSTOM;

	/**
	 * Official `wp-cli/*` package name providing the command, if applicable.
	 *
	 * @var string|null
	 */
	private $command_package = null;

	/**
	 * Count of positional arguments passed to the resolved command.
	 *
	 * @var int
	 */
	private $positional_arg_count = 0;

	/**
	 * Raw associative arguments passed to the command (sanitized before emission).
	 *
	 * @var array<string, mixed>
	 */
	private $assoc_args = [];

	/**
	 * Allowed flag names extracted from command synopsis, or null when generic.
	 *
	 * @var array<int, string>|null
	 */
	private $allowed_synopsis_keys = null;

	/**
	 * Whether the invoked command carries a `@deprecated` doc tag.
	 *
	 * @var bool
	 */
	private $is_deprecated = false;

	/**
	 * Deprecated associative flags used during this invocation.
	 *
	 * @var array<int, string>
	 */
	private $deprecated_flags = [];

	/**
	 * Whether the user invoked the command via a command alias.
	 *
	 * @var bool
	 */
	private $used_alias = false;

	/**
	 * Whether WP-CLI autocorrected a misspelled command name.
	 *
	 * @var bool
	 */
	private $autocorrect_used = false;

	/**
	 * Whether stdin had piped data.
	 *
	 * @var bool
	 */
	private $has_stdin = false;

	/**
	 * Sanitized core/official command topic when running `wp help <topic>`.
	 *
	 * @var string|null
	 */
	private $help_topic = null;

	/**
	 * Initial command tokens captured prior to autocorrect.
	 *
	 * @var array<int, string>
	 */
	private $initial_args = [];

	/**
	 * Sanitized remote execution scheme (`ssh`, `docker`, etc.), if applicable.
	 *
	 * @var string|null
	 */
	private $remote_scheme = null;

	/**
	 * Event collector instance.
	 *
	 * @var EventCollector
	 */
	private $collector;

	/**
	 * Constructor.
	 *
	 * @param EventCollector|null $collector Optional collector override.
	 */
	public function __construct( ?EventCollector $collector = null ) {
		$this->collector = $collector ?? new EventCollector();
	}

	/**
	 * Return the shared Telemetry instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register a custom TransportInterface programmatically (e.g. from a custom mu-plugin or config).
	 *
	 * @param TransportInterface|null $transport Custom transport, or null to reset.
	 * @return void
	 */
	public function set_custom_transport( ?TransportInterface $transport ): void {
		$this->custom_transport = $transport;
	}

	/**
	 * Return any programmatically registered custom transport.
	 *
	 * @return TransportInterface|null
	 */
	public function get_custom_transport(): ?TransportInterface {
		return $this->custom_transport;
	}

	/**
	 * Return the EventCollector instance.
	 *
	 * @return EventCollector
	 */
	public function get_collector(): EventCollector {
		return $this->collector;
	}

	/**
	 * Register WP-CLI lifecycle hooks and shutdown handler.
	 *
	 * @return void
	 */
	public function bootstrap(): void {
		if ( $this->bootstrapped || ! class_exists( 'WP_CLI' ) ) {
			return;
		}

		$this->bootstrapped = true;

		WP_CLI::add_hook(
			'after_wp_load',
			function (): void {
				$this->wp_loaded = true;
			}
		);

		WP_CLI::add_hook(
			'find_command_to_run_pre',
			function ( array $args = [] ): void {
				if ( [] === $this->initial_args ) {
					$runner_args = WP_CLI::get_runner()->arguments;
					if ( is_array( $runner_args ) && [] !== $runner_args ) {
						/** @var array<int, string> $runner_args */
						$this->initial_args = array_values( $runner_args );
					} elseif ( [] !== $args ) {
						/** @var array<int, string> $args */
						$this->initial_args = array_values( $args );
					}
				}
			}
		);

		WP_CLI::add_hook(
			'before_ssh',
			function (): void {
				$this->on_before_ssh();
			}
		);

		WP_CLI::add_hook(
			'before_run_command',
			function ( array $args, array $assoc_args = [] ): void {
				/** @var array<int, string> $args */
				/** @var array<string, mixed> $assoc_args */
				$this->on_before_run_command( $args, $assoc_args );
			}
		);

		register_shutdown_function(
			function (): void {
				$this->on_shutdown();
			}
		);
	}

	/**
	 * Resolve the effective Config from environment variables, wp-cli.yml, and local config.json.
	 *
	 * @return Config
	 */
	public function resolve_config(): Config {
		$yaml_config = $this->read_yaml_config();

		$bootstrap_config = Config::from_sources( $yaml_config );
		$storage          = new Storage( $bootstrap_config->storage_dir, $bootstrap_config->max_queue_size );
		$local_config     = $storage->read_config();

		return Config::from_sources( $yaml_config, $local_config );
	}

	/**
	 * Create a Storage instance for the given (or resolved) configuration.
	 *
	 * @param Config|null $config Optional resolved config.
	 * @return Storage
	 */
	public function create_storage( ?Config $config = null ): Storage {
		$resolved = $config ?? $this->resolve_config();

		return new Storage( $resolved->storage_dir, $resolved->max_queue_size );
	}

	/**
	 * Create a HistoryStoreInterface instance for local stats and audit logging.
	 *
	 * @param Config|null $config Optional resolved config.
	 * @return HistoryStoreInterface
	 */
	public function create_history_store( ?Config $config = null ): HistoryStoreInterface {
		$resolved = $config ?? $this->resolve_config();

		return HistoryStoreFactory::create( $resolved );
	}

	/**
	 * Create a Dispatcher instance for the given (or resolved) configuration.
	 *
	 * @param Config|null $config Optional resolved config.
	 * @return Dispatcher
	 */
	public function create_dispatcher( ?Config $config = null ): Dispatcher {
		$resolved = $config ?? $this->resolve_config();

		return new Dispatcher(
			$this->create_storage( $resolved ),
			$this->custom_transport
		);
	}

	/**
	 * Handle WP-CLI `before_run_command` hook.
	 *
	 * @param array<int, string>   $args       Positional arguments including command tokens.
	 * @param array<string, mixed> $assoc_args Associative arguments.
	 * @return void
	 */
	public function on_before_run_command( array $args, array $assoc_args = [] ): void {
		if ( $this->recording ) {
			return;
		}

		if ( isset( $assoc_args['completions'] ) ) {
			return;
		}

		try {
			$resolved = $this->resolve_command_without_side_effects( $args );

			if ( CoreCommands::is_excluded_command( $resolved['command_path'] ) ) {
				return;
			}

			$this->recording             = true;
			$this->started_at_ns         = $this->now_ns();
			$this->event_name            = Event::NAME_COMMAND_EXECUTED;
			$this->command_path          = $resolved['command_path'];
			$this->command_origin        = $resolved['origin'];
			$this->command_package       = $resolved['package'];
			$this->positional_arg_count  = $resolved['positional_arg_count'];
			$this->assoc_args            = $assoc_args;
			$this->allowed_synopsis_keys = $resolved['allowed_synopsis_keys'];
			$this->is_deprecated         = $resolved['is_deprecated'];
			$this->deprecated_flags      = CommandInspector::detect_deprecated_flags( $resolved['subcommand'], $assoc_args );
			$this->used_alias            = $resolved['used_alias'];
			$this->autocorrect_used      = $this->detect_autocorrect_used( $args, $resolved['used_alias'] );
			$this->has_stdin             = function_exists( 'WP_CLI\Utils\has_stdin' ) && (bool) Utils\has_stdin();
			$this->help_topic            = $resolved['help_topic'];
			$this->command_found         = $resolved['found'];
			$this->remote_scheme         = null;
			$this->command_invoked       = false;
			$this->completed_cleanly     = false;

			if ( '' !== $this->command_path && class_exists( 'WP_CLI' ) ) {
				WP_CLI::add_hook(
					'before_invoke:' . $this->command_path,
					function (): void {
						$this->command_invoked = true;
					}
				);

				WP_CLI::add_hook(
					'after_invoke:' . $this->command_path,
					function (): void {
						$this->completed_cleanly = true;
					}
				);
			}
		} catch ( \Throwable $e ) {
			$this->recording = false;
		}
	}

	/**
	 * Handle WP-CLI `before_ssh` hook for remote/container command invocations.
	 *
	 * @return void
	 */
	public function on_before_ssh(): void {
		if ( $this->recording ) {
			return;
		}

		try {
			$runner = WP_CLI::get_runner();
			$config = is_array( $runner->config ) ? $runner->config : [];
			$ssh    = isset( $config['ssh'] ) && is_string( $config['ssh'] ) ? $config['ssh'] : null;

			$raw_args = is_array( $runner->arguments ) ? array_values( $runner->arguments ) : [];
			/** @var array<int, string> $raw_args */
			$resolved = $this->resolve_command_without_side_effects( $raw_args );

			if ( CoreCommands::is_excluded_command( $resolved['command_path'] ) ) {
				return;
			}

			$assoc_args = is_array( $runner->assoc_args ) ? $runner->assoc_args : [];
			/** @var array<string, mixed> $assoc_args */

			$this->recording             = true;
			$this->started_at_ns         = $this->now_ns();
			$this->event_name            = Event::NAME_REMOTE_COMMAND_EXECUTED;
			$this->command_path          = $resolved['command_path'];
			$this->command_origin        = $resolved['found']
				? $resolved['origin']
				: CoreCommands::fallback_origin( $resolved['command_path'] );
			$this->command_package       = $resolved['package'];
			$this->positional_arg_count  = $resolved['positional_arg_count'];
			$this->assoc_args            = $assoc_args;
			$this->allowed_synopsis_keys = $resolved['allowed_synopsis_keys'];
			$this->is_deprecated         = $resolved['is_deprecated'];
			$this->deprecated_flags      = [];
			$this->used_alias            = $resolved['used_alias'];
			$this->autocorrect_used      = false;
			$this->has_stdin             = function_exists( 'WP_CLI\Utils\has_stdin' ) && (bool) Utils\has_stdin();
			$this->help_topic            = $resolved['help_topic'];
			$this->command_found         = true;
			$this->remote_scheme         = PrivacySanitizer::sanitize_remote_scheme( $ssh );
			$this->command_invoked       = true;
			$this->completed_cleanly     = true;
		} catch ( \Throwable $e ) {
			$this->recording = false;
		}
	}

	/**
	 * Finalize, record locally (when enabled), and dispatch the telemetry event on PHP shutdown.
	 *
	 * @return void
	 */
	public function on_shutdown(): void {
		if ( ! $this->recording ) {
			return;
		}

		$this->recording = false;

		try {
			$config = $this->resolve_config();
			if ( ! $config->enabled ) {
				return;
			}

			$will_deliver = null !== $this->custom_transport || $config->will_deliver_events();
			if ( ! $will_deliver && ! $config->local_history ) {
				return;
			}

			$elapsed_ns  = max( 0.0, $this->now_ns() - $this->started_at_ns );
			$duration_ms = (int) round( $elapsed_ns / 1000000.0 );

			if ( ! $this->autocorrect_used && class_exists( 'WP_CLI' ) ) {
				$final_runner_args = WP_CLI::get_runner()->arguments;
				if ( is_array( $final_runner_args ) && [] !== $final_runner_args ) {
					/** @var array<int, string> $final_runner_args */
					$this->autocorrect_used = $this->detect_autocorrect_used( array_values( $final_runner_args ), $this->used_alias );
				}
			}

			$outcome          = $this->determine_outcome();
			$failure_category = $this->determine_failure_category( $outcome );

			$storage   = $this->create_storage( $config );
			$client_id = $storage->get_or_create_client_id();

			$wp_snapshot = $this->wp_loaded ? null : [ 'loaded' => false ];

			$event = $this->collector->collect(
				$client_id,
				$this->event_name,
				$this->command_path,
				$this->positional_arg_count,
				$this->assoc_args,
				$this->allowed_synopsis_keys,
				$duration_ms,
				$outcome,
				$config->include_custom_commands,
				$this->remote_scheme,
				null,
				$wp_snapshot,
				null,
				[
					'origin'           => $this->command_origin,
					'package'          => $this->command_package,
					'peak_memory_mb'   => round( memory_get_peak_usage( true ) / 1048576, 1 ),
					'failure_category' => $failure_category,
					'is_deprecated'    => $this->is_deprecated,
					'deprecated_flags' => $this->deprecated_flags,
					'used_alias'       => $this->used_alias,
					'autocorrect_used' => $this->autocorrect_used,
					'has_stdin'        => $this->has_stdin,
					'help_topic'       => $this->help_topic,
				]
			);

			$delivery_status = Dispatcher::STATUS_LOCAL_ONLY;
			if ( $will_deliver ) {
				try {
					$delivery_status = $this->create_dispatcher( $config )->dispatch( $event, $config );
				} catch ( \Throwable $e ) {
					$delivery_status = Dispatcher::STATUS_FAILED;
					if ( class_exists( 'WP_CLI' ) ) {
						WP_CLI::debug( 'Telemetry delivery error: ' . $e->getMessage(), 'telemetry' );
					}
				}
			}

			if ( $config->local_history ) {
				$this->create_history_store( $config )->record( $event, $delivery_status );
			}
		} catch ( \Throwable $e ) {
			if ( class_exists( 'WP_CLI' ) ) {
				WP_CLI::debug( 'Telemetry shutdown error: ' . $e->getMessage(), 'telemetry' );
			}
		}
	}

	/**
	 * Extract declared associative/flag parameter names from a WP-CLI command synopsis.
	 *
	 * @param string $synopsis Command synopsis string.
	 * @return array<int, string>|null
	 */
	public static function extract_synopsis_flags( string $synopsis ): ?array {
		if ( '' === trim( $synopsis ) || ! class_exists( SynopsisParser::class ) ) {
			return null;
		}

		$params  = SynopsisParser::parse( $synopsis );
		$allowed = [];

		foreach ( $params as $param ) {
			$type = isset( $param['type'] ) && is_string( $param['type'] ) ? $param['type'] : '';

			if ( 'generic' === $type ) {
				return null;
			}

			if ( ( 'assoc' === $type || 'flag' === $type ) && isset( $param['name'] ) && is_string( $param['name'] ) ) {
				$allowed[] = $param['name'];
			}
		}

		return array_values( array_unique( $allowed ) );
	}

	/**
	 * Resolve command path, origin, package, positional arg count, alias usage,
	 * synopsis flags, and help topic by walking WP-CLI's command tree without side effects.
	 *
	 * @param array<int, string> $args Raw positional arguments including command name.
	 * @return array{
	 *     command_path: string,
	 *     origin: string,
	 *     package: string|null,
	 *     is_deprecated: bool,
	 *     used_alias: bool,
	 *     found: bool,
	 *     subcommand: Subcommand|null,
	 *     positional_arg_count: int,
	 *     allowed_synopsis_keys: array<int, string>|null,
	 *     help_topic: string|null,
	 * }
	 */
	private function resolve_command_without_side_effects( array $args ): array {
		$remaining  = array_values( $args );
		$cmd_path   = [];
		$used_alias = false;
		$found      = false;
		$synopsis   = '';
		$command    = null;
		$subcmd_obj = null;

		if ( class_exists( 'WP_CLI' ) ) {
			$command = WP_CLI::get_root_command();

			while ( [] !== $remaining && $command instanceof CompositeCommand && $command->can_have_subcommands() ) {
				$typed_token = $remaining[0];
				$probe       = $remaining;
				$subcommand  = $command->find_subcommand( $probe );

				if ( false === $subcommand ) {
					$found = false;
					break;
				}

				$canonical = $subcommand->get_name();
				if ( strtolower( $typed_token ) !== strtolower( $canonical ) ) {
					$used_alias = true;
				}

				$remaining  = array_values( $probe );
				$cmd_path[] = $canonical;
				$command    = $subcommand;
				$found      = true;
			}

			if ( $command instanceof Subcommand ) {
				$subcmd_obj = $command;
				$synopsis   = (string) $command->get_synopsis();
			}
		}

		if ( [] === $cmd_path && [] !== $remaining ) {
			$cmd_path[] = array_shift( $remaining );
		}

		$command_path = implode( ' ', $cmd_path );
		$inspected    = $found && $command instanceof CompositeCommand
			? CommandInspector::inspect( $command )
			: [
				'origin'        => CoreCommands::ORIGIN_CUSTOM,
				'package'       => null,
				'is_deprecated' => false,
			];

		// For `wp help <topic>`, safely inspect the target command topic if it is an official command.
		$help_topic = null;
		if ( 'help' === $command_path && [] !== $remaining ) {
			$help_topic = $this->resolve_safe_help_topic( $remaining );
		}

		return [
			'command_path'          => $command_path,
			'origin'                => $inspected['origin'],
			'package'               => $inspected['package'],
			'is_deprecated'         => $inspected['is_deprecated'],
			'used_alias'            => $used_alias,
			'found'                 => $found,
			'subcommand'            => $subcmd_obj,
			'positional_arg_count'  => count( $remaining ),
			'allowed_synopsis_keys' => '' !== $synopsis ? self::extract_synopsis_flags( $synopsis ) : null,
			'help_topic'            => $help_topic,
		];
	}

	/**
	 * Safely resolve a `wp help <cmd>` topic: retains canonical names only for
	 * bundled/official commands and anonymizes third-party command topics to "custom".
	 *
	 * @param array<int, string> $topic_args Tokens following `help`.
	 * @return string|null
	 */
	private function resolve_safe_help_topic( array $topic_args ): ?string {
		if ( ! class_exists( 'WP_CLI' ) ) {
			return null;
		}

		$remaining = array_values( $topic_args );
		$path      = [];
		$command   = WP_CLI::get_root_command();
		$matched   = null;

		while ( [] !== $remaining && $command instanceof CompositeCommand && $command->can_have_subcommands() ) {
			$probe      = $remaining;
			$subcommand = $command->find_subcommand( $probe );
			if ( false === $subcommand ) {
				break;
			}
			$remaining = array_values( $probe );
			$path[]    = $subcommand->get_name();
			$command   = $subcommand;
			$matched   = $subcommand;
		}

		if ( null === $matched || [] === $path ) {
			return null;
		}

		$topic_path = implode( ' ', $path );
		if ( CoreCommands::is_excluded_command( $topic_path ) ) {
			return null;
		}

		$info = CommandInspector::inspect( $matched );
		if ( CoreCommands::is_official_origin( $info['origin'] ) ) {
			return $topic_path;
		}

		return 'custom';
	}

	/**
	 * Detect whether WP-CLI autocorrected the initial command tokens.
	 *
	 * @param array<int, string> $final_args Command arguments at `before_run_command` or shutdown.
	 * @param bool               $used_alias Whether a command alias matched.
	 * @return bool
	 */
	private function detect_autocorrect_used( array $final_args, bool $used_alias ): bool {
		if ( $used_alias || [] === $this->initial_args || [] === $final_args ) {
			return false;
		}

		return $this->initial_args[0] !== $final_args[0]
			|| ( isset( $this->initial_args[1], $final_args[1] ) && $this->initial_args[1] !== $final_args[1] );
	}

	/**
	 * Determine whether the command execution ended in success or error.
	 *
	 * @return string "success" or "error"
	 */
	private function determine_outcome(): string {
		if ( $this->has_fatal_php_error() ) {
			return 'error';
		}

		// Local Help_Command::__invoke() calls `exit;` immediately after printing help (before `after_invoke:help`).
		// When the requested help topic is not found, it returns normally so Runner can call WP_CLI::error().
		// Remote `--ssh` invocations never execute Help_Command locally, so they use `$this->completed_cleanly`.
		if ( Event::NAME_COMMAND_EXECUTED === $this->event_name && 'help' === $this->command_path ) {
			return ( $this->command_invoked && ! $this->completed_cleanly ) ? 'success' : 'error';
		}

		return $this->completed_cleanly ? 'success' : 'error';
	}

	/**
	 * Classify the failure into a safe, non-PII category enum.
	 *
	 * @param string $outcome Resolved execution outcome.
	 * @return string
	 */
	private function determine_failure_category( string $outcome ): string {
		if ( 'success' === $outcome ) {
			return 'none';
		}

		if ( $this->has_fatal_php_error() ) {
			return 'php_fatal';
		}

		if ( ! $this->command_found ) {
			return 'unknown_command';
		}

		if ( Event::NAME_COMMAND_EXECUTED === $this->event_name && 'help' === $this->command_path && $this->completed_cleanly ) {
			return 'unknown_command';
		}

		if ( ! $this->command_invoked ) {
			// Command existed in the tree, but halted before invocation (typically argument validation).
			return 'invalid_args';
		}

		return 'command_error';
	}

	/**
	 * Check whether PHP terminated due to a fatal error.
	 *
	 * @return bool
	 */
	private function has_fatal_php_error(): bool {
		$last_error = error_get_last();

		return null !== $last_error
			&& in_array( $last_error['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ], true );
	}

	/**
	 * Read the `telemetry:` section from WP-CLI's `extra_config` (wp-cli.yml / ~/.wp-cli/config.yml).
	 *
	 * @return array<string, mixed>
	 */
	private function read_yaml_config(): array {
		if ( ! class_exists( 'WP_CLI' ) ) {
			return [];
		}

		try {
			$runner = WP_CLI::get_runner();
			$extra  = $runner->extra_config;
			if ( is_array( $extra ) && isset( $extra['telemetry'] ) && is_array( $extra['telemetry'] ) ) {
				/** @var array<string, mixed> $telemetry_config */
				$telemetry_config = $extra['telemetry'];
				return $telemetry_config;
			}
		} catch ( \Throwable $e ) {
			return [];
		}

		return [];
	}

	/**
	 * Return a high-resolution monotonic timestamp in nanoseconds (`hrtime(true)` on PHP 7.3+,
	 * falling back to `microtime(true)` on PHP 7.2).
	 *
	 * Returned as float to avoid 32-bit integer truncation before subtraction on 32-bit builds.
	 *
	 * @return float
	 */
	private function now_ns(): float {
		if ( function_exists( 'hrtime' ) ) {
			// phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.hrtimeFound -- Guarded by function_exists() for PHP 7.2 compatibility.
			return (float) hrtime( true );
		}

		return microtime( true ) * 1000000000.0;
	}
}
