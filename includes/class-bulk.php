<?php
/**
 * One order of a bulk send, run by Action Scheduler.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Bulk {
	public const HOOK    = 'shipflow_bulk_send';
	// The batch of automatic sends: one per order, tried again on the next Processing.
	public const AUTO    = 'auto';
	// Shipment states of an order not sent yet: no shipment, a draft, or a refused send.
	public const UNSENT  = [ 'none', 'draft', 'failed' ];
	private const RESULT = '_shipflow_bulk';
	private const KEEP   = 20;
	private const TRIES  = 3;

	public static function init(): void {
		add_action( self::HOOK, [ self::class, 'send' ], 10, 4 );
	}

	/**
	 * The account's active carrier accounts and their services, as choices.
	 *
	 * @throws Api_Error 403 when the key lacks carriers:read.
	 */
	public static function carriers(): array {
		return self::choices( Settings::client()->request( 'GET', '/v1/settings/carrier-accounts' )['data'] ?? [] );
	}

	/** Active carrier accounts and their services, as choices: value "account|code|service", and name. */
	public static function choices( array $accounts ): array {
		$accounts = array_filter( $accounts, static fn( $a ) => 'active' === $a['state'] );
		$count    = array_count_values( array_map( static fn( $a ) => $a['carrier']['code'], $accounts ) );
		$out      = [];
		foreach ( $accounts as $a ) {
			foreach ( $a['services'] as $s ) {
				$out[] = [
					'value' => implode( '|', [ $a['id'], $a['carrier']['code'], $s['code'] ] ),
					'name'  => Shipments::localized( $a['carrier']['label'] ) . ' · ' . Shipments::localized( $s['label'] ) . ( $count[ $a['carrier']['code'] ] > 1 ? ' (' . $a['name'] . ')' : '' ),
				];
			}
		}
		return $out;
	}

	/**
	 * Sends one order with the chosen carrier, as the order box would, and keeps the result.
	 *
	 * @param string $choice "account_id|carrier code|service code".
	 * @param int    $tries  Earlier runs that ShipFlow did not answer.
	 */
	public static function send( int $order_id, string $batch, string $choice, int $tries = 0 ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || null !== self::result( $order, $batch ) ) {
			return;
		}
		// Turned off while the job waited: the merchant no longer wants it sent.
		if ( self::AUTO === $batch && '' === Settings::get()['auto_send'] ) {
			return;
		}
		try {
			$message = self::try_send( $order, $choice, $tries );
			$result  = '' === $message ? 'sent' : 'needs_you';
		} catch ( \DomainException $e ) {
			[ $result, $message ] = [ 'needs_you', $e->getMessage() ];
		} catch ( Api_Error $e ) {
			// A short outage: the same run again in a minute, with the same keys, so nothing is sent twice.
			if ( ( 0 === $e->status || 429 === $e->status || $e->status >= 500 ) && $tries < self::TRIES ) {
				as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::HOOK, [ $order_id, $batch, $choice, $tries + 1 ], 'shipflow' );
				return;
			}
			[ $result, $message ] = [ 'needs_you', Settings::explain( $e ) ];
		} catch ( \Throwable $e ) {
			// Without a result the page would wait for ever.
			[ $result, $message ] = [ 'needs_you', __( 'Something went wrong while sending. Open the order to send it from its ShipFlow box.', 'kodewrights-carrier-dispatch-for-woocommerce' ) ];
		}
		$order   = wc_get_order( $order_id );
		$results = (array) ( $order->get_meta( self::RESULT ) ? $order->get_meta( self::RESULT ) : [] );
		unset( $results[ $batch ] );
		$results[ $batch ] = [ 'result' => $result, 'message' => $message ];
		$order->update_meta_data( self::RESULT, array_slice( $results, -self::KEEP, null, true ) );
		$order->save_meta_data();
		if ( self::AUTO === $batch && 'needs_you' === $result ) {
			/* translators: %s: why the order was not sent. */
			$order->add_order_note( esc_html( sprintf( __( 'ShipFlow could not send this order automatically: %s', 'kodewrights-carrier-dispatch-for-woocommerce' ), $message ) ) );
		}
	}

	/** Removes the batch's result for the order. */
	public static function forget( \WC_Order $order, string $batch ): void {
		$results = $order->get_meta( self::RESULT );
		if ( is_array( $results ) && isset( $results[ $batch ] ) ) {
			unset( $results[ $batch ] );
			$order->update_meta_data( self::RESULT, $results );
			$order->save_meta_data();
		}
	}

	/** The batch's result for the order: result (sent, needs_you) and message; null while waiting. */
	public static function result( \WC_Order $order, string $batch ): ?array {
		$results = $order->get_meta( self::RESULT );
		return is_array( $results ) && ! empty( $results[ $batch ] ) ? $results[ $batch ] : null;
	}

	/** '' when sent, else what the merchant must do. */
	private static function try_send( \WC_Order $order, string $choice, int $tries ): string {
		$view = Shipments::refresh( $order );
		// A run again after an outage: the earlier run's send may have arrived.
		if ( $tries > 0 && in_array( $view['state'], [ 'sending', 'sent' ], true ) ) {
			return '';
		}
		if ( 'unknown' === $view['state'] ) {
			return __( 'ShipFlow is checking whether the carrier took this shipment. Wait for the answer before sending again.', 'kodewrights-carrier-dispatch-for-woocommerce' );
		}
		if ( ! in_array( $view['state'], self::UNSENT, true ) ) {
			return __( 'The order already has a shipment.', 'kodewrights-carrier-dispatch-for-woocommerce' );
		}
		$form = Order_Box::data( $order )['form'];
		if ( '' === $form['city_id'] ) {
			$exact           = array_values( array_filter( Shipments::cities( (string) $form['city_name'] ), static fn( $c ) => $c['exact'] ) );
			$form['city_id'] = 1 === count( $exact ) ? $exact[0]['id'] : '';
		}
		if ( '' === $form['city_id'] ) {
			/* translators: %s: the city as the customer wrote it. */
			return sprintf( __( 'The city “%s” does not match one ShipFlow city. Choose it in the order.', 'kodewrights-carrier-dispatch-for-woocommerce' ), $form['city_name'] );
		}
		$found = Shipments::options(
			$order,
			[
				'city_id'       => $form['city_id'],
				'weight_grams'  => (int) round( (float) $form['weight'] * 1000 ),
				'phone'         => (string) $form['phone'],
				'short_address' => (string) $form['short_address'],
			]
		);
		[ $account, $code, $service ] = array_pad( explode( '|', $choice ), 3, '' );
		$carrier                      = [ 'code' => $code, 'service' => $service, 'account_id' => $account ];
		$option                       = current( array_filter( Order_Box::options( $found['rows'] ), static fn( $o ) => $o['carrier'] === $carrier ) );
		if ( ! $option ) {
			return __( 'The chosen carrier account is not offered for this order.', 'kodewrights-carrier-dispatch-for-woocommerce' );
		}
		if ( ! $option['ok'] ) {
			return '' !== $option['note'] ? $option['note'] : __( 'The chosen carrier cannot take this order.', 'kodewrights-carrier-dispatch-for-woocommerce' );
		}
		Shipments::submit( $order, $carrier, $found['check'] );
		return '';
	}
}
