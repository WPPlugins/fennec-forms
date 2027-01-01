<?php
/**
 * Entry management handlers (admin-post.php; capability + nonce checked).
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Forms\Payments\Controller as Payments;
use Fennec\Forms\Payments\Money;
use Fennec\Forms\Payments\Order;
use Fennec\Toolkit\Audit_Log;
use Fennec\Toolkit\Events;


/**
 * Status changes, stars, bulk actions, notes, edits, resends, column choice, CSV.
 */
final class Entries_Actions {

	public const COLUMNS_META = 'fennec_forms_entry_columns';

	/**
	 * Actions allowed on single entries (row links, entry screen) and in bulk (except resend).
	 */
	private const SINGLE = array( 'read', 'unread', 'star', 'unstar', 'spam', 'not_spam', 'trash', 'restore', 'resend' );

	/**
	 * Hook registrations.
	 */
	public static function register(): void {
		add_action( 'admin_post_fennec_forms_entries_bulk', array( self::class, 'bulk' ) );
		add_action( 'admin_post_fennec_forms_entry_action', array( self::class, 'single' ) );
		add_action( 'admin_post_fennec_forms_entry_note', array( self::class, 'add_note' ) );
		add_action( 'admin_post_fennec_forms_delete_note', array( self::class, 'delete_note' ) );
		add_action( 'admin_post_fennec_forms_update_entry', array( self::class, 'update' ) );
		add_action( 'admin_post_fennec_forms_entry_columns', array( self::class, 'save_columns' ) );
		add_action( 'init', array( self::class, 'define_events' ) );
		add_filter( 'fennec_forms_admin_messages', array( self::class, 'messages' ) );
		add_filter( 'fennec_forms_admin_errors', array( self::class, 'errors' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
	}

	/**
	 * Styles for the Entries, Tools, and Settings screens.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function assets( string $hook ): void {
		foreach ( array( 'fennec-forms-entries', 'fennec-forms-tools', 'fennec-forms-settings' ) as $page ) {
			if ( false !== strpos( $hook, $page ) ) {
				wp_enqueue_style( 'fennec-forms-entries', FENNEC_FORMS_URL . 'assets/css/entries.css', array(), FENNEC_FORMS_VERSION );
				return;
			}
		}
	}

	/**
	 * Declare entry-management events.
	 */
	public static function define_events(): void {
		$id = array( 'type' => 'integer' );
		Events::define(
			'fennec-forms/entry-status-changed',
			array(
				'label'       => __( 'Form entries changed status', 'fennec-forms' ),
				'description' => __( 'Entries were marked read/unread, starred, marked as spam, trashed, or restored in wp-admin.', 'fennec-forms' ),
				'data_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'form_id'   => $id,
						'entry_ids' => array(
							'type'  => 'array',
							'items' => $id,
						),
						'change'    => array(
							'type' => 'string',
							'enum' => array( 'read', 'unread', 'star', 'unstar', 'spam', 'not_spam', 'trash', 'restore' ),
						),
					),
				),
			)
		);
		Events::define(
			'fennec-forms/entry-updated',
			array(
				'label'       => __( 'Form entry edited', 'fennec-forms' ),
				'data_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'entry_id' => $id,
						'form_id'  => $id,
						'changed'  => array(
							'type'        => 'array',
							'description' => 'Keys of the fields whose values changed.',
						),
						'user_id'  => $id,
					),
				),
			)
		);
		Events::define(
			'fennec-forms/entry-note-added',
			array(
				'label'       => __( 'Note added to a form entry', 'fennec-forms' ),
				'data_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'entry_id' => $id,
						'note_id'  => $id,
						'user_id'  => array(
							'type'        => 'integer',
							'description' => '0 for notes the plugin adds (payments, refunds).',
						),
					),
				),
			)
		);
	}

	/**
	 * @param array<string, string> $messages Notices.
	 * @return array<string, string>
	 */
	public static function messages( array $messages ): array {
		return array_merge(
			$messages,
			array(
				'entries_read'     => __( 'Marked as read.', 'fennec-forms' ),
				'entries_unread'   => __( 'Marked as unread.', 'fennec-forms' ),
				'entries_star'     => __( 'Starred.', 'fennec-forms' ),
				'entries_unstar'   => __( 'Star removed.', 'fennec-forms' ),
				'entries_spam'     => __( 'Marked as spam.', 'fennec-forms' ),
				'entries_not_spam' => __( 'Moved out of spam.', 'fennec-forms' ),
				'entries_trash'    => __( 'Moved to the trash. You can restore entries from the Trash view.', 'fennec-forms' ),
				'entries_restore'  => __( 'Restored from the trash.', 'fennec-forms' ),
				'entries_deleted'  => __( 'Permanently deleted.', 'fennec-forms' ),
				'entry_resent'     => __( 'Notifications sent again.', 'fennec-forms' ),
				'entry_updated'    => __( 'Entry updated.', 'fennec-forms' ),
				'entry_unchanged'  => __( 'No changes to save.', 'fennec-forms' ),
				'note_added'       => __( 'Note added.', 'fennec-forms' ),
				'note_deleted'     => __( 'Note deleted.', 'fennec-forms' ),
				'columns_saved'    => __( 'Columns updated.', 'fennec-forms' ),
			)
		);
	}

	/**
	 * @param array<string, string> $errors Error notices.
	 * @return array<string, string>
	 */
	public static function errors( array $errors ): array {
		$errors['entries_none']        = __( 'Select at least one entry first.', 'fennec-forms' );
		$errors['entry_resend_failed'] = __( 'WordPress could not send the notifications. Check this site\'s email settings.', 'fennec-forms' );
		return $errors;
	}

	/**
	 * Bulk action from the entries list.
	 */
	public static function bulk(): void {
		check_admin_referer( 'fennec_forms_entries_bulk_' . ( isset( $_POST['form'] ) ? absint( $_POST['form'] ) : 0 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
		$form_id = isset( $_POST['form'] ) ? absint( $_POST['form'] ) : 0;

		$action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		if ( '' === $action || '-1' === $action ) {
			$action = isset( $_POST['bulk_action2'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action2'] ) ) : '';
		}
		if ( ! in_array( $action, array_merge( self::SINGLE, array( 'export', 'delete' ) ), true ) ) {
			$action = '';
		}
		$ids  = isset( $_POST['entries'] ) && is_array( $_POST['entries'] ) ? array_map( 'absint', wp_unslash( $_POST['entries'] ) ) : array();
		$ids  = self::owned( $form_id, $ids );
		$back = self::return_url( $form_id, isset( $_POST['_fennec_return'] ) ? esc_url_raw( wp_unslash( $_POST['_fennec_return'] ) ) : '' );

		if ( array() === $ids ) {
			self::redirect( $back, 'entries_none' );
		}

		$form = Forms_Repository::find( $form_id );
		if ( 'export' === $action && $form ) {
			self::stream_csv(
				$form,
				array( 'form_id' => $form_id ),
				$ids
			);
			exit;
		}
		if ( 'delete' === $action ) {
			foreach ( $ids as $id ) {
				Entries_Repository::delete( $id );
			}
			Audit_Log::record(
				FENNEC_FORMS_SLUG,
				'delete-entries',
				array(
					'form_id'   => $form_id,
					'entry_ids' => $ids,
				),
				'executed'
			);
			self::redirect( $back, 'entries_deleted' );
		}
		if ( ! in_array( $action, self::SINGLE, true ) || 'resend' === $action ) {
			self::redirect( $back, '' );
		}
		self::apply( $form_id, $ids, $action );
		self::redirect( $back, 'entries_' . $action );
	}

	/**
	 * One action on one entry (row links and the entry screen).
	 */
	public static function single(): void {
		check_admin_referer( 'fennec_forms_entry_' . ( isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
		$id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;

		$entry = Entries_Repository::find( $id );
		$do    = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		if ( ! $entry || ! in_array( $do, self::SINGLE, true ) ) {
			wp_die( esc_html__( 'Entry not found.', 'fennec-forms' ), 404 );
		}
		$form_id = (int) $entry['form_id'];
		$back    = self::return_url( $form_id, isset( $_GET['_fennec_return'] ) ? esc_url_raw( wp_unslash( $_GET['_fennec_return'] ) ) : '' );

		if ( 'resend' === $do ) {
			$form = Forms_Repository::find( $form_id );
			if ( $form ) {
				$sent = Notifications::send( $form, $entry['values'], $id );
				/**
				 * Fires when an admin re-sends an entry's notifications (extensions resend theirs).
				 *
				 * @param int                  $entry_id Entry ID.
				 * @param array<string, mixed> $form     Form.
				 * @param array<string, mixed> $values   Entry values.
				 */
				do_action( 'fennec_forms_notifications_resent', $id, $form, $entry['values'] );
				Audit_Log::record( FENNEC_FORMS_SLUG, 'resend-notifications', array( 'entry_id' => $id ), $sent ? 'executed' : 'failed' );
				if ( ! $sent ) {
					self::redirect( $back, 'entry_resend_failed' );
				}
			}
			self::redirect( $back, 'entry_resent' );
		}

		self::apply( $form_id, array( $id ), $do );
		self::redirect( $back, 'entries_' . $do );
	}

	/**
	 * @param int    $form_id Form ID.
	 * @param int[]  $ids     Entry IDs (already checked to belong to the form).
	 * @param string $change  read|unread|star|unstar|spam|not_spam|trash|restore.
	 */
	private static function apply( int $form_id, array $ids, string $change ): void {
		switch ( $change ) {
			case 'star':
			case 'unstar':
				Entries_Repository::set_starred( $ids, 'star' === $change );
				break;
			case 'not_spam':
			case 'restore':
				Entries_Repository::set_status( $ids, 'unread' ); // It may not have been read: show it as new.
				break;
			default:
				Entries_Repository::set_status( $ids, $change );
		}
		if ( in_array( $change, array( 'spam', 'trash', 'restore', 'not_spam' ), true ) ) {
			Audit_Log::record(
				FENNEC_FORMS_SLUG,
				$change . '-entries',
				array(
					'form_id'   => $form_id,
					'entry_ids' => $ids,
				),
				'executed'
			);
		}
		Events::emit(
			'fennec-forms/entry-status-changed',
			array(
				'form_id'   => $form_id,
				'entry_ids' => $ids,
				'change'    => $change,
			)
		);
	}

	/**
	 * Add a note to an entry.
	 */
	public static function add_note(): void {
		check_admin_referer( 'fennec_forms_entry_note_' . ( isset( $_POST['entry'] ) ? absint( $_POST['entry'] ) : 0 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
		$id    = isset( $_POST['entry'] ) ? absint( $_POST['entry'] ) : 0;
		$entry = Entries_Repository::find( $id );
		if ( ! $entry ) {
			wp_die( esc_html__( 'Entry not found.', 'fennec-forms' ), 404 );
		}
		$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$made = Entry_Notes::add( $id, $note, get_current_user_id() );
		self::redirect( Entries_Admin::entry_url( (int) $entry['form_id'], $id ), $made ? 'note_added' : '', '#fennec-notes' );
	}

	/**
	 * Delete a note (anyone with the plugin capability, like every other entry action).
	 */
	public static function delete_note(): void {
		check_admin_referer( 'fennec_forms_delete_note_' . ( isset( $_GET['note'] ) ? absint( $_GET['note'] ) : 0 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
		$note_id = isset( $_GET['note'] ) ? absint( $_GET['note'] ) : 0;
		$note    = Entry_Notes::find( $note_id );
		if ( ! $note ) {
			wp_die( esc_html__( 'Note not found.', 'fennec-forms' ), 404 );
		}
		Entry_Notes::delete( $note_id );
		$entry = Entries_Repository::find( (int) $note['entry_id'] );
		self::redirect( Entries_Admin::entry_url( $entry ? (int) $entry['form_id'] : 0, (int) $note['entry_id'] ), 'note_deleted', '#fennec-notes' );
	}

	/**
	 * Save an edited entry, re-validated through each field's type.
	 */
	public static function update(): void {
		check_admin_referer( 'fennec_forms_update_entry_' . ( isset( $_POST['entry'] ) ? absint( $_POST['entry'] ) : 0 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
		$id    = isset( $_POST['entry'] ) ? absint( $_POST['entry'] ) : 0;
		$entry = Entries_Repository::find( $id );
		$form  = $entry ? Forms_Repository::find( (int) $entry['form_id'] ) : null;
		if ( ! $entry || ! $form ) {
			wp_die( esc_html__( 'Entry not found.', 'fennec-forms' ), 404 );
		}

		// Sanitized at read; each field type then validates its own value.
		$submitted = isset( $_POST['fennec_f'] ) && is_array( $_POST['fennec_f'] ) ? map_deep( wp_unslash( $_POST['fennec_f'] ), 'sanitize_textarea_field' ) : array();
		foreach ( $form['fields'] as $field ) {
			// A web address takes the URL sanitizer: the text sanitizer drops "%20".
			$key = (string) $field['key'];
			if ( 'url' === $field['type'] && isset( $_POST['fennec_f'][ $key ] ) && is_string( $_POST['fennec_f'][ $key ] ) ) {
				$address = sanitize_url( wp_strip_all_tags( wp_unslash( $_POST['fennec_f'][ $key ] ) ), array( 'https', 'http' ) );
				// Text that is not a usable address stays as read above, so validation can say so.
				if ( '' !== $address ) {
					$submitted[ $key ] = $address;
				}
			}
		}
		$result = self::validate_edit( $form, $entry, $submitted );

		if ( array() !== $result['errors'] ) {
			// Only the errors and the per-field validated values are kept, never raw input.
			set_transient(
				'fennec_forms_edit_' . get_current_user_id() . '_' . $id,
				array(
					'errors' => array_map( 'sanitize_text_field', $result['errors'] ),
					'values' => $result['submitted'],
				),
				10 * MINUTE_IN_SECONDS
			);
			wp_safe_redirect( add_query_arg( 'action', 'edit', Entries_Admin::entry_url( (int) $form['id'], $id ) ) );
			exit;
		}

		$changed = array();
		foreach ( $result['values'] as $key => $value ) {
			if ( wp_json_encode( $value ) !== wp_json_encode( $entry['values'][ $key ] ?? null ) ) {
				$changed[] = (string) $key;
			}
		}
		if ( array() === $changed ) {
			self::redirect( Entries_Admin::entry_url( (int) $form['id'], $id ), 'entry_unchanged' );
		}

		Entries_Repository::update_values( $id, $result['values'] );
		/* translators: %s: comma-separated field labels */
		Entry_Notes::add( $id, sprintf( __( 'Edited: %s', 'fennec-forms' ), implode( ', ', self::labels( $form, $changed ) ) ), get_current_user_id() );
		Audit_Log::record(
			FENNEC_FORMS_SLUG,
			'edit-entry',
			array(
				'entry_id' => $id,
				'changed'  => $changed,
			),
			'executed'
		);
		Events::emit(
			'fennec-forms/entry-updated',
			array(
				'entry_id' => $id,
				'form_id'  => (int) $form['id'],
				'changed'  => $changed,
				'user_id'  => get_current_user_id(),
			)
		);
		self::redirect( Entries_Admin::entry_url( (int) $form['id'], $id ), 'entry_updated' );
	}

	/**
	 * Validate edited values. Fields that cannot be edited (uploads, products,
	 * totals, calculations) keep their stored values.
	 *
	 * @param array<string, mixed> $form      Form.
	 * @param array<string, mixed> $entry     Entry.
	 * @param array<mixed>         $submitted Sanitized input keyed by field key.
	 * @return array{values: array<string, mixed>, errors: array<string, string>, submitted: array<string, mixed>} `submitted` holds only the per-field validated values (for re-display).
	 */
	public static function validate_edit( array $form, array $entry, array $submitted ): array {
		$editable = array_values( array_filter( $form['fields'], array( self::class, 'is_editable' ) ) );
		$result   = Fields::validate_submission( $editable, $submitted );
		$values   = $entry['values'];
		foreach ( $editable as $field ) {
			if ( array_key_exists( $field['key'], $result['values'] ) ) {
				$values[ $field['key'] ] = $result['values'][ $field['key'] ];
			}
		}
		return array(
			'values'    => $values,
			'errors'    => $result['errors'],
			'submitted' => $result['values'],
		);
	}

	/**
	 * Whether a field can be changed on the edit screen.
	 *
	 * @param array<string, mixed> $field Definition.
	 */
	public static function is_editable( array $field ): bool {
		$type     = Fields::type( $field );
		$editable = $type->is_input() && ! $type->needs_multipart() && ! in_array( (string) $field['type'], array( 'product', 'total', 'calculation' ), true );
		/**
		 * Whether admins may edit this field's stored value.
		 *
		 * @param bool                 $editable Default: inputs except uploads and computed/payment fields.
		 * @param array<string, mixed> $field    Definition.
		 */
		return (bool) apply_filters( 'fennec_forms_entry_editable_field', $editable, $field );
	}

	/**
	 * Save which fields show as columns on the entries list (per user, per form).
	 */
	public static function save_columns(): void {
		check_admin_referer( 'fennec_forms_entry_columns_' . ( isset( $_POST['form'] ) ? absint( $_POST['form'] ) : 0 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
		$form_id = isset( $_POST['form'] ) ? absint( $_POST['form'] ) : 0;
		$form    = Forms_Repository::find( $form_id );
		if ( ! $form ) {
			wp_die( esc_html__( 'Form not found.', 'fennec-forms' ), 404 );
		}
		$chosen = isset( $_POST['columns'] ) && is_array( $_POST['columns'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['columns'] ) ) : array();
		$keys   = array_column( array_filter( $form['fields'], array( Fields::class, 'is_input' ) ), 'key' );
		$prefs  = get_user_meta( get_current_user_id(), self::COLUMNS_META, true );
		$prefs  = is_array( $prefs ) ? $prefs : array();

		$prefs[ $form_id ] = array_values( array_intersect( $chosen, $keys ) );
		update_user_meta( get_current_user_id(), self::COLUMNS_META, $prefs );
		self::redirect( self::return_url( $form_id, isset( $_POST['_fennec_return'] ) ? esc_url_raw( wp_unslash( $_POST['_fennec_return'] ) ) : '' ), 'columns_saved' );
	}

	/**
	 * Stream entries as CSV (spreadsheet-safe cells, UTF-8 BOM for Excel).
	 *
	 * @param array<string, mixed> $form Form.
	 * @param array<string, mixed> $args Entries_Repository::query() filters.
	 * @param int[]|null           $ids  Only these entries (already checked to belong to the form); null for all that match.
	 */
	public static function stream_csv( array $form, array $args, ?array $ids = null ): void {
		$filename = sanitize_file_name( sanitize_title( $form['title'] ) . '-entries-' . gmdate( 'Y-m-d' ) . '.csv' );
		Uploads::clear_output();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		// Rows are written with SplTempFileObject::fputcsv() into a temporary
		// stream (memory, spilling to a temp file, removed when the request
		// ends) and then sent as the download body. Every cell passes through
		// Fields::csv_safe() so spreadsheet apps never run it as a formula.
		$out = new \SplTempFileObject( 2 * MB_IN_BYTES );

		$columns  = array_values( array_filter( $form['fields'], array( Fields::class, 'is_input' ) ) );
		$payments = Order::form_has_products( $form );
		$header   = array( Fields::csv_safe( __( 'Entry ID', 'fennec-forms' ) ), Fields::csv_safe( __( 'Submitted (UTC)', 'fennec-forms' ) ) );
		foreach ( $columns as $field ) {
			$header[] = Fields::csv_safe( (string) $field['label'] );
		}
		if ( $payments ) {
			foreach ( array( __( 'Payment status', 'fennec-forms' ), __( 'Payment amount', 'fennec-forms' ), __( 'Currency', 'fennec-forms' ), __( 'Refunded', 'fennec-forms' ), __( 'Transaction ID', 'fennec-forms' ) ) as $heading ) {
				$header[] = Fields::csv_safe( $heading );
			}
		}
		// No escape character: PHP's default would leave a quote after a backslash unescaped.
		$out->fputcsv( $header, ',', '"', '' );

		$args['form_id'] = (int) $form['id'];
		$before          = 0;
		if ( null !== $ids ) {
			rsort( $ids );
		}
		do {
			if ( null === $ids ) {
				$entries = Entries_Repository::export_batch( $args, $before, 500 );
			} else {
				$entries = array_filter( array_map( array( Entries_Repository::class, 'find' ), $ids ) );
			}
			foreach ( $entries as $entry ) {
				$row = array( (int) $entry['id'], Fields::csv_safe( (string) $entry['created_at'] ) );
				foreach ( $columns as $field ) {
					$row[] = Fields::csv_safe( Fields::plain( Fields::format( $field, $entry['values'][ $field['key'] ] ?? '' ) ) );
				}
				if ( $payments ) {
					$pay = $entry['payment'];
					array_push(
						$row,
						Fields::csv_safe( '' === $pay['status'] ? '' : (string) Payments::status_label( $pay['status'] ) ),
						Fields::csv_safe( '' === $pay['status'] ? '' : (string) Money::from_minor( (int) $pay['amount'], '' !== $pay['currency'] ? $pay['currency'] : 'usd' ) ),
						Fields::csv_safe( strtoupper( (string) $pay['currency'] ) ),
						Fields::csv_safe( $pay['refunded'] > 0 ? (string) Money::from_minor( (int) $pay['refunded'], $pay['currency'] ) : '' ),
						Fields::csv_safe( (string) $pay['transaction_id'] )
					);
				}
				$out->fputcsv( $row, ',', '"', '' );
				$before = (int) $entry['id'];
			}
			$more = null === $ids && 500 === count( $entries );
		} while ( $more );

		$out->rewind();
		echo "\xEF\xBB\xBF"; // UTF-8 byte-order mark so Excel reads the file as UTF-8.
		$out->fpassthru();
	}

	/**
	 * Keep only IDs of entries that belong to the form.
	 *
	 * @param int   $form_id Form ID.
	 * @param int[] $ids     Candidate IDs.
	 * @return list<int>
	 */
	private static function owned( int $form_id, array $ids ): array {
		$ids   = array_values( array_unique( array_filter( $ids ) ) );
		$owned = array();
		foreach ( array_slice( $ids, 0, 500 ) as $id ) {
			$entry = Entries_Repository::find( (int) $id );
			if ( $entry && (int) $entry['form_id'] === $form_id ) {
				$owned[] = (int) $id;
			}
		}
		return $owned;
	}

	/**
	 * @param array<string, mixed> $form Form.
	 * @param string[]             $keys Field keys.
	 * @return string[]
	 */
	private static function labels( array $form, array $keys ): array {
		$labels = array();
		foreach ( $form['fields'] as $field ) {
			if ( in_array( $field['key'], $keys, true ) ) {
				$labels[] = (string) $field['label'];
			}
		}
		return $labels;
	}

	/**
	 * The entries list URL the action came from (filters kept), or the plain list.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $raw     Requested return URL, read by the calling handler after its nonce check.
	 */
	private static function return_url( int $form_id, string $raw ): string {
		$fallback = Admin::entries_url( $form_id );
		if ( '' !== $raw && 0 === strpos( $raw, 'admin.php?page=fennec-forms-entries' ) ) {
			return wp_validate_redirect( admin_url( $raw ), $fallback );
		}
		return $fallback;
	}

	/**
	 * @param string $url     Target.
	 * @param string $message Notice key.
	 * @param string $anchor  Optional #fragment.
	 * @return never
	 */
	private static function redirect( string $url, string $message, string $anchor = '' ): void {
		$url = remove_query_arg( 'message', $url );
		wp_safe_redirect( ( '' !== $message ? add_query_arg( 'message', $message, $url ) : $url ) . $anchor );
		exit;
	}
}
