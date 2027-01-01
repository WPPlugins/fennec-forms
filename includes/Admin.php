<?php
/**
 * Admin screens: forms list, builder, entries.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Menu, forms list, builder, entries.
 */
final class Admin {

	/**
	 * Capability for the global Settings and Tools screens and their handlers
	 * (CAPTCHA secrets, payment keys, data deletion, imports). Not filterable.
	 */
	public const SETTINGS_CAP = Plugin::CAPABILITY;

	/**
	 * Hook registrations.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		Admin_Actions::register();
	}

	/**
	 * Admin menu.
	 */
	public static function menu(): void {
		$cap = Plugin::capability();

		add_menu_page( __( 'Fennec Forms', 'fennec-forms' ), __( 'Fennec Forms', 'fennec-forms' ), $cap, 'fennec-forms', array( self::class, 'render_forms_page' ), 'dashicons-feedback', 58 );
		add_submenu_page( 'fennec-forms', __( 'All Forms', 'fennec-forms' ), __( 'All Forms', 'fennec-forms' ), $cap, 'fennec-forms', array( self::class, 'render_forms_page' ) );
		add_submenu_page( 'fennec-forms', __( 'Add New Form', 'fennec-forms' ), __( 'Add New', 'fennec-forms' ), $cap, 'fennec-forms&action=edit', '__return_null' );
		add_submenu_page( 'fennec-forms', __( 'Entries', 'fennec-forms' ), __( 'Entries', 'fennec-forms' ), $cap, 'fennec-forms-entries', array( self::class, 'render_entries_page' ) );
		add_submenu_page( 'fennec-forms', __( 'Fennec Forms Settings', 'fennec-forms' ), __( 'Settings', 'fennec-forms' ), self::SETTINGS_CAP, 'fennec-forms-settings', array( self::class, 'render_settings_page' ) );
	}

	/**
	 * @param string $hook Current admin hook.
	 */
	public static function assets( string $hook ): void {
		if ( false === strpos( $hook, 'fennec-forms' ) ) {
			return;
		}
		\Fennec\AdminUI\Workspace::enqueue( FENNEC_FORMS_URL, FENNEC_FORMS_PATH, 'Forms', __( 'Help & support', 'fennec-forms' ) );
		wp_enqueue_style( 'fennec-forms-admin', FENNEC_FORMS_URL . 'assets/css/admin.css', array(), FENNEC_FORMS_VERSION );
		wp_enqueue_script( 'fennec-forms-admin', FENNEC_FORMS_URL . 'assets/js/admin.js', array(), FENNEC_FORMS_VERSION, true );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
		$action = isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		if ( 'edit' === $action ) {
			wp_enqueue_script( 'fennec-forms-builder', FENNEC_FORMS_URL . 'assets/js/admin-builder.js', array(), FENNEC_FORMS_VERSION, true );
			wp_add_inline_script(
				'fennec-forms-builder',
				'window.fennecFormsBuilder = ' . wp_json_encode(
					array(
						'confirmRemove'  => __( 'Remove this field? Existing entries keep their data.', 'fennec-forms' ),
						'defaultOptions' => __( "Option 1\nOption 2", 'fennec-forms' ),
						'types'          => self::type_meta(),
						'copyTag'        => __( 'Click to copy', 'fennec-forms' ),
					)
				) . ';',
				'before'
			);
		}
	}

	/**
	 * Forms list or builder.
	 */
	public static function render_forms_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage forms.', 'fennec-forms' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
		$action = isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		if ( 'edit' === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
			$form_id = isset( $_GET['form'] ) && is_string( $_GET['form'] ) ? absint( wp_unslash( $_GET['form'] ) ) : 0;
			// New builder (Admin_Builder); the classic one below stays reachable with &classic=1.
			if ( Admin_Builder::enabled() ) {
				Admin_Builder::render( $form_id );
				return;
			}
			self::render_builder( $form_id );
			return;
		}
		self::render_list();
	}

	/**
	 * All forms table.
	 */
	private static function render_list(): void {
		$forms = Forms_Repository::all();
		echo '<div class="wrap fennec-forms-admin">';
		printf(
			'<h1 class="wp-heading-inline">%s</h1> <a class="page-title-action" href="%s">%s</a><hr class="wp-header-end">',
			esc_html__( 'Fennec Forms', 'fennec-forms' ),
			esc_url( self::builder_url() ),
			esc_html__( 'Add New Form', 'fennec-forms' )
		);
		self::notice();

		if ( array() === $forms ) {
			Welcome::render( false );
			echo '</div>';
			return;
		}

		Review_Prompt::render();
		if ( Welcome::pending_for_user() ) {
			Welcome::render( true );
		}

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		foreach ( array( __( 'Title', 'fennec-forms' ), __( 'Shortcode', 'fennec-forms' ), __( 'Entries', 'fennec-forms' ), __( 'Status', 'fennec-forms' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $forms as $form ) {
			$id     = (int) $form['id'];
			$total  = Entries_Repository::count( $id );
			$unread = Entries_Repository::count( $id, 'unread' );
			$delete = wp_nonce_url( admin_url( 'admin-post.php?action=fennec_forms_delete_form&form=' . $id ), 'fennec_forms_delete_form_' . $id );

			echo '<tr><td class="column-primary">';
			printf( '<strong><a class="row-title" href="%s">%s</a></strong>', esc_url( self::builder_url( $id ) ), esc_html( $form['title'] ) );
			printf(
				'<div class="row-actions"><span><a href="%s">%s</a> | </span><span><a href="%s">%s</a> | </span><span class="trash"><a href="%s" data-fennec-confirm="%s">%s</a></span></div>',
				esc_url( self::builder_url( $id ) ),
				esc_html__( 'Edit', 'fennec-forms' ),
				esc_url( self::entries_url( $id ) ),
				esc_html__( 'Entries', 'fennec-forms' ),
				esc_url( $delete ),
				esc_attr__( 'Delete this form and all of its entries? This cannot be undone.', 'fennec-forms' ),
				esc_html__( 'Delete', 'fennec-forms' )
			);
			echo '</td>';
			printf( '<td><code>[fennec_form id="%d"]</code></td>', absint( $id ) );
			printf(
				'<td><a href="%s">%s</a>%s</td>',
				esc_url( self::entries_url( $id ) ),
				esc_html( number_format_i18n( $total ) ),
				wp_kses( $unread ? ' <span class="fennec-forms-badge">' . esc_html( sprintf( /* translators: %s: count */ __( '%s new', 'fennec-forms' ), number_format_i18n( $unread ) ) ) . '</span>' : '', array( 'span' => array( 'class' => array() ) ) )
			);
			printf( '<td>%s</td></tr>', 'publish' === $form['status'] ? esc_html__( 'Published', 'fennec-forms' ) : esc_html__( 'Draft', 'fennec-forms' ) );
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Form builder.
	 *
	 * @param int $id Form ID (0 = new).
	 */
	private static function render_builder( int $id ): void {
		$form = $id ? Forms_Repository::find( $id ) : null;
		if ( $id && ! $form ) {
			wp_die( esc_html__( 'Form not found.', 'fennec-forms' ) );
		}

		$title    = $form['title'] ?? __( 'Contact form', 'fennec-forms' );
		$fields   = $form['fields'] ?? Fields::starter_fields();
		$settings = $form['settings'] ?? Forms_Repository::default_settings();
		$status   = $form['status'] ?? 'draft';

		echo '<div class="wrap fennec-forms-admin">';
		printf( '<h1>%s</h1>', $id ? esc_html__( 'Edit Form', 'fennec-forms' ) : esc_html__( 'New Form', 'fennec-forms' ) );
		self::notice();

		printf( '<form method="post" action="%s" class="fennec-builder">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="fennec_forms_save">';
		printf( '<input type="hidden" name="form" value="%d">', (int) $id );
		wp_nonce_field( 'fennec_forms_save_' . $id );

		echo '<div class="fennec-builder__layout"><div class="fennec-builder__main">';
		printf(
			'<label class="screen-reader-text" for="fennec-form-title">%s</label><input type="text" id="fennec-form-title" name="title" class="fennec-builder__title" value="%s" required>',
			esc_html__( 'Form title', 'fennec-forms' ),
			esc_attr( $title )
		);

		echo '<h2>' . esc_html__( 'Fields', 'fennec-forms' ) . '</h2><div id="fennec-fields" class="fennec-fields">';
		foreach ( array_values( $fields ) as $index => $field ) {
			echo wp_kses( self::field_row( (string) $index, $field ), Renderer::admin_allowed_html() );
		}
		echo '</div>';

		/**
		 * Output extra builder templates (JS <template> elements) after the field list.
		 *
		 * @param array<string, mixed>|null $form Form being edited, null when new.
		 */
		do_action( 'fennec_forms_builder_templates', $form );
		printf( '<p><button type="button" class="button" id="fennec-add-field">%s</button></p>', esc_html__( '+ Add field', 'fennec-forms' ) );
		echo wp_kses( '<template id="fennec-field-template">' . self::field_row( '__INDEX__', array() ) . '</template>', Renderer::admin_allowed_html() );

		self::render_settings( $settings, $fields, $form ?? array( 'fields' => $fields ) );
		echo '</div>';

		echo '<div class="fennec-builder__side"><div class="postbox"><div class="inside">';
		printf( '<p><label for="fennec-form-status"><strong>%s</strong></label></p>', esc_html__( 'Status', 'fennec-forms' ) );
		echo '<select id="fennec-form-status" name="status">';
		printf( '<option value="draft"%s>%s</option>', selected( $status, 'draft', false ), esc_html__( 'Draft', 'fennec-forms' ) );
		printf( '<option value="publish"%s>%s</option>', selected( $status, 'publish', false ), esc_html__( 'Published', 'fennec-forms' ) );
		echo '</select>';
		if ( $id ) {
			printf( '<p><strong>%s</strong><br><code>[fennec_form id="%d"]</code></p>', esc_html__( 'Shortcode', 'fennec-forms' ), (int) $id );
			printf( '<p class="description">%s</p>', esc_html__( 'Or add the “Fennec Form” block in the editor.', 'fennec-forms' ) );
			printf( '<p><a href="%s">%s</a></p>', esc_url( self::entries_url( $id ) ), esc_html__( 'View entries', 'fennec-forms' ) );
		}
		submit_button( $id ? __( 'Save form', 'fennec-forms' ) : __( 'Create form', 'fennec-forms' ), 'primary large', 'submit', false );
		echo '</div></div></div></div></form></div>';
	}

	/**
	 * @param array<string, mixed>       $settings Settings.
	 * @param list<array<string, mixed>> $fields   Fields (for the confirmation-recipient picker).
	 * @param array<string, mixed>       $form     Form (for merge tag help).
	 */
	private static function render_settings( array $settings, array $fields, array $form ): void {
		echo '<h2>' . esc_html__( 'After submission', 'fennec-forms' ) . '</h2>';
		echo '<details class="fennec-merge-tags"><summary>' . esc_html__( 'Merge tags — personalize messages, emails, and redirect URLs', 'fennec-forms' ) . '</summary><dl>';
		foreach ( Merge_Tags::available( $form ) as $tag => $description ) {
			printf( '<dt><code>%s</code></dt><dd>%s</dd>', esc_html( $tag ), esc_html( $description ) );
		}
		echo '</dl><p class="description">' . esc_html__( 'Tags for fields you add appear here after you save.', 'fennec-forms' ) . '</p></details>';
		echo '<table class="form-table" role="presentation"><tbody>';

		self::text_row( 'submit_label', __( 'Submit button text', 'fennec-forms' ), (string) $settings['submit_label'] );
		if ( '' !== Captcha::settings()['provider'] ) {
			printf(
				'<tr><th scope="row">%s</th><td><input type="hidden" name="settings[captcha]" value="0"><label><input type="checkbox" name="settings[captcha]" value="1"%s> %s</label></td></tr>',
				esc_html__( 'CAPTCHA', 'fennec-forms' ),
				checked( ! empty( $settings['captcha'] ), true, false ),
				esc_html( sprintf( /* translators: %s: provider name */ __( 'Protect this form with %s', 'fennec-forms' ), Captcha::providers()[ Captcha::settings()['provider'] ]['label'] ) )
			);
		}
		printf(
			'<tr><th scope="row">%s</th><td><fieldset class="fennec-confirmation"><label><input type="radio" name="settings[confirmation]" value="message"%s> %s</label> <label><input type="radio" name="settings[confirmation]" value="redirect"%s> %s</label></fieldset></td></tr>',
			esc_html__( 'Confirmation', 'fennec-forms' ),
			checked( 'redirect' !== $settings['confirmation'], true, false ),
			esc_html__( 'Show a message', 'fennec-forms' ),
			checked( 'redirect', $settings['confirmation'], false ),
			esc_html__( 'Redirect to a page', 'fennec-forms' )
		);
		printf(
			'<tr class="fennec-confirm-message"><th scope="row"><label for="fennec-success_message">%s</label></th><td><textarea id="fennec-success_message" name="settings[success_message]" rows="3" class="large-text">%s</textarea><p class="description">%s</p></td></tr>',
			esc_html__( 'Success message', 'fennec-forms' ),
			esc_textarea( (string) $settings['success_message'] ),
			esc_html__( 'Merge tags work here, e.g. "Thanks, {field:your_name}!"', 'fennec-forms' )
		);
		printf(
			'<tr class="fennec-confirm-redirect"><th scope="row"><label for="fennec-redirect_url">%s</label></th><td><input type="text" id="fennec-redirect_url" name="settings[redirect_url]" value="%s" class="large-text code" placeholder="https://example.com/thank-you?plan={field:plan}"><p class="description">%s</p></td></tr>',
			esc_html__( 'Redirect URL', 'fennec-forms' ),
			esc_attr( (string) $settings['redirect_url'] ),
			esc_html__( 'A full URL or a path on this site (/thank-you). Merge tags are URL-encoded — handy for conversion tracking.', 'fennec-forms' )
		);

		printf(
			'<tr><th scope="row">%s</th><td><label><input type="checkbox" name="settings[notify_enabled]" value="1"%s> %s</label></td></tr>',
			esc_html__( 'Admin notification', 'fennec-forms' ),
			checked( ! empty( $settings['notify_enabled'] ), true, false ),
			esc_html__( 'Email me when someone submits this form', 'fennec-forms' )
		);
		self::text_row( 'notify_to', __( 'Send to', 'fennec-forms' ), (string) $settings['notify_to'], sprintf( /* translators: %s: admin email */ __( 'Comma-separated. Leave empty to use %s.', 'fennec-forms' ), (string) get_option( 'admin_email' ) ) );
		self::text_row( 'notify_subject', __( 'Subject', 'fennec-forms' ), (string) $settings['notify_subject'], __( 'Merge tags work here, e.g. "New lead: {field:your_name}".', 'fennec-forms' ) );
		printf(
			'<tr><th scope="row"><label for="fennec-notify_message">%s</label></th><td><textarea id="fennec-notify_message" name="settings[notify_message]" rows="4" class="large-text code">%s</textarea></td></tr>',
			esc_html__( 'Message', 'fennec-forms' ),
			esc_textarea( (string) $settings['notify_message'] )
		);

		$email_fields = array_filter(
			$fields,
			static function ( array $field ): bool {
				return 'email' === $field['type'];
			}
		);
		printf(
			'<tr><th scope="row">%s</th><td><label><input type="checkbox" name="settings[confirm_enabled]" value="1"%s> %s</label><br>',
			esc_html__( 'Confirmation email', 'fennec-forms' ),
			checked( ! empty( $settings['confirm_enabled'] ), true, false ),
			esc_html__( 'Send the person who submitted a confirmation', 'fennec-forms' )
		);
		echo '<select name="settings[confirm_field]"><option value="">' . esc_html__( '— Email field —', 'fennec-forms' ) . '</option>';
		foreach ( $email_fields as $field ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $field['key'] ), selected( $settings['confirm_field'], $field['key'], false ), esc_html( $field['label'] ) );
		}
		echo '</select></td></tr>';
		self::text_row( 'confirm_subject', __( 'Confirmation subject', 'fennec-forms' ), (string) $settings['confirm_subject'] );
		printf(
			'<tr><th scope="row"><label for="fennec-confirm_message">%s</label></th><td><textarea id="fennec-confirm_message" name="settings[confirm_message]" rows="4" class="large-text">%s</textarea></td></tr>',
			esc_html__( 'Confirmation message', 'fennec-forms' ),
			esc_textarea( (string) $settings['confirm_message'] )
		);
		echo '</tbody></table>';

		/**
		 * Output extra builder settings sections.
		 *
		 * @param array<string, mixed> $settings Form settings.
		 */
		do_action( 'fennec_forms_builder_settings', $settings );

		if ( ! Plugin::pro_active() ) {
			printf(
				'<p class="fennec-pro-hint">%s <a href="%s" target="_blank" rel="noopener">%s</a></p>',
				esc_html__( 'Need webhook retries and delivery logs, calculated fields, or notification routing?', 'fennec-forms' ),
				esc_url( Plugin::pro_url() ),
				esc_html__( 'See Fennec Forms Pro', 'fennec-forms' )
			);
		}
	}

	/**
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $help  Optional description.
	 */
	private static function text_row( string $key, string $label, string $value, string $help = '' ): void {
		printf(
			'<tr><th scope="row"><label for="fennec-%1$s">%2$s</label></th><td><input type="text" id="fennec-%1$s" name="settings[%1$s]" value="%3$s" class="regular-text">%4$s</td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $value ),
			wp_kses( '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '', array( 'p' => array( 'class' => array() ) ) )
		);
	}

	/**
	 * Per-type facts the builder JS needs to show the right controls.
	 *
	 * @return array<string, array<string, bool|string>>
	 */
	public static function type_meta(): array {
		$meta = array();
		foreach ( Field_Types::all() as $key => $type ) {
			$meta[ $key ] = array(
				'label'       => $type->label(),
				'input'       => $type->is_input(),
				'options'     => $type->has_options(),
				'placeholder' => $type->supports_placeholder(),
				'requirable'  => $type->is_input() && 'hidden' !== $key,
			);
		}
		return $meta;
	}

	/**
	 * One field editor row (also used as the JS template with index __INDEX__).
	 *
	 * @param string               $index Row index.
	 * @param array<string, mixed> $field Field definition.
	 */
	private static function field_row( string $index, array $field ): string {
		$type_key = (string) ( $field['type'] ?? 'text' );
		$type     = Fields::type( array( 'type' => $type_key ) );
		$name     = static fn( string $prop ): string => 'fields[' . $index . '][' . $prop . ']';
		$value    = static fn( string $prop ): string => (string) ( $field[ $prop ] ?? '' );
		$width    = (string) ( $field['width'] ?? 'full' );

		$type_options = null === Field_Types::get( $type_key )
			? sprintf( '<option value="%s" selected>%s</option>', esc_attr( $type_key ), esc_html( $type->label() ) )
			: '';
		foreach ( Field_Types::groups() as $group => $group_label ) {
			$in_group = array_filter( Field_Types::all(), static fn( $t ): bool => $t->group() === $group );
			if ( array() === $in_group ) {
				continue;
			}
			$type_options .= sprintf( '<optgroup label="%s">', esc_attr( $group_label ) );
			foreach ( $in_group as $key => $candidate ) {
				$type_options .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $type_key, $key, false ), esc_html( $candidate->label() ) );
			}
			$type_options .= '</optgroup>';
		}

		$widths = '';
		foreach ( array(
			'full'  => __( 'Full width', 'fennec-forms' ),
			'half'  => __( 'Half', 'fennec-forms' ),
			'third' => __( 'Third', 'fennec-forms' ),
		) as $key => $label ) {
			$widths .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $width, $key, false ), esc_html( $label ) );
		}

		$html  = sprintf(
			'<div class="fennec-field-row" data-type="%s" data-index="%s" data-input="%d" data-options="%d" data-placeholder="%d" data-requirable="%d">',
			esc_attr( $type_key ),
			esc_attr( $index ),
			(int) $type->is_input(),
			(int) $type->has_options(),
			(int) $type->supports_placeholder(),
			(int) ( $type->is_input() && 'hidden' !== $type_key )
		);
		$html .= sprintf(
			'<div class="fennec-field-row__head"><span class="fennec-field-row__title">%s</span><span class="fennec-field-row__type">%s</span><span class="fennec-field-row__tools"><button type="button" class="button-link fennec-move-up" aria-label="%s">↑</button><button type="button" class="button-link fennec-move-down" aria-label="%s">↓</button><button type="button" class="button-link button-link-delete fennec-remove">%s</button></span></div>',
			esc_html( '' !== ( $field['label'] ?? '' ) ? (string) $field['label'] : __( 'New field', 'fennec-forms' ) ),
			esc_html( $type->label() ),
			esc_attr__( 'Move field up', 'fennec-forms' ),
			esc_attr__( 'Move field down', 'fennec-forms' ),
			esc_html__( 'Remove', 'fennec-forms' )
		);

		$html .= '<div class="fennec-field-row__grid">';
		$html .= sprintf( '<label class="fennec-col-2">%s<input type="text" name="%s" value="%s" class="fennec-field-label"></label>', esc_html__( 'Label', 'fennec-forms' ), esc_attr( $name( 'label' ) ), esc_attr( $value( 'label' ) ) );
		$html .= sprintf( '<label>%s<select name="%s" class="fennec-field-type">%s</select></label>', esc_html__( 'Type', 'fennec-forms' ), esc_attr( $name( 'type' ) ), wp_kses( $type_options, self::option_html() ) );
		$html .= sprintf( '<label class="fennec-field-width">%s<select name="%s">%s</select></label>', esc_html__( 'Width', 'fennec-forms' ), esc_attr( $name( 'width' ) ), wp_kses( $widths, self::option_html() ) );
		$html .= sprintf(
			'<label class="fennec-field-options fennec-col-all">%s<textarea name="%s" rows="3">%s</textarea></label>',
			esc_html__( 'Options — one per line; add a value after | e.g. "Premium | 49"', 'fennec-forms' ),
			esc_attr( $name( 'options' ) ),
			esc_textarea(
				implode(
					"\n",
					array_map(
						static fn( string $option ): string => isset( $field['option_values'][ $option ] ) ? $option . ' | ' . $field['option_values'][ $option ] : $option,
						(array) ( $field['options'] ?? array() )
					)
				)
			)
		);
		$html .= sprintf(
			'<label class="fennec-field-description fennec-col-all">%s<textarea name="%s" rows="2" placeholder="%s">%s</textarea></label>',
			esc_html__( 'Help text', 'fennec-forms' ),
			esc_attr( $name( 'description' ) ),
			esc_attr__( 'Shown under the label (optional)', 'fennec-forms' ),
			esc_textarea( (string) ( $field['description'] ?? '' ) )
		);
		$html .= sprintf(
			'<label class="fennec-field-required fennec-col-all"><input type="checkbox" name="%s" value="1"%s> %s</label>',
			esc_attr( $name( 'required' ) ),
			checked( ! empty( $field['required'] ), true, false ),
			esc_html__( 'Required', 'fennec-forms' )
		);
		$html .= '</div>';

		$html .= sprintf( '<details class="fennec-field-settings"><summary>%s</summary><div class="fennec-field-row__grid">', esc_html__( 'Field settings', 'fennec-forms' ) );
		$html .= sprintf(
			'<label>%s<input type="text" name="%s" value="%s" pattern="[a-z0-9_\\-]*" placeholder="%s"></label>',
			esc_html__( 'Field key', 'fennec-forms' ),
			esc_attr( $name( 'key' ) ),
			esc_attr( $value( 'key' ) ),
			esc_attr__( 'auto from label', 'fennec-forms' )
		);
		$html .= sprintf(
			'<label class="fennec-field-placeholder">%s<input type="text" name="%s" value="%s"></label>',
			'hidden' === $type_key ? esc_html__( 'Default value ({page_url}, {referrer}, {user_email}, {query:utm_source} …)', 'fennec-forms' ) : esc_html__( 'Placeholder', 'fennec-forms' ),
			esc_attr( $name( 'placeholder' ) ),
			esc_attr( $value( 'placeholder' ) )
		);
		foreach ( Field_Types::all() as $key => $candidate ) {
			$schema = $candidate->config_schema();
			if ( array() === $schema ) {
				continue;
			}
			$config = $key === $type_key ? (array) ( $field['config'] ?? array() ) : array();
			$html  .= sprintf( '<div class="fennec-config fennec-col-all" data-for-type="%s"%s>', esc_attr( $key ), esc_attr( $key === $type_key ? '' : ' hidden' ) );
			foreach ( $schema as $setting => $spec ) {
				$html .= self::config_input( 'fields[' . $index . '][config][' . $key . '][' . $setting . ']', $spec, $config[ $setting ] ?? $spec['default'] ?? '' );
			}
			$html .= '</div>';
		}
		$html .= '</div></details>';

		return $html . self::field_row_extensions( $index, $field ) . '</div>';
	}

	/**
	 * Allowed HTML for pre-built <option>/<optgroup> lists.
	 *
	 * @return array<string, array<string, array<never, never>>>
	 */
	private static function option_html(): array {
		return array(
			'optgroup' => array( 'label' => array() ),
			'option'   => array(
				'value'    => array(),
				'selected' => array(),
			),
		);
	}

	/**
	 * One type setting input.
	 *
	 * @param string               $input_name Input name.
	 * @param array<string, mixed> $spec       Schema entry.
	 * @param mixed                $current    Current value.
	 */
	private static function config_input( string $input_name, array $spec, $current ): string {
		$label = (string) $spec['label'];
		$kses  = array(
			'option' => array(
				'value'    => array(),
				'selected' => array(),
			),
			'span'   => array( 'class' => array() ),
		);
		switch ( $spec['type'] ) {
			case 'bool':
				return sprintf( '<label class="fennec-field-required"><input type="hidden" name="%1$s" value="0"><input type="checkbox" name="%1$s" value="1"%2$s> %3$s</label>', esc_attr( $input_name ), checked( ! empty( $current ), true, false ), esc_html( $label ) );
			case 'select':
				$options = '';
				foreach ( (array) $spec['choices'] as $value => $choice ) {
					$options .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( (string) $value ), selected( (string) $current, (string) $value, false ), esc_html( (string) $choice ) );
				}
				return sprintf( '<label>%s<select name="%s">%s</select></label>', esc_html( $label ), esc_attr( $input_name ), wp_kses( $options, $kses ) );
			case 'textarea':
			case 'html':
				return sprintf( '<label class="fennec-col-all">%s<textarea name="%s" rows="3">%s</textarea></label>', esc_html( $label ), esc_attr( $input_name ), esc_textarea( (string) $current ) );
			case 'number':
				$help = '' !== (string) ( $spec['help'] ?? '' ) ? '<span class="description">' . esc_html( (string) $spec['help'] ) . '</span>' : '';
				return sprintf( '<label>%s<input type="number" step="any" name="%s" value="%s">%s</label>', esc_html( $label ), esc_attr( $input_name ), esc_attr( (string) $current ), wp_kses( $help, $kses ) );
			default:
				return sprintf( '<label>%s<input type="text" name="%s" value="%s"></label>', esc_html( $label ), esc_attr( $input_name ), esc_attr( (string) $current ) );
		}
	}

	/**
	 * Extension panels for one field row.
	 *
	 * @param string               $index Row index.
	 * @param array<string, mixed> $field Field definition.
	 */
	private static function field_row_extensions( string $index, array $field ): string {
		ob_start();
		/**
		 * Output extra panels inside a builder field row. Must escape its own output.
		 *
		 * @param string               $index Row index (use in input names: fields[$index][...]).
		 * @param array<string, mixed> $field Field definition (empty for the JS template row).
		 */
		do_action( 'fennec_forms_builder_field_panels', $index, $field );
		return (string) ob_get_clean();
	}

	/**
	 * Global settings (spam protection).
	 */
	public static function render_settings_page(): void {
		if ( ! current_user_can( self::SETTINGS_CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'fennec-forms' ) );
		}
		$settings = Captcha::settings();
		echo '<div class="wrap fennec-forms-admin"><h1>' . esc_html__( 'Fennec Forms Settings', 'fennec-forms' ) . '</h1>';
		self::notice();
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="fennec_forms_save_settings">';
		wp_nonce_field( 'fennec_forms_save_settings' );

		echo '<h2>' . esc_html__( 'Spam protection', 'fennec-forms' ) . '</h2>';
		echo '<p>' . esc_html__( 'Every form already has a honeypot, a minimum fill time, and a per-visitor rate limit. Add a CAPTCHA for high-traffic or targeted forms.', 'fennec-forms' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="fennec-captcha-provider">' . esc_html__( 'CAPTCHA', 'fennec-forms' ) . '</label></th><td><select id="fennec-captcha-provider" name="settings[captcha_provider]">';
		printf( '<option value="">%s</option>', esc_html__( 'None', 'fennec-forms' ) );
		foreach ( Captcha::providers() as $key => $provider ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $key ), selected( $settings['provider'], $key, false ), esc_html( $provider['label'] ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Turnstile is free, privacy-friendly, and usually invisible to visitors. When enabled, visitors\' browsers load the provider\'s script and submissions are verified with the provider.', 'fennec-forms' ) . '</p></td></tr>';
		printf(
			'<tr><th scope="row"><label for="fennec-captcha-site-key">%s</label></th><td><input type="text" id="fennec-captcha-site-key" name="settings[captcha_site_key]" value="%s" class="regular-text code" autocomplete="off"></td></tr>',
			esc_html__( 'Site key', 'fennec-forms' ),
			esc_attr( $settings['site_key'] )
		);
		printf(
			'<tr><th scope="row"><label for="fennec-captcha-secret-key">%s</label></th><td><input type="password" id="fennec-captcha-secret-key" name="settings[captcha_secret_key]" value="" class="regular-text code" autocomplete="new-password" placeholder="%s"><p class="description">%s</p></td></tr>',
			esc_html__( 'Secret key', 'fennec-forms' ),
			esc_attr( '' !== $settings['secret_key'] ? __( 'Saved — leave blank to keep', 'fennec-forms' ) : '' ),
			esc_html__( 'Stored in your database and only sent to the provider when verifying a submission.', 'fennec-forms' )
		);
		printf(
			'<tr><th scope="row"><label for="fennec-captcha-min-score">%s</label></th><td><input type="number" id="fennec-captcha-min-score" name="settings[captcha_min_score]" value="%s" min="0" max="1" step="0.1" class="small-text"><p class="description">%s</p></td></tr>',
			esc_html__( 'Minimum score (reCAPTCHA v3)', 'fennec-forms' ),
			esc_attr( (string) $settings['min_score'] ),
			esc_html__( '0.0 (allow all) to 1.0 (very strict). 0.5 is Google\'s recommended default.', 'fennec-forms' )
		);
		$limited_at = (int) get_option( Submission_Handler::RATE_LIMITED_OPTION, 0 );
		printf(
			'<tr><th scope="row"><label for="fennec-rate-limit">%s</label></th><td><input type="number" id="fennec-rate-limit" name="settings[rate_limit]" value="%d" min="1" max="1000" step="1" class="small-text"><p class="description">%s</p>%s</td></tr>',
			esc_html__( 'Submissions per visitor', 'fennec-forms' ),
			absint( Submission_Handler::rate_limit() ),
			esc_html__( 'How many submissions one internet address may send in 10 minutes. Raise it when many people share an address, such as a school, an office or an event.', 'fennec-forms' ),
			$limited_at > 0
				/* translators: %s: date and time */
				? '<p class="description"><strong>' . esc_html( sprintf( __( 'A submission was last refused by this limit on %s.', 'fennec-forms' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $limited_at ) ) ) . '</strong></p>'
				: ''
		);
		echo '</tbody></table>';
		/**
		 * Output extra sections inside the Settings form (e.g. Payments). Saved via `fennec_forms_settings_saved`.
		 */
		do_action( 'fennec_forms_settings_sections' );

		echo '<h2>' . esc_html__( 'Data', 'fennec-forms' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">%s</th><td><label><input type="checkbox" id="fennec-delete-data" name="settings[delete_data]" value="1"%s> %s</label><p class="description">%s</p></td></tr>',
			esc_html__( 'Uninstall', 'fennec-forms' ),
			checked( (bool) get_option( Plugin::DELETE_DATA_OPTION, false ), true, false ),
			esc_html__( 'Delete all forms, entries, uploaded files and settings when the plugin is deleted', 'fennec-forms' ),
			esc_html__( 'Off by default: deleting the plugin keeps your data so you can reinstall without losing anything. Deactivating never deletes anything. On a multisite network, each site\'s own setting decides for that site.', 'fennec-forms' )
		);
		echo '</tbody></table>';
		submit_button( __( 'Save settings', 'fennec-forms' ) );
		echo '</form></div>';
	}

	/**
	 * Entries list / single entry / edit (see Entries_Admin).
	 */
	public static function render_entries_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view entries.', 'fennec-forms' ) );
		}
		Entries_Admin::render();
	}

	/**
	 * Admin notice from ?message=.
	 */
	public static function notice(): void {
		$messages = array(
			'saved'           => __( 'Form saved.', 'fennec-forms' ),
			'created'         => __( 'Form created. Publish it, then embed it with the Fennec Form block or the shortcode.', 'fennec-forms' ),
			'deleted'         => __( 'Form and its entries deleted.', 'fennec-forms' ),
			'entry_deleted'   => __( 'Entry deleted.', 'fennec-forms' ),
			'settings_saved'  => __( 'Settings saved.', 'fennec-forms' ),
			'storage_checked' => __( 'The upload folder was checked.', 'fennec-forms' ),
		);
		/**
		 * Success notices shown on Fennec Forms screens, keyed by ?message=.
		 *
		 * @param array<string, string> $messages Key => message.
		 */
		$messages = (array) apply_filters( 'fennec_forms_admin_messages', $messages );
		/**
		 * Error notices shown on Fennec Forms screens, keyed by ?message=.
		 *
		 * @param array<string, string> $errors Key => message.
		 */
		$errors = (array) apply_filters(
			'fennec_forms_admin_errors',
			array(
				'needs_price' => __( 'Saved as a draft: a product has no price yet. Give every product a price or priced options, then publish the form.', 'fennec-forms' ),
			)
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
		$key = isset( $_GET['message'] ) && is_string( $_GET['message'] ) ? sanitize_key( wp_unslash( $_GET['message'] ) ) : '';
		if ( isset( $errors[ $key ] ) ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $errors[ $key ] ) );
		} elseif ( isset( $messages[ $key ] ) ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $messages[ $key ] ) );
		}
	}

	/**
	 * @param int $id Form ID (0 = new).
	 */
	public static function builder_url( int $id = 0 ): string {
		return admin_url( 'admin.php?page=fennec-forms&action=edit' . ( $id ? '&form=' . $id : '' ) );
	}

	/**
	 * @param int $form_id Form ID.
	 */
	public static function entries_url( int $form_id ): string {
		return admin_url( 'admin.php?page=fennec-forms-entries&form=' . $form_id );
	}
}
