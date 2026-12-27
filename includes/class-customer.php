<?php
/**
 * Tracking on the customer's order page and in the order emails.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Customer {
	public static function init(): void {
		add_action( 'woocommerce_order_details_after_order_table', static fn( $order ) => self::show( $order, false ) );
		add_action( 'woocommerce_email_after_order_table', static fn( $order, $to_admin, $plain ) => self::show( $order, (bool) $plain ), 10, 3 );
	}

	private static function show( \WC_Order $order, bool $plain ): void {
		$view = Shipments::view( $order );
		if ( '' === $view['tracking_number'] ) {
			return;
		}
		$title = __( 'Shipment', 'kodewrights-carrier-dispatch-for-woocommerce' );
		$track = __( 'Track the shipment', 'kodewrights-carrier-dispatch-for-woocommerce' );
		if ( $plain ) {
			echo "\n" . esc_html( "$title: {$view['carrier']} {$view['tracking_number']}" ) . "\n";
			echo '' !== $view['tracking_url'] ? esc_html( $track ) . ': ' . esc_url_raw( $view['tracking_url'] ) . "\n" : '';
			return;
		}
		echo '<section class="shipflow-tracking"><h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $view['carrier'] ) . ' <bdi dir="ltr">' . esc_html( $view['tracking_number'] ) . '</bdi>';
		if ( '' !== $view['tracking_url'] ) {
			echo '<br><a href="' . esc_url( $view['tracking_url'] ) . '">' . esc_html( $track ) . '</a>';
		}
		echo '</p></section>';
	}
}
