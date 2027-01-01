<?php
/**
 * Currency helpers.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Payments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure money math. Amounts are handled as decimal strings in forms ("49.00")
 * and as integer minor units (cents) for storage and Stripe. No floats are
 * stored, so totals never drift.
 */
final class Money {

	/**
	 * Currencies offered in settings: code => [symbol, English name].
	 */
	public const CURRENCIES = array(
		'usd' => array( '$', 'US dollar' ),
		'eur' => array( '€', 'Euro' ),
		'gbp' => array( '£', 'British pound' ),
		'cad' => array( 'CA$', 'Canadian dollar' ),
		'aud' => array( 'A$', 'Australian dollar' ),
		'nzd' => array( 'NZ$', 'New Zealand dollar' ),
		'chf' => array( 'CHF ', 'Swiss franc' ),
		'sek' => array( 'kr ', 'Swedish krona' ),
		'nok' => array( 'kr ', 'Norwegian krone' ),
		'dkk' => array( 'kr ', 'Danish krone' ),
		'pln' => array( 'zł ', 'Polish złoty' ),
		'jpy' => array( '¥', 'Japanese yen' ),
		'inr' => array( '₹', 'Indian rupee' ),
		'sgd' => array( 'S$', 'Singapore dollar' ),
		'hkd' => array( 'HK$', 'Hong Kong dollar' ),
		'mxn' => array( 'MX$', 'Mexican peso' ),
		'brl' => array( 'R$', 'Brazilian real' ),
		'zar' => array( 'R ', 'South African rand' ),
		'krw' => array( '₩', 'South Korean won' ),
	);

	/**
	 * Translated name of a currency.
	 *
	 * @param string $currency ISO code.
	 */
	public static function label( string $currency ): string {
		$labels = array(
			'usd' => __( 'US dollar', 'fennec-forms' ),
			'eur' => __( 'Euro', 'fennec-forms' ),
			'gbp' => __( 'British pound', 'fennec-forms' ),
			'cad' => __( 'Canadian dollar', 'fennec-forms' ),
			'aud' => __( 'Australian dollar', 'fennec-forms' ),
			'nzd' => __( 'New Zealand dollar', 'fennec-forms' ),
			'chf' => __( 'Swiss franc', 'fennec-forms' ),
			'sek' => __( 'Swedish krona', 'fennec-forms' ),
			'nok' => __( 'Norwegian krone', 'fennec-forms' ),
			'dkk' => __( 'Danish krone', 'fennec-forms' ),
			'pln' => __( 'Polish złoty', 'fennec-forms' ),
			'jpy' => __( 'Japanese yen', 'fennec-forms' ),
			'inr' => __( 'Indian rupee', 'fennec-forms' ),
			'sgd' => __( 'Singapore dollar', 'fennec-forms' ),
			'hkd' => __( 'Hong Kong dollar', 'fennec-forms' ),
			'mxn' => __( 'Mexican peso', 'fennec-forms' ),
			'brl' => __( 'Brazilian real', 'fennec-forms' ),
			'zar' => __( 'South African rand', 'fennec-forms' ),
			'krw' => __( 'South Korean won', 'fennec-forms' ),
		);
		return $labels[ $currency ] ?? strtoupper( $currency );
	}

	/**
	 * Stripe zero-decimal currencies (amounts are sent in whole units).
	 */
	private const ZERO_DECIMAL = array( 'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf' );

	/**
	 * @param string $currency ISO code.
	 */
	public static function decimals( string $currency ): int {
		return in_array( strtolower( $currency ), self::ZERO_DECIMAL, true ) ? 0 : 2;
	}

	/**
	 * Parse a user-entered price ("49", "49.5", "1,299.00", "$12") into a decimal string, or '' when invalid.
	 *
	 * @param mixed  $raw      Raw value.
	 * @param string $currency ISO code.
	 */
	public static function parse( $raw, string $currency = 'usd' ): string {
		if ( is_int( $raw ) || is_float( $raw ) ) {
			$raw = (string) $raw;
		}
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$clean = preg_replace( '/[^0-9.\-]/', '', str_replace( ',', '', $raw ) );
		if ( null === $clean || ! preg_match( '/^-?\d*(\.\d+)?$/', $clean ) || '' === trim( $clean, '-.' ) ) {
			return '';
		}
		return self::from_minor( self::to_minor( $clean, $currency ), $currency );
	}

	/**
	 * Decimal string to integer minor units, rounding half up.
	 *
	 * @param string|int|float $amount   Decimal amount.
	 * @param string           $currency ISO code.
	 */
	public static function to_minor( $amount, string $currency ): int {
		$amount   = trim( (string) $amount );
		$negative = 0 === strpos( $amount, '-' );
		$amount   = ltrim( $amount, '-+' );
		if ( ! preg_match( '/^(\d*)(?:\.(\d*))?$/', $amount, $m ) ) {
			return 0;
		}
		$places = self::decimals( $currency );
		$whole  = (int) ( '' === $m[1] ? '0' : $m[1] );
		$frac   = str_pad( $m[2] ?? '', $places + 1, '0' );
		$minor  = $whole * ( 10 ** $places ) + (int) substr( $frac, 0, $places );
		if ( (int) $frac[ $places ] >= 5 ) {
			++$minor;
		}
		return $negative ? -$minor : $minor;
	}

	/**
	 * Integer minor units to a decimal string ("4900" -> "49.00").
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency ISO code.
	 */
	public static function from_minor( int $minor, string $currency ): string {
		$places = self::decimals( $currency );
		if ( 0 === $places ) {
			return (string) $minor;
		}
		$sign = $minor < 0 ? '-' : '';
		$abs  = abs( $minor );
		return $sign . intdiv( $abs, 10 ** $places ) . '.' . str_pad( (string) ( $abs % ( 10 ** $places ) ), $places, '0', STR_PAD_LEFT );
	}

	/**
	 * Display string for minor units: "$1,299.00", "¥500".
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency ISO code.
	 */
	public static function format( int $minor, string $currency ): string {
		$currency = strtolower( $currency );
		$places   = self::decimals( $currency );
		$number   = number_format( abs( $minor ) / ( 10 ** $places ), $places, '.', ',' );
		if ( function_exists( 'number_format_i18n' ) ) {
			$number = number_format_i18n( abs( $minor ) / ( 10 ** $places ), $places );
		}
		$symbol = self::CURRENCIES[ $currency ][0] ?? strtoupper( $currency ) . ' ';
		return ( $minor < 0 ? '-' : '' ) . $symbol . $number;
	}

	/**
	 * Symbol for a currency (front-end display).
	 *
	 * @param string $currency ISO code.
	 */
	public static function symbol( string $currency ): string {
		return self::CURRENCIES[ strtolower( $currency ) ][0] ?? strtoupper( $currency ) . ' ';
	}
}
