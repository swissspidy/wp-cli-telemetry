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
 * Inspects WP-CLI command objects to classify origin (`bundled`, `official_package`, `custom`),
 * resolve official `wp-cli/*` package attribution, and detect deprecation / alias usage.
 *
 * Uses `CompositeCommand::is_bundled()` and `CompositeCommand::get_source_file()` when provided
 * by WP-CLI core, with a reflection fallback for WP-CLI 3.0.x.
 */
final class CommandInspector {

	/**
	 * Cache of bundled package directory prefixes per Composer vendor directory.
	 *
	 * @var array<string, array<int, string>>
	 */
	private static array $bundled_package_prefixes = [];

	/**
	 * Inspect a resolved WP-CLI command object and determine its origin and official package name.
	 *
	 * @param CompositeCommand|null $command     Resolved WP-CLI Subcommand or CompositeCommand.
	 * @param string|null           $wp_cli_root Optional WP_CLI_ROOT override (for testing).
	 * @return array{origin: string, package: string|null, is_deprecated: bool}
	 */
	public static function inspect( ?CompositeCommand $command, ?string $wp_cli_root = null ): array {
		if ( null === $command ) {
			return [
				'origin'        => CoreCommands::ORIGIN_CUSTOM,
				'package'       => null,
				'is_deprecated' => false,
			];
		}

		$is_deprecated = false;
		$docparser     = $command->get_docparser();
		if ( $docparser instanceof DocParser && $docparser->has_tag( 'deprecated' ) ) {
			$is_deprecated = true;
		}

		$source_file = self::extract_source_file( $command );

		// Prefer the native WP-CLI framework API when available.
		$framework_bundled = null;
		if ( null === $wp_cli_root && method_exists( $command, 'is_bundled' ) ) {
			$framework_bundled = (bool) $command->is_bundled();
		}

		if ( null === $source_file && null === $framework_bundled && ! $command instanceof Subcommand ) {
			return self::inspect_composite_fallback( $command, $is_deprecated, $wp_cli_root );
		}

		$classification = self::classify_source_file( $source_file, $wp_cli_root, $framework_bundled );

		return [
			'origin'        => $classification['origin'],
			'package'       => $classification['package'],
			'is_deprecated' => $is_deprecated,
		];
	}

	/**
	 * Infer origin for a CompositeCommand on WP-CLI versions without `is_bundled()`
	 * by inspecting its registered subcommands (preferring `bundled` > `official_package` > `custom`).
	 *
	 * @param CompositeCommand $command       Composite command instance.
	 * @param bool             $is_deprecated Whether the composite command itself is deprecated.
	 * @param string|null      $wp_cli_root   Optional WP_CLI_ROOT override.
	 * @return array{origin: string, package: string|null, is_deprecated: bool}
	 */
	private static function inspect_composite_fallback(
		CompositeCommand $command,
		bool $is_deprecated,
		?string $wp_cli_root
	): array {
		$subcommands        = $command->get_subcommands();
		$best_origin        = null;
		$best_pkg           = null;
		$inspected_children = 0;

		if ( is_array( $subcommands ) ) {
			foreach ( $subcommands as $subcommand ) {
				if ( ! $subcommand instanceof CompositeCommand ) {
					continue;
				}

				++$inspected_children;
				$child = self::inspect( $subcommand, $wp_cli_root );
				if ( CoreCommands::ORIGIN_BUNDLED === $child['origin'] ) {
					return [
						'origin'        => CoreCommands::ORIGIN_BUNDLED,
						'package'       => $child['package'],
						'is_deprecated' => $is_deprecated,
					];
				}

				if ( CoreCommands::ORIGIN_OFFICIAL_PACKAGE === $child['origin'] && null === $best_origin ) {
					$best_origin = $child['origin'];
					$best_pkg    = $child['package'];
				}
			}
		}

		if ( null !== $best_origin ) {
			return [
				'origin'        => $best_origin,
				'package'       => $best_pkg,
				'is_deprecated' => $is_deprecated,
			];
		}

		if ( $inspected_children > 0 ) {
			return [
				'origin'        => CoreCommands::ORIGIN_CUSTOM,
				'package'       => null,
				'is_deprecated' => $is_deprecated,
			];
		}

		$full_path = self::resolve_command_path( $command );
		if ( '' === $full_path || str_contains( $full_path, ' ' ) ) {
			return [
				'origin'        => CoreCommands::ORIGIN_CUSTOM,
				'package'       => null,
				'is_deprecated' => $is_deprecated,
			];
		}

		$fallback_origin = CoreCommands::fallback_origin( $full_path );

		return [
			'origin'        => $fallback_origin,
			'package'       => CoreCommands::ORIGIN_BUNDLED === $fallback_origin ? 'wp-cli/wp-cli' : null,
			'is_deprecated' => $is_deprecated,
		];
	}

	/**
	 * Build the full command path below the root command by walking `get_parent()`.
	 *
	 * @param CompositeCommand $command WP-CLI command object.
	 * @return string Space-separated command path (e.g. "agency plugin"), excluding root "wp".
	 */
	private static function resolve_command_path( CompositeCommand $command ): string {
		$segments = [];
		$current  = $command;

		while ( true ) {
			$parent = $current->get_parent();
			if ( ! $parent instanceof CompositeCommand ) {
				break;
			}

			$segments[] = $current->get_name();
			$current    = $parent;
		}

		return implode( ' ', array_reverse( $segments ) );
	}

	/**
	 * Classify a command's source file path into `bundled`, `official_package`, or `custom`
	 * plus an optional `wp-cli/*` package identifier.
	 *
	 * @param string|null $source_file       Absolute path to the declaring PHP file.
	 * @param string|null $wp_cli_root       Optional WP_CLI_ROOT override.
	 * @param bool|null   $framework_bundled Optional pre-computed `CompositeCommand::is_bundled()` result.
	 * @return array{origin: string, package: string|null}
	 */
	public static function classify_source_file(
		?string $source_file,
		?string $wp_cli_root = null,
		?bool $framework_bundled = null
	): array {
		if ( null === $source_file || '' === $source_file ) {
			return [
				'origin'  => true === $framework_bundled ? CoreCommands::ORIGIN_BUNDLED : CoreCommands::ORIGIN_CUSTOM,
				'package' => true === $framework_bundled ? 'wp-cli/wp-cli' : null,
			];
		}

		$root = $wp_cli_root;
		if ( null === $root && defined( 'WP_CLI_ROOT' ) && is_string( WP_CLI_ROOT ) ) {
			$root = WP_CLI_ROOT;
		}

		$normalized_file = self::normalize_path( $source_file );
		$normalized_root = null !== $root ? rtrim( self::normalize_path( $root ), '/' ) : null;
		$package         = self::extract_official_package_name( $normalized_file, $normalized_root );

		$is_bundled = $framework_bundled ?? self::is_bundled_path( $normalized_file, $normalized_root );

		if ( $is_bundled ) {
			return [
				'origin'  => CoreCommands::ORIGIN_BUNDLED,
				'package' => $package ?? 'wp-cli/wp-cli',
			];
		}

		if ( null !== $package ) {
			return [
				'origin'  => CoreCommands::ORIGIN_OFFICIAL_PACKAGE,
				'package' => $package,
			];
		}

		return [
			'origin'  => CoreCommands::ORIGIN_CUSTOM,
			'package' => null,
		];
	}

	/**
	 * Detect deprecated associative flags used in the current invocation.
	 *
	 * @param Subcommand|null      $subcommand Resolved subcommand.
	 * @param array<string, mixed> $assoc_args Passed associative arguments.
	 * @return array<int, string> Sorted list of deprecated flag names used.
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
		} catch ( \Throwable ) {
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
	 * Clear cached bundled package prefixes (primarily for testing).
	 *
	 * @return void
	 */
	public static function clear_cache(): void {
		self::$bundled_package_prefixes = [];
	}

	/**
	 * Extract the declaring PHP source file for a command object.
	 *
	 * Uses `CompositeCommand::get_source_file()` when available, falling back to
	 * reflection on `Subcommand::$when_invoked` for older WP-CLI versions.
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
				$rc       = new ReflectionClass( $callable[0] );
				$filename = $rc->getFileName();
				return false !== $filename ? $filename : null;
			}

			if ( $callable instanceof \Closure || ( is_string( $callable ) && function_exists( $callable ) ) ) {
				$callable_rf = new ReflectionFunction( $callable );
				$filename    = $callable_rf->getFileName();
				return false !== $filename ? $filename : null;
			}
		} catch ( \Throwable ) {
			return null;
		}

		return null;
	}

	/**
	 * Determine whether a normalized source file belongs to WP-CLI core or wp-cli-bundle.
	 *
	 * @param string      $normalized_file Normalized file path.
	 * @param string|null $normalized_root Normalized WP_CLI_ROOT path.
	 * @return bool
	 */
	private static function is_bundled_path( string $normalized_file, ?string $normalized_root ): bool {
		if ( null === $normalized_root || '' === $normalized_root ) {
			return false;
		}

		// Framework commands directly inside WP_CLI_ROOT (e.g. php/commands/).
		if ( str_starts_with( $normalized_file, $normalized_root . '/' ) ) {
			return true;
		}

		// Phar archive: everything inside the active WP-CLI Phar is bundled.
		if ( 0 === stripos( $normalized_root, 'phar://' ) ) {
			if ( 0 !== stripos( $normalized_file, 'phar://' ) ) {
				return false;
			}

			$marker_pos = strpos( $normalized_root, '/vendor/wp-cli/wp-cli' );
			if ( false !== $marker_pos ) {
				$phar_prefix = substr( $normalized_root, 0, $marker_pos ) . '/';
				return str_starts_with( $normalized_file, $phar_prefix );
			}

			return false;
		}

		// Composer install: check packages required by wp-cli/wp-cli-bundle in the same vendor dir.
		if ( str_ends_with( $normalized_root, '/vendor/wp-cli/wp-cli' ) ) {
			$vendor_dir = substr( $normalized_root, 0, -14 );
			foreach ( self::get_bundled_package_prefixes( $vendor_dir ) as $prefix ) {
				if ( str_starts_with( $normalized_file, $prefix ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Extract an official `wp-cli/<package>` name from a normalized file path if present.
	 *
	 * @param string      $normalized_file Normalized source file path.
	 * @param string|null $normalized_root Normalized WP_CLI_ROOT path.
	 * @return string|null
	 */
	private static function extract_official_package_name( string $normalized_file, ?string $normalized_root ): ?string {
		if ( 1 === preg_match( '#/vendor/(wp-cli/[a-z0-9][a-z0-9_-]*)/#i', $normalized_file, $matches ) ) {
			return strtolower( $matches[1] );
		}

		if ( null !== $normalized_root && str_starts_with( $normalized_file, $normalized_root . '/' ) ) {
			return 'wp-cli/wp-cli';
		}

		return null;
	}

	/**
	 * Read `wp-cli/wp-cli-bundle`'s `composer.json` to get bundled package directory prefixes.
	 *
	 * @param string $vendor_dir Normalized Composer vendor directory.
	 * @return array<int, string>
	 */
	private static function get_bundled_package_prefixes( string $vendor_dir ): array {
		if ( isset( self::$bundled_package_prefixes[ $vendor_dir ] ) ) {
			return self::$bundled_package_prefixes[ $vendor_dir ];
		}

		$prefixes        = [];
		$bundle_composer = $vendor_dir . '/wp-cli/wp-cli-bundle/composer.json';

		if ( is_file( $bundle_composer ) && is_readable( $bundle_composer ) ) {
			$raw = file_get_contents( $bundle_composer );
			if ( false !== $raw ) {
				$decoded = json_decode( $raw, true );
				if ( is_array( $decoded ) && isset( $decoded['require'] ) && is_array( $decoded['require'] ) ) {
					foreach ( array_keys( $decoded['require'] ) as $package ) {
						if ( is_string( $package ) && str_starts_with( $package, 'wp-cli/' ) ) {
							$prefixes[] = $vendor_dir . '/' . $package . '/';
						}
					}
				}
			}
		}

		self::$bundled_package_prefixes[ $vendor_dir ] = $prefixes;

		return $prefixes;
	}

	/**
	 * Normalize path separators and resolve symlinks/`..` for existing local files.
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
