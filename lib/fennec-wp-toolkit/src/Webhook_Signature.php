<?php
/**
 * Signing for outgoing Fennec webhooks.
 *
 * @package Fennec\Toolkit
 */

declare(strict_types=1);

namespace Fennec\Toolkit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * X-Fennec-Signature: t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">
 *
 * Receivers recompute the HMAC with the shared secret and reject stale
 * timestamps, which blocks both forgery and replay.
 */
final class Webhook_Signature {

	public const HEADER = 'X-Fennec-Signature';

	/**
	 * @param string $secret    Shared secret.
	 * @param string $body      Raw request body.
	 * @param int    $timestamp Unix time.
	 */
	public static function sign( string $secret, string $body, int $timestamp ): string {
		return 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
	}

	/**
	 * @param string   $secret    Shared secret.
	 * @param string   $body      Raw request body.
	 * @param string   $header    Signature header value.
	 * @param int      $tolerance Max age in seconds.
	 * @param int|null $now       Current time (tests).
	 */
	public static function verify( string $secret, string $body, string $header, int $tolerance = 300, ?int $now = null ): bool {
		if ( ! preg_match( '/^t=(\d+),v1=([a-f0-9]{64})$/', $header, $parts ) ) {
			return false;
		}
		$timestamp = (int) $parts[1];
		if ( abs( ( $now ?? time() ) - $timestamp ) > $tolerance ) {
			return false;
		}
		return hash_equals( self::sign( $secret, $body, $timestamp ), $header );
	}
}
