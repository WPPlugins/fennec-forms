<?php
/**
 * Date.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Date (stored as YYYY-MM-DD, shown in the site's date format).
 */
class Date extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'date';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Date', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function config_schema(): array {
		return array(
			'min' => array(
				'type'    => 'text',
				'label'   => __( 'Earliest (YYYY-MM-DD or "today")', 'fennec-forms' ),
				'default' => '',
			),
			'max' => array(
				'type'    => 'text',
				'label'   => __( 'Latest (YYYY-MM-DD or "today")', 'fennec-forms' ),
				'default' => '',
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field ): ?string {
		if ( ! self::is_date( (string) $value ) ) {
			return __( 'Please enter a valid date.', 'fennec-forms' );
		}
		$min = self::bound( (string) ( $field['config']['min'] ?? '' ) );
		$max = self::bound( (string) ( $field['config']['max'] ?? '' ) );
		if ( '' !== $min && $value < $min ) {
			/* translators: %s: date */
			return sprintf( __( 'Please choose %s or later.', 'fennec-forms' ), self::display( $min ) );
		}
		if ( '' !== $max && $value > $max ) {
			/* translators: %s: date */
			return sprintf( __( 'Please choose %s or earlier.', 'fennec-forms' ), self::display( $max ) );
		}
		return null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		$extra = '';
		foreach ( array( 'min', 'max' ) as $attr ) {
			$bound = self::bound( (string) ( $field['config'][ $attr ] ?? '' ) );
			if ( '' !== $bound ) {
				$extra .= sprintf( ' %s="%s"', $attr, esc_attr( $bound ) );
			}
		}
		return $this->input( 'date', $field, $value, $ctx, $extra );
	}

	/**
	 * {@inheritDoc}
	 */
	public function format( $value, array $field ): string {
		return self::is_date( (string) $value ) ? self::display( (string) $value ) : parent::format( $value, $field );
	}

	/**
	 * @param string $value YYYY-MM-DD.
	 */
	public static function is_date( string $value ): bool {
		return (bool) preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * @param string $bound Configured bound.
	 */
	private static function bound( string $bound ): string {
		if ( 'today' === strtolower( $bound ) ) {
			return function_exists( 'current_time' ) ? (string) current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		}
		return self::is_date( $bound ) ? $bound : '';
	}

	/**
	 * @param string $date YYYY-MM-DD.
	 */
	private static function display( string $date ): string {
		return function_exists( 'date_i18n' ) ? (string) date_i18n( (string) get_option( 'date_format' ), (int) strtotime( $date . ' 12:00:00' ) ) : $date;
	}
}
