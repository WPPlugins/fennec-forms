<?php
/**
 * The form builder app (React, on WordPress's own components).
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\AdminUI\Assets as UI_Assets;

/**
 * Serves the builder screen, its data, and two helpers it calls:
 *
 * - Saving posts the same `fields[...]` / `settings[...]` payload to
 *   admin-post.php?action=fennec_forms_save as the classic builder, so it is
 *   sanitized by Fields::sanitize_definitions() and `fennec_forms_sanitize_settings`
 *   exactly as before. With an `X-Fennec-Builder: json` header, the redirect that
 *   ends a successful save is answered with JSON instead (see json_save_response()).
 * - `wp_ajax_fennec_forms_builder_render` renders field controls server-side for
 *   types the app has no live preview for (add-on types), using each type's render().
 *
 * The classic server-rendered builder stays reachable with &classic=1.
 */
final class Admin_Builder {

	public const SCRIPT = 'fennec-forms-builder-app';

	/**
	 * Server-rendered settings sections from extensions that have no builder UI of their own yet.
	 *
	 * @var string
	 */
	private static string $legacy = '';

	/**
	 * Hook registrations.
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ), 15 );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		add_filter( 'wp_redirect', array( self::class, 'json_save_response' ) );
		add_action( 'wp_ajax_fennec_forms_builder_render', array( self::class, 'ajax_render' ) );
		Builder_Preview::register();
	}

	/**
	 * Whether the new builder handles builder requests (false: classic builder).
	 */
	public static function enabled(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
		$classic = isset( $_GET['classic'] ) && is_string( $_GET['classic'] ) ? sanitize_key( wp_unslash( $_GET['classic'] ) ) : '';
		if ( '1' === $classic ) {
			return false;
		}
		/**
		 * Use the new form builder (default) or the classic server-rendered one.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'fennec_forms_new_builder', true );
	}

	/**
	 * Whether the current admin request is the builder screen.
	 */
	private static function is_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
		$action = isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		return 'fennec-forms' === $page && 'edit' === $action && self::enabled();
	}

	/**
	 * @param string $classes Admin body classes.
	 */
	public static function body_class( string $classes ): string {
		return self::is_request() ? $classes . ' fui-screen fennec-forms-builder-screen ' : $classes;
	}

	/**
	 * URL and path of the bundled Fennec admin UI kit (lib/, like the toolkit).
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function kit(): array {
		return array( FENNEC_FORMS_URL . 'lib/fennec-admin-ui/', FENNEC_FORMS_PATH . 'lib/fennec-admin-ui/' );
	}

	/**
	 * @param string $hook Current admin hook.
	 */
	public static function assets( string $hook ): void {
		if ( 'toplevel_page_fennec-forms' !== $hook || ! self::is_request() ) {
			return;
		}
		// The classic builder's scripts (and the extension scripts that follow them) are not needed here.
		wp_dequeue_script( 'fennec-forms-builder' );

		list( $kit_url, $kit_path ) = self::kit();
		UI_Assets::register( $kit_url, $kit_path );
		$asset = UI_Assets::asset( FENNEC_FORMS_PATH . 'assets/builder/build/index.asset.json' );
		if ( null === $asset || ! wp_script_is( UI_Assets::HANDLE, 'registered' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
		$id   = isset( $_GET['form'] ) && is_string( $_GET['form'] ) ? absint( wp_unslash( $_GET['form'] ) ) : 0;
		$form = $id ? Forms_Repository::find( $id ) : null;

		wp_enqueue_style( 'fennec-forms-front', FENNEC_FORMS_URL . 'assets/css/front.css', array(), FENNEC_FORMS_VERSION );
		wp_register_script( self::SCRIPT, FENNEC_FORMS_URL . 'assets/builder/build/index.js', array_merge( $asset['dependencies'], array( UI_Assets::HANDLE ) ), $asset['version'], true );
		wp_set_script_translations( self::SCRIPT, 'fennec-forms' );
		wp_set_script_translations( UI_Assets::HANDLE, 'fennec-forms' );
		wp_register_style( self::SCRIPT, FENNEC_FORMS_URL . 'assets/builder/build/index.css', array( UI_Assets::HANDLE, 'fennec-forms-front' ), $asset['version'] );
		wp_style_add_data( self::SCRIPT, 'rtl', 'replace' );
		wp_enqueue_script( self::SCRIPT );
		wp_enqueue_style( self::SCRIPT );

		/**
		 * Enqueue builder extensions (scripts that add inspector panels, settings tabs,
		 * or field previews through the `fennecForms.builder.*` JS filters; depend on
		 * the `fennec-forms-builder-app` script). An extension that brings its own UI
		 * should also remove its classic `fennec_forms_builder_settings` callback here.
		 *
		 * @param array<string, mixed>|null $form Form being edited, null when new.
		 */
		do_action( 'fennec_forms_builder_enqueue', $form );

		self::$legacy = self::legacy_settings( $form );
		wp_add_inline_script( self::SCRIPT, 'window.fennecFormsBuilderData = ' . wp_json_encode( self::bootstrap( $form ) ) . ';', 'before' );
	}

	/**
	 * Output of classic `fennec_forms_builder_settings` callbacks that have no
	 * builder UI yet (hosted in an "Add-ons" settings tab; their inputs are saved
	 * with the form). Core webhooks have native UI, so they are left out.
	 *
	 * @param array<string, mixed>|null $form Form.
	 */
	private static function legacy_settings( ?array $form ): string {
		$settings = $form['settings'] ?? Forms_Repository::default_settings();
		$removed  = remove_action( 'fennec_forms_builder_settings', array( Webhooks::class, 'builder_settings' ) );
		ob_start();
		do_action( 'fennec_forms_builder_settings', $settings );
		$html = trim( (string) ob_get_clean() );
		if ( $removed ) {
			add_action( 'fennec_forms_builder_settings', array( Webhooks::class, 'builder_settings' ) );
		}
		if ( '' === $html ) {
			return '';
		}
		ob_start();
		do_action( 'fennec_forms_builder_templates', $form );
		return $html . (string) ob_get_clean();
	}

	/**
	 * Everything the app needs to start.
	 *
	 * @param array<string, mixed>|null $form Form being edited, null when new.
	 * @return array<string, mixed>
	 */
	public static function bootstrap( ?array $form ): array {
		$id       = $form ? (int) $form['id'] : 0;
		$captcha  = Captcha::settings();
		$provider = '' !== $captcha['provider'] ? Captcha::providers()[ $captcha['provider'] ]['label'] : '';

		return array(
			'form'       => $form ? self::client_form( $form ) : null,
			'types'      => self::type_meta(),
			'groups'     => self::groups(),
			'operators'  => Conditions::labels(),
			'valueless'  => array( 'empty', 'not_empty' ),
			'widths'     => array(
				'full'  => __( 'Full', 'fennec-forms' ),
				'half'  => __( 'Half', 'fennec-forms' ),
				'third' => __( 'Third', 'fennec-forms' ),
			),
			'defaults'   => array(
				'settings' => Forms_Repository::default_settings(),
				'fields'   => Fields::starter_fields(),
			),
			'templates'  => Templates::all(),
			'mergeTags'  => Merge_Tags::available( array( 'fields' => array() ) ),
			'captcha'    => $provider,
			'adminEmail' => (string) get_option( 'admin_email' ),
			'uploads'    => array(
				'maxBytes' => Field\File::server_limit(),
				'problem'  => '' === Uploads::status() ? '' : Uploads::status_message( Uploads::status() ),
			),
			'hasLegacy'  => '' !== self::$legacy,
			'proActive'  => Plugin::pro_active(),
			'proUrl'     => Plugin::pro_url(),
			'canvas'     => array( 'accent' => self::theme_accent() ),
			'nonces'     => array(
				'save'   => wp_create_nonce( 'fennec_forms_save_' . $id ),
				'render' => wp_create_nonce( 'fennec_forms_builder' ),
			),
			'urls'       => array(
				'adminPost' => admin_url( 'admin-post.php' ),
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'forms'     => admin_url( 'admin.php?page=fennec-forms' ),
				'builder'   => Admin::builder_url(),
				'entries'   => admin_url( 'admin.php?page=fennec-forms-entries' ),
				'settings'  => admin_url( 'admin.php?page=fennec-forms-settings' ),
				'classic'   => add_query_arg( 'classic', '1', Admin::builder_url( $id ) ),
				'preview'   => Builder_Preview::url( 0 ),
			),
		);
	}

	/**
	 * The parts of a stored form the app edits.
	 *
	 * @param array<string, mixed> $form Form.
	 * @return array<string, mixed>
	 */
	public static function client_form( array $form ): array {
		return array(
			'id'       => (int) $form['id'],
			'title'    => (string) $form['title'],
			'status'   => (string) $form['status'],
			'fields'   => array_values( (array) $form['fields'] ),
			'settings' => (object) $form['settings'],
		);
	}

	/**
	 * Registry-driven type metadata: the palette and inspector are built from this,
	 * so any registered type (including add-on types) gets both automatically.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function type_meta(): array {
		$descriptions = array(
			'text'       => __( 'One line: names, titles, short answers.', 'fennec-forms' ),
			'textarea'   => __( 'Several lines: messages, comments, details.', 'fennec-forms' ),
			'email'      => __( 'Validated email address.', 'fennec-forms' ),
			'number'     => __( 'Numbers with optional min, max, and step.', 'fennec-forms' ),
			'phone'      => __( 'Phone number with a phone keypad on mobile.', 'fennec-forms' ),
			'url'        => __( 'Web address; "example.com" is accepted.', 'fennec-forms' ),
			'date'       => __( 'Date picker with optional earliest and latest dates.', 'fennec-forms' ),
			'time'       => __( 'Time of day.', 'fennec-forms' ),
			'name'       => __( 'First and last name, or one full-name box.', 'fennec-forms' ),
			'address'    => __( 'Street, city, region, postal code, country.', 'fennec-forms' ),
			'select'     => __( 'Pick one from a dropdown list.', 'fennec-forms' ),
			'radio'      => __( 'Pick one from visible options.', 'fennec-forms' ),
			'checkbox'   => __( 'Pick any number of options.', 'fennec-forms' ),
			'file'       => __( 'Upload documents or images, stored privately.', 'fennec-forms' ),
			'consent'    => __( 'A required "I agree" checkbox with links.', 'fennec-forms' ),
			'hidden'     => __( 'Captures page URL, UTM tags, or a fixed value.', 'fennec-forms' ),
			'section'    => __( 'A heading that groups the fields below it.', 'fennec-forms' ),
			'html'       => __( 'Text, links, or instructions between fields.', 'fennec-forms' ),
			'page_break' => __( 'Starts a new step (multi-step form).', 'fennec-forms' ),
		);
		$meta         = array();
		foreach ( Field_Types::all() as $key => $type ) {
			$entry = array(
				'key'          => $key,
				'label'        => $type->label(),
				'group'        => $type->group(),
				'description'  => $descriptions[ $key ] ?? '',
				'input'        => $type->is_input(),
				'options'      => $type->has_options(),
				'placeholder'  => $type->supports_placeholder(),
				'requirable'   => $type->is_input() && 'hidden' !== $key,
				'fieldset'     => $type->uses_fieldset(),
				'logic'        => ! in_array( $key, array( 'hidden', 'page_break' ), true ),
				'widths'       => ! in_array( $key, array( 'hidden', 'page_break' ), true ),
				'configSchema' => (object) $type->config_schema(),
				'icon'         => '',
			);
			/**
			 * Builder metadata for one field type (e.g. add 'icon' — a Dashicons name
			 * like 'dashicons-calculator' — or a 'description' for the palette).
			 *
			 * @param array<string, mixed>     $entry Metadata.
			 * @param \Fennec\Forms\Field\Type $type  Type.
			 */
			$meta[ $key ] = (array) apply_filters( 'fennec_forms_builder_type_meta', $entry, $type );
		}
		return $meta;
	}

	/**
	 * Palette groups in order; groups used by add-on types are appended.
	 *
	 * @return array<string, string>
	 */
	public static function groups(): array {
		$groups = Field_Types::groups();
		foreach ( Field_Types::all() as $type ) {
			if ( ! isset( $groups[ $type->group() ] ) ) {
				$groups[ $type->group() ] = ucwords( str_replace( array( '-', '_' ), ' ', $type->group() ) );
			}
		}
		/**
		 * Builder palette groups (key => label), in display order.
		 *
		 * @param array<string, string> $groups Groups.
		 */
		return (array) apply_filters( 'fennec_forms_builder_groups', $groups );
	}

	/**
	 * The theme's primary color, so the canvas previews controls the way the front end will.
	 */
	private static function theme_accent(): string {
		if ( ! function_exists( 'wp_get_global_settings' ) ) {
			return '';
		}
		$palette = (array) wp_get_global_settings( array( 'color', 'palette', 'theme' ) );
		foreach ( $palette as $color ) {
			if ( is_array( $color ) && in_array( $color['slug'] ?? '', array( 'primary', 'accent', 'contrast' ), true ) ) {
				$hex = sanitize_hex_color( (string) ( $color['color'] ?? '' ) );
				if ( $hex ) {
					return $hex;
				}
			}
		}
		return '';
	}

	/**
	 * Builder screen markup: the app root plus a nonce for the classic save path.
	 *
	 * @param int $id Form ID (0 = new).
	 */
	public static function render( int $id ): void {
		$form = $id ? Forms_Repository::find( $id ) : null;
		if ( $id && ! $form ) {
			wp_die( esc_html__( 'Form not found.', 'fennec-forms' ) );
		}
		echo '<div class="wrap fennec-forms-builder-wrap">';
		printf( '<h1 class="screen-reader-text">%s</h1>', $id ? esc_html__( 'Edit Form', 'fennec-forms' ) : esc_html__( 'New Form', 'fennec-forms' ) );
		echo '<form id="fennec-builder-nonce" hidden>';
		wp_nonce_field( 'fennec_forms_save_' . $id );
		echo '</form>';

		if ( ! wp_script_is( self::SCRIPT, 'enqueued' ) ) {
			printf(
				'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div></div>',
				esc_html__( 'The form builder\'s files are missing from this copy of Fennec Forms.', 'fennec-forms' ),
				esc_url( add_query_arg( 'classic', '1', Admin::builder_url( $id ) ) ),
				esc_html__( 'Use the classic builder', 'fennec-forms' )
			);
			return;
		}

		printf(
			'<div id="fennec-forms-builder" class="fui fennec-builder-root"><div class="fennec-builder-boot" role="status"><span class="spinner is-active"></span> %s</div></div>',
			esc_html__( 'Loading the form builder…', 'fennec-forms' )
		);
		if ( '' !== self::$legacy ) {
			echo '<form id="fennec-builder-legacy" class="fennec-builder-legacy" hidden>' . wp_kses( self::$legacy, Renderer::admin_allowed_html() ) . '</form>';
		}
		printf(
			'<noscript><div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div></noscript></div>',
			esc_html__( 'The form builder needs JavaScript.', 'fennec-forms' ),
			esc_url( add_query_arg( 'classic', '1', Admin::builder_url( $id ) ) ),
			esc_html__( 'Use the classic builder', 'fennec-forms' )
		);
	}

	/**
	 * Answer a builder save with JSON instead of the redirect (only when the app asked).
	 *
	 * @param string $location Redirect target.
	 * @return string
	 */
	public static function json_save_response( $location ) {
		if ( ! doing_action( 'admin_post_fennec_forms_save' ) || ! self::wants_json() ) {
			return $location;
		}
		$query = (string) wp_parse_url( (string) $location, PHP_URL_QUERY );
		wp_parse_str( $query, $args );
		$id   = absint( $args['form'] ?? 0 );
		$form = $id ? Forms_Repository::find( $id ) : null;
		if ( ! $form ) {
			return $location;
		}
		wp_send_json_success(
			array(
				'form'    => self::client_form( $form ),
				'created' => ! empty( $args['fennec_new'] ),
				'warning' => 'needs_price' === sanitize_key( $args['message'] ?? '' ) ? __( 'Saved as a draft: a product has no price yet. Give every product a price or priced options, then publish the form.', 'fennec-forms' ) : '',
				'nonce'   => wp_create_nonce( 'fennec_forms_save_' . $id ),
				'urls'    => array(
					'builder' => Admin::builder_url( $id ),
					'entries' => Admin::entries_url( $id ),
					'classic' => add_query_arg( 'classic', '1', Admin::builder_url( $id ) ),
				),
			)
		);
	}

	/**
	 * Whether the request came from the builder app.
	 */
	private static function wants_json(): bool {
		return isset( $_SERVER['HTTP_X_FENNEC_BUILDER'] ) && 'json' === sanitize_key( wp_unslash( $_SERVER['HTTP_X_FENNEC_BUILDER'] ) );
	}

	/**
	 * Server-rendered controls for field types the app cannot preview itself.
	 */
	public static function ajax_render(): void {
		check_ajax_referer( 'fennec_forms_builder' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		// Field definitions arrive as a nested form array, sanitized at read: every
		// value with sanitize_textarea_field(), the two rich-text settings with
		// wp_kses_post(); sanitize_definitions() then validates each field.
		$posted = isset( $_POST['fields'] ) && is_array( $_POST['fields'] );
		$plain  = $posted ? array_slice( map_deep( wp_unslash( $_POST['fields'] ), 'sanitize_textarea_field' ), 0, 50 ) : array();
		$rich   = $posted ? array_slice( map_deep( wp_unslash( $_POST['fields'] ), 'wp_kses_post' ), 0, 50 ) : array();
		$raw    = Fields::clean_input( $plain, $rich );
		$html   = array();
		foreach ( $raw as $field ) {
			$uid = sanitize_key( (string) ( $field['uid'] ?? '' ) );
			if ( '' === trim( (string) ( $field['label'] ?? '' ) ) ) {
				$field['label'] = __( 'Field', 'fennec-forms' );
			}
			$clean = Fields::sanitize_definitions( array( $field ) );
			if ( '' === $uid || array() === $clean ) {
				continue;
			}
			$clean        = $clean[0];
			$html[ $uid ] = wp_kses(
				Fields::type( $clean )->render(
					$clean,
					null,
					array(
						'id'            => 'fennec-preview-' . $uid,
						'name'          => 'fennec_preview[' . $clean['key'] . ']',
						'attrs'         => '',
						'required_attr' => '',
					)
				),
				Renderer::allowed_html()
			);
		}
		wp_send_json_success( (object) $html );
	}
}
