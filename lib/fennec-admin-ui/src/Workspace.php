<?php
/**
 * Shared WordPress-native workspace presentation.
 *
 * @package Fennec\AdminUI
 */

declare(strict_types=1);
namespace Fennec\AdminUI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Enhances existing screens without changing their forms or authorization. */
final class Workspace {
	/** @var string Current product label. */
	private static string $product = '';
	/** @var string Bundled mark URL. */
	private static string $mark = '';
	/** @var string Translated help label from the owning plugin. */
	private static string $help = '';

	/**
	 * Load shared styles on the owning plugin's screens only.
	 *
	 * @param string $url Plugin URL.
	 * @param string $path Plugin directory.
	 * @param string $product Human-readable product label.
	 * @param string $help Translated help label.
	 */
	public static function enqueue( string $url, string $path, string $product, string $help ): void {
		Assets::register( $url . 'lib/fennec-admin-ui/', $path . 'lib/fennec-admin-ui/' );
		wp_enqueue_style( Assets::HANDLE );
		if ( '' !== self::$product ) {
			return;
		}
		self::$product = $product;
		self::$help    = $help;
		self::$mark    = $url . 'lib/fennec-admin-ui/src/mark.svg';
		add_filter( 'admin_body_class', static fn( string $classes ): string => $classes . ' fui-workspace fui-screen' );
		add_action( 'in_admin_header', array( self::class, 'header' ) );
		$profile = Branding::profile();
		$accent  = $profile['accent'] ? sanitize_hex_color( (string) $profile['accent'] ) : '';
		$ink     = $accent ? sanitize_hex_color( (string) Branding::ink( $accent ) ) : '';
		if ( $accent && $ink ) {
			$css = sprintf( '.fui-workspace,.fui-workspace .fui{--fui-gold:%1$s;--fui-brand-ink:%2$s;--fui-gold-light:%1$s;--fui-gold-dark:%1$s}', $accent, $ink );
			wp_add_inline_style( Assets::HANDLE, $css );
		}
		wp_add_inline_script(
			Assets::HANDLE,
			'window.fennecBrand = ' . wp_json_encode(
				array(
					'name'   => Branding::name(),
					'logo'   => esc_url_raw( (string) Branding::logo() ),
					'custom' => '' !== $profile['name'] || 0 !== $profile['logo'],
				)
			) . ';',
			'before'
		);
	}

	/** Render brand identity and a contextual help destination. */
	public static function header(): void {
		$profile = Branding::profile();
		$logo    = Branding::logo();
		echo '<div class="fui-workspace-brand">';
		if ( $logo || '' === $profile['name'] ) {
			printf( '<img src="%s" alt="" width="40" height="36">', esc_url( $logo ? $logo : self::$mark ) );
		}
		printf( '<div><span class="fui-workspace-brand__name">%s</span><span class="fui-workspace-brand__product">%s</span></div>', esc_html( Branding::name() ), esc_html( self::$product ) );
		if ( $profile['support'] ) {
			printf( '<a href="%s" class="button">%s</a>', esc_url( $profile['support'] ), esc_html( self::$help ) );
		}
		echo '</div>';
	}
}
