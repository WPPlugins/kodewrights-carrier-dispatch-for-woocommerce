<?php
/**
 * A request to ShipFlow that did not succeed.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Api_Error extends \RuntimeException {
	public function __construct(
		/** HTTP status; 0 when no answer came. */
		public readonly int $status,
		public readonly string $error_code,
		string $message,
		public readonly ?string $field = null
	) {
		parent::__construct( $message );
	}

	/**
	 * Whether ShipFlow refused the request for good, so nothing was done and
	 * a corrected one needs a new Idempotency-Key (ShipFlow replays a stored
	 * refusal to the same key for 24 hours).
	 */
	public function is_definite(): bool {
		return $this->status >= 400 && $this->status < 500
			&& ! in_array( $this->status, [ 408, 429 ], true )
			&& ! in_array( $this->error_code, [ 'idempotency_request_in_progress', 'idempotency_key_reused' ], true );
	}
}
