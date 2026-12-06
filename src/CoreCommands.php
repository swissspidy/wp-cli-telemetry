<?php
/**
 * Registry of WP-CLI bundled commands, official packages, and safe parameter metadata.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

/**
 * Authoritative fallback metadata for WP-CLI commands and safe global flags.
 *
 * Subcommand origin detection prefers runtime source-file / `is_bundled()` inspection
 * (via {@see CommandInspector}) and falls back to these lists for remote (`--ssh`) runs
 * where the target command tree is not loaded locally.
 */
final class CoreCommands {

	public const ORIGIN_BUNDLED          = 'bundled';
	public const ORIGIN_OFFICIAL_PACKAGE = 'official_package';
	public const ORIGIN_CUSTOM           = 'custom';

	/**
	 * Top-level commands shipped with WP-CLI core and wp-cli-bundle.
	 *
	 * @var array<int, string>
	 */
	public const BUNDLED_ROOT_COMMANDS = [
		'ability',
		'ai',
		'block',
		'cache',
		'cap',
		'cli',
		'comment',
		'config',
		'core',
		'cron',
		'db',
		'embed',
		'eval',
		'eval-file',
		'export',
		'font',
		'help',
		'i18n',
		'icon',
		'import',
		'language',
		'maintenance-mode',
		'media',
		'menu',
		'network',
		'option',
		'package',
		'plugin',
		'post',
		'post-type',
		'rewrite',
		'role',
		'scaffold',
		'search-replace',
		'server',
		'shell',
		'sidebar',
		'site',
		'site-health',
		'super-admin',
		'taxonomy',
		'term',
		'theme',
		'transient',
		'user',
		'widget',
	];

	/**
	 * Top-level commands provided by official first-party `wp-cli/*` packages
	 * that are installed separately (not in `wp-cli/wp-cli-bundle`).
	 *
	 * @var array<int, string>
	 */
	public const OFFICIAL_PACKAGE_ROOT_COMMANDS = [
		'dist-archive',
		'doctor',
		'find',
		'profile',
	];

	/**
	 * Commands that should never be tracked to avoid noise or recursion.
	 *
	 * @var array<int, string>
	 */
	public const EXCLUDED_COMMANDS = [
		'telemetry',
		'cli completions',
	];

	/**
	 * Standard WP-CLI global parameter names.
	 *
	 * @var array<int, string>
	 */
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

	/**
	 * Allowlisted non-sensitive values for `--format`.
	 *
	 * @var array<int, string>
	 */
	public const SAFE_OUTPUT_FORMATS = [
		'count',
		'csv',
		'ids',
		'json',
		'list',
		'summary',
		'table',
		'yaml',
	];

	/**
	 * Allowlisted non-sensitive values for `--context`.
	 *
	 * @var array<int, string>
	 */
	public const SAFE_CONTEXTS = [
		'admin',
		'auto',
		'cli',
		'frontend',
	];

	/**
	 * Allowlisted remote execution schemes supported by WP-CLI `--ssh`.
	 *
	 * @var array<int, string>
	 */
	public const SAFE_REMOTE_SCHEMES = [
		'docker',
		'docker-compose',
		'docker-compose-run',
		'ssh',
		'vagrant',
	];

	/**
	 * Allowlisted failure categories (never raw error messages).
	 *
	 * @var array<int, string>
	 */
	public const FAILURE_CATEGORIES = [
		'none',
		'unknown_command',
		'invalid_args',
		'wp_not_found',
		'php_fatal',
		'command_error',
	];

	/**
	 * Determine fallback command origin from a command path when runtime command
	 * inspection is unavailable (e.g. remote `--ssh` invocations).
	 *
	 * @param string $command_path Canonical command path.
	 * @return string One of ORIGIN_BUNDLED, ORIGIN_OFFICIAL_PACKAGE, or ORIGIN_CUSTOM.
	 */
	public static function fallback_origin( string $command_path ): string {
		$root = self::extract_root_command( $command_path );

		if ( in_array( $root, self::BUNDLED_ROOT_COMMANDS, true ) ) {
			return self::ORIGIN_BUNDLED;
		}

		if ( in_array( $root, self::OFFICIAL_PACKAGE_ROOT_COMMANDS, true ) ) {
			return self::ORIGIN_OFFICIAL_PACKAGE;
		}

		return self::ORIGIN_CUSTOM;
	}

	/**
	 * Determine whether a command origin represents an official WP-CLI command
	 * (either bundled or from an official `wp-cli/*` package).
	 *
	 * @param string $origin Command origin string.
	 * @return bool
	 */
	public static function is_official_origin( string $origin ): bool {
		return self::ORIGIN_BUNDLED === $origin || self::ORIGIN_OFFICIAL_PACKAGE === $origin;
	}

	/**
	 * Determine whether a command path should be excluded from telemetry tracking.
	 *
	 * @param string $command_path Resolved canonical command path.
	 * @return bool
	 */
	public static function is_excluded_command( string $command_path ): bool {
		$normalized = strtolower( trim( $command_path ) );

		foreach ( self::EXCLUDED_COMMANDS as $excluded ) {
			if ( $normalized === $excluded || str_starts_with( $normalized, $excluded . ' ' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract the root (first token) command from a command path.
	 *
	 * @param string $command_path Canonical command path.
	 * @return string
	 */
	public static function extract_root_command( string $command_path ): string {
		$trimmed = strtolower( trim( $command_path ) );
		if ( '' === $trimmed ) {
			return '';
		}

		$space_pos = strpos( $trimmed, ' ' );
		if ( false === $space_pos ) {
			return $trimmed;
		}

		return substr( $trimmed, 0, $space_pos );
	}
}
