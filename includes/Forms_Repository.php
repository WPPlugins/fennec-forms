<?php
/**
 * Form definition storage.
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
 * CRUD for the fennec_forms table.
 */
final class Forms_Repository {

	public const STATUSES = array( 'publish', 'draft' );

	/**
	 * @return array<string, mixed>
	 */
	public static function default_settings(): array {
		return array(
			'submit_label'    => __( 'Submit', 'fennec-forms' ),
			'success_message' => __( 'Thanks! Your submission has been received.', 'fennec-forms' ),
			'confirmation'    => 'message',
			'captcha'         => true,
			'redirect_url'    => '',
			'notify_enabled'  => true,
			'notify_to'       => '',
			'notify_subject'  => __( 'New submission: {form_title}', 'fennec-forms' ),
			'notify_message'  => "{all_fields}\n\n" . __( 'View entry: {entry_url}', 'fennec-forms' ),
			'confirm_enabled' => false,
			'confirm_field'   => '',
			'confirm_subject' => __( 'We received your submission', 'fennec-forms' ),
			'confirm_message' => __( 'Thanks for getting in touch. We will get back to you soon.', 'fennec-forms' ),
		);
	}

	/**
	 * @param int $id Form ID.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$table     = Schema::forms_table();
		$cache_key = Schema::cache_key( 'form', array( $id ) );
		$row       = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A );
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $row, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * @param string $status Optional status filter.
	 * @return list<array<string, mixed>>
	 */
	public static function all( string $status = '' ): array {
		global $wpdb;
		$table     = Schema::forms_table();
		$cache_key = Schema::cache_key( 'forms', array( $status ) );
		$rows      = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE ( %s = '' OR status = %s ) ORDER BY id DESC", $table, $status, $status ), ARRAY_A );
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $rows, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return array_map( array( self::class, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Insert (id 0) or update a form. Inputs must already be sanitized.
	 *
	 * @param string                     $title    Title.
	 * @param list<array<string, mixed>> $fields   Field definitions.
	 * @param array<string, mixed>       $settings Settings.
	 * @param string                     $status   publish|draft.
	 * @param int                        $id       Existing ID or 0.
	 * @return int Form ID, 0 on failure.
	 */
	public static function save( string $title, array $fields, array $settings, string $status, int $id = 0 ): int {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$data = array(
			'title'      => $title,
			'status'     => in_array( $status, self::STATUSES, true ) ? $status : 'draft',
			'fields'     => wp_json_encode( array_values( $fields ) ),
			'settings'   => wp_json_encode( array_merge( self::default_settings(), $settings ) ),
			'updated_at' => $now,
		);

		if ( $id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
			$ok    = $wpdb->update( Schema::forms_table(), $data, array( 'id' => $id ), array( '%s', '%s', '%s', '%s', '%s' ), array( '%d' ) );
			$saved = false === $ok ? 0 : $id;
		} else {
			$data['created_at'] = $now;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
			$ok    = $wpdb->insert( Schema::forms_table(), $data, array( '%s', '%s', '%s', '%s', '%s', '%s' ) );
			$saved = $ok ? (int) $wpdb->insert_id : 0;
		}

		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );

		if ( $saved ) {
			Events::emit(
				'fennec-forms/form-saved',
				array(
					'form_id' => $saved,
					'title'   => $title,
					'status'  => $data['status'],
					'created' => 0 === $id,
				)
			);
		}
		return $saved;
	}

	/**
	 * Delete a form and all of its entries.
	 *
	 * @param int $id Form ID.
	 */
	public static function delete( int $id ): void {
		global $wpdb;
		Entries_Repository::delete_for_form( $id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
		$deleted = $wpdb->delete( Schema::forms_table(), array( 'id' => $id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
		if ( $deleted ) {
			Events::emit( 'fennec-forms/form-deleted', array( 'form_id' => $id ) );
		}
	}

	/**
	 * @param array<string, mixed> $row DB row.
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$fields   = json_decode( (string) $row['fields'], true );
		$settings = json_decode( (string) $row['settings'], true );
		return array(
			'id'         => (int) $row['id'],
			'title'      => (string) $row['title'],
			'status'     => (string) $row['status'],
			'fields'     => is_array( $fields ) ? $fields : array(),
			'settings'   => array_merge( self::default_settings(), is_array( $settings ) ? $settings : array() ),
			'created_at' => (string) $row['created_at'],
			'updated_at' => (string) $row['updated_at'],
		);
	}
}
