<?php
/**
 * Immutable telemetry event value object.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

use InvalidArgumentException;

// phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInComment -- Lowercase 'wordpress' is the exact JSON schema key.
/**
 * Represents a single anonymized WP-CLI telemetry event.
 *
 * @phpstan-type CommandPayload array{
 *     name: string,
 *     root: string,
 *     origin: string,
 *     package: string|null,
 *     positional_arg_count: int,
 *     flags: array<int, string>,
 *     global_flags: array<int, string>,
 *     output_format: string|null,
 *     duration_ms: int,
 *     peak_memory_mb: float,
 *     outcome: string,
 *     failure_category: string,
 *     is_deprecated: bool,
 *     deprecated_flags: array<int, string>,
 *     used_alias: bool,
 *     autocorrect_used: bool,
 *     has_stdin: bool,
 *     is_prompted: bool,
 *     help_topic: string|null,
 *     remote_scheme: string|null,
 * }
 * @phpstan-type EnvironmentPayload array{
 *     wp_cli_version: string,
 *     wp_cli_install_type: string,
 *     telemetry_version: string,
 *     php_version: string,
 *     php_minor_version: string,
 *     php_sapi: string,
 *     php_memory_limit: string,
 *     os: string,
 *     os_arch: string,
 *     shell: string,
 *     is_interactive: bool,
 *     is_ci: bool,
 *     ci_provider: string,
 *     is_container: bool,
 *     dev_environment: string,
 *     installed_packages_count: int,
 *     official_packages: array<int, string>,
 * }
 * @phpstan-type ConfigPayload array{
 *     has_global_config: bool,
 *     has_project_config: bool,
 *     has_system_config: bool,
 *     has_aliases: bool,
 *     alias_count: int,
 *     is_alias_used: bool,
 *     skip_plugins: bool,
 *     skip_themes: bool,
 *     skip_packages: bool,
 *     color: bool,
 *     quiet: bool,
 *     debug: bool,
 *     allow_root: bool,
 *     context: string,
 *     require_count: int,
 *     disabled_commands_count: int,
 * }
 * @phpstan-type WordPressPayload array{
 *     loaded: bool,
 *     version: string|null,
 *     is_multisite: bool|null,
 *     is_subdomain_install: bool|null,
 *     db_type: string|null,
 *     locale: string|null,
 *     active_plugins_bucket: string|null,
 *     site_count_bucket: string|null,
 * }
 * @phpstan-type EventArray array{
 *     schema_version: int,
 *     event_id: string,
 *     client_id: string,
 *     event_name: string,
 *     timestamp: string,
 *     command: CommandPayload,
 *     environment: EnvironmentPayload,
 *     config: ConfigPayload,
 *     wordpress: WordPressPayload,
 * }
 */
final class Event {
	// phpcs:enable WordPress.WP.CapitalPDangit.MisspelledInComment

	public const SCHEMA_VERSION = 1;

	public const NAME_COMMAND_EXECUTED        = 'command_executed';
	public const NAME_REMOTE_COMMAND_EXECUTED = 'remote_command_executed';
	public const NAME_TELEMETRY_TEST          = 'telemetry_test';

	/**
	 * Unique event UUIDv4.
	 *
	 * @var string
	 */
	public $event_id;

	/**
	 * Anonymous persistent client UUIDv4.
	 *
	 * @var string
	 */
	public $client_id;

	/**
	 * Event type identifier.
	 *
	 * @var string
	 */
	public $event_name;

	/**
	 * ISO 8601 UTC timestamp.
	 *
	 * @var string
	 */
	public $timestamp;

	/**
	 * Sanitized command metadata.
	 *
	 * @var CommandPayload
	 */
	public $command;

	/**
	 * Anonymized environment metadata.
	 *
	 * @var EnvironmentPayload
	 */
	public $environment;

	/**
	 * Anonymized WP-CLI config metadata.
	 *
	 * @var ConfigPayload
	 */
	public $config;

	/**
	 * Anonymized WordPress runtime metadata.
	 *
	 * @var WordPressPayload
	 */
	public $wordpress;

	/**
	 * Event schema version.
	 *
	 * @var int
	 */
	public $schema_version;

	/**
	 * Event constructor.
	 *
	 * @param string             $event_id       Unique event UUIDv4.
	 * @param string             $client_id      Anonymous persistent client UUIDv4.
	 * @param string             $event_name     Event type identifier.
	 * @param string             $timestamp      ISO 8601 UTC timestamp.
	 * @param CommandPayload     $command        Sanitized command metadata.
	 * @param EnvironmentPayload $environment    Anonymized environment metadata.
	 * @param ConfigPayload      $config         Anonymized WP-CLI config metadata.
	 * @param WordPressPayload   $wordpress      Anonymized WordPress runtime metadata.
	 * @param int                $schema_version Event schema version.
	 */
	public function __construct(
		string $event_id,
		string $client_id,
		string $event_name,
		string $timestamp,
		array $command,
		array $environment,
		array $config,
		array $wordpress,
		int $schema_version = self::SCHEMA_VERSION
	) {
		$this->event_id       = $event_id;
		$this->client_id      = $client_id;
		$this->event_name     = $event_name;
		$this->timestamp      = $timestamp;
		$this->command        = $command;
		$this->environment    = $environment;
		$this->config         = $config;
		$this->wordpress      = $wordpress;
		$this->schema_version = $schema_version;
	}

	/**
	 * Generate a cryptographically random UUIDv4 string.
	 *
	 * @return string
	 */
	public static function generate_uuid_v4(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );

		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}

	/**
	 * Generate the current UTC ISO 8601 timestamp with microseconds.
	 *
	 * @return string
	 */
	public static function current_timestamp(): string {
		$now = \DateTimeImmutable::createFromFormat( 'U.u', sprintf( '%.6f', microtime( true ) ) );
		if ( false === $now ) {
			return gmdate( 'Y-m-d\TH:i:s\Z' );
		}

		return $now->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s.u\Z' );
	}

	/**
	 * Serialize the event to a structured associative array.
	 *
	 * @return EventArray
	 */
	public function to_array(): array {
		return [
			'schema_version' => $this->schema_version,
			'event_id'       => $this->event_id,
			'client_id'      => $this->client_id,
			'event_name'     => $this->event_name,
			'timestamp'      => $this->timestamp,
			'command'        => $this->command,
			'environment'    => $this->environment,
			'config'         => $this->config,
			'wordpress'      => $this->wordpress,
		];
	}

	/**
	 * Reconstruct an Event from a decoded array (e.g. from the local queue or history store).
	 *
	 * @param array<string, mixed> $data Decoded JSON event array.
	 * @return self
	 * @throws InvalidArgumentException If required fields are missing or malformed.
	 */
	public static function from_array( array $data ): self {
		if (
			! isset( $data['event_id'], $data['client_id'], $data['event_name'], $data['timestamp'] )
			|| ! is_string( $data['event_id'] )
			|| ! is_string( $data['client_id'] )
			|| ! is_string( $data['event_name'] )
			|| ! is_string( $data['timestamp'] )
			|| ! isset( $data['command'], $data['environment'], $data['config'], $data['wordpress'] )
			|| ! is_array( $data['command'] )
			|| ! is_array( $data['environment'] )
			|| ! is_array( $data['config'] )
			|| ! is_array( $data['wordpress'] )
		) {
			throw new InvalidArgumentException( 'Malformed telemetry event payload.' );
		}

		$schema_version = isset( $data['schema_version'] ) && is_int( $data['schema_version'] )
			? $data['schema_version']
			: self::SCHEMA_VERSION;

		$raw_command = $data['command'];
		if ( ! array_key_exists( 'origin', $raw_command ) ) {
			$legacy_type           = isset( $raw_command['type'] ) && is_string( $raw_command['type'] ) ? $raw_command['type'] : '';
			$raw_command['origin'] = 'core' === $legacy_type ? CoreCommands::ORIGIN_BUNDLED : CoreCommands::ORIGIN_CUSTOM;
		}

		/** @var CommandPayload $command */
		$command = array_merge(
			[
				'name'                 => 'unknown',
				'root'                 => 'unknown',
				'origin'               => CoreCommands::ORIGIN_CUSTOM,
				'package'              => null,
				'positional_arg_count' => 0,
				'flags'                => [],
				'global_flags'         => [],
				'output_format'        => null,
				'duration_ms'          => 0,
				'peak_memory_mb'       => 0.0,
				'outcome'              => 'error',
				'failure_category'     => 'none',
				'is_deprecated'        => false,
				'deprecated_flags'     => [],
				'used_alias'           => false,
				'autocorrect_used'     => false,
				'has_stdin'            => false,
				'is_prompted'          => false,
				'help_topic'           => null,
				'remote_scheme'        => null,
			],
			$raw_command
		);

		/** @var EnvironmentPayload $environment */
		$environment = array_merge(
			[
				'wp_cli_version'           => 'unknown',
				'wp_cli_install_type'      => 'unknown',
				'telemetry_version'        => 'unknown',
				'php_version'              => 'unknown',
				'php_minor_version'        => 'unknown',
				'php_sapi'                 => 'unknown',
				'php_memory_limit'         => 'unknown',
				'os'                       => 'unknown',
				'os_arch'                  => 'unknown',
				'shell'                    => 'unknown',
				'is_interactive'           => false,
				'is_ci'                    => false,
				'ci_provider'              => 'none',
				'is_container'             => false,
				'dev_environment'          => 'none',
				'installed_packages_count' => 0,
				'official_packages'        => [],
			],
			$data['environment']
		);

		/** @var ConfigPayload $config */
		$config = array_merge(
			[
				'has_global_config'       => false,
				'has_project_config'      => false,
				'has_system_config'       => false,
				'has_aliases'             => false,
				'alias_count'             => 0,
				'is_alias_used'           => false,
				'skip_plugins'            => false,
				'skip_themes'             => false,
				'skip_packages'           => false,
				'color'                   => false,
				'quiet'                   => false,
				'debug'                   => false,
				'allow_root'              => false,
				'context'                 => 'auto',
				'require_count'           => 0,
				'disabled_commands_count' => 0,
			],
			$data['config']
		);

		/** @var WordPressPayload $wordpress */
		$wordpress = array_merge(
			[
				'loaded'                => false,
				'version'               => null,
				'is_multisite'          => null,
				'is_subdomain_install'  => null,
				'db_type'               => null,
				'locale'                => null,
				'active_plugins_bucket' => null,
				'site_count_bucket'     => null,
			],
			$data['wordpress']
		);

		return new self(
			$data['event_id'],
			$data['client_id'],
			$data['event_name'],
			$data['timestamp'],
			$command,
			$environment,
			$config,
			$wordpress,
			$schema_version
		);
	}
}
