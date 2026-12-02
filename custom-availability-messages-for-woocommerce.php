<?php
/**
 * Plugin Name: Custom Availability Messages for WooCommerce
 * Description: Customize WooCommerce availability messages and optional dispatch lead times.
 * Version: 1.0.0
 * Requires at least: 7.0
 * Requires PHP: 8.3
 * Requires Plugins: woocommerce
 * WC requires at least: 11.2
 * WC tested up to: 11.3
 * Author: Piotr Pesta
 * Author URI: https://profiles.wordpress.org/piotr-pesta/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: custom-availability-messages-for-woocommerce
 * Domain Path: /languages
 *
 * @package CustomAvailabilityMessages
 */

namespace PiotrPesta\CustomAvailabilityMessages;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

const VERSION     = '1.0.0';
const PLUGIN_FILE = __FILE__;

/**
 * Load the plugin when the WooCommerce dependency is available on this site.
 */
function load_plugin(): void {
	if ( ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, '11.2', '<' ) ) {
		return;
	}

	require_once __DIR__ . '/includes/class-rules.php';
	require_once __DIR__ . '/includes/class-lead-times.php';
	require_once __DIR__ . '/includes/class-availability.php';
	require_once __DIR__ . '/includes/class-quantity-messages.php';
	require_once __DIR__ . '/includes/class-stock-indicator.php';
	require_once __DIR__ . '/includes/lead-time-api.php';

	Rules::shared()->register_invalidation();
	add_action( 'init', __NAMESPACE__ . '\\register_translation_path', 0 );
	$availability = new Availability();
	add_filter( 'woocommerce_get_stock_html', array( $availability, 'filter_stock_html' ), 20, 2 );
	$quantity_messages = new Quantity_Messages( $availability );
	$quantity_messages->register();
	( new Stock_Indicator( $availability, $quantity_messages ) )->register();

	if ( is_admin() ) {
		require_once __DIR__ . '/includes/class-admin.php';
		( new Admin() )->register();
	}
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\load_plugin' );

/** Give the native just-in-time loader a fallback for manually installed ZIPs. */
function register_translation_path(): void {
	global $wp_textdomain_registry;
	$wp_textdomain_registry->set_custom_path( 'custom-availability-messages-for-woocommerce', __DIR__ . '/languages' );
}

/** Declare compatibility with the verified WooCommerce order storage mode. */
function declare_hpos_compatibility(): void {
	if ( class_exists( FeaturesUtil::class ) ) {
		FeaturesUtil::declare_compatibility( 'custom_order_tables', PLUGIN_FILE, true );
	}
}
add_action( 'before_woocommerce_init', __NAMESPACE__ . '\\declare_hpos_compatibility' );
