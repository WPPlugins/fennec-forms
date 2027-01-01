<?php
/**
 * Starter templates for new forms.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Templates are JSON files in templates/ (one per template):
 *
 *     { "slug", "title", "description", "icon", "order",
 *       "fields": [ field definitions ],
 *       "settings": { form settings, e.g. submit_label, success_message } }
 *
 * A field whose type is not registered is left out (a template added through the
 * filter below may use an add-on's types). Fields go through Fields::sanitize_definitions() like any saved form.
 */
final class Templates {

	/**
	 * All templates, sorted, with fields sanitized for the active field types.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function all(): array {
		$templates = array();
		foreach ( (array) glob( FENNEC_FORMS_PATH . 'templates/*.json' ) as $file ) {
			$data = wp_json_file_decode( (string) $file, array( 'associative' => true ) );
			if ( is_array( $data ) ) {
				$templates[] = $data;
			}
		}

		/**
		 * Starter templates offered on "Add New" (same shape as templates/*.json).
		 *
		 * @param list<array<string, mixed>> $templates Templates.
		 */
		$templates = (array) apply_filters( 'fennec_forms_templates', $templates );

		$out = array();
		foreach ( $templates as $template ) {
			$clean = is_array( $template ) ? self::prepare( $template ) : null;
			if ( null !== $clean ) {
				$out[] = $clean;
			}
		}
		usort( $out, static fn( array $a, array $b ): int => $a['order'] <=> $b['order'] );
		return $out;
	}

	/**
	 * Normalize one template; null when unusable.
	 *
	 * @param array<string, mixed> $template Raw template.
	 * @return array<string, mixed>|null
	 */
	public static function prepare( array $template ): ?array {
		$slug = sanitize_key( (string) ( $template['slug'] ?? '' ) );
		if ( '' === $slug ) {
			return null;
		}
		$fields = array();
		foreach ( (array) ( $template['fields'] ?? array() ) as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			if ( null === Field_Types::get( (string) ( $field['type'] ?? 'text' ) ) ) {
				continue;
			}
			$fields[] = $field;
		}

		$defaults = Forms_Repository::default_settings();
		$settings = array();
		foreach ( (array) ( $template['settings'] ?? array() ) as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( array_key_exists( $key, $defaults ) && is_scalar( $value ) ) {
				$settings[ $key ] = is_bool( $defaults[ $key ] ) ? (bool) $value : sanitize_textarea_field( (string) $value );
			}
		}

		return array(
			'slug'        => $slug,
			'title'       => sanitize_text_field( (string) ( $template['title'] ?? $slug ) ),
			'description' => sanitize_text_field( (string) ( $template['description'] ?? '' ) ),
			'icon'        => sanitize_key( (string) ( $template['icon'] ?? '' ) ),
			'order'       => (int) ( $template['order'] ?? 100 ),
			'fields'      => Fields::sanitize_definitions( $fields ),
			'settings'    => (object) $settings,
		);
	}
}
