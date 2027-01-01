<?php
/**
 * Section heading.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Heading (the field label) with optional intro text (the description).
 */
class Section extends Layout {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'section';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Section heading', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		return sprintf( '<h3 class="fennec-form__section-title" id="%s">%s</h3>', esc_attr( $ctx['id'] ), esc_html( (string) $field['label'] ) );
	}
}
