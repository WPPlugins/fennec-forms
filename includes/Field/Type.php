<?php
/**
 * Base class for field types.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A field type owns everything type-specific: builder settings, sanitizing and
 * validating submitted values, front-end markup, and display formatting.
 * Register more through the `fennec_forms_field_types` filter.
 */
abstract class Type {

	protected const MAX_SHORT = 1000;

	/**
	 * Machine name stored on the field definition.
	 */
	abstract public function key(): string;

	/**
	 * Name shown in the builder.
	 */
	abstract public function label(): string;

	/**
	 * Builder group: basic | choice | contact | layout | advanced.
	 */
	public function group(): string {
		return 'basic';
	}

	/**
	 * Whether the field collects a value (layout types do not).
	 */
	public function is_input(): bool {
		return true;
	}

	/**
	 * Whether the type uses an options list (select, radio, checkbox).
	 */
	public function has_options(): bool {
		return false;
	}

	/**
	 * Whether the builder shows the placeholder input.
	 */
	public function supports_placeholder(): bool {
		return false;
	}

	/**
	 * Whether the control is a group (rendered in a fieldset with a legend).
	 */
	public function uses_fieldset(): bool {
		return false;
	}

	/**
	 * Type-specific builder settings: name => [type: text|textarea|number|bool|select|html, label, default, choices?].
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function config_schema(): array {
		return array();
	}

	/**
	 * Sanitize type settings against config_schema().
	 *
	 * @param array<mixed> $raw Raw settings.
	 * @return array<string, mixed>
	 */
	public function sanitize_config( array $raw ): array {
		$out = array();
		foreach ( $this->config_schema() as $name => $spec ) {
			$value = $raw[ $name ] ?? $spec['default'] ?? '';
			switch ( $spec['type'] ) {
				case 'bool':
					$out[ $name ] = ! empty( $value );
					break;
				case 'number':
					$out[ $name ] = is_numeric( $value ) ? $value + 0 : ( $spec['default'] ?? '' );
					break;
				case 'select':
					$out[ $name ] = array_key_exists( (string) $value, $spec['choices'] ) ? (string) $value : (string) $spec['default'];
					break;
				case 'html':
					$out[ $name ] = wp_kses_post( (string) $value );
					break;
				case 'textarea':
					$out[ $name ] = sanitize_textarea_field( (string) $value );
					break;
				default:
					$out[ $name ] = sanitize_text_field( (string) $value );
			}
		}
		return $out;
	}

	/**
	 * Clean a submitted value (unslashed).
	 *
	 * @param mixed                $raw   Raw value.
	 * @param array<string, mixed> $field Definition.
	 * @return string|array<string, string>|list<string>
	 */
	public function sanitize( $raw, array $field ) {
		$value = is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '';
		$max   = (int) ( $field['config']['max_length'] ?? 0 );
		return self::limit( $value, $max > 0 ? $max : self::MAX_SHORT );
	}

	/**
	 * @param mixed $value Sanitized value.
	 */
	public function is_empty( $value ): bool {
		if ( is_array( $value ) ) {
			return '' === implode( '', array_map( 'strval', $value ) );
		}
		return '' === (string) $value;
	}

	/**
	 * Error message for a non-empty value, or null when valid.
	 *
	 * @param mixed                $value Sanitized value.
	 * @param array<string, mixed> $field Definition.
	 */
	public function validate( $value, array $field ): ?string {
		unset( $value, $field );
		return null;
	}

	/**
	 * Final stored form of a valid value (e.g. normalized email, URL).
	 *
	 * @param mixed                $value Sanitized, valid value.
	 * @param array<string, mixed> $field Definition.
	 * @return mixed
	 */
	public function normalize( $value, array $field ) {
		unset( $field );
		return $value;
	}

	/**
	 * Control markup (no label/legend; the renderer adds those).
	 *
	 * @param array<string, mixed>  $field Definition.
	 * @param mixed                 $value Current value (re-render after errors).
	 * @param array<string, string> $ctx  id, name, attrs (required/aria attribute string).
	 */
	abstract public function render( array $field, $value, array $ctx ): string;

	/**
	 * Human-readable value for entries, email, and CSV.
	 *
	 * @param mixed                $value Stored value.
	 * @param array<string, mixed> $field Definition.
	 */
	public function format( $value, array $field ): string {
		unset( $field );
		if ( is_array( $value ) ) {
			return implode( ', ', array_filter( array_map( 'strval', $value ), 'strlen' ) );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Value as HTML for the wp-admin entry screen (links, formatting).
	 *
	 * @param mixed                $value Stored value.
	 * @param array<string, mixed> $field Definition.
	 * @param array<string, mixed> $entry Entry.
	 */
	public function admin_html( $value, array $field, array $entry ): string {
		unset( $entry );
		return nl2br( esc_html( $this->format( $value, $field ) ) );
	}

	/**
	 * Whether the form needs multipart encoding for this type.
	 */
	public function needs_multipart(): bool {
		return false;
	}

	/**
	 * Shared single <input> markup.
	 *
	 * @param string                $input_type HTML input type.
	 * @param array<string, mixed>  $field      Definition.
	 * @param mixed                 $value      Value.
	 * @param array<string, string> $ctx       Render context.
	 * @param string                $extra      Extra attributes (pre-escaped).
	 */
	protected function input( string $input_type, array $field, $value, array $ctx, string $extra = '' ): string {
		$placeholder = '' !== (string) ( $field['placeholder'] ?? '' ) ? sprintf( ' placeholder="%s"', esc_attr( (string) $field['placeholder'] ) ) : '';
		return sprintf(
			'<input type="%s" id="%s" name="%s" value="%s"%s%s%s>',
			esc_attr( $input_type ),
			esc_attr( $ctx['id'] ),
			esc_attr( $ctx['name'] ),
			esc_attr( is_scalar( $value ) ? (string) $value : '' ),
			$ctx['attrs'],
			$placeholder,
			$extra
		);
	}

	/**
	 * @param string $value Value.
	 * @param int    $max   Max characters.
	 */
	protected static function limit( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}
}
