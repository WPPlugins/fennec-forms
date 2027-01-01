<?php
/**
 * Email notifications.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin notification + optional confirmation to the submitter.
 */
final class Notifications {

	/**
	 * @param array<string, mixed> $form     Form.
	 * @param array<string, mixed> $values   Sanitized values.
	 * @param int                  $entry_id Entry ID.
	 * @return bool False when WordPress could not hand over an email. The entry then gets a note.
	 */
	public static function send( array $form, array $values, int $entry_id ): bool {
		$settings = $form['settings'];
		$sent     = true;

		if ( ! empty( $settings['notify_enabled'] ) ) {
			$recipients = self::parse_recipients( (string) $settings['notify_to'] );
			if ( array() === $recipients ) {
				$recipients = array( (string) get_option( 'admin_email' ) );
			}

			$headers  = array();
			$reply_to = self::first_email( $form['fields'], $values );
			if ( '' !== $reply_to ) {
				$headers[] = 'Reply-To: ' . $reply_to;
			}

			$body = Merge_Tags::replace( (string) $settings['notify_message'], $form, $values, $entry_id );
			$sent = wp_mail( $recipients, self::subject( (string) $settings['notify_subject'], $form, $values, $entry_id ), $body, $headers );
		}

		if ( ! empty( $settings['confirm_enabled'] ) && '' !== $settings['confirm_field'] ) {
			$to = $values[ (string) $settings['confirm_field'] ] ?? '';
			if ( is_string( $to ) && is_email( $to ) ) {
				$sent = wp_mail( $to, self::subject( (string) $settings['confirm_subject'], $form, $values, $entry_id ), Merge_Tags::replace( (string) $settings['confirm_message'], $form, $values, $entry_id ) ) && $sent;
			}
		}
		if ( ! $sent && $entry_id > 0 ) {
			Entry_Notes::add( $entry_id, __( 'An email for this entry could not be sent. Check this site\'s email settings.', 'fennec-forms' ), 0 );
		}
		return $sent;
	}

	/**
	 * @param string $addresses Comma-separated addresses.
	 * @return list<string>
	 */
	public static function parse_recipients( string $addresses ): array {
		$out = array();
		foreach ( explode( ',', $addresses ) as $address ) {
			$address = sanitize_email( trim( $address ) );
			if ( '' !== $address && is_email( $address ) ) {
				$out[] = $address;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Single-line subject with merge tags filled (no header injection).
	 *
	 * @param string               $template Subject template.
	 * @param array<string, mixed> $form     Form.
	 * @param array<string, mixed> $values   Values.
	 * @param int                  $entry_id Entry ID.
	 */
	private static function subject( string $template, array $form, array $values, int $entry_id ): string {
		return Merge_Tags::subject( $template, $form, $values, $entry_id );
	}

	/**
	 * @param list<array<string, mixed>> $fields Fields.
	 * @param array<string, mixed>       $values Values.
	 */
	private static function first_email( array $fields, array $values ): string {
		foreach ( $fields as $field ) {
			if ( 'email' === $field['type'] ) {
				$value = $values[ $field['key'] ] ?? '';
				if ( is_string( $value ) && is_email( $value ) ) {
					return $value;
				}
			}
		}
		return '';
	}
}
