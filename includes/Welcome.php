<?php
/**
 * First-run "Get started" panel on the Forms screen.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * No activation redirect (WordPress.org discourages it). Instead:
 *
 * - With no forms yet, the Forms screen's empty state is the Get started panel.
 * - After a fresh install (not an update, not a network-wide activation), the panel
 *   stays at the top of the Forms screen until a form is published or the user dismisses it.
 *
 * Only on the Fennec Forms screen; never an admin-wide notice.
 */
final class Welcome {

	/**
	 * Site option: 'pending' after a fresh single-site activation.
	 */
	public const OPTION = 'fennec_forms_welcome';

	/**
	 * User meta: set once the user dismisses the panel.
	 */
	public const META = 'fennec_forms_welcome_dismissed';

	public const NONCE = 'fennec_forms_welcome_nonce';

	public const ACTION = 'fennec_forms_dismiss_welcome';

	/**
	 * Starter templates offered in the panel, in order.
	 */
	public const TEMPLATES = array( 'contact', 'lead-form', 'event-registration', 'job-application' );

	/**
	 * Hook registrations.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'dismiss' ) );
	}

	/**
	 * Called on activation, before the schema version is recorded.
	 *
	 * @param bool $network_wide Network-wide activation on multisite.
	 */
	public static function on_activate( bool $network_wide ): void {
		if ( $network_wide || '' !== (string) get_option( 'fennec_forms_db_version', '' ) ) {
			return; // Network activations and reinstalls/updates of an existing install get no panel.
		}
		add_option( self::OPTION, 'pending', '', false );
	}

	/**
	 * Whether the dismissible panel shows above an existing forms list: until it
	 * is dismissed or a form is published.
	 */
	public static function pending_for_user(): bool {
		return 'pending' === get_option( self::OPTION, '' ) && ! get_user_meta( get_current_user_id(), self::META, true ) && array() === Forms_Repository::all( 'publish' );
	}

	/**
	 * The panel's templates (only those that exist), filterable by slug.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function templates(): array {
		/**
		 * Template slugs offered in the Get started panel.
		 *
		 * @param string[] $slugs Template slugs.
		 */
		$slugs = array_values( array_map( 'strval', (array) apply_filters( 'fennec_forms_welcome_templates', self::TEMPLATES ) ) );
		$by    = array();
		foreach ( Templates::all() as $template ) {
			$by[ $template['slug'] ] = $template;
		}
		$out = array();
		foreach ( $slugs as $slug ) {
			if ( isset( $by[ $slug ] ) ) {
				$out[] = $by[ $slug ];
			}
		}
		return $out;
	}

	/**
	 * Print the panel.
	 *
	 * @param bool $dismissible True above an existing forms list; false as the empty state.
	 */
	public static function render( bool $dismissible ): void {
		echo '<section class="fennec-welcome" aria-labelledby="fennec-welcome-title">';
		printf( '<h2 id="fennec-welcome-title">%s</h2>', esc_html__( 'Get started with Fennec Forms', 'fennec-forms' ) );
		printf( '<p class="fennec-welcome__lead">%s</p>', esc_html__( 'Start from a template. Every field, message and email can be changed afterwards.', 'fennec-forms' ) );

		echo '<ul class="fennec-welcome__templates">';
		foreach ( self::templates() as $template ) {
			printf(
				'<li><a class="fennec-welcome__template" href="%s"><strong>%s</strong><span>%s</span></a></li>',
				esc_url( add_query_arg( 'template', $template['slug'], Admin::builder_url() ) ),
				esc_html( $template['title'] ),
				esc_html( $template['description'] )
			);
		}
		echo '</ul>';
		printf(
			'<p class="fennec-welcome__more"><a href="%s">%s</a> <span aria-hidden="true">·</span> <a href="%s">%s</a></p>',
			esc_url( Admin::builder_url() ),
			esc_html__( 'See all templates', 'fennec-forms' ),
			esc_url( add_query_arg( 'template', 'blank', Admin::builder_url() ) ),
			esc_html__( 'Start from a blank form', 'fennec-forms' )
		);

		echo '<div class="fennec-welcome__steps">';
		printf(
			'<div><h3>%s</h3><p>%s</p></div>',
			esc_html__( 'Put it on a page', 'fennec-forms' ),
			wp_kses(
				sprintf(
					/* translators: %s: example shortcode */
					esc_html__( 'Publish the form, then add the Fennec Form block to any page or post, or paste its shortcode, such as %s. Each form\'s shortcode is listed on this screen.', 'fennec-forms' ),
					'<code>[fennec_form id="1"]</code>'
				),
				array( 'code' => array() )
			)
		);
		printf(
			'<div><h3>%s</h3><p>%s</p></div>',
			esc_html__( 'Read your entries', 'fennec-forms' ),
			wp_kses(
				sprintf(
					/* translators: %s: link to the Entries screen */
					esc_html__( 'Submissions are saved on this site under %s and emailed to you by default. Nothing is sent to Fennec Press.', 'fennec-forms' ),
					sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=fennec-forms-entries' ) ), esc_html__( 'Fennec Forms → Entries', 'fennec-forms' ) )
				),
				array( 'a' => array( 'href' => array() ) )
			)
		);
		printf(
			'<div><h3>%s</h3><p><a href="%s" target="_blank" rel="noopener">%s<span class="screen-reader-text"> %s</span></a></p></div>',
			esc_html__( 'Learn more', 'fennec-forms' ),
			esc_url( Plugin::docs_url() ),
			esc_html__( 'Read the Fennec Forms docs', 'fennec-forms' ),
			esc_html__( '(opens in a new tab)', 'fennec-forms' )
		);
		echo '</div>';

		if ( ! Plugin::pro_active() ) {
			printf(
				'<p class="fennec-welcome__pro">%s <a href="%s" target="_blank" rel="noopener">%s</a></p>',
				esc_html__( 'Everything above is free, with no limits on forms or entries. If you later need calculated fields, notification routing or webhook delivery logs, Fennec Forms Pro adds them.', 'fennec-forms' ),
				esc_url( Plugin::pro_url() ),
				esc_html__( 'About Pro', 'fennec-forms' )
			);
		}

		if ( $dismissible ) {
			printf( '<form method="post" action="%s" class="fennec-welcome__dismiss">', esc_url( admin_url( 'admin-post.php' ) ) );
			printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::ACTION ) );
			wp_nonce_field( self::ACTION, self::NONCE );
			printf( '<button type="submit" class="button-link">%s</button></form>', esc_html__( 'Dismiss this panel', 'fennec-forms' ) );
		}
		echo '</section>';
	}

	/**
	 * Hide the panel for the current user.
	 */
	public static function dismiss(): void {
		check_admin_referer( self::ACTION, self::NONCE );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), '', array( 'response' => 403 ) );
		}
		update_user_meta( get_current_user_id(), self::META, 1 );
		wp_safe_redirect( admin_url( 'admin.php?page=fennec-forms' ) );
		exit;
	}
}
