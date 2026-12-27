<?php
/**
 * Bulk send: the action in the orders list, the carrier choice and the results.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Bulk_Page {
	public const SLUG    = 'shipflow-bulk';
	private const ACTION = 'shipflow_send';
	private const PRINT  = 'shipflow_print';
	private const MOST   = 100;
	// Orders still being sent are read again from ShipFlow, a few per page load.
	private const REFRESH = 2;

	public static function init(): void {
		// The first pair is for WooCommerce's order tables, the second for orders kept as posts.
		foreach ( [ 'woocommerce_page_wc-orders', 'edit-shop_order' ] as $screen ) {
			add_filter( "bulk_actions-$screen", [ self::class, 'actions' ] );
			add_filter( "handle_bulk_actions-$screen", [ self::class, 'open' ], 10, 3 );
		}
		add_action( 'admin_menu', static fn() => add_submenu_page( '', 'ShipFlow', 'ShipFlow', 'edit_shop_orders', self::SLUG, [ self::class, 'render' ] ) );
		// WooCommerce's styles, for the status colours of the orders list.
		add_filter( 'woocommerce_screen_ids', static fn( $ids ) => array_merge( $ids, [ 'admin_page_' . self::SLUG ] ) );
		// A page outside the menu has no title of its own.
		add_filter( 'admin_title', static fn( $title ) => self::SLUG === sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ? __( 'Send with ShipFlow', 'kodewrights-carrier-dispatch-for-woocommerce' ) . ' ' . $title : $title ); // phpcs:ignore WordPress.Security.NonceVerification -- reading only.
		add_action(
			'admin_post_shipflow_bulk',
			static function () {
				// phpcs:disable WordPress.Security.NonceVerification -- queue() checks it.
				$url = self::queue(
					[
						'nonce'  => sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
						'orders' => sanitize_text_field( wp_unslash( $_POST['orders'] ?? '' ) ),
						'choice' => sanitize_text_field( wp_unslash( $_POST['choice'] ?? '' ) ),
					]
				);
				// phpcs:enable
				if ( is_wp_error( $url ) ) {
					wp_die( esc_html( $url->get_error_message() ), (int) $url->get_error_data()['status'] );
				}
				wp_safe_redirect( $url );
				exit;
			}
		);
	}

	public static function actions( array $actions ): array {
		return $actions + [
			self::ACTION => __( 'Send with ShipFlow', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			self::PRINT  => __( 'Print ShipFlow labels', 'kodewrights-carrier-dispatch-for-woocommerce' ),
		];
	}

	public static function open( string $redirect, string $action, array $ids ): string {
		if ( self::PRINT === $action ) {
			return add_query_arg( [ 'page' => self::SLUG, 'print' => rawurlencode( implode( ',', array_map( 'intval', $ids ) ) ) ], admin_url( 'admin.php' ) );
		}
		if ( self::ACTION !== $action ) {
			return $redirect;
		}
		return add_query_arg( [ 'page' => self::SLUG, 'orders' => rawurlencode( implode( ',', array_map( 'intval', $ids ) ) ) ], admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- reading only.
		$get = [
			'orders' => sanitize_text_field( wp_unslash( $_GET['orders'] ?? '' ) ),
			'batch'  => sanitize_text_field( wp_unslash( $_GET['batch'] ?? '' ) ),
		];
		if ( isset( $_GET['print'] ) ) {
			$get['print'] = sanitize_text_field( wp_unslash( $_GET['print'] ) );
		}
		// phpcs:enable
		echo self::page( $get ); // phpcs:ignore WordPress.Security.EscapeOutput -- page() escapes.
	}

	/**
	 * Queues one job per order.
	 *
	 * @param array $post nonce, orders, choice.
	 * @return string|\WP_Error The results page, or why nothing was queued.
	 */
	public static function queue( array $post ) {
		if ( ! wp_verify_nonce( sanitize_text_field( $post['nonce'] ?? '' ), 'shipflow_bulk' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return new \WP_Error( 'shipflow_forbidden', __( 'You cannot send these orders. Reload the page and try again.', 'kodewrights-carrier-dispatch-for-woocommerce' ), [ 'status' => 403 ] );
		}
		$ids    = self::ids( (string) ( $post['orders'] ?? '' ) );
		$choice = sanitize_text_field( $post['choice'] ?? '' );
		$error  = self::too_many( $ids );
		if ( '' !== $error ) {
			return new \WP_Error( 'shipflow_orders', $error, [ 'status' => 400 ] );
		}
		if ( ! preg_match( '/^[^|]+\|[^|]+\|[^|]+$/', $choice ) ) {
			return new \WP_Error( 'shipflow_choice', __( 'Choose a carrier.', 'kodewrights-carrier-dispatch-for-woocommerce' ), [ 'status' => 400 ] );
		}
		// A second click on Send opens the first click's results instead of a second batch.
		$again = 'shipflow_bulk_' . md5( get_current_user_id() . '|' . implode( ',', $ids ) . '|' . $choice );
		$url   = get_transient( $again );
		if ( is_string( $url ) ) {
			return $url;
		}
		$batch = wp_generate_uuid4();
		foreach ( $ids as $id ) {
			as_enqueue_async_action( Bulk::HOOK, [ $id, $batch, $choice ], 'shipflow' );
		}
		$url = add_query_arg( [ 'page' => self::SLUG, 'orders' => rawurlencode( implode( ',', $ids ) ), 'batch' => $batch ], admin_url( 'admin.php' ) );
		set_transient( $again, $url, 2 * MINUTE_IN_SECONDS );
		return $url;
	}

	/** The page's HTML: the carrier choice, a batch's results, or print buttons. */
	public static function page( array $get ): string {
		$print = isset( $get['print'] );
		$out   = '<div class="wrap"><h1>' . esc_html( $print ? __( 'Print ShipFlow labels', 'kodewrights-carrier-dispatch-for-woocommerce' ) : __( 'Send with ShipFlow', 'kodewrights-carrier-dispatch-for-woocommerce' ) ) . '</h1>';
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return $out . self::notice( __( 'You cannot send orders.', 'kodewrights-carrier-dispatch-for-woocommerce' ) ) . '</div>';
		}
		if ( ! Settings::ready() ) {
			return $out . self::notice( __( 'This store is not connected to ShipFlow. Open the ShipFlow settings and save them.', 'kodewrights-carrier-dispatch-for-woocommerce' ) ) . '</div>';
		}
		$ids   = self::ids( (string) ( $print ? $get['print'] : ( $get['orders'] ?? '' ) ) );
		$error = self::too_many( $ids );
		if ( '' !== $error ) {
			return $out . self::notice( $error ) . '</div>';
		}
		if ( $print ) {
			return $out . '<p>' . self::print_links( $ids ) . '</p></div>';
		}
		$batch = preg_replace( '/[^a-f0-9-]/', '', (string) ( $get['batch'] ?? '' ) );
		return $out . ( '' !== $batch ? self::results( $ids, $batch ) : self::choose( $ids ) ) . '</div>';
	}

	private static function choose( array $ids ): string {
		try {
			$carriers = Bulk::carriers();
		} catch ( Api_Error $e ) {
			return self::notice(
				403 === $e->status
					? sprintf( /* translators: %s: a permission name. */ __( 'Sending many orders at once needs the %s permission on the API key. Make a new key in ShipFlow with it and save it in the ShipFlow settings.', 'kodewrights-carrier-dispatch-for-woocommerce' ), 'carriers:read' )
					: Settings::explain( $e )
			);
		}
		if ( ! $carriers ) {
			return self::notice( __( 'Your ShipFlow account has no active carrier account.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
		}
		$options = '';
		foreach ( $carriers as $c ) {
			$options .= '<option value="' . esc_attr( $c['value'] ) . '">' . esc_html( $c['name'] ) . '</option>';
		}
		$orders = '';
		foreach ( $ids as $id ) {
			$order   = wc_get_order( $id );
			$orders .= $order instanceof \WC_Order ? '<li><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></li>' : '';
		}
		return '<p>' . esc_html__( 'Each order is checked and sent as in its ShipFlow box. An order that cannot be sent as it is stops, says why, and the others go on.', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</p>'
			. ( Settings::is_test() ? '<p><mark>' . esc_html__( 'Test mode: no real shipments', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</mark></p>' : '' )
			. '<ul style="columns:12em">' . $orders . '</ul>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="shipflow_bulk"><input type="hidden" name="orders" value="' . esc_attr( implode( ',', $ids ) ) . '">'
			. '<input type="hidden" name="nonce" value="' . esc_attr( wp_create_nonce( 'shipflow_bulk' ) ) . '">'
			. '<p><label for="shipflow-choice"><strong>' . esc_html__( 'Carrier', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</strong></label><br><select id="shipflow-choice" name="choice" required>' . $options . '</select></p>'
			. '<p><button type="submit" class="button button-primary">' . esc_html( sprintf( /* translators: %d: number of orders. */ __( 'Send the orders (%d)', 'kodewrights-carrier-dispatch-for-woocommerce' ), count( $ids ) ) ) . '</button></p></form>';
	}

	private static function results( array $ids, string $batch ): string {
		$orders  = array_filter( array_map( 'wc_get_order', $ids ), static fn( $o ) => $o instanceof \WC_Order );
		$results = [];
		$sending = [];
		foreach ( $orders as $order ) {
			$results[ $order->get_id() ] = Bulk::result( $order, $batch );
			if ( 'sent' === ( $results[ $order->get_id() ]['result'] ?? '' ) && 'sending' === Shipments::view( $order )['state'] ) {
				$sending[] = $order;
			}
		}
		// Webhooks and the hourly check also update them: a page load reads only a few.
		shuffle( $sending );
		foreach ( array_slice( $sending, 0, self::REFRESH ) as $order ) {
			try {
				Shipments::refresh( $order );
			} catch ( Api_Error $e ) {
				unset( $e );
			}
		}

		$rows    = '';
		$sent    = [];
		$waiting = false;
		$moving  = false;
		foreach ( $orders as $order ) {
			$result = $results[ $order->get_id() ];
			if ( null === $result ) {
				$waiting = true;
				$cell    = esc_html__( 'Waiting', 'kodewrights-carrier-dispatch-for-woocommerce' );
			} elseif ( 'needs_you' === $result['result'] ) {
				$cell = '<mark class="order-status status-on-hold"><span>' . esc_html__( 'Needs you', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</span></mark> ' . esc_html( $result['message'] );
			} else {
				$sent[] = $order->get_id();
				$view   = Order_Box::data( $order )['view'];
				$moving = $moving || 'sending' === $view['state'];
				$cell   = '<mark class="order-status ' . esc_attr( $view['colour'] ) . '"><span>' . esc_html( 'failed' === $view['state'] ? __( 'Not sent', 'kodewrights-carrier-dispatch-for-woocommerce' ) : $view['status_label'] ) . '</span></mark> ' . esc_html( $view['problem'] );
			}
			$rows .= '<tr><td><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td><td>' . $cell . '</td></tr>';
		}

		$top = '';
		if ( $waiting ) {
			$jobs = array_filter( as_get_scheduled_actions( [ 'hook' => Bulk::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ] ), static fn( $a ) => ( $a->get_args()[1] ?? '' ) === $batch );
			$late = array_filter( $jobs, static fn( $a ) => $a->get_schedule()->get_date() && $a->get_schedule()->get_date()->getTimestamp() < time() - 5 * MINUTE_IN_SECONDS );
			if ( $late ) {
				$top = self::notice( __( 'The orders wait for WordPress to run them, and it has not for five minutes. Check that WP-Cron runs on this site, or run them in WooCommerce > Status > Scheduled Actions.', 'kodewrights-carrier-dispatch-for-woocommerce' ) )
					. '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=action-scheduler&status=pending&s=' . Bulk::HOOK ) ) . '">' . esc_html__( 'Scheduled Actions', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</a></p>';
			} elseif ( ! $jobs ) {
				$top = self::notice( __( 'Some orders stopped without a result. Open them to send them from their ShipFlow box.', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
			} else {
				$moving = true;
			}
		}
		$list = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order';
		return ( $moving ? '<meta http-equiv="refresh" content="10">' . self::notice( __( 'Sending. This page updates by itself.', 'kodewrights-carrier-dispatch-for-woocommerce' ), 'info' ) : '' ) . $top
			. '<table class="widefat striped" style="max-width:60em"><thead><tr><th>' . esc_html__( 'Order', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</th><th>ShipFlow</th></tr></thead><tbody>' . $rows . '</tbody></table>'
			. '<p>' . self::print_links( $sent ) . '<a class="button" href="' . esc_url( admin_url( $list ) ) . '">' . esc_html__( 'Back to orders', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</a></p>';
	}

	/** Print buttons for the orders, one per Shipments::MOST_LABELS. */
	public static function print_links( array $ids ): string {
		$groups = array_chunk( array_values( $ids ), Shipments::MOST_LABELS );
		$out    = '';
		foreach ( $groups as $i => $group ) {
			$label = 1 === count( $groups )
				? __( 'Print labels', 'kodewrights-carrier-dispatch-for-woocommerce' )
				: sprintf( /* translators: 1: first order's position, 2: last order's position. */ __( 'Print labels (%1$d–%2$d)', 'kodewrights-carrier-dispatch-for-woocommerce' ), $i * Shipments::MOST_LABELS + 1, $i * Shipments::MOST_LABELS + count( $group ) );
			$out  .= '<a class="button" target="_blank" href="' . esc_url( Order_Box::labels_url( $group ) ) . '">' . esc_html( $label ) . '</a> ';
		}
		return $out;
	}

	/** @return int[] */
	private static function ids( string $list ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', explode( ',', $list ) ) ) ) );
	}

	private static function too_many( array $ids ): string {
		if ( ! $ids ) {
			return __( 'Choose orders in the orders list first.', 'kodewrights-carrier-dispatch-for-woocommerce' );
		}
		/* translators: %d: the most orders in one send. */
		return count( $ids ) > self::MOST ? sprintf( __( 'Choose at most %d orders at once.', 'kodewrights-carrier-dispatch-for-woocommerce' ), self::MOST ) : '';
	}

	private static function notice( string $text, string $kind = 'error' ): string {
		return '<div class="notice notice-' . esc_attr( $kind ) . ' inline"><p>' . esc_html( $text ) . '</p></div>';
	}
}
