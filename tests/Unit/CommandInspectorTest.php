<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use WP_CLI\Dispatcher\CompositeCommand;
use WP_CLI\Telemetry\CommandInspector;
use WP_CLI\Tests\TestCase;

final class CommandInspectorTest extends TestCase {

	public function test_classifies_phar_bundled_official_package_and_custom_commands(): void {
		$phar_root = 'phar:///usr/local/bin/wp/vendor/wp-cli/wp-cli';

		$bundled_core = CommandInspector::classify_source_file(
			'phar:///usr/local/bin/wp/vendor/wp-cli/wp-cli/php/commands/src/CLI_Command.php',
			$phar_root
		);
		$this->assertSame( CommandInspector::ORIGIN_BUNDLED, $bundled_core['origin'] );
		$this->assertSame( 'wp-cli/wp-cli', $bundled_core['package'] );

		$bundled_entity = CommandInspector::classify_source_file(
			'phar:///usr/local/bin/wp/vendor/wp-cli/entity-command/src/Post_Command.php',
			$phar_root
		);
		$this->assertSame( CommandInspector::ORIGIN_BUNDLED, $bundled_entity['origin'] );
		$this->assertSame( 'wp-cli/entity-command', $bundled_entity['package'] );

		$official_pkg = CommandInspector::classify_source_file(
			'/home/user/.wp-cli/packages/vendor/wp-cli/doctor-command/src/Doctor_Command.php',
			$phar_root
		);
		$this->assertSame( CommandInspector::ORIGIN_OFFICIAL_PACKAGE, $official_pkg['origin'] );
		$this->assertSame( 'wp-cli/doctor-command', $official_pkg['package'] );

		$plugin_cmd = CommandInspector::classify_source_file(
			'/var/www/html/wp-content/plugins/my-agency-plugin/cli/class-custom-post-subcommand.php',
			$phar_root
		);
		$this->assertSame( CommandInspector::ORIGIN_CUSTOM, $plugin_cmd['origin'] );
		$this->assertNull( $plugin_cmd['package'] );

		$other_phar = CommandInspector::classify_source_file(
			'phar:///tmp/evil-plugin.phar/src/Command.php',
			$phar_root
		);
		$this->assertSame( CommandInspector::ORIGIN_CUSTOM, $other_phar['origin'] );
		$this->assertNull( $other_phar['package'] );
	}

	public function test_honors_native_framework_is_bundled_flag_when_provided(): void {
		$forced_bundled = CommandInspector::classify_source_file(
			'/var/www/site/vendor/wp-cli/core-command/src/Core_Command.php',
			'/var/www/site/vendor/wp-cli/wp-cli',
			true
		);
		$this->assertSame( CommandInspector::ORIGIN_BUNDLED, $forced_bundled['origin'] );
		$this->assertSame( 'wp-cli/core-command', $forced_bundled['package'] );

		$forced_not_bundled = CommandInspector::classify_source_file(
			'/home/user/.wp-cli/packages/vendor/wp-cli/doctor-command/src/Doctor_Command.php',
			'/var/www/site/vendor/wp-cli/wp-cli',
			false
		);
		$this->assertSame( CommandInspector::ORIGIN_OFFICIAL_PACKAGE, $forced_not_bundled['origin'] );
		$this->assertSame( 'wp-cli/doctor-command', $forced_not_bundled['package'] );
	}

	public function test_unattributed_composite_command_defaults_to_custom(): void {
		$root      = new \WP_CLI\Dispatcher\RootCommand();
		$composite = new CompositeCommand( $root, 'plugin', new \WP_CLI\DocParser( '' ) );

		$info = CommandInspector::inspect( $composite );
		$this->assertSame( CommandInspector::ORIGIN_CUSTOM, $info['origin'] );
		$this->assertNull( $info['package'] );
	}

	public function test_excluded_commands_and_root_extraction(): void {
		$this->assertTrue( CommandInspector::is_excluded_command( 'telemetry' ) );
		$this->assertTrue( CommandInspector::is_excluded_command( 'telemetry status' ) );
		$this->assertTrue( CommandInspector::is_excluded_command( 'cli completions' ) );
		$this->assertFalse( CommandInspector::is_excluded_command( 'cli info' ) );
		$this->assertFalse( CommandInspector::is_excluded_command( 'plugin list' ) );

		$this->assertSame( 'plugin', CommandInspector::extract_root_command( 'plugin install' ) );
		$this->assertSame( 'eval', CommandInspector::extract_root_command( 'eval' ) );
		$this->assertSame( '', CommandInspector::extract_root_command( '   ' ) );
	}
}
