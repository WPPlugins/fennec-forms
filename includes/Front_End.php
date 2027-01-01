<?php
/**
 * Shortcode and block registration.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public embedding surfaces.
 */
final class Front_End {

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		add_shortcode( 'fennec_form', array( self::class, 'shortcode' ) );
		add_action( 'init', array( self::class, 'register_block' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_data' ) );
	}

	/**
	 * @param array<string, string>|string $atts Shortcode attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'id' => '0' ), $atts, 'fennec_form' );
		return Renderer::output( absint( $atts['id'] ) );
	}

	/**
	 * Register the dynamic fennec/form block, with the form's own styles in the editor.
	 */
	public static function register_block(): void {
		wp_register_style( 'fennec-forms-front', FENNEC_FORMS_URL . 'assets/css/front.css', array(), FENNEC_FORMS_VERSION );
		register_block_type(
			FENNEC_FORMS_PATH . 'blocks/form',
			array(
				'editor_style_handles' => array( 'fennec-forms-front' ),
				'render_callback'      => static function ( array $attributes ): string {
					return Renderer::output( absint( $attributes['formId'] ?? 0 ) );
				},
			)
		);
	}

	/**
	 * Give the block editor the list of forms to choose from: published ones, and
	 * drafts for administrators (who can see a draft on the page).
	 */
	public static function editor_data(): void {
		$forms = array_map(
			static function ( array $form ): array {
				return array(
					'id'     => $form['id'],
					'title'  => $form['title'],
					'status' => $form['status'],
				);
			},
			Forms_Repository::all( current_user_can( 'manage_options' ) ? '' : 'publish' )
		);

		wp_add_inline_script(
			generate_block_asset_handle( 'fennec/form', 'editorScript' ),
			'window.fennecFormsList = ' . wp_json_encode( $forms ) . ';' .
			'window.fennecFormsAdminUrl = ' . wp_json_encode( admin_url( 'admin.php?page=fennec-forms&action=edit' ) ) . ';',
			'before'
		);
	}
}
