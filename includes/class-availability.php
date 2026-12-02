<?php
/**
 * Classify and render availability without changing stock data.
 *
 * @package CustomAvailabilityMessages
 */

namespace PiotrPesta\CustomAvailabilityMessages;

use WC_Product;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/**
 * Integrates with the WooCommerce stock HTML helper.
 */
final class Availability {
	/**
	 * Request-local rule resolver.
	 *
	 * @var Rules
	 */
	private Rules $rules;

	/** Set up the resolver. */
	public function __construct() {
		$this->rules = Rules::shared();
	}

	/**
	 * Resolve the presentation rule for this product and state.
	 *
	 * @param WC_Product  $product Product or variation.
	 * @param string|null $state Optional explicit presentation state.
	 * @return array|null
	 */
	public function rule_for( WC_Product $product, ?string $state = null ): ?array {
		if ( ! $this->rules->has_message_rules( $product ) ) {
			return null;
		}
		$state ??= self::state( $product );
		$rule    = $this->rules->resolve( $product, $state );
		if ( empty( $rule['template'] ) || ! str_contains( $rule['text'], Lead_Times::TOKEN ) ) {
			return $rule;
		}

		$lead = $this->rules->lead_time( $product, $state );
		if ( 'configured' === $lead['status'] ) {
			$format = null;
			if ( 'calendar_days' === $lead['unit'] ) {
				$format = $this->rules->calendar_format( $product, $state );
				if ( null === $format && $state !== $lead['resolved_state'] ) {
					$format = $this->rules->calendar_format( $product, $lead['resolved_state'] );
				}
			}
			$rule['text'] = str_replace( Lead_Times::TOKEN, Lead_Times::format( $lead['min'], $lead['max'], $lead['unit'], 'short' === $format ), $rule['text'] );
			return $rule;
		}
		if ( isset( $rule['fallback'] ) ) {
			$rule['text'] = $rule['fallback'];
			return $rule;
		}
		return null;
	}

	/**
	 * Determine the presentation state for a single unit.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return string
	 */
	public static function state( WC_Product $product ): string {
		if ( ! $product->is_in_stock() ) {
			return 'outofstock';
		}

		if ( $product->managing_stock() ) {
			$quantity = $product->get_stock_quantity();
			if ( is_numeric( $quantity ) ) {
				if ( $quantity > 0 ) {
					return $quantity <= wc_get_low_stock_amount( $product ) ? 'lowstock' : 'instock';
				}
				return $product->is_on_backorder( 1 ) ? 'onbackorder' : 'outofstock';
			}
		}

		return $product->is_on_backorder( 1 ) ? 'onbackorder' : 'instock';
	}

	/**
	 * Apply a rule to the HTML returned by wc_get_stock_html().
	 *
	 * @param string     $html    Existing stock HTML.
	 * @param WC_Product $product Product or variation.
	 * @return string
	 */
	public function filter_stock_html( string $html, WC_Product $product ): string {
		if ( wp_is_serving_rest_request() ) {
			return $html;
		}

		$rule = $this->rule_for( $product );
		if ( null === $rule ) {
			return $html;
		}
		if ( 'hide' === $rule['mode'] ) {
			return '';
		}

		$availability = $product->get_availability();
		$html         = wc_get_template_html(
			'single-product/stock.php',
			array(
				'product'      => $product,
				'class'        => $availability['class'],
				'availability' => esc_html( $rule['text'] ),
			)
		);
		if ( '' === $rule['color'] ) {
			return $html;
		}

		$tags = new WP_HTML_Tag_Processor( $html );
		if ( $tags->next_tag( array( 'class_name' => 'stock' ) ) ) {
			$style = rtrim( (string) $tags->get_attribute( 'style' ), "; \t\n\r" );
			$tags->set_attribute( 'style', ( '' === $style ? '' : $style . '; ' ) . 'color: ' . $rule['color'] . ';' );
		}
		return $tags->get_updated_html();
	}
}
