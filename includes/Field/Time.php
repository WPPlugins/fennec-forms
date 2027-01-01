<?php
/**
 * Time.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Time of day (stored as HH:MM, 24h).
 */
class Time extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'time';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Time', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field ): ?string {
		return preg_match( '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', (string) $value ) ? null : __( 'Please enter a valid time.', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function normalize( $value, array $field ) {
		return substr( (string) $value, 0, 5 );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		return $this->input( 'time', $field, $value, $ctx );
	}

	/**
	 * {@inheritDoc}
	 */
	public function format( $value, array $field ): string {
		$time = strtotime( '1970-01-01 ' . (string) $value . ':00' );
		return ( false !== $time && function_exists( 'date_i18n' ) ) ? (string) date_i18n( (string) get_option( 'time_format' ), $time ) : (string) $value;
	}
}
