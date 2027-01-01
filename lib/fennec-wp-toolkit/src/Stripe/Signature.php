<?php
/**
 * Stripe webhook signature verification, shared by suite plugins.
 *
 * @package Fennec\Toolkit
 */

declare(strict_types=1);

namespace Fennec\Toolkit\Stripe;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Implements Stripe's scheme without the Stripe SDK:
 *
 *   Stripe-Signature: t=<unix time>,v1=<hex HMAC-SHA256>[,v1=...][,v0=...]
 *
 * The HMAC is computed over "<t>.<raw request body>" with the endpoint's
 * signing secret (the whole "whsec_..." string). Any v1 may match (Stripe sends
 * several while a secret is being rolled). Stale timestamps are rejected to
 * stop replays. https://docs.stripe.com/webhooks#verify-manually
 *
 * Generalized from Fennec Members' Gateway\Stripe_Signature.
 */
final class Signature {

	public const HEADER    = 'Stripe-Signature';
	public const TOLERANCE = 300;

	/**
	 * @param string   $payload   Raw request body, byte for byte.
	 * @param string   $header    Stripe-Signature header.
	 * @param string[] $secrets   Signing secrets to try (test and/or live).
	 * @param int      $tolerance Max age in seconds.
	 * @param int|null $now       Current time (tests).
	 */
	public static function verify( string $payload, string $header, array $secrets, int $tolerance = self::TOLERANCE, ?int $now = null ): bool {
		$parsed = self::parse( $header );
		if ( null === $parsed['t'] || array() === $parsed['v1'] ) {
			return false;
		}
		if ( abs( ( $now ?? time() ) - $parsed['t'] ) > $tolerance ) {
			return false;
		}
		foreach ( $secrets as $secret ) {
			if ( '' === (string) $secret ) {
				continue;
			}
			$expected = hash_hmac( 'sha256', $parsed['t'] . '.' . $payload, (string) $secret );
			foreach ( $parsed['v1'] as $signature ) {
				if ( hash_equals( $expected, $signature ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Build a header value (tests and signed fixtures).
	 *
	 * @param string $payload   Raw body.
	 * @param string $secret    Signing secret.
	 * @param int    $timestamp Unix time.
	 */
	public static function sign( string $payload, string $secret, int $timestamp ): string {
		return 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
	}

	/**
	 * @param string $header Header value.
	 * @return array{t: int|null, v1: list<string>}
	 */
	public static function parse( string $header ): array {
		$out = array(
			't'  => null,
			'v1' => array(),
		);
		foreach ( explode( ',', $header ) as $pair ) {
			$parts = explode( '=', trim( $pair ), 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			if ( 't' === $parts[0] && ctype_digit( $parts[1] ) ) {
				$out['t'] = (int) $parts[1];
			} elseif ( 'v1' === $parts[0] && preg_match( '/^[a-f0-9]{64}$/', $parts[1] ) ) {
				$out['v1'][] = $parts[1];
			}
		}
		return $out;
	}
}
