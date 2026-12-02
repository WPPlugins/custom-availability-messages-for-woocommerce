<?php
/**
 * Product Stock Indicator block integration.
 *
 * @package CustomAvailabilityMessages
 */

namespace PiotrPesta\CustomAvailabilityMessages;

use Automattic\WooCommerce\StoreApi\Schemas\V1\ProductSchema;
use WC_Product;
use WP_Block;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/** Connects presentation data to the native block and its variant selector. */
final class Stock_Indicator {
	private const NATIVE_TEXT = 'state.productInContext.stock_availability.text';
	private const DATA_PATH   = 'state.productInContext.extensions.ppcam_availability.';
	private const BLOCK_CLASS = 'wp-block-woocommerce-product-stock-indicator';

	/**
	 * Use the same resolver as the classic templates.
	 *
	 * @param Availability      $availability Availability resolver.
	 * @param Quantity_Messages $quantities   Quantity messages for the purchase form.
	 */
	public function __construct( private Availability $availability, private Quantity_Messages $quantities ) {}

	/** Register the block filter and Store API presentation extension. */
	public function register(): void {
		add_filter( 'render_block_woocommerce/product-stock-indicator', array( $this, 'render' ), 20, 3 );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->register_data();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $this, 'register_data' ) );
		}
	}

	/** Expose presentation fields through the WooCommerce Store API extension registry. */
	public function register_data(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => ProductSchema::IDENTIFIER,
				'namespace'       => 'ppcam_availability',
				'data_callback'   => array( $this, 'presentation_data' ),
				'schema_callback' => static function (): array {
					return array(
						'overridden' => array(
							'type'     => 'boolean',
							'readonly' => true,
						),
						'hidden'     => array(
							'type'     => 'boolean',
							'readonly' => true,
						),
						'text'       => array(
							'type'     => 'string',
							'readonly' => true,
						),
						'color'      => array(
							'type'     => 'string',
							'readonly' => true,
						),
					);
				},
			)
		);
	}

	/**
	 * Get the display override supplied to the native block's product data.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array
	 */
	public function presentation_data( WC_Product $product ): array {
		$rule = $this->availability->rule_for( $product );
		return array(
			'overridden' => null !== $rule,
			'hidden'     => 'hide' === ( $rule['mode'] ?? '' ),
			'text'       => html_entity_decode( $rule['text'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'color'      => $rule['color'] ?? '',
		);
	}

	/**
	 * Customize the existing block instance and preserve the native selection behavior.
	 *
	 * @param string   $html   Block content.
	 * @param array    $parsed Parsed block.
	 * @param WP_Block $block  Block instance.
	 * @return string
	 */
	public function render( string $html, array $parsed, WP_Block $block ): string {
		global $product;
		if ( is_admin() || wp_is_serving_rest_request() || ! empty( $parsed['innerHTML'] ) ) {
			return $html;
		}
		$context_product = isset( $block->context['postId'] ) ? wc_get_product( $block->context['postId'] ) : false;
		$subject         = $context_product instanceof WC_Product ? $context_product : $product;
		if ( ! $subject instanceof WC_Product || ! $subject->is_type( array( 'simple', 'variable', 'variation' ) ) ) {
			return $html;
		}
		$indicator = $this->render_indicator( $html, $subject );
		if ( isset( $block->context['query']['isProductCollectionBlock'] ) || isset( $block->context['isDescendantOfGroupedProductSelector'] ) ) {
			return $indicator;
		}
		return $this->quantities->block_html( $indicator, $subject );
	}

	/**
	 * Render the normal one-unit stock indicator.
	 *
	 * @param string     $html    Original stock indicator.
	 * @param WC_Product $subject Current product.
	 * @return string
	 */
	private function render_indicator( string $html, WC_Product $subject ): string {
		$data = $this->presentation_data( $subject );
		if ( '' === $html ) {
			if ( ! $data['overridden'] || $data['hidden'] ) {
				return $html;
			}
			$availability = $subject->get_availability();
			$html         = sprintf( '<div class="wc-block-components-product-stock-indicator %s wc-block-components-product-stock-indicator--%s"></div>', self::BLOCK_CLASS, esc_attr( $availability['class'] ) );
		}

		$tags = new WP_HTML_Tag_Processor( $html );
		if ( ! $tags->next_tag(
			array(
				'tag_name'   => 'DIV',
				'class_name' => self::BLOCK_CLASS,
			)
		) ) {
			return $html;
		}
		$binding = $tags->get_attribute( 'data-wp-text' );
		if ( null !== $binding ) {
			if ( self::NATIVE_TEXT !== $binding || 'woocommerce/products' !== $tags->get_attribute( 'data-wp-interactive' ) ) {
				return $html;
			}
			return $this->render_interactive( $html, $tags, $data );
		}
		if ( ! $data['overridden'] ) {
			return $html;
		}
		if ( $data['hidden'] ) {
			return '';
		}
		if ( '' !== $data['color'] ) {
			$style = rtrim( (string) $tags->get_attribute( 'style' ), "; \t\n\r" );
			$tags->set_attribute( 'style', ( '' === $style ? '' : $style . '; ' ) . 'color: ' . $data['color'] . ';' );
		}
		return $this->replace_contents( $html, $tags->get_updated_html(), static fn() => esc_html( $data['text'] ) );
	}

	/**
	 * Bind the two text branches to the existing native product context.
	 *
	 * @param string                $html Original block HTML.
	 * @param WP_HTML_Tag_Processor $tags Processor positioned on the wrapper.
	 * @param array                 $data Initial presentation data.
	 * @return string
	 */
	private function render_interactive( string $html, WP_HTML_Tag_Processor $tags, array $data ): string {
		$tags->remove_attribute( 'data-wp-text' );
		$tags->set_attribute( 'data-wp-bind--hidden', self::DATA_PATH . 'hidden' );
		if ( $data['hidden'] ) {
			$tags->set_attribute( 'hidden', true );
		}
		return $this->replace_contents(
			$html,
			$tags->get_updated_html(),
			static function ( string $native ) use ( $data ): string {
				return sprintf(
					'<span data-wp-text="%1$s" data-wp-bind--hidden="%2$soverridden"%3$s>%4$s</span><span data-wp-text="%2$stext" data-wp-bind--hidden="!%2$soverridden" data-wp-style--color="%2$scolor"%5$s%6$s>%7$s</span>',
					esc_attr( self::NATIVE_TEXT ),
					esc_attr( self::DATA_PATH ),
					$data['overridden'] ? ' hidden' : '',
					$native,
					$data['overridden'] ? '' : ' hidden',
					'' !== $data['color'] ? ' style="color: ' . esc_attr( $data['color'] ) . ';"' : '',
					esc_html( $data['text'] )
				);
			}
		);
	}

	/**
	 * Replace the contents of the native single-wrapper block only.
	 *
	 * @param string   $original Original block output, used for unrecognized markup.
	 * @param string   $wrapper  Block output with updated attributes.
	 * @param callable $content  Generates replacement content from the native text.
	 * @return string
	 */
	private function replace_contents( string $original, string $wrapper, callable $content ): string {
		if ( ! preg_match( '~\A(\s*<div\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)(.*)(</div>\s*)\z~is', $wrapper, $parts ) ) {
			return $original;
		}
		return $parts[1] . $content( $parts[2] ) . $parts[3];
	}
}
