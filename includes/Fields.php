<?php
/**
 * Field definition sanitization, submission validation, and formatting.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Forms\Field\Type;

/**
 * Type-agnostic field logic; everything type-specific lives in Field\* classes
 * (see Field_Types). No database or output, so it is unit-testable.
 */
final class Fields {

	/**
	 * Definition keys this plugin owns. Anything else on a field was added by an
	 * extension (e.g. `conditions`) and is carried over on save if that
	 * extension is not active, so deactivating it never destroys its data.
	 */
	public const CORE_KEYS = array( 'key', 'type', 'label', 'required', 'placeholder', 'options', 'option_values', 'description', 'width', 'config' );

	public const WIDTHS = array( 'full', 'half', 'third' );

	/**
	 * Field settings that hold rich text (Html content, Consent text), kept with wp_kses_post().
	 */
	public const HTML_CONFIG_KEYS = array( 'content', 'text' );

	/**
	 * Registered type keys.
	 *
	 * @return list<string>
	 */
	public static function types(): array {
		return array_keys( Field_Types::all() );
	}

	/**
	 * @return array<string, string> type => human label.
	 */
	public static function labels(): array {
		return array_map( static fn( Type $type ): string => $type->label(), Field_Types::all() );
	}

	/**
	 * @param string $type Field type.
	 */
	public static function has_options( string $type ): bool {
		$handler = Field_Types::get( $type );
		return null !== $handler && $handler->has_options();
	}

	/**
	 * Type handler for a definition (unknown types fall back to text).
	 *
	 * @param array<string, mixed> $field Definition.
	 */
	public static function type( array $field ): Type {
		$key = (string) ( $field['type'] ?? 'text' );
		return Field_Types::get( $key ) ?? new Field\Inactive( $key );
	}

	/**
	 * Whether the field collects a value (layout fields do not).
	 *
	 * @param array<string, mixed> $field Definition.
	 */
	public static function is_input( array $field ): bool {
		return self::type( $field )->is_input();
	}

	/**
	 * Fields a new form starts with, so first use is a working contact form.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function starter_fields(): array {
		return self::sanitize_definitions(
			array(
				array(
					'type'     => 'name',
					'label'    => __( 'Name', 'fennec-forms' ),
					'required' => 1,
				),
				array(
					'type'     => 'email',
					'label'    => __( 'Email', 'fennec-forms' ),
					'required' => 1,
				),
				array(
					'type'     => 'textarea',
					'label'    => __( 'Message', 'fennec-forms' ),
					'required' => 1,
				),
			)
		);
	}

	/**
	 * First-pass sanitizer for field definitions read from a request, applied
	 * at the point of reading (before sanitize_definitions() validates each key).
	 * Callers read the request twice with core sanitizers:
	 * map_deep( ..., 'sanitize_textarea_field' ) for $raw and
	 * map_deep( ..., 'wp_kses_post' ) for $rich. The two rich-text settings (an
	 * HTML block's content and a consent text) take their value from $rich;
	 * every other value comes from $raw, sanitized again with
	 * sanitize_textarea_field() (which keeps the newlines between choice options).
	 *
	 * @param mixed $raw  Definitions (unslashed).
	 * @param mixed $rich The same definitions passed through wp_kses_post(); when
	 *                    omitted, rich-text settings are run through wp_kses_post() here.
	 * @return array<mixed>
	 */
	public static function clean_input( $raw, $rich = null ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$rich = is_array( $rich ) ? $rich : null;
		$out  = array();
		foreach ( $raw as $index => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$rich_field = null === $rich ? null : ( isset( $rich[ $index ] ) && is_array( $rich[ $index ] ) ? $rich[ $index ] : array() );
			$clean      = array();
			foreach ( $field as $key => $value ) {
				$name = sanitize_key( (string) $key );
				if ( 'config' === $name && is_array( $value ) ) {
					$rich_config    = null === $rich_field ? null : ( isset( $rich_field[ $key ] ) && is_array( $rich_field[ $key ] ) ? $rich_field[ $key ] : array() );
					$clean[ $name ] = self::clean_config_input( $value, $rich_config );
				} else {
					$clean[ $name ] = map_deep( $value, 'sanitize_textarea_field' );
				}
			}
			$out[] = $clean;
		}
		return $out;
	}

	/**
	 * Config input: flat (setting => value) or per type (type => setting => value).
	 *
	 * @param array<mixed>      $config Unslashed config.
	 * @param array<mixed>|null $rich   The same config passed through wp_kses_post(), or null.
	 * @return array<string, mixed>
	 */
	private static function clean_config_input( array $config, ?array $rich = null ): array {
		$out = array();
		foreach ( $config as $key => $value ) {
			$name = sanitize_key( (string) $key );
			if ( is_array( $value ) ) {
				$out[ $name ] = self::clean_config_input( $value, null === $rich ? null : ( isset( $rich[ $key ] ) && is_array( $rich[ $key ] ) ? $rich[ $key ] : array() ) );
			} elseif ( in_array( $name, self::HTML_CONFIG_KEYS, true ) ) {
				$out[ $name ] = null === $rich ? wp_kses_post( (string) $value ) : ( isset( $rich[ $key ] ) && is_scalar( $rich[ $key ] ) ? (string) $rich[ $key ] : '' );
			} else {
				$out[ $name ] = sanitize_textarea_field( (string) $value );
			}
		}
		return $out;
	}

	/**
	 * Normalize raw field definitions (admin form or ability input).
	 * Drops fields without a label, and choice fields without options.
	 * Extensions add their own keys via the `fennec_forms_sanitize_field` filter.
	 *
	 * @param array<mixed>               $raw      Unslashed raw definitions.
	 * @param list<array<string, mixed>> $previous Stored definitions (lets fields of an inactive add-on's type survive a re-save).
	 * @return list<array<string, mixed>>
	 */
	public static function sanitize_definitions( array $raw, array $previous = array() ): array {
		$out   = array();
		$used  = array();
		$known = array();
		foreach ( $previous as $stored ) {
			$known[ (string) ( $stored['key'] ?? '' ) ] = (string) ( $stored['type'] ?? '' );
		}

		foreach ( $raw as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$type    = isset( $field['type'] ) ? sanitize_key( (string) $field['type'] ) : 'text';
			$handler = Field_Types::get( $type );
			if ( null === $handler ) {
				// An inactive add-on's field keeps its type (no data loss); anything else unknown becomes text.
				$stored_key = isset( $field['key'] ) ? sanitize_key( (string) $field['key'] ) : '';
				$inactive   = '' !== $type && '' !== $stored_key && ( $known[ $stored_key ] ?? '' ) === $type;
				$type       = $inactive ? $type : 'text';
				$handler    = $inactive ? new Field\Inactive( $type ) : Field_Types::get( 'text' );
			}

			$label = isset( $field['label'] ) ? sanitize_text_field( (string) $field['label'] ) : '';
			if ( '' === $label ) {
				continue;
			}

			$options       = array();
			$option_values = array();
			if ( $handler->has_options() && isset( $field['options'] ) ) {
				$lines = is_array( $field['options'] )
					? $field['options']
					: preg_split( '/\r\n|\r|\n/', (string) $field['options'] );
				foreach ( (array) $lines as $line ) {
					// "Label | value": visitors see and entries store the label; the value feeds logic and calculations.
					$parts        = explode( '|', (string) $line, 2 );
					$option_label = sanitize_text_field( $parts[0] );
					if ( '' === $option_label || in_array( $option_label, $options, true ) ) {
						continue;
					}
					$options[] = $option_label;
					if ( isset( $parts[1] ) && '' !== sanitize_text_field( $parts[1] ) ) {
						$option_values[ $option_label ] = sanitize_text_field( $parts[1] );
					}
				}
				$option_values = array() === $option_values ? array() : array_intersect_key( $option_values, array_flip( $options ) );
			}
			if ( $handler->has_options() && array() === $options ) {
				continue;
			}

			$key = isset( $field['key'] ) ? sanitize_key( (string) $field['key'] ) : '';
			if ( '' === $key ) {
				$key = sanitize_key( str_replace( array( ' ', '-' ), '_', strtolower( $label ) ) );
			}
			if ( '' === $key ) {
				$key = 'field';
			}
			$base   = $key;
			$suffix = 2;
			while ( isset( $used[ $key ] ) ) {
				$key = $base . '_' . $suffix;
				++$suffix;
			}
			$earlier      = array_map( 'strval', array_keys( $used ) ); // PHP turns a key like "2024" into an integer.
			$used[ $key ] = true;

			// Builder posts config per type (config[type][setting]) so switching type never mixes settings.
			$raw_config = is_array( $field['config'] ?? null ) ? $field['config'] : array();
			if ( isset( $raw_config[ $type ] ) && is_array( $raw_config[ $type ] ) ) {
				$raw_config = $raw_config[ $type ];
			}
			$width = isset( $field['width'] ) ? sanitize_key( (string) $field['width'] ) : 'full';

			$clean = array(
				'key'           => $key,
				'type'          => $type,
				'label'         => $label,
				'required'      => $handler->is_input() && 'hidden' !== $type && ! empty( $field['required'] ),
				'placeholder'   => isset( $field['placeholder'] ) ? sanitize_text_field( (string) $field['placeholder'] ) : '',
				'options'       => $options,
				'option_values' => $option_values,
				'description'   => isset( $field['description'] ) ? sanitize_textarea_field( (string) $field['description'] ) : '',
				'width'         => in_array( $width, self::WIDTHS, true ) && ! in_array( $type, array( 'page_break', 'hidden' ), true ) ? $width : 'full',
				'config'        => $handler->sanitize_config( $raw_config ),
			);

			/**
			 * Add extension data to a sanitized field definition.
			 *
			 * @param array<string, mixed> $clean   Sanitized core definition.
			 * @param array<string, mixed> $field   Raw (unslashed) input for this field.
			 * @param string[]             $earlier Keys of the fields above this one.
			 */
			$out[] = (array) apply_filters( 'fennec_forms_sanitize_field', $clean, $field, $earlier );
		}

		return $out;
	}

	/**
	 * Validate and sanitize a submission against field definitions.
	 * Fields an extension reports as hidden (`fennec_forms_field_visible`, e.g.
	 * conditional logic) and layout fields are skipped: never required, never stored.
	 *
	 * @param list<array<string, mixed>> $fields Sanitized definitions.
	 * @param array<mixed>               $input  Unslashed submitted values keyed by field key.
	 * @return array{values: array<string, mixed>, errors: array<string, string>}
	 */
	public static function validate_submission( array $fields, array $input ): array {
		$values = array();
		$errors = array();

		foreach ( $fields as $field ) {
			$handler = self::type( $field );
			if ( ! $handler->is_input() ) {
				continue;
			}

			/**
			 * Whether a field takes part in this submission.
			 *
			 * @param bool                 $visible Default true.
			 * @param array<string, mixed> $field   Field definition.
			 * @param array<string, mixed> $values  Values of the visible fields above it.
			 */
			if ( ! apply_filters( 'fennec_forms_field_visible', true, $field, $values ) ) {
				continue;
			}

			$key   = (string) $field['key'];
			$value = $handler->sanitize( $input[ $key ] ?? null, $field );

			if ( $handler->is_empty( $value ) ) {
				$values[ $key ] = $value;
				if ( ! empty( $field['required'] ) ) {
					$errors[ $key ] = __( 'This field is required.', 'fennec-forms' );
				}
				continue;
			}

			$error = $handler->validate( $value, $field );
			if ( null !== $error ) {
				$values[ $key ] = $value;
				$errors[ $key ] = $error;
				continue;
			}
			$values[ $key ] = $handler->normalize( $value, $field );
		}

		/**
		 * Final submitted values, once every field is processed (e.g. computed fields).
		 *
		 * @param array<string, mixed>       $values Sanitized values of visible fields.
		 * @param list<array<string, mixed>> $fields Definitions.
		 */
		$values = (array) apply_filters( 'fennec_forms_submission_values', $values, $fields );

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Value behind a choice option ("Label | value"), or the label when none is set.
	 *
	 * @param array<string, mixed> $field Definition.
	 * @param string               $label Option label.
	 */
	public static function option_value( array $field, string $label ): string {
		return (string) ( $field['option_values'][ $label ] ?? $label );
	}

	/**
	 * Carry extension data (non-core keys) over from the stored version of each
	 * field, by key, wherever the new definition does not set it. Stored data was
	 * sanitized by the extension when it was saved.
	 *
	 * @param list<array<string, mixed>> $fields   New definitions.
	 * @param list<array<string, mixed>> $previous Stored definitions.
	 * @return list<array<string, mixed>>
	 */
	public static function carry_extension_data( array $fields, array $previous ): array {
		$by_key = array();
		foreach ( $previous as $field ) {
			$by_key[ (string) ( $field['key'] ?? '' ) ] = array_diff_key( $field, array_flip( self::CORE_KEYS ) );
		}
		foreach ( $fields as $index => $field ) {
			$fields[ $index ] = $field + ( $by_key[ $field['key'] ] ?? array() );
		}
		return $fields;
	}

	/**
	 * Human-readable value of a field, via its type.
	 *
	 * @param array<string, mixed> $field Definition.
	 * @param mixed                $value Stored value.
	 */
	public static function format( array $field, $value ): string {
		return self::type( $field )->format( $value, $field );
	}

	/**
	 * Flatten a value of unknown type (e.g. data of a since-removed field).
	 *
	 * @param mixed $value Stored value.
	 */
	public static function format_value( $value ): string {
		if ( is_array( $value ) ) {
			return implode( ', ', array_filter( array_map( static fn( $v ): string => is_scalar( $v ) ? (string) $v : '', $value ), 'strlen' ) );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A stored text value for output that is not HTML (email, CSV, webhooks):
	 * WordPress's text sanitizers store a lone "<" as "&lt;".
	 *
	 * @param string $value Stored text.
	 */
	public static function plain( string $value ): string {
		return str_replace( '&lt;', '<', $value );
	}

	/**
	 * Neutralize spreadsheet formula injection in exported cells.
	 *
	 * @param string $cell Cell value.
	 */
	public static function csv_safe( string $cell ): string {
		if ( 1 === preg_match( '/^\+\d+(?: \d+)+$/D', $cell ) ) {
			return $cell; // A phone number written "+44 20 7946 0958" is not a formula.
		}
		if ( '' !== $cell && in_array( $cell[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $cell;
		}
		return $cell;
	}
}
