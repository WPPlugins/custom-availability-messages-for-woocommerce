<?php
/**
 * Availability rule storage and resolution.
 *
 * @package CustomAvailabilityMessages
 */

namespace PiotrPesta\CustomAvailabilityMessages;

use Generator;
use WC_Product;
use WP_Metadata_Lazyloader;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves messages and lead times through the same ordered scopes.
 */
final class Rules {
	const OPTION   = 'ppcam_global_rules';
	const META     = '_ppcam_availability_rules';
	const PRIORITY = '_ppcam_category_priority';
	const STATES   = array( 'instock', 'lowstock', 'onbackorder', 'outofstock' );

	/**
	 * Ordered categories, indexed by site and product.
	 *
	 * @var array
	 */
	private array $categories = array();

	/**
	 * Category rules, indexed by site and term.
	 *
	 * @var array
	 */
	private array $term_rules = array();

	/**
	 * Request-local resolutions, indexed by site, product and state.
	 *
	 * @var array
	 */
	private array $resolved = array();

	/**
	 * Decoded product rules, indexed by site and product ID.
	 *
	 * @var array
	 */
	private array $product_rules = array();

	/**
	 * Global settings read once per site in this request.
	 *
	 * @var array
	 */
	private array $site_rules = array();

	/**
	 * Request-local presence of each global option and term meta key by site.
	 *
	 * @var array
	 */
	private array $presence = array();

	/** Use one resolver for classic templates, blocks, forms and the public API. */
	public static function shared(): self {
		static $resolver;
		return $resolver ??= new self();
	}

	/** Invalidate the current site's request cache after supported writes. */
	public function register_invalidation(): void {
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( $this, 'option_changed' ) );
		}
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta', 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'meta_changed' ), 10, 3 );
		}
		add_action( 'set_object_terms', array( $this, 'terms_assigned' ), 10, 4 );
		add_action( 'deleted_term_relationships', array( $this, 'relationships_changed' ), 10, 3 );
		add_action( 'clean_term_cache', array( $this, 'terms_cleaned' ), 10, 2 );
		add_action( 'clean_post_cache', array( $this, 'post_cleaned' ), 10, 2 );
		add_action( 'woocommerce_after_product_object_save', array( $this, 'clear' ), 10, 0 );
		add_action( 'woocommerce_after_product_variation_object_save', array( $this, 'clear' ), 10, 0 );
	}

	/**
	 * Reset cached options after relevant writes.
	 *
	 * @param string $key Option name.
	 */
	public function option_changed( string $key ): void {
		if ( self::OPTION === $key || Lead_Times::OPTION === $key ) {
			$this->clear();
		}
	}

	/**
	 * Reset rule results after writes through the core metadata API, including bulk removal.
	 *
	 * @param int|int[] $meta_ids   Metadata row IDs.
	 * @param int       $object_id Object receiving the change.
	 * @param string    $key       Metadata key.
	 */
	public function meta_changed( $meta_ids, int $object_id, string $key ): void {
		if ( in_array( $key, array( self::META, self::PRIORITY, Lead_Times::META ), true ) ) {
			$this->clear();
		}
	}

	/**
	 * Reset cached ancestry after assigned categories change.
	 *
	 * @param int    $object_id Object being edited.
	 * @param array  $terms     Terms being assigned.
	 * @param int[]  $term_ids  Term-taxonomy IDs.
	 * @param string $taxonomy  WordPress taxonomy.
	 */
	public function terms_assigned( int $object_id, array $terms, array $term_ids, string $taxonomy ): void {
		$this->terms_cleaned( $term_ids, $taxonomy );
	}

	/**
	 * Reset cached category order after direct removal of terms.
	 *
	 * @param int    $object_id Object being edited.
	 * @param int[]  $term_ids  Term-taxonomy IDs.
	 * @param string $taxonomy  WordPress taxonomy.
	 */
	public function relationships_changed( int $object_id, array $term_ids, string $taxonomy ): void {
		$this->terms_cleaned( $term_ids, $taxonomy );
	}

	/**
	 * Drop stale hierarchies after a category move, edit or deletion.
	 *
	 * @param int[]  $term_ids Current term IDs.
	 * @param string $taxonomy WordPress taxonomy or an empty string.
	 */
	public function terms_cleaned( array $term_ids, string $taxonomy ): void {
		if ( 'product_cat' === $taxonomy || '' === $taxonomy ) {
			$this->clear();
		}
	}

	/**
	 * Reset results after persisted changes to a product or a variation's parent.
	 *
	 * @param int     $post_id Cleaned post ID.
	 * @param WP_Post $post    Cleaned post.
	 */
	public function post_cleaned( int $post_id, WP_Post $post ): void {
		if ( in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			$this->clear();
		}
	}

	/** Discard this site's request-local state. */
	public function clear(): void {
		$site = get_current_blog_id();
		unset( $this->categories[ $site ], $this->term_rules[ $site ], $this->resolved[ $site ], $this->product_rules[ $site ], $this->site_rules[ $site ], $this->presence[ $site ] );
	}

	/**
	 * Validate a rule and retain its draft fields independently of its mode.
	 *
	 * @param mixed $rule Stored or submitted rule.
	 * @return array
	 */
	public static function fields( $rule ): array {
		$rule   = is_array( $rule ) ? $rule : array();
		$mode   = $rule['mode'] ?? 'inherit';
		$color  = is_string( $rule['color'] ?? null ) ? sanitize_hex_color( $rule['color'] ) : '';
		$text   = is_string( $rule['text'] ?? null ) ? sanitize_text_field( $rule['text'] ) : '';
		$draft  = is_string( $rule['template_text'] ?? null ) ? sanitize_text_field( $rule['template_text'] ) : '';
		$fields = array(
			'mode'  => in_array( $mode, array( 'inherit', 'custom', 'hide' ), true ) ? $mode : 'inherit',
			'text'  => $text,
			'color' => $color ?? '',
		);
		if ( in_array( $rule['template'] ?? null, array( true, 1, '1' ), true ) ) {
			$fields['template'] = true;
		}
		$fallback = is_string( $rule['fallback'] ?? null ) ? sanitize_text_field( $rule['fallback'] ) : '';
		if ( '' !== $draft && str_contains( $draft, Lead_Times::TOKEN ) ) {
			$fields['template'] = true;
			$fields['text']     = $draft;
			$fallback           = $text;
		}
		if ( '' !== $fallback && ! str_contains( $fallback, Lead_Times::TOKEN ) ) {
			$fields['fallback'] = $fallback;
		}
		return $fields;
	}

	/**
	 * Normalize one state rule. A null result means inheritance.
	 *
	 * @param mixed $rule Stored or submitted rule.
	 * @return array|null
	 */
	public static function normalize( $rule ): ?array {
		$fields = self::fields( $rule );
		if ( 'hide' === $fields['mode'] ) {
			return array( 'mode' => 'hide' );
		}
		return 'custom' === $fields['mode'] && '' !== $fields['text'] ? $fields : null;
	}

	/**
	 * Apply complete submitted state rows, preserving rows omitted by a partial request.
	 *
	 * @param mixed $stored Existing rules.
	 * @param array $posted Unslashed form data.
	 * @return array
	 */
	public static function update( $stored, array $posted ): array {
		$rules = array();
		foreach ( self::STATES as $state ) {
			$row      = $posted[ $state ] ?? null;
			$previous = self::fields( is_array( $stored ) ? ( $stored[ $state ] ?? null ) : null );
			if ( ! is_array( $row ) || ! is_string( $row['mode'] ?? null ) || ! is_string( $row['text'] ?? null ) || ! is_string( $row['color'] ?? null ) ) {
				$row = $previous;
			} else {
				if ( isset( $row['fallback'] ) && ( ! is_string( $row['fallback'] ) || str_contains( $row['fallback'], Lead_Times::TOKEN ) ) ) {
					unset( $row['fallback'] );
				}
				$row += array_intersect_key(
					$previous,
					array(
						'template' => true,
						'fallback' => true,
					)
				);
			}
			$rule = self::fields( $row );
			// Older versions display the fallback as ordinary text and ignore template_text.
			if ( ! empty( $rule['template'] ) && str_contains( $rule['text'], Lead_Times::TOKEN ) ) {
				$rule['template_text'] = $rule['text'];
				$rule['text']          = $rule['fallback'] ?? '';
				unset( $rule['template'], $rule['fallback'] );
			}
			if ( 'inherit' !== $rule['mode'] || '' !== $rule['text'] || '' !== $rule['color'] || isset( $rule['template_text'] ) || isset( $rule['fallback'] ) ) {
				$rules[ $state ] = $rule;
			}
		}
		return $rules;
	}

	/**
	 * Validate a signed category priority.
	 *
	 * @param mixed $value Priority value.
	 * @return int
	 */
	public static function priority( $value ): int {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return 0;
		}
		$priority = filter_var( $value, FILTER_VALIDATE_INT );
		return false === $priority ? 0 : $priority;
	}

	/**
	 * Read saved product rules, including changes made through the metadata API.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param string     $key     Message or lead-time meta key.
	 * @return array
	 */
	public static function product_rules( WC_Product $product, string $key = self::META ): array {
		$stored = self::uses_post_meta( $product ) ? get_post_meta( $product->get_id(), $key, true ) : $product->get_meta( $key, true, 'edit' );
		$rules  = is_string( $stored ) ? json_decode( $stored, true ) : $stored;
		return is_array( $rules ) ? $rules : array();
	}

	/**
	 * Identify the native stores whose persisted data is in WordPress post meta.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return bool
	 */
	public static function uses_post_meta( WC_Product $product ): bool {
		$store = $product->get_data_store();
		return $store && in_array( $store->get_current_class_name(), array( 'WC_Product_Data_Store_CPT', 'WC_Product_Variable_Data_Store_CPT', 'WC_Product_Variation_Data_Store_CPT' ), true );
	}

	/**
	 * Check whether a saved message could apply before classifying stock.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return bool
	 */
	public function has_message_rules( WC_Product $product ): bool {
		if ( ! $product->get_id() ) {
			return false;
		}
		$site    = get_current_blog_id();
		$present = $this->presence[ $site ] ??= $this->read_presence();
		if ( $present[ self::META ] || $present[ self::OPTION ] ) {
			return true;
		}

		foreach ( $this->scopes( $product, self::META, false ) as list( , , $rules ) ) {
			if ( $rules ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve a configured rule for this product and presentation state.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param string     $state   Presentation state.
	 * @return array|null
	 */
	public function resolve( WC_Product $product, string $state ): ?array {
		return $this->result( $product, $state, self::META )['rule'] ?? null;
	}

	/**
	 * Resolve the effective term including provenance and an explicit missing result.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param string     $state   Requested state.
	 * @return array
	 */
	public function lead_time( WC_Product $product, string $state ): array {
		$entry = $this->result( $product, $state, Lead_Times::META );
		$rule  = $entry['rule'] ?? null;
		return array(
			'product_id'     => $product->get_id(),
			'state'          => $state,
			'resolved_state' => $entry['state'] ?? $state,
			'status'         => null === $rule ? 'unset' : ( 'none' === $rule['mode'] ? 'blocked' : 'configured' ),
			'min'            => $rule['min'] ?? null,
			'max'            => $rule['max'] ?? null,
			'unit'           => $rule['unit'] ?? null,
			'source'         => $entry['source'] ?? null,
			'source_id'      => $entry['source_id'] ?? null,
		);
	}

	/**
	 * Find the next rule for the editor when the current scope inherits.
	 * The editor handles Low stock fallback using the live In stock fields.
	 *
	 * @param WC_Product|WP_Term|null $context Edited scope (null for global or new category).
	 * @param string                  $state   State being edited.
	 * @param string                  $key     Message or lead-time meta key.
	 * @param bool                    $is_global Whether the editor already represents the global scope.
	 * @return array|null
	 */
	public function inherited( WC_Product|WP_Term|null $context, string $state, string $key, bool $is_global ): ?array {
		return $is_global ? null : $this->find( $context, $state, $key, true );
	}

	/**
	 * Resolve display independently of the numeric term in the same scope order.
	 *
	 * @param WC_Product|WP_Term|null $context  Product or category being resolved.
	 * @param string                  $state    Presentation state.
	 * @param bool                    $skip_own Skip the scope being edited.
	 * @return string|null
	 */
	public function calendar_format( WC_Product|WP_Term|null $context, string $state, bool $skip_own = false ): ?string {
		foreach ( $this->scopes( $context, Lead_Times::META, $skip_own ) as list( , , $rules ) ) {
			$format = Lead_Times::calendar_format( $rules[ $state ] ?? null );
			if ( null !== $format ) {
				return $format;
			}
		}
		return null;
	}

	/**
	 * Cache positive and negative resolutions by site, scope, feature and state.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param string     $state   Requested state.
	 * @param string     $key     Message or lead-time meta key.
	 * @return array|null
	 */
	private function result( WC_Product $product, string $state, string $key ): ?array {
		if ( ! $product->get_id() ) {
			return null;
		}
		$site  = get_current_blog_id();
		$scope = $product->get_id() . ':' . $product->get_parent_id();
		if ( ! array_key_exists( $state, $this->resolved[ $site ][ $scope ][ $key ] ?? array() ) ) {
			$entry = $this->find( $product, $state, $key, false );
			if ( null === $entry && 'lowstock' === $state ) {
				$entry = $this->result( $product, 'instock', $key );
			}
			$this->resolved[ $site ][ $scope ][ $key ][ $state ] = $entry;
		}
		return $this->resolved[ $site ][ $scope ][ $key ][ $state ];
	}

	/**
	 * Return the first applicable rule and its source.
	 *
	 * @param WC_Product|WP_Term|null $context  Resolution starts at a product or category.
	 * @param string                  $state    Requested state.
	 * @param string                  $key      Message or lead-time meta key.
	 * @param bool                    $skip_own Skip the edited scope.
	 * @return array|null
	 */
	private function find( WC_Product|WP_Term|null $context, string $state, string $key, bool $skip_own ): ?array {
		foreach ( $this->scopes( $context, $key, $skip_own ) as list( $source, $id, $rules ) ) {
			$candidate = $rules[ $state ] ?? null;
			$rule      = self::META === $key ? self::normalize( $candidate ) : Lead_Times::normalize( $candidate );
			if ( null !== $rule ) {
				return array(
					'rule'      => $rule,
					'state'     => $state,
					'source'    => $source,
					'source_id' => $id,
				);
			}
		}
		return null;
	}

	/**
	 * Traverse only the scopes required by this feature.
	 *
	 * @param WC_Product|WP_Term|null $context  Resolution starts at a product or category.
	 * @param string                  $key      Message or lead-time meta key.
	 * @param bool                    $skip_own Skip the edited scope.
	 * @return Generator
	 */
	private function scopes( WC_Product|WP_Term|null $context, string $key, bool $skip_own ): Generator {
		$site = get_current_blog_id();
		if ( $context instanceof WC_Product ) {
			$id        = $context->get_id();
			$variation = $context->is_type( 'variation' );
			if ( ! $skip_own ) {
				$rules = $this->product_rules[ $site ][ $id ][ $key ] ??= self::product_rules( $context, $key );
				yield array( $variation ? 'variation' : 'product', $id, $rules );
			}
			if ( $variation ) {
				$id = $context->get_parent_id();
				if ( $id && ! isset( $this->product_rules[ $site ][ $id ][ $key ] ) ) {
					$parent                                      = wc_get_product( $id );
					$this->product_rules[ $site ][ $id ][ $key ] = $parent ? self::product_rules( $parent, $key ) : array();
				}
				if ( $id ) {
					yield array( 'product', $id, $this->product_rules[ $site ][ $id ][ $key ] );
				}
			}
		}

		$presence = $this->presence[ $site ] ??= $this->read_presence();
		$option   = self::META === $key ? self::OPTION : Lead_Times::OPTION;
		if ( null !== $context && $presence[ $key ] ) {
			$categories = $context instanceof WP_Term ? $this->rank_categories( array( $context ) ) : $this->ordered_categories( $id, $site );
			foreach ( $categories as $category ) {
				$term_id = $category['id'];
				if ( $skip_own && $context instanceof WP_Term && $context->term_id === $term_id ) {
					continue;
				}
				$rules = $this->term_rules[ $site ][ $term_id ][ $key ] ??= get_term_meta( $term_id, $key, true );
				yield array( $category['assigned'] ? 'category' : 'ancestor_category', $term_id, is_array( $rules ) ? $rules : array() );
			}
		}
		if ( $presence[ $option ] ) {
			$rules = $this->site_rules[ $site ][ $option ] ??= get_option( $option );
			yield array( 'global', $site, is_array( $rules ) ? $rules : array() );
		}
	}

	/**
	 * Check indexed keys once per request and site, without storing an absence marker.
	 * A failed probe falls back to reading every scope through the normal WordPress APIs.
	 *
	 * @return array<string, bool>
	 */
	private function read_presence(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed presence-only probe, cached in the resolver and invalidated on writes.
		$found = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT EXISTS(SELECT 1 FROM $wpdb->termmeta WHERE meta_key = %s),
				        EXISTS(SELECT 1 FROM $wpdb->termmeta WHERE meta_key = %s),
				        EXISTS(SELECT 1 FROM $wpdb->options WHERE option_name = %s),
				        EXISTS(SELECT 1 FROM $wpdb->options WHERE option_name = %s)",
				self::META,
				Lead_Times::META,
				self::OPTION,
				Lead_Times::OPTION
			),
			ARRAY_N
		);
		$keys  = array( self::META, Lead_Times::META, self::OPTION, Lead_Times::OPTION );
		if ( ! is_array( $found ) || count( $keys ) !== count( $found ) ) {
			return array_fill_keys( $keys, true );
		}

		$present = array_combine( $keys, array_map( 'boolval', $found ) );
		if ( $this->has_virtual_term_metadata() ) {
			$present[ self::META ]       = true;
			$present[ Lead_Times::META ] = true;
		}
		foreach ( array( self::OPTION, Lead_Times::OPTION ) as $option ) {
			$present[ $option ] = $present[ $option ] || has_filter( 'pre_option' ) || has_filter( "pre_option_$option" ) || has_filter( "default_option_$option" );
		}
		return $present;
	}

	/** Respect metadata supplied by third-party filters even without stored rows. */
	private function has_virtual_term_metadata(): bool {
		if ( has_filter( 'default_term_metadata' ) ) {
			return true;
		}
		foreach ( $GLOBALS['wp_filter']['get_term_metadata']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				// Core's capability check and lazyloader only support reading stored metadata.
				if ( 'wp_check_term_meta_support_prefilter' === $function ||
					( is_array( $function ) && is_object( $function[0] ) && WP_Metadata_Lazyloader::class === get_class( $function[0] ) && 'lazyload_meta_callback' === $function[1] ) ) {
					continue;
				}
				return true;
			}
		}
		return false;
	}

	/**
	 * Rank assigned terms before ancestors, then rank by priority, depth and ID.
	 *
	 * @param int $product_id Product with category relationships.
	 * @param int $site       Current site ID.
	 * @return array[]
	 */
	private function ordered_categories( int $product_id, int $site ): array {
		if ( isset( $this->categories[ $site ][ $product_id ] ) ) {
			return $this->categories[ $site ][ $product_id ];
		}
		$terms                                    = $product_id ? get_the_terms( $product_id, 'product_cat' ) : false;
		$this->categories[ $site ][ $product_id ] = is_array( $terms ) ? $this->rank_categories( $terms ) : array();
		return $this->categories[ $site ][ $product_id ];
	}

	/**
	 * Prime hierarchy and metadata together for the affected categories.
	 *
	 * @param WP_Term[] $terms Directly assigned categories.
	 * @return array[]
	 */
	private function rank_categories( array $terms ): array {
		$this->prime_ancestors( $terms );

		$depths   = array();
		$assigned = array();
		foreach ( $terms as $term ) {
			$id              = $term->term_id;
			$ancestors       = get_ancestors( $id, 'product_cat', 'taxonomy' );
			$depths[ $id ]   = count( $ancestors );
			$assigned[ $id ] = true;
			foreach ( $ancestors as $distance => $ancestor ) {
				$depths[ $ancestor ] = count( $ancestors ) - $distance - 1;
			}
		}

		update_termmeta_cache( array_keys( $depths ) );
		$rank = array();
		foreach ( $depths as $id => $depth ) {
			$rank[] = array(
				'assigned' => isset( $assigned[ $id ] ),
				'priority' => self::priority( get_term_meta( $id, self::PRIORITY, true ) ),
				'depth'    => $depth,
				'id'       => $id,
			);
		}
		array_multisort(
			array_column( $rank, 'assigned' ),
			SORT_DESC,
			array_column( $rank, 'priority' ),
			SORT_DESC,
			array_column( $rank, 'depth' ),
			SORT_DESC,
			array_column( $rank, 'id' ),
			SORT_ASC,
			$rank
		);

		return $rank;
	}

	/**
	 * Load only the ancestors of assigned terms, in one lookup per level.
	 *
	 * @param array $terms Directly assigned categories.
	 */
	private function prime_ancestors( array $terms ): void {
		$seen = array_column( $terms, 'term_id' );
		while ( $terms ) {
			$parents = array_unique( array_diff( array_column( $terms, 'parent' ), $seen, array( 0 ) ) );
			if ( ! $parents ) {
				return;
			}
			$seen = array_merge( $seen, $parents );
			// The IDs are known. Prime the objects without a preliminary term-ID query.
			_prime_term_caches( $parents, false );
			$terms = array();
			foreach ( $parents as $parent_id ) {
				$parent = get_term( $parent_id, 'product_cat' );
				if ( $parent instanceof WP_Term ) {
					$terms[] = $parent;
				}
			}
		}
	}
}
