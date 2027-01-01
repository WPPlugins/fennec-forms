<?php
/**
 * Internal notes on entries.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Toolkit\Events;

/**
 * Notes are visible only in wp-admin. user_id 0 marks a system note (e.g.
 * "Payment refunded in Stripe"), so the entry keeps its own history.
 */
final class Entry_Notes {

	public const MAX_LENGTH = 5000;

	/**
	 * @param int    $entry_id Entry ID.
	 * @param string $note     Plain text (sanitized here).
	 * @param int    $user_id  Author (0 = system).
	 * @return int Note ID, 0 on failure.
	 */
	public static function add( int $entry_id, string $note, int $user_id ): int {
		global $wpdb;
		$note = trim( sanitize_textarea_field( $note ) );
		if ( '' === $note || $entry_id <= 0 ) {
			return 0;
		}
		$note = function_exists( 'mb_substr' ) ? mb_substr( $note, 0, self::MAX_LENGTH ) : substr( $note, 0, self::MAX_LENGTH );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
		$ok = $wpdb->insert(
			Schema::notes_table(),
			array(
				'entry_id'   => $entry_id,
				'user_id'    => $user_id,
				'note'       => $note,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s' )
		);
		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
		if ( ! $ok ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;
		Events::emit(
			'fennec-forms/entry-note-added',
			array(
				'entry_id' => $entry_id,
				'note_id'  => $id,
				'user_id'  => $user_id,
			)
		);
		return $id;
	}

	/**
	 * @param int $entry_id Entry ID.
	 * @return list<array{id: int, entry_id: int, user_id: int, note: string, created_at: string}>
	 */
	public static function for_entry( int $entry_id ): array {
		global $wpdb;
		$cache_key = Schema::cache_key( 'notes', array( $entry_id ) );
		$rows      = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE entry_id = %d ORDER BY id ASC', Schema::notes_table(), $entry_id ), ARRAY_A );
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $rows, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return array_map(
			static fn( array $row ): array => array(
				'id'         => (int) $row['id'],
				'entry_id'   => (int) $row['entry_id'],
				'user_id'    => (int) $row['user_id'],
				'note'       => (string) $row['note'],
				'created_at' => (string) $row['created_at'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * @param int $id Note ID.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$cache_key = Schema::cache_key( 'note', array( $id ) );
		$row       = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::notes_table(), $id ), ARRAY_A );
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $row, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param int $id Note ID.
	 */
	public static function delete( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
		$wpdb->delete( Schema::notes_table(), array( 'id' => $id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
	}

	/**
	 * Note counts per entry (list screen badge).
	 *
	 * @param int[] $entry_ids Entry IDs.
	 * @return array<int, int>
	 */
	public static function counts( array $entry_ids ): array {
		global $wpdb;
		$entry_ids = array_values( array_filter( array_map( 'absint', $entry_ids ) ) );
		if ( array() === $entry_ids ) {
			return array();
		}
		// One indexed range query over the page's IDs; rows outside the list are dropped below.
		$cache_key = Schema::cache_key( 'note_counts', array( min( $entry_ids ), max( $entry_ids ) ) );
		$rows      = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT entry_id, COUNT(*) AS n FROM %i WHERE entry_id BETWEEN %d AND %d GROUP BY entry_id', Schema::notes_table(), min( $entry_ids ), max( $entry_ids ) ),
				ARRAY_A
			);
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $rows, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		$wanted = array_flip( $entry_ids );
		$out    = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( isset( $wanted[ (int) $row['entry_id'] ] ) ) {
				$out[ (int) $row['entry_id'] ] = (int) $row['n'];
			}
		}
		return $out;
	}
}
