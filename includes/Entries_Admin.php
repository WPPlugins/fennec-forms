<?php
/**
 * Entries screens: list, single entry, edit.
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
use Fennec\Toolkit\Stripe\Client;

/**
 * Inbox-style entry management: views (all/unread/starred/spam/trash), search
 * across values, date and payment filters, bulk actions, column chooser, notes,
 * editing, and notification resends.
 */
final class Entries_Admin {

	public const PER_PAGE = 20;

	/**
	 * Views besides the default "all".
	 */
	private const VIEWS = array( 'unread', 'starred', 'spam', 'trash' );

	/**
	 * Route the Entries screen.
	 */
	public static function render(): void {
		$forms = Forms_Repository::all();
		echo '<div class="wrap fennec-forms-admin fennec-entries">';

		if ( array() === $forms ) {
			echo '<h1>' . esc_html__( 'Entries', 'fennec-forms' ) . '</h1>';
			printf( '<p>%s <a href="%s">%s</a></p></div>', esc_html__( 'No forms yet.', 'fennec-forms' ), esc_url( Admin::builder_url() ), esc_html__( 'Create your first form', 'fennec-forms' ) );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
		$form_id = isset( $_GET['form'] ) && is_string( $_GET['form'] ) ? absint( wp_unslash( $_GET['form'] ) ) : 0;
		if ( 0 === $form_id ) {
			$form_id = self::default_form_id( $forms, Entries_Repository::latest_form_id() );
		}
		$form = Forms_Repository::find( $form_id );
		if ( ! $form ) {
			echo '<h1>' . esc_html__( 'Entries', 'fennec-forms' ) . '</h1><p>' . esc_html__( 'Form not found.', 'fennec-forms' ) . '</p></div>';
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
		$entry_id = isset( $_GET['entry'] ) && is_string( $_GET['entry'] ) ? absint( wp_unslash( $_GET['entry'] ) ) : 0;
		if ( $entry_id > 0 ) {
			$entry = Entries_Repository::find( $entry_id );
			if ( ! $entry || $entry['form_id'] !== $form_id ) {
				echo '<h1>' . esc_html__( 'Entries', 'fennec-forms' ) . '</h1><p>' . esc_html__( 'Entry not found.', 'fennec-forms' ) . '</p></div>';
				return;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
			$action = isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
			if ( 'edit' === $action ) {
				self::render_edit( $form, $entry );
			} else {
				self::render_entry( $form, $entry );
			}
			echo '</div>';
			return;
		}

		self::render_list( $forms, $form );
		echo '</div>';
	}

	/**
	 * The form the Entries screen opens on: the one with the most recent entry,
	 * else the newest form (so a just-created form with no entries doesn't hide the inbox).
	 *
	 * @param list<array<string, mixed>> $forms     All forms, newest first.
	 * @param int                        $latest_id Form of the most recent entry (0 = none).
	 */
	public static function default_form_id( array $forms, int $latest_id ): int {
		if ( $latest_id > 0 && in_array( $latest_id, array_map( static fn( array $form ): int => (int) $form['id'], $forms ), true ) ) {
			return $latest_id;
		}
		return (int) ( $forms[0]['id'] ?? 0 );
	}

	/**
	 * The list screen's filter, search and page parameters. Each one is unslashed
	 * and sanitized as it is read, then checked: a known view or payment status,
	 * a real calendar date, a whole page number.
	 *
	 * These are the screen's bookmarkable filter and pagination links, so there is
	 * no nonce. They only narrow what is listed; the CSV export that reuses them
	 * verifies its own nonce and capability first.
	 *
	 * @return array{view: string, s: string, from: string, to: string, payment: string, paged: int}
	 */
	private static function list_query(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters; nothing is changed.
		$view    = isset( $_GET['view'] ) && is_string( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$search  = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$from    = isset( $_GET['from'] ) && is_string( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$to      = isset( $_GET['to'] ) && is_string( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		$payment = isset( $_GET['payment'] ) && is_string( $_GET['payment'] ) ? sanitize_key( wp_unslash( $_GET['payment'] ) ) : '';
		$paged   = isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return array(
			'view'    => in_array( $view, self::VIEWS, true ) ? $view : '',
			's'       => $search,
			'from'    => self::valid_date( $from ),
			'to'      => self::valid_date( $to ),
			'payment' => in_array( $payment, self::payment_filters(), true ) ? $payment : '',
			'paged'   => $paged,
		);
	}

	/**
	 * The date itself when it is a real Y-m-d calendar date, else ''.
	 *
	 * @param string $date Candidate.
	 */
	public static function valid_date( string $date ): string {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $date : '';
	}

	/**
	 * Query arguments from the list screen's GET filters.
	 *
	 * @param int $form_id Form ID.
	 * @return array<string, mixed>
	 */
	public static function filters_from_request( int $form_id ): array {
		$query = self::list_query();
		return array(
			'form_id'        => $form_id,
			'view'           => '' !== $query['view'] ? $query['view'] : 'all',
			'search'         => $query['s'],
			'date_from'      => '' !== $query['from'] ? get_gmt_from_date( $query['from'] . ' 00:00:00' ) : '',
			'date_to'        => '' !== $query['to'] ? get_gmt_from_date( $query['to'] . ' 23:59:59' ) : '',
			'payment_status' => $query['payment'],
			'page'           => max( 1, $query['paged'] ),
			'per_page'       => self::PER_PAGE,
		);
	}

	/**
	 * Values the payment filter accepts.
	 *
	 * @return string[]
	 */
	private static function payment_filters(): array {
		return array_merge( array( 'none' ), Entries_Repository::PAYMENT_STATUSES );
	}

	/**
	 * @param int $form_id  Form ID.
	 * @param int $entry_id Entry ID.
	 */
	public static function entry_url( int $form_id, int $entry_id ): string {
		return Admin::entries_url( $form_id ) . '&entry=' . $entry_id;
	}

	/**
	 * Link that opens an entry from the list. It carries a nonce because opening
	 * an unread entry this way also marks it read.
	 *
	 * @param int $form_id  Form ID.
	 * @param int $entry_id Entry ID.
	 */
	private static function open_url( int $form_id, int $entry_id ): string {
		return add_query_arg( '_fennec_open', wp_create_nonce( 'fennec_forms_open_' . $entry_id ), self::entry_url( $form_id, $entry_id ) );
	}

	/**
	 * Entries list.
	 *
	 * @param list<array<string, mixed>> $forms All forms (switcher).
	 * @param array<string, mixed>       $form  Current form.
	 */
	private static function render_list( array $forms, array $form ): void {
		$form_id  = (int) $form['id'];
		$args     = self::filters_from_request( $form_id );
		$query    = self::list_query();
		$counts   = Entries_Repository::view_counts( $form_id );
		$total    = Entries_Repository::count_query( $args );
		$entries  = Entries_Repository::query( $args );
		$columns  = self::columns( $form );
		$payments = Order::form_has_products( $form );
		$notes    = Entry_Notes::counts( array_column( $entries, 'id' ) );
		$return   = self::current_query();
		$filtered = '' !== $args['search'] || '' !== $args['date_from'] || '' !== $args['date_to'] || '' !== $args['payment_status'];

		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Entries', 'fennec-forms' ) . '</h1>';
		echo '<form method="get" class="fennec-entries-switch"><input type="hidden" name="page" value="fennec-forms-entries">';
		echo '<label for="fennec-entries-form" class="screen-reader-text">' . esc_html__( 'Form', 'fennec-forms' ) . '</label><select id="fennec-entries-form" name="form" data-fennec-autosubmit>';
		foreach ( $forms as $option ) {
			printf( '<option value="%d"%s>%s</option>', (int) $option['id'], selected( $form_id, (int) $option['id'], false ), esc_html( $option['title'] ) );
		}
		echo '</select> <noscript><button class="button">' . esc_html__( 'Show', 'fennec-forms' ) . '</button></noscript></form>';
		printf( ' <a class="page-title-action" href="%s">%s</a>', esc_url( Admin::builder_url( $form_id ) ), esc_html__( 'Edit form', 'fennec-forms' ) );
		echo '<hr class="wp-header-end">';
		Admin::notice();
		Review_Prompt::render();

		// Views.
		$views = array(
			'all'     => __( 'All', 'fennec-forms' ),
			'unread'  => __( 'Unread', 'fennec-forms' ),
			'starred' => __( 'Starred', 'fennec-forms' ),
			'spam'    => __( 'Spam', 'fennec-forms' ),
			'trash'   => __( 'Trash', 'fennec-forms' ),
		);
		echo '<ul class="subsubsub">';
		$links = array();
		foreach ( $views as $view => $label ) {
			if ( in_array( $view, array( 'spam', 'trash' ), true ) && 0 === $counts[ $view ] && $args['view'] !== $view ) {
				continue;
			}
			$links[] = sprintf(
				'<li class="%1$s"><a href="%2$s"%3$s>%4$s <span class="count">(%5$s)</span></a>',
				esc_attr( $view ),
				esc_url( add_query_arg( 'view', $view, Admin::entries_url( $form_id ) ) ),
				$args['view'] === $view ? ' class="' . esc_attr( 'current' ) . '" aria-current="' . esc_attr( 'page' ) . '"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $counts[ $view ] ) )
			);
		}
		echo wp_kses( implode( ' |</li>', $links ) . '</li></ul>', Renderer::admin_allowed_html() );

		// Filters.
		echo '<form method="get" class="fennec-entries-filters" role="search">';
		echo '<input type="hidden" name="page" value="fennec-forms-entries">';
		printf( '<input type="hidden" name="form" value="%d">', (int) $form_id );
		printf( '<input type="hidden" name="view" value="%s">', esc_attr( $args['view'] ) );
		printf(
			'<label class="fennec-filter"><span>%s</span><input type="search" name="s" value="%s" placeholder="%s"></label>',
			esc_html__( 'Search', 'fennec-forms' ),
			esc_attr( $args['search'] ),
			esc_attr__( 'Name, email, any answer, or #ID', 'fennec-forms' )
		);
		printf( '<label class="fennec-filter"><span>%s</span><input type="date" name="from" value="%s"></label>', esc_html__( 'From', 'fennec-forms' ), esc_attr( $query['from'] ) );
		printf( '<label class="fennec-filter"><span>%s</span><input type="date" name="to" value="%s"></label>', esc_html__( 'To', 'fennec-forms' ), esc_attr( $query['to'] ) );
		if ( $payments ) {
			echo '<label class="fennec-filter"><span>' . esc_html__( 'Payment', 'fennec-forms' ) . '</span><select name="payment"><option value="">' . esc_html__( 'Any', 'fennec-forms' ) . '</option>';
			foreach ( self::payment_filters() as $status ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $status ), selected( $args['payment_status'], $status, false ), esc_html( Payments::status_label( 'none' === $status ? '' : $status ) ) );
			}
			echo '</select></label>';
		}
		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'fennec-forms' ) . '</button>';
		if ( $filtered ) {
			printf( ' <a class="fennec-filter-clear" href="%s">%s</a>', esc_url( add_query_arg( 'view', $args['view'], Admin::entries_url( $form_id ) ) ), esc_html__( 'Clear filters', 'fennec-forms' ) );
		}
		echo '</form>';

		self::render_column_chooser( $form, $columns, $return );

		if ( 0 === $total ) {
			echo '<div class="fennec-entries-empty"><p>';
			if ( $filtered ) {
				esc_html_e( 'No entries match these filters.', 'fennec-forms' );
			} elseif ( 'all' === $args['view'] ) {
				esc_html_e( 'No entries yet. Submissions will appear here.', 'fennec-forms' );
			} else {
				esc_html_e( 'Nothing here.', 'fennec-forms' );
			}
			echo '</p></div>';
			return;
		}

		// Bulk form + table.
		printf( '<form method="post" action="%s" id="fennec-entries-bulk" data-fennec-confirm-delete="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr__( 'Delete the selected entries permanently? This cannot be undone.', 'fennec-forms' ) );
		echo '<input type="hidden" name="action" value="fennec_forms_entries_bulk">';
		printf( '<input type="hidden" name="form" value="%d">', (int) $form_id );
		printf( '<input type="hidden" name="_fennec_return" value="%s">', esc_attr( $return ) );
		wp_nonce_field( 'fennec_forms_entries_bulk_' . $form_id );

		$export_args = array_filter(
			array(
				'view'    => 'all' !== $args['view'] ? $args['view'] : '',
				's'       => $args['search'],
				'from'    => $query['from'],
				'to'      => $query['to'],
				'payment' => $args['payment_status'],
			)
		);
		$export      = wp_nonce_url( add_query_arg( $export_args, admin_url( 'admin-post.php?action=fennec_forms_export&form=' . $form_id ) ), 'fennec_forms_export_' . $form_id );

		self::tablenav( 'top', $args, $total, $export );

		echo '<table class="wp-list-table widefat fixed striped table-view-list fennec-entries-table"><thead><tr>';
		echo '<td class="manage-column column-cb check-column"><label class="screen-reader-text" for="fennec-select-all">' . esc_html__( 'Select all', 'fennec-forms' ) . '</label><input id="fennec-select-all" type="checkbox"></td>';
		echo '<th scope="col" class="column-star"><span class="screen-reader-text">' . esc_html__( 'Starred', 'fennec-forms' ) . '</span></th>';
		echo '<th scope="col" class="column-primary">' . esc_html__( 'Submitted', 'fennec-forms' ) . '</th>';
		foreach ( $columns as $field ) {
			echo '<th scope="col">' . esc_html( $field['label'] ) . '</th>';
		}
		if ( $payments ) {
			echo '<th scope="col" class="column-payment">' . esc_html__( 'Payment', 'fennec-forms' ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $entries as $entry ) {
			self::row( $form, $entry, $columns, $payments, (int) ( $notes[ $entry['id'] ] ?? 0 ), $return, $args['view'] );
		}
		echo '</tbody></table>';
		self::tablenav( 'bottom', $args, $total, $export );
		echo '</form>';
	}

	/**
	 * One list row.
	 *
	 * @param array<string, mixed>       $form     Form.
	 * @param array<string, mixed>       $entry    Entry.
	 * @param list<array<string, mixed>> $columns  Field columns.
	 * @param bool                       $payments Show the payment column.
	 * @param int                        $notes    Note count.
	 * @param string                     $back     Return query.
	 * @param string                     $view     Current view.
	 */
	private static function row( array $form, array $entry, array $columns, bool $payments, int $notes, string $back, string $view ): void {
		$id      = (int) $entry['id'];
		$edit_to = add_query_arg( 'action', 'edit', self::entry_url( (int) $form['id'], $id ) );
		$view_to = self::open_url( (int) $form['id'], $id );
		$classes = array( 'unread' === $entry['status'] ? 'fennec-entry--unread' : '', $entry['is_starred'] ? 'fennec-entry--starred' : '' );

		printf( '<tr class="%s">', esc_attr( trim( implode( ' ', $classes ) ) ) );
		printf(
			'<th scope="row" class="check-column"><label class="screen-reader-text" for="fennec-cb-%1$d">%2$s</label><input id="fennec-cb-%1$d" type="checkbox" name="entries[]" value="%1$d"></th>',
			(int) $id,
			esc_html( sprintf( /* translators: %d: entry id */ __( 'Select entry #%d', 'fennec-forms' ), $id ) )
		);
		$star_do = $entry['is_starred'] ? 'unstar' : 'star';
		printf(
			'<td class="column-star"><a class="fennec-star%s" href="%s" aria-label="%s" title="%s"><span class="dashicons dashicons-star-%s" aria-hidden="true"></span></a></td>',
			esc_attr( $entry['is_starred'] ? ' is-starred' : '' ),
			esc_url( self::action_url( $id, $star_do, $back ) ),
			esc_attr( $entry['is_starred'] ? __( 'Remove star', 'fennec-forms' ) : __( 'Star', 'fennec-forms' ) ),
			esc_attr( $entry['is_starred'] ? __( 'Remove star', 'fennec-forms' ) : __( 'Star', 'fennec-forms' ) ),
			esc_attr( $entry['is_starred'] ? 'filled' : 'empty' )
		);

		echo '<td class="column-primary" data-colname="' . esc_attr__( 'Submitted', 'fennec-forms' ) . '">';
		printf( '<a class="row-title" href="%s">%s</a>', esc_url( $view_to ), esc_html( self::date( $entry['created_at'] ) ) );
		printf( ' <span class="fennec-entry-id">#%d</span>', (int) $id );
		if ( $notes > 0 ) {
			printf(
				' <span class="fennec-note-count" title="%1$s"><span class="dashicons dashicons-admin-comments" aria-hidden="true"></span><span class="screen-reader-text">%1$s</span>%2$d</span>',
				esc_attr( sprintf( /* translators: %d: notes */ _n( '%d note', '%d notes', $notes, 'fennec-forms' ), $notes ) ),
				(int) $notes
			);
		}

		$actions = array();
		if ( 'trash' === $entry['status'] ) {
			$actions['restore'] = sprintf( '<a href="%s">%s</a>', esc_url( self::action_url( $id, 'restore', $back ) ), esc_html__( 'Restore', 'fennec-forms' ) );
			$actions['delete']  = self::delete_link( $id );
		} elseif ( 'spam' === $entry['status'] ) {
			$actions['not_spam'] = sprintf( '<a href="%s">%s</a>', esc_url( self::action_url( $id, 'not_spam', $back ) ), esc_html__( 'Not spam', 'fennec-forms' ) );
			$actions['delete']   = self::delete_link( $id );
		} else {
			$actions['view']  = sprintf( '<a href="%s">%s</a>', esc_url( $view_to ), esc_html__( 'View', 'fennec-forms' ) );
			$actions['edit']  = sprintf( '<a href="%s">%s</a>', esc_url( $edit_to ), esc_html__( 'Edit', 'fennec-forms' ) );
			$actions['read']  = 'unread' === $entry['status']
				? sprintf( '<a href="%s">%s</a>', esc_url( self::action_url( $id, 'read', $back ) ), esc_html__( 'Mark read', 'fennec-forms' ) )
				: sprintf( '<a href="%s">%s</a>', esc_url( self::action_url( $id, 'unread', $back ) ), esc_html__( 'Mark unread', 'fennec-forms' ) );
			$actions['spam']  = sprintf( '<a href="%s">%s</a>', esc_url( self::action_url( $id, 'spam', $back ) ), esc_html__( 'Spam', 'fennec-forms' ) );
			$actions['trash'] = sprintf( '<span class="trash"><a href="%s">%s</a></span>', esc_url( self::action_url( $id, 'trash', $back ) ), esc_html__( 'Trash', 'fennec-forms' ) );
		}
		unset( $view );
		echo '<div class="row-actions">' . wp_kses( implode( ' | ', $actions ), Renderer::admin_allowed_html() ) . '</div>';
		echo '<button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'fennec-forms' ) . '</span></button>';
		echo '</td>';

		foreach ( $columns as $field ) {
			printf( '<td data-colname="%s">%s</td>', esc_attr( $field['label'] ), esc_html( wp_trim_words( Fields::format( $field, $entry['values'][ $field['key'] ] ?? '' ), 12 ) ) );
		}
		if ( $payments ) {
			printf( '<td class="column-payment" data-colname="%s">%s</td>', esc_attr__( 'Payment', 'fennec-forms' ), wp_kses( self::payment_badge( $entry ), Renderer::admin_allowed_html() ) );
		}
		echo '</tr>';
	}

	/**
	 * @param int $id Entry ID.
	 */
	private static function delete_link( int $id ): string {
		return sprintf(
			'<span class="delete"><a href="%s" data-fennec-confirm="%s">%s</a></span>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fennec_forms_delete_entry&entry=' . $id ), 'fennec_forms_delete_entry_' . $id ) ),
			esc_attr__( 'Delete this entry permanently? This cannot be undone.', 'fennec-forms' ),
			esc_html__( 'Delete permanently', 'fennec-forms' )
		);
	}

	/**
	 * Bulk actions + export + pagination bar.
	 *
	 * @param string               $which  top|bottom.
	 * @param array<string, mixed> $args   Query args.
	 * @param int                  $total  Matching entries.
	 * @param string               $export Export URL.
	 */
	private static function tablenav( string $which, array $args, int $total, string $export ): void {
		$suffix  = 'top' === $which ? '' : '2';
		$actions = 'trash' === $args['view']
			? array(
				'restore' => __( 'Restore', 'fennec-forms' ),
				'delete'  => __( 'Delete permanently', 'fennec-forms' ),
			)
			: ( 'spam' === $args['view']
				? array(
					'not_spam' => __( 'Not spam', 'fennec-forms' ),
					'delete'   => __( 'Delete permanently', 'fennec-forms' ),
				)
				: array(
					'read'   => __( 'Mark read', 'fennec-forms' ),
					'unread' => __( 'Mark unread', 'fennec-forms' ),
					'star'   => __( 'Star', 'fennec-forms' ),
					'unstar' => __( 'Remove star', 'fennec-forms' ),
					'spam'   => __( 'Mark as spam', 'fennec-forms' ),
					'trash'  => __( 'Move to trash', 'fennec-forms' ),
					'export' => __( 'Export selected (CSV)', 'fennec-forms' ),
				) );

		printf( '<div class="tablenav %s"><div class="alignleft actions bulkactions">', esc_attr( $which ) );
		printf( '<label for="fennec-bulk-%1$s" class="screen-reader-text">%2$s</label><select name="bulk_action%3$s" id="fennec-bulk-%1$s"><option value="-1">%4$s</option>', esc_attr( $which ), esc_html__( 'Bulk action', 'fennec-forms' ), esc_attr( $suffix ), esc_html__( 'Bulk actions', 'fennec-forms' ) );
		foreach ( $actions as $value => $label ) {
			printf( '<option value="%s">%s</option>', esc_attr( $value ), esc_html( $label ) );
		}
		printf( '</select> <button type="submit" class="button action">%s</button></div>', esc_html__( 'Apply', 'fennec-forms' ) );
		if ( 'top' === $which ) {
			printf( '<div class="alignleft fennec-entries-export"><a class="button" href="%s">%s</a></div>', esc_url( $export ), esc_html__( 'Export CSV', 'fennec-forms' ) );
		}

		$pages = (int) ceil( $total / self::PER_PAGE );
		echo '<div class="tablenav-pages"><span class="displaying-num">' . esc_html( sprintf( /* translators: %s: count */ _n( '%s entry', '%s entries', $total, 'fennec-forms' ), number_format_i18n( $total ) ) ) . '</span>';
		if ( $pages > 1 ) {
			echo '<span class="pagination-links">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'      => add_query_arg( 'paged', '%#%' ),
						'format'    => '',
						'current'   => (int) $args['page'],
						'total'     => $pages,
						'prev_text' => '&lsaquo;',
						'next_text' => '&rsaquo;',
					)
				)
			);
			echo '</span>';
		}
		echo '</div><br class="clear"></div>';
	}

	/**
	 * Column chooser (per user, per form).
	 *
	 * @param array<string, mixed>       $form    Form.
	 * @param list<array<string, mixed>> $columns Current columns.
	 * @param string                     $back    Return query.
	 */
	private static function render_column_chooser( array $form, array $columns, string $back ): void {
		$inputs = array_values( array_filter( $form['fields'], array( Fields::class, 'is_input' ) ) );
		if ( count( $inputs ) < 2 ) {
			return;
		}
		$chosen = array_column( $columns, 'key' );
		echo '<details class="fennec-columns"><summary class="button">' . esc_html__( 'Columns', 'fennec-forms' ) . '</summary>';
		printf( '<form method="post" action="%s" class="fennec-columns__panel">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="fennec_forms_entry_columns">';
		printf( '<input type="hidden" name="form" value="%d">', (int) $form['id'] );
		printf( '<input type="hidden" name="_fennec_return" value="%s">', esc_attr( $back ) );
		wp_nonce_field( 'fennec_forms_entry_columns_' . (int) $form['id'] );
		echo '<fieldset><legend>' . esc_html__( 'Show these fields in the list', 'fennec-forms' ) . '</legend>';
		foreach ( $inputs as $field ) {
			printf( '<label><input type="checkbox" name="columns[]" value="%s"%s> %s</label>', esc_attr( $field['key'] ), checked( in_array( $field['key'], $chosen, true ), true, false ), esc_html( $field['label'] ) );
		}
		echo '</fieldset><button type="submit" class="button button-primary">' . esc_html__( 'Apply', 'fennec-forms' ) . '</button></form></details>';
	}

	/**
	 * Field columns for the list: the user's choice, or the first three inputs.
	 *
	 * @param array<string, mixed> $form Form.
	 * @return list<array<string, mixed>>
	 */
	public static function columns( array $form ): array {
		$inputs = array_values(
			array_filter(
				$form['fields'],
				static fn( array $field ): bool => Fields::is_input( $field ) && ! in_array( $field['type'], array( 'product', 'total' ), true )
			)
		);
		$prefs  = get_user_meta( get_current_user_id(), Entries_Actions::COLUMNS_META, true );
		$keys   = is_array( $prefs ) && isset( $prefs[ (int) $form['id'] ] ) && is_array( $prefs[ (int) $form['id'] ] ) ? $prefs[ (int) $form['id'] ] : null;
		if ( null === $keys ) {
			return array_slice( $inputs, 0, 3 );
		}
		$all = array_values( array_filter( $form['fields'], array( Fields::class, 'is_input' ) ) );
		return array_values( array_filter( $all, static fn( array $field ): bool => in_array( $field['key'], $keys, true ) ) );
	}

	/**
	 * Single entry.
	 *
	 * @param array<string, mixed> $form  Form.
	 * @param array<string, mixed> $entry Entry.
	 */
	private static function render_entry( array $form, array $entry ): void {
		$form_id  = (int) $form['id'];
		$entry_id = (int) $entry['id'];
		// Only a link from the entries list (nonce for this entry) changes the status. Any
		// other URL, such as the one in a notification email, just shows the entry.
		$nonce = isset( $_GET['_fennec_open'] ) ? sanitize_text_field( wp_unslash( $_GET['_fennec_open'] ) ) : '';
		if ( wp_verify_nonce( $nonce, 'fennec_forms_open_' . $entry_id ) ) {
			if ( 'unread' === $entry['status'] && current_user_can( 'manage_options' ) ) {
				Entries_Repository::mark_read( $entry_id );
				$entry['status'] = 'read';
			}
		}
		$back = self::entry_url( $form_id, $entry_id );

		printf( '<p class="fennec-back"><a href="%s">&larr; %s</a></p>', esc_url( Admin::entries_url( $form_id ) ), esc_html( sprintf( /* translators: %s: form title */ __( 'All entries for %s', 'fennec-forms' ), $form['title'] ) ) );
		printf(
			'<h1 class="wp-heading-inline">%s</h1>',
			esc_html( sprintf( /* translators: 1: entry id, 2: date */ __( 'Entry #%1$d — %2$s', 'fennec-forms' ), $entry_id, self::date( $entry['created_at'] ) ) )
		);
		if ( in_array( $entry['status'], array( 'spam', 'trash' ), true ) ) {
			printf( ' <span class="fennec-pill fennec-pill--%1$s">%2$s</span>', esc_attr( $entry['status'] ), esc_html( 'spam' === $entry['status'] ? __( 'Spam', 'fennec-forms' ) : __( 'In trash', 'fennec-forms' ) ) );
		}
		if ( $entry['is_starred'] ) {
			echo ' <span class="fennec-pill fennec-pill--star"><span class="dashicons dashicons-star-filled" aria-hidden="true"></span>' . esc_html__( 'Starred', 'fennec-forms' ) . '</span>';
		}
		echo '<hr class="wp-header-end">';
		Admin::notice();

		echo '<div class="fennec-entry-layout"><div class="fennec-entry-main">';
		echo '<table class="widefat striped fennec-entry"><tbody>';
		$shown = array();
		foreach ( $form['fields'] as $field ) {
			if ( ! Fields::is_input( $field ) ) {
				continue;
			}
			$shown[ $field['key'] ] = true;
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $field['label'] ), wp_kses( self::value_html( $field, $entry ), Renderer::admin_allowed_html() ) );
		}
		foreach ( $entry['values'] as $key => $value ) {
			if ( ! isset( $shown[ $key ] ) ) {
				printf( '<tr><th scope="row">%s <em>(%s)</em></th><td>%s</td></tr>', esc_html( (string) $key ), esc_html__( 'removed field', 'fennec-forms' ), nl2br( esc_html( Fields::format_value( $value ) ) ) );
			}
		}
		echo '</tbody></table>';

		if ( '' !== $entry['payment']['status'] ) {
			self::render_payment( $entry );
		}

		/**
		 * Output extra panels on the single-entry screen.
		 *
		 * @param array<string, mixed> $entry Entry.
		 * @param array<string, mixed> $form  Form.
		 */
		do_action( 'fennec_forms_entry_panels', $entry, $form );
		echo '</div><div class="fennec-entry-side">';

		// Actions.
		echo '<div class="postbox fennec-entry-actions"><h2 class="hndle">' . esc_html__( 'Actions', 'fennec-forms' ) . '</h2><div class="inside"><ul>';
		if ( 'trash' === $entry['status'] ) {
			printf( '<li><a class="button" href="%s">%s</a></li>', esc_url( self::action_url( $entry_id, 'restore', self::relative( $back ) ) ), esc_html__( 'Restore', 'fennec-forms' ) );
		} elseif ( 'spam' === $entry['status'] ) {
			printf( '<li><a class="button" href="%s">%s</a></li>', esc_url( self::action_url( $entry_id, 'not_spam', self::relative( $back ) ) ), esc_html__( 'Not spam', 'fennec-forms' ) );
		} else {
			printf( '<li><a class="button" href="%s">%s</a></li>', esc_url( add_query_arg( 'action', 'edit', $back ) ), esc_html__( 'Edit entry', 'fennec-forms' ) );
			printf(
				'<li><a class="button" href="%s">%s</a></li>',
				esc_url( self::action_url( $entry_id, $entry['is_starred'] ? 'unstar' : 'star', self::relative( $back ) ) ),
				esc_html( $entry['is_starred'] ? __( 'Remove star', 'fennec-forms' ) : __( 'Star', 'fennec-forms' ) )
			);
			if ( 'unread' === $entry['status'] ) {
				printf( '<li><a class="button" href="%s">%s</a></li>', esc_url( self::action_url( $entry_id, 'read', self::relative( $back ) ) ), esc_html__( 'Mark read', 'fennec-forms' ) );
			} else {
				printf( '<li><a class="button" href="%s">%s</a></li>', esc_url( self::action_url( $entry_id, 'unread', self::relative( Admin::entries_url( $form_id ) ) ) ), esc_html__( 'Mark unread', 'fennec-forms' ) );
			}
			printf(
				'<li><a class="button" href="%s" data-fennec-confirm="%s">%s</a></li>',
				esc_url( self::action_url( $entry_id, 'resend', self::relative( $back ) ) ),
				esc_attr__( 'Send this entry\'s notification emails again?', 'fennec-forms' ),
				esc_html__( 'Resend notifications', 'fennec-forms' )
			);
			printf( '<li class="fennec-entry-actions__quiet"><a href="%s">%s</a> · <a class="submitdelete" href="%s">%s</a></li>', esc_url( self::action_url( $entry_id, 'spam', self::relative( Admin::entries_url( $form_id ) ) ) ), esc_html__( 'Mark as spam', 'fennec-forms' ), esc_url( self::action_url( $entry_id, 'trash', self::relative( Admin::entries_url( $form_id ) ) ) ), esc_html__( 'Move to trash', 'fennec-forms' ) );
		}
		if ( in_array( $entry['status'], array( 'spam', 'trash' ), true ) ) {
			echo '<li>' . wp_kses( self::delete_link( $entry_id ), Renderer::admin_allowed_html() ) . '</li>';
		}
		echo '</ul>';
		echo '<dl class="fennec-entry-meta">';
		printf( '<dt>%s</dt><dd>%s</dd>', esc_html__( 'Submitted', 'fennec-forms' ), esc_html( self::date( $entry['created_at'] ) ) );
		if ( '' !== $entry['updated_at'] ) {
			printf( '<dt>%s</dt><dd>%s</dd>', esc_html__( 'Last edited', 'fennec-forms' ), esc_html( self::date( $entry['updated_at'] ) ) );
		}
		echo '</dl></div></div>';

		self::render_notes( $entry );
		echo '</div></div>';
	}

	/**
	 * Payment panel on the entry screen.
	 *
	 * @param array<string, mixed> $entry Entry.
	 */
	private static function render_payment( array $entry ): void {
		$pay = $entry['payment'];
		echo '<div class="postbox fennec-entry-payment"><h2 class="hndle">' . esc_html__( 'Payment', 'fennec-forms' ) . '</h2><div class="inside"><dl>';
		printf( '<dt>%s</dt><dd>%s</dd>', esc_html__( 'Status', 'fennec-forms' ), wp_kses( self::payment_badge( $entry ), Renderer::admin_allowed_html() ) );
		printf( '<dt>%s</dt><dd>%s</dd>', esc_html__( 'Amount', 'fennec-forms' ), esc_html( Money::format( (int) $pay['amount'], (string) $pay['currency'] ) ) );
		if ( $pay['refunded'] > 0 ) {
			printf( '<dt>%s</dt><dd>%s</dd>', esc_html__( 'Refunded', 'fennec-forms' ), esc_html( Money::format( (int) $pay['refunded'], (string) $pay['currency'] ) ) );
		}
		printf( '<dt>%s</dt><dd>%s</dd>', esc_html__( 'Gateway', 'fennec-forms' ), esc_html( 'stripe' === $pay['gateway'] ? 'Stripe' . ( 'test' === $pay['mode'] ? ' ' . __( '(test mode)', 'fennec-forms' ) : '' ) : $pay['gateway'] ) );
		if ( '' !== $pay['transaction_id'] ) {
			printf(
				'<dt>%s</dt><dd><a href="%s" target="_blank" rel="noopener noreferrer"><code>%s</code></a></dd>',
				esc_html__( 'Transaction', 'fennec-forms' ),
				esc_url( Client::dashboard_url( $pay['transaction_id'], $pay['mode'] ) ),
				esc_html( $pay['transaction_id'] )
			);
		} elseif ( '' !== $pay['session'] ) {
			printf( '<dt>%s</dt><dd><code>%s</code></dd>', esc_html__( 'Checkout session', 'fennec-forms' ), esc_html( $pay['session'] ) );
		}
		echo '</dl>';
		if ( in_array( $pay['status'], array( 'paid', 'partially_refunded' ), true ) ) {
			echo '<p class="description">' . esc_html__( 'Refund in your Stripe dashboard; the entry updates automatically.', 'fennec-forms' ) . '</p>';
		}
		echo '</div></div>';
	}

	/**
	 * @param array<string, mixed> $entry Entry.
	 */
	private static function payment_badge( array $entry ): string {
		$pay = $entry['payment'];
		if ( '' === $pay['status'] ) {
			return '<span class="fennec-muted">—</span>';
		}
		return sprintf(
			'<span class="fennec-pay fennec-pay--%s">%s</span> <span class="fennec-pay__amount">%s</span>',
			esc_attr( $pay['status'] ),
			esc_html( Payments::status_label( $pay['status'] ) ),
			esc_html( Money::format( (int) $pay['amount'], '' !== $pay['currency'] ? $pay['currency'] : 'usd' ) )
		);
	}

	/**
	 * Notes panel.
	 *
	 * @param array<string, mixed> $entry Entry.
	 */
	private static function render_notes( array $entry ): void {
		$notes = Entry_Notes::for_entry( (int) $entry['id'] );
		echo '<div class="postbox fennec-notes" id="fennec-notes"><h2 class="hndle">' . esc_html__( 'Notes', 'fennec-forms' ) . '</h2><div class="inside">';
		if ( array() === $notes ) {
			echo '<p class="fennec-muted">' . esc_html__( 'Internal notes for your team. Visitors never see these.', 'fennec-forms' ) . '</p>';
		} else {
			echo '<ol class="fennec-notes__list">';
			foreach ( $notes as $note ) {
				$user   = $note['user_id'] ? get_userdata( $note['user_id'] ) : null;
				$author = $note['user_id'] ? ( $user ? $user->display_name : __( 'Deleted user', 'fennec-forms' ) ) : __( 'Fennec Forms', 'fennec-forms' );
				printf(
					'<li class="fennec-note%s"><p class="fennec-note__meta"><strong>%s</strong> <time datetime="%s">%s</time>',
					esc_attr( $note['user_id'] ? '' : ' fennec-note--system' ),
					esc_html( $author ),
					esc_attr( mysql2date( 'c', $note['created_at'], false ) ),
					esc_html( self::date( $note['created_at'] ) )
				);
				if ( $note['user_id'] && current_user_can( 'manage_options' ) ) {
					printf(
						' <a class="fennec-note__delete" href="%s" data-fennec-confirm="%s">%s</a>',
						esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=fennec_forms_delete_note&note=' . $note['id'] ), 'fennec_forms_delete_note_' . $note['id'] ) ),
						esc_attr__( 'Delete this note?', 'fennec-forms' ),
						esc_html__( 'Delete', 'fennec-forms' )
					);
				}
				printf( '</p><div class="fennec-note__body">%s</div></li>', wp_kses_post( wpautop( esc_html( $note['note'] ) ) ) );
			}
			echo '</ol>';
		}
		printf( '<form method="post" action="%s" class="fennec-notes__form">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="fennec_forms_entry_note">';
		printf( '<input type="hidden" name="entry" value="%d">', (int) $entry['id'] );
		wp_nonce_field( 'fennec_forms_entry_note_' . (int) $entry['id'] );
		printf( '<label for="fennec-note" class="screen-reader-text">%s</label><textarea id="fennec-note" name="note" rows="3" required placeholder="%s"></textarea>', esc_html__( 'Add a note', 'fennec-forms' ), esc_attr__( 'Add a note…', 'fennec-forms' ) );
		echo '<button type="submit" class="button">' . esc_html__( 'Add note', 'fennec-forms' ) . '</button></form>';
		echo '</div></div>';
	}

	/**
	 * Edit an entry.
	 *
	 * @param array<string, mixed> $form  Form.
	 * @param array<string, mixed> $entry Entry.
	 */
	private static function render_edit( array $form, array $entry ): void {
		$form_id  = (int) $form['id'];
		$entry_id = (int) $entry['id'];
		$key      = 'fennec_forms_edit_' . get_current_user_id() . '_' . $entry_id;
		$state    = get_transient( $key );
		if ( is_array( $state ) ) {
			delete_transient( $key );
		}
		// Stored values were validated per field before saving; sanitize again on the way out.
		$errors    = is_array( $state ) && isset( $state['errors'] ) ? array_map( 'sanitize_text_field', (array) $state['errors'] ) : array();
		$submitted = is_array( $state ) && isset( $state['values'] ) ? map_deep( (array) $state['values'], 'sanitize_textarea_field' ) : null;

		printf( '<p class="fennec-back"><a href="%s">&larr; %s</a></p>', esc_url( self::entry_url( $form_id, $entry_id ) ), esc_html__( 'Back to the entry', 'fennec-forms' ) );
		printf( '<h1>%s</h1>', esc_html( sprintf( /* translators: %d: entry id */ __( 'Edit entry #%d', 'fennec-forms' ), $entry_id ) ) );
		if ( array() !== $errors ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Some answers need fixing. Nothing was saved.', 'fennec-forms' ) . '</p></div>';
		}

		printf( '<form method="post" action="%s" class="fennec-entry-edit">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="fennec_forms_update_entry">';
		printf( '<input type="hidden" name="entry" value="%d">', (int) $entry_id );
		wp_nonce_field( 'fennec_forms_update_entry_' . $entry_id );
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $form['fields'] as $field ) {
			$type = Fields::type( $field );
			if ( ! $type->is_input() ) {
				continue;
			}
			$id    = 'fennec-edit-' . $field['key'];
			$error = (string) ( $errors[ $field['key'] ] ?? '' );
			if ( ! Entries_Actions::is_editable( $field ) ) {
				printf(
					'<tr><th scope="row">%s</th><td>%s<p class="description">%s</p></td></tr>',
					esc_html( $field['label'] ),
					wp_kses( self::value_html( $field, $entry ), Renderer::admin_allowed_html() ),
					esc_html__( 'Kept as submitted (uploads, payments, and computed fields can\'t be edited).', 'fennec-forms' )
				);
				continue;
			}
			$value = null !== $submitted && array_key_exists( $field['key'], $submitted ) ? $submitted[ $field['key'] ] : ( $entry['values'][ $field['key'] ] ?? null );
			$value = self::edit_value( $field, $value );
			$ctx   = array(
				'id'            => $id,
				'name'          => 'fennec_f[' . $field['key'] . ']',
				'attrs'         => '' !== $error ? sprintf( ' aria-invalid="true" aria-describedby="%s"', esc_attr( $id . '-error' ) ) : '',
				'required_attr' => '',
			);
			printf(
				'<tr class="%s"><th scope="row"><label for="%s">%s</label> <span class="fennec-form__required" aria-hidden="true">%s</span></th><td class="fennec-form fennec-form--admin">%s%s</td></tr>',
				esc_attr( '' !== $error ? 'has-error' : '' ),
				esc_attr( $id ),
				esc_html( $field['label'] ),
				esc_html( ! empty( $field['required'] ) ? '*' : '' ),
				wp_kses( $type->render( $field, $value, $ctx ), Renderer::allowed_html() ),
				wp_kses(
					'' !== $error ? sprintf( '<p class="fennec-form__error" id="%s">%s</p>', esc_attr( $id . '-error' ), esc_html( $error ) ) : '',
					array(
						'p' => array(
							'class' => array(),
							'id'    => array(),
						),
					)
				)
			);
		}
		echo '</tbody></table>';
		printf( '<p class="submit"><button type="submit" class="button button-primary">%s</button> <a class="button" href="%s">%s</a></p>', esc_html__( 'Save changes', 'fennec-forms' ), esc_url( self::entry_url( $form_id, $entry_id ) ), esc_html__( 'Cancel', 'fennec-forms' ) );
		echo '</form>';
	}

	/**
	 * A stored value as admin HTML (escaped by the type), or a dash when empty.
	 *
	 * @param array<string, mixed> $field Definition.
	 * @param array<string, mixed> $entry Entry.
	 */
	private static function value_html( array $field, array $entry ): string {
		$value = $entry['values'][ $field['key'] ] ?? '';
		if ( '' === trim( Fields::format( $field, $value ) ) ) {
			return '<span class="fennec-empty" aria-label="' . esc_attr__( 'No answer', 'fennec-forms' ) . '">&mdash;</span>';
		}
		return Fields::type( $field )->admin_html( $value, $field, $entry );
	}

	/**
	 * Stored value in the shape the field's control expects.
	 *
	 * @param array<string, mixed> $field Definition.
	 * @param mixed                $value Stored value.
	 * @return mixed
	 */
	private static function edit_value( array $field, $value ) {
		if ( 'consent' === $field['type'] ) {
			return '' !== (string) $value ? 'yes' : '';
		}
		if ( null === $value && Fields::has_options( (string) $field['type'] ) ) {
			return array(); // Never apply the "selected by default" option to a stored entry.
		}
		return $value;
	}

	/**
	 * Nonce'd link for one entry action.
	 *
	 * @param int    $entry_id Entry ID.
	 * @param string $action   Action.
	 * @param string $back     Relative admin URL to return to.
	 */
	private static function action_url( int $entry_id, string $action, string $back ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'         => 'fennec_forms_entry_action',
					'entry'          => $entry_id,
					'do'             => $action,
					'_fennec_return' => rawurlencode( $back ),
				),
				admin_url( 'admin-post.php' )
			),
			'fennec_forms_entry_' . $entry_id
		);
	}

	/**
	 * The current list URL, relative to wp-admin/ (to come back to after an action).
	 */
	private static function current_query(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
		$form  = isset( $_GET['form'] ) && is_string( $_GET['form'] ) ? absint( wp_unslash( $_GET['form'] ) ) : 0;
		$query = self::list_query();
		$keep  = array_filter(
			array(
				'page'    => 'fennec-forms-entries',
				'form'    => $form ? (string) $form : '',
				'view'    => $query['view'],
				's'       => $query['s'],
				'from'    => $query['from'],
				'to'      => $query['to'],
				'payment' => $query['payment'],
				'paged'   => $query['paged'] ? (string) $query['paged'] : '',
			),
			static fn( string $value ): bool => '' !== $value
		);
		return 'admin.php?' . http_build_query( $keep, '', '&' );
	}

	/**
	 * @param string $url Absolute admin URL.
	 */
	private static function relative( string $url ): string {
		return (string) preg_replace( '#^.*/wp-admin/#', '', $url );
	}

	/**
	 * @param string $gmt UTC MySQL datetime.
	 */
	private static function date( string $gmt ): string {
		return get_date_from_gmt( $gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}
}
