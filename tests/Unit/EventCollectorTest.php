<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP_CLI\Telemetry\Event;
use WP_CLI\Telemetry\EventCollector;

final class EventCollectorTest extends TestCase {

	public function test_collect_sanitizes_config_and_never_leaks_paths_or_urls(): void {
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
			'success',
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
			],
			[
				'loaded'               => true,
				'version'              => '6.7.2-beta1',
				'is_multisite'         => true,
				'is_subdomain_install' => true,
				'db_type'              => '10.11.6-MariaDB-1:10.11.6+maria~ubu2204',
				'locale'               => 'de_DE',
			],
			[
				'SHELL'          => '/usr/bin/zsh',
				'GITHUB_ACTIONS' => 'true',
				'DDEV_SITENAME'  => 'my-secret-site',
			]
		);

		$json = (string) json_encode( $event->to_array() );

		// Ensure zero PII, paths, hostnames, or site names appear anywhere in the payload.
		$this->assertStringNotContainsString( 'secret-client', $json );
		$this->assertStringNotContainsString( 'alice', $json );
		$this->assertStringNotContainsString( 'my-secret-site', $json );
		$this->assertStringNotContainsString( 'woocommerce', $json );
		$this->assertStringNotContainsString( '@prod', $json );

		// Verify accurate anonymized metrics.
		$this->assertSame( 'search-replace', $event->command['name'] );
		$this->assertSame( 2, $event->command['positional_arg_count'] );
		$this->assertSame( [ 'all-tables', 'dry-run', 'network' ], $event->command['flags'] );
		$this->assertSame( [ 'path', 'skip-plugins' ], $event->command['global_flags'] );

		$this->assertSame( 'zsh', $event->environment['shell'] );
		$this->assertTrue( $event->environment['is_ci'] );
		$this->assertSame( 'github_actions', $event->environment['ci_provider'] );
		$this->assertSame( 'ddev', $event->environment['dev_environment'] );
		$this->assertTrue( $event->environment['is_container'] );

		$this->assertTrue( $event->config['has_global_config'] );
		$this->assertTrue( $event->config['has_project_config'] );
		$this->assertFalse( $event->config['has_system_config'] );
		$this->assertTrue( $event->config['has_aliases'] );
		$this->assertSame( 2, $event->config['alias_count'] );
		$this->assertTrue( $event->config['is_alias_used'] );
		$this->assertTrue( $event->config['skip_plugins'] );
		$this->assertFalse( $event->config['skip_themes'] );
		$this->assertSame( 2, $event->config['require_count'] );
		$this->assertSame( 1, $event->config['disabled_commands_count'] );

		$this->assertTrue( $event->wordpress['loaded'] );
		$this->assertSame( '6.7.2', $event->wordpress['version'] );
		$this->assertTrue( $event->wordpress['is_multisite'] );
		$this->assertTrue( $event->wordpress['is_subdomain_install'] );
		$this->assertSame( 'mariadb', $event->wordpress['db_type'] );
		$this->assertSame( 'de_DE', $event->wordpress['locale'] );
	}

	public function test_environment_detects_various_ci_and_dev_environments(): void {
		$collector = new EventCollector();

		$gitlab = $collector->collect_environment(
			[
				'GITLAB_CI' => 'true',
				'LANDO'     => 'ON',
			]
		);
		$this->assertTrue( $gitlab['is_ci'] );
		$this->assertSame( 'gitlab_ci', $gitlab['ci_provider'] );
		$this->assertSame( 'lando', $gitlab['dev_environment'] );
		$this->assertTrue( $gitlab['is_container'] );

		$generic_ci = $collector->collect_environment(
			[
				'CI'              => '1',
				'WSL_DISTRO_NAME' => 'Ubuntu',
			]
		);
		$this->assertTrue( $generic_ci['is_ci'] );
		$this->assertSame( 'generic', $generic_ci['ci_provider'] );
		$this->assertSame( 'wsl', $generic_ci['dev_environment'] );

		$local = $collector->collect_environment( [ 'SHELL' => '/bin/fish' ] );
		$this->assertFalse( $local['is_ci'] );
		$this->assertSame( 'none', $local['ci_provider'] );
		$this->assertSame( 'fish', $local['shell'] );
	}

	public function test_unloaded_wordpress_returns_null_metadata(): void {
		$collector = new EventCollector();
		$wp        = $collector->collect_wordpress( [ 'loaded' => false ] );

		$this->assertFalse( $wp['loaded'] );
		$this->assertNull( $wp['version'] );
		$this->assertNull( $wp['is_multisite'] );
		$this->assertNull( $wp['is_subdomain_install'] );
		$this->assertNull( $wp['db_type'] );
		$this->assertNull( $wp['locale'] );
	}
}
