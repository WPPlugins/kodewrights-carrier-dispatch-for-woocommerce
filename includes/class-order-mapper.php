<?php
/**
 * Turns a WooCommerce order into the body of a ShipFlow shipment.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Order_Mapper {
	// shortcut: the API names no country for a sender address, read it from the API when it does.
	private const SENDER_COUNTRY = 'SA';

	private const DIGITS = [ 'KWD' => 3, 'BHD' => 3, 'OMR' => 3, 'JOD' => 3, 'JPY' => 0, 'KRW' => 0, 'VND' => 0 ];

	/**
	 * A decimal amount in the currency's minor units, exactly.
	 *
	 * @throws \InvalidArgumentException When the amount is not exact in the currency.
	 */
	public static function minor( string $amount, string $currency ): int {
		$digits = self::digits( $currency );
		if ( ! preg_match( '/^(\d{0,13})(?:\.(\d*))?$/', trim( $amount ), $m ) ) {
			throw new \InvalidArgumentException( 'not an amount' );
		}
		$fraction = $m[2] ?? '';
		if ( '' !== trim( substr( $fraction, $digits ), '0' ) ) {
			throw new \InvalidArgumentException( 'not exact in this currency' );
		}
		return (int) ( $m[1] . str_pad( substr( $fraction, 0, $digits ), $digits, '0' ) );
	}

	/** The phone in E.164, or '' when it cannot be read. */
	public static function phone( string $raw, string $country ): string {
		$raw  = strtr( $raw, array_combine( [ '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' ], range( 0, 9 ) ) );
		$d    = preg_replace( '/[^0-9+]/', '', $raw );
		$code = ltrim( (string) WC()->countries->get_country_calling_code( $country ), '+' );
		if ( str_starts_with( $d, '00' ) ) {
			$d = '+' . substr( $d, 2 );
		} elseif ( '' !== $code && ! str_starts_with( $d, '+' ) ) {
			$d = str_starts_with( $d, $code ) && strlen( $d ) > strlen( $code ) + 7 ? "+$d" : "+$code$d";
		}
		if ( '' !== $code && str_starts_with( $d, "+{$code}0" ) ) {
			$d = "+$code" . substr( $d, strlen( $code ) + 2 );
		}
		return preg_match( '/^\+[1-9][0-9]{6,14}$/', $d ) ? $d : '';
	}

	/** The weight left to ship, or the default when no product has one. */
	public static function weight_grams( \WC_Order $order, int $default_grams ): int {
		$grams = 0.0;
		foreach ( self::lines( $order ) as [ $item, $quantity ] ) {
			$grams += self::unit_grams( $item ) * $quantity;
		}
		$grams = (int) round( $grams );
		return $grams > 0 ? $grams : $default_grams;
	}

	/** What the carrier collects: the total less refunds, null unless paid on delivery. */
	public static function cod( \WC_Order $order ): ?array {
		if ( 'cod' !== $order->get_payment_method() ) {
			return null;
		}
		$currency = $order->get_currency();
		// A refund of nothing reads as "-0" from the order tables.
		$refunded = (string) abs( (float) $order->get_total_refunded() );
		$minor    = self::minor( (string) $order->get_total(), $currency ) - self::minor( $refunded, $currency );
		return $minor > 0 ? [ 'amount_minor' => $minor, 'currency' => $currency ] : null;
	}

	/** Whether the order has anything left to ship. */
	public static function ships( \WC_Order $order ): bool {
		return [] !== self::lines( $order );
	}

	/** The country the order ships to. */
	public static function country( \WC_Order $order ): string {
		return $order->has_shipping_address() ? $order->get_shipping_country() : $order->get_billing_country();
	}

	/**
	 * The body of POST /v1/shipments.
	 *
	 * @param array $sender A SenderAddress from the API.
	 * @param array $input  What the merchant confirmed: city_id, weight_grams, phone, short_address.
	 */
	public static function body( \WC_Order $order, array $sender, array $input, string $store_id ): array {
		$body = [
			'reference' => (string) $order->get_order_number(),
			'order'     => [ 'source' => 'woocommerce', 'store_id' => $store_id, 'order_id' => (string) $order->get_id() ],
			'parties'   => [ self::sender( $sender['party'] ), self::recipient( $order, $input ) ],
			'parcels'   => [ [ 'type' => 'box', 'weight_grams' => (int) $input['weight_grams'], 'quantity' => 1 ] ],
			'items'     => array_map( fn( $line ) => self::item( $order, ...$line ), self::lines( $order ) ),
		];
		$cod = self::cod( $order );
		if ( $cod ) {
			$body['cash_on_delivery'] = $cod;
		}
		return $body;
	}

	public static function digits( string $currency ): int {
		return self::DIGITS[ $currency ] ?? 2;
	}

	/** The products that ship, each with the quantity not refunded. */
	private static function lines( \WC_Order $order ): array {
		$lines = [];
		foreach ( $order->get_items() as $item ) {
			$product  = $item->get_product();
			$quantity = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item->get_id() );
			// A deleted product still ships: nothing says it was virtual.
			if ( $quantity > 0 && ( ! $product || $product->needs_shipping() ) ) {
				$lines[] = [ $item, $quantity ];
			}
		}
		return $lines;
	}

	private static function unit_grams( \WC_Order_Item_Product $item ): float {
		$product = $item->get_product();
		return $product ? (float) wc_get_weight( (float) $product->get_weight(), 'g' ) : 0.0;
	}

	private static function item( \WC_Order $order, \WC_Order_Item_Product $item, int $quantity ): array {
		$product = $item->get_product();
		$value   = (int) round( (float) $item->get_total() * 10 ** self::digits( $order->get_currency() ) / max( 1, $item->get_quantity() ) );
		return self::filled(
			[
				'description'       => $item->get_name(),
				'quantity'          => $quantity,
				'sku'               => $product ? $product->get_sku() : '',
				'unit_weight_grams' => (int) round( self::unit_grams( $item ) ),
				'unit_value'        => $value > 0 ? [ 'amount_minor' => $value, 'currency' => $order->get_currency() ] : null,
			]
		);
	}

	private static function sender( array $p ): array {
		$address = [ 'country_code' => self::SENDER_COUNTRY ];
		foreach ( [ 'city_id', 'locality', 'administrative_area', 'district', 'street', 'building_number', 'postal_code' ] as $field ) {
			$address[ $field ] = $p[ $field ] ?? '';
		}
		$address['representation'] = self::short_address( $p['short_address'] ?? '' );
		return self::filled(
			[
				'role'    => 'sender',
				'name'    => $p['name'],
				'company' => $p['company'] ?? '',
				'phone'   => $p['phone'],
				'email'   => $p['email'] ?? '',
				'address' => self::filled( $address ),
			]
		);
	}

	private static function recipient( \WC_Order $order, array $input ): array {
		$from    = $order->has_shipping_address() ? 'shipping' : 'billing';
		$get     = static fn( string $field ) => trim( (string) $order->{"get_{$from}_$field"}() );
		$country = self::country( $order );
		return self::filled(
			[
				'role'    => 'recipient',
				'name'    => trim( $get( 'first_name' ) . ' ' . $get( 'last_name' ) ),
				'company' => $get( 'company' ),
				'phone'   => self::phone( $input['phone'], $country ),
				'email'   => $order->get_billing_email(),
				'address' => self::filled(
					[
						'country_code'   => $country,
						'city_id'        => $input['city_id'],
						'street'         => implode( ', ', array_filter( [ $get( 'address_1' ), $get( 'address_2' ) ], 'strlen' ) ),
						'postal_code'    => $get( 'postcode' ),
						'representation' => 'SA' === $country ? self::short_address( $input['short_address'] ?? '' ) : null,
					]
				),
			]
		);
	}

	/** Saudi Arabia's national address, which J&T refuses to ship without. */
	private static function short_address( string $short ): ?array {
		$short = strtoupper( trim( $short ) );
		return '' === $short ? null : [ 'scheme' => 'sa_national_address', 'fields' => [ 'short_address' => $short ] ];
	}

	private static function filled( array $fields ): array {
		return array_filter( $fields, static fn( $v ) => null !== $v && '' !== $v && 0 !== $v );
	}
}
