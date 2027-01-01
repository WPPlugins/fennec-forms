<?php
/**
 * Stripe: hosted Checkout and verified webhooks.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Payments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Forms\Entries_Repository;
use Fennec\Toolkit\Stripe\Client;
use Fennec\Toolkit\Stripe\Signature;

/**
 * Uses the site owner's own Stripe keys. Card details are entered on Stripe's
 * hosted Checkout page and never touch this site. Entries are marked paid only
 * from a signature-verified webhook or a server-side session lookup, never from
 * anything the browser says.
 */
final class Stripe_Gateway {

	public const ID              = 'stripe';
	public const ROUTE_NAMESPACE = 'fennec-forms/v1';
	public const ROUTE           = '/stripe/webhook';

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Events the webhook endpoint should receive (shown in settings).
	 *
	 * @return list<string>
	 */
	public static function events(): array {
		/**
		 * Stripe event types to subscribe the webhook endpoint to.
		 *
		 * @param list<string> $events Event types.
		 */
		return array_values(
			(array) apply_filters(
				'fennec_forms_stripe_webhook_events',
				array( 'checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed', 'checkout.session.expired', 'charge.refunded' )
			)
		);
	}

	/**
	 * REST route for Stripe webhooks. The route is deliberately public (Stripe
	 * has no WordPress user): the permission callback authenticates each request
	 * by its Stripe-Signature header (HMAC-SHA256 of the raw body, timestamped)
	 * against the endpoint secrets saved in Settings, and the handler checks it again.
	 */
	public static function routes(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle_webhook' ),
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
	}

	/**
	 * Permission callback: a valid Stripe signature for the raw body.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function permission( \WP_REST_Request $request ) {
		$payload = (string) $request->get_body();
		$header  = sanitize_text_field( (string) $request->get_header( 'stripe_signature' ) );
		$secrets = array_values( array_filter( array( Settings::get( 'test_webhook_secret' ), Settings::get( 'live_webhook_secret' ) ) ) );

		if ( array() === $secrets || ! Signature::verify( $payload, $header, $secrets ) ) {
			return new \WP_Error( 'invalid_signature', __( 'The Stripe signature is missing or invalid.', 'fennec-forms' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * API client for a mode (a test-mode entry keeps using the test key).
	 *
	 * @param string $mode test|live.
	 */
	public static function client( string $mode ): Client {
		$mode = 'live' === $mode ? 'live' : 'test';
		return new Client( Settings::get( $mode . '_secret' ), 'FennecForms/' . ( defined( 'FENNEC_FORMS_VERSION' ) ? FENNEC_FORMS_VERSION : 'dev' ) );
	}

	/**
	 * Verify the Stripe-Signature header, then apply the event once.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function handle_webhook( \WP_REST_Request $request ): \WP_REST_Response {
		$payload = (string) $request->get_body();
		// permission() has verified the signature; verify again here so the handler is safe on its own.
		if ( true !== self::permission( $request ) ) {
			return new \WP_REST_Response( array( 'error' => 'invalid_signature' ), 400 );
		}

		// The signature covers the exact body, so it is checked on that; the decoded event is sanitized before use.
		$event = json_decode( $payload, true );
		$event = is_array( $event ) ? self::clean( $event ) : null;
		if ( ! is_array( $event ) || empty( $event['id'] ) || empty( $event['type'] ) || ! is_array( $event['data']['object'] ?? null ) ) {
			return new \WP_REST_Response( array( 'error' => 'invalid_payload' ), 400 );
		}

		if ( ! preg_match( '/^evt_[A-Za-z0-9_]+$/', (string) $event['id'] ) || ! in_array( $event['type'], self::events(), true ) ) {
			// Not an event this endpoint handles: acknowledge so Stripe stops sending it.
			return self::ok( 'ignored' );
		}

		$seen = 'fennec_forms_stripe_evt_' . md5( (string) $event['id'] );
		if ( get_transient( $seen ) ) {
			return self::ok( 'duplicate' );
		}

		$result = self::process_event( $event );
		if ( is_wp_error( $result ) ) {
			// 5xx makes Stripe retry with backoff.
			return new \WP_REST_Response( array( 'error' => $result->get_error_code() ), 500 );
		}
		set_transient( $seen, 1, 7 * DAY_IN_SECONDS );
		return self::ok( $result );
	}

	/**
	 * Apply a verified event.
	 *
	 * @param array<string, mixed> $event Event.
	 * @return string|\WP_Error Result code.
	 */
	public static function process_event( array $event ) {
		$object = (array) $event['data']['object'];
		$mode   = ! empty( $event['livemode'] ) ? 'live' : 'test';
		$type   = (string) $event['type'];

		switch ( $type ) {
			case 'checkout.session.completed':
			case 'checkout.session.async_payment_succeeded':
			case 'checkout.session.async_payment_failed':
			case 'checkout.session.expired':
				$entry = Entries_Repository::find_by_payment( 'payment_session', (string) ( $object['id'] ?? '' ) );
				if ( ! $entry ) {
					return self::retry_or( 'unknown_session', $object, $mode );
				}
				if ( $entry['payment']['mode'] !== $mode ) {
					return 'ignored_mode';
				}
				if ( (string) ( $object['metadata']['fennec_entry_id'] ?? '' ) !== (string) $entry['id'] ) {
					return 'metadata_mismatch';
				}
				return self::saved( Controller::apply_session( $entry, $object, $type ) );

			case 'charge.refunded':
				$entry = Entries_Repository::find_by_payment( 'transaction_id', self::id_of( $object['payment_intent'] ?? '' ) );
				if ( ! $entry ) {
					return self::retry_or( 'unknown_payment', $object, $mode );
				}
				if ( $entry['payment']['mode'] !== $mode ) {
					return 'ignored_mode';
				}
				return self::saved( Controller::refund( $entry, (int) ( $object['amount_refunded'] ?? 0 ) ) );
		}

		/**
		 * Handle other Stripe events (for add-ons). Return a short result code.
		 *
		 * @param string               $result Default 'ignored'.
		 * @param array<string, mixed> $event  Verified event.
		 * @param string               $mode   test|live.
		 */
		$result = apply_filters( 'fennec_forms_stripe_event', 'ignored', $event, $mode );
		return is_wp_error( $result ) ? $result : (string) $result;
	}

	/**
	 * Every value of a decoded Stripe object, sanitized for its type. Structure,
	 * numbers and booleans are kept: Stripe's amounts are integers.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @return array<mixed>
	 */
	public static function clean( array $data ): array {
		$out = array();
		foreach ( $data as $key => $value ) {
			$key = is_string( $key ) ? sanitize_text_field( $key ) : $key;
			if ( is_array( $value ) ) {
				$out[ $key ] = self::clean( $value );
			} elseif ( is_string( $value ) ) {
				$out[ $key ] = sanitize_text_field( $value );
			} elseif ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Ask Stripe to send an event again when it is about one of this site's
	 * entries that is still waiting for its payment (the event can arrive before
	 * the checkout, or the payment it refunds, was saved), or when the database failed.
	 *
	 * @param string               $result Result code when there is nothing to wait for.
	 * @param array<string, mixed> $about  Checkout Session or charge.
	 * @param string               $mode   test|live.
	 * @return string|\WP_Error
	 */
	private static function retry_or( string $result, array $about, string $mode ) {
		$failed = self::database_failed();
		$meta   = is_array( $about['metadata'] ?? null ) ? $about['metadata'] : array();
		$entry  = ! $failed && (string) ( $meta['fennec_site'] ?? '' ) === (string) wp_parse_url( home_url(), PHP_URL_HOST ) ? Entries_Repository::find( absint( $meta['fennec_entry_id'] ?? 0 ) ) : null;
		if ( $failed || ( $entry && $entry['payment']['mode'] === $mode && in_array( $entry['payment']['status'], array( 'pending', 'processing' ), true ) ) ) {
			return new \WP_Error( 'try_again', 'The entry is not ready yet.' );
		}
		return $result;
	}

	/**
	 * Tell "nothing to change" apart from "the change could not be saved".
	 *
	 * @param string $result Result code.
	 * @return string|\WP_Error
	 */
	private static function saved( string $result ) {
		return 'no_change' === $result && self::database_failed() ? new \WP_Error( 'database_error', 'The payment could not be saved.' ) : $result;
	}

	/**
	 * Whether the last database query failed.
	 */
	private static function database_failed(): bool {
		global $wpdb;
		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * Look up a Checkout Session (return-from-Checkout confirmation).
	 *
	 * @param string $session_id Session ID.
	 * @param string $mode       test|live.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function retrieve_session( string $session_id, string $mode ) {
		$session = self::client( $mode )->request( 'GET', 'checkout/sessions/' . rawurlencode( $session_id ) );
		return is_array( $session ) ? self::clean( $session ) : $session;
	}

	/**
	 * Expire an open Checkout Session so an abandoned page cannot be paid later.
	 *
	 * @param string $session_id Session ID.
	 * @param string $mode       test|live.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function expire_session( string $session_id, string $mode ) {
		$session = self::client( $mode )->request( 'POST', 'checkout/sessions/' . rawurlencode( $session_id ) . '/expire' );
		return is_array( $session ) ? self::clean( $session ) : $session;
	}

	/**
	 * ID of a possibly-expanded Stripe object reference.
	 *
	 * @param mixed $reference "pi_123" or array{id: "pi_123", ...}.
	 */
	public static function id_of( $reference ): string {
		if ( is_array( $reference ) ) {
			return sanitize_text_field( (string) ( $reference['id'] ?? '' ) );
		}
		return is_string( $reference ) ? sanitize_text_field( $reference ) : '';
	}

	/**
	 * @param string $result Result code.
	 */
	private static function ok( string $result ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'received' => true,
				'result'   => $result,
			),
			200
		);
	}
}
