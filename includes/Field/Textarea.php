<?php
/**
 * Paragraph text.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Multi-line text.
 */
class Textarea extends Type {

	private const MAX_LONG = 20000;

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'textarea';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Paragraph text', 'fennec-forms' );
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
	public function config_schema(): array {
		return array(
			'max_length' => array(
				'type'    => 'number',
				'label'   => __( 'Maximum characters', 'fennec-forms' ),
				'default' => '',
			),
			'rows'       => array(
				'type'    => 'number',
				'label'   => __( 'Visible rows', 'fennec-forms' ),
				'default' => 5,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize( $raw, array $field ) {
		$max = (int) ( $field['config']['max_length'] ?? 0 );
		return self::limit( is_scalar( $raw ) ? sanitize_textarea_field( (string) $raw ) : '', $max > 0 ? min( $max, self::MAX_LONG ) : self::MAX_LONG );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		$max         = (int) ( $field['config']['max_length'] ?? 0 );
		$placeholder = '' !== (string) ( $field['placeholder'] ?? '' ) ? sprintf( ' placeholder="%s"', esc_attr( (string) $field['placeholder'] ) ) : '';
		return sprintf(
			'<textarea id="%s" name="%s" rows="%d"%s%s%s>%s</textarea>',
			esc_attr( $ctx['id'] ),
			esc_attr( $ctx['name'] ),
			max( 2, (int) ( $field['config']['rows'] ?? 5 ) ),
			$ctx['attrs'],
			$placeholder,
			$max > 0 ? sprintf( ' maxlength="%d"', $max ) : '',
			esc_textarea( is_scalar( $value ) ? (string) $value : '' )
		);
	}
}
