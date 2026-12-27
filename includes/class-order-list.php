<?php
/**
 * The ShipFlow column in the orders list.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Order_List {
	// WooCommerce's own status colours, so the column matches the list.
	private const COLOURS = [
		'delivered'          => 'status-processing',
		'delivery_attempted' => 'status-on-hold',
		'on_hold'            => 'status-on-hold',
		'return_requested'   => 'status-on-hold',
		'return_in_transit'  => 'status-on-hold',
		'exception'          => 'status-failed',
		'delivery_failed'    => 'status-failed',
		'returned'           => 'status-failed',
		'lost'               => 'status-failed',
		'damaged'            => 'status-failed',
		'cancelled'          => 'status-cancelled',
		'draft'              => 'status-cancelled',
	];

	public static function init(): void {
		// The first pair is for WooCommerce's order tables, the second for orders kept as posts.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', [ self::class, 'columns' ] );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', [ self::class, 'cell' ], 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', [ self::class, 'columns' ] );
		add_action( 'manage_shop_order_posts_custom_column', [ self::class, 'cell' ], 10, 2 );
	}

	public static function columns( array $columns ): array {
		$out = [];
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out['shipflow'] = 'ShipFlow';
			}
		}
		return $out + [ 'shipflow' => 'ShipFlow' ];
	}

	/** @param \WC_Order|int $order The order, or its ID when orders are posts. */
	public static function cell( string $column, $order ): void {
		if ( 'shipflow' !== $column ) {
			return;
		}
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order );
		$view  = $order instanceof \WC_Order ? Shipments::view( $order ) : [ 'state' => 'none' ];
		$auto = $order instanceof \WC_Order && in_array( $view['state'], Bulk::UNSENT, true ) ? Bulk::result( $order, Bulk::AUTO ) : null;
		if ( 'needs_you' === ( $auto['result'] ?? '' ) ) {
			printf( '<mark class="order-status status-on-hold" title="%s"><span>%s</span></mark>', esc_attr( $auto['message'] ), esc_html__( 'Needs you', 'kodewrights-carrier-dispatch-for-woocommerce' ) );
			return;
		}
		if ( 'none' === $view['state'] ) {
			echo '<span aria-hidden="true">–</span><span class="screen-reader-text">' . esc_html__( 'No shipment', 'kodewrights-carrier-dispatch-for-woocommerce' ) . '</span>';
			return;
		}
		$label = 'failed' === $view['state'] ? __( 'Not sent', 'kodewrights-carrier-dispatch-for-woocommerce' ) : Shipments::status_label( $view['status'] );
		printf( '<mark class="order-status %s shipflow-%s"><span>%s</span></mark>', esc_attr( self::colour( $view ) ), esc_attr( $view['status'] ), esc_html( $label ) );
		if ( '' === $view['tracking_number'] ) {
			return;
		}
		$number = '' === $view['tracking_url']
			? esc_html( $view['tracking_number'] )
			: sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( $view['tracking_url'] ), esc_html( $view['tracking_number'] ) );
		// One line, cut short; the full number shows on hover and is read out whole.
		printf( '<br><small dir="ltr" title="%s" style="display:inline-block;max-width:16ch;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;vertical-align:bottom">%s</small>', esc_attr( $view['tracking_number'] ), $number ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
	}

	/** The WooCommerce status class that colours a shipment's status. */
	public static function colour( array $view ): string {
		return 'failed' === $view['state'] ? 'status-failed' : ( self::COLOURS[ $view['status'] ] ?? 'status-completed' );
	}
}
