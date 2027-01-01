<?php
/**
 * Payment flow: totals, Checkout redirect, confirmation, refunds.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Payments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Forms\Entries_Repository;
use Fennec\Forms\Entry_Notes;
use Fennec\Forms\Forms_Repository;
use Fennec\Forms\Merge_Tags;
use Fennec\Forms\Notifications;
use Fennec\Forms\Submission_Handler;
use Fennec\Toolkit\Events;

/**
 * Wires payments onto the free plugin's submission hooks:
 *
 *  1. fennec_forms_submission_values: product amounts and the total are computed server-side.
 *  2. The entry is stored; notifications wait for payment (per form setting).
 *  3. fennec_forms_submission_response: the entry becomes "pending" and the
 *     visitor goes to Stripe Checkout.
 *  4. A verified webhook marks it paid, sends the held notifications, and emits
 *     fennec-forms/payment-completed. The same happens when this site looks the
 *     session up itself: when the visitor comes back, and one hour and a day later.
 */
final class Controller {

	/**
	 * Cron hook that looks up an unfinished checkout at Stripe (argument: entry ID).
	 */
	public const CHECK_HOOK = 'fennec_forms_check_payment';

	/**
	 * Notice shown above a form for this request (cancelled checkout).
	 *
	 * @var array<int, string>
	 */
	private static array $notices = array();

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		Settings::register();
		Stripe_Gateway::register();
		add_action( 'init', array( self::class, 'define_events' ) );
		add_filter( 'fennec_forms_submission_values', array( self::class, 'compute_total' ), 20, 2 );
		add_filter( 'fennec_forms_submission_error', array( self::class, 'refuse_submission' ), 10, 3 );
		add_action( self::CHECK_HOOK, array( self::class, 'check_payment' ) );
		add_filter( 'fennec_forms_send_notifications', array( self::class, 'hold_notifications' ), 10, 4 );
		add_filter( 'fennec_forms_submission_response', array( self::class, 'start_payment' ), 10, 4 );
		add_action( 'template_redirect', array( self::class, 'handle_return' ), 5 );
		add_filter( 'fennec_forms_form_notice', array( self::class, 'form_notice' ), 10, 2 );
		add_filter( 'fennec_forms_success_message', array( self::class, 'success_message' ), 10, 3 );
		add_action( 'fennec_forms_enqueue_form_assets', array( self::class, 'assets' ) );
		add_filter( 'fennec_forms_sanitize_settings', array( self::class, 'sanitize_settings' ), 10, 2 );
		add_action( 'fennec_forms_builder_settings', array( self::class, 'builder_settings' ) );
		add_filter( 'fennec_forms_merge_tags', array( self::class, 'merge_tags' ), 10, 4 );
		add_filter( 'fennec_forms_merge_tags_available', array( self::class, 'merge_tags_help' ), 10, 2 );
	}

	/**
	 * Declare payment events on the suite bus.
	 */
	public static function define_events(): void {
		$payment = array(
			'type'       => 'object',
			'properties' => array(
				'form'    => array( 'type' => 'object' ),
				'entry'   => array( 'type' => 'object' ),
				'payment' => array(
					'type'        => 'object',
					'description' => 'status, amount (minor units, e.g. cents), amount_formatted, currency, refunded, gateway, mode (test|live), transaction_id.',
				),
			),
		);
		Events::define(
			'fennec-forms/payment-completed',
			array(
				'label'       => __( 'Form payment completed', 'fennec-forms' ),
				'description' => __( 'Stripe confirmed the payment for a form entry. Includes the entry values.', 'fennec-forms' ),
				'data_schema' => $payment,
			)
		);
		Events::define(
			'fennec-forms/payment-failed',
			array(
				'label'       => __( 'Form payment failed or abandoned', 'fennec-forms' ),
				'description' => __( 'A payment for a form entry failed, was cancelled, or its checkout expired. data.reason says which.', 'fennec-forms' ),
				'data_schema' => $payment,
			)
		);
		Events::define(
			'fennec-forms/payment-refunded',
			array(
				'label'       => __( 'Form payment refunded', 'fennec-forms' ),
				'description' => __( 'All or part of a form payment was refunded in Stripe.', 'fennec-forms' ),
				'data_schema' => $payment,
			)
		);
	}

	/**
	 * Store the total field's value: the sum of products, or the amount an add-on
	 * supplies for a total set to charge something else ('' when none did, which
	 * refuse_submission() then stops).
	 *
	 * @param array<string, mixed>       $values Values.
	 * @param list<array<string, mixed>> $fields Definitions.
	 * @return array<string, mixed>
	 */
	public static function compute_total( array $values, array $fields ): array {
		$currency = Settings::currency();
		$sum      = 0;
		foreach ( $fields as $field ) {
			$value = $values[ $field['key'] ] ?? null;
			if ( 'product' === $field['type'] && is_array( $value ) && isset( $value['amount'] ) ) {
				$sum += Money::to_minor( (string) $value['amount'], $currency );
			}
		}
		foreach ( $fields as $field ) {
			if ( 'total' !== $field['type'] || ! array_key_exists( $field['key'], $values ) ) {
				continue;
			}
			$minor = $sum;
			if ( '' !== (string) ( $field['config']['calculation'] ?? '' ) ) {
				/**
				 * The amount to charge for a total that does not add up products.
				 *
				 * @param string|null                $amount Decimal amount, null when unknown.
				 * @param array<string, mixed>       $field  The total field.
				 * @param array<string, mixed>       $values Submitted values (hidden fields absent).
				 * @param list<array<string, mixed>> $fields Definitions.
				 */
				$amount = apply_filters( 'fennec_forms_total_amount', null, $field, $values, $fields );
				if ( ! is_numeric( $amount ) ) {
					$values[ $field['key'] ] = '';
					continue;
				}
				$minor = Money::to_minor( (string) $amount, $currency );
			}
			$values[ $field['key'] ] = Money::from_minor( max( 0, $minor ), $currency );
		}
		return $values;
	}

	/**
	 * Refuse a submission that could not be paid for, before anything is stored.
	 *
	 * @param string|null          $error  Earlier error.
	 * @param array<string, mixed> $form   Form.
	 * @param array<string, mixed> $values Values.
	 */
	public static function refuse_submission( ?string $error, array $form, array $values ): ?string {
		if ( null !== $error ) {
			return $error;
		}
		foreach ( $form['fields'] as $field ) {
			if ( 'total' === $field['type'] && '' === ( $values[ $field['key'] ] ?? null ) ) {
				return __( 'The amount to pay could not be worked out, so nothing was sent or charged. Please contact the site owner.', 'fennec-forms' );
			}
		}
		if ( ! Settings::is_configured() && Order::from_submission( $form, $values, Settings::currency() )['total'] > 0 ) {
			return __( 'Payments are not set up on this site yet, so this form cannot take your payment. Please contact the site owner.', 'fennec-forms' );
		}
		return null;
	}

	/**
	 * Hold notification emails until payment is confirmed (default for paid submissions).
	 *
	 * @param bool                 $send     Current decision.
	 * @param array<string, mixed> $form     Form.
	 * @param array<string, mixed> $values   Values.
	 * @param int                  $entry_id Entry ID.
	 */
	public static function hold_notifications( bool $send, array $form, array $values, int $entry_id ): bool {
		unset( $entry_id );
		if ( ! $send || ! self::waits_for_payment( $form ) ) {
			return $send;
		}
		return Order::from_submission( $form, $values, Settings::currency() )['total'] <= 0;
	}

	/**
	 * @param array<string, mixed> $form Form.
	 */
	private static function waits_for_payment( array $form ): bool {
		return 'submit' !== ( $form['settings']['payment_notify'] ?? 'paid' );
	}

	/**
	 * After the entry is stored: send the visitor to Stripe Checkout when there is something to pay.
	 *
	 * @param mixed                $response Earlier response (null = none).
	 * @param array<string, mixed> $form     Form.
	 * @param array<string, mixed> $values   Values.
	 * @param int                  $entry_id Entry ID.
	 * @return mixed Redirect URL, \WP_Error, or the earlier response.
	 */
	public static function start_payment( $response, array $form, array $values, int $entry_id ) {
		if ( null !== $response ) {
			return $response;
		}
		$currency = Settings::currency();
		$order    = Order::from_submission( $form, $values, $currency );
		if ( $order['total'] <= 0 ) {
			return null;
		}

		$mode = Settings::mode();
		Entries_Repository::update_payment(
			$entry_id,
			array(
				'payment_status'   => 'pending',
				'payment_amount'   => $order['total'],
				'payment_currency' => $currency,
				'payment_gateway'  => Stripe_Gateway::ID,
				'payment_mode'     => $mode,
			)
		);

		if ( ! Settings::is_configured( $mode ) ) {
			Entries_Repository::update_payment( $entry_id, array( 'payment_status' => 'failed' ) );
			Entry_Notes::add( $entry_id, __( 'Payment could not start: Stripe keys are not set in Fennec Forms → Settings → Payments.', 'fennec-forms' ), 0 );
			return new \WP_Error( 'fennec_forms_payments_not_configured', __( 'Payments are not set up on this site yet, so this form cannot take your payment. Please contact the site owner.', 'fennec-forms' ) );
		}

		$form_id = (int) $form['id'];
		$page    = self::page_url();
		$token   = Merge_Tags::entry_token( $form_id, $entry_id, time() );
		$anchor  = '#fennec-form-' . $form_id;
		$context = array(
			'form_id'     => $form_id,
			'entry_id'    => $entry_id,
			'site'        => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'description' => '' !== (string) ( $form['settings']['payment_description'] ?? '' ) ? (string) $form['settings']['payment_description'] : (string) $form['title'],
			'email'       => self::first_email( $form, $values ),
			// Stripe fills {CHECKOUT_SESSION_ID}; it must stay unencoded.
			// Always this site first: handle_return() confirms the payment, then sends the visitor on.
			'success_url' => add_query_arg(
				array(
					'fennec_submitted' => $form_id,
					'fennec_entry'     => $token,
					'_fennec_nonce'    => wp_create_nonce( Submission_Handler::RETURN_NONCE_ACTION ),
				),
				$page
			) . '&fennec_checkout={CHECKOUT_SESSION_ID}' . $anchor,
			'cancel_url'  => add_query_arg(
				array(
					'fennec_payment_cancelled' => $form_id,
					'fennec_entry'             => $token,
					'_fennec_nonce'            => wp_create_nonce( Submission_Handler::RETURN_NONCE_ACTION ),
				),
				$page
			) . $anchor,
		);

		$params = Order::checkout_params( $order, $context );
		if ( Order::items_total( $params['line_items'] ) !== $order['total'] ) {
			return self::not_started( $form, $values, $entry_id, __( 'The items do not add up to the total.', 'fennec-forms' ) );
		}
		/**
		 * Filter the Stripe Checkout Session parameters. Return a WP_Error to refuse the payment.
		 *
		 * @param array<string, mixed> $params   Parameters for POST /v1/checkout/sessions.
		 * @param array<string, mixed> $order    Order lines and total (minor units).
		 * @param array<string, mixed> $form     Form.
		 * @param int                  $entry_id Entry ID.
		 */
		$params = apply_filters( 'fennec_forms_stripe_checkout_params', $params, $order, $form, $entry_id );
		if ( is_wp_error( $params ) ) {
			return self::not_started( $form, $values, $entry_id, $params->get_error_message() );
		}
		$session = Stripe_Gateway::client( $mode )->request( 'POST', 'checkout/sessions', (array) $params, 'fennec-forms-entry-' . $entry_id . '-' . substr( wp_hash( home_url() ), 0, 8 ) . '-' . substr( md5( $token ), 0, 12 ) );

		if ( is_wp_error( $session ) || empty( $session['url'] ) || empty( $session['id'] ) ) {
			return self::not_started( $form, $values, $entry_id, is_wp_error( $session ) ? self::stripe_message( $session ) : __( 'Stripe did not return a checkout page.', 'fennec-forms' ) );
		}

		$session_id = sanitize_text_field( (string) $session['id'] );
		if ( ! Entries_Repository::update_payment( $entry_id, array( 'payment_session' => $session_id ) ) ) {
			// Without the session ID a payment could not be matched to this entry: close the checkout page.
			Stripe_Gateway::expire_session( $session_id, $mode );
			return self::not_started( $form, $values, $entry_id, __( 'The checkout could not be saved in the database.', 'fennec-forms' ) );
		}
		// Look it up again later, in case Stripe's webhook is not set up or does not arrive.
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::CHECK_HOOK, array( $entry_id ) );
		wp_schedule_single_event( time() + 25 * HOUR_IN_SECONDS, self::CHECK_HOOK, array( $entry_id ) );
		return esc_url_raw( (string) $session['url'], array( 'https' ) );
	}

	/**
	 * Record that the visitor could not be sent to Stripe.
	 *
	 * @param array<string, mixed> $form     Form.
	 * @param array<string, mixed> $values   Values.
	 * @param int                  $entry_id Entry ID.
	 * @param string               $reason   For the entry note.
	 */
	private static function not_started( array $form, array $values, int $entry_id, string $reason ): \WP_Error {
		Entries_Repository::update_payment( $entry_id, array( 'payment_status' => 'failed' ) );
		/* translators: %s: reason, for example an error message from Stripe */
		Entry_Notes::add( $entry_id, sprintf( __( 'Payment could not start. %s', 'fennec-forms' ), $reason ), 0 );
		self::emit( 'fennec-forms/payment-failed', $form, Entries_Repository::find( $entry_id ) ?? array( 'id' => $entry_id ), $values, array( 'reason' => 'checkout_error' ) );
		return new \WP_Error( 'fennec_forms_payment_start_failed', __( 'We couldn\'t start the payment. Nothing was charged. Please try again in a moment.', 'fennec-forms' ) );
	}

	/**
	 * A Stripe error for the entry note: this plugin's own wording where there is
	 * one, otherwise the text Stripe sent.
	 *
	 * @param \WP_Error $error Error from the API client.
	 */
	private static function stripe_message( \WP_Error $error ): string {
		$data = $error->get_error_data();
		if ( 'fennec_stripe_not_configured' === $error->get_error_code() ) {
			return __( 'Stripe is not connected: no secret key is set.', 'fennec-forms' );
		}
		if ( 'fennec_stripe_error' === $error->get_error_code() && 401 === (int) ( $data['status'] ?? 0 ) ) {
			return __( 'Stripe did not accept the secret key. Check it in Fennec Forms → Settings → Payments.', 'fennec-forms' );
		}
		/* translators: %s: error message from Stripe */
		return sprintf( __( 'Stripe said: %s', 'fennec-forms' ), sanitize_text_field( $error->get_error_message() ) );
	}

	/**
	 * Look up an unfinished checkout at Stripe (WP-Cron).
	 *
	 * @param mixed $entry_id Entry ID.
	 */
	public static function check_payment( $entry_id ): void {
		$entry = Entries_Repository::find( absint( $entry_id ) );
		if ( ! $entry || ! in_array( $entry['payment']['status'], array( 'pending', 'processing' ), true ) || '' === (string) $entry['payment']['session'] ) {
			return;
		}
		$session = Stripe_Gateway::retrieve_session( $entry['payment']['session'], $entry['payment']['mode'] );
		if ( ! is_array( $session ) || (string) ( $session['id'] ?? '' ) !== $entry['payment']['session'] ) {
			return;
		}
		$status = (string) ( $session['status'] ?? '' );
		if ( 'expired' === $status ) {
			self::apply_session( $entry, $session, 'checkout.session.expired' );
		} elseif ( 'complete' === $status ) {
			self::apply_session( $entry, $session, 'checkout.session.completed' );
		}
	}

	/**
	 * Visitor came back from Checkout: confirm the payment server-side (so the
	 * success page is right even before the webhook arrives), or handle a cancel.
	 */
	public static function handle_return(): void {
		// Public return from Stripe Checkout. The URL carries a standard WordPress
		// nonce, verified first. The entry is identified by the signed entry token
		// (HMAC, compared with hash_equals()). A state change needs both: the nonce
		// must verify AND Stripe's API (retrieve_session / expire_session) must
		// confirm the new state; the state is taken only from Stripe's response,
		// never from the request. When the nonce fails (the visitor logged in or
		// out, or came back after it expired) this returns before any other input
		// is read and the signed Stripe webhook records the outcome instead.
		$nonce = isset( $_GET['_fennec_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_fennec_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, Submission_Handler::RETURN_NONCE_ACTION ) ) {
			return;
		}
		$token = isset( $_GET['fennec_entry'] ) ? sanitize_text_field( wp_unslash( $_GET['fennec_entry'] ) ) : '';
		if ( '' === $token || ! preg_match( '/^\d+\.\d+\.[a-f0-9]{20}$/', $token ) ) {
			return;
		}
		nocache_headers();
		if ( isset( $_GET['fennec_checkout'], $_GET['fennec_submitted'] ) ) {
			$session = sanitize_text_field( wp_unslash( $_GET['fennec_checkout'] ) );
			$form_id = absint( $_GET['fennec_submitted'] );
			$checked = preg_match( '/^cs_[A-Za-z0-9_]+$/', $session ) ? $session : '';
			$entry   = '' !== $checked ? self::entry_from_token( $form_id, $token ) : null;
			if ( $entry && in_array( $entry['payment']['status'], array( 'pending', 'processing' ), true ) && '' !== (string) $entry['payment']['session'] && hash_equals( (string) $entry['payment']['session'], $session ) ) {
				$session = Stripe_Gateway::retrieve_session( $entry['payment']['session'], $entry['payment']['mode'] );
				if ( is_array( $session ) && (string) ( $session['id'] ?? '' ) === $entry['payment']['session'] ) {
					self::apply_session( $entry, $session, 'checkout.session.completed' );
				}
			}
			self::continue_to_redirect( $form_id, $entry, $checked );
			return;
		}
		if ( isset( $_GET['fennec_payment_cancelled'] ) ) {
			$form_id = absint( $_GET['fennec_payment_cancelled'] );
			$entry   = self::entry_from_token( $form_id, $token );
			if ( ! $entry ) {
				return;
			}
			if ( 'pending' === $entry['payment']['status'] && '' !== (string) $entry['payment']['session'] ) {
				// Ask Stripe first: abandon only a session Stripe reports as not completed.
				$session = Stripe_Gateway::retrieve_session( $entry['payment']['session'], $entry['payment']['mode'] );
				$status  = is_array( $session ) && (string) ( $session['id'] ?? '' ) === $entry['payment']['session'] ? (string) ( $session['status'] ?? '' ) : '';
				if ( 'open' === $status ) {
					$expired = Stripe_Gateway::expire_session( $entry['payment']['session'], $entry['payment']['mode'] );
					$status  = is_array( $expired ) ? (string) ( $expired['status'] ?? '' ) : '';
				}
				if ( 'expired' === $status ) {
					self::abandon( $entry, 'cancelled' );
					$entry['payment']['status'] = 'abandoned';
				}
			}
			if ( in_array( $entry['payment']['status'], array( 'pending', 'abandoned' ), true ) ) {
				self::$notices[ $form_id ] = __( 'Payment cancelled — nothing was charged. Your answers are still here if you\'d like to try again.', 'fennec-forms' );
				Submission_Handler::restore( $form_id, $entry['values'] );
			}
		}
	}

	/**
	 * After Checkout, send the visitor to the form's redirect address if it has
	 * one; otherwise the page shows the form's confirmation message.
	 *
	 * @param int                       $form_id Form ID.
	 * @param array<string, mixed>|null $entry   Entry, null when its link has expired.
	 * @param string                    $session Checkout Session ID, or ''.
	 */
	private static function continue_to_redirect( int $form_id, ?array $entry, string $session ): void {
		$form = Forms_Repository::find( $form_id );
		if ( ! $form || '' === $session || 'redirect' !== ( $form['settings']['confirmation'] ?? '' ) || '' === (string) ( $form['settings']['redirect_url'] ?? '' ) ) {
			return;
		}
		$target = Submission_Handler::redirect_target( (string) $form['settings']['redirect_url'], $form, $entry ? $entry['values'] : array(), $entry ? (int) $entry['id'] : 0 );
		if ( '' === $target ) {
			return;
		}
		// The host an administrator saved in this form's settings, which may be another site.
		$host = (string) wp_parse_url( $target, PHP_URL_HOST );
		add_filter( 'allowed_redirect_hosts', static fn( array $hosts ): array => array_merge( $hosts, array( $host ) ) );
		wp_safe_redirect(
			add_query_arg(
				array(
					'fennec_paid'     => '1',
					'fennec_checkout' => $session,
				),
				$target
			)
		);
		exit;
	}

	/**
	 * @param int    $form_id Form ID.
	 * @param string $token   Entry token.
	 * @return array<string, mixed>|null
	 */
	private static function entry_from_token( int $form_id, string $token ): ?array {
		$entry_id = Merge_Tags::entry_from_token( $form_id, $token );
		$entry    = $entry_id ? Entries_Repository::find( $entry_id ) : null;
		return $entry && $entry['form_id'] === $form_id ? $entry : null;
	}

	/**
	 * Apply a Checkout Session's state to its entry (webhook or return lookup).
	 *
	 * @param array<string, mixed> $entry   Entry.
	 * @param array<string, mixed> $session Checkout Session object.
	 * @param string               $type    Event type it came from.
	 * @return string Result code.
	 */
	public static function apply_session( array $entry, array $session, string $type ): string {
		if ( 'checkout.session.expired' === $type ) {
			return self::abandon( $entry, 'expired' ) ? 'abandoned' : 'no_change';
		}
		if ( 'checkout.session.async_payment_failed' === $type ) {
			return self::fail( $entry, 'async_payment_failed' ) ? 'failed' : 'no_change';
		}
		$paid = 'checkout.session.async_payment_succeeded' === $type || in_array( (string) ( $session['payment_status'] ?? '' ), array( 'paid', 'no_payment_required' ), true );
		if ( ! $paid ) {
			// Delayed methods (e.g. bank debits): Stripe confirms later with async_payment_succeeded.
			return Entries_Repository::transition_payment( (int) $entry['id'], array( 'pending' ), array( 'payment_status' => 'processing' ) ) ? 'processing' : 'no_change';
		}
		return self::complete( $entry, $session ) ? 'paid' : 'no_change';
	}

	/**
	 * Mark paid (once), send held notifications, emit payment-completed.
	 *
	 * @param array<string, mixed> $entry   Entry.
	 * @param array<string, mixed> $session Checkout Session.
	 */
	public static function complete( array $entry, array $session ): bool {
		$currency    = sanitize_key( (string) ( $session['currency'] ?? $entry['payment']['currency'] ) );
		$transaction = Stripe_Gateway::id_of( $session['payment_intent'] ?? '' );
		if ( '' === $transaction ) {
			$transaction = Stripe_Gateway::id_of( $session['subscription'] ?? '' );
		}
		$changed = Entries_Repository::transition_payment(
			(int) $entry['id'],
			array( 'pending', 'processing' ),
			array(
				'payment_status'   => 'paid',
				'payment_amount'   => isset( $session['amount_total'] ) ? (int) $session['amount_total'] : (int) $entry['payment']['amount'],
				'payment_currency' => '' !== $currency ? $currency : $entry['payment']['currency'],
				'transaction_id'   => '' !== $transaction ? $transaction : sanitize_text_field( (string) ( $session['id'] ?? '' ) ),
			)
		);
		if ( ! $changed ) {
			return false;
		}

		$entry = Entries_Repository::find( (int) $entry['id'] ) ?? $entry;
		$form  = Forms_Repository::find( (int) $entry['form_id'] );
		if ( ! $form ) {
			return true;
		}
		if ( self::waits_for_payment( $form ) ) {
			Notifications::send( $form, $entry['values'], (int) $entry['id'] );
		}

		/**
		 * Fires once when a form payment is confirmed (for add-ons that held their own messages until then).
		 *
		 * @param int                  $entry_id Entry ID.
		 * @param array<string, mixed> $form     Form.
		 * @param array<string, mixed> $values   Entry values.
		 * @param array<string, mixed> $session  Stripe Checkout Session.
		 */
		do_action( 'fennec_forms_payment_completed', (int) $entry['id'], $form, $entry['values'], $session );
		self::emit( 'fennec-forms/payment-completed', $form, $entry, $entry['values'] );
		return true;
	}

	/**
	 * @param array<string, mixed> $entry  Entry.
	 * @param string               $reason async_payment_failed, checkout_error, ...
	 */
	public static function fail( array $entry, string $reason ): bool {
		if ( ! Entries_Repository::transition_payment( (int) $entry['id'], array( 'pending', 'processing' ), array( 'payment_status' => 'failed' ) ) ) {
			return false;
		}
		Entry_Notes::add( (int) $entry['id'], __( 'Payment failed in Stripe.', 'fennec-forms' ), 0 );
		$form = Forms_Repository::find( (int) $entry['form_id'] );
		if ( $form ) {
			self::emit( 'fennec-forms/payment-failed', $form, Entries_Repository::find( (int) $entry['id'] ) ?? $entry, $entry['values'], array( 'reason' => $reason ) );
		}
		return true;
	}

	/**
	 * @param array<string, mixed> $entry  Entry.
	 * @param string               $reason cancelled|expired.
	 */
	public static function abandon( array $entry, string $reason ): bool {
		if ( ! Entries_Repository::transition_payment( (int) $entry['id'], array( 'pending' ), array( 'payment_status' => 'abandoned' ) ) ) {
			return false;
		}
		Entry_Notes::add( (int) $entry['id'], 'cancelled' === $reason ? __( 'The visitor cancelled on the Stripe checkout page.', 'fennec-forms' ) : __( 'The Stripe checkout expired without payment.', 'fennec-forms' ), 0 );
		$form = Forms_Repository::find( (int) $entry['form_id'] );
		if ( $form ) {
			self::emit( 'fennec-forms/payment-failed', $form, Entries_Repository::find( (int) $entry['id'] ) ?? $entry, $entry['values'], array( 'reason' => $reason ) );
		}
		return true;
	}

	/**
	 * Record a (partial) refund reported by Stripe.
	 *
	 * @param array<string, mixed> $entry    Entry.
	 * @param int                  $refunded Total refunded so far (minor units).
	 * @return string Result code.
	 */
	public static function refund( array $entry, int $refunded ): string {
		if ( $refunded <= (int) $entry['payment']['refunded'] || ! in_array( $entry['payment']['status'], array( 'paid', 'partially_refunded' ), true ) ) {
			return 'no_change';
		}
		$status = $refunded >= (int) $entry['payment']['amount'] ? 'refunded' : 'partially_refunded';
		// Stripe can deliver two refunds out of order: only a higher total is recorded.
		if ( ! Entries_Repository::record_refund( (int) $entry['id'], $status, $refunded ) ) {
			return 'no_change';
		}
		$currency = $entry['payment']['currency'];
		/* translators: 1: amount refunded now, 2: total refunded */
		Entry_Notes::add( (int) $entry['id'], sprintf( __( 'Refund recorded from Stripe: %1$s (total refunded %2$s).', 'fennec-forms' ), Money::format( $refunded - (int) $entry['payment']['refunded'], $currency ), Money::format( $refunded, $currency ) ), 0 );
		$form = Forms_Repository::find( (int) $entry['form_id'] );
		if ( $form ) {
			self::emit( 'fennec-forms/payment-refunded', $form, Entries_Repository::find( (int) $entry['id'] ) ?? $entry, $entry['values'] );
		}
		return $status;
	}

	/**
	 * @param string               $name   Event name.
	 * @param array<string, mixed> $form   Form.
	 * @param array<string, mixed> $entry  Entry (with payment).
	 * @param array<string, mixed> $values Values.
	 * @param array<string, mixed> $extra  Extra data (reason).
	 */
	private static function emit( string $name, array $form, array $entry, array $values, array $extra = array() ): void {
		$payment = (array) ( $entry['payment'] ?? array() );
		$labels  = array();
		foreach ( $form['fields'] as $field ) {
			if ( array_key_exists( $field['key'], $values ) ) {
				$labels[ $field['key'] ] = $field['label'];
			}
		}
		Events::emit(
			$name,
			array_merge(
				array(
					'form'    => array(
						'id'    => (int) $form['id'],
						'title' => (string) $form['title'],
					),
					'entry'   => array( 'id' => (int) ( $entry['id'] ?? 0 ) ),
					'payment' => array(
						'status'           => (string) ( $payment['status'] ?? '' ),
						'amount'           => (int) ( $payment['amount'] ?? 0 ),
						'amount_formatted' => Money::format( (int) ( $payment['amount'] ?? 0 ), (string) ( $payment['currency'] ?? Settings::currency() ) ),
						'currency'         => (string) ( $payment['currency'] ?? '' ),
						'refunded'         => (int) ( $payment['refunded'] ?? 0 ),
						'gateway'          => (string) ( $payment['gateway'] ?? '' ),
						'mode'             => (string) ( $payment['mode'] ?? '' ),
						'transaction_id'   => (string) ( $payment['transaction_id'] ?? '' ),
					),
					'values'  => Submission_Handler::public_values( $values ),
					'labels'  => $labels,
				),
				$extra
			)
		);
	}

	/**
	 * Notice above the form (cancelled checkout).
	 *
	 * @param string               $notice Current notice.
	 * @param array<string, mixed> $form   Form.
	 */
	public static function form_notice( string $notice, array $form ): string {
		return self::$notices[ (int) $form['id'] ] ?? $notice;
	}

	/**
	 * Tell the visitor where their payment stands on the success message.
	 *
	 * @param string                    $message Message.
	 * @param array<string, mixed>      $form    Form.
	 * @param array<string, mixed>|null $entry   Entry (when the token was valid).
	 */
	public static function success_message( string $message, array $form, ?array $entry ): string {
		$status = $entry['payment']['status'] ?? '';
		if ( 'paid' === $status ) {
			/* translators: %s: amount */
			return $message . "\n\n" . sprintf( __( 'Payment received: %s. Thank you!', 'fennec-forms' ), Money::format( (int) $entry['payment']['amount'], (string) $entry['payment']['currency'] ) );
		}
		if ( in_array( $status, array( 'pending', 'processing' ), true ) ) {
			$message .= "\n\n" . __( 'Your payment is being confirmed.', 'fennec-forms' );
			$emailed  = self::waits_for_payment( $form ) && ! empty( $form['settings']['confirm_enabled'] ) && is_email( (string) ( $entry['values'][ (string) ( $form['settings']['confirm_field'] ?? '' ) ] ?? '' ) );
			return $emailed ? $message . ' ' . __( 'You\'ll receive an email once it has gone through.', 'fennec-forms' ) : $message;
		}
		return $message;
	}

	/**
	 * Live totals in the browser (display only; the server recomputes).
	 *
	 * @param array<string, mixed> $form Form.
	 */
	public static function assets( array $form ): void {
		if ( ! Order::form_has_products( $form ) ) {
			return;
		}
		wp_enqueue_style( 'fennec-forms-payments', FENNEC_FORMS_URL . 'assets/css/payments.css', array( 'fennec-forms-front' ), FENNEC_FORMS_VERSION );
		wp_enqueue_script( 'fennec-forms-payments', FENNEC_FORMS_URL . 'assets/js/payments.js', array(), FENNEC_FORMS_VERSION, true );
	}

	/**
	 * @param array<string, mixed> $settings Sanitized settings.
	 * @param array<string, mixed> $raw      Raw input.
	 * @return array<string, mixed>
	 */
	public static function sanitize_settings( array $settings, array $raw ): array {
		if ( array_key_exists( 'payment_notify', $raw ) ) {
			$settings['payment_notify'] = 'submit' === $raw['payment_notify'] ? 'submit' : 'paid';
		}
		if ( array_key_exists( 'payment_description', $raw ) ) {
			$settings['payment_description'] = sanitize_text_field( (string) $raw['payment_description'] );
		}
		return $settings;
	}

	/**
	 * Per-form payment settings in the builder.
	 *
	 * @param array<string, mixed> $settings Form settings.
	 */
	public static function builder_settings( array $settings ): void {
		$notify = (string) ( $settings['payment_notify'] ?? 'paid' );
		echo '<details class="fennec-builder-payments"><summary>' . esc_html__( 'Payments', 'fennec-forms' ) . '</summary>';
		echo '<p class="description">' . esc_html__( 'Applies when the form has Product fields. Visitors pay on Stripe\'s secure checkout page after submitting.', 'fennec-forms' );
		if ( ! Settings::is_configured() ) {
			printf( ' <a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=fennec-forms-settings#payments' ) ), esc_html__( 'Connect Stripe first.', 'fennec-forms' ) );
		}
		echo '</p><table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">%s</th><td><fieldset><label><input type="radio" name="settings[payment_notify]" value="paid"%s> %s</label><br><label><input type="radio" name="settings[payment_notify]" value="submit"%s> %s</label></fieldset></td></tr>',
			esc_html__( 'Send notifications', 'fennec-forms' ),
			checked( 'submit' !== $notify, true, false ),
			esc_html__( 'After the payment is confirmed (recommended)', 'fennec-forms' ),
			checked( 'submit', $notify, false ),
			esc_html__( 'As soon as the form is submitted', 'fennec-forms' )
		);
		printf(
			'<tr><th scope="row"><label for="fennec-payment-description">%s</label></th><td><input type="text" id="fennec-payment-description" name="settings[payment_description]" value="%s" class="regular-text" placeholder="%s"><p class="description">%s</p></td></tr>',
			esc_html__( 'Payment description', 'fennec-forms' ),
			esc_attr( (string) ( $settings['payment_description'] ?? '' ) ),
			esc_attr__( 'Defaults to the form title', 'fennec-forms' ),
			esc_html__( 'Shown on the Stripe receipt and in your Stripe dashboard.', 'fennec-forms' )
		);
		echo '</tbody></table>';
		/**
		 * Extra per-form payment settings (for add-ons). Must escape its own output.
		 *
		 * @param array<string, mixed> $settings Form settings.
		 */
		do_action( 'fennec_forms_builder_payment_settings', $settings );
		echo '</details>';
	}

	/**
	 * {payment_status}, {payment_amount}, {transaction_id}.
	 *
	 * @param array<string, string> $map      Tag => replacement.
	 * @param array<string, mixed>  $form     Form.
	 * @param array<string, mixed>  $values   Values.
	 * @param int                   $entry_id Entry ID.
	 * @return array<string, string>
	 */
	public static function merge_tags( array $map, array $form, array $values, int $entry_id ): array {
		$entry    = $entry_id ? Entries_Repository::find( $entry_id ) : null;
		$currency = $entry && '' !== $entry['payment']['currency'] ? $entry['payment']['currency'] : Settings::currency();
		$amount   = $entry && $entry['payment']['amount'] > 0 ? (int) $entry['payment']['amount'] : Order::from_submission( $form, $values, $currency )['total'];

		$map['{payment_amount}'] = $amount > 0 ? Money::format( $amount, $currency ) : '';
		$map['{payment_status}'] = $entry ? self::status_label( $entry['payment']['status'] ) : '';
		$map['{transaction_id}'] = $entry ? $entry['payment']['transaction_id'] : '';
		return $map;
	}

	/**
	 * @param array<string, string> $tags Tag => description.
	 * @param array<string, mixed>  $form Form.
	 * @return array<string, string>
	 */
	public static function merge_tags_help( array $tags, array $form ): array {
		if ( ! Order::form_has_products( $form ) ) {
			return $tags;
		}
		$tags['{payment_amount}'] = __( 'Amount charged, e.g. $49.00', 'fennec-forms' );
		$tags['{payment_status}'] = __( 'Payment status, e.g. Paid', 'fennec-forms' );
		$tags['{transaction_id}'] = __( 'Stripe payment ID', 'fennec-forms' );
		return $tags;
	}

	/**
	 * Human label for a payment status.
	 *
	 * @param string $status Status.
	 */
	public static function status_label( string $status ): string {
		$labels = array(
			''                   => __( 'No payment', 'fennec-forms' ),
			'pending'            => __( 'Pending', 'fennec-forms' ),
			'processing'         => __( 'Processing', 'fennec-forms' ),
			'paid'               => __( 'Paid', 'fennec-forms' ),
			'failed'             => __( 'Failed', 'fennec-forms' ),
			'abandoned'          => __( 'Abandoned', 'fennec-forms' ),
			'refunded'           => __( 'Refunded', 'fennec-forms' ),
			'partially_refunded' => __( 'Partially refunded', 'fennec-forms' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * @param array<string, mixed> $form   Form.
	 * @param array<string, mixed> $values Values.
	 */
	private static function first_email( array $form, array $values ): string {
		foreach ( $form['fields'] as $field ) {
			if ( 'email' === $field['type'] && is_string( $values[ $field['key'] ] ?? null ) && is_email( $values[ $field['key'] ] ) ) {
				return (string) $values[ $field['key'] ];
			}
		}
		return '';
	}

	/**
	 * The page the form was submitted on, without Fennec's own query args.
	 */
	private static function page_url(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$home = wp_parse_url( home_url() );
		$url  = ( $home['scheme'] ?? 'http' ) . '://' . ( $home['host'] ?? 'localhost' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $uri;
		return remove_query_arg( array( 'fennec_submitted', 'fennec_entry', 'fennec_checkout', 'fennec_payment_cancelled', 'fennec_paid', '_fennec_nonce' ), $url );
	}
}
