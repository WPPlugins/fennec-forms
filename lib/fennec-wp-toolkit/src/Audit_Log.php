<?php
/**
 * Lightweight audit log for Arbiter-style propose → execute trails.
 *
 * @package Fennec\Toolkit
 */

declare(strict_types=1);

namespace Fennec\Toolkit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores audit events in a custom table when WordPress is loaded.
 */
final class Audit_Log {

	public const TABLE_SUFFIX = 'fennec_audit_log';

	/**
	 * SQL for dbDelta.
	 */
	public static function schema_sql(): string {
		global $wpdb;
		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			plugin_slug varchar(64) NOT NULL DEFAULT '',
			action_name varchar(191) NOT NULL DEFAULT '',
			status varchar(32) NOT NULL DEFAULT 'recorded',
			actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			context longtext NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY plugin_slug (plugin_slug),
			KEY action_name (action_name),
			KEY created_at (created_at)
		) {$charset};";
	}

	/**
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Delete a plugin's events older than a number of days.
	 *
	 * @param string $plugin_slug Plugin slug.
	 * @param int    $days        Days to keep.
	 */
	public static function prune( string $plugin_slug, int $days ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- daily clean-up of the toolkit's own audit table (no WordPress API exists); nothing is read, so nothing to cache.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE plugin_slug = %s AND created_at < %s', self::table_name(), $plugin_slug, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Record an audit event.
	 *
	 * @param string               $plugin_slug Plugin slug.
	 * @param string               $action_name Action identifier.
	 * @param array<string, mixed> $context     Arbitrary context (JSON-encoded).
	 * @param string               $status      recorded|proposed|approved|executed|rejected|rolled_back.
	 */
	public static function record(
		string $plugin_slug,
		string $action_name,
		array $context = array(),
		string $status = 'recorded'
	): void {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! method_exists( $wpdb, 'insert' ) ) {
			return;
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- append-only write to the toolkit's own audit table (no WordPress API exists); never read back here, so nothing to cache.
			self::table_name(),
			array(
				'plugin_slug'   => $plugin_slug,
				'action_name'   => $action_name,
				'status'        => $status,
				'actor_user_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
				'context'       => wp_json_encode( $context ),
				'created_at'    => function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s' )
		);
	}
}
