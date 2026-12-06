<?php
/**
 * Factory for instantiating the configured telemetry transport.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Transport;

use WP_CLI\Telemetry\Config;
use WP_CLI\Telemetry\Http\CurlHttpClient;
use WP_CLI\Telemetry\Http\HttpClientInterface;

/**
 * Resolves a TransportInterface implementation from a Config object.
 */
final class TransportFactory {

	/**
	 * Create a transport instance matching the given configuration.
	 *
	 * @param Config                   $config      Resolved telemetry configuration.
	 * @param HttpClientInterface|null $http_client Optional HTTP client override (for testing).
	 * @return TransportInterface
	 */
	public static function create( Config $config, ?HttpClientInterface $http_client = null ): TransportInterface {
		$client = $http_client ?? new CurlHttpClient();

		return match ( $config->transport ) {
			Config::TRANSPORT_HTTP      => new HttpTransport(
				$client,
				$config->endpoint,
				$config->api_key,
				$config->timeout
			),
			Config::TRANSPORT_GA4       => new GoogleAnalyticsTransport(
				$client,
				$config->measurement_id,
				$config->api_key,
				$config->debug,
				$config->endpoint,
				$config->timeout
			),
			Config::TRANSPORT_POSTHOG   => new PostHogTransport(
				$client,
				$config->api_key,
				'' !== $config->endpoint ? $config->endpoint : PostHogTransport::DEFAULT_HOST,
				$config->timeout
			),
			Config::TRANSPORT_PLAUSIBLE => new PlausibleTransport(
				$client,
				$config->domain,
				'' !== $config->endpoint ? $config->endpoint : PlausibleTransport::DEFAULT_HOST,
				$config->timeout
			),
			Config::TRANSPORT_FILE      => new FileTransport(
				'' !== $config->endpoint
					? $config->endpoint
					: rtrim( $config->storage_dir, '/\\' ) . '/events.jsonl'
			),
			Config::TRANSPORT_NULL      => new NullTransport(),
			default                     => new OtlpTransport(
				$client,
				$config->endpoint,
				$config->otlp_signal,
				$config->otlp_headers,
				$config->api_key,
				$config->timeout,
				$config->otlp_endpoint_is_signal_specific
			),
		};
	}
}
