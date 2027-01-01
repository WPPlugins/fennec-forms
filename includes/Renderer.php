<?php
/**
 * Front-end form markup.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders accessible, theme-friendly form HTML.
 */
final class Renderer {

	/**
	 * A form ready to print. render() builds the markup from escaped pieces;
	 * this passes the whole result through wp_kses() with allowed_html(), so
	 * nothing outside that allowlist (including HTML added by extensions)
	 * reaches the page. The block, the shortcode and the builder preview use it.
	 *
	 * @param int $form_id Form ID.
	 */
	public static function output( int $form_id ): string {
		return wp_kses( self::render( $form_id ), self::allowed_html() );
	}

	/**
	 * Tags and attributes a rendered form may contain: WordPress's post-content
	 * allowlist plus the form controls and the ARIA attributes the markup uses.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		$common   = array_fill_keys(
			array(
				'id',
				'class',
				'style',
				'title',
				'hidden',
				'tabindex',
				'role',
				'lang',
				'dir',
				'data-*',
				'aria-atomic',
				'aria-busy',
				'aria-checked',
				'aria-controls',
				'aria-current',
				'aria-describedby',
				'aria-details',
				'aria-disabled',
				'aria-errormessage',
				'aria-expanded',
				'aria-haspopup',
				'aria-hidden',
				'aria-invalid',
				'aria-label',
				'aria-labelledby',
				'aria-live',
				'aria-pressed',
				'aria-required',
				'aria-selected',
				'aria-sort',
				'aria-valuemax',
				'aria-valuemin',
				'aria-valuenow',
				'aria-valuetext',
			),
			true
		);
		$controls = array(
			'form'     => array( 'action', 'method', 'enctype', 'autocomplete', 'novalidate', 'name', 'accept-charset' ),
			'input'    => array( 'type', 'name', 'value', 'placeholder', 'required', 'checked', 'disabled', 'readonly', 'multiple', 'accept', 'autocomplete', 'autofocus', 'inputmode', 'min', 'max', 'step', 'minlength', 'maxlength', 'pattern', 'size', 'list', 'spellcheck', 'form' ),
			'select'   => array( 'name', 'required', 'disabled', 'multiple', 'autocomplete', 'size', 'form' ),
			'option'   => array( 'value', 'selected', 'disabled', 'label' ),
			'optgroup' => array( 'label', 'disabled' ),
			'textarea' => array( 'name', 'rows', 'cols', 'placeholder', 'required', 'disabled', 'readonly', 'autocomplete', 'minlength', 'maxlength', 'spellcheck', 'wrap', 'form' ),
			'button'   => array( 'type', 'name', 'value', 'disabled', 'autofocus', 'form' ),
			'fieldset' => array( 'disabled', 'name', 'form' ),
			'legend'   => array(),
			'label'    => array( 'for', 'form' ),
			'output'   => array( 'for', 'name', 'form' ),
			'progress' => array( 'value', 'max' ),
			'datalist' => array(),
			'details'  => array( 'open' ),
			'summary'  => array(),
		);

		$allowed = wp_kses_allowed_html( 'post' );
		foreach ( $controls as $tag => $attributes ) {
			$allowed[ $tag ] = array_merge( is_array( $allowed[ $tag ] ?? null ) ? $allowed[ $tag ] : array(), array_fill_keys( $attributes, true ) );
		}
		foreach ( $allowed as $tag => $attributes ) {
			$allowed[ $tag ] = array_merge( is_array( $attributes ) ? $attributes : array(), $common );
		}

		/**
		 * Tags and attributes allowed in rendered form markup (wp_kses format).
		 *
		 * @param array<string, array<string, bool>> $allowed Allowlist.
		 */
		return (array) apply_filters( 'fennec_forms_allowed_html', $allowed );
	}

	/**
	 * Tags and attributes admin screens may echo: allowed_html() plus the
	 * `<template>` elements builder scripts clone rows from.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function admin_allowed_html(): array {
		$allowed             = self::allowed_html();
		$allowed['template'] = $allowed['div'];
		return $allowed;
	}

	/**
	 * Build the markup for a form. Prefer output(), which also runs the result
	 * through wp_kses(); call this directly only to post-process the HTML first.
	 *
	 * @param int $form_id Form ID.
	 */
	public static function render( int $form_id ): string {
		$form = $form_id > 0 ? Forms_Repository::find( $form_id ) : null;
		$can  = current_user_can( 'manage_options' );

		if ( ! $form ) {
			return $can ? self::admin_note( __( 'This Fennec form no longer exists.', 'fennec-forms' ) ) : '';
		}
		if ( 'publish' !== $form['status'] && ! $can ) {
			return '';
		}
		if ( ! self::can_view( $form ) ) {
			/**
			 * What to show instead of a form the visitor may not use (e.g. a members-only form).
			 *
			 * @param string               $html Default ''. Limited to post-safe HTML (wp_kses_post) on output.
			 * @param array<string, mixed> $form Form.
			 */
			return wp_kses_post( (string) apply_filters( 'fennec_forms_access_denied_html', '', $form ) );
		}

		wp_enqueue_style( 'fennec-forms-front', FENNEC_FORMS_URL . 'assets/css/front.css', array(), FENNEC_FORMS_VERSION );
		/**
		 * Enqueue extension assets for a form being rendered.
		 *
		 * @param array<string, mixed> $form Form.
		 */
		do_action( 'fennec_forms_enqueue_form_assets', $form );

		$anchor = 'fennec-form-' . $form_id;

		// Confirmation after a submission: read-only. Nothing in the URL is used unless its
		// nonce verifies; the entry's values are shown only when its signed token also does.
		if ( isset( $_GET['_fennec_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_fennec_nonce'] ) ), Submission_Handler::RETURN_NONCE_ACTION ) ) {
			$submitted = isset( $_GET['fennec_submitted'] ) ? absint( $_GET['fennec_submitted'] ) : 0;
			if ( $submitted === $form_id ) {
				$token = isset( $_GET['fennec_entry'] ) ? sanitize_text_field( wp_unslash( $_GET['fennec_entry'] ) ) : '';
				return self::confirmation( $form, $token );
			}
		}

		$state  = Submission_Handler::state( $form_id );
		$errors = $state['errors'];
		$values = $state['values'];
		$now    = time();
		$steps  = self::steps( $form['fields'] );
		$multi  = count( $steps ) > 1;

		// Steps, conditions, focus after an error, and a fresh nonce when the page came from a cache.
		wp_enqueue_script( 'fennec-forms-front', FENNEC_FORMS_URL . 'assets/js/front.js', array(), FENNEC_FORMS_VERSION, true );

		$html = sprintf(
			'<form class="fennec-form%s" id="%s" method="post" action="#%s" data-fennec-form="%d" data-nonce-url="%s"%s%s>',
			esc_attr( $multi ? ' fennec-form--stepped' : '' ),
			esc_attr( $anchor ),
			esc_attr( $anchor ),
			absint( $form_id ),
			esc_url( add_query_arg( 'action', Submission_Handler::NONCE_AJAX, admin_url( 'admin-ajax.php' ) ) ),
			self::needs_multipart( $form['fields'] ) ? ' enctype="' . esc_attr( 'multipart/form-data' ) . '"' : '',
			/* translators: 1: current step number, 2: total steps */
			$multi ? sprintf( ' data-step-label="%s" data-next-label="%s" data-prev-label="%s"', esc_attr__( 'Step %1$d of %2$d', 'fennec-forms' ), esc_attr__( 'Next', 'fennec-forms' ), esc_attr__( 'Back', 'fennec-forms' ) ) : ''
		);

		if ( 'publish' !== $form['status'] ) {
			$html .= self::admin_note( __( 'Draft preview — only administrators can see this form until it is published.', 'fennec-forms' ) );
		}

		/**
		 * A short notice shown above the form (e.g. "Payment cancelled").
		 *
		 * @param string               $notice Plain text; default ''.
		 * @param array<string, mixed> $form   Form.
		 */
		$notice = (string) apply_filters( 'fennec_forms_form_notice', '', $form );
		if ( '' !== $notice ) {
			$html .= '<div class="fennec-form__notice" role="status"><p>' . esc_html( $notice ) . '</p></div>';
		}

		if ( array() !== $errors ) {
			$html .= '<div class="fennec-form__errors" role="alert" tabindex="-1"><p>' . esc_html__( 'Please fix the following:', 'fennec-forms' ) . '</p><ul>';
			if ( isset( $errors['_form'] ) ) {
				$html .= '<li>' . esc_html( $errors['_form'] ) . '</li>';
			}
			foreach ( $form['fields'] as $field ) {
				if ( isset( $errors[ $field['key'] ] ) ) {
					$html .= sprintf(
						'<li><a href="#%s">%s: %s</a></li>',
						esc_attr( self::field_id( $form_id, $field['key'] ) . '-wrap' ),
						esc_html( $field['label'] ),
						esc_html( $errors[ $field['key'] ] )
					);
				}
			}
			$html .= '</ul></div>';
		}

		if ( $multi ) {
			$html .= '<div class="fennec-form__progress" hidden><div class="fennec-form__progress-track"><span class="fennec-form__progress-bar"></span></div><p class="fennec-form__progress-label" aria-live="polite"></p></div>';
		}

		$last = count( $steps ) - 1;
		foreach ( $steps as $index => $step ) {
			$html .= sprintf( '<div class="fennec-form__step" data-step="%d" data-title="%s"><div class="fennec-form__grid">', absint( $index + 1 ), esc_attr( $step['title'] ) );
			foreach ( $step['fields'] as $field ) {
				$html .= self::field( $form_id, $field, $values[ $field['key'] ] ?? null, $errors[ $field['key'] ] ?? '' );
			}
			$html .= '</div>' . ( $index === $last ? Captcha::render( $form ) : '' ) . '</div>';
		}

		$html .= '<div class="fennec-form__hp" aria-hidden="true">'
			. '<label>' . esc_html__( 'Leave this field empty', 'fennec-forms' ) . ' <input type="text" name="fennec_hp" value="" tabindex="-1" autocomplete="off"></label></div>';
		$html .= sprintf( '<input type="hidden" name="fennec_form_id" value="%d">', $form_id );
		$html .= sprintf( '<input type="hidden" name="fennec_nonce" value="%s">', esc_attr( wp_create_nonce( Submission_Handler::NONCE_ACTION ) ) );
		$html .= sprintf( '<input type="hidden" name="fennec_ts" value="%d">', $now );
		$html .= sprintf( '<input type="hidden" name="fennec_sig" value="%s">', esc_attr( Submission_Handler::sign( $form_id, $now ) ) );
		$html .= sprintf(
			'<div class="fennec-form__actions"><button type="submit" class="fennec-form__submit wp-element-button">%s</button></div>',
			esc_html( (string) $form['settings']['submit_label'] )
		);
		$html .= '</form>';

		return $html;
	}

	/**
	 * The message that replaces a form after it was submitted.
	 *
	 * @param array<string, mixed> $form  Form.
	 * @param string               $token Signed entry token from the URL, '' when absent.
	 */
	private static function confirmation( array $form, string $token ): string {
		$form_id  = (int) $form['id'];
		$token    = preg_match( '/^\d+\.\d+\.[a-f0-9]{20}$/', $token ) ? $token : '';
		$entry_id = '' !== $token ? Merge_Tags::entry_from_token( $form_id, $token ) : 0;
		$entry    = $entry_id ? Entries_Repository::find( $entry_id ) : null;
		$values   = $entry && $entry['form_id'] === $form_id ? $entry['values'] : array();
		$message  = Merge_Tags::replace( (string) $form['settings']['success_message'], $form, $values, $values ? $entry_id : 0 );
		/**
		 * Filter the confirmation message shown after a submission.
		 *
		 * @param string                    $message Plain-text message (escaped on output).
		 * @param array<string, mixed>      $form    Form.
		 * @param array<string, mixed>|null $entry   The entry, when the signed token was valid.
		 */
		$message = (string) apply_filters( 'fennec_forms_success_message', $message, $form, $values ? $entry : null );
		return sprintf(
			'<div class="fennec-form fennec-form--success" id="%s" role="status" tabindex="-1"><p>%s</p></div>',
			esc_attr( 'fennec-form-' . $form_id ),
			nl2br( esc_html( $message ) )
		);
	}

	/**
	 * Whether the current visitor may see and submit a form. Checked when
	 * rendering and again when handling a submission, so hiding the markup is
	 * never the only protection.
	 *
	 * @param array<string, mixed> $form Form.
	 */
	public static function can_view( array $form ): bool {
		/**
		 * Whether the current visitor may view and submit this form (e.g. Fennec Members: members-only forms).
		 *
		 * @param bool                 $can  Default true.
		 * @param array<string, mixed> $form Form.
		 */
		return (bool) apply_filters( 'fennec_forms_can_view_form', true, $form );
	}

	/**
	 * @param list<array<string, mixed>> $fields Definitions.
	 */
	private static function needs_multipart( array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( Fields::type( $field )->needs_multipart() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Split fields into steps at page breaks. A break's label titles the step after it.
	 *
	 * @param list<array<string, mixed>> $fields Definitions.
	 * @return list<array{title: string, fields: list<array<string, mixed>>}>
	 */
	public static function steps( array $fields ): array {
		$steps = array(
			array(
				'title'  => '',
				'fields' => array(),
			),
		);
		foreach ( $fields as $field ) {
			if ( 'page_break' === ( $field['type'] ?? '' ) ) {
				$steps[] = array(
					'title'  => (string) $field['label'],
					'fields' => array(),
				);
				continue;
			}
			$steps[ count( $steps ) - 1 ]['fields'][] = $field;
		}
		$non_empty = array_values( array_filter( $steps, static fn( array $step ): bool => array() !== $step['fields'] ) );
		return array() !== $non_empty ? $non_empty : $steps;
	}

	/**
	 * One field: wrapper, label or legend, help text, control, error.
	 *
	 * @param int                  $form_id Form ID.
	 * @param array<string, mixed> $field   Field definition.
	 * @param mixed                $value   Submitted value (on error re-render).
	 * @param string               $error   Error message.
	 */
	private static function field( int $form_id, array $field, $value, string $error ): string {
		$type      = Fields::type( $field );
		$id        = self::field_id( $form_id, $field['key'] );
		$required  = ! empty( $field['required'] );
		$desc      = trim( (string) ( $field['description'] ?? '' ) );
		$described = array_filter( array( '' !== $desc ? $id . '-desc' : '', '' !== $error ? $id . '-error' : '' ) );
		$aria      = ( '' !== $error ? ' aria-invalid="true"' : '' ) . ( $described ? sprintf( ' aria-describedby="%s"', esc_attr( implode( ' ', $described ) ) ) : '' );
		// A conditional field may be hidden: front.js makes it required only while it shows, and the server decides again.
		$req_attr = $required ? ( empty( $field['conditions'] ) ? ' required aria-required="true"' : ' data-fennec-required="1"' ) : '';
		$ctx      = array(
			'id'            => $id,
			'name'          => 'fennec_f[' . $field['key'] . ']',
			'attrs'         => $req_attr . ( $type->uses_fieldset() ? '' : $aria ),
			'required_attr' => $req_attr,
		);

		if ( 'hidden' === $field['type'] ) {
			return $type->render( $field, $value, $ctx );
		}

		/**
		 * Extra attributes for a field's wrapper element (e.g. data-* for front-end behavior).
		 *
		 * @param array<string, string> $attributes Attribute => value (escaped on output).
		 * @param array<string, mixed>  $field      Field definition.
		 * @param int                   $form_id    Form ID.
		 */
		$extra = (array) apply_filters( 'fennec_forms_field_attributes', array(), $field, $form_id );
		$attrs = '';
		foreach ( $extra as $attr_name => $attr_value ) {
			$attrs .= sprintf( ' %s="%s"', esc_attr( sanitize_key( (string) $attr_name ) ), esc_attr( (string) $attr_value ) );
		}

		$width   = in_array( $field['width'] ?? '', Fields::WIDTHS, true ) ? $field['width'] : 'full';
		$classes = sprintf( 'fennec-form__field fennec-form__field--%s fennec-form__field--w-%s%s', sanitize_html_class( (string) $field['type'] ), sanitize_html_class( $width ), '' !== $error ? ' has-error' : '' );
		$html    = sprintf( '<div class="%s" id="%s" data-fennec-key="%s"%s>', esc_attr( $classes ), esc_attr( $id . '-wrap' ), esc_attr( $field['key'] ), $attrs );

		$desc_html  = '' !== $desc ? sprintf( '<p class="fennec-form__desc" id="%s">%s</p>', esc_attr( $id . '-desc' ), nl2br( esc_html( $desc ) ) ) : '';
		$error_html = '' !== $error ? sprintf( '<p class="fennec-form__error" id="%s">%s</p>', esc_attr( $id . '-error' ), esc_html( $error ) ) : '';
		$marker     = $required ? ' <span class="fennec-form__required" aria-hidden="true">*</span>' : '';

		// Each field type escapes its own markup; it is also passed through wp_kses() here,
		// where it is assembled, and the whole form again in output().
		$control = wp_kses( $type->render( $field, $value, $ctx ), self::allowed_html() );

		if ( ! $type->is_input() ) {
			return $html . $control . $desc_html . '</div>';
		}

		if ( $type->uses_fieldset() ) {
			return $html . sprintf( '<fieldset%s><legend class="fennec-form__label">%s%s</legend>%s%s</fieldset>', $aria, esc_html( $field['label'] ), $marker, $control, $desc_html ) . $error_html . '</div>';
		}

		return $html
			. sprintf( '<label class="fennec-form__label" for="%s">%s%s</label>', esc_attr( $id ), esc_html( $field['label'] ), $marker )
			. $control
			. $desc_html
			. $error_html
			. '</div>';
	}

	/**
	 * @param int    $form_id Form ID.
	 * @param string $key     Field key.
	 */
	private static function field_id( int $form_id, string $key ): string {
		return 'fennec-' . $form_id . '-' . $key;
	}

	/**
	 * @param string $message Message for administrators.
	 */
	private static function admin_note( string $message ): string {
		return '<p class="fennec-form__admin-note">' . esc_html( $message ) . '</p>';
	}
}
