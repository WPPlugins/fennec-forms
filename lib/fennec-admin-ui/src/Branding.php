<?php
/**
 * Presentation profile shared by independently installed suite plugins.
 *
 * @package Fennec\AdminUI
 */

declare(strict_types=1);
namespace Fennec\AdminUI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Optional name, logo and accent colour for the Fennec admin screens. */
final class Branding {
	public const OPTION = 'fennec_suite_branding';

	/** @return array<string, mixed> Sanitized presentation values. */
	public static function profile(): array {
		$value = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $value ) ? $value : array() );
	}

	/**
	 * Normalize both saved data and data read from storage.
	 *
	 * @param array<string, mixed> $value Input.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $value ): array {
		$accent = sanitize_hex_color( is_string( $value['accent'] ?? null ) ? $value['accent'] : '' );
		return array(
			'name'    => sanitize_text_field( is_string( $value['name'] ?? null ) ? substr( $value['name'], 0, 120 ) : '' ),
			'logo'    => is_scalar( $value['logo'] ?? null ) ? absint( $value['logo'] ) : 0,
			'accent'  => $accent ? $accent : '',
			'support' => esc_url_raw( is_string( $value['support'] ?? null ) ? $value['support'] : '', array( 'https', 'http' ) ),
		);
	}

	/** @return string Brand name, with a stable default. */
	public static function name(): string {
		$name = self::profile()['name'];
		return '' !== $name ? $name : 'Fennec Press';
	}

	/** @return string Local media image URL, or empty. */
	public static function logo(): string {
		$id = self::profile()['logo'];
		return $id && wp_attachment_is_image( $id ) ? (string) wp_get_attachment_image_url( $id, 'thumbnail' ) : '';
	}

	/**
	 * Choose the higher contrast text color using WCAG relative luminance.
	 *
	 * @param string $hex Sanitized hex color.
	 */
	public static function ink( string $hex ): string {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$rgb = array_map(
			static function ( string $pair ): float {
				$c = hexdec( $pair ) / 255;
				return $c <= 0.04045 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
			},
			str_split( $hex, 2 )
		);
		$l   = 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2];
		return ( $l + 0.05 ) / 0.05 >= 1.05 / ( $l + 0.05 ) ? '#000000' : '#ffffff';
	}
}
