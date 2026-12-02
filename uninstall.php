<?php
/**
 * Remove saved availability settings during WordPress plugin deletion.
 *
 * @package CustomAvailabilityMessages
 */

namespace PiotrPesta\CustomAvailabilityMessages;

( defined( 'ABSPATH' ) && defined( 'WP_UNINSTALL_PLUGIN' ) ) || exit;

require_once __DIR__ . '/includes/class-rules.php';
require_once __DIR__ . '/includes/class-lead-times.php';
require_once __DIR__ . '/includes/class-quantity-messages.php';

/** Remove the plugin's keys from the current site's option and metadata tables. */
function uninstall_site(): void {
	delete_option( Rules::OPTION );
	delete_option( Lead_Times::OPTION );
	delete_option( Quantity_Messages::OPTION );
	delete_option( 'ppcam_review_prompt' );
	delete_post_meta_by_key( Rules::META );
	delete_post_meta_by_key( Lead_Times::META );
	delete_metadata( 'term', 0, Rules::META, '', true );
	delete_metadata( 'term', 0, Lead_Times::META, '', true );
	delete_metadata( 'term', 0, Rules::PRIORITY, '', true );
}


/** Remove the plugin's settings from every site in this installation. */
function uninstall_plugin_data(): void {
	if ( ! is_multisite() ) {
		uninstall_site();
		return;
	}

	$offset = 0;
	do {
		$site_ids = get_sites(
			array(
				'fields'        => 'ids',
				'number'        => 100,
				'offset'        => $offset,
				'orderby'       => 'id',
				'order'         => 'ASC',
				'no_found_rows' => true,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id );
			try {
				uninstall_site();
			} finally {
				restore_current_blog();
			}
		}
		$count   = count( $site_ids );
		$offset += $count;
	} while ( 100 === $count );
}

uninstall_plugin_data();
