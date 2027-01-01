<?php
/**
 * WPForms (Lite and Pro) importer.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Importers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Forms are `wpforms` posts whose post_content is JSON (the same JSON as a
 * WPForms export file). WPForms Pro keeps entries in {prefix}wpforms_entries;
 * Lite does not store entries locally.
 */
final class WPForms extends Source {

	private const OPERATORS = array(
		'==' => 'is',
		'!=' => 'is_not',
		'e'  => 'empty',
		'!e' => 'not_empty',
		'c'  => 'contains',
		'!c' => 'not_contains',
		'^'  => 'contains',
		'~'  => 'contains',
		'>'  => 'gt',
		'<'  => 'lt',
	);

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'wpforms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'WPForms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function forms(): array {
		global $wpdb;
		$posts   = get_posts(
			array(
				'post_type'   => 'wpforms',
				'post_status' => array( 'publish', 'draft', 'private', 'pending' ),
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'numberposts' => -1,
			)
		);
		$entries = array();
		if ( $this->stores_entries() ) {
			$key     = self::cache_key( 'entry_counts', array() );
			$entries = wp_cache_get( $key, self::CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- read-only import of WPForms Pro's entries table, read directly so the import also works when WPForms is inactive (its entry API is then unavailable); prepared and cached for one minute.
				$entries = $wpdb->get_results( $wpdb->prepare( "SELECT form_id, COUNT(*) AS n FROM %i WHERE status NOT IN ('trash','spam') GROUP BY form_id", $wpdb->prefix . 'wpforms_entries' ), ARRAY_A );
				wp_cache_set( $key, $entries, self::CACHE_GROUP, self::CACHE_TTL );
			}
		}
		$counts = array();
		foreach ( is_array( $entries ) ? $entries : array() as $row ) {
			$counts[ (int) $row['form_id'] ] = (int) $row['n'];
		}
		$out = array();
		foreach ( $posts as $post ) {
			$out[] = array(
				'id'      => (string) $post->ID,
				'title'   => '' !== (string) $post->post_title ? (string) $post->post_title : __( '(no title)', 'fennec-forms' ),
				'entries' => $counts[ (int) $post->ID ] ?? 0,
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
		$data = $post instanceof \WP_Post && 'wpforms' === $post->post_type ? json_decode( (string) $post->post_content, true ) : null;
		return is_array( $data ) ? $data : null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function stores_entries(): bool {
		global $wpdb;
		return self::table_exists( $wpdb->prefix . 'wpforms_entries' );
	}

	/**
	 * Whether decoded JSON looks like a WPForms form.
	 *
	 * @param mixed $data Decoded JSON item.
	 */
	public static function is_form( $data ): bool {
		return is_array( $data ) && isset( $data['fields'] ) && is_array( $data['settings'] ?? null ) && array_key_exists( 'form_title', $data['settings'] );
	}

	/**
	 * Translate a raw form (pure).
	 *
	 * @param array<string, mixed> $raw Raw form.
	 */
	public function map( array $raw ): Mapped_Form {
		$m        = new Mapped_Form();
		$settings = (array) ( $raw['settings'] ?? array() );
		$m->title = '' !== trim( Mapped_Form::str( $settings['form_title'] ?? '' ) ) ? sanitize_text_field( Mapped_Form::str( $settings['form_title'] ?? '' ) ) : __( 'Imported WPForms form', 'fennec-forms' );

		$logic = array();
		foreach ( (array) ( $raw['fields'] ?? array() ) as $source_id => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$source_id = Mapped_Form::str( $field['id'] ?? $source_id );
			if ( $this->field( $m, $source_id, $field ) && ! empty( $field['conditional_logic'] ) ) {
				$logic[ count( $m->fields ) - 1 ] = $field;
			}
		}
		// Conditions refer to other fields by key, so apply them once every field has one.
		$all = $m->fields;
		foreach ( $logic as $index => $field ) {
			$m->fields = array_slice( $all, 0, $index + 1 );
			$this->conditions( $m, $field );
			$all[ $index ] = $m->fields[ $index ];
		}
		$m->fields = $all;

		$m->settings['submit_label'] = sanitize_text_field( Mapped_Form::str( $settings['submit_text'] ?? '' ) );
		$this->confirmations( $m, (array) ( $settings['confirmations'] ?? array() ) );
		$this->notifications( $m, $settings );
		if ( array_intersect( array( 'product', 'total' ), array_column( $m->fields, 'type' ) ) ) {
			$m->note( 'notes', __( 'Copied entries keep the amounts that were entered, but not whether they were paid: look that up in WPForms or Stripe.', 'fennec-forms' ) );
		}
		return $m;
	}

	/**
	 * Map one field. Returns whether it was added.
	 *
	 * @param Mapped_Form          $m         Target.
	 * @param string               $source_id WPForms field ID.
	 * @param array<string, mixed> $f         WPForms field.
	 */
	private function field( Mapped_Form $m, string $source_id, array $f ): bool {
		$type = Mapped_Form::str( $f['type'] ?? 'text' );
		if ( 'pagebreak' === $type ) {
			if ( in_array( Mapped_Form::str( $f['position'] ?? '' ), array( 'top', 'bottom' ), true ) ) {
				return false; // Wrapper markers, not real breaks.
			}
			$f['label'] = '' !== trim( Mapped_Form::str( $f['title'] ?? '' ) ) ? Mapped_Form::str( $f['title'] ?? '' ) : __( 'Next step', 'fennec-forms' );
		}
		$label = Mapped_Form::text( Mapped_Form::str( $f['label'] ?? '' ) );
		$label = '' !== $label ? $label : Mapped_Form::humanize( $type );
		$base  = array(
			'label'       => $label,
			'required'    => ! empty( $f['required'] ),
			'description' => Mapped_Form::text( Mapped_Form::str( $f['description'] ?? '' ) ),
			'placeholder' => sanitize_text_field( Mapped_Form::str( $f['placeholder'] ?? '' ) ),
			'width'       => self::width( Mapped_Form::str( $f['css'] ?? '' ) ),
		);
		$same  = array( 'text', 'textarea', 'email', 'url', 'number', 'phone', 'select', 'radio', 'checkbox', 'hidden', 'address' );

		$choices = array();
		$options = array();
		foreach ( (array) ( $f['choices'] ?? array() ) as $choice_id => $choice ) {
			$choice_label = Mapped_Form::text( Mapped_Form::str( $choice['label'] ?? '' ) );
			if ( '' === $choice_label ) {
				continue;
			}
			$choices[ (string) $choice_id ] = $choice_label;
			$value                          = trim( Mapped_Form::str( $choice['value'] ?? '' ) );
			$options[]                      = '' !== $value && ! empty( $f['show_values'] ) ? $choice_label . ' | ' . $value : $choice_label;
		}

		$skip = array(
			'captcha'             => __( 'CAPTCHA — Fennec Forms protects every form with a honeypot, timing check, and rate limit; add Turnstile, hCaptcha or reCAPTCHA in Settings if you need more.', 'fennec-forms' ),
			'recaptcha'           => __( 'reCAPTCHA — turn it on for all forms in Fennec Forms → Settings.', 'fennec-forms' ),
			'turnstile'           => __( 'Turnstile — turn it on for all forms in Fennec Forms → Settings.', 'fennec-forms' ),
			'hcaptcha'            => __( 'hCaptcha — turn it on for all forms in Fennec Forms → Settings.', 'fennec-forms' ),
			'password'            => __( 'Password — storing passwords in form entries is not safe, so this field was left out.', 'fennec-forms' ),
			'signature'           => __( 'Signature — no signature field yet.', 'fennec-forms' ),
			'entry-preview'       => __( 'Entry preview — not needed; visitors see their answers on each step.', 'fennec-forms' ),
			'layout'              => __( 'Layout columns — the fields inside were imported one after another; use Half/Third width to lay them out.', 'fennec-forms' ),
			'repeater'            => __( 'Repeater — no repeating groups yet; the repeated fields were imported once.', 'fennec-forms' ),
			'likert_scale'        => __( 'Likert scale — no matrix field yet.', 'fennec-forms' ),
			'payment-coupon'      => __( 'Coupon — there is no coupon field.', 'fennec-forms' ),
			'payment-credit-card' => __( 'Credit card — not needed: visitors pay on Stripe\'s secure checkout page.', 'fennec-forms' ),
			'stripe-credit-card'  => __( 'Stripe credit card — not needed: visitors pay on Stripe\'s secure checkout page.', 'fennec-forms' ),
			'square'              => __( 'Square — only Stripe is supported.', 'fennec-forms' ),
			'paypal-commerce'     => __( 'PayPal — only Stripe is supported.', 'fennec-forms' ),
		);
		if ( isset( $skip[ $type ] ) ) {
			/* translators: 1: field label, 2: reason */
			$m->note( 'skipped', sprintf( __( '"%1$s": %2$s', 'fennec-forms' ), $label, $skip[ $type ] ) );
			return false;
		}

		$key = $m->key_for( $label );
		$def = array_merge( $base, array( 'key' => $key ) );

		if ( in_array( $type, $same, true ) ) {
			$def['type'] = $type;
			if ( 'select' === $type && ! empty( $f['multiple'] ) ) {
				$def['type'] = 'checkbox';
				/* translators: %s: field label */
				$m->note( 'mapped', sprintf( __( '"%s": multi-select dropdown → Checkboxes.', 'fennec-forms' ), $label ) );
			}
			if ( in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
				$def['options'] = $options;
				if ( array() === $options ) {
					/* translators: %s: field label */
					$m->note( 'skipped', sprintf( __( '"%s": no choices, so it was left out.', 'fennec-forms' ), $label ) );
					return false;
				}
			}
			if ( 'number' === $type ) {
				$def['config'] = array_filter(
					array(
						'min' => $f['min'] ?? '',
						'max' => $f['max'] ?? '',
					),
					'is_numeric'
				);
			}
			if ( 'hidden' === $type ) {
				$def['placeholder'] = sanitize_text_field( Mapped_Form::str( $f['default_value'] ?? '' ) );
			}
			if ( 'address' === $type ) {
				$def['placeholder'] = '';
			}
			$m->add( $source_id, $type, $def, array( 'choices' => $choices ) );
			return true;
		}

		switch ( $type ) {
			case 'name':
				$def['type']   = 'name';
				$def['config'] = array( 'format' => 'simple' === ( $f['format'] ?? '' ) ? 'full' : 'first_last' );
				if ( 'first-middle-last' === ( $f['format'] ?? '' ) ) {
					/* translators: %s: field label */
					$m->note( 'mapped', sprintf( __( '"%s": middle name dropped (first and last kept).', 'fennec-forms' ), $label ) );
				}
				break;
			case 'richtext':
				$def['type'] = 'textarea';
				/* translators: %s: field label */
				$m->note( 'mapped', sprintf( __( '"%s": rich text → Paragraph text (plain text).', 'fennec-forms' ), $label ) );
				break;
			case 'number-slider':
				$def['type']   = 'number';
				$def['config'] = array_filter(
					array(
						'min'  => $f['min'] ?? '',
						'max'  => $f['max'] ?? '',
						'step' => $f['step'] ?? '',
					),
					'is_numeric'
				);
				/* translators: %s: field label */
				$m->note( 'mapped', sprintf( __( '"%s": slider → Number (same limits).', 'fennec-forms' ), $label ) );
				break;
			case 'gdpr-checkbox':
				$def['type']   = 'consent';
				$def['config'] = array( 'text' => array() !== $choices ? (string) reset( $choices ) : $label );
				$choices       = array();
				break;
			case 'date-time':
				$format      = Mapped_Form::str( $f['format'] ?? 'date-time' );
				$def['type'] = 'time' === $format ? 'time' : 'date';
				if ( 'date-time' === $format ) {
					/* translators: %s: field label */
					$m->note( 'mapped', sprintf( __( '"%s": date and time → Date (add a Time field if you need the time).', 'fennec-forms' ), $label ) );
				}
				break;
			case 'html':
				$def['type']   = 'html';
				$def['config'] = array( 'content' => Mapped_Form::str( $f['code'] ?? '' ) );
				break;
			case 'content':
				$def['type']   = 'html';
				$def['config'] = array( 'content' => Mapped_Form::str( $f['content'] ?? '' ) );
				break;
			case 'divider':
				$def['type'] = 'section';
				break;
			case 'pagebreak':
				$def['type'] = 'page_break';
				break;
			case 'file-upload':
				$def['type']   = 'file';
				$def['config'] = array_filter(
					array(
						'types'    => str_replace( ' ', '', Mapped_Form::str( $f['extensions'] ?? '' ) ),
						'max_mb'   => is_numeric( $f['max_size'] ?? '' ) ? $f['max_size'] : '',
						'multiple' => (int) ( $f['max_file_number'] ?? 1 ) > 1,
					)
				);
				break;
			case 'payment-single':
				$def['type']   = 'product';
				$def['config'] = array( 'price' => Mapped_Form::str( $f['price'] ?? '' ) );
				// WPForms charges a single item on every entry.
				$def['required'] = true;
				break;
			case 'payment-multiple':
			case 'payment-select':
				$def['type'] = 'product';
				$lines       = array();
				foreach ( (array) ( $f['choices'] ?? array() ) as $choice ) {
					$lines[] = Mapped_Form::text( Mapped_Form::str( $choice['label'] ?? '' ) ) . ' | ' . Mapped_Form::str( $choice['value'] ?? '0' );
				}
				$def['config'] = array(
					'choices' => implode( "\n", $lines ),
					'display' => 'payment-select' === $type ? 'select' : 'radio',
				);
				break;
			case 'payment-checkbox':
				$def['type']    = 'checkbox';
				$def['options'] = $options;
				/* translators: %s: field label */
				$m->note( 'mapped', sprintf( __( '"%s": priced checkboxes → Checkboxes without prices. Use one Product field (with a quantity) per item to charge for them.', 'fennec-forms' ), $label ) );
				break;
			case 'payment-total':
				$def['type'] = 'total';
				break;
			case 'rating':
				$scale          = max( 2, min( 10, (int) ( $f['scale'] ?? 5 ) ) );
				$def['type']    = 'radio';
				$def['options'] = array_map( 'strval', range( 1, $scale ) );
				/* translators: 1: field label, 2: scale */
				$m->note( 'mapped', sprintf( __( '"%1$s": rating → Radio buttons 1–%2$d.', 'fennec-forms' ), $label, $scale ) );
				break;
			case 'net_promoter_score':
				$def['type']    = 'radio';
				$def['options'] = array_map( 'strval', range( 0, 10 ) );
				/* translators: %s: field label */
				$m->note( 'mapped', sprintf( __( '"%s": Net Promoter Score → Radio buttons 0–10.', 'fennec-forms' ), $label ) );
				break;
			default:
				$def['type'] = 'text';
				/* translators: 1: field label, 2: WPForms field type */
				$m->note( 'mapped', sprintf( __( '"%1$s": WPForms "%2$s" field → Single line text.', 'fennec-forms' ), $label, $type ) );
		}

		$m->add(
			$source_id,
			$type,
			$def,
			array(
				'choices'      => $choices,
				'consent_text' => Mapped_Form::str( $def['config']['text'] ?? 'yes' ),
				'format'       => Mapped_Form::str( $def['config']['format'] ?? '' ),
			)
		);
		return true;
	}

	/**
	 * CSS classes like "wpforms-one-half" to a column width.
	 *
	 * @param string $css Classes.
	 */
	private static function width( string $css ): string {
		if ( false !== strpos( $css, 'one-half' ) ) {
			return 'half';
		}
		if ( false !== strpos( $css, 'one-third' ) ) {
			return 'third';
		}
		return 'full';
	}

	/**
	 * Conditional logic: groups are OR-ed, rules inside a group are AND-ed.
	 *
	 * @param Mapped_Form          $m Target (last field is the one being processed).
	 * @param array<string, mixed> $f WPForms field.
	 */
	private function conditions( Mapped_Form $m, array $f ): void {
		$label  = (string) end( $m->fields )['label'];
		$groups = array_values( array_filter( array_map( static fn( $g ): array => array_values( (array) $g ), (array) ( $f['conditionals'] ?? array() ) ) ) );
		if ( array() === $groups ) {
			return;
		}
		$lossy = array();
		if ( 1 === count( $groups ) ) {
			$match = 'all';
			$rules = $groups[0];
		} elseif ( max( array_map( 'count', $groups ) ) === 1 ) {
			$match = 'any';
			$rules = array_merge( ...$groups );
		} else {
			$match = 'all';
			$rules = $groups[0];
			/* translators: %s: field label */
			$lossy[] = sprintf( __( '"%s": only the first group of rules was kept (Fennec matches all or any rules, not groups of groups).', 'fennec-forms' ), $label );
		}

		$out = array();
		foreach ( $rules as $rule ) {
			$source   = Mapped_Form::str( $rule['field'] ?? '' );
			$operator = Mapped_Form::str( $rule['operator'] ?? '==' );
			$value    = Mapped_Form::str( $rule['value'] ?? '' );
			$meta     = $m->map[ $source ] ?? null;
			if ( null !== $meta && isset( $meta['choices'][ $value ] ) ) {
				$value = (string) $meta['choices'][ $value ];
			}
			if ( in_array( $operator, array( '^', '~' ), true ) ) {
				/* translators: %s: field label */
				$lossy[] = sprintf( __( '"%s": "starts with" / "ends with" became "contains".', 'fennec-forms' ), $label );
			}
			$out[] = array(
				'field'    => $m->key_of( $source ),
				'operator' => self::OPERATORS[ $operator ] ?? 'is',
				'value'    => $value,
			);
		}
		$action = 'hide' === ( $f['conditional_type'] ?? 'show' ) ? 'hide' : 'show';
		$m->set_conditions( $label, $action, $match, $out, array_values( array_unique( $lossy ) ) );
	}

	/**
	 * First confirmation → message or redirect.
	 *
	 * @param Mapped_Form                         $m             Target.
	 * @param array<string, array<string, mixed>> $confirmations WPForms confirmations.
	 */
	private function confirmations( Mapped_Form $m, array $confirmations ): void {
		$first = reset( $confirmations );
		if ( ! is_array( $first ) ) {
			return;
		}
		$type = Mapped_Form::str( $first['type'] ?? 'message' );
		if ( 'redirect' === $type && '' !== Mapped_Form::str( $first['redirect'] ?? '' ) ) {
			$m->settings['confirmation'] = 'redirect';
			$m->settings['redirect_url'] = self::tags( $m, Mapped_Form::str( $first['redirect'] ?? '' ) );
		} elseif ( 'page' === $type && function_exists( 'get_permalink' ) && (int) ( $first['page'] ?? 0 ) > 0 ) {
			$m->settings['confirmation'] = 'redirect';
			$m->settings['redirect_url'] = (string) get_permalink( (int) $first['page'] );
		} else {
			$m->settings['success_message'] = self::tags( $m, Mapped_Form::text( Mapped_Form::str( $first['message'] ?? '' ) ) );
		}
		if ( count( $confirmations ) > 1 ) {
			$m->note( 'notes', __( 'Only the first confirmation was imported (conditional confirmations are not supported yet).', 'fennec-forms' ) );
		}
	}

	/**
	 * Admin notification + submitter confirmation email.
	 *
	 * @param Mapped_Form          $m        Target.
	 * @param array<string, mixed> $settings WPForms settings.
	 */
	private function notifications( Mapped_Form $m, array $settings ): void {
		$list                          = array_values( array_filter( (array) ( $settings['notifications'] ?? array() ), 'is_array' ) );
		$enabled                       = ! array_key_exists( 'notification_enable', $settings ) || ! empty( $settings['notification_enable'] );
		$m->settings['notify_enabled'] = false;
		$admin_done                    = false;
		$confirm_done                  = false;

		foreach ( $list as $index => $n ) {
			$field_key = '';
			$emails    = array();
			$dropped   = array();
			foreach ( explode( ',', Mapped_Form::str( $n['email'] ?? '' ) ) as $to ) {
				$to = trim( $to );
				if ( preg_match( '/\{field_id="?(\d+)"?\}/', $to, $hit ) ) {
					$field_key = '' !== $field_key ? $field_key : $m->key_of( $hit[1] );
				} elseif ( '{admin_email}' === $to ) {
					$emails[] = function_exists( 'get_option' ) ? (string) get_option( 'admin_email' ) : '';
				} elseif ( '' !== $to && is_email( $to ) ) {
					$emails[] = $to;
				} elseif ( '' !== $to ) {
					$dropped[] = $to;
				}
			}
			$subject = self::tags( $m, sanitize_text_field( Mapped_Form::str( $n['subject'] ?? '' ) ) );
			$message = self::tags( $m, Mapped_Form::text( Mapped_Form::str( $n['message'] ?? '' ) ) );

			if ( '' !== $field_key && ! $confirm_done ) {
				$m->settings['confirm_enabled'] = $enabled;
				$m->settings['confirm_field']   = $field_key;
				$m->settings['confirm_subject'] = $subject;
				$m->settings['confirm_message'] = $message;
				$confirm_done                   = true;
				/* translators: %d: notification number */
				$m->note( 'notifications', sprintf( __( 'Notification %d → confirmation email to the person who submitted.', 'fennec-forms' ), $index + 1 ) );
			} elseif ( array() !== $emails && ! $admin_done ) {
				$m->settings['notify_enabled'] = $enabled;
				$m->settings['notify_to']      = implode( ', ', array_filter( $emails ) );
				$m->settings['notify_subject'] = $subject;
				$m->settings['notify_message'] = $message;
				$admin_done                    = true;
				/* translators: %d: notification number */
				$m->note( 'notifications', sprintf( __( 'Notification %d → admin notification.', 'fennec-forms' ), $index + 1 ) );
				$m->note_recipients( $emails, $dropped );
			} else {
				/* translators: %d: notification number */
				$m->note( 'notifications', sprintf( __( 'Notification %d was not imported (each form sends one admin email and one confirmation).', 'fennec-forms' ), $index + 1 ) );
			}
		}
		if ( ! $enabled && array() !== $list ) {
			$m->note( 'notifications', __( 'Notifications were turned off in WPForms, so they are off here too.', 'fennec-forms' ) );
		}
	}

	/**
	 * WPForms smart tags → Fennec merge tags.
	 *
	 * @param Mapped_Form $m    Form (for field keys).
	 * @param string      $text Text.
	 */
	private static function tags( Mapped_Form $m, string $text ): string {
		$text = (string) preg_replace_callback(
			'/\{field_(?:value_)?id="?(\d+)"?\}/',
			static function ( array $hit ) use ( $m ): string {
				$key = $m->key_of( $hit[1] );
				return '' !== $key ? '{field:' . $key . '}' : '';
			},
			$text
		);
		$text = (string) preg_replace( '/\{date[^}]*\}/', '{date}', $text );
		return strtr(
			$text,
			array(
				'{form_name}'   => '{form_title}',
				'{admin_email}' => '',
				'{entry_date}'  => '{date}',
			)
		);
	}

	/**
	 * Converted entries after a source entry ID, oldest first.
	 *
	 * @param string      $id     Source form ID.
	 * @param Mapped_Form $mapped Mapped form.
	 * @param int         $after  Last imported source entry ID.
	 * @param int         $limit  Batch size.
	 * @return list<array<string, mixed>>|\WP_Error
	 */
	public function entries( string $id, Mapped_Form $mapped, int $after, int $limit ): array|\WP_Error {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only import of WPForms Pro's entries table, read directly so the import also works when WPForms is inactive (its entry API is then unavailable); each batch is read once, so it is not cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE form_id = %d AND entry_id > %d ORDER BY entry_id ASC LIMIT %d', $wpdb->prefix . 'wpforms_entries', (int) $id, $after, $limit ),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'fennec_forms_import_read_failed', __( 'The entries could not be read from the database.', 'fennec-forms' ) );
		}
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$data  = json_decode( (string) $row['fields'], true );
			$out[] = array(
				'source_id'  => (int) $row['entry_id'],
				'values'     => self::entry_values( $mapped, is_array( $data ) ? $data : array() ),
				'created_at' => (string) $row['date'],
				'status'     => in_array( (string) $row['status'], array( 'spam', 'trash' ), true ) ? (string) $row['status'] : ( ! empty( $row['viewed'] ) ? 'read' : 'unread' ),
				'starred'    => ! empty( $row['starred'] ),
				'payment'    => array(),
			);
		}
		return $out;
	}

	/**
	 * Pure: one WPForms entry's `fields` JSON to Fennec values.
	 *
	 * @param Mapped_Form                         $mapped Mapped form.
	 * @param array<string, array<string, mixed>> $data   WPForms entry fields keyed by field ID.
	 * @return array<string, mixed>
	 */
	public static function entry_values( Mapped_Form $mapped, array $data ): array {
		$values = array();
		foreach ( $mapped->map as $source_id => $meta ) {
			$item = $data[ $source_id ] ?? null;
			if ( ! is_array( $item ) ) {
				continue;
			}
			switch ( (string) $meta['source_type'] ) {
				case 'name':
					$value = 'full' === ( $meta['format'] ?? '' )
						? array( 'full' => $item['value'] ?? '' )
						: array(
							'first' => '' !== Mapped_Form::str( $item['first'] ?? '' ) ? $item['first'] : ( $item['value'] ?? '' ),
							'last'  => $item['last'] ?? '',
						);
					break;
				case 'address':
					$value = array(
						'line1'    => $item['address1'] ?? '',
						'line2'    => $item['address2'] ?? '',
						'city'     => $item['city'] ?? '',
						'region'   => $item['state'] ?? '',
						'postcode' => $item['postal'] ?? '',
						'country'  => $item['country'] ?? '',
					);
					break;
				case 'date-time':
					$value = ! empty( $item['unix'] ) && 'date' === $meta['type'] ? gmdate( 'Y-m-d', (int) $item['unix'] ) : ( 'time' === $meta['type'] ? ( $item['time'] ?? $item['value'] ?? '' ) : ( $item['date'] ?? $item['value'] ?? '' ) );
					break;
				case 'payment-single':
				case 'payment-multiple':
				case 'payment-select':
					$amount = Mapped_Form::str( $item['amount_raw'] ?? $item['amount'] ?? '' );
					$value  = is_numeric( $amount ) ? array(
						'product'  => Mapped_Form::str( $item['value_choice'] ?? $item['name'] ?? '' ),
						'option'   => Mapped_Form::str( $item['value_choice'] ?? '' ),
						'price'    => number_format( (float) $amount, 2, '.', '' ),
						'quantity' => max( 1, (int) ( $item['quantity'] ?? 1 ) ),
						'amount'   => number_format( (float) $amount * max( 1, (int) ( $item['quantity'] ?? 1 ) ), 2, '.', '' ),
					) : null;
					break;
				case 'payment-total':
					$value = Mapped_Form::str( $item['amount_raw'] ?? $item['amount'] ?? '' );
					break;
				default:
					$value = $item['value'] ?? '';
			}
			$converted = null === $value ? null : self::convert( $meta, $value );
			if ( null !== $converted ) {
				$values[ (string) $meta['key'] ] = $converted;
			}
		}
		return $values;
	}
}
