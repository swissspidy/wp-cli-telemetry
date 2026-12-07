<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use WP_CLI\Telemetry\CommandInspector;
use WP_CLI\Telemetry\CoreCommands;
use WP_CLI\Tests\TestCase;

final class CommandInspectorTest extends TestCase {

	/** @var string */
	private $temp_dir = '';

	protected function tear_down(): void {
		CommandInspector::clear_cache();
		if ( '' !== $this->temp_dir && is_dir( $this->temp_dir ) ) {
			$this->remove_directory( $this->temp_dir );
			$this->temp_dir = '';
		}
		parent::tear_down();
	}

	public function test_classifies_phar_bundled_vs_official_package_vs_custom(): void {
		$phar_root = 'phar:///usr/local/bin/wp/vendor/wp-cli/wp-cli';

		$bundled_core = CommandInspector::classify_source_file(
			'phar:///usr/local/bin/wp/vendor/wp-cli/wp-cli/php/commands/src/CLI_Command.php',
			$phar_root
		);
		$this->assertSame( CoreCommands::ORIGIN_BUNDLED, $bundled_core['origin'] );
		$this->assertSame( 'wp-cli/wp-cli', $bundled_core['package'] );

		$bundled_entity = CommandInspector::classify_source_file(
			'phar:///usr/local/bin/wp/vendor/wp-cli/entity-command/src/Post_Command.php',
			$phar_root
		);
		$this->assertSame( CoreCommands::ORIGIN_BUNDLED, $bundled_entity['origin'] );
		$this->assertSame( 'wp-cli/entity-command', $bundled_entity['package'] );

		// Official package installed via `wp package install` lives outside the Phar.
		$official_pkg = CommandInspector::classify_source_file(
			'/home/alice/.wp-cli/packages/vendor/wp-cli/doctor-command/src/Doctor_Command.php',
			$phar_root
		);
		$this->assertSame( CoreCommands::ORIGIN_OFFICIAL_PACKAGE, $official_pkg['origin'] );
		$this->assertSame( 'wp-cli/doctor-command', $official_pkg['package'] );

		// Third-party plugin command (even if registered under `wp post`).
		$plugin_cmd = CommandInspector::classify_source_file(
			'/var/www/html/wp-content/plugins/secret-agency/src/Post_Sync_Command.php',
			$phar_root
		);
		$this->assertSame( CoreCommands::ORIGIN_CUSTOM, $plugin_cmd['origin'] );
		$this->assertNull( $plugin_cmd['package'] );

		// Third-party Phar must never be treated as bundled.
		$other_phar = CommandInspector::classify_source_file(
			'phar:///home/alice/custom-cli.phar/src/Deploy_Command.php',
			$phar_root
		);
		$this->assertSame( CoreCommands::ORIGIN_CUSTOM, $other_phar['origin'] );
		$this->assertNull( $other_phar['package'] );
	}

	public function test_classifies_composer_bundle_vs_separate_official_package(): void {
		$raw_temp_dir = sys_get_temp_dir() . '/wp-cli-inspector-' . bin2hex( random_bytes( 6 ) );
		mkdir( $raw_temp_dir, 0700, true );
		$real_temp_dir  = realpath( $raw_temp_dir );
		$this->temp_dir = false !== $real_temp_dir ? $real_temp_dir : $raw_temp_dir;

		$vendor_dir  = $this->temp_dir . '/vendor';
		$bundle_dir  = $vendor_dir . '/wp-cli/wp-cli-bundle';
		$wp_cli_root = $vendor_dir . '/wp-cli/wp-cli';
		$core_src    = $vendor_dir . '/wp-cli/core-command/src';

		mkdir( $bundle_dir, 0700, true );
		mkdir( $wp_cli_root, 0700, true );
		mkdir( $core_src, 0700, true );

		$core_file = $core_src . '/Core_Command.php';
		file_put_contents( $core_file, "<?php\n" );

		file_put_contents(
			$bundle_dir . '/composer.json',
			(string) json_encode(
				[
					'name'    => 'wp-cli/wp-cli-bundle',
					'require' => [
						'wp-cli/core-command' => '^3',
						'wp-cli/wp-cli'       => '^3',
					],
				]
			)
		);

		$bundled = CommandInspector::classify_source_file(
			$core_file,
			$wp_cli_root
		);
		$this->assertSame( CoreCommands::ORIGIN_BUNDLED, $bundled['origin'] );
		$this->assertSame( 'wp-cli/core-command', $bundled['package'] );

		$official = CommandInspector::classify_source_file(
			$vendor_dir . '/wp-cli/profile-command/src/Profile_Command.php',
			$wp_cli_root
		);
		$this->assertSame( CoreCommands::ORIGIN_OFFICIAL_PACKAGE, $official['origin'] );
		$this->assertSame( 'wp-cli/profile-command', $official['package'] );

		$third_party_pkg = CommandInspector::classify_source_file(
			$vendor_dir . '/acme/wp-cli-deploy/src/Deploy_Command.php',
			$wp_cli_root
		);
		$this->assertSame( CoreCommands::ORIGIN_CUSTOM, $third_party_pkg['origin'] );
		$this->assertNull( $third_party_pkg['package'] );
	}

	public function test_respects_framework_is_bundled_override(): void {
		$forced_bundled = CommandInspector::classify_source_file(
			'/custom/path/vendor/wp-cli/entity-command/src/Post_Command.php',
			'/other/root',
			true
		);
		$this->assertSame( CoreCommands::ORIGIN_BUNDLED, $forced_bundled['origin'] );
		$this->assertSame( 'wp-cli/entity-command', $forced_bundled['package'] );

		$forced_not_bundled = CommandInspector::classify_source_file(
			'/custom/path/vendor/wp-cli/doctor-command/src/Doctor_Command.php',
			'/other/root',
			false
		);
		$this->assertSame( CoreCommands::ORIGIN_OFFICIAL_PACKAGE, $forced_not_bundled['origin'] );
		$this->assertSame( 'wp-cli/doctor-command', $forced_not_bundled['package'] );
	}

	public function test_nested_custom_composite_with_core_local_name_is_classified_as_custom(): void {
		$root   = new \WP_CLI\Dispatcher\RootCommand();
		$agency = new \WP_CLI\Dispatcher\CompositeCommand( $root, 'agency', new \WP_CLI\DocParser( '' ) );
		$plugin = new \WP_CLI\Dispatcher\CompositeCommand( $agency, 'plugin', new \WP_CLI\DocParser( '' ) );

		$info = CommandInspector::inspect( $plugin );
		$this->assertSame( CoreCommands::ORIGIN_CUSTOM, $info['origin'] );
		$this->assertNull( $info['package'] );

		// Custom composite nested under a bundled root (`wp plugin agency`) must also remain custom.
		$core_plugin   = new \WP_CLI\Dispatcher\CompositeCommand( $root, 'plugin', new \WP_CLI\DocParser( '' ) );
		$plugin_agency = new \WP_CLI\Dispatcher\CompositeCommand( $core_plugin, 'agency', new \WP_CLI\DocParser( '' ) );
		$custom_sub    = new \WP_CLI\Dispatcher\Subcommand(
			$plugin_agency,
			'deploy',
			new \WP_CLI\DocParser( '' ),
			static function (): void {}
		);
		$plugin_agency->add_subcommand( 'deploy', $custom_sub );

		$nested_info = CommandInspector::inspect( $plugin_agency );
		$this->assertSame( CoreCommands::ORIGIN_CUSTOM, $nested_info['origin'] );
		$this->assertNull( $nested_info['package'] );
	}

	private function remove_directory( string $dir ): void {
		$items = scandir( $dir );
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $dir . '/' . $item;
				if ( is_dir( $path ) ) {
					$this->remove_directory( $path );
				} else {
					unlink( $path );
				}
			}
		}
		rmdir( $dir );
	}
}
