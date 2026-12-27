<?php
/**
 * The ShipFlow box on the order page and its actions.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Order_Box {
	private const FORM      = '_shipflow_form';
	private const ACTIONS   = [ 'view', 'cities', 'options', 'submit', 'cancel', 'handled' ];
	private const FIELDS    = [ 'order_id', 'nonce', 'q', 'stamp', 'city_id', 'city_name', 'city_area', 'weight', 'phone', 'short_address', 'code', 'service', 'account_id', 'check' ];
	private const DASHBOARD = 'https://app.shipflow.kodewrights.com';

	public static function init(): void {
		add_action(
			'add_meta_boxes',
			static fn() => add_meta_box( 'shipflow-box', 'ShipFlow', [ self::class, 'render' ], wc_get_page_screen_id( 'shop-order' ), 'side', 'high' )
		);
		foreach ( self::ACTIONS as $action ) {
			add_action(
				"wp_ajax_shipflow_$action",
				static function () use ( $action ) {
					$post = [];
					foreach ( self::FIELDS as $name ) {
						$post[ $name ] = sanitize_text_field( wp_unslash( $_POST[ $name ] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification -- respond() checks it.
					}
					[ $status, $body ] = self::respond( $action, $post );
					wp_send_json( $body, $status );
				}
			);
		}
		add_action( 'admin_post_shipflow_label', [ self::class, 'send_label' ] );
		add_action( 'admin_post_shipflow_labels', [ self::class, 'send_labels' ] );
	}

	public static function render( $post_or_order ): void {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! Settings::ready() ) {
			echo '<p>' . esc_html__( 'This store is not connected to ShipFlow.', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</p><p><a class="button" href="' . esc_url( Settings::url() ) . '">'
				. esc_html__( 'Open the settings', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</a></p>';
			return;
		}
		if ( 'none' === Shipments::view( $order )['state'] && ! Order_Mapper::ships( $order ) ) {
			echo '<p>' . esc_html__( 'Nothing in this order needs shipping.', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</p>';
			return;
		}
		$file = dirname( __DIR__ ) . '/kodewrights-carrier-dispatch-for-woocommerce.php';
		wp_enqueue_style( 'shipflow-order-box', plugins_url( 'assets/order-box.css', $file ), [], VERSION );
		wp_enqueue_script( 'shipflow-order-box', plugins_url( 'assets/order-box.js', $file ), [], VERSION, true );
		wp_localize_script( 'shipflow-order-box', 'shipflowBox', [ 'data' => self::data( $order ), 'texts' => self::texts() ] );
		echo '<div id="shipflow-box-root"></div>';
	}

	/** Everything the script needs, without asking ShipFlow. */
	public static function data( \WC_Order $order ): array {
		$saved   = (array) ( $order->get_meta( self::FORM ) ? $order->get_meta( self::FORM ) : [] );
		$country = Order_Mapper::country( $order );
		$phone   = $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone();
		$e164    = Order_Mapper::phone( $phone, $country );
		$weight  = (string) ( Order_Mapper::weight_grams( $order, Settings::get()['default_weight_grams'] ) / 1000 );
		if ( ( $saved['basis'] ?? '' ) !== self::basis( $order ) ) {
			$saved = [];
		}
		unset( $saved['basis'] );
		try {
			$cod = Order_Mapper::cod( $order );
			$cod = $cod ? html_entity_decode( wp_strip_all_tags( wc_price( (float) $order->get_total() - (float) $order->get_total_refunded(), [ 'currency' => $order->get_currency() ] ) ) ) : '';
		} catch ( \InvalidArgumentException $e ) {
			$cod = '';
		}
		return [
			'ajax_url'  => admin_url( 'admin-ajax.php' ),
			'label_url' => admin_url( 'admin-post.php' ),
			'dashboard' => self::DASHBOARD,
			'order_id'  => $order->get_id(),
			'stamp'     => self::stamp( $order ),
			'nonce'     => wp_create_nonce( 'shipflow_order_' . $order->get_id() ),
			'test'      => Settings::is_test(),
			'view'      => self::describe( $order ),
			'form'      => $saved + [
				'city_id'       => '',
				'city_name'     => $order->has_shipping_address() ? $order->get_shipping_city() : $order->get_billing_city(),
				'city_area'     => '',
				'weight'        => $weight,
				'phone'         => '' !== $e164 ? $e164 : $phone,
				'short_address' => '',
			] + [
				'cod'                => $cod,
				'asks_short_address' => 'SA' === $country,
			],
		];
	}

	/**
	 * Runs an action and returns the HTTP status and the answer.
	 *
	 * @param array $post The unslashed request: the names in FIELDS.
	 * @return array{0: int, 1: array}
	 */
	public static function respond( string $action, array $post ): array {
		$field = static fn( string $name ) => is_string( $post[ $name ] ?? null ) ? sanitize_text_field( $post[ $name ] ) : '';
		$id    = absint( $post['order_id'] ?? 0 );
		if ( ! current_user_can( 'edit_shop_orders' ) || ! wp_verify_nonce( $field( 'nonce' ), "shipflow_order_$id" ) ) {
			return [ 403, [ 'message' => __( 'Reload the page and try again.', 'kodewrights-carrier-dispatch-for-woocommerce' ) ] ];
		}
		$order = wc_get_order( $id );
		if ( ! $order instanceof \WC_Order ) {
			return [ 404, [ 'message' => __( 'The order does not exist.', 'kodewrights-carrier-dispatch-for-woocommerce' ) ] ];
		}
		try {
			switch ( $action ) {
				case 'cities':
					return [ 200, [ 'cities' => Shipments::cities( $field( 'q' ) ) ] ];
				case 'options':
					if ( self::stamp( $order ) !== $field( 'stamp' ) ) {
						throw new \DomainException( __( 'The order changed after this page was opened. Reload the page.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
					}
					$form = [];
					foreach ( [ 'city_id', 'city_name', 'city_area', 'weight', 'phone', 'short_address' ] as $name ) {
						$form[ $name ] = $field( $name );
					}
					$found = Shipments::options( $order, [ 'weight_grams' => (int) round( (float) $form['weight'] * 1000 ) ] + $form );
					// Kept, so a reload does not lose what the merchant corrected.
					$order->update_meta_data( self::FORM, $form + [ 'basis' => self::basis( $order ) ] );
					$order->save_meta_data();
					return [ 200, [ 'check' => $found['check'], 'options' => self::options( $found['rows'] ) ] ];
				case 'submit':
					Shipments::submit( $order, [ 'code' => $field( 'code' ), 'service' => $field( 'service' ), 'account_id' => $field( 'account_id' ) ], $field( 'check' ) );
					break;
				case 'cancel':
					Shipments::cancel( $order );
					break;
				case 'label':
					return [ 200, [ 'pdf' => Shipments::label( $order ) ] ];
				case 'handled':
					$message = Problems::handle( $order->get_id() );
					return [ 200, [ 'view' => self::describe( $order ), 'message' => $message ] ];
				default:
					Shipments::refresh( $order );
			}
			return [ 200, [ 'view' => self::describe( $order ) ] ];
		} catch ( Api_Error $e ) {
			$body = [ 'message' => Settings::explain( $e ) ];
			if ( 401 === $e->status ) {
				$body['settings_url'] = Settings::url();
			}
			return [ 422, $body ];
		} catch ( \DomainException $e ) {
			return [ 422, [ 'message' => $e->getMessage() ] ];
		}
	}

	/** Streams the label. It is never saved on this site. */
	public static function send_label(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- respond() checks it.
		$id                = absint( $_GET['order_id'] ?? 0 );
		[ $status, $body ] = self::respond( 'label', [ 'order_id' => $id, 'nonce' => sanitize_text_field( wp_unslash( $_GET['nonce'] ?? '' ) ) ] );
		// phpcs:enable
		if ( ! isset( $body['pdf'] ) ) {
			wp_die( esc_html( $body['message'] ), 'ShipFlow', [ 'response' => (int) $status, 'back_link' => true ] );
		}
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="shipflow-label-' . $id . '.pdf"' );
		header( 'Cache-Control: private, no-store' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body['pdf']; // phpcs:ignore WordPress.Security.EscapeOutput -- a PDF file.
		exit;
	}

	/** The link, not yet escaped, that prints the labels of up to Shipments::MOST_LABELS orders as one PDF. */
	public static function labels_url( array $ids ): string {
		return add_query_arg(
			[
				'action'   => 'shipflow_labels',
				'orders'   => rawurlencode( implode( ',', array_map( 'intval', $ids ) ) ),
				'_wpnonce' => wp_create_nonce( 'shipflow_labels' ),
			],
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The labels of the orders in $get as one PDF.
	 *
	 * @param array $get orders ("1,2,3"), _wpnonce.
	 * @return array{0: int, 1: array} The status, and pdf or message.
	 */
	public static function labels( array $get ): array {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! wp_verify_nonce( sanitize_text_field( $get['_wpnonce'] ?? '' ), 'shipflow_labels' ) ) {
			return [ 403, [ 'message' => __( 'Reload the page and try again.', 'kodewrights-carrier-dispatch-for-woocommerce' ) ] ];
		}
		$ids    = array_slice( array_unique( array_filter( array_map( 'intval', explode( ',', (string) ( $get['orders'] ?? '' ) ) ) ) ), 0, Shipments::MOST_LABELS );
		$orders = array_values( array_filter( array_map( 'wc_get_order', $ids ), static fn( $o ) => $o instanceof \WC_Order ) );
		try {
			return [ 200, [ 'pdf' => Shipments::labels( $orders ) ] ];
		} catch ( \DomainException $e ) {
			return [ 409, [ 'message' => $e->getMessage() ] ];
		} catch ( Api_Error $e ) {
			return [ 502, [ 'message' => Settings::explain( $e ) ] ];
		}
	}

	/** Streams the labels of many orders. They are never saved on this site. */
	public static function send_labels(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- labels() checks it.
		[ $status, $body ] = self::labels(
			[
				'orders'   => sanitize_text_field( wp_unslash( $_GET['orders'] ?? '' ) ),
				'_wpnonce' => sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ),
			]
		);
		// phpcs:enable
		if ( ! isset( $body['pdf'] ) ) {
			wp_die( esc_html( $body['message'] ), 'ShipFlow', [ 'response' => (int) $status, 'back_link' => true ] );
		}
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="shipflow-labels.pdf"' );
		header( 'Cache-Control: private, no-store' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body['pdf']; // phpcs:ignore WordPress.Security.EscapeOutput -- a PDF file.
		exit;
	}

	/** Changes when the order's address, phone or weight does: the kept form is then out of date. */
	private static function basis( \WC_Order $order ): string {
		return md5( wp_json_encode( [ $order->get_address( 'shipping' ), $order->get_address( 'billing' ), Order_Mapper::weight_grams( $order, 0 ) ] ) );
	}

	/** What an open page shows of the order. Items can change without a reload. */
	private static function stamp( \WC_Order $order ): string {
		return md5( wp_json_encode( [ self::basis( $order ), $order->get_total(), (float) $order->get_total_refunded(), $order->get_payment_method(), $order->get_currency() ] ) );
	}

	/** The saved view with its words. */
	private static function describe( \WC_Order $order ): array {
		$view                 = Shipments::view( $order );
		$view['status_label'] = Shipments::status_label( $view['status'] );
		$view['colour']       = Order_List::colour( $view );
		$view['problem']      = '';
		$issue                = Problems::for_order( $order );
		$view['issue']        = $issue ? Problems::label( $issue['category'] ) : '';
		if ( '' !== $view['failure_code'] ) {
			$view['problem'] = trim( self::failure( $view['failed_kind'], $view['failure_code'] ) . ' ' . self::fields( $view['field_hints'] ) );
		}
		return $view;
	}

	/** The carrier accounts as choices. An account is named only when its carrier has more than one. */
	public static function options( array $rows ): array {
		$accounts = [];
		foreach ( $rows as $row ) {
			$accounts[ $row['carrier']['code'] ][ $row['account']['id'] ] = true;
		}
		return array_map( static fn( $row ) => self::option( $row, count( $accounts[ $row['carrier']['code'] ] ) > 1 ), $rows );
	}

	/** One carrier account, as a choice. */
	private static function option( array $row, bool $named ): array {
		$reason = (string) ( $row['reason'] ?? '' );
		$notes  = [
			'collect_at_carrier_office' => __( 'The customer collects it from the carrier’s office.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'no_coverage_data'          => __( 'ShipFlow has no city list for this carrier. The carrier checks the address when you send.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'origin_not_covered'        => __( 'It does not cover the sender’s city.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'destination_not_covered'   => __( 'It does not cover this city.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'account_unavailable'       => __( 'The carrier account is not active in ShipFlow.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'service_unavailable'       => __( 'The service is not active in ShipFlow.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'shipment_incomplete'       => self::fields( $row['fields'] ?? [] ),
		];
		$name   = Shipments::localized( $row['carrier']['label'] ?? [] ) . ' · ' . Shipments::localized( $row['service']['label'] ?? [] ) . ( $named ? ' (' . $row['account']['name'] . ')' : '' );
		return [
			'name'    => $name,
			'ok'      => 'known_unsupported' !== $row['result'],
			'note'    => $notes[ $reason ] ?? $reason,
			'carrier' => [ 'code' => $row['carrier']['code'], 'service' => $row['service']['code'], 'account_id' => $row['account']['id'] ],
		];
	}

	private static function failure( string $kind, string $code ): string {
		$known = [
			'carrier_validation_failed'         => __( 'The carrier refused the shipment’s details.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'carrier_rejected'                  => __( 'The carrier refused the request.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'carrier_unsupported_operation'     => __( 'The carrier does not support this.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'carrier_unavailable'               => __( 'The carrier did not answer.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'carrier_execution_expired'         => __( 'The request waited too long and was not sent.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'carrier_account_disabled'          => __( 'The carrier account is disabled in ShipFlow.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'carrier_label_unavailable'         => __( 'The carrier cannot provide the label.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'carrier_label_not_found'           => __( 'The carrier has no label for this shipment.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'reconciled_not_performed'          => __( 'It did not happen at the carrier.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
		];
		$what  = [
			'create'         => __( 'Not sent.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'cancel'         => __( 'Not cancelled.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'generate_label' => __( 'No label. Ask for it again in ShipFlow.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
		];
		return trim( ( $what[ $kind ] ?? '' ) . ' ' . ( $known[ $code ] ?? $code ) );
	}

	/** Names the fields to fix, from the API's paths. */
	private static function fields( array $paths ): string {
		$names = [
			'short_address'    => __( 'short address', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'phone'            => __( 'phone', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'email'            => __( 'email', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'address'          => __( 'address', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'description'      => __( 'product names', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'declared_value'   => __( 'product prices', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'cash_on_delivery' => __( 'cash on delivery', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'parcels'          => __( 'weight', 'kodewrights-carrier-dispatch-for-woocommerce' ),
		];
		$out   = [];
		foreach ( $paths as $path ) {
			$parts = explode( '.', $path );
			$name  = $names[ end( $parts ) ] ?? null;
			if ( null === $name ) {
				$out[] = __( 'the shipment’s details', 'kodewrights-carrier-dispatch-for-woocommerce' );
			} elseif ( 'sender' === $parts[0] ) {
				/* translators: %s: a field, such as phone. */
				$out[] = sprintf( __( 'the sender’s %s', 'kodewrights-carrier-dispatch-for-woocommerce' ), $name );
			} else {
				$out[] = $name;
			}
		}
		/* translators: %s: a list of fields. */
		return $out ? sprintf( __( 'Check: %s.', 'kodewrights-carrier-dispatch-for-woocommerce' ), implode( __( ', ', 'kodewrights-carrier-dispatch-for-woocommerce' ), array_unique( $out ) ) ) : '';
	}

	private static function texts(): array {
		return [
			'test'          => __( 'Test mode: no real shipments', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'handled'       => __( 'Mark handled', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'city'          => __( 'City', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'search_city'   => __( 'Search the carriers’ cities', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'choose_city'   => __( 'Choose the city:', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'did_you_mean'  => __( 'Did you mean:', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'no_city'       => __( 'No carrier city has this name.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'city_chosen'   => __( 'City chosen', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'weight'        => __( 'Weight (kg)', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'phone'         => __( 'Customer’s phone', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'short_address' => __( 'Short address', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'short_help'    => __( 'Four letters and four digits. Some carriers, such as J&T, need it.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'cod'           => __( 'Cash on delivery', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'check'         => __( 'Check carriers', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'carriers'      => __( 'Carrier', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'no_account'    => __( 'Your ShipFlow account has no carrier account. Add one in ShipFlow.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'send'          => __( 'Send', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'sending'       => __( 'Sending to the carrier…', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'unknown'       => __( 'The carrier’s answer is not clear. ShipFlow is checking. Do not send this order another way yet.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'later'         => __( 'It takes longer than usual. This order updates by itself.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'save_first'    => __( 'The order has changes that are not saved. Press Update first.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'foreign'       => __( 'This shipment is in another ShipFlow account. Connect that account to follow it.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'listed'        => __( 'The carriers are listed. Choose one, then send.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'working'       => __( 'One moment…', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'tracking'      => __( 'Tracking number', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'copy'          => __( 'Copy', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'copied'        => __( 'Copied', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'tracking_page' => __( 'Tracking page', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'print'         => __( 'Print label', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'no_label'      => __( 'The label is not ready yet.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'cancel'        => __( 'Cancel shipment', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'cancel_sure'   => __( 'Cancel this shipment at the carrier?', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'cancel_self'   => __( 'This carrier has no way to cancel from here. Cancel the shipment in the carrier’s own portal, then confirm it in ShipFlow.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'open_shipflow' => __( 'Open ShipFlow', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'was_cancelled' => __( 'The last shipment was cancelled. You can send the order again.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'settings'      => __( 'Open the settings', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'offline'       => __( 'No answer. Check your connection and try again.', 'kodewrights-carrier-dispatch-for-woocommerce' ),
		];
	}
}
