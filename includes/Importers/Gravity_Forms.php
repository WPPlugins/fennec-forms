<?php
/**
 * Gravity Forms importer.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Importers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Forms\Payments\Money;

/**
 * Gravity Forms 2.3+ tables: gf_form, gf_form_meta (display_meta,
 * confirmations and notifications as JSON), gf_entry and gf_entry_meta (one
 * row per input, keyed "1" or "1.3" for sub-inputs). Export files are the same
 * form JSON with confirmations/notifications inside.
 */
final class Gravity_Forms extends Source {

	private const OPERATORS = array(
		'is'          => 'is',
		'isnot'       => 'is_not',
		'>'           => 'gt',
		'<'           => 'lt',
		'contains'    => 'contains',
		'starts_with' => 'contains',
		'ends_with'   => 'contains',
	);

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return 'gravityforms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return 'Gravity Forms';
	}

	/**
	 * Table name with prefix.
	 *
	 * @param string $name gf_form, gf_form_meta, gf_entry, gf_entry_meta.
	 */
	private static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	/**
	 * {@inheritDoc}
	 */
	public function forms(): array {
		global $wpdb;
		// Gravity Forms active: use its public API. Direct reads below are only the
		// fallback for importing from a site where Gravity Forms is deactivated.
		if ( class_exists( 'GFAPI' ) ) {
			$out = array();
			foreach ( (array) \GFAPI::get_forms( null, false ) as $form ) {
				$out[] = array(
					'id'      => (string) $form['id'],
					'title'   => (string) $form['title'],
					'entries' => (int) \GFAPI::count_entries( (int) $form['id'], array( 'status' => 'active' ) ),
				);
			}
			return $out;
		}
		if ( ! self::table_exists( self::table( 'gf_form' ) ) ) {
			return array();
		}
		$key  = self::cache_key( 'forms', array() );
		$rows = wp_cache_get( $key, self::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Gravity Forms inactive, its API unavailable; read-only import of its leftover table, prepared and cached for one minute.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, title FROM %i WHERE is_trash = 0 ORDER BY id ASC', self::table( 'gf_form' ) ), ARRAY_A );
			wp_cache_set( $key, $rows, self::CACHE_GROUP, self::CACHE_TTL );
		}
		$counts = array();
		if ( self::table_exists( self::table( 'gf_entry' ) ) ) {
			$key   = self::cache_key( 'entry_counts', array() );
			$tally = wp_cache_get( $key, self::CACHE_GROUP, false, $found );
			if ( ! $found ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Gravity Forms inactive, its API unavailable; read-only import of its leftover table, prepared and cached for one minute.
				$tally = $wpdb->get_results( $wpdb->prepare( "SELECT form_id, COUNT(*) AS n FROM %i WHERE status = 'active' GROUP BY form_id", self::table( 'gf_entry' ) ), ARRAY_A );
				wp_cache_set( $key, $tally, self::CACHE_GROUP, self::CACHE_TTL );
			}
			foreach ( (array) $tally as $row ) {
				$counts[ (int) $row['form_id'] ] = (int) $row['n'];
			}
		}
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'      => (string) $row['id'],
				'title'   => (string) $row['title'],
				'entries' => $counts[ (int) $row['id'] ] ?? 0,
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
		global $wpdb;
		if ( class_exists( 'GFAPI' ) ) {
			$form = \GFAPI::get_form( (int) $id );
			return is_array( $form ) ? $form : null;
		}
		if ( ! self::table_exists( self::table( 'gf_form_meta' ) ) ) {
			return null;
		}
		$key = self::cache_key( 'form_meta', array( (int) $id ) );
		$row = wp_cache_get( $key, self::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Gravity Forms inactive, its API unavailable; read-only import of its leftover table, prepared and cached for one minute.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE form_id = %d', self::table( 'gf_form_meta' ), (int) $id ), ARRAY_A );
			wp_cache_set( $key, $row, self::CACHE_GROUP, self::CACHE_TTL );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		$form = json_decode( (string) $row['display_meta'], true );
		if ( ! is_array( $form ) ) {
			return null;
		}
		foreach ( array( 'confirmations', 'notifications' ) as $column ) {
			$decoded         = json_decode( (string) ( $row[ $column ] ?? '' ), true );
			$form[ $column ] = is_array( $decoded ) ? $decoded : ( $form[ $column ] ?? array() );
		}
		$form['id'] = (int) $id;
		return $form;
	}

	/**
	 * {@inheritDoc}
	 */
	public function stores_entries(): bool {
		return self::table_exists( self::table( 'gf_entry' ) ) && self::table_exists( self::table( 'gf_entry_meta' ) );
	}

	/**
	 * Whether decoded JSON looks like a Gravity Forms form.
	 *
	 * @param mixed $data Decoded JSON item.
	 */
	public static function is_form( $data ): bool {
		return is_array( $data ) && isset( $data['title'] ) && is_array( $data['fields'] ?? null ) && ( isset( $data['button'] ) || isset( $data['labelPlacement'] ) || isset( $data['notifications'] ) );
	}

	/**
	 * Translate a raw form (pure).
	 *
	 * @param array<string, mixed> $raw Raw form.
	 */
	public function map( array $raw ): Mapped_Form {
		$m        = new Mapped_Form();
		$m->title = '' !== trim( Mapped_Form::str( $raw['title'] ?? '' ) ) ? sanitize_text_field( Mapped_Form::str( $raw['title'] ?? '' ) ) : __( 'Imported Gravity Forms form', 'fennec-forms' );

		$with_logic = array();
		foreach ( (array) ( $raw['fields'] ?? array() ) as $field ) {
			if ( is_array( $field ) && $this->field( $m, $field ) && ! empty( $field['conditionalLogic']['rules'] ) ) {
				$with_logic[ count( $m->fields ) - 1 ] = $field;
			}
		}
		$all = $m->fields;
		foreach ( $with_logic as $index => $field ) {
			$m->fields = array_slice( $all, 0, $index + 1 );
			$this->conditions( $m, $field );
			$all[ $index ] = $m->fields[ $index ];
		}
		$m->fields = $all;

		$m->settings['submit_label'] = sanitize_text_field( Mapped_Form::str( $raw['button']['text'] ?? '' ) );
		$this->confirmations( $m, (array) ( $raw['confirmations'] ?? array() ) );
		$this->notifications( $m, (array) ( $raw['notifications'] ?? array() ) );
		return $m;
	}

	/**
	 * Map one field. Returns whether it was added.
	 *
	 * @param Mapped_Form          $m Target.
	 * @param array<string, mixed> $f Gravity Forms field.
	 */
	private function field( Mapped_Form $m, array $f ): bool {
		$source_id = Mapped_Form::str( $f['id'] ?? '' );
		$type      = Mapped_Form::str( $f['type'] ?? 'text' );
		$input     = Mapped_Form::str( $f['inputType'] ?? '' );
		$label     = Mapped_Form::text( Mapped_Form::str( $f['label'] ?? '' ) );
		$label     = '' !== $label ? $label : Mapped_Form::humanize( $type );

		$choices = array();
		$options = array();
		foreach ( is_array( $f['choices'] ?? null ) ? $f['choices'] : array() as $choice ) {
			$text = Mapped_Form::text( Mapped_Form::str( $choice['text'] ?? '' ) );
			if ( '' === $text ) {
				continue;
			}
			$value             = Mapped_Form::str( $choice['value'] ?? $text );
			$choices[ $value ] = $text;
			$options[]         = ! empty( $f['enableChoiceValue'] ) && $value !== $text ? $text . ' | ' . $value : $text;
		}

		$skip = array(
			'captcha'           => __( 'CAPTCHA — turn on Turnstile, hCaptcha or reCAPTCHA for all forms in Fennec Forms → Settings.', 'fennec-forms' ),
			'password'          => __( 'Password — storing passwords in form entries is not safe, so this field was left out.', 'fennec-forms' ),
			'creditcard'        => __( 'Credit card — not needed: visitors pay on Stripe\'s secure checkout page.', 'fennec-forms' ),
			'stripe_creditcard' => __( 'Stripe card — not needed: visitors pay on Stripe\'s secure checkout page.', 'fennec-forms' ),
			'signature'         => __( 'Signature — no signature field yet.', 'fennec-forms' ),
			'quantity'          => __( 'Quantity — turn on "Let visitors choose a quantity" on the Product field instead.', 'fennec-forms' ),
			'option'            => __( 'Product options — add them as choices on the Product field.', 'fennec-forms' ),
			'coupon'            => __( 'Coupon — there is no coupon field.', 'fennec-forms' ),
		);
		if ( isset( $skip[ $type ] ) ) {
			/* translators: 1: field label, 2: reason */
			$m->note( 'skipped', sprintf( __( '"%1$s": %2$s', 'fennec-forms' ), $label, $skip[ $type ] ) );
			return false;
		}

		$key   = $m->key_for( $label );
		$def   = array(
			'key'         => $key,
			'label'       => $label,
			'required'    => ! empty( $f['isRequired'] ),
			'description' => Mapped_Form::text( Mapped_Form::str( $f['description'] ?? '' ) ),
			'placeholder' => sanitize_text_field( Mapped_Form::str( $f['placeholder'] ?? '' ) ),
			'width'       => self::width( Mapped_Form::str( $f['layoutGridColumnSpan'] ?? '' ), Mapped_Form::str( $f['cssClass'] ?? '' ) ),
		);
		$parts = array();
		$same  = array(
			'text'     => 'text',
			'textarea' => 'textarea',
			'email'    => 'email',
			'phone'    => 'phone',
			'number'   => 'number',
			'website'  => 'url',
			'select'   => 'select',
			'radio'    => 'radio',
			'checkbox' => 'checkbox',
			'hidden'   => 'hidden',
			'date'     => 'date',
			'time'     => 'time',
			'address'  => 'address',
			'section'  => 'section',
			'html'     => 'html',
			'consent'  => 'consent',
			'total'    => 'total',
		);

		if ( isset( $same[ $type ] ) ) {
			$def['type'] = $same[ $type ];
		} else {
			switch ( $type ) {
				case 'name':
					$def['type']   = 'name';
					$visible       = array_filter( (array) ( $f['inputs'] ?? array() ), static fn( $i ): bool => is_array( $i ) && empty( $i['isHidden'] ) );
					$ids           = array_map( static fn( array $i ): string => Mapped_Form::str( $i['id'] ?? '' ), $visible );
					$simple        = 'simple' === ( $f['nameFormat'] ?? '' ) || array() === $ids;
					$def['config'] = array( 'format' => $simple ? 'full' : 'first_last' );
					if ( ! $simple && ( in_array( $source_id . '.2', $ids, true ) || in_array( $source_id . '.4', $ids, true ) || in_array( $source_id . '.8', $ids, true ) ) ) {
						/* translators: %s: field label */
						$m->note( 'mapped', sprintf( __( '"%s": prefix, middle name, and suffix dropped (first and last kept).', 'fennec-forms' ), $label ) );
					}
					break;
				case 'multiselect':
					$def['type'] = 'checkbox';
					/* translators: %s: field label */
					$m->note( 'mapped', sprintf( __( '"%s": multi-select → Checkboxes.', 'fennec-forms' ), $label ) );
					break;
				case 'page':
					$def['type'] = 'page_break';
					if ( '' === trim( Mapped_Form::str( $f['label'] ?? '' ) ) ) {
						$def['label'] = __( 'Next step', 'fennec-forms' );
					}
					break;
				case 'fileupload':
					$def['type']   = 'file';
					$def['config'] = array_filter(
						array(
							'types'    => str_replace( ' ', '', Mapped_Form::str( $f['allowedExtensions'] ?? '' ) ),
							'max_mb'   => is_numeric( $f['maxFileSize'] ?? '' ) ? $f['maxFileSize'] : '',
							'multiple' => ! empty( $f['multipleFiles'] ),
						)
					);
					break;
				case 'list':
					$def['type'] = 'textarea';
					/* translators: %s: field label */
					$m->note( 'mapped', sprintf( __( '"%s": list → Paragraph text (one row per line).', 'fennec-forms' ), $label ) );
					break;
				case 'product':
				case 'shipping':
					$def['type'] = 'product';
					if ( in_array( $input, array( 'select', 'radio' ), true ) ) {
						$lines = array();
						foreach ( (array) ( $f['choices'] ?? array() ) as $choice ) {
							$lines[] = Mapped_Form::text( Mapped_Form::str( $choice['text'] ?? '' ) ) . ' | ' . Mapped_Form::str( $choice['price'] ?? '0' );
						}
						$def['config'] = array(
							'choices' => implode( "\n", $lines ),
							'display' => 'select' === $input ? 'select' : 'radio',
						);
					} elseif ( 'calculation' === $input || 'price' === $input ) {
						$def['type'] = 'number';
						/* translators: %s: field label */
						$m->note( 'mapped', sprintf( __( '"%s": user-defined or calculated price → Number. It is not charged: use a Product field with a set price for that.', 'fennec-forms' ), $label ) );
					} else {
						$def['config'] = array(
							'price'    => Mapped_Form::str( $f['basePrice'] ?? '' ),
							'quantity' => 'shipping' !== $type && empty( $f['disableQuantity'] ),
						);
						if ( ! $def['config']['quantity'] ) {
							// Gravity Forms charges a single product without quantity (and shipping) on every entry.
							$def['required'] = true;
						}
					}
					break;
				case 'calculation':
					$def['type'] = 'number';
					/* translators: %s: field label */
					$m->note( 'mapped', sprintf( __( '"%s": calculation → Number. The formula was not imported, so visitors type the number themselves.', 'fennec-forms' ), $label ) );
					break;
				default:
					$def['type'] = 'text';
					/* translators: 1: field label, 2: Gravity Forms field type */
					$m->note( 'mapped', sprintf( __( '"%1$s": Gravity Forms "%2$s" field → Single line text.', 'fennec-forms' ), $label, $type ) );
			}
		}

		if ( in_array( $def['type'], array( 'select', 'radio', 'checkbox' ), true ) ) {
			if ( array() === $options ) {
				/* translators: %s: field label */
				$m->note( 'skipped', sprintf( __( '"%s": no choices, so it was left out.', 'fennec-forms' ), $label ) );
				return false;
			}
			$def['options'] = $options;
		}
		if ( 'number' === $def['type'] && ( is_numeric( $f['rangeMin'] ?? '' ) || is_numeric( $f['rangeMax'] ?? '' ) ) ) {
			$def['config'] = array_filter(
				array(
					'min' => $f['rangeMin'] ?? '',
					'max' => $f['rangeMax'] ?? '',
				),
				'is_numeric'
			);
		}
		if ( 'hidden' === $def['type'] ) {
			$def['placeholder'] = sanitize_text_field( Mapped_Form::str( $f['defaultValue'] ?? '' ) );
		}
		if ( 'html' === $def['type'] ) {
			$def['config'] = array( 'content' => Mapped_Form::str( $f['content'] ?? '' ) );
		}
		if ( 'consent' === $def['type'] ) {
			$def['config'] = array( 'text' => sanitize_text_field( Mapped_Form::str( $f['checkboxLabel'] ?? $label ) ) );
		}
		foreach ( (array) ( $f['inputs'] ?? array() ) as $sub ) {
			$parts[ Mapped_Form::str( $sub['id'] ?? '' ) ] = Mapped_Form::str( $sub['label'] ?? '' );
		}

		$m->add(
			$source_id,
			$type,
			$def,
			array(
				'choices'      => $choices,
				'parts'        => $parts,
				'input_type'   => $input,
				'format'       => Mapped_Form::str( $def['config']['format'] ?? '' ),
				'consent_text' => Mapped_Form::str( $def['config']['text'] ?? 'yes' ),
			)
		);
		return true;
	}

	/**
	 * Grid span (GF 2.5+) or legacy CSS classes to a width.
	 *
	 * @param string $span Column span of 12.
	 * @param string $css  CSS classes.
	 */
	private static function width( string $span, string $css ): string {
		if ( '6' === $span || false !== strpos( $css, 'gf_left_half' ) || false !== strpos( $css, 'gf_right_half' ) ) {
			return 'half';
		}
		if ( '4' === $span || false !== strpos( $css, 'gf_left_third' ) || false !== strpos( $css, 'gf_middle_third' ) || false !== strpos( $css, 'gf_right_third' ) ) {
			return 'third';
		}
		return 'full';
	}

	/**
	 * Conditional logic (actionType show|hide, logicType all|any).
	 *
	 * @param Mapped_Form          $m Target (last field is the one being processed).
	 * @param array<string, mixed> $f Gravity Forms field.
	 */
	private function conditions( Mapped_Form $m, array $f ): void {
		$label = (string) end( $m->fields )['label'];
		$logic = (array) $f['conditionalLogic'];
		$lossy = array();
		$rules = array();
		foreach ( (array) ( $logic['rules'] ?? array() ) as $rule ) {
			$source   = Mapped_Form::str( $rule['fieldId'] ?? '' );
			$operator = Mapped_Form::str( $rule['operator'] ?? 'is' );
			$value    = Mapped_Form::str( $rule['value'] ?? '' );
			$base     = explode( '.', $source )[0];
			$meta     = $m->map[ $base ] ?? null;
			if ( null !== $meta && isset( $meta['choices'][ $value ] ) ) {
				$value = (string) $meta['choices'][ $value ];
			}
			if ( in_array( $operator, array( 'starts_with', 'ends_with' ), true ) ) {
				/* translators: %s: field label */
				$lossy[] = sprintf( __( '"%s": "starts with" / "ends with" became "contains".', 'fennec-forms' ), $label );
			}
			if ( 'is' === $operator && '' === $value ) {
				$operator = 'empty';
			} elseif ( 'isnot' === $operator && '' === $value ) {
				$operator = 'not_empty';
			}
			$rules[] = array(
				'field'    => $m->key_of( $base ),
				'operator' => self::OPERATORS[ $operator ] ?? ( in_array( $operator, array( 'empty', 'not_empty' ), true ) ? $operator : 'is' ),
				'value'    => $value,
			);
		}
		$action     = 'hide' === ( $logic['actionType'] ?? 'show' ) ? 'hide' : 'show';
		$match_type = 'any' === ( $logic['logicType'] ?? 'all' ) ? 'any' : 'all';
		$m->set_conditions( $label, $action, $match_type, $rules, array_values( array_unique( $lossy ) ) );
	}

	/**
	 * Default confirmation → message or redirect.
	 *
	 * @param Mapped_Form                         $m             Target.
	 * @param array<string, array<string, mixed>> $confirmations Confirmations.
	 */
	private function confirmations( Mapped_Form $m, array $confirmations ): void {
		$default = null;
		foreach ( $confirmations as $confirmation ) {
			if ( is_array( $confirmation ) && ( ! empty( $confirmation['isDefault'] ) || null === $default ) ) {
				$default = $confirmation;
			}
		}
		if ( null === $default ) {
			return;
		}
		$type = Mapped_Form::str( $default['type'] ?? 'message' );
		if ( 'redirect' === $type && '' !== Mapped_Form::str( $default['url'] ?? '' ) ) {
			$m->settings['confirmation'] = 'redirect';
			$m->settings['redirect_url'] = self::tags( $m, Mapped_Form::str( $default['url'] ?? '' ) );
		} elseif ( 'page' === $type && function_exists( 'get_permalink' ) && (int) ( $default['pageId'] ?? 0 ) > 0 ) {
			$m->settings['confirmation'] = 'redirect';
			$m->settings['redirect_url'] = (string) get_permalink( (int) $default['pageId'] );
		} else {
			$m->settings['success_message'] = self::tags( $m, Mapped_Form::text( Mapped_Form::str( $default['message'] ?? '' ) ) );
		}
		if ( count( $confirmations ) > 1 ) {
			$m->note( 'notes', __( 'Only the default confirmation was imported (conditional confirmations are not supported yet).', 'fennec-forms' ) );
		}
	}

	/**
	 * Admin notification + submitter confirmation email.
	 *
	 * @param Mapped_Form                         $m             Target.
	 * @param array<string, array<string, mixed>> $notifications Notifications.
	 */
	private function notifications( Mapped_Form $m, array $notifications ): void {
		$m->settings['notify_enabled'] = false;
		$admin_done                    = false;
		$confirm_done                  = false;
		$number                        = 0;
		foreach ( $notifications as $n ) {
			if ( ! is_array( $n ) ) {
				continue;
			}
			++$number;
			$active  = ! array_key_exists( 'isActive', $n ) || ! empty( $n['isActive'] );
			$to_type = Mapped_Form::str( $n['toType'] ?? 'email' );
			$to      = Mapped_Form::str( $n['to'] ?? '' );
			$subject = self::tags( $m, sanitize_text_field( Mapped_Form::str( $n['subject'] ?? '' ) ) );
			$message = self::tags( $m, Mapped_Form::text( Mapped_Form::str( $n['message'] ?? '' ) ) );

			if ( 'field' === $to_type && '' !== $m->key_of( explode( '.', $to )[0] ) && ! $confirm_done ) {
				$m->settings['confirm_enabled'] = $active;
				$m->settings['confirm_field']   = $m->key_of( explode( '.', $to )[0] );
				$m->settings['confirm_subject'] = $subject;
				$m->settings['confirm_message'] = $message;
				$confirm_done                   = true;
				/* translators: %d: notification number */
				$m->note( 'notifications', sprintf( __( 'Notification %d → confirmation email to the person who submitted.', 'fennec-forms' ), $number ) );
				continue;
			}
			if ( 'email' === $to_type && ! $admin_done ) {
				$emails  = array();
				$dropped = array();
				foreach ( explode( ',', $to ) as $address ) {
					$address = trim( $address );
					if ( '{admin_email}' === $address ) {
						$emails[] = function_exists( 'get_option' ) ? (string) get_option( 'admin_email' ) : '';
					} elseif ( is_email( $address ) ) {
						$emails[] = $address;
					} elseif ( '' !== $address ) {
						$dropped[] = $address;
					}
				}
				$m->settings['notify_enabled'] = $active;
				$m->settings['notify_to']      = implode( ', ', array_filter( $emails ) );
				$m->settings['notify_subject'] = $subject;
				$m->settings['notify_message'] = $message;
				$admin_done                    = true;
				/* translators: %d: notification number */
				$m->note( 'notifications', sprintf( __( 'Notification %d → admin notification.', 'fennec-forms' ), $number ) );
				$m->note_recipients( $emails, $dropped );
				continue;
			}
			/* translators: %d: notification number */
			$m->note( 'notifications', sprintf( __( 'Notification %d was not imported (each form sends one admin email and one confirmation).', 'fennec-forms' ), $number ) );
		}
	}

	/**
	 * Gravity Forms merge tags → Fennec merge tags.
	 *
	 * @param Mapped_Form $m    Form.
	 * @param string      $text Text.
	 */
	private static function tags( Mapped_Form $m, string $text ): string {
		$text = (string) preg_replace_callback(
			'/\{[^{}:]*:(\d+)(?:\.\d+)?(?::[^{}]*)?\}/',
			static function ( array $hit ) use ( $m ): string {
				$key = $m->key_of( $hit[1] );
				return '' !== $key ? '{field:' . $key . '}' : $hit[0];
			},
			$text
		);
		$text = (string) preg_replace( '/\{all_fields(?::[^}]*)?\}/', '{all_fields}', $text );
		$text = (string) preg_replace( '/\{date_(?:mdy|dmy)\}/', '{date}', $text );
		return strtr(
			$text,
			array(
				'{admin_email}' => '',
				'{entry_url}'   => '{entry_url}',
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
		if ( class_exists( 'GFAPI' ) ) {
			return $this->entries_from_api( (int) $id, $mapped, $after, $limit );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Gravity Forms inactive, its API unavailable; read-only import of its leftover table; each batch is read once, so it is not cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE form_id = %d AND id > %d ORDER BY id ASC LIMIT %d', self::table( 'gf_entry' ), (int) $id, $after, $limit ),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			return self::read_error();
		}
		if ( ! is_array( $rows ) || array() === $rows ) {
			return array();
		}
		$ids = array_map( static fn( array $row ): int => (int) $row['id'], $rows );
		// The batch is a contiguous, ordered ID range: read its meta with one range query.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Gravity Forms inactive, its API unavailable; read-only import of its leftover table; each batch is read once, so it is not cached.
		$meta = $wpdb->get_results(
			$wpdb->prepare( 'SELECT entry_id, meta_key, meta_value FROM %i WHERE entry_id BETWEEN %d AND %d', self::table( 'gf_entry_meta' ), min( $ids ), max( $ids ) ),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			return self::read_error();
		}
		$wanted   = array_flip( $ids );
		$by_entry = array();
		foreach ( is_array( $meta ) ? $meta : array() as $row ) {
			if ( isset( $wanted[ (int) $row['entry_id'] ] ) ) {
				$by_entry[ (int) $row['entry_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
			}
		}

		$out = array();
		foreach ( $rows as $row ) {
			$out[] = self::convert_entry( $mapped, $row, $by_entry[ (int) $row['id'] ] ?? array() );
		}
		return $out;
	}

	/**
	 * The database refused a read: the import stops where it is and can continue later.
	 */
	private static function read_error(): \WP_Error {
		return new \WP_Error( 'fennec_forms_import_read_failed', __( 'The entries could not be read from the database.', 'fennec-forms' ) );
	}

	/**
	 * Entries through Gravity Forms' own API (GFAPI::count_entries / GFAPI::get_entries),
	 * used whenever Gravity Forms is active.
	 *
	 * @param int         $form_id Source form ID.
	 * @param Mapped_Form $mapped  Mapped form.
	 * @param int         $after   Last imported source entry ID.
	 * @param int         $limit   Batch size.
	 * @return list<array<string, mixed>>|\WP_Error
	 */
	private function entries_from_api( int $form_id, Mapped_Form $mapped, int $after, int $limit ): array|\WP_Error {
		$criteria = array(
			'field_filters' => array(
				array(
					'key'      => 'id',
					'operator' => '>',
					'value'    => $after,
				),
			),
		);
		if ( 0 === (int) \GFAPI::count_entries( $form_id, $criteria ) ) {
			return array();
		}
		$rows = \GFAPI::get_entries(
			$form_id,
			$criteria,
			array(
				'key'        => 'id',
				'direction'  => 'ASC',
				'is_numeric' => true,
			),
			array(
				'offset'    => 0,
				'page_size' => max( 1, $limit ),
			)
		);
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		if ( ! is_array( $rows ) ) {
			return self::read_error();
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || (int) ( $row['id'] ?? 0 ) <= $after ) {
				continue;
			}
			// A GFAPI entry carries its field values under input-ID keys ("1", "1.3"), like the meta table.
			$meta = array();
			foreach ( $row as $meta_key => $meta_value ) {
				if ( is_scalar( $meta_value ) && preg_match( '/^\d+(\.\d+)?$/', (string) $meta_key ) ) {
					$meta[ (string) $meta_key ] = (string) $meta_value;
				}
			}
			$out[] = self::convert_entry( $mapped, $row, $meta );
		}
		return $out;
	}

	/**
	 * Pure: one Gravity Forms entry (table row or GFAPI entry) plus its field values to an import entry.
	 *
	 * @param Mapped_Form           $mapped Mapped form.
	 * @param array<string, mixed>  $row    Entry row.
	 * @param array<string, string> $meta   Field values by input ID.
	 * @return array<string, mixed>
	 */
	private static function convert_entry( Mapped_Form $mapped, array $row, array $meta ): array {
		$payment = array();
		if ( '' !== Mapped_Form::str( $row['payment_status'] ?? '' ) && is_numeric( $row['payment_amount'] ?? '' ) ) {
			$currency = sanitize_key( Mapped_Form::str( $row['currency'] ?? '' ) );
			$currency = '' !== $currency ? $currency : 'usd';
			$status   = strtolower( (string) $row['payment_status'] );
			$payment  = array(
				'payment_status'   => in_array( $status, array( 'paid', 'active', 'approved' ), true ) ? 'paid' : ( 'refunded' === $status ? 'refunded' : ( in_array( $status, array( 'failed', 'cancelled', 'voided' ), true ) ? 'failed' : 'pending' ) ),
				'payment_amount'   => Money::to_minor( (string) $row['payment_amount'], $currency ),
				'payment_currency' => $currency,
				'payment_gateway'  => sanitize_key( Mapped_Form::str( $row['payment_method'] ?? 'imported' ) ),
				'transaction_id'   => sanitize_text_field( Mapped_Form::str( $row['transaction_id'] ?? '' ) ),
			);
		}
		return array(
			'source_id'  => (int) $row['id'],
			'values'     => self::entry_values( $mapped, $meta ),
			'created_at' => Mapped_Form::str( $row['date_created'] ?? '' ),
			'status'     => in_array( Mapped_Form::str( $row['status'] ?? '' ), array( 'spam', 'trash' ), true ) ? (string) $row['status'] : ( ! empty( $row['is_read'] ) ? 'read' : 'unread' ),
			'starred'    => ! empty( $row['is_starred'] ),
			'payment'    => $payment,
		);
	}

	/**
	 * Pure: one entry's meta rows (meta_key => meta_value) to Fennec values.
	 *
	 * @param Mapped_Form           $mapped Mapped form.
	 * @param array<string, string> $meta   Entry meta.
	 * @return array<string, mixed>
	 */
	public static function entry_values( Mapped_Form $mapped, array $meta ): array {
		$values = array();
		foreach ( $mapped->map as $source_id => $field ) {
			$id    = (string) $source_id;
			$value = null;
			switch ( (string) $field['source_type'] ) {
				case 'name':
					$joined = trim( ( $meta[ $id . '.3' ] ?? '' ) . ' ' . ( $meta[ $id . '.6' ] ?? '' ) );
					$value  = 'full' === ( $field['format'] ?? '' )
						? array( 'full' => $meta[ $id ] ?? $joined )
						: array(
							'first' => $meta[ $id . '.3' ] ?? ( $meta[ $id ] ?? '' ),
							'last'  => $meta[ $id . '.6' ] ?? '',
						);
					break;
				case 'address':
					$value = array(
						'line1'    => $meta[ $id . '.1' ] ?? '',
						'line2'    => $meta[ $id . '.2' ] ?? '',
						'city'     => $meta[ $id . '.3' ] ?? '',
						'region'   => $meta[ $id . '.4' ] ?? '',
						'postcode' => $meta[ $id . '.5' ] ?? '',
						'country'  => $meta[ $id . '.6' ] ?? '',
					);
					break;
				case 'checkbox':
					$value = array();
					foreach ( $meta as $key => $item ) {
						if ( 0 === strpos( (string) $key, $id . '.' ) && '' !== $item ) {
							$value[] = $item;
						}
					}
					break;
				case 'multiselect':
					$raw   = $meta[ $id ] ?? '';
					$list  = json_decode( $raw, true );
					$value = is_array( $list ) ? $list : array_filter( array_map( 'trim', explode( ',', $raw ) ) );
					break;
				case 'consent':
					$value = $meta[ $id . '.1' ] ?? '';
					break;
				case 'list':
					$rows  = self::unserialize_list( $meta[ $id ] ?? '' );
					$value = implode( "\n", $rows );
					break;
				case 'fileupload':
					$raw   = $meta[ $id ] ?? '';
					$list  = json_decode( $raw, true );
					$value = is_array( $list ) ? $list : $raw;
					break;
				case 'product':
				case 'shipping':
					$value = self::product_value( $field, $meta, $id );
					break;
				default:
					$value = $meta[ $id ] ?? null;
			}
			if ( null === $value ) {
				continue;
			}
			$converted = self::convert( $field, $value );
			if ( null !== $converted ) {
				$values[ (string) $field['key'] ] = $converted;
			}
		}
		return $values;
	}

	/**
	 * A product's stored value: "Name|price" for choices, or name/price/quantity sub-inputs.
	 *
	 * @param array<string, mixed>  $field Map entry.
	 * @param array<string, string> $meta  Entry meta.
	 * @param string                $id    Field ID.
	 * @return array<string, mixed>|string|null
	 */
	private static function product_value( array $field, array $meta, string $id ) {
		if ( 'product' !== $field['type'] ) {
			return $meta[ $id ] ?? $meta[ $id . '.2' ] ?? null;
		}
		if ( isset( $meta[ $id ] ) && false !== strpos( $meta[ $id ], '|' ) ) {
			list( $name, $price ) = array_pad( explode( '|', $meta[ $id ], 2 ), 2, '0' );
			$quantity             = 1;
		} else {
			$name     = $meta[ $id . '.1' ] ?? '';
			$price    = $meta[ $id . '.2' ] ?? '';
			$quantity = isset( $meta[ $id . '.3' ] ) ? (int) $meta[ $id . '.3' ] : 1;
		}
		$price = (float) preg_replace( '/[^0-9.\-]/', '', str_replace( ',', '', (string) $price ) );
		if ( $quantity < 1 || '' === trim( (string) $name ) ) {
			return null;
		}
		return array(
			'product'  => (string) $name,
			'option'   => isset( $meta[ $id ] ) ? (string) $name : '',
			'price'    => number_format( $price, 2, '.', '' ),
			'quantity' => $quantity,
			'amount'   => number_format( $price * $quantity, 2, '.', '' ),
		);
	}

	/**
	 * Gravity Forms list fields are PHP-serialized arrays. They are read with
	 * Serialized_Reader (scalars and arrays only), never unserialize().
	 *
	 * @param string $raw Stored value.
	 * @return list<string> One line per row.
	 */
	private static function unserialize_list( string $raw ): array {
		if ( '' === $raw ) {
			return array();
		}
		$parsed = Serialized_Reader::parse( $raw );
		if ( ! $parsed['ok'] ) {
			return array( $raw );
		}
		$out = array();
		foreach ( is_array( $parsed['value'] ) ? $parsed['value'] : array( $parsed['value'] ) as $row ) {
			$out[] = is_array( $row ) ? implode( ' | ', array_map( static fn( $cell ): string => is_scalar( $cell ) ? (string) $cell : '', $row ) ) : ( is_scalar( $row ) ? (string) $row : '' );
		}
		return $out;
	}
}
