<?php
/**
 * Plugin Name: Kodewrights Carrier Dispatch for WooCommerce
 * Plugin URI: https://shipflow.kodewrights.com
 * Description: Ship an order with your own carrier account from the order page: send it, print the label, follow its status.
 * Version: 1.0.0
 * Requires at least: 6.8
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC requires at least: 10.0
 * WC tested up to: 11.4
 * Author: Kodewrights
 * Author URI: https://kodewrights.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: kodewrights-carrier-dispatch-for-woocommerce
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.0.0';

add_action(
	'before_woocommerce_init',
	static function () {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		foreach ( glob( __DIR__ . '/includes/class-*.php' ) as $file ) {
			require_once $file;
		}
		Settings::init();
		Order_Box::init();
		Order_List::init();
		Bulk::init();
		Bulk_Page::init();
		Auto::init();
		Sync::init();
		Problems::init();
		Customer::init();
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		if ( class_exists( Sync::class ) ) {
			Sync::unschedule();
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( Problems::HOOK );
			}
		}
	}
);
