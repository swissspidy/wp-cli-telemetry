<?php
/**
 * Privacy-first sanitizer for telemetry fields.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

/**
 * Ensures no PII, secrets, URLs, file paths, or arbitrary argument values are ever collected.
 */
final class PrivacySanitizer {

	/**
	 * Maximum length of a sanitized flag name.
	 */
	private const MAX_FLAG_LENGTH = 50;

	/**
	 * Maximum number of flag names recorded per invocation.
	 */
	private const MAX_FLAG_COUNT = 30;

	/**
	 * Maximum length of an OTLP resource attribute key.
	 */
	private const MAX_RESOURCE_ATTRIBUTE_KEY_LENGTH = 64;

	/**
	 * Maximum length of an OTLP resource attribute value.
	 */
	private const MAX_RESOURCE_ATTRIBUTE_VALUE_LENGTH = 128;

	/**
	 * Maximum number of custom OTLP resource attributes accepted from configuration.
	 */
	private const MAX_RESOURCE_ATTRIBUTE_COUNT = 20;

	/**
	 * Sanitize a resolved command path given its classified origin.
	 *
	 * Custom (non-official) commands are replaced with "custom" unless the user
	 * explicitly opted into `include_custom_commands`.
	 *
	 * @param string      $command_path            Canonical command path.
	 * @param string|null $origin                  Origin (`bundled`, `official_package`, `custom`), or null for fallback.
	 * @param bool        $include_custom_commands Whether to retain custom command names.
	 * @return array{name: string, root: string, origin: string}
	 */
	public static function sanitize_command(
		string $command_path,
		?string $origin = null,
		bool $include_custom_commands = false
	): array {
		$normalized = strtolower( trim( (string) preg_replace( '/\s+/', ' ', $command_path ) ) );

		if ( '' === $normalized ) {
			return [
				'name'   => 'unknown',
				'root'   => 'unknown',
				'origin' => CoreCommands::ORIGIN_CUSTOM,
			];
		}

		$resolved_origin = $origin ?? CoreCommands::fallback_origin( $normalized );
		if ( ! in_array( $resolved_origin, [ CoreCommands::ORIGIN_BUNDLED, CoreCommands::ORIGIN_OFFICIAL_PACKAGE, CoreCommands::ORIGIN_CUSTOM ], true ) ) {
			$resolved_origin = CoreCommands::ORIGIN_CUSTOM;
		}

		$root = CoreCommands::extract_root_command( $normalized );

		if ( CoreCommands::is_official_origin( $resolved_origin ) ) {
			return [
				'name'   => self::clean_command_tokens( $normalized ),
				'root'   => self::clean_command_tokens( $root ),
				'origin' => $resolved_origin,
			];
		}

		if ( $include_custom_commands ) {
			$clean_name = self::clean_command_tokens( $normalized );
			$clean_root = self::clean_command_tokens( $root );

			return [
				'name'   => '' !== $clean_name ? $clean_name : 'custom',
				'root'   => '' !== $clean_root ? $clean_root : 'custom',
				'origin' => CoreCommands::ORIGIN_CUSTOM,
			];
		}

		return [
			'name'   => 'custom',
			'root'   => 'custom',
			'origin' => CoreCommands::ORIGIN_CUSTOM,
		];
	}

	/**
	 * Sanitize an official `wp-cli/*` Composer package name (returns null for any non-wp-cli package).
	 *
	 * @param string|null $package Raw Composer package name.
	 * @return string|null
	 */
	public static function sanitize_official_package_name( ?string $package ): ?string {
		if ( null === $package ) {
			return null;
		}

		$lower = strtolower( trim( $package ) );
		if ( 1 === preg_match( '#^wp-cli/[a-z0-9][a-z0-9_-]{0,60}$#', $lower ) ) {
			return $lower;
		}

		return null;
	}

	/**
	 * Sanitize associative argument (flag) names, discarding all values.
	 *
	 * @param array<string, mixed>    $assoc_args            Associative arguments passed to the command.
	 * @param array<int, string>|null $allowed_synopsis_keys Known flag names from command synopsis, or null when generic/unknown.
	 * @param bool                    $retain_flags          Whether command flag names should be retained (true for official or opted-in custom commands).
	 * @return array<int, string> Sorted, deduplicated list of safe flag names.
	 */
	public static function sanitize_flag_names(
		array $assoc_args,
		?array $allowed_synopsis_keys = null,
		bool $retain_flags = true
	): array {
		if ( ! $retain_flags && null === $allowed_synopsis_keys ) {
			return [];
		}

		$flags = [];

		foreach ( array_keys( $assoc_args ) as $raw_key ) {
			$key = trim( (string) $raw_key );
			if ( '' === $key || strlen( $key ) > self::MAX_FLAG_LENGTH ) {
				continue;
			}

			if ( 1 !== preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/', $key ) ) {
				continue;
			}

			if ( in_array( $key, CoreCommands::GLOBAL_FLAGS, true ) ) {
				continue;
			}

			if ( null !== $allowed_synopsis_keys ) {
				if ( ! in_array( $key, $allowed_synopsis_keys, true ) ) {
					continue;
				}
			} elseif ( self::looks_sensitive_key( $key ) ) {
				continue;
			}

			$flags[] = $key;
		}

		$flags = array_values( array_unique( $flags ) );
		sort( $flags );

		return array_slice( $flags, 0, self::MAX_FLAG_COUNT );
	}

	/**
	 * Sanitize global flags passed at runtime (keys only, strictly allowlisted).
	 *
	 * @param array<string, mixed> $runtime_config Runtime config flags from WP-CLI Runner.
	 * @return array<int, string>
	 */
	public static function sanitize_global_flags( array $runtime_config ): array {
		$flags = [];

		foreach ( $runtime_config as $key => $value ) {
			if ( ! in_array( $key, CoreCommands::GLOBAL_FLAGS, true ) ) {
				continue;
			}

			if ( null === $value || false === $value || '' === $value || [] === $value ) {
				continue;
			}

			$flags[] = $key;
		}

		$flags = array_values( array_unique( $flags ) );
		sort( $flags );

		return $flags;
	}

	/**
	 * Extract a strictly allowlisted `--format` value if present.
	 *
	 * @param array<string, mixed> $assoc_args Command associative arguments.
	 * @return string|null
	 */
	public static function sanitize_output_format( array $assoc_args ): ?string {
		if ( ! isset( $assoc_args['format'] ) || ! is_string( $assoc_args['format'] ) ) {
			return null;
		}

		$value = strtolower( trim( $assoc_args['format'] ) );

		return in_array( $value, CoreCommands::SAFE_OUTPUT_FORMATS, true ) ? $value : null;
	}

	/**
	 * Sanitize a WP-CLI `--context` value against the allowlist.
	 *
	 * @param mixed $context Raw context config value.
	 * @return string
	 */
	public static function sanitize_context( mixed $context ): string {
		if ( ! is_string( $context ) ) {
			return 'auto';
		}

		$value = strtolower( trim( $context ) );

		return in_array( $value, CoreCommands::SAFE_CONTEXTS, true ) ? $value : 'custom';
	}

	/**
	 * Sanitize a failure category against the allowlist.
	 *
	 * @param string $category Candidate failure category.
	 * @return string
	 */
	public static function sanitize_failure_category( string $category ): string {
		$lower = strtolower( trim( $category ) );

		return in_array( $lower, CoreCommands::FAILURE_CATEGORIES, true ) ? $lower : 'command_error';
	}

	/**
	 * Sanitize a remote SSH/Docker scheme (never returns hostnames, users, or paths).
	 *
	 * @param string|null $ssh_config Raw `--ssh` configuration string.
	 * @return string|null
	 */
	public static function sanitize_remote_scheme( ?string $ssh_config ): ?string {
		if ( null === $ssh_config || '' === trim( $ssh_config ) ) {
			return null;
		}

		$trimmed = strtolower( trim( $ssh_config ) );
		$pos     = strpos( $trimmed, ':' );
		if ( false !== $pos ) {
			$prefix = substr( $trimmed, 0, $pos );
			if ( in_array( $prefix, CoreCommands::SAFE_REMOTE_SCHEMES, true ) ) {
				return $prefix;
			}
		}

		return 'ssh';
	}

	/**
	 * Bucket active plugin count into a coarse non-identifying range.
	 *
	 * @param int $count Number of active plugins.
	 * @return string
	 */
	public static function bucket_active_plugins( int $count ): string {
		if ( $count <= 0 ) {
			return '0';
		}
		if ( $count <= 5 ) {
			return '1-5';
		}
		if ( $count <= 15 ) {
			return '6-15';
		}
		if ( $count <= 30 ) {
			return '16-30';
		}
		if ( $count <= 50 ) {
			return '31-50';
		}

		return '50+';
	}

	/**
	 * Bucket multisite network site count into a coarse non-identifying range.
	 *
	 * @param int $count Number of sites in network.
	 * @return string
	 */
	public static function bucket_site_count( int $count ): string {
		if ( $count <= 1 ) {
			return '1';
		}
		if ( $count <= 10 ) {
			return '2-10';
		}
		if ( $count <= 100 ) {
			return '11-100';
		}

		return '100+';
	}

	/**
	 * Strip distro/build metadata from a version string (e.g. "8.3.6-1+ubuntu24.04" -> "8.3.6").
	 *
	 * @param string $version Raw version string.
	 * @return string
	 */
	public static function sanitize_version( string $version ): string {
		if ( 1 === preg_match( '/^(\d+\.\d+(?:\.\d+)?)/', trim( $version ), $matches ) ) {
			return $matches[1];
		}

		return 'unknown';
	}

	/**
	 * Extract the major.minor portion of a version string (e.g. "8.3.6" -> "8.3").
	 *
	 * @param string $version Raw version string.
	 * @return string
	 */
	public static function extract_minor_version( string $version ): string {
		if ( 1 === preg_match( '/^(\d+\.\d+)/', trim( $version ), $matches ) ) {
			return $matches[1];
		}

		return 'unknown';
	}

	/**
	 * Extract only the shell executable basename (never full paths).
	 *
	 * @param string|false $shell Raw SHELL or ComSpec environment value.
	 * @return string
	 */
	public static function sanitize_shell( string|false $shell ): string {
		if ( false === $shell || '' === trim( $shell ) ) {
			return 'unknown';
		}

		$normalized = str_replace( '\\', '/', trim( $shell ) );
		$base       = strtolower( basename( $normalized ) );
		$base       = (string) preg_replace( '/\.exe$/', '', $base );

		if ( 1 !== preg_match( '/^[a-z0-9._-]{1,30}$/', $base ) ) {
			return 'unknown';
		}

		return $base;
	}

	/**
	 * Sanitize PHP memory_limit into a compact token (e.g. "512M", "-1").
	 *
	 * @param string|false $memory_limit Raw ini_get('memory_limit') output.
	 * @return string
	 */
	public static function sanitize_memory_limit( string|false $memory_limit ): string {
		if ( false === $memory_limit || '' === trim( $memory_limit ) ) {
			return 'unknown';
		}

		$value = strtoupper( trim( $memory_limit ) );
		if ( 1 === preg_match( '/^(-1|\d+[KMG]?)$/', $value ) ) {
			return $value;
		}

		return 'unknown';
	}

	/**
	 * Sanitize a WordPress locale identifier (e.g. "en_US", "de_DE_formal").
	 *
	 * @param string|null $locale Raw locale string.
	 * @return string|null
	 */
	public static function sanitize_locale( ?string $locale ): ?string {
		if ( null === $locale || '' === trim( $locale ) ) {
			return null;
		}

		$trimmed = trim( $locale );
		if ( 1 === preg_match( '/^[a-zA-Z]{2,3}(?:_[a-zA-Z0-9]{2,8}){0,2}$/', $trimmed ) ) {
			return $trimmed;
		}

		return null;
	}

	/**
	 * Sanitize custom OpenTelemetry resource attributes (e.g. from `OTEL_RESOURCE_ATTRIBUTES`).
	 *
	 * Accepts standard dotted attribute keys (`deployment.environment`, `cloud.provider`, etc.),
	 * strips control characters, drops keys that look sensitive (secrets, tokens, emails),
	 * and caps attribute count and lengths.
	 *
	 * @param array<string, mixed> $attributes Raw resource attribute map.
	 * @return array<string, string>
	 */
	public static function sanitize_resource_attributes( array $attributes ): array {
		$sanitized = [];

		foreach ( $attributes as $raw_key => $raw_value ) {
			if ( ! is_scalar( $raw_value ) ) {
				continue;
			}

			$key = trim( (string) $raw_key );
			if (
				'' === $key
				|| strlen( $key ) > self::MAX_RESOURCE_ATTRIBUTE_KEY_LENGTH
				|| 1 !== preg_match( '/^[a-zA-Z][a-zA-Z0-9._-]*$/', $key )
				|| self::looks_sensitive_key( $key )
			) {
				continue;
			}

			$value = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', (string) $raw_value ) );
			if ( '' === $value || 1 !== preg_match( '//u', $value ) ) {
				continue;
			}

			if ( strlen( $value ) > self::MAX_RESOURCE_ATTRIBUTE_VALUE_LENGTH ) {
				$value = self::truncate_utf8_bytes( $value, self::MAX_RESOURCE_ATTRIBUTE_VALUE_LENGTH );
				if ( '' === $value ) {
					continue;
				}
			}

			$sanitized[ $key ] = $value;

			if ( count( $sanitized ) >= self::MAX_RESOURCE_ATTRIBUTE_COUNT ) {
				break;
			}
		}

		return $sanitized;
	}

	/**
	 * Mask a secret value for safe display in CLI status output.
	 *
	 * @param string $secret Raw secret or API key.
	 * @return string
	 */
	public static function mask_secret( string $secret ): string {
		$length = strlen( $secret );
		if ( 0 === $length ) {
			return '(not set)';
		}

		if ( $length <= 8 ) {
			return str_repeat( '*', $length );
		}

		return substr( $secret, 0, 4 ) . str_repeat( '*', min( 8, $length - 8 ) ) . substr( $secret, -4 );
	}

	/**
	 * Keep only safe command tokens (alphanumeric, hyphen, underscore).
	 *
	 * @param string $command_path Normalized command string.
	 * @return string
	 */
	private static function clean_command_tokens( string $command_path ): string {
		$tokens = explode( ' ', $command_path );
		$clean  = [];

		foreach ( $tokens as $token ) {
			if ( 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,49}$/', $token ) ) {
				$clean[] = $token;
			}
		}

		return implode( ' ', array_slice( $clean, 0, 5 ) );
	}

	/**
	 * Truncate a valid UTF-8 string to at most `$max_bytes` bytes without splitting a multibyte character.
	 *
	 * @param string $value     Valid UTF-8 string.
	 * @param int    $max_bytes Maximum byte length.
	 * @return string
	 */
	private static function truncate_utf8_bytes( string $value, int $max_bytes ): string {
		if ( strlen( $value ) <= $max_bytes ) {
			return $value;
		}

		if ( function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $value, 0, $max_bytes, 'UTF-8' );
		}

		$truncated = substr( $value, 0, $max_bytes );
		while ( '' !== $truncated && 1 !== preg_match( '//u', $truncated ) ) {
			$truncated = substr( $truncated, 0, -1 );
		}

		return $truncated;
	}

	/**
	 * Heuristic check for keys or headers that look like credentials or PII.
	 *
	 * @param string $key Candidate flag, attribute, or header key.
	 * @return bool
	 */
	public static function looks_sensitive_key( string $key ): bool {
		$lower = strtolower( $key );
		foreach ( [ 'pass', 'secret', 'token', 'key', 'auth', 'pwd', 'cred', 'cookie', 'session', 'email' ] as $needle ) {
			if ( str_contains( $lower, $needle ) ) {
				return true;
			}
		}

		return false;
	}
}
