<?php
/**
 * Handlers for admin-post.php (all nonce + capability checked).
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
 * Mutations from wp-admin.
 */
final class Admin_Actions {

	/**
	 * Hook registrations.
	 */
	public static function register(): void {
		add_action( 'admin_post_fennec_forms_save', array( self::class, 'save' ) );
		add_action( 'admin_post_fennec_forms_delete_form', array( self::class, 'delete_form' ) );
		add_action( 'admin_post_fennec_forms_delete_entry', array( self::class, 'delete_entry' ) );
		add_action( 'admin_post_fennec_forms_export', array( self::class, 'export' ) );
		add_action( 'admin_post_fennec_forms_save_settings', array( self::class, 'save_settings' ) );
	}

	/**
	 * Create/update a form.
	 */
	public static function save(): void {
		// Nonce first (its action carries the form ID), then capability, then input.
		check_admin_referer( 'fennec_forms_save_' . ( isset( $_POST['form'] ) ? absint( $_POST['form'] ) : 0 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}

		$id     = isset( $_POST['form'] ) ? absint( $_POST['form'] ) : 0;
		$title  = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$stored = $id ? Forms_Repository::find( $id ) : null;
		// Sanitized at read: every value with sanitize_textarea_field(), and the two
		// rich-text settings (read separately) with wp_kses_post(). Fields::clean_input()
		// then picks the right one per key and sanitize_definitions() validates each field.
		$input  = isset( $_POST['fields'] ) && is_array( $_POST['fields'] )
			? Fields::clean_input( map_deep( wp_unslash( $_POST['fields'] ), 'sanitize_textarea_field' ), map_deep( wp_unslash( $_POST['fields'] ), 'wp_kses_post' ) )
			: array();
		$fields = Fields::sanitize_definitions( $input, $stored['fields'] ?? array() );
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'draft';
		$status = in_array( $status, array( 'draft', 'publish' ), true ) ? $status : 'draft';
		// A product without a price would be given away: keep a new form a draft until it has one.
		$unpriced = 'publish' === $status && 'publish' !== ( $stored['status'] ?? '' ) && array() !== Field\Product::without_price( $fields );
		if ( $unpriced ) {
			$status = 'draft';
		}
		// Every setting is sanitized again per key in clean_settings().
		$raw = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? map_deep( wp_unslash( $_POST['settings'] ), 'sanitize_textarea_field' ) : array();
		// Web addresses are read on their own: the text sanitizers drop percent-encoded characters ("%20"), which breaks a link.
		if ( isset( $_POST['settings']['redirect_url'] ) && is_string( $_POST['settings']['redirect_url'] ) ) {
			$raw['redirect_url'] = wp_strip_all_tags( wp_unslash( $_POST['settings']['redirect_url'] ) );
		}
		if ( isset( $_POST['settings']['webhook_urls'] ) && is_string( $_POST['settings']['webhook_urls'] ) ) {
			$raw['webhook_urls'] = wp_strip_all_tags( wp_unslash( $_POST['settings']['webhook_urls'] ) );
		}

		$settings = self::clean_settings( $raw );
		$previous = $id ? Forms_Repository::find( $id ) : null;

		/**
		 * Add extension settings from the builder POST.
		 *
		 * @param array<string, mixed>      $settings Sanitized core settings.
		 * @param array<string, mixed>      $raw      Settings input (unslashed, sanitize_textarea_field per value).
		 * @param array<string, mixed>|null $previous Stored form, null when new.
		 */
		$settings = (array) apply_filters( 'fennec_forms_sanitize_settings', $settings, $raw, $previous );

		// Keep data from extensions that are not active right now.
		if ( $previous ) {
			$fields   = Fields::carry_extension_data( $fields, $previous['fields'] );
			$settings = $settings + $previous['settings'];
		}

		$defaults = Forms_Repository::default_settings();
		if ( '' === $settings['redirect_url'] ) {
			$settings['confirmation'] = 'message';
		}
		foreach ( array( 'submit_label', 'success_message', 'notify_subject', 'notify_message', 'confirm_subject', 'confirm_message' ) as $key ) {
			if ( '' === $settings[ $key ] ) {
				$settings[ $key ] = $defaults[ $key ];
			}
		}

		$saved = Forms_Repository::save( '' !== $title ? $title : __( 'Untitled form', 'fennec-forms' ), $fields, $settings, $status, $id );
		if ( ! $saved ) {
			wp_die( esc_html__( 'The form could not be saved.', 'fennec-forms' ) );
		}
		if ( Uploads::has_file_field( $fields ) ) {
			Uploads::check_if_due();
		}

		$args = array( 'message' => $id ? 'saved' : 'created' );
		if ( $unpriced ) {
			$args['message'] = 'needs_price';
		}
		if ( ! $id ) {
			$args['fennec_new'] = 1; // Read by Admin_Builder::json_save_response().
		}
		wp_safe_redirect( add_query_arg( $args, Admin::builder_url( $saved ) ) );
		exit;
	}

	/**
	 * Save global settings (Fennec Forms → Settings).
	 */
	public static function save_settings(): void {
		check_admin_referer( 'fennec_forms_save_settings' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}

		$raw      = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? map_deep( wp_unslash( $_POST['settings'] ), 'sanitize_text_field' ) : array();
		$current  = get_option( Captcha::OPTION, array() );
		$provider = sanitize_key( (string) ( $raw['captcha_provider'] ?? '' ) );
		$secret   = trim( sanitize_text_field( (string) ( $raw['captcha_secret_key'] ?? '' ) ) );
		$settings = array_merge(
			is_array( $current ) ? $current : array(),
			array(
				'captcha_provider'   => isset( Captcha::providers()[ $provider ] ) ? $provider : '',
				'captcha_site_key'   => trim( sanitize_text_field( (string) ( $raw['captcha_site_key'] ?? '' ) ) ),
				// A blank secret field keeps the saved secret (it is never echoed back).
				'captcha_secret_key' => '' !== $secret ? $secret : (string) ( $current['captcha_secret_key'] ?? '' ),
				'captcha_min_score'  => isset( $raw['captcha_min_score'] ) && is_numeric( $raw['captcha_min_score'] ) ? min( 1.0, max( 0.0, (float) $raw['captcha_min_score'] ) ) : 0.5,
				'rate_limit'         => isset( $raw['rate_limit'] ) ? min( 1000, max( 1, absint( $raw['rate_limit'] ) ) ) : (int) ( $current['rate_limit'] ?? Submission_Handler::RATE_LIMIT ),
			)
		);
		if ( '' === $settings['captcha_provider'] ) {
			$settings['captcha_secret_key'] = '';
		}
		update_option( Captcha::OPTION, $settings, false );
		$delete_data = rest_sanitize_boolean( $raw['delete_data'] ?? false );
		update_option( Plugin::DELETE_DATA_OPTION, $delete_data, false );
		Audit_Log::record(
			FENNEC_FORMS_SLUG,
			'save-settings',
			array(
				'captcha_provider'    => $settings['captcha_provider'],
				'delete_on_uninstall' => $delete_data,
			),
			'executed'
		);
		/**
		 * Save extension settings sections (rendered via `fennec_forms_settings_sections`).
		 *
		 * Every listener must verify the request itself before reading $_POST:
		 * check the 'fennec_forms_save_settings' nonce (or its own nonce field) and
		 * current_user_can( 'manage_options' ), then sanitize each key it reads.
		 */
		do_action( 'fennec_forms_settings_saved' );
		wp_safe_redirect( admin_url( 'admin.php?page=fennec-forms-settings&message=settings_saved' ) );
		exit;
	}

	/**
	 * The core form settings, each sanitized for what it holds. Used for the
	 * builder and for imported forms.
	 *
	 * @param array<string, mixed> $raw Settings keyed by name (unslashed).
	 * @return array<string, mixed>
	 */
	public static function clean_settings( array $raw ): array {
		$raw = array_filter( $raw, 'is_scalar' );
		return array(
			'submit_label'    => sanitize_text_field( (string) ( $raw['submit_label'] ?? '' ) ),
			'success_message' => sanitize_textarea_field( (string) ( $raw['success_message'] ?? '' ) ),
			'confirmation'    => 'redirect' === ( $raw['confirmation'] ?? '' ) ? 'redirect' : 'message',
			'captcha'         => ! array_key_exists( 'captcha', $raw ) || ! empty( $raw['captcha'] ),
			'redirect_url'    => self::sanitize_redirect( (string) ( $raw['redirect_url'] ?? '' ) ),
			'notify_enabled'  => ! empty( $raw['notify_enabled'] ),
			'notify_to'       => implode( ', ', Notifications::parse_recipients( (string) ( $raw['notify_to'] ?? '' ) ) ),
			'notify_subject'  => sanitize_text_field( (string) ( $raw['notify_subject'] ?? '' ) ),
			'notify_message'  => sanitize_textarea_field( (string) ( $raw['notify_message'] ?? '' ) ),
			'confirm_enabled' => ! empty( $raw['confirm_enabled'] ),
			'confirm_field'   => sanitize_key( (string) ( $raw['confirm_field'] ?? '' ) ),
			'confirm_subject' => sanitize_text_field( (string) ( $raw['confirm_subject'] ?? '' ) ),
			'confirm_message' => sanitize_textarea_field( (string) ( $raw['confirm_message'] ?? '' ) ),
		);
	}

	/**
	 * Redirect targets: absolute http(s) URLs or site-relative paths. Merge tags
	 * ({field:key} …) are kept after the host; they are filled and encoded at
	 * redirect time.
	 *
	 * @param string $url Raw URL.
	 */
	public static function sanitize_redirect( string $url ): string {
		$url = trim( wp_strip_all_tags( $url ) );
		return Submission_Handler::is_redirect( $url ) ? $url : '';
	}

	/**
	 * Delete a form and its entries.
	 */
	public static function delete_form(): void {
		check_admin_referer( 'fennec_forms_delete_form_' . ( isset( $_GET['form'] ) ? absint( $_GET['form'] ) : 0 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
		$id = isset( $_GET['form'] ) ? absint( $_GET['form'] ) : 0;

		$form = Forms_Repository::find( $id );
		if ( $form ) {
			$entries = Entries_Repository::count( $id );
			Forms_Repository::delete( $id );
			Audit_Log::record(
				FENNEC_FORMS_SLUG,
				'delete-form',
				array(
					'form_id' => $id,
					'title'   => $form['title'],
					'entries' => $entries,
				),
				'executed'
			);
		}

		wp_safe_redirect( admin_url( 'admin.php?page=fennec-forms&message=deleted' ) );
		exit;
	}

	/**
	 * Delete one entry.
	 */
	public static function delete_entry(): void {
		check_admin_referer( 'fennec_forms_delete_entry_' . ( isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
		$id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;

		$entry = Entries_Repository::find( $id );
		if ( $entry ) {
			Entries_Repository::delete( $id );
			Audit_Log::record(
				FENNEC_FORMS_SLUG,
				'delete-entry',
				array(
					'entry_id' => $id,
					'form_id'  => $entry['form_id'],
				),
				'executed'
			);
		}

		wp_safe_redirect( add_query_arg( 'message', 'entry_deleted', Admin::entries_url( $entry ? (int) $entry['form_id'] : 0 ) ) );
		exit;
	}

	/**
	 * Stream a CSV of all entries for a form.
	 */
	public static function export(): void {
		check_admin_referer( 'fennec_forms_export_' . ( isset( $_GET['form'] ) ? absint( $_GET['form'] ) : 0 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
		$form_id = isset( $_GET['form'] ) ? absint( $_GET['form'] ) : 0;

		$form = Forms_Repository::find( $form_id );
		if ( ! $form ) {
			wp_die( esc_html__( 'Form not found.', 'fennec-forms' ) );
		}

		// Exports what the Entries screen shows: its filters (view, search, dates, payment) apply.
		Entries_Actions::stream_csv( $form, Entries_Admin::filters_from_request( $form_id ) );
		exit;
	}

	/**
	 * Die unless the request has a valid nonce and the user has the capability
	 * (shared with extensions). The nonce is checked first. Callers must not
	 * read request input before calling this.
	 *
	 * @param string $nonce_action Nonce action.
	 * @param string $capability   Capability; defaults to Plugin::capability().
	 */
	public static function guard( string $nonce_action, string $capability = '' ): void {
		check_admin_referer( $nonce_action );
		self::require_capability( $capability );
	}

	/**
	 * Die unless the current user has the capability.
	 *
	 * @param string $capability Capability; defaults to Plugin::capability().
	 */
	public static function require_capability( string $capability = '' ): void {
		if ( ! current_user_can( '' !== $capability ? $capability : Plugin::capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
	}
}
