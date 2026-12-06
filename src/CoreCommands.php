<?php
/**
 * Registry of core WP-CLI commands and safe parameter metadata.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

/**
 * Authoritative metadata for bundled WP-CLI commands and safe global flags.
 */
final class CoreCommands {

	/**
	 * Top-level commands bundled with WP-CLI core, wp-cli-bundle, and official packages.
	 *
	 * @var array<int, string>
	 */
	public const CORE_ROOT_COMMANDS = [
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
		'dist-archive',
		'doctor',
		'embed',
		'eval',
		'eval-file',
		'export',
		'find',
		'help',
		'i18n',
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
		'profile',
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
	 * Determine whether a command path belongs to core/official WP-CLI commands.
	 *
	 * @param string $command_path Resolved canonical command path (e.g. "plugin install").
	 * @return bool
	 */
	public static function is_core_command( string $command_path ): bool {
		$root = self::extract_root_command( $command_path );

		return in_array( $root, self::CORE_ROOT_COMMANDS, true );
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
