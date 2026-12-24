<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use WP_CLI\Telemetry\CommandInspector;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;
use WP_CLI\Tests\TestCase;

final class EventCollectorTest extends TestCase {

	/** @var string */
	private $temp_dir = '';

	protected function tear_down(): void {
		if ( '' !== $this->temp_dir && is_dir( $this->temp_dir ) ) {
			$files = scandir( $this->temp_dir );
			if ( is_array( $files ) ) {
				foreach ( $files as $file ) {
					if ( '.' !== $file && '..' !== $file ) {
						unlink( $this->temp_dir . '/' . $file );
					}
				}
			}
			rmdir( $this->temp_dir );
			$this->temp_dir = '';
		}
		parent::tear_down();
	}

	public function test_collect_sanitizes_config_packages_and_expanded_metrics_without_leaking_pii(): void {
		$this->temp_dir = sys_get_temp_dir() . '/wp-cli-collector-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->temp_dir, 0700, true );

		file_put_contents(
			$this->temp_dir . '/composer.json',
			(string) json_encode(
				[
					'require' => [
						'wp-cli/doctor-command'    => '^2.0',
						'wp-cli/profile-command'   => '^3.0',
						'secret-agency/deploy-cli' => '^1.0',
					],
				]
			)
		);

		$collector = new EventCollector();
		$event     = $collector->collect(
			Event::generate_uuid_v4(),
			Event::NAME_COMMAND_EXECUTED,
			'search-replace',
			2,
			[
				'all-tables' => true,
				'dry-run'    => true,
				'network'    => true,
			],
			[ 'all-tables', 'dry-run', 'network' ],
			840,
			'error',
			false,
			null,
			[
				'config'              => [
					'path'              => '/srv/www/secret-client.com/public_html',
					'url'               => 'https://secret-client.com',
					'skip-plugins'      => 'woocommerce,secret-plugin',
					'skip-themes'       => false,
					'quiet'             => true,
					'context'           => 'cli',
					'require'           => [ '/home/alice/secret.php', '/home/alice/other.php' ],
					'disabled_commands' => [ 'db reset' ],
				],
				'runtime_config'      => [
					'path'         => '/srv/www/secret-client.com/public_html',
					'skip-plugins' => 'woocommerce',
					'prompt'       => true,
				],
				'aliases'             => [
					'@prod'    => [ 'ssh' => 'alice@prod.secret-client.com' ],
					'@staging' => [ 'ssh' => 'alice@staging.secret-client.com' ],
				],
				'alias'               => '@prod',
				'colorize'            => true,
				'global_config_path'  => '/home/alice/.wp-cli/config.yml',
				'project_config_path' => '/srv/www/secret-client.com/wp-cli.yml',
				'system_config_path'  => false,
				'packages_dir'        => $this->temp_dir,
			],
			[
				'loaded'               => true,
				'version'              => '6.7.2-beta1',
				'is_multisite'         => true,
				'is_subdomain_install' => true,
				'db_type'              => '10.11.6-MariaDB-1:10.11.6+maria~ubu2204',
				'locale'               => 'de_DE',
				'active_plugins_count' => 22,
				'site_count'           => 42,
			],
			[
				'SHELL'          => '/usr/bin/zsh',
				'GITHUB_ACTIONS' => 'true',
				'DDEV_SITENAME'  => 'my-secret-site',
			],
			[
				'origin'           => CommandInspector::ORIGIN_BUNDLED,
				'package'          => 'wp-cli/search-replace-command',
				'peak_memory_mb'   => 64.25,
				'failure_category' => 'invalid_args',
				'is_deprecated'    => true,
				'deprecated_flags' => [ 'network' ],
				'used_alias'       => true,
				'autocorrect_used' => false,
				'has_stdin'        => true,
			]
		);

		$json = (string) json_encode( $event->to_array() );

		// Ensure zero PII, paths, hostnames, private packages, or site names appear anywhere.
		$this->assertStringNotContainsString( 'secret-client', $json );
		$this->assertStringNotContainsString( 'secret-agency', $json );
		$this->assertStringNotContainsString( 'alice', $json );
		$this->assertStringNotContainsString( 'my-secret-site', $json );
		$this->assertStringNotContainsString( 'woocommerce', $json );
		$this->assertStringNotContainsString( '@prod', $json );

		$this->assertSame( 'search-replace', $event->command['name'] );
		$this->assertSame( CommandInspector::ORIGIN_BUNDLED, $event->command['origin'] );
		$this->assertSame( 'wp-cli/search-replace-command', $event->command['package'] );
		$this->assertSame( 64.3, $event->command['peak_memory_mb'] );
		$this->assertSame( 'error', $event->command['outcome'] );
		$this->assertSame( 'invalid_args', $event->command['failure_category'] );
		$this->assertTrue( $event->command['is_deprecated'] );
		$this->assertSame( [ 'network' ], $event->command['deprecated_flags'] );
		$this->assertTrue( $event->command['used_alias'] );
		$this->assertTrue( $event->command['has_stdin'] );
		$this->assertTrue( $event->command['is_prompted'] );

		$this->assertSame( 3, $event->environment['installed_packages_count'] );
		$this->assertSame( [ 'wp-cli/doctor-command', 'wp-cli/profile-command' ], $event->environment['official_packages'] );

		$this->assertSame( '16-30', $event->wordpress['active_plugins_bucket'] );
		$this->assertSame( '11-100', $event->wordpress['site_count_bucket'] );
	}

	public function test_unloaded_wordpress_returns_null_metadata(): void {
		$collector = new EventCollector();
		$wp        = $collector->collect_wordpress( [ 'loaded' => false ] );

		$this->assertFalse( $wp['loaded'] );
		$this->assertNull( $wp['version'] );
		$this->assertNull( $wp['active_plugins_bucket'] );
		$this->assertNull( $wp['site_count_bucket'] );
	}
}
