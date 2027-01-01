<?php
/**
 * Database schema SQL for Fennec Forms.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Schema definitions — kept pure enough to unit-test SQL shape without WP boot.
 */
final class Schema {

	public const FORMS_SUFFIX   = 'fennec_forms';
	public const ENTRIES_SUFFIX = 'fennec_form_entries';
	public const NOTES_SUFFIX   = 'fennec_form_entry_notes';

	/**
	 * Object cache group for reads of the plugin's own tables. Every write
	 * deletes the group's last_changed key, which retires all cached reads.
	 */
	public const CACHE_GROUP = 'fennec_forms';

	/**
	 * How long a cached read may live, for object caches that never evict.
	 */
	public const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Cache key for one read of the plugin's tables: the query name, its
	 * arguments and the group's current last_changed value.
	 *
	 * @param string            $name Query name.
	 * @param array<int, mixed> $args Query arguments.
	 */
	public static function cache_key( string $name, array $args ): string {
		return $name . ':' . md5( (string) wp_json_encode( $args ) ) . ':' . wp_cache_get_last_changed( self::CACHE_GROUP );
	}

	/**
	 * @param string $prefix Table prefix (defaults to $wpdb->prefix when available).
	 */
	public static function forms_table( string $prefix = '' ): string {
		if ( '' === $prefix && isset( $GLOBALS['wpdb'] ) ) {
			$prefix = $GLOBALS['wpdb']->prefix;
		}
		return $prefix . self::FORMS_SUFFIX;
	}

	/**
	 * @param string $prefix Table prefix.
	 */
	public static function entries_table( string $prefix = '' ): string {
		if ( '' === $prefix && isset( $GLOBALS['wpdb'] ) ) {
			$prefix = $GLOBALS['wpdb']->prefix;
		}
		return $prefix . self::ENTRIES_SUFFIX;
	}

	/**
	 * @param string $prefix Table prefix.
	 */
	public static function notes_table( string $prefix = '' ): string {
		if ( '' === $prefix && isset( $GLOBALS['wpdb'] ) ) {
			$prefix = $GLOBALS['wpdb']->prefix;
		}
		return $prefix . self::NOTES_SUFFIX;
	}

	/**
	 * @param string $prefix Table prefix for offline/unit use.
	 * @param string $charset Charset collate clause.
	 */
	public static function forms_table_sql( string $prefix = '', string $charset = '' ): string {
		$table = self::forms_table( $prefix );
		if ( '' === $charset && isset( $GLOBALS['wpdb'] ) ) {
			$charset = $GLOBALS['wpdb']->get_charset_collate();
		}

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(255) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'draft',
			fields longtext NULL,
			settings longtext NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY status (status)
		) {$charset};";
	}

	/**
	 * @param string $prefix Table prefix for offline/unit use.
	 * @param string $charset Charset collate clause.
	 */
	public static function entries_table_sql( string $prefix = '', string $charset = '' ): string {
		$table = self::entries_table( $prefix );
		if ( '' === $charset && isset( $GLOBALS['wpdb'] ) ) {
			$charset = $GLOBALS['wpdb']->get_charset_collate();
		}

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			form_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'unread',
			is_starred tinyint(1) unsigned NOT NULL DEFAULT 0,
			fields longtext NULL,
			ip_hash varchar(64) NOT NULL DEFAULT '',
			user_agent varchar(255) NOT NULL DEFAULT '',
			payment_status varchar(20) NOT NULL DEFAULT '',
			payment_amount bigint(20) unsigned NOT NULL DEFAULT 0,
			payment_refunded bigint(20) unsigned NOT NULL DEFAULT 0,
			payment_currency char(3) NOT NULL DEFAULT '',
			payment_gateway varchar(20) NOT NULL DEFAULT '',
			payment_mode varchar(4) NOT NULL DEFAULT '',
			payment_session varchar(191) NOT NULL DEFAULT '',
			transaction_id varchar(191) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY form_id (form_id),
			KEY status (status),
			KEY created_at (created_at),
			KEY payment_status (payment_status),
			KEY payment_session (payment_session),
			KEY transaction_id (transaction_id)
		) {$charset};";
	}

	/**
	 * Internal notes on entries (who wrote what, when).
	 *
	 * @param string $prefix Table prefix for offline/unit use.
	 * @param string $charset Charset collate clause.
	 */
	public static function notes_table_sql( string $prefix = '', string $charset = '' ): string {
		$table = self::notes_table( $prefix );
		if ( '' === $charset && isset( $GLOBALS['wpdb'] ) ) {
			$charset = $GLOBALS['wpdb']->get_charset_collate();
		}

		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			note text NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY entry_id (entry_id)
		) {$charset};";
	}
}
