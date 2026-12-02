<?php
/**
 * Prepare optional quantity-aware messages for the single-product purchase form.
 *
 * @package CustomAvailabilityMessages
 */

namespace PiotrPesta\CustomAvailabilityMessages;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/** Bridges the native purchase forms to the existing presentation resolver. */
final class Quantity_Messages {
	public const OPTION = 'ppcam_quantity_messages_hidden_stock';

	/**
	 * Use the shared renderer.
	 *
	 * @param Availability $availability Availability resolver.
	 */
	public function __construct( private Availability $availability ) {}

	/** Register only storefront presentation hooks. */
	public function register(): void {
		add_filter( 'woocommerce_get_stock_html', array( $this, 'simple_html' ), 30, 2 );
		add_filter( 'woocommerce_available_variation', array( $this, 'variation_html' ), 30, 3 );
		add_action( 'woocommerce_before_variations_form', array( $this, 'enqueue_ajax_form' ) );
	}

	/**
	 * Add data to the simple product's existing stock HTML.
	 *
	 * @param string     $html    Stock markup after normal CAM rendering.
	 * @param WC_Product $product Current product.
	 * @return string
	 */
	public function simple_html( string $html, WC_Product $product ): string {
		if ( ! $product->is_type( 'simple' ) || ! $this->is_product_page( $product ) ) {
			return $html;
		}
		$message = $this->message( $product );
		return $message ? $this->wrap( $html, $product->get_id(), array( $product->get_id() => $message ) ) : $html;
	}

	/**
	 * Carry quantity data in the existing classic variation HTML, including native AJAX.
	 *
	 * @param array      $data      Classic variation data.
	 * @param WC_Product $variable  Variable product.
	 * @param WC_Product $variation Selected or preloaded variation.
	 * @return array
	 */
	public function variation_html( array $data, WC_Product $variable, WC_Product $variation ): array {
		$ajax = doing_action( 'wc_ajax_get_variation' );
		if ( ( ! $ajax && ! $this->is_product_page( $variable ) ) || post_password_required( $variable->get_id() )
			|| empty( $data['variation_is_visible'] ) || empty( $data['variation_is_active'] ) ) {
			return $data;
		}
		$message = $this->message( $variation );
		if ( $message ) {
			$data['availability_html'] = $this->wrap( $data['availability_html'], $variable->get_id(), array( $variation->get_id() => $message ), false, ! $ajax );
		}
		return $data;
	}

	/** Load the frontend script when WooCommerce fetches variations on demand. */
	public function enqueue_ajax_form(): void {
		global $product;
		if ( ! $product instanceof WC_Product || ! $product->is_type( 'variable' ) || ! $this->is_product_page( $product )
			|| ( 'no_amount' === get_option( 'woocommerce_stock_format' ) && 'yes' !== get_option( self::OPTION ) ) ) {
			return;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Use the same threshold as the WooCommerce form.
		if ( count( $product->get_children() ) > apply_filters( 'woocommerce_ajax_variation_threshold', 30, $product ) ) {
			$this->enqueue();
		}
	}

	/**
	 * Include data for products and variations already available to the native block.
	 *
	 * @param string     $html    Rendered stock indicator.
	 * @param WC_Product $product Indicator product.
	 * @return string
	 */
	public function block_html( string $html, WC_Product $product ): string {
		if ( ! $this->is_product_page( $product )
			|| ( 'no_amount' === get_option( 'woocommerce_stock_format' ) && 'yes' !== get_option( self::OPTION ) ) ) {
			return $html;
		}

		$messages = array();
		if ( $product->is_type( 'variable' ) ) {
			$state = wp_interactivity_state( 'woocommerce/products' );
			foreach ( array_intersect( $product->get_visible_children(), array_keys( $state['productVariations'] ?? array() ) ) as $id ) {
				$variation = wc_get_product( $id );
				if ( $variation instanceof WC_Product && $variation->variation_is_active() ) {
					$message = $this->message( $variation );
					if ( $message ) {
						$messages[ $id ] = $message;
					}
				}
			}
		} elseif ( $product->is_type( 'simple' ) ) {
			$message = $this->message( $product );
			if ( $message ) {
				$messages[ $product->get_id() ] = $message;
			}
		}
		return $messages ? $this->wrap( $html, $product->get_id(), $messages, true ) : $html;
	}

	/**
	 * Get the public threshold and transition message, if applicable.
	 *
	 * @param WC_Product $product Current product or variation.
	 * @return array|null
	 */
	public function message( WC_Product $product ): ?array {
		if ( ! $product->managing_stock() || ! $product->backorders_allowed() || ! $product->is_in_stock()
			|| $product->is_sold_individually() || ! $product->is_purchasable() ) {
			return null;
		}
		$stock = $product->get_stock_quantity();
		if ( ! is_numeric( $stock ) || ! is_finite( (float) $stock ) || $stock <= 0 ) {
			return null;
		}
		$format = get_option( 'woocommerce_stock_format', '' );
		if ( '' !== $format && 'yes' !== get_option( self::OPTION )
			&& ( 'low_amount' !== $format || $stock > wc_get_low_stock_amount( $product ) ) ) {
			return null;
		}

		$rule = $this->availability->rule_for( $product, 'onbackorder' );
		if ( null === $rule && null === $this->availability->rule_for( $product ) ) {
			return null;
		}
		if ( null === $rule ) {
			// phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Reuse the native WooCommerce backorder notice.
			$text = $product->backorders_require_notification() ? __( 'Available on backorder', 'woocommerce' ) : '';
		} else {
			$text = 'hide' === $rule['mode'] ? '' : html_entity_decode( $rule['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return array(
			'limit' => (float) $stock,
			'text'  => $text,
			'color' => $rule['color'] ?? '',
		);
	}

	/**
	 * Limit decoration to the main product viewed in the browser.
	 *
	 * @param WC_Product $product Current product.
	 * @return bool
	 */
	private function is_product_page( WC_Product $product ): bool {
		return ! is_admin() && ! wp_is_serving_rest_request() && ! is_feed() && is_product()
			&& get_queried_object_id() === $product->get_id() && ! post_password_required( $product->get_id() );
	}

	/**
	 * Keep the original markup and supply only the alternate message to the browser.
	 *
	 * @param string $html     Original stock markup.
	 * @param int    $id       Main product ID.
	 * @param array  $messages Messages keyed by product or variation ID.
	 * @param bool   $block    Whether the target is a stock indicator block.
	 * @param bool   $enqueue  Whether this markup is part of the full page.
	 * @return string
	 */
	private function wrap( string $html, int $id, array $messages, bool $block = false, bool $enqueue = true ): string {
		$data = wp_json_encode( $messages );
		if ( false === $data ) {
			return $html;
		}
		if ( $enqueue ) {
			$this->enqueue();
		}
		return sprintf(
			'<div data-ppcam-quantity="%1$d" data-ppcam-kind="%2$s" data-ppcam-messages="%3$s"><div data-ppcam-stock>%4$s</div></div>',
			$id,
			$block ? 'block' : 'classic',
			esc_attr( $data ),
			$html
		);
	}

	/** Enqueue the shared frontend script once per page. */
	private function enqueue(): void {
		wp_enqueue_script( 'ppcam-quantity-messages', plugins_url( 'assets/quantity-messages.js', PLUGIN_FILE ), array(), VERSION, true );
	}
}
