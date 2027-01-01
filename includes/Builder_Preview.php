<?php
/**
 * Front-end preview of a form for the builder's Preview tab.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders one form on the real front end (theme styles, real markup and scripts)
 * in a bare page the builder shows in an iframe. Drafts included; managers only.
 */
final class Builder_Preview {

	public const QUERY_VAR = 'fennec_forms_preview';

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		// After Submission_Handler (priority 1), so test submissions from the preview work normally.
		add_action( 'template_redirect', array( self::class, 'maybe_render' ), 5 );
	}

	/**
	 * Preview URL for a form (0 gives a template the app completes with the ID).
	 *
	 * @param int $form_id Form ID.
	 */
	public static function url( int $form_id ): string {
		return add_query_arg(
			array(
				self::QUERY_VAR => $form_id,
				'_wpnonce'      => wp_create_nonce( 'fennec_forms_preview' ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Output the preview page when requested.
	 */
	public static function maybe_render(): void {
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return; // Not a preview request.
		}
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'fennec_forms_preview' ) ) {
			wp_die( esc_html__( 'This preview link has expired. Reload the form builder and open the preview again.', 'fennec-forms' ), '', array( 'response' => 403 ) );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to preview this form.', 'fennec-forms' ), '', array( 'response' => 403 ) );
		}
		$form_id = absint( $_GET[ self::QUERY_VAR ] );
		if ( 0 === $form_id ) {
			return;
		}

		nocache_headers();
		show_admin_bar( false );
		add_filter( 'wp_robots', 'wp_robots_no_robots' );

		// Render first so the form's styles and scripts are enqueued before wp_head().
		$form = Renderer::render( $form_id );

		wp_register_style( 'fennec-forms-preview', false, array(), FENNEC_FORMS_VERSION );
		wp_enqueue_style( 'fennec-forms-preview' );
		wp_add_inline_style( 'fennec-forms-preview', 'html,body{margin:0!important;padding:0!important;background:#fff}body main.fennec-forms-preview{box-sizing:border-box;max-width:760px;margin:0 auto;padding:40px 24px 64px}body main.fennec-forms-preview .fennec-form{max-width:none}' );

		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
		<?php wp_head(); ?>
</head>
<body <?php body_class( 'fennec-forms-preview-page' ); ?>>
<main class="fennec-forms-preview wp-site-blocks">
		<?php echo wp_kses( $form, Renderer::allowed_html() ); ?>
</main>
		<?php wp_footer(); ?>
</body>
</html>
		<?php
		exit;
	}
}
