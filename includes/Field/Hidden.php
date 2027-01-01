<?php
/**
 * Hidden field with dynamic defaults.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hidden value. The default (placeholder) may use tokens resolved at render time:
 * {page_url}, {page_title}, {referrer}, {user_email}, {user_id}, {query:param}.
 */
class Hidden extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'hidden';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Hidden', 'fennec-forms' );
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
	public function supports_placeholder(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		$current = is_scalar( $value ) && '' !== (string) $value ? (string) $value : self::resolve( (string) ( $field['placeholder'] ?? '' ) );
		return sprintf( '<input type="hidden" name="%s" value="%s">', esc_attr( $ctx['name'] ), esc_attr( $current ) );
	}

	/**
	 * Resolve dynamic default tokens.
	 *
	 * @param string $template Default value.
	 */
	public static function resolve( string $template ): string {
		if ( false === strpos( $template, '{' ) ) {
			return $template;
		}
		// Read-only prefill of a hidden field's default; nothing is stored or
		// changed here. Values are sanitized and length-limited, and sanitized
		// again by Hidden::sanitize() on submit.
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$map  = array(
			'{page_url}'   => function_exists( 'get_permalink' ) ? (string) get_permalink() : '',
			'{page_title}' => function_exists( 'get_the_title' ) ? wp_strip_all_tags( (string) get_the_title() ) : '',
			'{referrer}'   => function_exists( 'wp_get_raw_referer' ) ? esc_url_raw( (string) wp_get_raw_referer() ) : '',
			'{user_email}' => $user && $user->exists() ? (string) $user->user_email : '',
			'{user_id}'    => $user && $user->exists() ? (string) $user->ID : '',
		);
		$out  = strtr( $template, $map );
		if ( false === strpos( $out, '{query:' ) ) {
			return $out;
		}
		return (string) preg_replace_callback(
			'/\{query:([a-zA-Z0-9_\-]{1,64})\}/',
			static fn( array $m ): string => substr( self::query_value( $m[1] ), 0, 255 ),
			$out
		);
	}

	/**
	 * One query-string value of the current page. Only names that a form's own
	 * {query:NAME} tokens list are ever read.
	 *
	 * @param string $name Parameter name, from the form's token.
	 */
	private static function query_value( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public prefill from a link such as ?utm_source=; nothing is changed.
		return isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
	}
}
