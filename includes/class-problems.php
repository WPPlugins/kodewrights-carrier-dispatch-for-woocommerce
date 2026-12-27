<?php

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * The shipments of this store's orders that need the merchant, as a local
 * copy of ShipFlow's problem list. Admin screens read only the copy.
 */
final class Problems {
	public const OPTION = 'shipflow_problems';
	public const HOOK   = 'shipflow_refresh_problems';
	public const SLUG   = 'shipflow-problems';

	private const PAGES = 5;

	public static function init(): void {
		add_action( self::HOOK, [ self::class, 'refresh' ] );
		add_action(
			'admin_menu',
			static fn() => add_submenu_page( 'woocommerce', __( 'ShipFlow problems', 'kodewrights-carrier-dispatch-for-woocommerce' ), self::menu_title(), 'edit_shop_orders', self::SLUG, [ self::class, 'render' ] )
		);
		add_action( 'admin_post_shipflow_handled', [ self::class, 'post_handled' ] );
		add_action( 'admin_post_shipflow_check_problems', [ self::class, 'post_check' ] );
	}

	public static function url( array $args = [] ): string {
		return add_query_arg( [ 'page' => self::SLUG ] + $args, admin_url( 'admin.php' ) );
	}

	/** The menu item, with the count of problems when there are any. */
	public static function menu_title(): string {
		$count = count( self::rows() );
		return esc_html__( 'ShipFlow problems', 'kodewrights-carrier-dispatch-for-woocommerce' ) . ( $count ? ' <span class="awaiting-mod update-plugins count-' . (int) $count . '"><span class="processing-count">' . (int) $count . '</span></span>' : '' );
	}

	public static function render(): void {
		echo self::page( [ 'message' => sanitize_key( wp_unslash( $_GET['message'] ?? '' ) ) ] ); // phpcs:ignore WordPress.Security.EscapeOutput,WordPress.Security.NonceVerification -- page() escapes; reading only.
	}

	/** The page's HTML, from the local copy only. */
	public static function page( array $get ): string {
		$out = '<div class="wrap"><h1>' . esc_html__( 'ShipFlow problems', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</h1>';
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			return $out . self::notice( __( 'You cannot see these orders.', 'kodewrights-carrier-dispatch-for-woocommerce' ) ) . '</div>';
		}
		if ( ! Settings::ready() ) {
			return $out . self::notice( __( 'This store is not connected to ShipFlow. Open the ShipFlow settings and save them.', 'kodewrights-carrier-dispatch-for-woocommerce' ) ) . '</div>';
		}
		$out .= self::told( (string) ( $get['message'] ?? '' ) );
		$rows = self::rows();
		if ( ! $rows ) {
			$out .= '<p>' . esc_html__( 'No shipment needs you.', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</p>';
		} else {
			$out .= '<table class="widefat striped" style="max-width:70em"><thead><tr><th>' . esc_html__( 'Order', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</th><th>' . esc_html__( 'Problem', 'kodewrights-carrier-dispatch-for-woocommerce' )
				. '</th><th>' . esc_html__( 'Since', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</th><th>' . esc_html__( 'Carrier', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</th><th>' . esc_html__( 'Cash on delivery', 'kodewrights-carrier-dispatch-for-woocommerce' )
				. '</th><th></th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$order = wc_get_order( $row['order_id'] );
				if ( ! $order instanceof \WC_Order ) {
					continue;
				}
				$since = strtotime( $row['since'] );
				$cod   = is_array( $row['cod'] ) ? html_entity_decode( wp_strip_all_tags( wc_price( $row['cod']['amount_minor'] / 10 ** Order_Mapper::digits( $row['cod']['currency'] ), [ 'currency' => $row['cod']['currency'], 'decimals' => Order_Mapper::digits( $row['cod']['currency'] ) ] ) ) ) : '';
				$out  .= '<tr><td><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td>'
					. '<td>' . esc_html( self::label( $row['category'] ) ) . '</td>'
					. '<td>' . esc_html( $since ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $since ) : '' ) . '</td>'
					. '<td>' . esc_html( is_array( $row['carrier'] ) ? Shipments::localized( $row['carrier'] ) : '' ) . '</td>'
					. '<td>' . esc_html( $cod ) . '</td>'
					. '<td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="shipflow_handled"><input type="hidden" name="order_id" value="' . (int) $row['order_id'] . '">'
					. wp_nonce_field( 'shipflow_handled', '_wpnonce', true, false ) . '<button class="button">' . esc_html__( 'Mark handled', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</button></form></td></tr>';
			}
			$out .= '</tbody></table>';
		}
		$checked = self::checked();
		/* translators: %s: a date and time. */
		$out .= '<p>' . esc_html( $checked ? sprintf( __( 'Last checked: %s', 'kodewrights-carrier-dispatch-for-woocommerce' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $checked ) ) : __( 'Not checked yet.', 'kodewrights-carrier-dispatch-for-woocommerce' ) ) . '</p>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="shipflow_check_problems">'
			. wp_nonce_field( 'shipflow_check_problems', '_wpnonce', true, false ) . '<button class="button">' . esc_html__( 'Check now', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</button></form>';
		return $out . '</div>';
	}

	/**
	 * Marks the order's problem handled at ShipFlow.
	 *
	 * @return string What to tell the merchant.
	 * @throws Api_Error When ShipFlow refuses it or does not answer.
	 */
	public static function handle( int $order_id ): string {
		return self::text( self::mark( $order_id ) );
	}

	public static function post_handled(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'shipflow_handled' ) ) {
			wp_die( esc_html__( 'Reload the page and try again.', 'kodewrights-carrier-dispatch-for-woocommerce' ), 'ShipFlow', [ 'response' => 403, 'back_link' => true ] );
		}
		try {
			$key = self::mark( absint( $_POST['order_id'] ?? 0 ) );
		} catch ( Api_Error $e ) {
			set_transient( self::error_key(), Settings::explain( $e ), MINUTE_IN_SECONDS );
			$key = 'error';
		}
		wp_safe_redirect( self::url( [ 'message' => $key ] ) );
		exit;
	}

	public static function post_check(): void {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'shipflow_check_problems' ) ) {
			wp_die( esc_html__( 'Reload the page and try again.', 'kodewrights-carrier-dispatch-for-woocommerce' ), 'ShipFlow', [ 'response' => 403, 'back_link' => true ] );
		}
		if ( ! self::waiting() ) {
			as_enqueue_async_action( self::HOOK, [], 'shipflow' );
		}
		wp_safe_redirect( self::url( [ 'message' => 'checking' ] ) );
		exit;
	}

	/** One of handled, gone, changed, none. */
	private static function mark( int $order_id ): string {
		$order = $order_id ? wc_get_order( $order_id ) : null;
		$row   = $order instanceof \WC_Order ? self::for_order( $order ) : null;
		if ( ! $row ) {
			// The page was older than the copy: show the copy again after a check.
			self::soon();
			return 'none';
		}
		try {
			Settings::client()->request( 'POST', '/v1/shipments/' . rawurlencode( $row['shipment_id'] ) . '/problem/handled', [ 'version' => $row['version'] ], wp_generate_uuid4() );
			$key = 'handled';
		} catch ( Api_Error $e ) {
			if ( 409 === $e->status && 'shipment_problem_conflict' === $e->error_code ) {
				self::soon();
				return 'changed';
			}
			if ( 404 !== $e->status || 'shipment_problem_not_found' !== $e->error_code ) {
				throw $e;
			}
			$key = 'gone';
		}
		$copy         = (array) get_option( self::OPTION, [] );
		$copy['rows'] = array_values( array_filter( self::rows(), static fn( $r ) => $r['shipment_id'] !== $row['shipment_id'] ) );
		update_option( self::OPTION, $copy, false );
		return $key;
	}

	private static function text( string $key ): string {
		switch ( $key ) {
			case 'handled':
			case 'gone':
				return __( 'Marked handled.', 'kodewrights-carrier-dispatch-for-woocommerce' );
			case 'changed':
			case 'none':
				return __( 'This problem changed. Check it again.', 'kodewrights-carrier-dispatch-for-woocommerce' );
			case 'checking':
				return __( 'ShipFlow is checking. Reload this page in a minute.', 'kodewrights-carrier-dispatch-for-woocommerce' );
		}
		return __( 'No shipment needs you.', 'kodewrights-carrier-dispatch-for-woocommerce' );
	}

	/** The notice for a message key from the URL; nothing for an unknown one. */
	private static function told( string $key ): string {
		if ( 'error' === $key ) {
			$text = get_transient( self::error_key() );
			delete_transient( self::error_key() );
			return is_string( $text ) ? self::notice( $text ) : '';
		}
		if ( ! in_array( $key, [ 'handled', 'gone', 'changed', 'none', 'checking' ], true ) ) {
			return '';
		}
		return self::notice( self::text( $key ), in_array( $key, [ 'handled', 'gone' ], true ) ? 'success' : ( in_array( $key, [ 'changed', 'none' ], true ) ? 'warning' : 'info' ) );
	}

	private static function error_key(): string {
		return 'shipflow_problems_error_' . get_current_user_id();
	}

	private static function notice( string $text, string $kind = 'error' ): string {
		return '<div class="notice notice-' . esc_attr( $kind ) . ' inline"><p>' . esc_html( $text ) . '</p></div>';
	}

	/** @return array<int, array> */
	public static function rows(): array {
		// A copy of the site shows nothing: its rows belong to the live store.
		return Settings::ready() ? (array) ( get_option( self::OPTION, [] )['rows'] ?? [] ) : [];
	}

	/** When the copy was last refreshed, 0 when never. */
	public static function checked(): int {
		return (int) ( get_option( self::OPTION, [] )['checked'] ?? 0 );
	}

	public static function for_order( \WC_Order $order ): ?array {
		$id = Shipments::id( $order );
		foreach ( '' === $id ? [] : self::rows() as $row ) {
			if ( $row['shipment_id'] === $id ) {
				return $row;
			}
		}
		return null;
	}

	/** Reads the open problems and keeps those of this store's orders. */
	public static function refresh(): void {
		if ( ! Settings::ready() ) {
			return;
		}
		// shortcut: 500 problems at most, page further when a store has more open at once.
		$rows   = [];
		$cursor = null;
		try {
			for ( $page = 0; $page < self::PAGES; $page++ ) {
				$answer = Settings::client()->request( 'GET', '/v1/shipment-problems?limit=100' . ( null === $cursor ? '' : '&cursor=' . rawurlencode( $cursor ) ) );
				$problems = (array) ( $answer['data'] ?? [] );
				$orders   = self::orders( array_map( static fn( $p ) => (string) $p['shipment_id'], $problems ) );
				foreach ( $problems as $problem ) {
					$order = $orders[ (string) $problem['shipment_id'] ] ?? null;
					if ( $order ) {
						$rows[] = [
							'order_id'    => $order->get_id(),
							'shipment_id' => (string) $problem['shipment_id'],
							'category'    => (string) $problem['category'],
							'since'       => (string) $problem['since'],
							'carrier'     => $problem['carrier']['label'] ?? null,
							'cod'         => $problem['cash_on_delivery'] ?? null,
							'version'     => (int) $problem['version'],
						];
					}
				}
				$cursor = $answer['next_cursor'] ?? null;
				if ( ! is_string( $cursor ) || '' === $cursor ) {
					break;
				}
			}
		} catch ( Api_Error $e ) {
			return;
		}
		update_option( self::OPTION, [ 'rows' => $rows, 'checked' => time() ], false );
	}

	/** Refreshes the copy in a minute, once however many events arrive. A running refresh may have read too early, so it does not count. */
	public static function soon(): void {
		if ( ! self::waiting() ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::HOOK, [], 'shipflow' );
		}
	}

	private static function waiting(): bool {
		return (bool) as_get_scheduled_actions( [ 'hook' => self::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1 ], 'ids' );
	}

	/**
	 * This store's orders of the shipments, in one query.
	 *
	 * @param string[] $shipment_ids The shipments.
	 * @return array<string, \WC_Order> By shipment ID.
	 */
	private static function orders( array $shipment_ids ): array {
		if ( ! $shipment_ids ) {
			return [];
		}
		$found = wc_get_orders(
			[
				'type'         => 'shop_order',
				'limit'        => -1,
				// phpcs:ignore WordPress.DB.SlowDBQuery -- both order storages read these.
				'meta_key'     => '_shipflow_shipment_id',
				'meta_value'   => array_values( array_unique( $shipment_ids ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => 'IN',
			]
		);
		$by = [];
		foreach ( $found as $order ) {
			$by[ Shipments::id( $order ) ] = $order;
		}
		return $by;
	}

	/** A problem category in words. An unknown one is shown as it is. */
	public static function label( string $category ): string {
		$labels = [
			'delivery_failed'    => __( 'Delivery failed', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'lost_or_damaged'    => __( 'Lost or damaged', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'carrier_exception'  => __( 'Problem at the carrier', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'operation_failed'   => __( 'A request failed', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'outcome_unknown'    => __( 'ShipFlow is checking', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'delivery_attempted' => __( 'Delivery attempted', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'on_hold'            => __( 'On hold', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'no_carrier_update'  => __( 'No news from the carrier', 'kodewrights-carrier-dispatch-for-woocommerce' ),
			'return_in_progress' => __( 'On its way back', 'kodewrights-carrier-dispatch-for-woocommerce' ),
		];
		return $labels[ $category ] ?? $category;
	}
}
