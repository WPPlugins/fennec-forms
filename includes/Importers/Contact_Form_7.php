<?php
/**
 * Contact Form 7 importer.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Importers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Forms are `wpcf7_contact_form` posts; the form template (form-tags such as
 * `[text* your-name placeholder "Jane"]`) is in the `_form` meta, mail settings
 * in `_mail` / `_mail_2`, messages in `_messages`. Contact Form 7 does not store
 * entries.
 */
final class Contact_Form_7 extends Source {

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'cf7';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Contact Form 7';
	}

	/**
	 * {@inheritDoc}
	 */
	public function forms(): array {
		$posts = get_posts(
			array(
				'post_type'   => 'wpcf7_contact_form',
				'post_status' => array( 'publish', 'draft', 'private' ),
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'numberposts' => -1,
			)
		);
		$out   = array();
		foreach ( $posts as $post ) {
			$out[] = array(
				'id'      => (string) $post->ID,
				'title'   => (string) $post->post_title,
				'entries' => 0,
			);
		}
		return $out;
	}

	/**
	 * Raw form data, or null.
	 *
	 * @param string $id Source form ID.
	 * @return array<string, mixed>|null
	 */
	public function load( string $id ): ?array {
		$post = get_post( (int) $id );
		if ( ! $post || 'wpcf7_contact_form' !== $post->post_type ) {
			return null;
		}
		return array(
			'title'    => $post->post_title,
			'form'     => (string) get_post_meta( $post->ID, '_form', true ),
			'mail'     => (array) get_post_meta( $post->ID, '_mail', true ),
			'mail_2'   => (array) get_post_meta( $post->ID, '_mail_2', true ),
			'messages' => (array) get_post_meta( $post->ID, '_messages', true ),
		);
	}

	/**
	 * Parse a form template into tags, each with the label text in front of it.
	 *
	 * @param string $template Form template.
	 * @return list<array{type: string, required: bool, name: string, options: list<string>, values: list<string>, label: string, content: string}>
	 */
	public static function parse( string $template ): array {
		$tags = array();
		if ( ! preg_match_all( '/\[([a-z_]+)(\*?)(?:\s+([^\]]*))?\](?:([^\[]*)\[\/\1\])?/i', $template, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $tags;
		}
		$last = 0;
		foreach ( $found as $match ) {
			$offset = (int) $match[0][1];
			$before = substr( $template, $last, $offset - $last );
			$last   = $offset + strlen( (string) $match[0][0] );

			preg_match_all( '/"[^"]*"|\'[^\']*\'|\S+/', (string) ( $match[3][0] ?? '' ), $tokens );
			$name    = '';
			$options = array();
			$values  = array();
			foreach ( $tokens[0] as $token ) {
				if ( '"' === $token[0] || "'" === $token[0] ) {
					$values[] = substr( $token, 1, -1 );
				} elseif ( '' === $name && false === strpos( $token, ':' ) ) {
					$name = $token;
				} else {
					$options[] = $token;
				}
			}

			$label = '';
			if ( preg_match( '/<label[^>]*>((?:(?!<label).)*)$/is', $before, $open ) ) {
				$label = Mapped_Form::text( $open[1] );
			}
			if ( '' === $label ) {
				$lines = array_values( array_filter( array_map( 'trim', explode( "\n", Mapped_Form::text( $before ) ) ) ) );
				$label = (string) end( $lines );
			}

			$tags[] = array(
				'type'     => strtolower( (string) $match[1][0] ),
				'required' => '*' === ( $match[2][0] ?? '' ),
				'name'     => $name,
				'options'  => $options,
				'values'   => $values,
				'label'    => $label,
				'content'  => trim( (string) ( $match[4][0] ?? '' ) ),
			);
		}
		return $tags;
	}

	/**
	 * Translate a raw form (pure).
	 *
	 * @param array<string, mixed> $raw Raw form.
	 */
	public function map( array $raw ): Mapped_Form {
		$m        = new Mapped_Form();
		$m->title = '' !== trim( (string) ( $raw['title'] ?? '' ) ) ? sanitize_text_field( (string) $raw['title'] ) : __( 'Imported Contact Form 7 form', 'fennec-forms' );

		foreach ( self::parse( (string) ( $raw['form'] ?? '' ) ) as $tag ) {
			$this->field( $m, $tag );
		}

		$ok = (string) ( $raw['messages']['mail_sent_ok'] ?? '' );
		if ( '' !== $ok ) {
			$m->settings['success_message'] = sanitize_textarea_field( $ok );
		}
		$this->mail( $m, (array) ( $raw['mail'] ?? array() ), (array) ( $raw['mail_2'] ?? array() ) );
		$m->note( 'notes', __( 'Contact Form 7 does not keep entries, so there are none to import. If you used Flamingo, its messages stay in Flamingo.', 'fennec-forms' ) );
		return $m;
	}

	/**
	 * @param Mapped_Form          $m   Target.
	 * @param array<string, mixed> $tag Parsed tag.
	 */
	private function field( Mapped_Form $m, array $tag ): void {
		$type = (string) $tag['type'];
		if ( 'submit' === $type ) {
			$m->settings['submit_label'] = sanitize_text_field( (string) ( $tag['values'][0] ?? '' ) );
			return;
		}
		$name  = (string) $tag['name'];
		$label = '' !== $tag['label'] ? sanitize_text_field( (string) $tag['label'] ) : Mapped_Form::humanize( $name );
		$skip  = array(
			'quiz'      => __( 'Quiz — Fennec Forms blocks spam without quizzes (honeypot, timing, rate limit, optional Turnstile, hCaptcha or reCAPTCHA).', 'fennec-forms' ),
			'captchac'  => __( 'Really Simple CAPTCHA — turn on Turnstile, hCaptcha or reCAPTCHA in Fennec Forms → Settings instead.', 'fennec-forms' ),
			'captchar'  => '',
			'recaptcha' => __( 'reCAPTCHA — turn it on for all forms in Fennec Forms → Settings.', 'fennec-forms' ),
			'response'  => '',
			'count'     => '',
		);
		if ( '' === $name || isset( $skip[ $type ] ) ) {
			if ( '' !== ( $skip[ $type ] ?? '' ) ) {
				/* translators: 1: field label, 2: reason */
				$m->note( 'skipped', sprintf( __( '"%1$s": %2$s', 'fennec-forms' ), $label, $skip[ $type ] ) );
			}
			return;
		}

		$has_placeholder = in_array( 'placeholder', $tag['options'], true ) || in_array( 'watermark', $tag['options'], true );
		$def             = array(
			'key'         => $m->key_for( $name ),
			'label'       => $label,
			'required'    => (bool) $tag['required'],
			'placeholder' => $has_placeholder ? sanitize_text_field( (string) ( $tag['values'][0] ?? '' ) ) : '',
		);
		$map             = array(
			'text'       => 'text',
			'email'      => 'email',
			'url'        => 'url',
			'tel'        => 'phone',
			'number'     => 'number',
			'range'      => 'number',
			'date'       => 'date',
			'textarea'   => 'textarea',
			'select'     => 'select',
			'checkbox'   => 'checkbox',
			'radio'      => 'radio',
			'acceptance' => 'consent',
			'file'       => 'file',
			'hidden'     => 'hidden',
		);
		if ( ! isset( $map[ $type ] ) ) {
			$def['type'] = 'text';
			/* translators: 1: field label, 2: form-tag type */
			$m->note( 'mapped', sprintf( __( '"%1$s": Contact Form 7 [%2$s] tag → Single line text.', 'fennec-forms' ), $label, $type ) );
		} else {
			$def['type'] = $map[ $type ];
		}

		switch ( $def['type'] ) {
			case 'select':
			case 'checkbox':
			case 'radio':
				$choices = array();
				foreach ( $tag['values'] as $value ) {
					// "Sales|sales@example.com": the part after the bar only told CF7 whom to email. Never publish it.
					$parts = array_map( 'trim', explode( '|', $value, 2 ) );
					if ( is_email( $parts[1] ?? '' ) ) {
						$value = $parts[0];
						/* translators: 1: field label, 2: choice */
						$m->note( 'skipped', sprintf( __( '"%1$s": the email address behind the choice "%2$s" was left out. Each form sends one admin email, whatever the visitor chose.', 'fennec-forms' ), $label, $value ) );
					}
					$choices[] = sanitize_text_field( $value );
				}
				$def['options'] = array_values( array_filter( $choices ) );
				if ( array() === $def['options'] ) {
					/* translators: %s: field label */
					$m->note( 'skipped', sprintf( __( '"%s": no choices, so it was left out.', 'fennec-forms' ), $label ) );
					return;
				}
				if ( 'select' === $type && in_array( 'multiple', $tag['options'], true ) ) {
					$def['type'] = 'checkbox';
					/* translators: %s: field label */
					$m->note( 'mapped', sprintf( __( '"%s": multi-select dropdown → Checkboxes.', 'fennec-forms' ), $label ) );
				}
				if ( 'checkbox' === $type && in_array( 'exclusive', $tag['options'], true ) ) {
					$def['type'] = 'radio';
					/* translators: %s: field label */
					$m->note( 'mapped', sprintf( __( '"%s": exclusive checkboxes → Radio buttons.', 'fennec-forms' ), $label ) );
				}
				$def['placeholder'] = '';
				break;
			case 'number':
				$def['config'] = array();
				foreach ( $tag['options'] as $option ) {
					if ( preg_match( '/^(min|max|step):(-?[\d.]+)$/', $option, $hit ) ) {
						$def['config'][ $hit[1] ] = $hit[2];
					}
				}
				if ( 'range' === $type ) {
					/* translators: %s: field label */
					$m->note( 'mapped', sprintf( __( '"%s": slider → Number (same limits).', 'fennec-forms' ), $label ) );
				}
				break;
			case 'consent':
				$text          = '' !== $tag['content'] ? Mapped_Form::text( (string) $tag['content'] ) : $label;
				$def['config'] = array( 'text' => $text );
				$def['label']  = '' !== $tag['label'] ? $label : __( 'Consent', 'fennec-forms' );
				// CF7 acceptance boxes are required unless marked optional.
				$def['required'] = ! in_array( 'optional', $tag['options'], true );
				break;
			case 'file':
				$def['config'] = array();
				foreach ( $tag['options'] as $option ) {
					if ( preg_match( '/^filetypes:(.+)$/', $option, $hit ) ) {
						$def['config']['types'] = str_replace( '|', ',', $hit[1] );
					}
					if ( preg_match( '/^limit:(\d+)(kb|mb)?$/i', $option, $hit ) ) {
						$bytes                   = (int) $hit[1] * ( 'mb' === strtolower( $hit[2] ?? '' ) ? 1048576 : ( 'kb' === strtolower( $hit[2] ?? '' ) ? 1024 : 1 ) );
						$def['config']['max_mb'] = max( 1, (int) ceil( $bytes / 1048576 ) );
					}
				}
				break;
			case 'hidden':
				$def['placeholder'] = sanitize_text_field( (string) ( $tag['values'][0] ?? '' ) );
				break;
		}

		$m->add(
			$name,
			$type,
			$def,
			array( 'consent_text' => (string) ( $def['config']['text'] ?? 'yes' ) )
		);
	}

	/**
	 * Mail → admin notification; Mail (2) → confirmation to the submitter.
	 *
	 * @param Mapped_Form          $m      Target.
	 * @param array<string, mixed> $mail   Mail.
	 * @param array<string, mixed> $mail_2 Mail (2).
	 */
	private function mail( Mapped_Form $m, array $mail, array $mail_2 ): void {
		$m->settings['notify_enabled'] = false;
		if ( array() !== $mail && ( ! array_key_exists( 'active', $mail ) || ! empty( $mail['active'] ) ) ) {
			$emails  = array();
			$dropped = array();
			foreach ( explode( ',', (string) ( $mail['recipient'] ?? '' ) ) as $to ) {
				$to = trim( $to );
				if ( '[_site_admin_email]' === $to ) {
					$emails[] = function_exists( 'get_option' ) ? (string) get_option( 'admin_email' ) : '';
				} elseif ( is_email( $to ) ) {
					$emails[] = $to;
				} elseif ( '' !== $to ) {
					$dropped[] = $to;
				}
			}
			$m->settings['notify_enabled'] = true;
			$m->settings['notify_to']      = implode( ', ', array_filter( $emails ) );
			$m->settings['notify_subject'] = self::tags( $m, sanitize_text_field( (string) ( $mail['subject'] ?? '' ) ) );
			$m->settings['notify_message'] = self::tags( $m, self::body( $mail ) );
			$m->note( 'notifications', __( 'Mail → admin notification.', 'fennec-forms' ) );
			$m->note_recipients( $emails, $dropped );
		}
		if ( ! empty( $mail_2['active'] ) ) {
			if ( preg_match( '/^\[([\w-]+)\]$/', trim( (string) ( $mail_2['recipient'] ?? '' ) ), $hit ) && '' !== $m->key_of( $hit[1] ) ) {
				$m->settings['confirm_enabled'] = true;
				$m->settings['confirm_field']   = $m->key_of( $hit[1] );
				$m->settings['confirm_subject'] = self::tags( $m, sanitize_text_field( (string) ( $mail_2['subject'] ?? '' ) ) );
				$m->settings['confirm_message'] = self::tags( $m, self::body( $mail_2 ) );
				$m->note( 'notifications', __( 'Mail (2) → confirmation email to the person who submitted.', 'fennec-forms' ) );
			} else {
				$m->note( 'notifications', __( 'Mail (2) was not imported: it is not sent to an email field on the form.', 'fennec-forms' ) );
			}
		}
	}

	/**
	 * Plain-text mail body.
	 *
	 * @param array<string, mixed> $mail Mail settings.
	 */
	private static function body( array $mail ): string {
		return Mapped_Form::text( (string) ( $mail['body'] ?? '' ) );
	}

	/**
	 * Mail-tags ([your-name], [_site_title]) → Fennec merge tags.
	 *
	 * @param Mapped_Form $m    Form.
	 * @param string      $text Text.
	 */
	private static function tags( Mapped_Form $m, string $text ): string {
		$text = strtr(
			$text,
			array(
				'[_site_title]'       => '{site_name}',
				'[_site_url]'         => '{site_url}',
				'[_date]'             => '{date}',
				'[_site_admin_email]' => '',
			)
		);
		return (string) preg_replace_callback(
			'/\[([\w-]+)\]/',
			static function ( array $hit ) use ( $m ): string {
				$key = $m->key_of( $hit[1] );
				return '' !== $key ? '{field:' . $key . '}' : $hit[0];
			},
			$text
		);
	}
}
