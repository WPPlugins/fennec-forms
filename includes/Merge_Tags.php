<?php
/**
 * Merge tags for emails, confirmation messages, and redirect URLs.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tags: {field:key} {all_fields} {form_title} {entry_id} {entry_url} {site_name} {site_url} {date}.
 * Output is plain text (escape for the destination) or URL-encoded in the 'url' context.
 * Unknown tags are left as-is so typos are visible.
 */
final class Merge_Tags {

	/**
	 * Tags available for a form, for builder help text.
	 *
	 * @param array<string, mixed> $form Form (fields may be empty for a new form).
	 * @return array<string, string> tag => description.
	 */
	public static function available( array $form ): array {
		$tags = array(
			'{all_fields}' => __( 'Every answered field, one per line', 'fennec-forms' ),
			'{form_title}' => __( 'Form title', 'fennec-forms' ),
			'{entry_id}'   => __( 'Entry number', 'fennec-forms' ),
			'{entry_url}'  => __( 'Link to the entry in wp-admin', 'fennec-forms' ),
			'{site_name}'  => __( 'Site title', 'fennec-forms' ),
			'{date}'       => __( 'Submission date', 'fennec-forms' ),
		);
		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			if ( Fields::is_input( $field ) ) {
				$tags[ '{field:' . $field['key'] . '}' ] = (string) $field['label'];
			}
		}
		/**
		 * Merge tags listed in the builder help (extensions add theirs).
		 *
		 * @param array<string, string> $tags Tag => description.
		 * @param array<string, mixed>  $form Form.
		 */
		return (array) apply_filters( 'fennec_forms_merge_tags_available', $tags, $form );
	}

	/**
	 * Replace tags in a template.
	 *
	 * @param string               $template Template.
	 * @param array<string, mixed> $form     Form.
	 * @param array<string, mixed> $values   Entry values.
	 * @param int                  $entry_id Entry ID (0 when unknown).
	 * @param string               $context  'text' or 'url'.
	 */
	public static function replace( string $template, array $form, array $values, int $entry_id, string $context = 'text' ): string {
		if ( false === strpos( $template, '{' ) ) {
			return $template;
		}
		$fields = array();
		foreach ( (array) $form['fields'] as $field ) {
			$fields[ (string) $field['key'] ] = $field;
		}
		$encode = 'url' === $context ? 'rawurlencode' : static fn( string $v ): string => $v;

		$map = array(
			'{form_title}' => (string) $form['title'],
			'{entry_id}'   => $entry_id ? (string) $entry_id : '',
			'{entry_url}'  => $entry_id ? admin_url( 'admin.php?page=fennec-forms-entries&form=' . (int) $form['id'] . '&entry=' . $entry_id ) : '',
			'{site_name}'  => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'{site_url}'   => home_url(),
			'{date}'       => wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) ),
			'{all_fields}' => 'url' === $context ? '' : self::all_fields( $form, $values ),
		);
		if ( 1 === preg_match( '/\{(?!field:|all_fields|form_title|entry_id|entry_url|site_name|site_url|date\})[a-z0-9_]+\}/', $template ) ) {
			/**
			 * Add merge tags. Values are plain text (URL-encoded automatically in URL context).
			 *
			 * @param array<string, string> $map      Tag => replacement.
			 * @param array<string, mixed>  $form     Form.
			 * @param array<string, mixed>  $values   Entry values.
			 * @param int                   $entry_id Entry ID (0 when unknown).
			 */
			$map = array_map( 'strval', (array) apply_filters( 'fennec_forms_merge_tags', $map, $form, $values, $entry_id ) );
		}
		$out = strtr( $template, array_map( $encode, $map ) );

		return (string) preg_replace_callback(
			'/\{field:([a-z0-9_\-]+)\}/',
			static function ( array $found ) use ( $fields, $values, $encode ): string {
				if ( ! isset( $fields[ $found[1] ] ) ) {
					return $found[0];
				}
				return $encode( Fields::plain( Fields::format( $fields[ $found[1] ], $values[ $found[1] ] ?? '' ) ) );
			},
			$out
		);
	}

	/**
	 * One-line email subject with tags filled. A tag that comes out empty (an
	 * optional field left blank) is dropped together with the punctuation that
	 * only made sense around it, so "New lead: {field:company} ({field:budget})"
	 * never reads "New lead:  (Under $5,000)" or "New lead: Acme ()".
	 *
	 * @param string               $template Subject template.
	 * @param array<string, mixed> $form     Form.
	 * @param array<string, mixed> $values   Entry values.
	 * @param int                  $entry_id Entry ID (0 when unknown).
	 */
	public static function subject( string $template, array $form, array $values, int $entry_id ): string {
		// Mark each filled tag (\x01…\x02) and each empty one (\x00), so the
		// clean-up below can tell template punctuation from submitted text.
		$marked     = (string) preg_replace_callback(
			'/\{[a-z0-9_:\-]+\}/',
			static function ( array $found ) use ( $form, $values, $entry_id ): string {
				$value = self::replace( $found[0], $form, $values, $entry_id );
				$value = str_replace( array( "\x00", "\x01", "\x02" ), '', $value );
				return '' === trim( $value ) ? "\x00" : "\x01" . $value . "\x02";
			},
			$template
		);
		$separators = '[:;,|\/\x{00B7}\x{2013}\x{2014}-]';
		$rules      = array(
			// A bracketed part with an empty tag and no filled one: "({field:bedrooms} bedrooms)".
			'/\s*[(\[][^()\[\]\x01]*\x00[^()\[\]\x01]*[)\]]/u' => '',
			// An empty tag right before a bracketed part unwraps it: "{company} ({budget})" -> "Under $5,000".
			'/\x00\s*[(\[]([^()\[\]]*)[)\]]/u' => '$1',
			// An empty tag and the separator that joined it to the rest.
			'/\s*' . $separators . '\s*\x00/u' => '',
			'/\x00\s*' . $separators . '\s*/u' => '',
			'/\x00/'                           => '',
		);
		$out        = (string) preg_replace( array_keys( $rules ), array_values( $rules ), $marked );
		$out        = str_replace( array( "\x01", "\x02" ), '', $out );
		$out        = (string) preg_replace( '/\s+/u', ' ', $out );
		// Nothing dangling at either end ("Application: from Ada" keeps its words; "Hi Ada:" loses the colon).
		$out = (string) preg_replace( '/^(?:\s|' . $separators . ')+|(?:\s|' . $separators . ')+$/u', '', $out );
		return '' !== $out ? $out : trim( (string) preg_replace( '/\s+/', ' ', (string) $form['title'] ) );
	}

	/**
	 * "Label: value" for every answered input field.
	 *
	 * @param array<string, mixed> $form   Form.
	 * @param array<string, mixed> $values Values.
	 */
	public static function all_fields( array $form, array $values ): string {
		$lines = array();
		foreach ( (array) $form['fields'] as $field ) {
			if ( ! Fields::is_input( $field ) || ! array_key_exists( $field['key'], $values ) || 'hidden' === $field['type'] ) {
				continue;
			}
			$value = Fields::plain( Fields::format( $field, $values[ $field['key'] ] ) );
			if ( '' === $value ) {
				continue;
			}
			$lines[] = false !== strpos( $value, "\n" )
				? $field['label'] . ":\n" . $value
				: $field['label'] . ': ' . $value;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Short-lived signed reference to an entry, so the confirmation page can use
	 * its values without putting them in the URL.
	 *
	 * @param int $form_id  Form ID.
	 * @param int $entry_id Entry ID.
	 * @param int $time     Issue time.
	 */
	public static function entry_token( int $form_id, int $entry_id, int $time ): string {
		return $entry_id . '.' . $time . '.' . substr( hash_hmac( 'sha256', $form_id . '|' . $entry_id . '|' . $time, wp_salt( 'nonce' ) ), 0, 20 );
	}

	/**
	 * Entry ID from a token, or 0 when invalid or older than an hour.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $token   Token.
	 */
	public static function entry_from_token( int $form_id, string $token ): int {
		$parts = explode( '.', $token );
		if ( 3 !== count( $parts ) || time() - (int) $parts[1] > HOUR_IN_SECONDS ) {
			return 0;
		}
		return hash_equals( self::entry_token( $form_id, (int) $parts[0], (int) $parts[1] ), $token ) ? (int) $parts[0] : 0;
	}
}
