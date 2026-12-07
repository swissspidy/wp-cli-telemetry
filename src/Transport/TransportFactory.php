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

		switch ( $config->transport ) {
			case Config::TRANSPORT_FILE:
				return new FileTransport(
					'' !== $config->endpoint
						? $config->endpoint
						: rtrim( $config->storage_dir, '/\\' ) . '/events.jsonl'
				);

			case Config::TRANSPORT_NULL:
				return new NullTransport();

			default:
				return new OtlpTransport(
					$client,
					$config->endpoint,
					$config->otlp_signal,
					$config->otlp_headers,
					$config->api_key,
					$config->timeout,
					$config->otlp_endpoint_is_signal_specific,
					$config->resource_attributes
				);
		}
	}
}
