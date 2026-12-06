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
use WP_CLI\Telemetry\Transport\TransportInterface;

/**
 * Hooks into WP-CLI's command lifecycle to collect and dispatch anonymized usage telemetry.
 */
final class Telemetry {

	public const VERSION = '0.1.0';

	/**
	 * Singleton instance used during a WP-CLI run.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Optional custom transport registered programmatically.
	 *
	 * @var TransportInterface|null
	 */
	private ?TransportInterface $custom_transport = null;

	/**
	 * Whether WP-CLI hooks have been registered.
	 *
	 * @var bool
	 */
	private bool $bootstrapped = false;

	/**
	 * Whether a primary command invocation is currently being recorded.
	 *
	 * @var bool
	 */
	private bool $recording = false;

	/**
	 * Whether WordPress completed loading during this process.
	 *
	 * @var bool
	 */
	private bool $wp_loaded = false;

	/**
	 * Whether the invoked command reached its `after_invoke` hook cleanly.
	 *
	 * @var bool
	 */
	private bool $completed_cleanly = false;

	/**
	 * High-resolution start timestamp in nanoseconds (`hrtime(true)`).
	 *
	 * @var int
	 */
	private int $started_at_ns = 0;

	/**
	 * Pending event type (`command_executed` or `remote_command_executed`).
	 *
	 * @var string
	 */
	private string $event_name = Event::NAME_COMMAND_EXECUTED;

	/**
	 * Resolved canonical command path for the active invocation.
	 *
	 * @var string
	 */
	private string $command_path = '';

	/**
	 * Count of positional arguments passed to the resolved command.
	 *
	 * @var int
	 */
	private int $positional_arg_count = 0;

	/**
	 * Raw associative arguments passed to the command (sanitized before emission).
	 *
	 * @var array<string, mixed>
	 */
	private array $assoc_args = [];

	/**
	 * Allowed flag names extracted from command synopsis, or null when generic.
	 *
	 * @var array<int, string>|null
	 */
	private ?array $allowed_synopsis_keys = null;

	/**
	 * Sanitized remote execution scheme (`ssh`, `docker`, etc.), if applicable.
	 *
	 * @var string|null
	 */
	private ?string $remote_scheme = null;

	/**
	 * Event collector instance.
	 *
	 * @var EventCollector
	 */
	private EventCollector $collector;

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
	 * Safe to call once at package load time; resolves configuration lazily after WP-CLI
	 * initializes YAML configs.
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

		// Resolve storage directory first so we can read local config.json from the right location.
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
		// Record only the primary top-level command per process invocation.
		if ( $this->recording ) {
			return;
		}

		// Skip shell completion lookups.
		if ( isset( $assoc_args['completions'] ) ) {
			return;
		}

		try {
			$resolved = $this->resolve_command_without_side_effects( $args );

			if ( CoreCommands::is_excluded_command( $resolved['command_path'] ) ) {
				return;
			}

			$this->recording             = true;
			$this->started_at_ns         = hrtime( true );
			$this->event_name            = Event::NAME_COMMAND_EXECUTED;
			$this->command_path          = $resolved['command_path'];
			$this->positional_arg_count  = $resolved['positional_arg_count'];
			$this->assoc_args            = $assoc_args;
			$this->allowed_synopsis_keys = $resolved['allowed_synopsis_keys'];
			$this->remote_scheme         = null;
			$this->completed_cleanly     = false;

			if ( '' !== $this->command_path && class_exists( 'WP_CLI' ) ) {
				WP_CLI::add_hook(
					'after_invoke:' . $this->command_path,
					function (): void {
						$this->completed_cleanly = true;
					}
				);
			}
		} catch ( \Throwable ) {
			// Never interrupt WP-CLI command execution.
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
			$this->started_at_ns         = hrtime( true );
			$this->event_name            = Event::NAME_REMOTE_COMMAND_EXECUTED;
			$this->command_path          = $resolved['command_path'];
			$this->positional_arg_count  = $resolved['positional_arg_count'];
			$this->assoc_args            = $assoc_args;
			$this->allowed_synopsis_keys = $resolved['allowed_synopsis_keys'];
			$this->remote_scheme         = PrivacySanitizer::sanitize_remote_scheme( $ssh );
			// Remote SSH commands exit directly inside Runner::run_ssh_command();
			// mark cleanly completed unless a fatal PHP error occurs.
			$this->completed_cleanly = true;
		} catch ( \Throwable ) {
			$this->recording = false;
		}
	}

	/**
	 * Finalize and dispatch the recorded telemetry event during PHP shutdown.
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

			if ( null === $this->custom_transport && ! $config->is_transport_configured() ) {
				return;
			}

			$elapsed_ns  = max( 0, hrtime( true ) - $this->started_at_ns );
			$duration_ms = (int) round( $elapsed_ns / 1_000_000 );
			$outcome     = $this->determine_outcome();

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
				$wp_snapshot
			);

			$dispatcher = $this->create_dispatcher( $config );
			$dispatcher->dispatch( $event, $config );
		} catch ( \Throwable $e ) {
			if ( class_exists( 'WP_CLI' ) ) {
				WP_CLI::debug( 'Telemetry shutdown error: ' . $e->getMessage(), 'telemetry' );
			}
		}
	}

	/**
	 * Extract declared associative/flag parameter names from a WP-CLI command synopsis.
	 *
	 * Returns `null` if the synopsis allows generic `--<field>=<value>` arguments or is empty,
	 * signaling the sanitizer to fall back to heuristic key filtering.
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
	 * Resolve command path, positional arg count, and synopsis flags by walking
	 * WP-CLI's command tree without triggering `find_command_to_run_pre` or autocorrect prompts.
	 *
	 * @param array<int, string> $args Raw positional arguments including command name.
	 * @return array{command_path: string, positional_arg_count: int, allowed_synopsis_keys: array<int, string>|null}
	 */
	private function resolve_command_without_side_effects( array $args ): array {
		$remaining = array_values( $args );
		$cmd_path  = [];
		$synopsis  = '';

		if ( class_exists( 'WP_CLI' ) ) {
			$command = WP_CLI::get_root_command();

			while ( [] !== $remaining && $command instanceof CompositeCommand && $command->can_have_subcommands() ) {
				$probe      = $remaining;
				$subcommand = $command->find_subcommand( $probe );

				if ( false === $subcommand ) {
					break;
				}

				$remaining  = array_values( $probe );
				$cmd_path[] = $subcommand->get_name();
				$command    = $subcommand;
			}

			if ( $command instanceof Subcommand ) {
				$synopsis = (string) $command->get_synopsis();
			}
		}

		// Fallback if command could not be resolved in the command tree.
		if ( [] === $cmd_path && [] !== $remaining ) {
			$cmd_path[] = array_shift( $remaining );
		}

		$command_path = implode( ' ', $cmd_path );

		return [
			'command_path'          => $command_path,
			'positional_arg_count'  => count( $remaining ),
			'allowed_synopsis_keys' => '' !== $synopsis ? self::extract_synopsis_flags( $synopsis ) : null,
		];
	}

	/**
	 * Determine whether the command execution ended in success or error.
	 *
	 * @return string "success" or "error"
	 */
	private function determine_outcome(): string {
		$last_error = error_get_last();
		if (
			null !== $last_error
			&& in_array( $last_error['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ], true )
		) {
			return 'error';
		}

		if ( $this->completed_cleanly ) {
			return 'success';
		}

		return 'error';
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
		} catch ( \Throwable ) {
			return [];
		}

		return [];
	}
}
