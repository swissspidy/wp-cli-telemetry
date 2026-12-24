<?php

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Tests\Unit;

use WP_CLI\Telemetry\CommandInspector;
use WP_CLI\Telemetry\PrivacySanitizer;
use WP_CLI\Tests\TestCase;

final class PrivacySanitizerTest extends TestCase {

	public function test_bundled_and_official_package_commands_are_retained(): void {
		foreach ( [ 'plugin install', 'core update', 'ability list', 'ai prompt', 'block list' ] as $cmd ) {
			$result = PrivacySanitizer::sanitize_command( $cmd, CommandInspector::ORIGIN_BUNDLED );
			$this->assertSame( $cmd, $result['name'] );
			$this->assertSame( CommandInspector::ORIGIN_BUNDLED, $result['origin'] );
		}

		foreach ( [ 'doctor check', 'profile stage', 'find', 'dist-archive' ] as $cmd ) {
			$result = PrivacySanitizer::sanitize_command( $cmd, CommandInspector::ORIGIN_OFFICIAL_PACKAGE );
			$this->assertSame( $cmd, $result['name'] );
			$this->assertSame( CommandInspector::ORIGIN_OFFICIAL_PACKAGE, $result['origin'] );
		}
	}

	public function test_custom_subcommand_under_core_namespace_is_anonymized_when_origin_is_custom(): void {
		$result = PrivacySanitizer::sanitize_command( 'post my-secret-agency-sync', CommandInspector::ORIGIN_CUSTOM );

		$this->assertSame( 'custom', $result['name'] );
		$this->assertSame( 'custom', $result['root'] );
		$this->assertSame( CommandInspector::ORIGIN_CUSTOM, $result['origin'] );
	}

	public function test_custom_commands_retained_only_when_explicitly_enabled(): void {
		$result = PrivacySanitizer::sanitize_command( 'my-plugin sync', CommandInspector::ORIGIN_CUSTOM, true );

		$this->assertSame( 'my-plugin sync', $result['name'] );
		$this->assertSame( 'my-plugin', $result['root'] );
		$this->assertSame( CommandInspector::ORIGIN_CUSTOM, $result['origin'] );
	}

	public function test_official_package_name_sanitization(): void {
		$this->assertSame( 'wp-cli/doctor-command', PrivacySanitizer::sanitize_official_package_name( 'WP-CLI/Doctor-Command' ) );
		$this->assertNull( PrivacySanitizer::sanitize_official_package_name( 'acme/secret-package' ) );
		$this->assertNull( PrivacySanitizer::sanitize_official_package_name( 'wp-cli/../evil' ) );
		$this->assertNull( PrivacySanitizer::sanitize_official_package_name( null ) );
	}

	public function test_excluded_commands_are_detected(): void {
		$this->assertTrue( CommandInspector::is_excluded_command( 'telemetry' ) );
		$this->assertTrue( CommandInspector::is_excluded_command( 'telemetry status' ) );
		$this->assertTrue( CommandInspector::is_excluded_command( 'cli completions' ) );
		$this->assertFalse( CommandInspector::is_excluded_command( 'cli info' ) );
		$this->assertFalse( CommandInspector::is_excluded_command( 'plugin list' ) );
	}

	public function test_flag_values_are_never_included_and_synopsis_filters_unknown_flags(): void {
		$assoc_args = [
			'user_pass'         => 'SuperSecretPassword!',
			'role'              => 'administrator',
			'format'            => 'json',
			'path'              => '/var/www/secret-client',
			'sk_live_accident'  => '1',
			'my-invalid flag!!' => 'x',
		];

		$sanitized = PrivacySanitizer::sanitize_flag_names(
			$assoc_args,
			[ 'user_pass', 'role', 'format' ],
			true
		);

		$this->assertSame( [ 'format', 'role', 'user_pass' ], $sanitized );
		$this->assertNotContains( 'SuperSecretPassword!', $sanitized );
		$this->assertNotContains( 'sk_live_accident', $sanitized );
		$this->assertNotContains( 'path', $sanitized );
	}

	public function test_generic_synopsis_strips_sensitive_looking_flag_keys(): void {
		$assoc_args = [
			'post_type'   => 'page',
			'post_status' => 'publish',
			'api_secret'  => 'xyz',
			'user_email'  => 'a@b.com',
			'auth_token'  => 'abc',
		];

		$sanitized = PrivacySanitizer::sanitize_flag_names( $assoc_args, null, true );

		$this->assertSame( [ 'post_status', 'post_type' ], $sanitized );
	}

	public function test_custom_command_flags_are_empty_when_not_retained(): void {
		$sanitized = PrivacySanitizer::sanitize_flag_names(
			[
				'env'    => 'prod',
				'target' => 'eu',
			],
			null,
			false
		);

		$this->assertSame( [], $sanitized );
	}

	public function test_global_flags_only_return_allowlisted_active_keys(): void {
		$flags = PrivacySanitizer::sanitize_global_flags(
			[
				'path'         => '/var/www/html',
				'url'          => 'https://secret.example.com',
				'skip-plugins' => true,
				'quiet'        => false,
				'debug'        => '',
				'unknown-flag' => true,
			]
		);

		$this->assertSame( [ 'path', 'skip-plugins', 'url' ], $flags );
	}

	public function test_output_format_context_and_failure_categories_are_allowlisted(): void {
		$this->assertSame( 'json', PrivacySanitizer::sanitize_output_format( [ 'format' => 'JSON' ] ) );
		$this->assertNull( PrivacySanitizer::sanitize_output_format( [ 'format' => 'custom-secret-format' ] ) );

		$this->assertSame( 'admin', PrivacySanitizer::sanitize_context( 'admin' ) );
		$this->assertSame( 'custom', PrivacySanitizer::sanitize_context( 'my-private-context' ) );
		$this->assertSame( 'auto', PrivacySanitizer::sanitize_context( null ) );

		$this->assertSame( 'unknown_command', PrivacySanitizer::sanitize_failure_category( 'unknown_command' ) );
		$this->assertSame( 'command_error', PrivacySanitizer::sanitize_failure_category( 'SQL syntax error near secret' ) );
	}

	public function test_scale_buckets_are_coarse(): void {
		$this->assertSame( '0', PrivacySanitizer::bucket_active_plugins( 0 ) );
		$this->assertSame( '1-5', PrivacySanitizer::bucket_active_plugins( 5 ) );
		$this->assertSame( '6-15', PrivacySanitizer::bucket_active_plugins( 12 ) );
		$this->assertSame( '16-30', PrivacySanitizer::bucket_active_plugins( 25 ) );
		$this->assertSame( '31-50', PrivacySanitizer::bucket_active_plugins( 45 ) );
		$this->assertSame( '50+', PrivacySanitizer::bucket_active_plugins( 120 ) );

		$this->assertSame( '1', PrivacySanitizer::bucket_site_count( 1 ) );
		$this->assertSame( '2-10', PrivacySanitizer::bucket_site_count( 8 ) );
		$this->assertSame( '11-100', PrivacySanitizer::bucket_site_count( 50 ) );
		$this->assertSame( '100+', PrivacySanitizer::bucket_site_count( 500 ) );
	}

	public function test_remote_scheme_never_leaks_hosts_or_users(): void {
		$this->assertSame( 'ssh', PrivacySanitizer::sanitize_remote_scheme( 'admin@prod.secret-client.com:2222/var/www' ) );
		$this->assertSame( 'docker', PrivacySanitizer::sanitize_remote_scheme( 'docker:my-secret-container/var/www/html' ) );
		$this->assertSame( 'docker-compose', PrivacySanitizer::sanitize_remote_scheme( 'docker-compose:app' ) );
		$this->assertSame( 'vagrant', PrivacySanitizer::sanitize_remote_scheme( 'vagrant:/srv/www' ) );
		$this->assertNull( PrivacySanitizer::sanitize_remote_scheme( null ) );
		$this->assertNull( PrivacySanitizer::sanitize_remote_scheme( '' ) );
	}

	public function test_version_shell_memory_locale_and_secret_sanitization(): void {
		$this->assertSame( '8.3.6', PrivacySanitizer::sanitize_version( '8.3.6-1+ubuntu24.04.1+deb.sury.org+1' ) );
		$this->assertSame( '8.3', PrivacySanitizer::extract_minor_version( '8.3.6-1+ubuntu24.04' ) );
		$this->assertSame( '6.7.1', PrivacySanitizer::sanitize_version( '6.7.1-alpha-59123' ) );

		$this->assertSame( 'zsh', PrivacySanitizer::sanitize_shell( '/opt/homebrew/bin/zsh' ) );
		$this->assertSame( 'cmd', PrivacySanitizer::sanitize_shell( 'C:\\Windows\\System32\\cmd.exe' ) );
		$this->assertSame( 'unknown', PrivacySanitizer::sanitize_shell( false ) );

		$this->assertSame( '512M', PrivacySanitizer::sanitize_memory_limit( '512m' ) );
		$this->assertSame( '-1', PrivacySanitizer::sanitize_memory_limit( '-1' ) );
		$this->assertSame( 'unknown', PrivacySanitizer::sanitize_memory_limit( 'weird value' ) );

		$this->assertSame( 'de_DE_formal', PrivacySanitizer::sanitize_locale( 'de_DE_formal' ) );
		$this->assertNull( PrivacySanitizer::sanitize_locale( 'en_US; DROP TABLE' ) );

		$this->assertSame( '(not set)', PrivacySanitizer::mask_secret( '' ) );
		$this->assertSame( '****', PrivacySanitizer::mask_secret( '1234' ) );
		$this->assertSame( 'phc_********7890', PrivacySanitizer::mask_secret( 'phc_supersecretkey1234567890' ) );
	}

	public function test_resource_attributes_sanitization(): void {
		$sanitized = PrivacySanitizer::sanitize_resource_attributes(
			[
				'deployment.environment' => "production\r\n",
				'cloud.provider'         => 'acme-host',
				'cloud.region'           => 'us-east-1',
				'api_key'                => 'super-secret',
				'db.pwd'                 => 'hunter2',
				'user.email'             => 'alice@example.com',
				'auth.token'             => 'bearer-123',
				'123invalid'             => 'bad-key',
				'bad key!'               => 'bad-key',
				'empty.value'            => "   \t\n ",
				'long.value'             => str_repeat( 'a', 200 ),
				'multibyte.value'        => str_repeat( 'é', 80 ),
				'multibyte.boundary'     => str_repeat( 'a', 127 ) . 'é',
				'invalid.utf8'           => "bad\xFF\xFEbytes",
			]
		);

		$this->assertSame(
			[
				'deployment.environment' => 'production',
				'cloud.provider'         => 'acme-host',
				'cloud.region'           => 'us-east-1',
				'long.value'             => str_repeat( 'a', 128 ),
				'multibyte.value'        => str_repeat( 'é', 64 ),
				'multibyte.boundary'     => str_repeat( 'a', 127 ),
			],
			$sanitized
		);
		$this->assertNotFalse( json_encode( $sanitized ) );
	}
}
