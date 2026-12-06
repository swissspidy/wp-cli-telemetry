<?php
/**
 * Zero-dependency HTTP client using cURL with PHP stream fallback.
 *
 * @package WP_CLI\Telemetry
 */

declare( strict_types=1 );

namespace WP_CLI\Telemetry\Http;

/**
 * Sends short-timeout HTTP POST requests safely without external dependencies.
 */
final class CurlHttpClient implements HttpClientInterface {

	/**
	 * Send an HTTP POST request.
	 *
	 * @param string                $url     Destination URL.
	 * @param string                $body    Raw request body.
	 * @param array<string, string> $headers HTTP headers.
	 * @param float                 $timeout Total timeout in seconds.
	 * @return HttpResponse
	 */
	public function post( string $url, string $body, array $headers = [], float $timeout = 2.0 ): HttpResponse {
		$timeout = max( 0.5, min( 10.0, $timeout ) );

		if ( function_exists( 'curl_init' ) ) {
			return $this->post_with_curl( $url, $body, $headers, $timeout );
		}

		return $this->post_with_streams( $url, $body, $headers, $timeout );
	}

	/**
	 * Perform the POST request via ext-curl.
	 *
	 * @param string                $url     Destination URL.
	 * @param string                $body    Request body.
	 * @param array<string, string> $headers HTTP headers.
	 * @param float                 $timeout Timeout in seconds.
	 * @return HttpResponse
	 */
	private function post_with_curl( string $url, string $body, array $headers, float $timeout ): HttpResponse {
		$ch = curl_init( $url );
		if ( false === $ch ) {
			return new HttpResponse( 0, '', 'Failed to initialize cURL handle.' );
		}

		$formatted_headers = [];
		foreach ( $headers as $name => $value ) {
			$formatted_headers[] = $name . ': ' . $value;
		}

		$timeout_ms         = (int) round( $timeout * 1000 );
		$connect_timeout_ms = (int) min( $timeout_ms, 1500 );

		curl_setopt_array(
			$ch,
			[
				CURLOPT_POST              => true,
				CURLOPT_POSTFIELDS        => $body,
				CURLOPT_HTTPHEADER        => $formatted_headers,
				CURLOPT_RETURNTRANSFER    => true,
				CURLOPT_FOLLOWLOCATION    => false,
				CURLOPT_TIMEOUT_MS        => $timeout_ms,
				CURLOPT_CONNECTTIMEOUT_MS => $connect_timeout_ms,
				CURLOPT_NOSIGNAL          => true,
				CURLOPT_SSL_VERIFYPEER    => true,
				CURLOPT_SSL_VERIFYHOST    => 2,
			]
		);

		$response_body = curl_exec( $ch );
		$error         = curl_error( $ch );
		$status_code   = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );

		if ( false === $response_body ) {
			return new HttpResponse( 0, '', '' !== $error ? $error : 'Unknown cURL error.' );
		}

		return new HttpResponse(
			$status_code,
			is_string( $response_body ) ? $response_body : '',
			''
		);
	}

	/**
	 * Fallback POST implementation using PHP HTTP stream wrapper.
	 *
	 * @param string                $url     Destination URL.
	 * @param string                $body    Request body.
	 * @param array<string, string> $headers HTTP headers.
	 * @param float                 $timeout Timeout in seconds.
	 * @return HttpResponse
	 */
	private function post_with_streams( string $url, string $body, array $headers, float $timeout ): HttpResponse {
		$header_lines = [];
		foreach ( $headers as $name => $value ) {
			$header_lines[] = $name . ': ' . $value;
		}

		$context = stream_context_create(
			[
				'http' => [
					'method'          => 'POST',
					'header'          => implode( "\r\n", $header_lines ),
					'content'         => $body,
					'timeout'         => $timeout,
					'ignore_errors'   => true,
					'follow_location' => 0,
				],
				'ssl'  => [
					'verify_peer'      => true,
					'verify_peer_name' => true,
				],
			]
		);

		$error_message = '';
		set_error_handler(
			static function ( int $errno, string $errstr ) use ( &$error_message ): bool {
				$error_message = $errstr;
				return true;
			}
		);

		try {
			$stream = fopen( $url, 'rb', false, $context );
			if ( false === $stream ) {
				return new HttpResponse( 0, '', '' !== $error_message ? $error_message : 'HTTP stream request failed.' );
			}

			$meta          = stream_get_meta_data( $stream );
			$response_body = stream_get_contents( $stream );
			fclose( $stream );
		} finally {
			restore_error_handler();
		}

		$status_code = 0;
		$wrapper     = $meta['wrapper_data'] ?? null;
		if ( is_array( $wrapper ) && isset( $wrapper[0] ) && is_string( $wrapper[0] ) ) {
			if ( 1 === preg_match( '#^HTTP/\S+\s+(\d{3})#', $wrapper[0], $matches ) ) {
				$status_code = (int) $matches[1];
			}
		}

		return new HttpResponse(
			$status_code,
			is_string( $response_body ) ? $response_body : '',
			0 === $status_code ? ( '' !== $error_message ? $error_message : 'Missing HTTP status line.' ) : ''
		);
	}
}
