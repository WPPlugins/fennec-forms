<?php
/**
 * Multiple choice.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Radio buttons (single choice).
 */
class Radio extends Choice {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'radio';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Multiple choice', 'fennec-forms' );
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
	public function render( array $field, $value, array $ctx ): string {
		return self::choices( 'radio', $field, array_slice( $this->initial( $field, $value ), 0, 1 ), $ctx, $ctx['name'] );
	}

	/**
	 * Shared radio/checkbox list.
	 *
	 * @param string                $input_type radio|checkbox.
	 * @param array<string, mixed>  $field      Definition.
	 * @param string[]              $selected   Selected values.
	 * @param array<string, string> $ctx       Render context.
	 * @param string                $name       Input name.
	 */
	public static function choices( string $input_type, array $field, array $selected, array $ctx, string $name ): string {
		$html = '<div class="fennec-form__choices">';
		foreach ( (array) $field['options'] as $index => $option ) {
			$html .= sprintf(
				'<label class="fennec-form__choice"><input type="%s" name="%s" value="%s"%s%s%s> <span>%s</span></label>',
				esc_attr( $input_type ),
				esc_attr( $name ),
				esc_attr( $option ),
				0 === $index ? ' id="' . esc_attr( $ctx['id'] ) . '"' : '',
				in_array( $option, $selected, true ) ? ' checked' : '',
				'radio' === $input_type ? $ctx['required_attr'] : '',
				esc_html( $option )
			);
		}
		return $html . '</div>';
	}
}
