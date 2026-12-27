<?php
/**
 * An order's shipment at ShipFlow: draft, send, follow, cancel.
 *
 * ShipFlow holds the truth. The order keeps the shipment's ID and a small
 * copy to show. This is the only class that writes either.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exceptions are caught, and escaped where their text is shown.

final class Shipments {
	private const ID       = '_shipflow_shipment_id';
	private const REFUSALS = '_shipflow_attempt';
	private const SUBMITS  = '_shipflow_submit_attempt';
	private const VIEW     = '_shipflow_view';
	/** The ShipFlow account that has the shipment. */
	private const TENANT   = '_shipflow_tenant';
	/** What the last "Check carriers" put in the draft: input and hash. */
	private const CHECKED  = '_shipflow_checked';
	/** Only on an order whose shipment is not final. The value is when it was last read. */
	public const OPEN      = '_shipflow_open';
	// The most orders whose labels print as one PDF: ShipFlow's limit.
	public const MOST_LABELS = 25;

	private const FINAL = [ 'delivered', 'returned', 'cancelled', 'lost', 'damaged' ];

	private const NONE = [
		'state'           => 'none',
		'status'          => '',
		'version'         => 0,
		'carrier_label'   => [],
		'tracking_number' => '',
		'tracking_url'    => '',
		'label_id'        => '',
		'failed_kind'     => '',
		'failed_id'       => '',
		'failure_code'    => '',
		'field_hints'     => [],
		'awaiting'        => '',
		'test'            => false,
	];

	/** Cities by name: those the merchant's carriers cover, else any known city. */
	public static function cities( string $q ): array {
		$path  = '/v1/coverage/cities?limit=20&q=' . rawurlencode( $q );
		$found = Settings::client()->request( 'GET', $path )['data'] ?? [];
		if ( ! $found ) {
			// The sandbox's test carrier lists no cities, and "no carrier covers it" is a better answer than "no such city".
			$found = Settings::client()->request( 'GET', "$path&all=true" )['data'] ?? [];
		}
		$same  = [];
		foreach ( $found as $i => $c ) {
			if ( in_array( self::letters( $q ), array_map( [ self::class, 'letters' ], [ $c['label']['en'], $c['label']['ar'], $c['locality'] ] ), true ) ) {
				$same[] = $i;
			}
		}
		$out = [];
		foreach ( $found as $i => $c ) {
			$out[] = [
				'id'    => $c['id'],
				'name'  => self::localized( $c['label'] ),
				'area'  => self::localized( $c['administrative_area']['label'] ),
				'close' => 'close' === $c['match'],
				// Two cities can share a name: then the merchant chooses.
				'exact' => [ $i ] === $same && 'close' !== $c['match'],
			];
		}
		return $out;
	}

	/**
	 * Saves the order as a draft and returns which carrier accounts can take it.
	 *
	 * @param array $input city_id, weight_grams, phone, short_address.
	 * @return array{check: string, rows: array} submit() needs the check back.
	 * @throws \DomainException With what the merchant must change.
	 * @throws Api_Error When ShipFlow refuses or does not answer.
	 */
	public static function options( \WC_Order $order, array $input ): array {
		self::must_be_ready();
		if ( ! Order_Mapper::ships( $order ) ) {
			throw new \DomainException( __( 'Nothing in this order needs shipping.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
		if ( '' === $input['city_id'] ) {
			throw new \DomainException( __( 'Choose the city from the list.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
		if ( $input['weight_grams'] < 1 ) {
			throw new \DomainException( __( 'Enter a weight above zero.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
		if ( '' !== trim( $input['phone'] ) && '' === Order_Mapper::phone( $input['phone'], Order_Mapper::country( $order ) ) ) {
			throw new \DomainException( __( 'The phone number cannot be read. Write it with the country code, such as +966555123456.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
		$body = self::body( $order, $input );
		if ( self::foreign( $order ) ) {
			self::refresh( $order );
			self::must_be_ours( $order );
		}

		$id = self::id( $order );
		if ( '' !== $id ) {
			$id = self::update( $order, $id, $body );
		}
		if ( '' === $id ) {
			$id = self::create( $order, $body );
		}
		$hash = self::hash( $body );
		$order->update_meta_data( self::CHECKED, [ 'input' => $input, 'hash' => $hash ] );
		$order->save_meta_data();
		return [ 'check' => $hash, 'rows' => Settings::client()->request( 'GET', "/v1/shipments/$id/serviceability" )['data'] ?? [] ];
	}

	/**
	 * Sends the draft to the chosen carrier account.
	 *
	 * @param array  $carrier code, service, account_id.
	 * @param string $check   From the options() that offered the carrier.
	 */
	public static function submit( \WC_Order $order, array $carrier, string $check ): array {
		self::must_be_ready();
		// A send whose answer was lost shows here as sending: it is not sent again.
		$view = self::refresh( $order );
		self::must_be_ours( $order );
		if ( 'unknown' === $view['state'] ) {
			throw new \DomainException( __( 'ShipFlow is checking whether the carrier took this shipment. Wait for the answer before sending again.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
		if ( 'none' === $view['state'] ) {
			throw new \DomainException( __( 'Check the carriers first.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
		if ( ! in_array( $view['state'], [ 'draft', 'failed' ], true ) ) {
			return $view;
		}
		// The draft must still be what the merchant saw: the order, the form and the other tabs can change it.
		$checked = (array) $order->get_meta( self::CHECKED );
		if ( ! isset( $checked['hash'] ) || $check !== $checked['hash'] || self::hash( self::body( $order, $checked['input'] ) ) !== $check ) {
			throw new \DomainException( __( 'The order changed. Check the carriers again.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
		$id = self::id( $order );
		for ( $try = 0; ; $try++ ) {
			$key = "woocommerce:submit:$id:" . (int) $order->get_meta( self::SUBMITS ) . ':' . self::stored( $order )['failed_id'];
			try {
				Settings::client()->request( 'POST', "/v1/shipments/$id/submit", [ 'carrier' => $carrier ], $key );
				break;
			} catch ( Api_Error $e ) {
				if ( 'shipment_not_draft' === $e->error_code ) {
					break;
				}
				// The key went with another request whose refusal was lost: the draft is still a draft, so it was refused.
				if ( 'idempotency_key_reused' === $e->error_code && 0 === $try ) {
					self::bump( $order, self::SUBMITS );
					continue;
				}
				self::count_refusal( $order, self::SUBMITS, $e );
				throw $e;
			}
		}
		return self::refresh( $order );
	}

	/** Asks ShipFlow to cancel the shipment; some carriers need the merchant to do it. */
	public static function cancel( \WC_Order $order ): array {
		self::must_be_ready();
		$view = self::refresh( $order );
		self::must_be_ours( $order );
		if ( in_array( $view['state'], [ 'none', 'cancelling' ], true ) ) {
			return $view;
		}
		Settings::client()->request( 'POST', '/v1/shipments/' . self::id( $order ) . '/cancel', [] );
		return self::refresh( $order );
	}

	/** The label's PDF. */
	public static function label( \WC_Order $order ): string {
		self::must_be_ours( $order );
		if ( '' === self::stored( $order )['label_id'] ) {
			self::refresh( $order );
		}
		$document = self::stored( $order )['label_id'];
		if ( '' === $document ) {
			throw new \DomainException( __( 'The label is not ready yet.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
		return Settings::client()->download( '/v1/shipments/' . self::id( $order ) . "/documents/$document/content" );
	}

	/**
	 * One PDF with the labels of the orders' shipments, at most MOST_LABELS orders.
	 * Orders without a shipment, or with another account's, are left out.
	 *
	 * @param \WC_Order[] $orders The orders.
	 * @throws \DomainException When none has a label yet.
	 * @throws Api_Error When ShipFlow refuses it or does not answer.
	 */
	public static function labels( array $orders ): string {
		$none = __( 'No label is ready yet for these orders.', 'kodewrights-carrier-dispatch-for-woocommerce' );
		$ids  = [];
		foreach ( array_slice( $orders, 0, self::MOST_LABELS ) as $order ) {
			if ( '' !== self::id( $order ) && ! self::foreign( $order ) ) {
				$ids[] = self::id( $order );
			}
		}
		$ids = array_values( array_unique( $ids ) );
		if ( ! $ids ) {
			throw new \DomainException( $none );
		}
		try {
			return Settings::client()->download( '/v1/shipments/labels', [ 'shipment_ids' => $ids ] );
		} catch ( Api_Error $e ) {
			if ( 'shipment_labels_none' === $e->error_code ) {
				throw new \DomainException( $none );
			}
			throw $e;
		}
	}

	/**
	 * Reads the shipment from ShipFlow and saves what the order shows. The
	 * only place that adds notes or changes the order's own status.
	 */
	public static function refresh( \WC_Order $order ): array {
		$id = self::id( $order );
		if ( '' === $id ) {
			return self::view( $order );
		}
		if ( self::foreign( $order ) ) {
			// Its account would answer "not found" here: that does not mean deleted.
			if ( self::stored( $order )['test'] && ! Settings::is_test() ) {
				self::forget( $order, '' );
			} elseif ( $order->get_meta( self::OPEN ) ) {
				$order->update_meta_data( self::OPEN, time() );
				$order->save_meta_data();
			}
			return self::view( $order );
		}
		$client = Settings::client();
		try {
			$shipment   = $client->request( 'GET', "/v1/shipments/$id" );
			$operations = $client->request( 'GET', "/v1/shipments/$id/operations" )['data'] ?? [];
		} catch ( Api_Error $e ) {
			if ( 'shipment_not_found' !== $e->error_code ) {
				throw $e;
			}
			self::count_refusal( $order, self::REFUSALS, $e );
			self::forget( $order, '' );
			return self::view( $order );
		}
		$state = self::state( $shipment['status'], $operations );
		$label = self::stored( $order )['label_id'];
		if ( 'sent' === $state && '' === $label ) {
			foreach ( $client->request( 'GET', "/v1/shipments/$id/documents" )['data'] ?? [] as $document ) {
				$label = 'label' === $document['kind'] ? $document['id'] : $label;
			}
		}

		// A webhook and an open page can refresh at once: one saves at a time, and compares with what is saved now.
		if ( ! self::lock( $order ) ) {
			return self::view( $order );
		}
		try {
			return self::save( $order, $id, $shipment, $state, $label, $operations );
		} finally {
			self::unlock( $order );
		}
	}

	/** The name of the database lock that one refresh of the order holds while it saves. */
	public static function lock_name( \WC_Order $order ): string {
		global $wpdb;
		return 'shipflow_' . substr( md5( DB_NAME . $wpdb->prefix ), 0, 12 ) . '_' . $order->get_id();
	}

	/** False when another refresh kept the order for 3 seconds. A database without locks runs without one. */
	private static function lock( \WC_Order $order ): bool {
		global $wpdb;
		return '0' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', self::lock_name( $order ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lock, not data.
	}

	private static function unlock( \WC_Order $order ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $order ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lock, not data.
	}

	private static function save( \WC_Order $order, string $id, array $shipment, string $state, string $label, array $operations ): array {
		$order->read_meta_data( true );
		$old = self::stored( $order );
		if ( self::id( $order ) !== $id || $shipment['version'] < $old['version'] ) {
			return self::view( $order );
		}
		if ( 'cancelled' === $shipment['status'] ) {
			self::forget( $order, 'cancelled' );
			$order->add_order_note( __( 'ShipFlow: the shipment was cancelled.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
			return self::view( $order );
		}

		$carrier = $shipment['carrier'] ?? [];
		$failed  = 'failed' === ( $operations[0]['state'] ?? '' ) ? $operations[0] : [];
		$new     = [
			'state'           => $state,
			'status'          => $shipment['status'],
			'version'         => $shipment['version'],
			'carrier_label'   => $carrier['label'] ?? [],
			'tracking_number' => (string) ( $carrier['tracking_number'] ?? '' ),
			'tracking_url'    => (string) ( $carrier['tracking_page_url'] ?? $carrier['tracking_url'] ?? '' ),
			'label_id'        => $label,
			'failed_kind'     => $failed['kind'] ?? '',
			'failed_id'       => $failed['id'] ?? '',
			'failure_code'    => $failed['failure_code'] ?? '',
			'field_hints'     => $failed['field_hints'] ?? [],
			'awaiting'        => 'cancelling' === $state ? (string) ( $operations[0]['awaiting'] ?? '' ) : '',
			'test'            => Settings::is_test(),
		];
		$order->update_meta_data( self::VIEW, $new );
		if ( in_array( $new['status'], self::FINAL, true ) ) {
			$order->delete_meta_data( self::OPEN );
		} else {
			$order->update_meta_data( self::OPEN, time() );
		}
		$order->save();

		if ( $new['status'] !== $old['status'] && ! in_array( $new['status'], [ 'draft', 'pending' ], true ) ) {
			self::announce( $order, $new );
		}
		return self::view( $order );
	}

	/** What the order shows, without asking ShipFlow. */
	public static function view( \WC_Order $order ): array {
		$v              = self::stored( $order );
		$v['carrier']   = self::localized( $v['carrier_label'] );
		$v['has_label'] = '' !== $v['label_id'];
		$v['foreign']   = self::foreign( $order );
		unset( $v['carrier_label'], $v['label_id'], $v['failed_id'], $v['version'] );
		return $v;
	}

	public static function find_order( string $shipment_id ): ?\WC_Order {
		if ( '' === $shipment_id ) {
			return null;
		}
		$found = wc_get_orders( [ 'limit' => 1, 'type' => 'shop_order', 'meta_key' => self::ID, 'meta_value' => $shipment_id ] ); // phpcs:ignore WordPress.DB.SlowDBQuery
		return $found[0] ?? null;
	}

	/** A shipment status in words. An unknown one is shown as it is. */
	public static function status_label( string $status ): string {
		$labels = [
			'draft'                => __( 'Draft', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'pending'              => __( 'Being sent to the carrier', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'created'              => __( 'Accepted by the carrier', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'label_generated'      => __( 'Label ready', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'pickup_scheduled'     => __( 'Pickup scheduled', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'picked_up'            => __( 'Picked up', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'in_transit'           => __( 'In transit', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'arrived_at_facility'  => __( 'At the carrier’s facility', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'out_for_delivery'     => __( 'Out for delivery', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'ready_for_collection' => __( 'Ready for collection', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'delivery_attempted'   => __( 'Delivery attempted', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'delivery_failed'      => __( 'Delivery failed', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'delivered'            => __( 'Delivered', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'return_requested'     => __( 'Return requested', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'return_in_transit'    => __( 'Returning', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'returned'             => __( 'Returned', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'cancel_requested'     => __( 'Cancelling', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'cancelled'            => __( 'Cancelled', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'exception'            => __( 'Problem at the carrier', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'on_hold'              => __( 'On hold', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'lost'                 => __( 'Lost', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'damaged'              => __( 'Damaged', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'unknown'              => __( 'Unknown', 'kodewrights-carrier-dispatch-for-woocommerce' ),
		];
		return $labels[ $status ] ?? $status;
	}

	/** The Arabic or English text of a label from the API. */
	public static function localized( array $label ): string {
		return (string) ( $label[ str_starts_with( determine_locale(), 'ar' ) ? 'ar' : 'en' ] ?? '' );
	}

	/** Updates the draft; '' when the order needs a new one. */
	private static function update( \WC_Order $order, string $id, array $body ): string {
		unset( $body['order'] );
		$client = Settings::client();
		for ( $try = 0; ; $try++ ) {
			try {
				$shipment = $client->request( 'GET', "/v1/shipments/$id" );
				if ( 'cancelled' === $shipment['status'] ) {
					self::forget( $order, 'cancelled' );
					return '';
				}
				if ( 'draft' !== $shipment['status'] ) {
					self::refresh( $order );
					throw new \DomainException( __( 'This order was already sent. Reload the page to see its shipment.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
				}
				$client->request( 'PATCH', "/v1/shipments/$id", $body + [ 'version' => $shipment['version'] ] );
				return $id;
			} catch ( Api_Error $e ) {
				if ( 'shipment_not_found' === $e->error_code ) {
					self::count_refusal( $order, self::REFUSALS, $e );
					self::forget( $order, '' );
					return '';
				}
				if ( 'concurrent_modification' !== $e->error_code || $try > 0 ) {
					throw $e;
				}
			}
		}
	}

	/**
	 * Creates the order's draft, or adopts the one ShipFlow already has. An
	 * Idempotency-Key protects for only 24 hours, so ShipFlow is asked first.
	 */
	private static function create( \WC_Order $order, array $body ): string {
		for ( $try = 0; ; $try++ ) {
			$cancelled = 0;
			foreach ( self::at_shipflow( $order ) as $shipment ) {
				if ( 'cancelled' !== $shipment['status'] ) {
					self::remember( $order, $shipment['id'] );
					return self::update( $order, $shipment['id'], $body );
				}
				++$cancelled;
			}
			if ( $try > 0 ) {
				// Another body used the key and left no draft: it was refused.
				self::bump( $order, self::REFUSALS );
			}
			$key = implode( ':', [ 'woocommerce', substr( hash( 'sha256', Settings::site_id() ), 0, 16 ), $order->get_id(), $cancelled, (int) $order->get_meta( self::REFUSALS ) ] );
			try {
				$id = Settings::client()->request( 'POST', '/v1/shipments', $body, $key )['id'];
				self::remember( $order, $id );
				return $id;
			} catch ( Api_Error $e ) {
				if ( 'idempotency_key_reused' !== $e->error_code || $try > 0 ) {
					self::count_refusal( $order, self::REFUSALS, $e );
					throw $e;
				}
			}
		}
	}

	/** The order's shipments at ShipFlow, newest first. */
	private static function at_shipflow( \WC_Order $order ): array {
		$found = Settings::client()->request( 'GET', '/v1/shipments?limit=100&order_source=woocommerce&order_id=' . $order->get_id() )['data'] ?? [];
		return array_values( array_filter( $found, static fn( $s ) => Settings::site_id() === ( $s['order']['store_id'] ?? '' ) ) );
	}

	private static function state( string $status, array $operations ): string {
		$create = current( array_filter( $operations, static fn( $o ) => 'create' === $o['kind'] ) );
		if ( in_array( $status, [ 'draft', 'pending' ], true ) ) {
			switch ( $create['state'] ?? '' ) {
				case 'outcome_unknown':
					return 'unknown';
				case 'failed':
					return 'draft' === $status ? 'failed' : 'sending';
				case 'requested':
					return 'sending';
			}
			return 'draft' === $status ? 'draft' : 'sending';
		}
		return [ 'cancel_requested' => 'cancelling', 'cancelled' => 'none' ][ $status ] ?? 'sent';
	}

	private static function announce( \WC_Order $order, array $view ): void {
		$note = 'ShipFlow: ' . self::status_label( $view['status'] );
		if ( '' !== $view['tracking_number'] ) {
			$note .= ' (' . self::localized( $view['carrier_label'] ) . ' ' . $view['tracking_number'] . ')';
		}
		$order->add_order_note( esc_html( $note ) );
		if ( 'delivered' === $view['status'] && Settings::get()['complete_on_delivery']
			&& ! $order->has_status( [ 'completed', 'cancelled', 'refunded', 'failed' ] ) ) {
			$order->update_status( 'completed' );
		}
	}

	private static function body( \WC_Order $order, array $input ): array {
		try {
			return Order_Mapper::body( $order, Settings::get()['sender'], $input, Settings::site_id() );
		} catch ( \InvalidArgumentException $e ) {
			throw new \DomainException( __( 'The order total is not an exact amount in its currency.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
	}

	private static function hash( array $body ): string {
		return md5( wp_json_encode( $body ) );
	}

	/** Whether another ShipFlow account has the order's shipment. The sandbox is its own account. */
	private static function foreign( \WC_Order $order ): bool {
		return '' !== self::id( $order ) && Settings::get()['tenant_id'] !== (string) $order->get_meta( self::TENANT );
	}

	private static function must_be_ours( \WC_Order $order ): void {
		if ( self::foreign( $order ) ) {
			throw new \DomainException( __( 'This shipment is in another ShipFlow account. Connect that account to follow it.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
	}

	private static function must_be_ready(): void {
		if ( ! Settings::ready() ) {
			throw new \DomainException( __( 'This store is not connected to ShipFlow. Open the ShipFlow settings and save them.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
	}

	private static function count_refusal( \WC_Order $order, string $counter, Api_Error $e ): void {
		if ( $e->is_definite() ) {
			self::bump( $order, $counter );
		}
	}

	private static function bump( \WC_Order $order, string $counter ): void {
		$order->update_meta_data( $counter, (int) $order->get_meta( $counter ) + 1 );
		$order->save_meta_data();
	}

	private static function remember( \WC_Order $order, string $id ): void {
		$order->update_meta_data( self::ID, $id );
		$order->update_meta_data( self::TENANT, Settings::get()['tenant_id'] );
		$order->update_meta_data( self::VIEW, [ 'state' => 'draft', 'status' => 'draft', 'test' => Settings::is_test() ] );
		// It can also be sent from ShipFlow's dashboard.
		$order->update_meta_data( self::OPEN, time() );
		$order->save_meta_data();
	}

	private static function forget( \WC_Order $order, string $status ): void {
		foreach ( [ self::ID, self::OPEN, self::SUBMITS, self::TENANT, self::CHECKED ] as $key ) {
			$order->delete_meta_data( $key );
		}
		$order->update_meta_data( self::VIEW, [ 'status' => $status ] );
		$order->save_meta_data();
	}

	public static function id( \WC_Order $order ): string {
		return (string) $order->get_meta( self::ID );
	}

	private static function stored( \WC_Order $order ): array {
		return array_merge( self::NONE, (array) ( $order->get_meta( self::VIEW ) ? $order->get_meta( self::VIEW ) : [] ) );
	}

	/** A city name for comparing: case and Arabic letter forms aside. */
	private static function letters( string $name ): string {
		return strtr( mb_strtolower( trim( $name ) ), [ 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي' ] );
	}
}
