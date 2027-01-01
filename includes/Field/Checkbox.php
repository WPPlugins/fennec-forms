<?php
/**
 * Checkboxes.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checkboxes (any number of choices). Stored as a list in option order.
 */
class Checkbox extends Choice {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'checkbox';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Checkboxes', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function uses_fieldset(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize( $raw, array $field ) {
		$picked = array();
		foreach ( is_array( $raw ) ? $raw : array() as $choice ) {
			$picked[] = sanitize_text_field( (string) $choice );
		}
		return array_values( array_unique( $picked ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function normalize( $value, array $field ) {
		return array_values( array_intersect( (array) ( $field['options'] ?? array() ), (array) $value ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		return Radio::choices( 'checkbox', $field, $this->initial( $field, $value ), $ctx, $ctx['name'] . '[]' );
	}
}
