<?php
/**
 * Dropdown.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dropdown (single choice).
 */
class Select extends Choice {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'select';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Dropdown', 'fennec-forms' );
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
	public function render( array $field, $value, array $ctx ): string {
		$current = (string) ( $this->initial( $field, $value )[0] ?? '' );
		$html    = sprintf(
			'<select id="%s" name="%s"%s><option value="">%s</option>',
			esc_attr( $ctx['id'] ),
			esc_attr( $ctx['name'] ),
			$ctx['attrs'],
			esc_html( '' !== (string) ( $field['placeholder'] ?? '' ) ? (string) $field['placeholder'] : __( '— Select —', 'fennec-forms' ) )
		);
		foreach ( (array) $field['options'] as $option ) {
			$html .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $option ), selected( $current, $option, false ), esc_html( $option ) );
		}
		return $html . '</select>';
	}
}
