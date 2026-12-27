<?php
/**
 * Removes the settings and ShipFlow's webhook endpoint. Shipment IDs stay on
 * the orders, so a reinstall does not ship them again.
 *
 * @package ShipFlow\WooCommerce
 */

namespace ShipFlow\WooCommerce;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-api-error.php';
require_once __DIR__ . '/includes/class-client.php';
require_once __DIR__ . '/includes/class-settings.php';

// shortcut: cleans only the current site of a network, loop over the sites when a network asks for it.
( static function () {
	$settings = Settings::get();
	// A copy of a connected site must not remove the live site's endpoint.
	if ( '' !== $settings['endpoint_id'] && Settings::site_id() === $settings['store_id'] ) {
		Settings::remove_endpoint( $settings );
	}
	delete_option( Settings::OPTION );
	delete_option( 'shipflow_problems' );
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'shipflow_refresh_open' );
		as_unschedule_all_actions( 'shipflow_refresh_problems' );
	}
} )();
