<?php
/**
 * Uninstall script for AI Semantic Internal Links plugin.
 *
 * Only removes plugin data when the user has explicitly opted in
 * via Internal Linking > Settings > "Delete the settings when the plugin is deleted".
 * The Pinecone vector index is never affected.
 *
 * @package AISemanticInternalLinks
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete the data of one site, when its administrator has opted in.
 *
 * @return void
 */
function ilsej_uninstall_site() {
	// Jobs of a plugin that is gone do nothing, so they go in any case.
	wp_unschedule_hook( 'ilsej_async_index_event' );
	wp_unschedule_hook( 'ilsej_async_delete_event' );
	wp_unschedule_hook( 'ilsej_async_prune_event' );

	$settings = get_option( 'ilsej_settings', [] );
	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	// Delete plugin options.
	foreach ( [ 'ilsej_settings', 'ilsej_old_slug_cleaned', 'ilsej_key_errors', 'ilsej_index_site', 'ilsej_failed_posts' ] as $option ) {
		delete_option( $option );
	}

	// Delete all plugin transients: indexing run, rate limits, errors.
	$transients = [
		'ilsej_index_run',
		'ilsej_index_queue',
		'ilsej_index_total',
		'ilsej_index_processed',
		'ilsej_index_vector_count',
		'ilsej_rate_embedding_generation',
		'ilsej_rate_pinecone_query',
		'ilsej_rate_pinecone_upsert',
		'ilsej_rate_key_check',
		'ilsej_last_error',
		'ilsej_settings_errors',
		'ilsej_batch_fail_count',
	];
	foreach ( $transients as $transient ) {
		delete_transient( $transient );
	}

	// Dynamic transients: GCP tokens, related posts, and the budgets of visitors and editors.
	global $wpdb;
	foreach ( [ 'ilsej_gcp_token_', 'ilsej_related_', 'ilsej_public_search_', 'ilsej_editor_' ] as $prefix ) {
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no function deletes by prefix.
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . $prefix ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%'
			)
		);
	}
}

if ( is_multisite() ) {
	$ilsej_site_ids = get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	);
	foreach ( $ilsej_site_ids as $ilsej_site_id ) {
		switch_to_blog( $ilsej_site_id );
		ilsej_uninstall_site();
		restore_current_blog();
	}
} else {
	ilsej_uninstall_site();
}
