<?php
/**
 * Minimal Stripe REST client over the WordPress HTTP API, shared by suite plugins.
 *
 * @package Fennec\Toolkit
 */

declare(strict_types=1);

namespace Fennec\Toolkit\Stripe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends form-encoded requests to api.stripe.com with the site owner's own
 * secret key (no Stripe Connect, no platform fee). Uses wp_safe_remote_request(), so
 * tests intercept it with `pre_http_request`.
 *
 * Generalized from Fennec Members' Gateway\Stripe_Client.
 */
final class Client {

	public const API = 'https://api.stripe.com/v1/';

	/**
	 * @var string
	 */
	private string $secret;

	/**
	 * @var string
	 */
	private string $user_agent;

	/**
	 * @param string $secret     Secret or restricted API key.
	 * @param string $user_agent Calling plugin, e.g. "FennecForms/0.3.0".
	 */
	public function __construct( string $secret, string $user_agent = 'FennecSuite' ) {
		$this->secret     = $secret;
		$this->user_agent = $user_agent;
	}

	/**
	 * @param string               $method GET|POST|DELETE.
	 * @param string               $path   Path under /v1/, e.g. "checkout/sessions".
	 * @param array<string, mixed> $params Parameters.
	 * @param string               $idempotency_key Optional Idempotency-Key (POST).
	 * @return array<string, mixed>|\WP_Error Decoded response object.
	 */
	public function request( string $method, string $path, array $params = array(), string $idempotency_key = '' ) {
		if ( '' === $this->secret ) {
			return new \WP_Error( 'fennec_stripe_not_configured', 'Stripe is not connected: no secret key is set.' );
		}

		$url     = self::API . ltrim( $path, '/' );
		$headers = array(
			'Authorization' => 'Bearer ' . $this->secret,
			'Content-Type'  => 'application/x-www-form-urlencoded',
			'User-Agent'    => $this->user_agent . ' (WordPress)',
		);
		if ( '' !== $idempotency_key && 'GET' !== $method ) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}
		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => $headers,
		);
		if ( 'GET' === $method ) {
			$url = array() === $params ? $url : $url . '?' . self::encode( $params );
		} else {
			$args['body'] = self::encode( $params );
		}

		$response = wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code >= 400 || ! is_array( $body ) ) {
			$message = is_array( $body ) && isset( $body['error']['message'] ) ? (string) $body['error']['message'] : 'Stripe returned an unexpected response.';
			return new \WP_Error( 'fennec_stripe_error', $message, array( 'status' => $code ) );
		}
		return $body;
	}

	/**
	 * Form-encode nested parameters the way the Stripe API expects
	 * (line_items[0][price_data][currency]=usd).
	 *
	 * @param array<string, mixed> $params Parameters.
	 */
	public static function encode( array $params ): string {
		array_walk_recursive(
			$params,
			static function ( &$value ): void {
				if ( is_bool( $value ) ) {
					$value = $value ? 'true' : 'false';
				}
			}
		);
		return http_build_query( $params, '', '&', PHP_QUERY_RFC1738 );
	}

	/**
	 * Whether a key looks like the expected kind: sk_/rk_ secrets, pk_ publishable, whsec_ signing.
	 *
	 * @param string $key  Key.
	 * @param string $kind secret|publishable|webhook.
	 * @param string $mode test|live.
	 */
	public static function key_matches( string $key, string $kind, string $mode ): bool {
		switch ( $kind ) {
			case 'publishable':
				return 1 === preg_match( '/^pk_' . $mode . '_[A-Za-z0-9]+$/', $key );
			case 'webhook':
				return 1 === preg_match( '/^whsec_[A-Za-z0-9]+$/', $key );
			default:
				return 1 === preg_match( '/^(sk|rk)_' . $mode . '_[A-Za-z0-9]+$/', $key );
		}
	}

	/**
	 * Stripe dashboard link for an object ID (payment intent, subscription, customer).
	 *
	 * @param string $id   Object ID.
	 * @param string $mode test|live.
	 */
	public static function dashboard_url( string $id, string $mode ): string {
		$prefix = 'test' === $mode ? 'test/' : '';
		$paths  = array(
			'pi_'  => 'payments/',
			'sub_' => 'subscriptions/',
			'cus_' => 'customers/',
			'cs_'  => 'checkout/sessions/',
			'ch_'  => 'payments/',
		);
		foreach ( $paths as $starts => $path ) {
			if ( 0 === strpos( $id, $starts ) ) {
				return 'https://dashboard.stripe.com/' . $prefix . $path . rawurlencode( $id );
			}
		}
		return 'https://dashboard.stripe.com/' . $prefix . 'search?query=' . rawurlencode( $id );
	}
}
