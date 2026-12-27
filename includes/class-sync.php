<?php
/**
 * Keeps orders current: ShipFlow's webhook, and an hourly check behind it.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Sync {
	public const HOOK = 'shipflow_refresh_open';

	// shortcut: 50 shipments an hour, page through them when a store without webhooks has more open at once.
	private const PER_RUN = 50;

	public static function init(): void {
		add_action(
			'rest_api_init',
			static fn() => register_rest_route(
				'shipflow/v1',
				'/events',
				[
					'methods'             => 'POST',
					'callback'            => [ self::class, 'receive' ],
					// The signature authenticates ShipFlow.
					'permission_callback' => '__return_true',
				]
			)
		);
		add_action( self::HOOK, [ self::class, 'refresh_open' ] );
		add_action( 'action_scheduler_init', [ self::class, 'schedule' ] );
	}

	public static function schedule(): void {
		if ( ! as_has_scheduled_action( self::HOOK ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::HOOK, [], 'shipflow', true );
		}
	}

	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}

	/** An event is only a signal: the shipment is read again from ShipFlow. */
	public static function receive( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! self::verify( (string) $request->get_header( 'ShipFlow-Signature' ), $request->get_body(), Settings::get()['secret'], time() ) ) {
			return new \WP_REST_Response( null, 401 );
		}
		Problems::soon();
		$event = json_decode( $request->get_body(), true );
		$id    = is_array( $event ) ? ( $event['data']['shipment']['id'] ?? '' ) : '';
		$order = is_string( $id ) ? Shipments::find_order( $id ) : null;
		if ( $order ) {
			try {
				Shipments::refresh( $order );
			} catch ( Api_Error $e ) {
				// ShipFlow sends the event again later.
				return new \WP_REST_Response( null, 503 );
			}
		}
		return new \WP_REST_Response( null, 200 );
	}

	/** Checks "t=<unix seconds>,v1=<hex>"; two v1 entries come while the secret is being changed. */
	public static function verify( string $header, string $body, string $secret, int $now ): bool {
		if ( '' === $secret || ! preg_match( '/(?:^|,)t=(\d+)/', $header, $t ) || abs( $now - (int) $t[1] ) > 300 ) {
			return false;
		}
		$want = hash_hmac( 'sha256', "{$t[1]}.$body", $secret );
		preg_match_all( '/(?:^|,)v1=([0-9a-f]+)/', $header, $given );
		foreach ( $given[1] as $signature ) {
			if ( hash_equals( $want, $signature ) ) {
				return true;
			}
		}
		return false;
	}

	/** The hourly check of shipments that are not final, the longest unread first. */
	public static function refresh_open(): void {
		if ( ! Settings::ready() ) {
			return;
		}
		$orders = wc_get_orders(
			[
				'type'     => 'shop_order',
				'limit'    => self::PER_RUN,
				'meta_key' => Shipments::OPEN, // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'  => 'meta_value_num',
				'order'    => 'ASC',
			]
		);
		foreach ( $orders as $order ) {
			try {
				Shipments::refresh( $order );
			} catch ( Api_Error $e ) {
				if ( in_array( $e->status, [ 0, 401, 429 ], true ) ) {
					return;
				}
				// To the end of the line, so that it does not hold up the others.
				$order->update_meta_data( Shipments::OPEN, time() );
				$order->save_meta_data();
			}
		}
		Problems::refresh();
	}
}
