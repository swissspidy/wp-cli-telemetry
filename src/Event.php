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
 *     type: string,
 *     positional_arg_count: int,
 *     flags: array<int, string>,
 *     global_flags: array<int, string>,
 *     output_format: string|null,
 *     duration_ms: int,
 *     outcome: string,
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
		public string $event_id,
		public string $client_id,
		public string $event_name,
		public string $timestamp,
		public array $command,
		public array $environment,
		public array $config,
		public array $wordpress,
		public int $schema_version = self::SCHEMA_VERSION
	) {}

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
	 * Reconstruct an Event from a decoded array (e.g. from the local queue).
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

		/** @var CommandPayload $command */
		$command = $data['command'];
		/** @var EnvironmentPayload $environment */
		$environment = $data['environment'];
		/** @var ConfigPayload $config */
		$config = $data['config'];
		/** @var WordPressPayload $wordpress */
		$wordpress = $data['wordpress'];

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

	/**
	 * Return a flat map of scalar/string-friendly properties for analytics backends
	 * such as PostHog, GA4, and Plausible.
	 *
	 * @return array<string, scalar>
	 */
	public function to_flat_properties(): array {
		$properties = [
			'schema_version'       => $this->schema_version,
			'command'              => $this->command['name'],
			'command_root'         => $this->command['root'],
			'command_type'         => $this->command['type'],
			'positional_arg_count' => $this->command['positional_arg_count'],
			'flags'                => implode( ',', $this->command['flags'] ),
			'flag_count'           => count( $this->command['flags'] ),
			'global_flags'         => implode( ',', $this->command['global_flags'] ),
			'duration_ms'          => $this->command['duration_ms'],
			'outcome'              => $this->command['outcome'],
			'wp_cli_version'       => $this->environment['wp_cli_version'],
			'wp_cli_install_type'  => $this->environment['wp_cli_install_type'],
			'telemetry_version'    => $this->environment['telemetry_version'],
			'php_version'          => $this->environment['php_version'],
			'php_minor_version'    => $this->environment['php_minor_version'],
			'php_memory_limit'     => $this->environment['php_memory_limit'],
			'os'                   => $this->environment['os'],
			'os_arch'              => $this->environment['os_arch'],
			'shell'                => $this->environment['shell'],
			'is_interactive'       => $this->environment['is_interactive'],
			'is_ci'                => $this->environment['is_ci'],
			'ci_provider'          => $this->environment['ci_provider'],
			'is_container'         => $this->environment['is_container'],
			'dev_environment'      => $this->environment['dev_environment'],
			'has_global_config'    => $this->config['has_global_config'],
			'has_project_config'   => $this->config['has_project_config'],
			'has_aliases'          => $this->config['has_aliases'],
			'is_alias_used'        => $this->config['is_alias_used'],
			'wp_loaded'            => $this->wordpress['loaded'],
		];

		if ( null !== $this->command['output_format'] ) {
			$properties['output_format'] = $this->command['output_format'];
		}

		if ( null !== $this->command['remote_scheme'] ) {
			$properties['remote_scheme'] = $this->command['remote_scheme'];
		}

		if ( null !== $this->wordpress['version'] ) {
			$properties['wp_version'] = $this->wordpress['version'];
		}

		if ( null !== $this->wordpress['is_multisite'] ) {
			$properties['wp_multisite'] = $this->wordpress['is_multisite'];
		}

		if ( null !== $this->wordpress['db_type'] ) {
			$properties['wp_db_type'] = $this->wordpress['db_type'];
		}

		if ( null !== $this->wordpress['locale'] ) {
			$properties['wp_locale'] = $this->wordpress['locale'];
		}

		return $properties;
	}
}
