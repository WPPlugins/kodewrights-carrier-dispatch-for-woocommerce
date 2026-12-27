<?php
/**
 * Requests to ShipFlow's API.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exceptions are caught, and escaped where their text is shown.

final class Client {
	private string $base;

	public function __construct( private string $key, ?string $base = null ) {
		$this->base = untrailingslashit( $base ?? ( defined( 'SHIPFLOW_API_URL' ) ? SHIPFLOW_API_URL : 'https://api.shipflow.kodewrights.com' ) );
	}

	/**
	 * Sends a request and returns the decoded answer, [] when it has none.
	 *
	 * @throws Api_Error When ShipFlow refuses it or does not answer.
	 */
	public function request( string $method, string $path, ?array $body = null, ?string $idempotency_key = null ): array {
		$raw = $this->send( $method, $path, $body, $idempotency_key );
		if ( '' === $raw ) {
			return [];
		}
		$out = json_decode( $raw, true );
		if ( ! is_array( $out ) ) {
			throw new Api_Error( 0, 'bad_answer', 'The answer is not from ShipFlow.' );
		}
		return $out;
	}

	/** Returns a document's bytes: a POST when there is a body, else a GET. */
	public function download( string $path, ?array $body = null ): string {
		return $this->send( null === $body ? 'GET' : 'POST', $path, $body );
	}

	private function send( string $method, string $path, ?array $body = null, ?string $idempotency_key = null ): string {
		$headers = [ 'Authorization' => 'Bearer ' . $this->key ];
		$args    = [ 'method' => $method, 'timeout' => 15, 'redirection' => 0 ];
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
			$args['body']            = wp_json_encode( $body ? $body : new \stdClass() );
		}
		if ( null !== $idempotency_key ) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}
		$args['headers'] = $headers;

		$answer = wp_remote_request( $this->base . $path, $args );
		if ( is_wp_error( $answer ) ) {
			throw new Api_Error( 0, 'no_answer', $answer->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $answer );
		$raw    = wp_remote_retrieve_body( $answer );
		if ( $status >= 200 && $status < 300 ) {
			return $raw;
		}
		$error = json_decode( $raw, true )['error'] ?? null;
		if ( ! is_array( $error ) ) {
			throw new Api_Error( $status, 'bad_answer', "HTTP $status" );
		}
		throw new Api_Error( $status, (string) ( $error['code'] ?? '' ), (string) ( $error['message'] ?? '' ), $error['field'] ?? null );
	}
}
