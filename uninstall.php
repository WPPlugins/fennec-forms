<?php
/**
 * Uninstall — data retention by default.
 *
 * Fennec Forms does NOT delete forms/entries on uninstall unless the site
 * explicitly opts in (Fennec Forms → Settings → Data, stored as the
 * fennec_forms_delete_data_on_uninstall option; off by default).
 * This prevents accidental customer data loss.
 *
 * On multisite every site in the network is visited: each site's scheduled
 * tasks are cleared, and its data is deleted only when that site's own
 * setting is on.
 *
 * @package FennecForms
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Usage consent never survives uninstall, even when content is retained.
$fennec_forms_clear_usage = static function (): void {
	wp_clear_scheduled_hook( 'fennec_forms_usage_heartbeat' );
	delete_option( 'fennec_forms_usage_consent' );
};
if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $fennec_forms_usage_site ) {
		switch_to_blog( (int) $fennec_forms_usage_site );
		$fennec_forms_clear_usage();
		restore_current_blog();
	}
} else {
	$fennec_forms_clear_usage();
}

// The audit table is shared by the Fennec plugins. Read the list of installed plugins fresh:
// a bulk delete may have removed one of them earlier in this request.
wp_clean_plugins_cache( false );
$fennec_forms_others = array_intersect(
	array( 'fennec-members/fennec-members.php', 'fennec-learn/fennec-learn.php' ),
	array_keys( get_plugins() )
);

/**
 * Clean up the current site.
 *
 * @return string 'deleted', 'kept', or 'none' when the plugin stored nothing here.
 */
$fennec_forms_uninstall_site = static function () use ( $fennec_forms_others ): string {
	global $wpdb;

	// Scheduled tasks have no handler once the plugin is gone.
	wp_unschedule_hook( 'fennec_forms_deliver_webhook' );
	wp_unschedule_hook( 'fennec_forms_check_payment' );
	wp_unschedule_hook( 'fennec_forms_check_storage' );
	wp_unschedule_hook( 'fennec_forms_migrate_storage' );

	if ( ! get_option( 'fennec_forms_delete_data_on_uninstall', false ) ) {
		// Leave tables and options in place.
		return false !== get_option( 'fennec_forms_db_version', false ) ? 'kept' : 'none';
	}

	// fennec_form_deliveries: created by Fennec Forms 1.0.0 and 1.0.1 for queued webhooks;
	// rows are copies of entries.
	foreach ( array( 'fennec_form_deliveries', 'fennec_form_entries', 'fennec_form_entry_notes', 'fennec_forms' ) as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall with "Delete data" on removes the plugin's own tables; there is no API for this.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
	}

	// Delete only this plugin's rows from the shared audit table, and the table itself only
	// when it is empty and no other Fennec plugin is installed.
	$audit = $wpdb->prefix . 'fennec_audit_log';
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall with "Delete data" on; there is no API for the plugins' own table, and nothing is read again later.
	if ( null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $audit ) ) ) ) {
		$wpdb->delete( $audit, array( 'plugin_slug' => 'fennec-forms' ), array( '%s' ) );
		if ( ! $fennec_forms_others && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $audit ) ) ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $audit ) );
		}
	}
	// phpcs:enable

	// Uploaded files: the private folder inside uploads (uploads/fennec-forms-private-{random},
	// named in an option) and the pre-1.1.4 uploads/fennec-forms; per site on multisite.
	$fennec_forms_basedir = trailingslashit( wp_upload_dir( null, false )['basedir'] );
	$fennec_forms_dirs    = array( $fennec_forms_basedir . 'fennec-forms' );
	$fennec_forms_suffix  = (string) get_option( 'fennec_forms_private_dir_suffix', '' );
	if ( 1 === preg_match( '/^[a-f0-9]{32}$/', $fennec_forms_suffix ) ) {
		$fennec_forms_dirs[] = $fennec_forms_basedir . 'fennec-forms-private-' . $fennec_forms_suffix;
	}
	if ( function_exists( 'WP_Filesystem' ) && WP_Filesystem( false, untrailingslashit( $fennec_forms_basedir ), true ) ) {
		global $wp_filesystem;
		foreach ( $fennec_forms_dirs as $fennec_forms_dir ) {
			if ( $wp_filesystem->is_dir( $fennec_forms_dir ) ) {
				$wp_filesystem->delete( $fennec_forms_dir, true );
			}
		}
	}

	// Site settings hold the CAPTCHA and Stripe secret keys: an explicit deletion must not leave them behind.
	delete_option( 'fennec_forms_settings' );
	delete_option( 'fennec_forms_payments' );
	delete_option( 'fennec_forms_imports' );
	delete_option( 'fennec_forms_import_maps' );
	delete_option( 'fennec_forms_welcome' );
	delete_option( 'fennec_forms_db_version' );
	delete_option( 'fennec_forms_activated_at' );
	delete_option( 'fennec_forms_delete_data_on_uninstall' );
	delete_option( 'fennec_forms_rate_limited_at' );
	delete_option( 'fennec_forms_upgrade_lock' );
	// The only record of the folder's random name: keep it while the folder is still there.
	clearstatcache();
	if ( ! is_dir( (string) end( $fennec_forms_dirs ) ) ) {
		delete_option( 'fennec_forms_private_dir_suffix' );
	}
	delete_option( 'fennec_forms_storage_migration' );
	delete_option( 'fennec_forms_storage_check' );

	// Transients, deleted by name. The others are per visitor, user or event and expire on
	// their own: submission limits (10 minutes), entry edit drafts and notices (up to an
	// hour) and Stripe event markers (7 days).
	delete_transient( 'fennec_forms_storage_migrating' );
	delete_transient( 'fennec_forms_tables_failed' );
	foreach ( $fennec_forms_dirs as $fennec_forms_dir ) {
		delete_transient( 'fennec_forms_probe_' . md5( $fennec_forms_dir ) );
	}

	// Drop anything the object cache still holds for the deleted tables and transients.
	if ( wp_cache_supports( 'flush_group' ) ) {
		wp_cache_flush_group( 'fennec_forms' );
		wp_cache_flush_group( 'fennec_forms_import' );
	}
	return 'deleted';
};

$fennec_forms_results = array();

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $fennec_forms_site_id ) {
		switch_to_blog( (int) $fennec_forms_site_id );
		$fennec_forms_results[] = $fennec_forms_uninstall_site();
		restore_current_blog();
	}
} else {
	$fennec_forms_results[] = $fennec_forms_uninstall_site();
}

// Personal screen choices are user meta, shared by the network: removed only when no site keeps its data.
if ( in_array( 'deleted', $fennec_forms_results, true ) && ! in_array( 'kept', $fennec_forms_results, true ) ) {
	delete_metadata( 'user', 0, 'fennec_forms_entry_columns', '', true );
	delete_metadata( 'user', 0, 'fennec_forms_review_prompt', '', true );
	delete_metadata( 'user', 0, 'fennec_forms_welcome_dismissed', '', true );
}
