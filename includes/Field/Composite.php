<?php
/**
 * Base for fields made of several labelled inputs (name, address).
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Value is part => string. "Required" means every required part is filled.
 */
abstract class Composite extends Type {

	/**
	 * Parts for this field: part => [label, autocomplete, required, width].
	 *
	 * @param array<string, mixed> $field Definition.
	 * @return array<string, array{label: string, autocomplete: string, required: bool, width: string}>
	 */
	abstract public function parts( array $field ): array;

	/**
	 * {@inheritDoc}
	 */
	public function group(): string {
		return 'contact';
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
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();
		foreach ( array_keys( $this->parts( $field ) ) as $part ) {
			$out[ $part ] = self::limit( is_scalar( $raw[ $part ] ?? null ) ? sanitize_text_field( (string) $raw[ $part ] ) : '', 200 );
		}
		return $out;
	}

	/**
	 * Missing required parts, when the field has any value at all.
	 *
	 * @param mixed                $value Sanitized value.
	 * @param array<string, mixed> $field Definition.
	 */
	public function validate( $value, array $field ): ?string {
		if ( empty( $field['required'] ) ) {
			return null;
		}
		foreach ( $this->parts( $field ) as $part => $spec ) {
			if ( $spec['required'] && '' === (string) ( $value[ $part ] ?? '' ) ) {
				/* translators: %s: part label, e.g. "City" */
				return sprintf( __( 'Please fill in %s.', 'fennec-forms' ), $spec['label'] );
			}
		}
		return null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		$html = '<div class="fennec-form__parts">';
		foreach ( $this->parts( $field ) as $part => $spec ) {
			$id    = $ctx['id'] . '-' . $part;
			$html .= sprintf(
				'<div class="fennec-form__part fennec-form__part--%s"><input type="text" id="%s" name="%s" value="%s" autocomplete="%s"%s><label class="fennec-form__sublabel" for="%s">%s</label></div>',
				esc_attr( $spec['width'] ),
				esc_attr( $id ),
				esc_attr( $ctx['name'] . '[' . $part . ']' ),
				esc_attr( (string) ( is_array( $value ) ? ( $value[ $part ] ?? '' ) : '' ) ),
				esc_attr( $spec['autocomplete'] ),
				$spec['required'] && ! empty( $field['required'] ) ? $ctx['required_attr'] : '',
				esc_attr( $id ),
				esc_html( $spec['label'] )
			);
		}
		return $html . '</div>';
	}
}
