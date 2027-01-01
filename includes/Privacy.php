<?php
/**
 * WordPress privacy tools: suggested policy text, personal data export and erasure.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the plugin with Tools → Export / Erase Personal Data and adds a
 * suggested section to the privacy policy guide. Entries are matched by an
 * email address stored in any of their field values.
 */
final class Privacy {

	private const PER_PAGE = 50;

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'policy_content' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_eraser' ) );
	}

	/**
	 * Suggested privacy policy text.
	 */
	public static function policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'When you submit a form on this site, we store the information you enter in the form. With each submission we also store a one-way hash of your IP address (used to limit repeated submissions; the address itself is not stored), your browser\'s user agent string, and the time of submission. A form may also record the page it was submitted from and, if the site owner added it to the form, the address of the page you came from (the referrer).', 'fennec-forms' ) . '</p>'
			. '<p>' . esc_html__( 'If the site owner has connected the form to another service, your submission is sent to that service.', 'fennec-forms' ) . '</p>'
			. '<p>' . esc_html__( 'If a form uses a CAPTCHA, your browser loads the chosen provider\'s script and the provider receives your IP address and the CAPTCHA response. If a form takes a payment, your order, the amount and the email address you entered are sent to Stripe, and you pay on Stripe\'s page. Site administrators can export or erase the form entries in which your email address was entered as an answer.', 'fennec-forms' ) . '</p>'
			. '<p>' . esc_html__( 'When an administrator changes forms, entries or settings, we record who did what and when, for one year.', 'fennec-forms' ) . '</p>';
		wp_add_privacy_policy_content( 'Fennec Forms', wp_kses_post( $text ) );
	}

	/**
	 * @param array<string, mixed> $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters['fennec-forms'] = array(
			'exporter_friendly_name' => __( 'Fennec Forms entries', 'fennec-forms' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * @param array<string, mixed> $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers['fennec-forms'] = array(
			'eraser_friendly_name' => __( 'Fennec Forms entries', 'fennec-forms' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export the entries that contain an email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (1-based).
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$ids  = Entries_Repository::ids_containing_email( $email, $page, self::PER_PAGE );
		$data = array();
		foreach ( $ids as $id ) {
			$entry = Entries_Repository::find( $id );
			$form  = $entry ? Forms_Repository::find( (int) $entry['form_id'] ) : null;
			if ( ! $entry || ! self::matches( $entry['values'], $email ) ) {
				continue;
			}
			$items = array(
				array(
					'name'  => __( 'Form', 'fennec-forms' ),
					'value' => $form ? (string) $form['title'] : (string) $entry['form_id'],
				),
				array(
					'name'  => __( 'Submitted (UTC)', 'fennec-forms' ),
					'value' => (string) $entry['created_at'],
				),
			);
			foreach ( $form ? (array) $form['fields'] : array() as $field ) {
				if ( ! Fields::is_input( $field ) || ! array_key_exists( $field['key'], $entry['values'] ) ) {
					continue;
				}
				$items[] = array(
					'name'  => (string) $field['label'],
					'value' => Fields::format( $field, $entry['values'][ $field['key'] ] ),
				);
			}
			if ( '' !== $entry['payment']['status'] ) {
				$items = array_merge( $items, self::payment_items( $entry['payment'] ) );
			}
			$data[] = array(
				'group_id'    => 'fennec-forms-entries',
				'group_label' => __( 'Form entries', 'fennec-forms' ),
				'item_id'     => 'fennec-forms-entry-' . $id,
				'data'        => $items,
			);
		}
		return array(
			'data' => $data,
			'done' => count( $ids ) < self::PER_PAGE,
		);
	}

	/**
	 * What is stored about an entry's payment.
	 *
	 * @param array<string, mixed> $payment Payment.
	 * @return list<array{name: string, value: string}>
	 */
	private static function payment_items( array $payment ): array {
		$items = array(
			array(
				'name'  => __( 'Payment status', 'fennec-forms' ),
				'value' => Payments\Controller::status_label( (string) $payment['status'] ),
			),
			array(
				'name'  => __( 'Payment amount', 'fennec-forms' ),
				'value' => Payments\Money::format( (int) $payment['amount'], (string) $payment['currency'] ),
			),
		);
		if ( (int) $payment['refunded'] > 0 ) {
			$items[] = array(
				'name'  => __( 'Refunded', 'fennec-forms' ),
				'value' => Payments\Money::format( (int) $payment['refunded'], (string) $payment['currency'] ),
			);
		}
		if ( '' !== (string) $payment['transaction_id'] ) {
			$items[] = array(
				'name'  => __( 'Transaction ID', 'fennec-forms' ),
				'value' => (string) $payment['transaction_id'],
			);
		}
		return $items;
	}

	/**
	 * Delete the entries that contain an email address (and their uploaded files).
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (1-based). Deleted rows shift later pages, so each call starts again at the first page.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array {
		unset( $page );
		$removed  = false;
		$messages = array();
		$read     = 0;
		do {
			// A full page of near-matches (kept) moves on to the next page.
			$ids = Entries_Repository::ids_containing_email( $email, ++$read, self::PER_PAGE );
			foreach ( $ids as $id ) {
				$entry = Entries_Repository::find( $id );
				if ( $entry && self::matches( $entry['values'], $email ) ) {
					$form = Forms_Repository::find( (int) $entry['form_id'] );
					Entries_Repository::delete( $id );
					$removed = true;
					if ( Uploads::files_left( $entry ) > 0 ) {
						/* translators: %d: entry number */
						$messages[] = sprintf( __( 'Entry %d was deleted, but at least one of its uploaded files could not be deleted from the server. Delete it by hand in the uploads folder.', 'fennec-forms' ), $id );
					}
					if ( self::links_other_files( $entry, $form ) ) {
						/* translators: %d: entry number */
						$messages[] = sprintf( __( 'Entry %d was imported and linked to files kept by another form plugin. Those files were not deleted: remove them in that plugin.', 'fennec-forms' ), $id );
					}
				}
			}
			$full = count( $ids ) === self::PER_PAGE;
		} while ( $full && ! $removed );
		return array(
			'items_removed'  => $removed,
			'items_retained' => array() !== $messages,
			'messages'       => $messages,
			// Done once the last page has been read.
			'done'           => ! $full,
		);
	}

	/**
	 * Whether a File field of an imported entry holds links instead of files of this plugin.
	 *
	 * @param array<string, mixed>      $entry Entry.
	 * @param array<string, mixed>|null $form  Its form.
	 */
	private static function links_other_files( array $entry, ?array $form ): bool {
		foreach ( $form ? (array) $form['fields'] : array() as $field ) {
			if ( 'file' !== $field['type'] ) {
				continue;
			}
			foreach ( (array) ( $entry['values'][ $field['key'] ] ?? array() ) as $item ) {
				if ( is_string( $item ) && '' !== $item ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether any stored value is exactly the email address (case-insensitive).
	 *
	 * @param array<mixed> $values Entry values.
	 * @param string       $email  Email address.
	 */
	private static function matches( array $values, string $email ): bool {
		$email = strtolower( trim( $email ) );
		$found = false;
		array_walk_recursive(
			$values,
			static function ( $value ) use ( $email, &$found ): void {
				if ( is_scalar( $value ) && strtolower( trim( (string) $value ) ) === $email ) {
					$found = true;
				}
			}
		);
		return $found;
	}
}
