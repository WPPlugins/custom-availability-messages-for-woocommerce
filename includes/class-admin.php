<?php
/**
 * Native WooCommerce settings, inventory and category forms.
 *
 * @package CustomAvailabilityMessages
 */

namespace PiotrPesta\CustomAvailabilityMessages;

use WC_Product;
use WC_Product_Variation;
use WC_Admin_Meta_Boxes;
use WC_Admin_Settings;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/** Handles display and saving of availability rules. */
final class Admin {
	private const SECTION       = 'ppcam_availability';
	private const REVIEW_OPTION = 'ppcam_review_prompt';
	private const REVIEW_URL    = ''; // Set after verifying the published WordPress.org review page.

	/** Attach to WooCommerce and WordPress administration forms. */
	public function register(): void {
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'settings_link' ) );
		add_filter( 'woocommerce_get_sections_products', array( $this, 'add_section' ) );
		add_filter( 'woocommerce_get_settings_products', array( $this, 'settings_fields' ), 10, 2 );
		add_action( 'woocommerce_admin_field_ppcam_rules', array( $this, 'render_global' ) );
		add_action( 'woocommerce_settings_save_products', array( $this, 'save_global' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		add_action( 'product_cat_add_form_fields', array( $this, 'render_category_add' ) );
		add_action( 'product_cat_edit_form_fields', array( $this, 'render_category_edit' ) );
		add_action( 'created_product_cat', array( $this, 'save_category' ) );
		add_action( 'edited_product_cat', array( $this, 'save_category' ) );

		add_action( 'woocommerce_product_options_inventory_product_data', array( $this, 'render_inventory' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'save_variation' ), 10, 2 );

		if ( '' !== self::REVIEW_URL ) {
			add_action( 'woocommerce_before_settings_products', array( $this, 'render_review_prompt' ) );
			add_action( 'admin_post_ppcam_dismiss_review', array( $this, 'dismiss_review' ) );
		}
	}

	/**
	 * Link to availability settings for users who can manage WooCommerce.
	 *
	 * @param array $links Existing plugin actions.
	 * @return array
	 */
	public function settings_link( array $links ): array {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			$links['settings'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=wc-settings&tab=products&section=' . self::SECTION ) ),
				esc_html__( 'Settings', 'custom-availability-messages-for-woocommerce' )
			);
		}
		return $links;
	}

	/**
	 * Add a section under WooCommerce > Settings > Products.
	 *
	 * @param array $sections Existing product settings sections.
	 * @return array
	 */
	public function add_section( array $sections ): array {
		$sections[ self::SECTION ] = __( 'Availability messages', 'custom-availability-messages-for-woocommerce' );
		return $sections;
	}

	/**
	 * Register the section's fields with WooCommerce.
	 *
	 * @param array  $settings Existing fields.
	 * @param string $section  Current settings section.
	 * @return array
	 */
	public function settings_fields( array $settings, string $section ): array {
		if ( self::SECTION !== $section ) {
			return $settings;
		}
		$fields = array(
			array(
				'type'  => 'title',
				'id'    => self::SECTION,
				'title' => __( 'Availability messages', 'custom-availability-messages-for-woocommerce' ),
			),
			array( 'type' => 'ppcam_rules' ),
		);
		// Its input is already rendered inside the rules panel on the Products settings screen.
		if ( ! doing_action( 'woocommerce_settings_products' ) ) {
			$fields[] = array(
				'type'    => 'checkbox',
				'id'      => Quantity_Messages::OPTION,
				'default' => 'no',
			);
		}
		$fields[] = array(
			'type' => 'sectionend',
			'id'   => self::SECTION,
		);
		return $fields;
	}

	/** Render global settings and a live preview for each state. */
	public function render_global(): void {
		?>
		<tr><td colspan="2">
			<div class="ppcam-global-layout">
				<details class="ppcam-help">
					<summary><?php esc_html_e( 'Getting started', 'custom-availability-messages-for-woocommerce' ); ?></summary>
					<ul>
						<li><?php esc_html_e( 'Set global rules here under WooCommerce → Settings → Products → Availability messages.', 'custom-availability-messages-for-woocommerce' ); ?></li>
						<li><?php esc_html_e( 'To set an override, edit a product category, open Product data → Inventory, or expand Availability messages inside a variation.', 'custom-availability-messages-for-woocommerce' ); ?></li>
						<li><?php esc_html_e( 'Rules are checked from variation to product, assigned categories, parent categories, then global settings. Low stock falls back to In stock if it has no rule.', 'custom-availability-messages-for-woocommerce' ); ?></li>
						<li><?php esc_html_e( 'Insert {lead_time} to show the dispatch time set here or inherited. With a range of 5–7 calendar days, “Available (ships in {lead_time})” becomes “Available (ships in 5–7 calendar days)”.', 'custom-availability-messages-for-woocommerce' ); ?></li>
					</ul>
				</details>
				<section class="ppcam-help ppcam-quantity-settings" aria-labelledby="ppcam-quantity-heading">
					<h3 id="ppcam-quantity-heading"><?php esc_html_e( 'Dynamic availability messages', 'custom-availability-messages-for-woocommerce' ); ?></h3>
					<p><?php esc_html_e( 'Automatically adjust availability messages and dispatch lead times to the quantity selected by the customer.', 'custom-availability-messages-for-woocommerce' ); ?></p>
					<label for="<?php echo esc_attr( Quantity_Messages::OPTION ); ?>">
						<input type="checkbox" id="<?php echo esc_attr( Quantity_Messages::OPTION ); ?>" name="<?php echo esc_attr( Quantity_Messages::OPTION ); ?>" value="1" aria-describedby="ppcam-quantity-privacy" <?php checked( WC_Admin_Settings::get_option( Quantity_Messages::OPTION, 'no' ), 'yes' ); ?>>
						<?php esc_html_e( 'Allow this also when stock quantities are hidden', 'custom-availability-messages-for-woocommerce' ); ?>
					</label>
					<p id="ppcam-quantity-privacy" class="description"><?php esc_html_e( 'Enabling this option allows customers to determine the available stock quantity by changing the selected quantity or inspecting the page data.', 'custom-availability-messages-for-woocommerce' ); ?></p>
				</section>
			<?php
			wp_nonce_field( self::SECTION, 'ppcam_global_nonce', false );
			$this->render_rules( get_option( Rules::OPTION ), get_option( Lead_Times::OPTION ), 'ppcam_global', 'ppcam-global' );
			?>
			</div>
		</td></tr>
		<?php
	}

	/** Offer a review on this site's settings page after seven days of use. */
	public function render_review_prompt(): void {
		global $current_section;
		if ( self::SECTION !== $current_section || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$state = get_option( self::REVIEW_OPTION );
		if ( false === $state ) {
			add_option( self::REVIEW_OPTION, time(), '', false );
			return;
		}
		if ( 'dismissed' === $state || time() - (int) $state < WEEK_IN_SECONDS ) {
			return;
		}
		?>
		<div class="notice notice-info inline">
			<p><?php esc_html_e( 'Would you like to share your experience with Custom Availability Messages for WooCommerce?', 'custom-availability-messages-for-woocommerce' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ppcam_dismiss_review">
				<?php wp_nonce_field( 'ppcam_dismiss_review_' . get_current_blog_id(), 'ppcam_review_nonce', false ); ?>
				<p>
					<a class="button" href="<?php echo esc_url( self::REVIEW_URL ); ?>"><?php esc_html_e( 'Review this plugin on WordPress.org', 'custom-availability-messages-for-woocommerce' ); ?></a>
					<button type="submit" class="button-link"><?php esc_html_e( 'Dismiss permanently', 'custom-availability-messages-for-woocommerce' ); ?></button>
				</p>
			</form>
		</div>
		<?php
	}

	/** Dismiss the prompt for this site without submitting its settings form. */
	public function dismiss_review(): void {
		$action = 'ppcam_dismiss_review_' . get_current_blog_id();
		if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->verify_form_nonce( 'ppcam_review_nonce', $action ) ) {
			wp_nonce_ays( $action );
		}
		update_option( self::REVIEW_OPTION, 'dismissed', false );
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=products&section=' . self::SECTION ), 303 );
		exit;
	}

	/** Save global rules from the products settings section. */
	public function save_global(): void {
		global $current_section;
		if ( self::SECTION !== $current_section || ! current_user_can( 'manage_woocommerce' ) || ! $this->verify_form_nonce( 'ppcam_global_nonce', self::SECTION ) ) {
			return;
		}
		$posted = $this->posted_array( 'ppcam_global' );
		if ( array() === $posted ) {
			return;
		}
		$rules = Rules::update( get_option( Rules::OPTION ), $posted );
		if ( array() === $rules ) {
			delete_option( Rules::OPTION );
		} else {
			update_option( Rules::OPTION, $rules, true );
		}
		if ( is_array( $posted['lead_times'] ?? null ) ) {
			$stored = get_option( Lead_Times::OPTION );
			$update = Lead_Times::update( is_array( $stored ) ? $stored : array(), $posted['lead_times'] );
			if ( $update['rules'] ) {
				update_option( Lead_Times::OPTION, $update['rules'], true );
			} else {
				delete_option( Lead_Times::OPTION );
			}
			if ( $update['invalid'] ) {
				WC_Admin_Settings::add_error( $this->lead_time_error() );
			}
		}
	}

	/** Load field styles on the rule forms and preview logic on the global settings section. */
	public function enqueue_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}
		if ( ( 'post' === $screen->base && 'product' === $screen->post_type ) || 'product_cat' === $screen->taxonomy ) {
			$this->enqueue_rule_fields();
			return;
		}
		if ( 'woocommerce_page_wc-settings' !== $screen->id ) {
			return;
		}

		// Read-only screen selectors. Each save verifies its own nonce.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'products' === $tab && self::SECTION === $section ) {
			$this->enqueue_rule_fields();
		}
	}

	/** Enqueue the native color picker and form behavior. */
	private function enqueue_rule_fields(): void {
		global $wp_locale;
		// Refresh cached admin assets when replacing the earlier 1.0.0 candidate.
		$asset_version = VERSION . '-3';
		wp_enqueue_style( 'ppcam-admin', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array( 'wp-color-picker' ), $asset_version );
		wp_enqueue_script( 'ppcam-admin', plugins_url( 'assets/admin-preview.js', PLUGIN_FILE ), array( 'jquery', 'wp-color-picker', 'wp-i18n' ), $asset_version, true );
		wp_set_script_translations( 'ppcam-admin', 'custom-availability-messages-for-woocommerce' );
		add_filter( 'load_script_translation_file', array( $this, 'bundled_script_translation' ), 10, 3 );
		wp_localize_script(
			'ppcam-admin',
			'ppcamAdmin',
			array(
				'limits'    => Lead_Times::LIMITS,
				'separator' => $wp_locale->number_format['thousands_sep'],
			)
		);
	}

	/**
	 * Supply the Polish ZIP catalog after WordPress tries its native language pack.
	 *
	 * @param string|false $file   Native path, or false after native lookups fail.
	 * @param string       $handle Registered script handle.
	 * @param string       $domain Script text domain.
	 * @return string|false
	 */
	public function bundled_script_translation( string|false $file, string $handle, string $domain ): string|false {
		if ( false === $file && 'ppcam-admin' === $handle && 'custom-availability-messages-for-woocommerce' === $domain && 'pl_PL' === determine_locale() ) {
			return dirname( PLUGIN_FILE ) . '/languages/custom-availability-messages-for-woocommerce-pl_PL-bundled.json';
		}
		return $file;
	}

	/** Render fields on the new-category form. */
	public function render_category_add(): void {
		?>
		<div class="form-field">
			<strong><?php esc_html_e( 'Availability messages', 'custom-availability-messages-for-woocommerce' ); ?></strong>
			<?php $this->render_category_fields( 0 ); ?>
		</div>
		<?php
	}

	/**
	 * Render fields on the edit-category form.
	 *
	 * @param WP_Term $term Product category.
	 */
	public function render_category_edit( WP_Term $term ): void {
		?>
		<tr class="form-field">
			<th scope="row"><?php esc_html_e( 'Availability messages', 'custom-availability-messages-for-woocommerce' ); ?></th>
			<td><?php $this->render_category_fields( $term->term_id ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Render the rules and priority shared by both category forms.
	 *
	 * @param int $term_id Current category, or zero on creation.
	 */
	private function render_category_fields( int $term_id ): void {
		$rules    = $term_id ? get_term_meta( $term_id, Rules::META, true ) : array();
		$priority = $term_id ? Rules::priority( get_term_meta( $term_id, Rules::PRIORITY, true ) ) : 0;
		wp_nonce_field( 'ppcam_category_' . $term_id, 'ppcam_category_nonce', false );
		?>
		<p><?php esc_html_e( 'Inherit / Default continues to the next category or the global rule for this state.', 'custom-availability-messages-for-woocommerce' ); ?></p>
		<p>
			<label for="ppcam_category_priority"><?php esc_html_e( 'Category priority', 'custom-availability-messages-for-woocommerce' ); ?></label>
			<input type="number" step="1" id="ppcam_category_priority" name="ppcam_category_priority" value="<?php echo esc_attr( (string) $priority ); ?>" aria-describedby="ppcam_category_priority_help">
			<span id="ppcam_category_priority_help" class="description"><?php esc_html_e( 'The default is 0. Negative values are allowed. When more than one assigned category has a rule for the same state, the higher number wins. For example, Jackets (10) takes priority over Sale (0). Ancestors are checked separately, after assigned categories.', 'custom-availability-messages-for-woocommerce' ); ?></span>
		</p>
		<?php
		$term = $term_id ? get_term( $term_id, 'product_cat' ) : null;
		$this->render_rules( $rules, $term_id ? get_term_meta( $term_id, Lead_Times::META, true ) : array(), 'ppcam_category', 'ppcam-category', $term instanceof WP_Term ? $term : null );
	}

	/**
	 * Save the product category's rule and priority from its native form.
	 *
	 * @param int $term_id Saved category.
	 */
	public function save_category( int $term_id ): void {
		$nonce_id = 'created_product_cat' === current_filter() ? 0 : $term_id;
		if ( ! current_user_can( 'edit_term', $term_id ) || ! $this->verify_form_nonce( 'ppcam_category_nonce', 'ppcam_category_' . $nonce_id ) ) {
			return;
		}
		$posted = $this->posted_array( 'ppcam_category' );
		if ( array() !== $posted ) {
			$rules = Rules::update( get_term_meta( $term_id, Rules::META, true ), $posted );
			if ( array() === $rules ) {
				delete_term_meta( $term_id, Rules::META );
			} else {
				update_term_meta( $term_id, Rules::META, wp_slash( $rules ) );
			}
			if ( is_array( $posted['lead_times'] ?? null ) ) {
				$stored = get_term_meta( $term_id, Lead_Times::META, true );
				$update = Lead_Times::update( is_array( $stored ) ? $stored : array(), $posted['lead_times'] );
				if ( $update['rules'] ) {
					update_term_meta( $term_id, Lead_Times::META, $update['rules'] );
				} else {
					delete_term_meta( $term_id, Lead_Times::META );
				}
			}
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The category-specific nonce was verified above.
		if ( isset( $_POST['ppcam_category_priority'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rules::priority validates a signed integer.
			$priority = Rules::priority( wp_unslash( $_POST['ppcam_category_priority'] ) );
			if ( 0 === $priority ) {
				delete_term_meta( $term_id, Rules::PRIORITY );
			} else {
				update_term_meta( $term_id, Rules::PRIORITY, $priority );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/** Render the Product data inventory settings. */
	public function render_inventory(): void {
		global $product_object;
		if ( ! $product_object instanceof WC_Product ) {
			return;
		}
		?>
		<div class="options_group">
			<h3 class="ppcam-inventory-heading"><?php esc_html_e( 'Availability messages', 'custom-availability-messages-for-woocommerce' ); ?></h3>
			<p><?php esc_html_e( 'Inherit / Default uses the category or global rule for this state.', 'custom-availability-messages-for-woocommerce' ); ?></p>
			<?php
			wp_nonce_field( 'ppcam_product_' . $product_object->get_id(), 'ppcam_product_nonce', false );
			$this->render_rules( Rules::product_rules( $product_object ), Rules::product_rules( $product_object, Lead_Times::META ), 'ppcam_product', 'ppcam-product', $product_object );
			?>
		</div>
		<?php
	}

	/**
	 * Save product rules before WooCommerce persists the product object.
	 *
	 * @param WC_Product $product Current product.
	 */
	public function save_product( WC_Product $product ): void {
		$id = $product->get_id();
		if ( ! current_user_can( 'edit_post', $id ) || ! $this->verify_form_nonce( 'ppcam_product_nonce', 'ppcam_product_' . $id ) ) {
			return;
		}
		$this->save_product_rules( $product, $this->posted_array( 'ppcam_product' ) );
	}

	/**
	 * Render settings in each variation row, including AJAX-loaded rows.
	 *
	 * @param int     $loop           WooCommerce variation field index.
	 * @param array   $variation_data Legacy variation attributes.
	 * @param WP_Post $variation      Current variation post.
	 */
	public function render_variation( int $loop, array $variation_data, WP_Post $variation ): void {
		$product = wc_get_product( $variation->ID );
		if ( ! $product instanceof WC_Product_Variation ) {
			return;
		}
		$name = 'ppcam_variation[' . $loop . ']';
		?>
		<details class="form-row form-row-full ppcam-variation">
			<summary><?php esc_html_e( 'Availability messages', 'custom-availability-messages-for-woocommerce' ); ?></summary>
			<p><?php esc_html_e( 'Inherit / Default uses the parent product’s rule for this state, then checks its categories and global settings.', 'custom-availability-messages-for-woocommerce' ); ?></p>
			<?php $this->render_rules( Rules::product_rules( $product ), Rules::product_rules( $product, Lead_Times::META ), $name, 'ppcam-variation-' . $variation->ID, $product ); ?>
			<input type="hidden" name="<?php echo esc_attr( $name . '[nonce]' ); ?>" value="<?php echo esc_attr( wp_create_nonce( 'ppcam_variation_' . $variation->ID ) ); ?>">
		</details>
		<?php
	}

	/**
	 * Save variation rules within the native WooCommerce save transaction.
	 *
	 * @param WC_Product_Variation $variation Current variation object.
	 * @param int                  $loop      WooCommerce variation field index.
	 */
	public function save_variation( WC_Product_Variation $variation, int $loop ): void {
		if ( ! current_user_can( 'edit_post', $variation->get_id() ) || ! current_user_can( 'edit_post', $variation->get_parent_id() ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- The per-variation nonce is validated below and each rule is normalized before storage.
		$posted = isset( $_POST['ppcam_variation'][ $loop ] ) && is_array( $_POST['ppcam_variation'][ $loop ] ) ? wp_unslash( $_POST['ppcam_variation'][ $loop ] ) : array();
		$nonce  = $posted['nonce'] ?? '';
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( sanitize_text_field( $nonce ), 'ppcam_variation_' . $variation->get_id() ) ) {
			return;
		}
		$this->save_product_rules( $variation, $posted );
	}

	/**
	 * Update the product object's rule metadata using WooCommerce CRUD.
	 *
	 * @param WC_Product $product Product or variation being saved.
	 * @param array      $posted  Verified and unslashed form fields.
	 */
	private function save_product_rules( WC_Product $product, array $posted ): void {
		if ( array() === $posted ) {
			return;
		}
		$rules = Rules::update( Rules::product_rules( $product ), $posted );
		$this->save_rule_meta( $product, Rules::META, $rules );
		if ( is_array( $posted['lead_times'] ?? null ) ) {
			$update = Lead_Times::update( Rules::product_rules( $product, Lead_Times::META ), $posted['lead_times'] );
			$this->save_rule_meta( $product, Lead_Times::META, $update['rules'] );
			if ( $update['invalid'] && class_exists( WC_Admin_Meta_Boxes::class ) ) {
				WC_Admin_Meta_Boxes::add_error( $this->lead_time_error() );
			}
		}
	}

	/**
	 * Save rule metadata using WooCommerce CRUD.
	 *
	 * @param WC_Product $product Product or variation being saved.
	 * @param string     $key     Rule meta key.
	 * @param array      $rules   Normalized rules to store.
	 */
	private function save_rule_meta( WC_Product $product, string $key, array $rules ): void {
		if ( array() === $rules ) {
			$product->delete_meta_data( $key );
			return;
		}
		// WooCommerce's metadata data store preserves slashes on inserts of strings.
		$encoded = wp_json_encode( $rules );
		if ( false !== $encoded ) {
			$product->update_meta_data( $key, $encoded );
		}
	}

	/** Error shown when validation leaves the saved lead time intact. */
	private function lead_time_error(): string {
		return __( 'Some lead times could not be saved. Enter a valid minimum and an optional maximum in the selected unit. Previous values were kept.', 'custom-availability-messages-for-woocommerce' );
	}

	/**
	 * Verify an existing WordPress nonce after validating its shape.
	 *
	 * @param string $field  Submitted nonce field name.
	 * @param string $action Nonce action.
	 * @return bool
	 */
	private function verify_form_nonce( string $field, string $action ): bool {
		return isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) && (bool) wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ), $action );
	}

	/**
	 * Retrieve a form array after its caller has verified the nonce.
	 *
	 * @param string $key Top-level form field name.
	 * @return array
	 */
	private function posted_array( string $key ): array {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- Each caller verifies its scope nonce and Rules::update validates each field.
		return isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : array();
	}

	/**
	 * Render the shared native form fields for each state.
	 *
	 * @param mixed                   $stored  Stored message rules.
	 * @param mixed                   $leads   Stored lead-time rules.
	 * @param string                  $name    Base POST field name.
	 * @param string                  $prefix  Base HTML ID.
	 * @param WC_Product|WP_Term|null $context Current scope, if it exists.
	 */
	private function render_rules( $stored, $leads, string $name, string $prefix, WC_Product|WP_Term|null $context = null ): void {
		$labels = array(
			'instock'     => __( 'In stock', 'custom-availability-messages-for-woocommerce' ),
			'lowstock'    => __( 'Low stock', 'custom-availability-messages-for-woocommerce' ),
			'onbackorder' => __( 'On backorder', 'custom-availability-messages-for-woocommerce' ),
			'outofstock'  => __( 'Out of stock', 'custom-availability-messages-for-woocommerce' ),
		);
		$modes  = array(
			'inherit' => __( 'Inherit / Default', 'custom-availability-messages-for-woocommerce' ),
			'custom'  => __( 'Custom', 'custom-availability-messages-for-woocommerce' ),
			'hide'    => __( 'Hide', 'custom-availability-messages-for-woocommerce' ),
		);
		?>
		<div class="ppcam-fields">
		<?php
		foreach ( $labels as $state => $label ) {
			$rule        = Rules::fields( is_array( $stored ) ? ( $stored[ $state ] ?? null ) : null );
			$stored_lead = is_array( $leads ) ? ( $leads[ $state ] ?? null ) : null;
			$lead        = Lead_Times::normalize( $stored_lead );
			$base        = $name . '[' . $state . ']';
			$id          = $prefix . '-' . $state;
			$global      = 'ppcam_global' === $name;
			$message     = Rules::shared()->inherited( $context, $state, Rules::META, $global );
			$next        = Rules::shared()->inherited( $context, $state, Lead_Times::META, $global );
			if ( null !== $next ) {
				$next['label'] = $this->source_label( $next['source'], $next['source_id'] );
			}
			?>
			<fieldset class="ppcam-rule" data-ppcam-state="<?php echo esc_attr( $state ); ?>"
				data-ppcam-inherited="
				<?php
				echo esc_attr(
					wp_json_encode(
						array(
							'message'         => $message['rule'] ?? null,
							'lead'            => $next,
							'calendar_format' => $global ? null : Rules::shared()->calendar_format( $context, $state, true ),
						)
					)
				);
				?>
										">
				<legend><strong><?php echo esc_html( $label ); ?></strong></legend>
				<p>
					<label for="<?php echo esc_attr( $id . '-mode' ); ?>"><?php esc_html_e( 'Mode', 'custom-availability-messages-for-woocommerce' ); ?></label>
					<select id="<?php echo esc_attr( $id . '-mode' ); ?>" name="<?php echo esc_attr( $base . '[mode]' ); ?>" data-ppcam-mode>
						<?php foreach ( $modes as $value => $mode_label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $rule['mode'], $value ); ?>><?php echo esc_html( $mode_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<div data-ppcam-fields <?php echo 'custom' !== $rule['mode'] ? 'hidden' : ''; ?>>
					<p>
						<label for="<?php echo esc_attr( $id . '-text' ); ?>"><?php esc_html_e( 'Custom message', 'custom-availability-messages-for-woocommerce' ); ?></label>
						<input type="text" class="regular-text" id="<?php echo esc_attr( $id . '-text' ); ?>" name="<?php echo esc_attr( $base . '[text]' ); ?>" value="<?php echo esc_attr( $rule['text'] ); ?>" aria-describedby="<?php echo esc_attr( $id . '-token-help' ); ?>" data-ppcam-text>
						<span class="ppcam-message-actions">
							<button type="button" class="button button-small" data-ppcam-example disabled><?php esc_html_e( 'Use example', 'custom-availability-messages-for-woocommerce' ); ?></button>
							<button type="button" class="button-link" data-ppcam-insert><?php esc_html_e( 'Insert {lead_time}', 'custom-availability-messages-for-woocommerce' ); ?></button>
						</span>
						<input type="hidden" name="<?php echo esc_attr( $base . '[template]' ); ?>" value="0">
					</p>
					<p class="description" id="<?php echo esc_attr( $id . '-token-help' ); ?>"><?php esc_html_e( 'With token replacement enabled, {lead_time} shows the dispatch time set here or inherited.', 'custom-availability-messages-for-woocommerce' ); ?></p>
					<div data-ppcam-template-fields <?php echo str_contains( $rule['text'], Lead_Times::TOKEN ) ? '' : 'hidden'; ?>>
						<label><input type="checkbox" name="<?php echo esc_attr( $base . '[template]' ); ?>" value="1" data-ppcam-template <?php checked( ! empty( $rule['template'] ) ); ?>> <?php esc_html_e( 'Replace the token with the effective lead time', 'custom-availability-messages-for-woocommerce' ); ?></label>
						<p>
							<label for="<?php echo esc_attr( $id . '-fallback' ); ?>"><?php esc_html_e( 'Message without a lead time (optional)', 'custom-availability-messages-for-woocommerce' ); ?></label>
							<input type="text" id="<?php echo esc_attr( $id . '-fallback' ); ?>" name="<?php echo esc_attr( $base . '[fallback]' ); ?>" value="<?php echo esc_attr( $rule['fallback'] ?? '' ); ?>" data-ppcam-fallback>
						</p>
					</div>
					<div class="ppcam-color">
						<label for="<?php echo esc_attr( $id . '-color' ); ?>"><?php esc_html_e( 'Optional text color', 'custom-availability-messages-for-woocommerce' ); ?></label>
						<input type="text" id="<?php echo esc_attr( $id . '-color' ); ?>" name="<?php echo esc_attr( $base . '[color]' ); ?>" value="<?php echo esc_attr( $rule['color'] ); ?>" placeholder="#336699" maxlength="7" size="8" data-ppcam-color>
						<button type="button" class="button-link" data-ppcam-clear><?php esc_html_e( 'Use theme color', 'custom-availability-messages-for-woocommerce' ); ?></button>
					</div>
				</div>
				<?php $this->render_lead_time( $lead, Lead_Times::calendar_format( $stored_lead ), $name . '[lead_times][' . $state . ']', $id ); ?>
				<div class="ppcam-preview">
					<strong id="<?php echo esc_attr( $id . '-preview-title' ); ?>"><?php esc_html_e( 'Live preview', 'custom-availability-messages-for-woocommerce' ); ?></strong>
					<output aria-labelledby="<?php echo esc_attr( $id . '-preview-title' ); ?>" for="<?php echo esc_attr( "$id-mode $id-text $id-color $id-lead-mode $id-lead-min $id-lead-max $id-lead-unit $id-calendar-format" ); ?>" data-ppcam-preview
						data-ppcam-default="<?php echo esc_attr( 'lowstock' === $state ? __( 'Falls back to In stock rules or WooCommerce', 'custom-availability-messages-for-woocommerce' ) : __( 'Uses the WooCommerce default', 'custom-availability-messages-for-woocommerce' ) ); ?>"
						data-ppcam-hidden="<?php esc_attr_e( 'Message hidden', 'custom-availability-messages-for-woocommerce' ); ?>"></output>
					<p class="description" data-ppcam-example-preview hidden><strong><?php esc_html_e( 'Example (not saved)', 'custom-availability-messages-for-woocommerce' ); ?></strong> <span></span></p>
				</div>
			</fieldset>
			<?php
		}
		?>
		</div>
		<?php
	}

	/**
	 * Render provenance in the administration preview.
	 *
	 * @param string $source Scope name.
	 * @param int    $id     Scope ID.
	 * @return string
	 */
	private function source_label( string $source, int $id ): string {
		$labels = array(
			'variation'         => __( 'Variation', 'custom-availability-messages-for-woocommerce' ),
			'product'           => __( 'Product', 'custom-availability-messages-for-woocommerce' ),
			'category'          => __( 'Assigned category', 'custom-availability-messages-for-woocommerce' ),
			'ancestor_category' => __( 'Parent category', 'custom-availability-messages-for-woocommerce' ),
			'global'            => __( 'Global settings', 'custom-availability-messages-for-woocommerce' ),
		);
		/* translators: 1: Settings scope, 2: Product or category ID. */
		return 'global' === $source ? $labels[ $source ] : sprintf( __( '%1$s (ID %2$d)', 'custom-availability-messages-for-woocommerce' ), $labels[ $source ], $id );
	}

	/**
	 * Render the independent, optional lead time for one state.
	 *
	 * @param array|null  $lead   Stored lead-time rule.
	 * @param string|null $format Stored calendar-day display preference.
	 * @param string      $name   Base POST field name.
	 * @param string      $id     Base HTML ID.
	 */
	private function render_lead_time( ?array $lead, ?string $format, string $name, string $id ): void {
		$mode    = $lead['mode'] ?? 'inherit';
		$modes   = array(
			'inherit' => __( 'Inherit', 'custom-availability-messages-for-woocommerce' ),
			'set'     => __( 'Set a lead time', 'custom-availability-messages-for-woocommerce' ),
			'none'    => __( 'No lead time (stop inheritance)', 'custom-availability-messages-for-woocommerce' ),
		);
		$units   = array(
			'hours'         => __( 'Hours', 'custom-availability-messages-for-woocommerce' ),
			'calendar_days' => __( 'Calendar days', 'custom-availability-messages-for-woocommerce' ),
			'business_days' => __( 'Business days', 'custom-availability-messages-for-woocommerce' ),
		);
		$formats = array(
			'inherit' => __( 'Inherit', 'custom-availability-messages-for-woocommerce' ),
			'full'    => __( 'Use full unit name', 'custom-availability-messages-for-woocommerce' ),
			'short'   => __( 'Use short unit name', 'custom-availability-messages-for-woocommerce' ),
		);
		?>
		<details class="ppcam-lead" <?php echo 'inherit' === $mode ? '' : 'open'; ?>>
			<summary><?php esc_html_e( 'Dispatch lead time', 'custom-availability-messages-for-woocommerce' ); ?></summary>
			<p>
				<label for="<?php echo esc_attr( $id . '-lead-mode' ); ?>"><?php esc_html_e( 'Lead time rule', 'custom-availability-messages-for-woocommerce' ); ?></label>
				<select id="<?php echo esc_attr( $id . '-lead-mode' ); ?>" name="<?php echo esc_attr( $name . '[mode]' ); ?>" data-ppcam-lead-mode>
					<?php foreach ( $modes as $value => $caption ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $mode, $value ); ?>><?php echo esc_html( $caption ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<div data-ppcam-lead-fields <?php echo 'set' === $mode ? '' : 'hidden'; ?>>
				<div class="ppcam-bounds">
					<p>
						<label for="<?php echo esc_attr( $id . '-lead-min' ); ?>"><?php esc_html_e( 'Minimum', 'custom-availability-messages-for-woocommerce' ); ?></label>
						<input type="number" min="0" step="1" id="<?php echo esc_attr( $id . '-lead-min' ); ?>" name="<?php echo esc_attr( $name . '[min]' ); ?>" value="<?php echo esc_attr( (string) ( $lead['min'] ?? '' ) ); ?>" aria-describedby="<?php echo esc_attr( $id . '-lead-help' ); ?>" data-ppcam-lead-min>
					</p>
					<p>
						<label for="<?php echo esc_attr( $id . '-lead-max' ); ?>"><?php esc_html_e( 'Maximum (optional)', 'custom-availability-messages-for-woocommerce' ); ?></label>
						<input type="number" min="0" step="1" id="<?php echo esc_attr( $id . '-lead-max' ); ?>" name="<?php echo esc_attr( $name . '[max]' ); ?>" value="<?php echo esc_attr( ( $lead['min'] ?? null ) === ( $lead['max'] ?? null ) ? '' : (string) $lead['max'] ); ?>" aria-describedby="<?php echo esc_attr( $id . '-lead-help' ); ?>" data-ppcam-lead-max>
					</p>
				</div>
				<p>
					<label for="<?php echo esc_attr( $id . '-lead-unit' ); ?>"><?php esc_html_e( 'Unit', 'custom-availability-messages-for-woocommerce' ); ?></label>
					<select id="<?php echo esc_attr( $id . '-lead-unit' ); ?>" name="<?php echo esc_attr( $name . '[unit]' ); ?>" data-ppcam-lead-unit>
						<?php foreach ( $units as $value => $caption ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $lead['unit'] ?? 'calendar_days', $value ); ?>><?php echo esc_html( $caption ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<p class="description" id="<?php echo esc_attr( $id . '-lead-help' ); ?>"><?php esc_html_e( 'Time until the product is shipped. Leave the maximum blank to use a single value.', 'custom-availability-messages-for-woocommerce' ); ?></p>
			</div>
			<div data-ppcam-calendar-format-fields hidden>
				<p>
					<label for="<?php echo esc_attr( $id . '-calendar-format' ); ?>"><?php esc_html_e( 'Display calendar days as “days”', 'custom-availability-messages-for-woocommerce' ); ?></label>
					<select id="<?php echo esc_attr( $id . '-calendar-format' ); ?>" name="<?php echo esc_attr( $name . '[calendar_format]' ); ?>" aria-describedby="<?php echo esc_attr( $id . '-format-help' ); ?>" data-ppcam-calendar-format disabled>
						<?php foreach ( $formats as $value => $caption ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $format ?? 'inherit', $value ); ?>><?php echo esc_html( $caption ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<p class="description" id="<?php echo esc_attr( $id . '-format-help' ); ?>"><?php esc_html_e( 'Changes the wording only. The dispatch time is still measured in calendar days.', 'custom-availability-messages-for-woocommerce' ); ?></p>
			</div>
			<span class="ppcam-effective" role="status" data-ppcam-effective></span>
			<p class="ppcam-validation" role="alert" data-ppcam-validation hidden></p>
		</details>
		<?php
	}
}
