<?php
/**
 * Postal address.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * International postal address (free-text parts, browser autofill hints).
 */
class Address extends Composite {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'address';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Address', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function parts( array $field ): array {
		$part = static fn( string $label, string $autocomplete, bool $required, string $width ): array => array(
			'label'        => $label,
			'autocomplete' => $autocomplete,
			'required'     => $required,
			'width'        => $width,
		);
		return array(
			'line1'    => $part( __( 'Street address', 'fennec-forms' ), 'address-line1', true, 'full' ),
			'line2'    => $part( __( 'Apartment, suite, etc.', 'fennec-forms' ), 'address-line2', false, 'full' ),
			'city'     => $part( __( 'City', 'fennec-forms' ), 'address-level2', true, 'half' ),
			'region'   => $part( __( 'State / Province / Region', 'fennec-forms' ), 'address-level1', false, 'half' ),
			'postcode' => $part( __( 'Postal code', 'fennec-forms' ), 'postal-code', false, 'half' ),
			'country'  => $part( __( 'Country', 'fennec-forms' ), 'country-name', true, 'half' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function format( $value, array $field ): string {
		$v     = array_map( 'strval', (array) $value );
		$lines = array_filter(
			array(
				$v['line1'] ?? '',
				$v['line2'] ?? '',
				trim( implode( ' ', array_filter( array( trim( ( $v['city'] ?? '' ) . ( '' !== ( $v['region'] ?? '' ) ? ', ' . $v['region'] : '' ), ', ' ), $v['postcode'] ?? '' ), 'strlen' ) ) ),
				$v['country'] ?? '',
			),
			'strlen'
		);
		return implode( "\n", $lines );
	}
}
