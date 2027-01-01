<?php
/**
 * Entry storage.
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
 * CRUD for the fennec_form_entries table.
 */
final class Entries_Repository {

	/**
	 * Statuses an entry can have. Starred is a separate flag.
	 */
	public const STATUSES = array( 'unread', 'read', 'spam', 'trash' );

	/**
	 * Payment states. '' means the entry carried no payment.
	 */
	public const PAYMENT_STATUSES = array( 'pending', 'processing', 'paid', 'failed', 'abandoned', 'refunded', 'partially_refunded' );

	/**
	 * Payment columns writable through create() and update_payment().
	 */
	private const PAYMENT_COLUMNS = array(
		'payment_status'   => '%s',
		'payment_amount'   => '%d',
		'payment_refunded' => '%d',
		'payment_currency' => '%s',
		'payment_gateway'  => '%s',
		'payment_mode'     => '%s',
		'payment_session'  => '%s',
		'transaction_id'   => '%s',
	);

	/**
	 * @param int                  $form_id    Form ID.
	 * @param array<string, mixed> $values     Sanitized values.
	 * @param string               $ip         Client IP (stored only as a keyed hash).
	 * @param string               $user_agent User agent.
	 * @param array<string, mixed> $extra      Optional: status, is_starred, created_at (UTC; imports), payment columns.
	 * @return int Entry ID, 0 on failure.
	 */
	public static function create( int $form_id, array $values, string $ip, string $user_agent, array $extra = array() ): int {
		global $wpdb;
		$data   = array(
			'form_id'    => $form_id,
			'status'     => in_array( $extra['status'] ?? '', self::STATUSES, true ) ? (string) $extra['status'] : 'unread',
			'is_starred' => empty( $extra['is_starred'] ) ? 0 : 1,
			'fields'     => wp_json_encode( $values ),
			'ip_hash'    => self::hash_ip( $ip ),
			'user_agent' => substr( sanitize_text_field( $user_agent ), 0, 255 ),
			'created_at' => self::is_datetime( (string) ( $extra['created_at'] ?? '' ) ) ? (string) $extra['created_at'] : current_time( 'mysql', true ),
		);
		$format = array( '%d', '%s', '%d', '%s', '%s', '%s', '%s' );
		foreach ( self::PAYMENT_COLUMNS as $column => $type ) {
			if ( array_key_exists( $column, $extra ) ) {
				$data[ $column ] = '%d' === $type ? (int) $extra[ $column ] : (string) $extra[ $column ];
				$format[]        = $type;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
		$ok = $wpdb->insert( Schema::entries_table(), $data, $format );
		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * @param string $ip Client IP.
	 */
	public static function hash_ip( string $ip ): string {
		return '' === $ip ? '' : hash_hmac( 'sha256', $ip, wp_salt( 'auth' ) );
	}

	/**
	 * @param int $id Entry ID.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$table     = Schema::entries_table();
		$cache_key = Schema::cache_key( 'entry', array( $id ) );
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
	 * @param int $form_id Form ID.
	 * @param int $limit   Page size.
	 * @param int $offset  Offset.
	 * @return list<array<string, mixed>>
	 */
	public static function for_form( int $form_id, int $limit = 20, int $offset = 0 ): array {
		global $wpdb;
		$table     = Schema::entries_table();
		$cache_key = Schema::cache_key( 'for_form', array( $form_id, $limit, $offset ) );
		$rows      = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE form_id = %d ORDER BY id DESC LIMIT %d OFFSET %d', $table, $form_id, $limit, $offset ),
				ARRAY_A
			);
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $rows, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return array_map( array( self::class, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Form of the most recent entry (spam and trash ignored), 0 when there are none.
	 */
	public static function latest_form_id(): int {
		global $wpdb;
		$cache_key = Schema::cache_key( 'latest_form', array() );
		$value     = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$value = $wpdb->get_var(
				$wpdb->prepare( "SELECT form_id FROM %i WHERE status NOT IN ('spam','trash') ORDER BY id DESC LIMIT 1", Schema::entries_table() )
			);
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $value, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return (int) $value;
	}

	/**
	 * Entries received across all forms, spam and trash excluded.
	 */
	public static function count_received(): int {
		global $wpdb;
		$cache_key = Schema::cache_key( 'count_received', array() );
		$value     = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$value = $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status NOT IN ('spam','trash')", Schema::entries_table() )
			);
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $value, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return (int) $value;
	}

	/**
	 * @param int    $form_id Form ID.
	 * @param string $status  Optional status filter.
	 */
	public static function count( int $form_id, string $status = '' ): int {
		global $wpdb;
		$table     = Schema::entries_table();
		$cache_key = Schema::cache_key( 'count', array( $form_id, $status ) );
		$value     = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE form_id = %d AND ( %s = '' OR status = %s )", $table, $form_id, $status, $status ) );
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $value, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return (int) $value;
	}

	/**
	 * @param int $id Entry ID.
	 */
	public static function mark_read( int $id ): void {
		self::set_status( array( $id ), 'read' );
	}

	/**
	 * Change the status of entries (read, unread, spam, trash).
	 *
	 * @param int[]  $ids    Entry IDs.
	 * @param string $status New status.
	 * @return int Rows changed.
	 */
	public static function set_status( array $ids, string $status ): int {
		global $wpdb;
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return 0;
		}
		$changed = 0;
		foreach ( self::ids( $ids ) as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
			$changed += (int) $wpdb->update( Schema::entries_table(), array( 'status' => $status ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
		}
		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
		return $changed;
	}

	/**
	 * @param int[] $ids     Entry IDs.
	 * @param bool  $starred Star or unstar.
	 * @return int Rows changed.
	 */
	public static function set_starred( array $ids, bool $starred ): int {
		global $wpdb;
		$changed = 0;
		foreach ( self::ids( $ids ) as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
			$changed += (int) $wpdb->update( Schema::entries_table(), array( 'is_starred' => $starred ? 1 : 0 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
		}
		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
		return $changed;
	}

	/**
	 * Replace an entry's stored values (admin edit; already validated).
	 *
	 * @param int                  $id     Entry ID.
	 * @param array<string, mixed> $values Values.
	 */
	public static function update_values( int $id, array $values ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
		$updated = $wpdb->update(
			Schema::entries_table(),
			array(
				'fields'     => wp_json_encode( $values ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
		return false !== $updated;
	}

	/**
	 * Update payment columns.
	 *
	 * @param int                  $id      Entry ID.
	 * @param array<string, mixed> $payment Column => value (payment_status, payment_amount, ...).
	 */
	public static function update_payment( int $id, array $payment ): bool {
		global $wpdb;
		$data   = array();
		$format = array();
		foreach ( self::PAYMENT_COLUMNS as $column => $type ) {
			if ( array_key_exists( $column, $payment ) ) {
				$data[ $column ] = '%d' === $type ? (int) $payment[ $column ] : (string) $payment[ $column ];
				$format[]        = $type;
			}
		}
		if ( array() === $data ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
		$updated = $wpdb->update( Schema::entries_table(), $data, array( 'id' => $id ), $format, array( '%d' ) );
		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
		return false !== $updated;
	}

	/**
	 * Atomically move an entry's payment from one of $from to a new state, so a
	 * webhook and a return-from-Checkout lookup racing each other apply it once.
	 *
	 * @param int                  $id      Entry ID.
	 * @param string[]             $from    Allowed current payment statuses.
	 * @param array<string, mixed> $payment Columns to set (must include payment_status).
	 * @return bool Whether this call made the change.
	 */
	public static function transition_payment( int $id, array $from, array $payment ): bool {
		global $wpdb;
		$from = array_values( array_intersect( $from, self::PAYMENT_STATUSES ) );
		if ( array() === $from || ! in_array( $payment['payment_status'] ?? '', self::PAYMENT_STATUSES, true ) ) {
			return false;
		}
		$data    = array();
		$formats = array();
		foreach ( self::PAYMENT_COLUMNS as $column => $type ) {
			if ( array_key_exists( $column, $payment ) ) {
				$data[ $column ] = '%d' === $type ? (int) $payment[ $column ] : (string) $payment[ $column ];
				$formats[]       = $type;
			}
		}
		// One conditional UPDATE per allowed current status: the row's status
		// matches at most one, and the first statement to change it wins.
		foreach ( $from as $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
			$updated = $wpdb->update(
				Schema::entries_table(),
				$data,
				array(
					'id'             => $id,
					'payment_status' => $status,
				),
				$formats,
				array( '%d', '%s' )
			);
			if ( 1 === (int) $updated ) {
				wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
				return true;
			}
		}
		return false;
	}

	/**
	 * Record a refund total, unless the same or a higher one is already stored.
	 *
	 * @param int    $id       Entry ID.
	 * @param string $status   refunded|partially_refunded.
	 * @param int    $refunded Total refunded so far (minor units).
	 * @return bool Whether this call made the change.
	 */
	public static function record_refund( int $id, string $status, int $refunded ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET payment_status = %s, payment_refunded = %d
					WHERE id = %d AND payment_refunded < %d AND payment_status IN ('paid','partially_refunded')",
				Schema::entries_table(),
				$status,
				$refunded,
				$id,
				$refunded
			)
		);
		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
		return 1 === (int) $changed;
	}

	/**
	 * @param string $column payment_session|transaction_id.
	 * @param string $value  Gateway ID.
	 * @return array<string, mixed>|null
	 */
	public static function find_by_payment( string $column, string $value ): ?array {
		global $wpdb;
		if ( '' === $value || ! in_array( $column, array( 'payment_session', 'transaction_id' ), true ) ) {
			return null;
		}
		$cache_key = Schema::cache_key( 'by_payment', array( $column, $value ) );
		$row       = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE %i = %s ORDER BY id DESC LIMIT 1', Schema::entries_table(), $column, $value ), ARRAY_A );
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $row, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Filtered, paginated entries of one form (the Entries screen, exports).
	 *
	 * @param array<string, mixed> $args form_id, view (all|unread|starred|spam|trash|any), search, date_from/date_to (UTC Y-m-d H:i:s), payment_status, order (asc|desc), per_page, page.
	 * @return list<array<string, mixed>>
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$w         = self::where_params( $args );
		$per_page  = max( 1, min( 500, (int) ( $args['per_page'] ?? 20 ) ) );
		$offset    = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * $per_page;
		$asc       = 'asc' === strtolower( (string) ( $args['order'] ?? 'desc' ) );
		$cache_key = Schema::cache_key( 'query', array( $w, $per_page, $offset, $asc ) );
		$rows      = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			if ( $asc ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM %i
							WHERE form_id = %d
							AND ( %s = 'any'
								OR ( %s = 'all' AND status NOT IN ('spam','trash') )
								OR ( %s = 'unread' AND status = 'unread' )
								OR ( %s = 'starred' AND is_starred = 1 AND status NOT IN ('spam','trash') )
								OR ( %s = 'spam' AND status = 'spam' )
								OR ( %s = 'trash' AND status = 'trash' ) )
							AND ( %s = '' OR fields LIKE %s OR fields LIKE %s OR id = %d )
							AND ( %s = '' OR created_at >= %s )
							AND ( %s = '' OR created_at <= %s )
							AND ( %s = '' OR ( %s = 'none' AND payment_status = '' ) OR payment_status = %s )
							ORDER BY id ASC LIMIT %d OFFSET %d",
						Schema::entries_table(),
						$w[0],
						$w[1],
						$w[2],
						$w[3],
						$w[4],
						$w[5],
						$w[6],
						$w[7],
						$w[8],
						$w[9],
						$w[10],
						$w[11],
						$w[12],
						$w[13],
						$w[14],
						$w[15],
						$w[16],
						$w[17],
						$per_page,
						$offset
					),
					ARRAY_A
				);
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM %i
							WHERE form_id = %d
							AND ( %s = 'any'
								OR ( %s = 'all' AND status NOT IN ('spam','trash') )
								OR ( %s = 'unread' AND status = 'unread' )
								OR ( %s = 'starred' AND is_starred = 1 AND status NOT IN ('spam','trash') )
								OR ( %s = 'spam' AND status = 'spam' )
								OR ( %s = 'trash' AND status = 'trash' ) )
							AND ( %s = '' OR fields LIKE %s OR fields LIKE %s OR id = %d )
							AND ( %s = '' OR created_at >= %s )
							AND ( %s = '' OR created_at <= %s )
							AND ( %s = '' OR ( %s = 'none' AND payment_status = '' ) OR payment_status = %s )
							ORDER BY id DESC LIMIT %d OFFSET %d",
						Schema::entries_table(),
						$w[0],
						$w[1],
						$w[2],
						$w[3],
						$w[4],
						$w[5],
						$w[6],
						$w[7],
						$w[8],
						$w[9],
						$w[10],
						$w[11],
						$w[12],
						$w[13],
						$w[14],
						$w[15],
						$w[16],
						$w[17],
						$per_page,
						$offset
					),
					ARRAY_A
				);
			}
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $rows, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return array_map( array( self::class, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The next rows of a CSV export, newest first. Read straight from the table:
	 * an export goes over each row once, so caching it would only fill memory.
	 *
	 * @param array<string, mixed> $args   Same filters as query().
	 * @param int                  $before Only entries with a lower ID (0 = from the newest).
	 * @param int                  $limit  Rows.
	 * @return list<array<string, mixed>>
	 */
	public static function export_batch( array $args, int $before, int $limit ): array {
		global $wpdb;
		$w      = self::where_params( $args );
		$before = $before > 0 ? $before : PHP_INT_MAX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s; a one-off export is not cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
					WHERE form_id = %d
					AND ( %s = 'any'
						OR ( %s = 'all' AND status NOT IN ('spam','trash') )
						OR ( %s = 'unread' AND status = 'unread' )
						OR ( %s = 'starred' AND is_starred = 1 AND status NOT IN ('spam','trash') )
						OR ( %s = 'spam' AND status = 'spam' )
						OR ( %s = 'trash' AND status = 'trash' ) )
					AND ( %s = '' OR fields LIKE %s OR fields LIKE %s OR id = %d )
					AND ( %s = '' OR created_at >= %s )
					AND ( %s = '' OR created_at <= %s )
					AND ( %s = '' OR ( %s = 'none' AND payment_status = '' ) OR payment_status = %s )
					AND id < %d ORDER BY id DESC LIMIT %d",
				Schema::entries_table(),
				$w[0],
				$w[1],
				$w[2],
				$w[3],
				$w[4],
				$w[5],
				$w[6],
				$w[7],
				$w[8],
				$w[9],
				$w[10],
				$w[11],
				$w[12],
				$w[13],
				$w[14],
				$w[15],
				$w[16],
				$w[17],
				$before,
				$limit
			),
			ARRAY_A
		);
		return array_map( array( self::class, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Row count for query() arguments (ignores pagination).
	 *
	 * @param array<string, mixed> $args Same as query().
	 */
	public static function count_query( array $args ): int {
		global $wpdb;
		$w         = self::where_params( $args );
		$cache_key = Schema::cache_key( 'count_query', array( $w ) );
		$value     = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$value = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
						WHERE form_id = %d
						AND ( %s = 'any'
							OR ( %s = 'all' AND status NOT IN ('spam','trash') )
							OR ( %s = 'unread' AND status = 'unread' )
							OR ( %s = 'starred' AND is_starred = 1 AND status NOT IN ('spam','trash') )
							OR ( %s = 'spam' AND status = 'spam' )
							OR ( %s = 'trash' AND status = 'trash' ) )
						AND ( %s = '' OR fields LIKE %s OR fields LIKE %s OR id = %d )
						AND ( %s = '' OR created_at >= %s )
						AND ( %s = '' OR created_at <= %s )
						AND ( %s = '' OR ( %s = 'none' AND payment_status = '' ) OR payment_status = %s )",
					Schema::entries_table(),
					$w[0],
					$w[1],
					$w[2],
					$w[3],
					$w[4],
					$w[5],
					$w[6],
					$w[7],
					$w[8],
					$w[9],
					$w[10],
					$w[11],
					$w[12],
					$w[13],
					$w[14],
					$w[15],
					$w[16],
					$w[17]
				)
			);
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $value, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return (int) $value;
	}

	/**
	 * Entry counts per list view for a form.
	 *
	 * @param int $form_id Form ID.
	 * @return array<string, int> all, unread, starred, spam, trash.
	 */
	public static function view_counts( int $form_id ): array {
		global $wpdb;
		$cache_key = Schema::cache_key( 'view_counts', array( $form_id ) );
		$row       = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT SUM(status NOT IN ('spam','trash')) AS all_entries, SUM(status = 'unread') AS unread, SUM(is_starred = 1 AND status NOT IN ('spam','trash')) AS starred, SUM(status = 'spam') AS spam, SUM(status = 'trash') AS trash FROM %i WHERE form_id = %d",
					Schema::entries_table(),
					$form_id
				),
				ARRAY_A
			);
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $row, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		$row = is_array( $row ) ? $row : array();
		return array(
			'all'     => (int) ( $row['all_entries'] ?? 0 ),
			'unread'  => (int) ( $row['unread'] ?? 0 ),
			'starred' => (int) ( $row['starred'] ?? 0 ),
			'spam'    => (int) ( $row['spam'] ?? 0 ),
			'trash'   => (int) ( $row['trash'] ?? 0 ),
		);
	}

	/**
	 * IDs of entries (any form, any status) whose stored values contain an email
	 * address, for the personal data exporter and eraser. Callers re-check each
	 * entry's values for an exact match.
	 *
	 * @param string $email    Email address.
	 * @param int    $page     1-based page.
	 * @param int    $per_page Page size.
	 * @return list<int>
	 */
	public static function ids_containing_email( string $email, int $page, int $per_page ): array {
		global $wpdb;
		$email = sanitize_email( $email );
		if ( '' === $email ) {
			return array();
		}
		$per_page  = max( 1, min( 100, $per_page ) );
		$like      = '%' . $wpdb->esc_like( substr( (string) wp_json_encode( $email ), 1, -1 ) ) . '%';
		$cache_key = Schema::cache_key( 'ids_by_email', array( $like, $per_page, $page ) );
		$ids       = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d/%s and cached in the object cache.
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE fields LIKE %s ORDER BY id ASC LIMIT %d OFFSET %d', Schema::entries_table(), $like, $per_page, ( max( 1, $page ) - 1 ) * $per_page ) );
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $ids, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Values for the placeholders of the fixed WHERE clause that query() and
	 * count_query() share, in order. Every filter is always present in the SQL and
	 * switched on or off by its own value, so the SQL text never changes and every
	 * value is bound by $wpdb->prepare().
	 * Unknown views and payment statuses fall back to the defaults.
	 *
	 * @param array<string, mixed> $args form_id, view, search, date_from, date_to, payment_status.
	 * @return list<int|string>
	 */
	public static function where_params( array $args ): array {
		global $wpdb;
		$view = (string) ( $args['view'] ?? 'all' );
		$view = in_array( $view, array( 'any', 'unread', 'starred', 'spam', 'trash' ), true ) ? $view : 'all';

		$search  = trim( (string) ( $args['search'] ?? '' ) );
		$like    = '';
		$encoded = '';
		$number  = -1;
		if ( '' !== $search ) {
			// Values are stored as JSON, which escapes non-ASCII characters and slashes: match both spellings.
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$encoded = '%' . $wpdb->esc_like( substr( (string) wp_json_encode( $search ), 1, -1 ) ) . '%';
			$digits  = ltrim( $search, '#' );
			$number  = '' !== $digits && ctype_digit( $digits ) ? (int) $digits : -1;
		}

		$from = (string) ( $args['date_from'] ?? '' );
		$from = self::is_datetime( $from ) ? $from : '';
		$to   = (string) ( $args['date_to'] ?? '' );
		$to   = self::is_datetime( $to ) ? $to : '';

		$payment = (string) ( $args['payment_status'] ?? '' );
		$payment = 'none' === $payment || in_array( $payment, self::PAYMENT_STATUSES, true ) ? $payment : '';

		return array( (int) ( $args['form_id'] ?? 0 ), $view, $view, $view, $view, $view, $view, $search, $like, $encoded, $number, $from, $from, $to, $to, $payment, $payment, $payment );
	}

	/**
	 * Delete an entry. Extensions holding copies of its data listen to entry-deleted.
	 *
	 * @param int $id Entry ID.
	 */
	public static function delete( int $id ): void {
		global $wpdb;
		$entry = self::find( $id );
		if ( ! $entry ) {
			return;
		}
		/**
		 * Fires before an entry is deleted (e.g. to remove its uploaded files).
		 *
		 * @param array<string, mixed>      $entry Entry.
		 * @param array<string, mixed>|null $form  Its form.
		 */
		do_action( 'fennec_forms_before_entry_delete', $entry, Forms_Repository::find( (int) $entry['form_id'] ) );
		// Two plain statements, notes first: a joined DELETE is not portable to every database WordPress runs on.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
		$wpdb->delete( Schema::notes_table(), array( 'entry_id' => $id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
		$wpdb->delete( Schema::entries_table(), array( 'id' => $id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
		Events::emit(
			'fennec-forms/entry-deleted',
			array(
				'entry_id' => $id,
				'form_id'  => $entry['form_id'],
			)
		);
	}

	/**
	 * @param int $form_id Form ID.
	 */
	public static function delete_for_form( int $form_id ): void {
		global $wpdb;
		// Notes first, while their entries can still be found.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE entry_id IN ( SELECT id FROM %i WHERE form_id = %d )', Schema::notes_table(), Schema::entries_table(), $form_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- write to the plugin's own custom table (no WordPress API exists); cached reads are retired below.
		$wpdb->delete( Schema::entries_table(), array( 'form_id' => $form_id ), array( '%d' ) );
		wp_cache_delete( 'last_changed', Schema::CACHE_GROUP );
	}

	/**
	 * @param string $value Candidate "Y-m-d H:i:s".
	 */
	private static function is_datetime( string $value ): bool {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value );
	}

	/**
	 * @param array<mixed> $ids Raw IDs.
	 * @return list<int>
	 */
	private static function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/**
	 * @param array<string, mixed> $row DB row.
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$values = json_decode( (string) $row['fields'], true );
		return array(
			'id'         => (int) $row['id'],
			'form_id'    => (int) $row['form_id'],
			'status'     => (string) $row['status'],
			'is_starred' => ! empty( $row['is_starred'] ),
			'values'     => is_array( $values ) ? $values : array(),
			'created_at' => (string) $row['created_at'],
			'updated_at' => (string) ( $row['updated_at'] ?? '' ),
			'payment'    => array(
				'status'         => (string) ( $row['payment_status'] ?? '' ),
				'amount'         => (int) ( $row['payment_amount'] ?? 0 ),
				'refunded'       => (int) ( $row['payment_refunded'] ?? 0 ),
				'currency'       => (string) ( $row['payment_currency'] ?? '' ),
				'gateway'        => (string) ( $row['payment_gateway'] ?? '' ),
				'mode'           => (string) ( $row['payment_mode'] ?? '' ),
				'session'        => (string) ( $row['payment_session'] ?? '' ),
				'transaction_id' => (string) ( $row['transaction_id'] ?? '' ),
			),
		);
	}
}
