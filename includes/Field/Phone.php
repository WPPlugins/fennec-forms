<?php
/**
 * Phone number.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Phone number (international-friendly; no country assumptions).
 */
class Phone extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'phone';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Phone', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function group(): string {
		return 'contact';
	}

	/**
	 * {@inheritDoc}
	 */
	public function supports_placeholder(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field ): ?string {
		$digits = preg_replace( '/\D/', '', (string) $value );
		$valid  = preg_match( '/^\+?[0-9\s().\-\/]+(?:\s*(?:x|ext\.?)\s*\d+)?$/i', (string) $value ) && strlen( (string) $digits ) >= 7 && strlen( (string) $digits ) <= 20;
		return $valid ? null : __( 'Please enter a valid phone number.', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		return $this->input( 'tel', $field, $value, $ctx, ' autocomplete="tel" inputmode="tel"' );
	}
}
