<?php
/**
 * Runtime command origin and metadata inspector.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry;

use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;
use WP_CLI\Dispatcher\CompositeCommand;
use WP_CLI\Dispatcher\Subcommand;
use WP_CLI\DocParser;

/**
 * Classifies WP-CLI command origin (`bundled`, `official_package`, `custom`) using
 * `CompositeCommand::is_bundled()` / `get_source_file()` (with a reflection fallback
 * for WP-CLI 3.0.1) and inspects deprecated flags.
 */
final class CommandInspector {

	public const ORIGIN_BUNDLED          = 'bundled';
	public const ORIGIN_OFFICIAL_PACKAGE = 'official_package';
	public const ORIGIN_CUSTOM           = 'custom';

	/**
	 * Command paths excluded from telemetry tracking.
	 *
	 * @var array<int, string>
	 */
	private const EXCLUDED_COMMANDS = [
		'telemetry',
		'cli completions',
	];

	/**
	 * Check whether an origin represents an official WP-CLI command (bundled or official package).
	 *
	 * @param string $origin Command origin constant.
	 * @return bool
	 */
	public static function is_official_origin( string $origin ): bool {
		return self::ORIGIN_BUNDLED === $origin || self::ORIGIN_OFFICIAL_PACKAGE === $origin;
	}

	/**
	 * Check whether a command path should never be tracked by telemetry.
	 *
	 * @param string $command_path Canonical command path.
	 * @return bool
	 */
	public static function is_excluded_command( string $command_path ): bool {
		$normalized = strtolower( trim( $command_path ) );
		foreach ( self::EXCLUDED_COMMANDS as $excluded ) {
			if ( $normalized === $excluded || 0 === strpos( $normalized, $excluded . ' ' ) ) {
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

		return explode( ' ', $trimmed, 2 )[0];
	}

	/**
	 * Inspect a resolved WP-CLI command object and determine its origin, package, and deprecation.
	 *
	 * @param CompositeCommand|null $command     Resolved WP-CLI Subcommand or CompositeCommand.
	 * @param string|null           $wp_cli_root Optional WP_CLI_ROOT override (for testing).
	 * @return array{origin: string, package: string|null, is_deprecated: bool}
	 */
	public static function inspect( ?CompositeCommand $command, ?string $wp_cli_root = null ): array {
		if ( null === $command ) {
			return [
				'origin'        => self::ORIGIN_CUSTOM,
				'package'       => null,
				'is_deprecated' => false,
			];
		}

		$docparser     = $command->get_docparser();
		$is_deprecated = $docparser instanceof DocParser && $docparser->has_tag( 'deprecated' );
		$source_file   = self::extract_source_file( $command );

		$framework_bundled = null;
		if ( null === $wp_cli_root && method_exists( $command, 'is_bundled' ) ) {
			$framework_bundled = (bool) $command->is_bundled();
		}

		$classification = self::classify_source_file( $source_file, $wp_cli_root, $framework_bundled );

		if ( null === $source_file && true !== $framework_bundled && ! $command instanceof Subcommand ) {
			$best_official = null;
			foreach ( $command->get_subcommands() as $subcommand ) {
				$child = self::inspect( $subcommand, $wp_cli_root );
				if ( self::ORIGIN_BUNDLED === $child['origin'] ) {
					$classification = [
						'origin'  => $child['origin'],
						'package' => $child['package'],
					];
					break;
				}
				if ( null === $best_official && self::ORIGIN_OFFICIAL_PACKAGE === $child['origin'] ) {
					$best_official = [
						'origin'  => $child['origin'],
						'package' => $child['package'],
					];
				}
			}
			if ( self::ORIGIN_BUNDLED !== $classification['origin'] && null !== $best_official ) {
				$classification = $best_official;
			}
		}

		return [
			'origin'        => $classification['origin'],
			'package'       => $classification['package'],
			'is_deprecated' => $is_deprecated,
		];
	}

	/**
	 * Classify a command's source file path into `bundled`, `official_package`, or `custom`.
	 *
	 * @param string|null $source_file       Absolute path to the declaring PHP file.
	 * @param string|null $wp_cli_root       Optional WP_CLI_ROOT override.
	 * @param bool|null   $framework_bundled Optional `CompositeCommand::is_bundled()` result.
	 * @return array{origin: string, package: string|null}
	 */
	public static function classify_source_file(
		?string $source_file,
		?string $wp_cli_root = null,
		?bool $framework_bundled = null
	): array {
		if ( null === $source_file || '' === $source_file ) {
			return [
				'origin'  => true === $framework_bundled ? self::ORIGIN_BUNDLED : self::ORIGIN_CUSTOM,
				'package' => true === $framework_bundled ? 'wp-cli/wp-cli' : null,
			];
		}

		$root = $wp_cli_root;
		if ( null === $root && defined( 'WP_CLI_ROOT' ) && is_string( WP_CLI_ROOT ) ) {
			$root = WP_CLI_ROOT;
		}

		$file = self::normalize_path( $source_file );
		$root = null !== $root ? rtrim( self::normalize_path( $root ), '/' ) : null;

		$package = null;
		if ( 1 === preg_match( '#/vendor/(wp-cli/[a-z0-9][a-z0-9_-]*)/#i', $file, $matches ) ) {
			$package = strtolower( $matches[1] );
		} elseif ( null !== $root && 0 === strpos( $file, $root . '/' ) ) {
			$package = 'wp-cli/wp-cli';
		}

		$is_bundled = $framework_bundled ?? self::is_bundled_path( $file, $root );
		if ( $is_bundled ) {
			return [
				'origin'  => self::ORIGIN_BUNDLED,
				'package' => $package ?? 'wp-cli/wp-cli',
			];
		}

		if ( null !== $package ) {
			return [
				'origin'  => self::ORIGIN_OFFICIAL_PACKAGE,
				'package' => $package,
			];
		}

		return [
			'origin'  => self::ORIGIN_CUSTOM,
			'package' => null,
		];
	}

	/**
	 * Detect deprecated associative flags used in the current invocation.
	 *
	 * @param Subcommand|null      $subcommand Resolved subcommand.
	 * @param array<string, mixed> $assoc_args Passed associative arguments.
	 * @return array<int, string>
	 */
	public static function detect_deprecated_flags( ?Subcommand $subcommand, array $assoc_args ): array {
		if ( null === $subcommand || [] === $assoc_args ) {
			return [];
		}

		$synopsis  = (string) $subcommand->get_synopsis();
		$docparser = $subcommand->get_docparser();
		if ( '' === $synopsis || ! $docparser instanceof DocParser ) {
			return [];
		}

		try {
			$deprecated_map = DocParser::get_deprecated_assoc_args( $synopsis, $docparser );
		} catch ( \Throwable $e ) {
			return [];
		}

		if ( ! is_array( $deprecated_map ) || [] === $deprecated_map ) {
			return [];
		}

		$used = [];
		foreach ( array_keys( $assoc_args ) as $flag ) {
			if ( isset( $deprecated_map[ $flag ] ) ) {
				$used[] = (string) $flag;
			}
		}

		sort( $used );

		return array_values( array_unique( $used ) );
	}

	/**
	 * Extract the declaring PHP source file for a command object.
	 *
	 * @param CompositeCommand $command WP-CLI command object.
	 * @return string|null
	 */
	public static function extract_source_file( CompositeCommand $command ): ?string {
		if ( method_exists( $command, 'get_source_file' ) ) {
			$file = $command->get_source_file();
			if ( is_string( $file ) && '' !== $file ) {
				return $file;
			}
		}

		if ( ! $command instanceof Subcommand ) {
			return null;
		}

		try {
			$prop = new ReflectionProperty( Subcommand::class, 'when_invoked' );
			if ( PHP_VERSION_ID < 80100 ) {
				$prop->setAccessible( true );
			}

			$when_invoked = $prop->getValue( $command );
			if ( ! $when_invoked instanceof \Closure ) {
				return null;
			}

			$rf   = new ReflectionFunction( $when_invoked );
			$vars = $rf->getStaticVariables();
			if ( ! array_key_exists( 'callable', $vars ) ) {
				$filename = $rf->getFileName();
				return false !== $filename ? $filename : null;
			}

			$callable = $vars['callable'];
			if ( is_array( $callable ) && isset( $callable[0] ) && ( is_object( $callable[0] ) || ( is_string( $callable[0] ) && class_exists( $callable[0] ) ) ) ) {
				$filename = ( new ReflectionClass( $callable[0] ) )->getFileName();
				return false !== $filename ? $filename : null;
			}

			if ( $callable instanceof \Closure || ( is_string( $callable ) && function_exists( $callable ) ) ) {
				$filename = ( new ReflectionFunction( $callable ) )->getFileName();
				return false !== $filename ? $filename : null;
			}
		} catch ( \Throwable $e ) {
			return null;
		}

		return null;
	}

	/**
	 * Check whether a normalized source file lives inside WP_CLI_ROOT or the active WP-CLI Phar.
	 *
	 * @param string      $file Normalized source file path.
	 * @param string|null $root Normalized WP_CLI_ROOT path.
	 * @return bool
	 */
	private static function is_bundled_path( string $file, ?string $root ): bool {
		if ( null === $root || '' === $root ) {
			return false;
		}

		if ( 0 === strpos( $file, $root . '/' ) ) {
			return true;
		}

		if ( 0 === stripos( $root, 'phar://' ) && 0 === stripos( $file, 'phar://' ) ) {
			$marker_pos = strpos( $root, '/vendor/wp-cli/wp-cli' );
			if ( false !== $marker_pos ) {
				return 0 === strpos( $file, substr( $root, 0, $marker_pos ) . '/' );
			}
		}

		return false;
	}

	/**
	 * Normalize path separators and resolve symlinks for local files.
	 *
	 * @param string $path File or directory path.
	 * @return string
	 */
	private static function normalize_path( string $path ): string {
		if ( 0 !== stripos( $path, 'phar://' ) ) {
			$resolved = realpath( $path );
			if ( false !== $resolved ) {
				$path = $resolved;
			}
		}

		return str_replace( '\\', '/', $path );
	}
}
