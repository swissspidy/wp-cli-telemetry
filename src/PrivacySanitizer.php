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

	private const MAX_FLAG_LENGTH                     = 50;
	private const MAX_FLAG_COUNT                      = 30;
	private const MAX_RESOURCE_ATTRIBUTE_KEY_LENGTH   = 64;
	private const MAX_RESOURCE_ATTRIBUTE_VALUE_LENGTH = 128;
	private const MAX_RESOURCE_ATTRIBUTE_COUNT        = 20;

	/** @var array<int, string> */
	public const GLOBAL_FLAGS = [
		'allow-root',
		'color',
		'context',
		'debug',
		'exec',
		'http',
		'path',
		'prompt',
		'quiet',
		'require',
		'skip-packages',
		'skip-plugins',
		'skip-themes',
		'skip-wordpress',
		'ssh',
		'url',
		'user',
	];

	/** @var array<int, string> */
	public const SAFE_OUTPUT_FORMATS = [ 'count', 'csv', 'ids', 'json', 'list', 'summary', 'table', 'yaml' ];

	/** @var array<int, string> */
	public const SAFE_CONTEXTS = [ 'admin', 'auto', 'cli', 'frontend' ];

	/** @var array<int, string> */
	public const SAFE_REMOTE_SCHEMES = [ 'docker', 'docker-compose', 'docker-compose-run', 'ssh', 'vagrant' ];

	/** @var array<int, string> */
	public const FAILURE_CATEGORIES = [ 'none', 'unknown_command', 'invalid_args', 'wp_not_found', 'php_fatal', 'command_error' ];

	/**
	 * Sanitize a resolved command path given its classified origin.
	 *
	 * @param string      $command_path            Canonical command path.
	 * @param string|null $origin                  Origin (`bundled`, `official_package`, `custom`).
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
				'origin' => CommandInspector::ORIGIN_CUSTOM,
			];
		}

		$resolved_origin = in_array( $origin, [ CommandInspector::ORIGIN_BUNDLED, CommandInspector::ORIGIN_OFFICIAL_PACKAGE, CommandInspector::ORIGIN_CUSTOM ], true )
			? $origin
			: CommandInspector::ORIGIN_CUSTOM;

		$root = CommandInspector::extract_root_command( $normalized );
		if ( CommandInspector::is_official_origin( $resolved_origin ) ) {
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
				'origin' => CommandInspector::ORIGIN_CUSTOM,
			];
		}

		return [
			'name'   => 'custom',
			'root'   => 'custom',
			'origin' => CommandInspector::ORIGIN_CUSTOM,
		];
	}

	/**
	 * Sanitize an official `wp-cli/*` Composer package name.
	 *
	 * @param string|null $package Raw Composer package name.
	 * @return string|null
	 */
	public static function sanitize_official_package_name( ?string $package ): ?string {
		if ( null === $package ) {
			return null;
		}

		$lower = strtolower( trim( $package ) );
		return 1 === preg_match( '#^wp-cli/[a-z0-9][a-z0-9_-]{0,60}$#', $lower ) ? $lower : null;
	}

	/**
	 * Sanitize associative argument (flag) names, discarding all values.
	 *
	 * @param array<string, mixed>    $assoc_args            Associative arguments passed to the command.
	 * @param array<int, string>|null $allowed_synopsis_keys Known flag names from command synopsis, or null when generic.
	 * @param bool                    $retain_flags          Whether command flag names should be retained.
	 * @return array<int, string>
	 */
	public static function sanitize_flag_names(
		array $assoc_args,
		?array $allowed_synopsis_keys = null,
		bool $retain_flags = true
	): array {
		if ( ! $retain_flags || [] === $assoc_args ) {
			return [];
		}

		$allowed_lookup = null !== $allowed_synopsis_keys ? array_flip( $allowed_synopsis_keys ) : null;
		$flags          = [];

		foreach ( array_keys( $assoc_args ) as $raw_key ) {
			$key = trim( (string) $raw_key );
			if ( '' === $key || strlen( $key ) > self::MAX_FLAG_LENGTH ) {
				continue;
			}
			if ( 1 !== preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/', $key ) ) {
				continue;
			}
			if ( in_array( $key, self::GLOBAL_FLAGS, true ) ) {
				continue;
			}
			if ( null !== $allowed_lookup && ! isset( $allowed_lookup[ $key ] ) ) {
				continue;
			}
			if ( null === $allowed_lookup && self::looks_sensitive_key( $key ) ) {
				continue;
			}

			$flags[] = $key;
		}

		$flags = array_values( array_unique( $flags ) );
		sort( $flags );

		return array_slice( $flags, 0, self::MAX_FLAG_COUNT );
	}

	/**
	 * Extract allowlisted WP-CLI global flag names from runtime config (values discarded).
	 *
	 * @param array<string, mixed> $runtime_config Active WP-CLI runtime config.
	 * @return array<int, string>
	 */
	public static function sanitize_global_flags( array $runtime_config ): array {
		$flags = [];
		foreach ( $runtime_config as $key => $value ) {
			if ( ! in_array( $key, self::GLOBAL_FLAGS, true ) ) {
				continue;
			}
			if ( null === $value || false === $value || '' === $value || [] === $value ) {
				continue;
			}
			if ( 'color' === $key && 'auto' === $value ) {
				continue;
			}
			if ( 'context' === $key && 'auto' === $value ) {
				continue;
			}

			$flags[] = $key;
		}

		sort( $flags );

		return array_values( array_unique( $flags ) );
	}

	/**
	 * Sanitize the `--format` value using a strict allowlist.
	 *
	 * @param array<string, mixed> $assoc_args Command associative arguments.
	 * @return string|null
	 */
	public static function sanitize_output_format( array $assoc_args ): ?string {
		if ( ! isset( $assoc_args['format'] ) || ! is_string( $assoc_args['format'] ) ) {
			return null;
		}

		$value = strtolower( trim( $assoc_args['format'] ) );
		return in_array( $value, self::SAFE_OUTPUT_FORMATS, true ) ? $value : null;
	}

	/**
	 * Sanitize WP-CLI `--context` value.
	 *
	 * @param mixed $context Raw context config value.
	 * @return string
	 */
	public static function sanitize_context( $context ): string {
		if ( ! is_string( $context ) || '' === trim( $context ) ) {
			return 'auto';
		}

		$value = strtolower( trim( $context ) );
		return in_array( $value, self::SAFE_CONTEXTS, true ) ? $value : 'custom';
	}

	/**
	 * Sanitize failure category enum.
	 *
	 * @param string $category Raw failure category.
	 * @return string
	 */
	public static function sanitize_failure_category( string $category ): string {
		$lower = strtolower( trim( $category ) );
		return in_array( $lower, self::FAILURE_CATEGORIES, true ) ? $lower : 'command_error';
	}

	/**
	 * Extract only the allowlisted remote scheme from `--ssh` (stripping hosts, users, and paths).
	 *
	 * @param string|null $ssh_config Raw `--ssh` value.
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
			if ( in_array( $prefix, self::SAFE_REMOTE_SCHEMES, true ) ) {
				return $prefix;
			}
		}

		return 'ssh';
	}

	/**
	 * Convert an active plugin count into a coarse non-identifying bucket.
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
	 * Convert a multisite blog count into a coarse non-identifying bucket.
	 *
	 * @param int $count Number of sites.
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
	 * Sanitize a software version string to numeric `major.minor(.patch)` (stripping distro suffixes).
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
	 * Extract `major.minor` from a version string.
	 *
	 * @param string $version Raw or sanitized version string.
	 * @return string
	 */
	public static function extract_minor_version( string $version ): string {
		return 1 === preg_match( '/^(\d+\.\d+)/', trim( $version ), $matches ) ? $matches[1] : 'unknown';
	}

	/**
	 * Sanitize a shell path to its executable basename only (no directory paths).
	 *
	 * @param mixed $shell Raw SHELL / ComSpec env var.
	 * @return string
	 */
	public static function sanitize_shell( $shell ): string {
		if ( ! is_string( $shell ) || '' === trim( $shell ) ) {
			return 'unknown';
		}

		$base = strtolower( basename( str_replace( '\\', '/', trim( $shell ) ) ) );
		$base = (string) preg_replace( '/\.exe$/', '', $base );

		return 1 === preg_match( '/^[a-z0-9._-]{1,24}$/', $base ) ? $base : 'unknown';
	}

	/**
	 * Sanitize `memory_limit` ini value to a normalized token (e.g. "512M", "-1").
	 *
	 * @param mixed $memory_limit Raw ini_get('memory_limit') value.
	 * @return string
	 */
	public static function sanitize_memory_limit( $memory_limit ): string {
		if ( ! is_string( $memory_limit ) && ! is_int( $memory_limit ) ) {
			return 'unknown';
		}

		$trimmed = strtoupper( trim( (string) $memory_limit ) );
		if ( '-1' === $trimmed ) {
			return '-1';
		}

		return 1 === preg_match( '/^\d+[KMG]?$/', $trimmed ) ? $trimmed : 'unknown';
	}

	/**
	 * Sanitize a WordPress locale string (e.g. `en_US`, `de_DE_formal`).
	 *
	 * @param string|null $locale Raw locale string.
	 * @return string|null
	 */
	public static function sanitize_locale( ?string $locale ): ?string {
		if ( null === $locale || '' === trim( $locale ) ) {
			return null;
		}

		$trimmed = trim( $locale );
		return 1 === preg_match( '/^[a-z]{2,3}(?:_[A-Z]{2})?(?:_[a-zA-Z0-9]{2,12})?$/', $trimmed ) ? $trimmed : null;
	}

	/**
	 * Sanitize operator-configured OpenTelemetry resource attributes.
	 *
	 * @param array<string, string> $attributes Raw key-value attributes.
	 * @return array<string, string>
	 */
	public static function sanitize_resource_attributes( array $attributes ): array {
		$sanitized = [];

		foreach ( $attributes as $raw_key => $raw_value ) {
			if ( count( $sanitized ) >= self::MAX_RESOURCE_ATTRIBUTE_COUNT ) {
				break;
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

			$value = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $raw_value ) );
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
		}

		return $sanitized;
	}

	/**
	 * Mask a secret value for terminal display (e.g. `wp telemetry status`).
	 *
	 * @param string $secret Raw secret string.
	 * @return string
	 */
	public static function mask_secret( string $secret ): string {
		$trimmed = trim( $secret );
		if ( '' === $trimmed ) {
			return '(not set)';
		}
		if ( strlen( $trimmed ) <= 8 ) {
			return str_repeat( '*', strlen( $trimmed ) );
		}

		return substr( $trimmed, 0, 4 ) . '********' . substr( $trimmed, -4 );
	}

	/**
	 * Heuristic check to drop sensitive key/header names (tokens, secrets, passwords, PII).
	 *
	 * @param string $key Normalized key name.
	 * @return bool
	 */
	public static function looks_sensitive_key( string $key ): bool {
		$lower = strtolower( $key );
		foreach ( [ 'pass', 'pwd', 'secret', 'token', 'key', 'auth', 'cred', 'salt', 'cookie', 'session', 'email', 'user' ] as $pattern ) {
			if ( false !== strpos( $lower, $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Strip unsafe characters from command tokens and cap depth to 4 tokens.
	 *
	 * @param string $command_path Normalized command path.
	 * @return string
	 */
	private static function clean_command_tokens( string $command_path ): string {
		$tokens = [];
		foreach ( explode( ' ', $command_path ) as $token ) {
			$clean = (string) preg_replace( '/[^a-z0-9_-]/', '', $token );
			if ( '' !== $clean ) {
				$tokens[] = substr( $clean, 0, 40 );
			}
			if ( count( $tokens ) >= 4 ) {
				break;
			}
		}

		return implode( ' ', $tokens );
	}

	/**
	 * Truncate a valid UTF-8 string to at most `$max_bytes` bytes without splitting multibyte characters.
	 *
	 * @param string $value     Valid UTF-8 string.
	 * @param int    $max_bytes Maximum allowed byte length.
	 * @return string
	 */
	private static function truncate_utf8_bytes( string $value, int $max_bytes ): string {
		if ( strlen( $value ) <= $max_bytes ) {
			return $value;
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $value, 0, $max_bytes, 'UTF-8' );
		}

		$cut = substr( $value, 0, $max_bytes );
		while ( '' !== $cut && 1 !== preg_match( '//u', $cut ) ) {
			$cut = substr( $cut, 0, -1 );
		}

		return $cut;
	}
}
