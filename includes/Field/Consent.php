<?php
/**
 * Consent checkbox (GDPR, terms).
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One checkbox the visitor must tick (when required). Stores the exact text agreed to.
 */
class Consent extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'consent';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Consent', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function group(): string {
		return 'advanced';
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
	public function config_schema(): array {
		return array(
			'text' => array(
				'type'    => 'html',
				'label'   => __( 'Checkbox text (links allowed)', 'fennec-forms' ),
				'default' => __( 'I agree to the storage and handling of my data by this website.', 'fennec-forms' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize( $raw, array $field ) {
		return ! empty( $raw ) && '0' !== $raw ? 'yes' : '';
	}

	/**
	 * {@inheritDoc}
	 */
	public function normalize( $value, array $field ) {
		if ( 'yes' !== $value ) {
			return '';
		}
		$agreed = wp_strip_all_tags( (string) ( $field['config']['text'] ?? '' ) );
		return '' !== $agreed ? $agreed : 'yes';
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		return sprintf(
			'<label class="fennec-form__choice fennec-form__consent"><input type="checkbox" id="%s" name="%s" value="yes"%s%s> <span>%s</span></label>',
			esc_attr( $ctx['id'] ),
			esc_attr( $ctx['name'] ),
			'' !== (string) $value ? ' checked' : '',
			$ctx['required_attr'],
			wp_kses_post( (string) ( $field['config']['text'] ?? '' ) )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function format( $value, array $field ): string {
		return '' === (string) $value ? '' : sprintf( /* translators: %s: consent text */ __( 'Agreed: %s', 'fennec-forms' ), 'yes' === $value ? __( 'yes', 'fennec-forms' ) : (string) $value );
	}
}
