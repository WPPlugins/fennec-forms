<?php
/**
 * Activation / deactivation.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Toolkit\Audit_Log;

/**
 * Handles install schema. Does not delete data on deactivate.
 */
final class Activator {

	public const DB_VERSION = '0.3.1';

	/**
	 * Transient set when the tables could not be created, so that a failing database is not asked on every request.
	 */
	public const FAILED_TRANSIENT = 'fennec_forms_tables_failed';

	/**
	 * Run on plugin activation.
	 *
	 * @param bool $network_wide Network-wide activation on multisite.
	 */
	public static function activate( $network_wide = false ): void {
		Welcome::on_activate( (bool) $network_wide );
		if ( self::install() ) {
			Uploads::after_upgrade();
		}
		add_option( 'fennec_forms_activated_at', gmdate( 'c' ), '', false );
	}

	/**
	 * Create or update the tables, and record the version only when they exist.
	 */
	public static function install(): bool {
		if ( ! self::create_tables() ) {
			set_transient( self::FAILED_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS );
			return false;
		}
		delete_transient( self::FAILED_TRANSIENT );
		update_option( 'fennec_forms_db_version', self::DB_VERSION, true );
		return true;
	}

	/**
	 * Run on plugin deactivation: stop scheduled jobs and withdraw usage sharing
	 * if the site had opted in. Forms, entries, files and settings are kept.
	 *
	 * @param bool $network Network-wide deactivation.
	 */
	public static function deactivate( bool $network = false ): void {
		\Fennec\Toolkit\Usage_Consent::deactivate( 'fennec-forms', $network );
		if ( $network && is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::clear_schedules();
				restore_current_blog();
			}
			return;
		}
		self::clear_schedules();
	}

	/**
	 * Remove this site's scheduled jobs.
	 */
	private static function clear_schedules(): void {
		foreach ( array( Webhooks::CRON_HOOK, Uploads::CHECK_HOOK, Uploads::MIGRATE_HOOK, Payments\Controller::CHECK_HOOK ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Create or upgrade tables via dbDelta.
	 *
	 * @return bool Whether every table exists afterwards.
	 */
	public static function create_tables(): bool {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( Schema::forms_table_sql() );
		dbDelta( Schema::entries_table_sql() );
		dbDelta( Schema::notes_table_sql() );
		dbDelta( Audit_Log::schema_sql() );

		foreach ( array( Schema::forms_table(), Schema::entries_table(), Schema::notes_table(), Audit_Log::table_name() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- confirms that dbDelta() created the table; there is no API for this and a cached answer would be wrong.
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( ! is_string( $found ) || 0 !== strcasecmp( $found, $table ) ) {
				return false;
			}
		}
		return true;
	}
}
