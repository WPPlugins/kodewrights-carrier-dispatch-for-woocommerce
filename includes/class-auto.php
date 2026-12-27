<?php
/**
 * Automatic send: an order that becomes Processing is sent with the carrier chosen in the settings.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Auto {
	private const PICKUP = [ 'local_pickup', 'pickup_location' ];

	public static function init(): void {
		add_action( 'woocommerce_order_status_processing', [ self::class, 'queue' ] );
	}

	/** Queues the bulk send job for the order, unless it is not one to send. */
	public static function queue( int $order_id ): void {
		$choice = Settings::get()['auto_send'];
		$order  = wc_get_order( $order_id );
		if ( '' === $choice || ! Settings::ready() || ! $order instanceof \WC_Order || ! in_array( Shipments::view( $order )['state'], Bulk::UNSENT, true ) || ! self::ships( $order ) || self::waiting( $order_id ) ) {
			return;
		}
		// A new try: the earlier result would end it at once.
		Bulk::forget( $order, Bulk::AUTO );
		as_enqueue_async_action( Bulk::HOOK, [ $order_id, Bulk::AUTO, $choice ], 'shipflow' );
	}

	/** Whether the order has something to ship and is not picked up at the store. */
	private static function ships( \WC_Order $order ): bool {
		foreach ( $order->get_shipping_methods() as $line ) {
			if ( in_array( $line->get_method_id(), self::PICKUP, true ) ) {
				return false;
			}
		}
		foreach ( $order->get_items() as $item ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
			if ( $product && ! $product->is_virtual() ) {
				return true;
			}
		}
		return false;
	}

	/** Whether an automatic send of the order is already queued, retries included. */
	private static function waiting( int $order_id ): bool {
		// shortcut: reads every pending send job, filter by args in SQL if stores queue thousands at once.
		foreach ( as_get_scheduled_actions( [ 'hook' => Bulk::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ] ) as $action ) {
			$args = $action->get_args();
			if ( ( $args[0] ?? 0 ) === $order_id && ( $args[1] ?? '' ) === Bulk::AUTO ) {
				return true;
			}
		}
		return false;
	}
}
