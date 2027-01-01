<?php
/**
 * Website / URL.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Website address. "example.com" is accepted and stored as https://example.com.
 */
class Url extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'url';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Website', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function group(): string {
		return 'contact';
	}

	/**
	 * {@inheritDoc}
	 */
	public function supports_placeholder(): bool {
		return true;
	}

	/**
	 * Like the text sanitizer, but keeps percent-encoded characters such as "%20".
	 *
	 * {@inheritDoc}
	 */
	public function sanitize( $raw, array $field ) {
		return self::limit( is_scalar( $raw ) ? wp_strip_all_tags( (string) $raw, true ) : '', self::MAX_SHORT );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field ): ?string {
		$url  = self::with_scheme( (string) $value );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		// No spaces, quotes or angle brackets, and a host name made of at least two labels.
		$ok = 0 === preg_match( '/[\s<>"]/', $url ) && 1 === preg_match( '/^[\p{L}\p{M}\p{N}_-]+(\.[\p{L}\p{M}\p{N}_-]+)+\.?$/u', $host );
		return $ok ? null : __( 'Please enter a valid web address.', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function normalize( $value, array $field ) {
		return esc_url_raw( self::with_scheme( (string) $value ), array( 'http', 'https' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		// type="url" would make browsers reject "example.com"; keep the URL keyboard, validate server-side.
		return $this->input( 'text', $field, $value, $ctx, ' autocomplete="url" inputmode="url" spellcheck="false"' );
	}

	/**
	 * @param string $value Input.
	 */
	private static function with_scheme( string $value ): string {
		return preg_match( '#^https?://#i', $value ) ? $value : 'https://' . ltrim( $value, '/' );
	}
}
