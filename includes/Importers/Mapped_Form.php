<?php
/**
 * A form translated from another plugin, plus what happened along the way.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Importers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builder for one imported form: raw field definitions (fed to
 * Fields::sanitize_definitions), settings, a source-field map used to import
 * entries, and a plain-language report of every mapping decision.
 */
final class Mapped_Form {

	/**
	 * @var string
	 */
	public string $title = '';

	/**
	 * Raw field definitions in Fennec's shape.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $fields = array();

	/**
	 * Form settings (Fennec keys).
	 *
	 * @var array<string, mixed>
	 */
	public array $settings = array();

	/**
	 * Source field ID => ['key' => Fennec key, 'type' => Fennec type, 'source_type' => ..., 'choices' => value => label, 'parts' => source input id => part].
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $map = array();

	/**
	 * Report lines by section: mapped, skipped, logic, notifications, notes.
	 *
	 * @var array<string, list<string>>
	 */
	public array $report = array(
		'mapped'        => array(),
		'skipped'       => array(),
		'logic'         => array(),
		'notifications' => array(),
		'notes'         => array(),
	);

	/**
	 * Keys used so far.
	 *
	 * @var array<string, true>
	 */
	private array $keys = array();

	/**
	 * Last number added to a repeated key.
	 *
	 * @var array<string, int>
	 */
	private array $next = array();

	/**
	 * @param string $section Report section.
	 * @param string $line    Plain-text line.
	 */
	public function note( string $section, string $line ): void {
		$this->report[ $section ][] = $line;
	}

	/**
	 * A unique Fennec field key from a preferred name or label.
	 *
	 * @param string $preferred Name (e.g. CF7 "your-name") or label.
	 */
	public function key_for( string $preferred ): string {
		$base = sanitize_key( str_replace( array( ' ', '.' ), '_', strtolower( self::ascii( $preferred ) ) ) );
		$base = trim( (string) preg_replace( '/_+/', '_', $base ), '_-' );
		if ( '' === $base ) {
			$base = 'field';
		}
		$base = substr( $base, 0, 40 );
		$key  = $base;
		while ( isset( $this->keys[ $key ] ) ) {
			$this->next[ $base ] = ( $this->next[ $base ] ?? 1 ) + 1;
			$key                 = $base . '_' . $this->next[ $base ];
		}
		$this->keys[ $key ] = true;
		return $key;
	}

	/**
	 * Add a field and remember how to find its values in source entries.
	 *
	 * @param string               $source_id   Source field ID.
	 * @param string               $source_type Source field type.
	 * @param array<string, mixed> $field       Raw Fennec definition (with key).
	 * @param array<string, mixed> $extra       choices (source value => label), parts (source input => part).
	 */
	public function add( string $source_id, string $source_type, array $field, array $extra = array() ): void {
		$this->fields[]          = $field;
		$this->map[ $source_id ] = array_merge(
			array(
				'key'         => (string) $field['key'],
				'type'        => (string) $field['type'],
				'source_type' => $source_type,
				'choices'     => array(),
				'parts'       => array(),
			),
			$extra
		);
	}

	/**
	 * Fennec key of a source field, or '' when it was not imported.
	 *
	 * @param string $source_id Source field ID.
	 */
	public function key_of( string $source_id ): string {
		return (string) ( $this->map[ $source_id ]['key'] ?? '' );
	}

	/**
	 * Keys of fields added so far, in order.
	 *
	 * @return list<string>
	 */
	public function keys(): array {
		return array_map( static fn( array $field ): string => (string) $field['key'], $this->fields );
	}

	/**
	 * Attach conditions to the last-added field, checking every rule points at an earlier field.
	 *
	 * @param string                                                      $label  Field label (report).
	 * @param string                                                      $action show|hide.
	 * @param string                                                      $match_type all|any.
	 * @param list<array{field: string, operator: string, value: string}> $rules  Rules with Fennec keys.
	 * @param string[]                                                    $lossy  Report lines for approximated rules.
	 */
	public function set_conditions( string $label, string $action, string $match_type, array $rules, array $lossy = array() ): void {
		$index   = count( $this->fields ) - 1;
		$earlier = array_slice( $this->keys(), 0, $index );
		$kept    = array();
		foreach ( $rules as $rule ) {
			if ( '' === $rule['field'] || ! in_array( $rule['field'], $earlier, true ) ) {
				/* translators: %s: field label */
				$this->note( 'logic', sprintf( __( '"%s": a rule was dropped because it refers to a field that was not imported or comes later in the form.', 'fennec-forms' ), $label ) );
				continue;
			}
			$kept[] = $rule;
		}
		foreach ( $lossy as $line ) {
			$this->note( 'logic', $line );
		}
		if ( array() === $kept ) {
			return;
		}
		$this->fields[ $index ]['conditions'] = array(
			'enabled' => 1,
			'action'  => 'hide' === $action ? 'hide' : 'show',
			'match'   => 'any' === $match_type ? 'any' : 'all',
			'rules'   => $kept,
		);
		/* translators: 1: field label, 2: number of rules */
		$this->note( 'logic', sprintf( _n( '"%1$s": %2$d condition imported.', '"%1$s": %2$d conditions imported.', count( $kept ), 'fennec-forms' ), $label, count( $kept ) ) );
	}

	/**
	 * Human label for a machine name ("your-name" -> "Your name").
	 *
	 * @param string $name Name.
	 */
	public static function humanize( string $name ): string {
		$text = trim( (string) preg_replace( '/[\s_\-]+/', ' ', $name ) );
		return '' === $text ? __( 'Field', 'fennec-forms' ) : ucfirst( strtolower( $text ) );
	}

	/**
	 * Plain text from source HTML (labels, messages).
	 *
	 * @param string $html HTML.
	 */
	public static function text( string $html ): string {
		$text = html_entity_decode( $html, ENT_QUOTES, 'UTF-8' );
		$text = (string) preg_replace( '#<br\s*/?>|</p>\s*<p[^>]*>#i', "\n", $text );
		return trim( sanitize_textarea_field( self::unwrap_tags( $text ) ) );
	}

	/**
	 * Drop the angle brackets around merge tags: "<[your-email]>" or "<{Email:2}>"
	 * (a "From:" line) would otherwise be removed as an HTML tag.
	 *
	 * @param string $text Text.
	 */
	public static function unwrap_tags( string $text ): string {
		return (string) preg_replace( '/<\s*([\[{][^<>\[\]{}]+[\]}])\s*>/', '$1', $text );
	}

	/**
	 * A source value as a string; '' for anything else (export files are edited by hand, too).
	 *
	 * @param mixed $value Value.
	 */
	public static function str( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Say which recipients of the admin notification could not be taken over.
	 *
	 * @param string[] $emails  Addresses that were imported.
	 * @param string[] $dropped Recipients that are not an address.
	 */
	public function note_recipients( array $emails, array $dropped ): void {
		$emails = array_filter( $emails );
		if ( array() !== $dropped ) {
			$this->note(
				'notifications',
				sprintf(
					/* translators: 1: recipients that were left out, 2: addresses that will receive the email */
					__( 'These recipients could not be imported: %1$s. The admin notification goes to %2$s. Check it before you publish the form.', 'fennec-forms' ),
					implode( ', ', $dropped ),
					array() !== $emails ? implode( ', ', $emails ) : __( 'the site administrator\'s address', 'fennec-forms' )
				)
			);
		}
	}

	/**
	 * Uses remove_accents() when WordPress is loaded (unit tests run without it).
	 *
	 * @param string $text Text.
	 */
	private static function ascii( string $text ): string {
		return function_exists( 'remove_accents' ) ? remove_accents( $text ) : $text;
	}
}
