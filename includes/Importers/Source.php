<?php
/**
 * An importable form plugin.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Importers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads another plugin's forms (and entries, when it stores them) straight
 * from the database, so the other plugin does not even need to be active.
 * Nothing in the source is ever changed.
 */
abstract class Source {

	/** Object-cache group for import-time reads of other plugins' tables. */
	public const CACHE_GROUP = 'fennec_forms_import';

	/** Import-time reads are cached briefly, so a running import still sees current data. */
	public const CACHE_TTL = MINUTE_IN_SECONDS;

	/**
	 * Machine ID: wpforms | cf7 | gravityforms.
	 */
	abstract public function id(): string;

	/**
	 * Product name.
	 */
	abstract public function label(): string;

	/**
	 * Forms found on this site.
	 *
	 * @return list<array{id: string, title: string, entries: int}>
	 */
	abstract public function forms(): array;

	/**
	 * Raw form data for one form (as the source stores it), or null.
	 *
	 * @param string $id Source form ID.
	 * @return array<string, mixed>|null
	 */
	abstract public function load( string $id ): ?array;

	/**
	 * Translate a raw form. Pure: no database access.
	 *
	 * @param array<string, mixed> $raw Raw form.
	 */
	abstract public function map( array $raw ): Mapped_Form;

	/**
	 * Whether this source keeps entries in the database.
	 */
	public function stores_entries(): bool {
		return false;
	}

	/**
	 * Entries after a source entry ID, oldest first, already converted to Fennec values.
	 *
	 * @param string      $id     Source form ID.
	 * @param Mapped_Form $mapped The mapped form.
	 * @param int         $after  Last imported source entry ID.
	 * @param int         $limit  Batch size.
	 * @return list<array{source_id: int, values: array<string, mixed>, created_at: string, status: string, starred: bool, payment: array<string, mixed>}>|\WP_Error
	 */
	public function entries( string $id, Mapped_Form $mapped, int $after, int $limit ): array|\WP_Error {
		unset( $id, $mapped, $after, $limit );
		return array();
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 */
	protected static function table_exists( string $table ): bool {
		global $wpdb;
		$found = false;
		$name  = wp_cache_get( 'table:' . $table, self::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- read-only check that the source plugin's table exists (WordPress has no table-exists API); prepared and cached for one minute.
			$name = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			wp_cache_set( 'table:' . $table, $name, self::CACHE_GROUP, self::CACHE_TTL );
		}
		return $table === $name;
	}

	/**
	 * Cache key for one import-time read of another plugin's table.
	 *
	 * @param string            $name Query name.
	 * @param array<int, mixed> $args Query arguments.
	 */
	protected static function cache_key( string $name, array $args ): string {
		return static::class . ':' . $name . ':' . md5( (string) wp_json_encode( $args ) );
	}

	/**
	 * Convert one source value to the stored shape of its Fennec field.
	 *
	 * @param array<string, mixed> $meta  Map entry (key, type, choices, parts).
	 * @param mixed                $value Source value (string, list, or part => value).
	 * @return mixed|null Null when empty.
	 */
	public static function convert( array $meta, $value ) {
		$type = (string) $meta['type'];
		switch ( $type ) {
			case 'name':
			case 'address':
				$parts = array();
				foreach ( (array) $value as $part => $text ) {
					if ( is_scalar( $text ) && '' !== trim( (string) $text ) ) {
						$parts[ (string) $part ] = sanitize_text_field( (string) $text );
					}
				}
				return array() === $parts ? null : $parts;
			case 'checkbox':
				$labels = array();
				foreach ( is_array( $value ) ? $value : preg_split( '/\r\n|\n/', Mapped_Form::str( $value ) ) as $item ) {
					$item = trim( Mapped_Form::str( $item ) );
					if ( '' !== $item ) {
						$labels[] = sanitize_text_field( (string) ( $meta['choices'][ $item ] ?? $item ) );
					}
				}
				return array() === $labels ? null : array_values( array_unique( $labels ) );
			case 'select':
			case 'radio':
				$item = trim( Mapped_Form::str( is_array( $value ) ? reset( $value ) : $value ) );
				return '' === $item ? null : sanitize_text_field( (string) ( $meta['choices'][ $item ] ?? $item ) );
			case 'textarea':
				$text = is_array( $value ) ? implode( "\n", array_map( array( Mapped_Form::class, 'str' ), $value ) ) : Mapped_Form::str( $value );
				return '' === trim( $text ) ? null : sanitize_textarea_field( $text );
			case 'date':
				$text = Mapped_Form::str( $value );
				$time = strtotime( $text );
				return false === $time || '' === trim( $text ) ? null : gmdate( 'Y-m-d', $time );
			case 'time':
				$text = Mapped_Form::str( $value );
				$time = strtotime( '1970-01-01 ' . $text );
				return false === $time || '' === trim( $text ) ? null : gmdate( 'H:i', $time );
			case 'consent':
				return in_array( trim( Mapped_Form::str( $value ) ), array( '', '0' ), true ) ? null : sanitize_text_field( (string) ( $meta['consent_text'] ?? 'yes' ) );
			case 'product':
				if ( ! is_array( $value ) || ! isset( $value['amount'] ) ) {
					return null;
				}
				return array(
					'product'  => sanitize_text_field( Mapped_Form::str( $value['product'] ?? '' ) ),
					'option'   => sanitize_text_field( Mapped_Form::str( $value['option'] ?? '' ) ),
					'price'    => sanitize_text_field( Mapped_Form::str( $value['price'] ?? '' ) ),
					'quantity' => absint( $value['quantity'] ?? 1 ),
					'amount'   => sanitize_text_field( Mapped_Form::str( $value['amount'] ) ),
				);
			case 'file':
				$urls = array();
				foreach ( is_array( $value ) ? $value : preg_split( '/[\s,]+/', Mapped_Form::str( $value ) ) as $url ) {
					$url = esc_url_raw( trim( Mapped_Form::str( $url ) ) );
					if ( '' !== $url ) {
						$urls[] = $url;
					}
				}
				return array() === $urls ? null : $urls;
			default:
				$text = is_array( $value ) ? implode( ', ', array_map( array( Mapped_Form::class, 'str' ), $value ) ) : Mapped_Form::str( $value );
				return '' === trim( $text ) ? null : sanitize_text_field( $text );
		}
	}
}
