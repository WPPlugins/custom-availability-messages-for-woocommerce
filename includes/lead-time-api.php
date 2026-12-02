<?php
/**
 * Public, read-only lead-time API.
 *
 * @package CustomAvailabilityMessages
 */

namespace PiotrPesta\CustomAvailabilityMessages;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Get the effective time to dispatch for a WooCommerce product or variation.
 *
 * @since 0.3.0
 *
 * @param int|WC_Product $product Persisted product ID or the current WooCommerce object.
 * @param string|null    $state   Explicit state or null to use the object's current stock state.
 * @return array{product_id: int, state: string, resolved_state: string, status: string,
 *               min: ?int, max: ?int, unit: ?string, source: ?string, source_id: ?int}|null
 *         Null for an invalid product/state or before WooCommerce has initialized.
 */
function get_effective_lead_time( int|WC_Product $product, ?string $state = null ): ?array {
	if ( ! did_action( 'woocommerce_init' ) || ( null !== $state && ! in_array( $state, Rules::STATES, true ) ) ) {
		return null;
	}
	if ( is_int( $product ) ) {
		$product = $product > 0 ? wc_get_product( $product ) : false;
	}
	if ( ! $product instanceof WC_Product || ! $product->get_id()
		|| ( Rules::uses_post_meta( $product ) && ! in_array( get_post_type( $product->get_id() ), array( 'product', 'product_variation' ), true ) ) ) {
		return null;
	}
	return Rules::shared()->lead_time( $product, $state ?? Availability::state( $product ) );
}
