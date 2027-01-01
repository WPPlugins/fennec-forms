<?php
/**
 * Number.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Number with optional bounds.
 */
class Number extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'number';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Number', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function supports_placeholder(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function config_schema(): array {
		return array(
			'min'  => array(
				'type'    => 'number',
				'label'   => __( 'Minimum', 'fennec-forms' ),
				'default' => '',
			),
			'max'  => array(
				'type'    => 'number',
				'label'   => __( 'Maximum', 'fennec-forms' ),
				'default' => '',
			),
			'step' => array(
				'type'    => 'number',
				'label'   => __( 'Step (e.g. 1 for whole numbers)', 'fennec-forms' ),
				'default' => '',
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field ): ?string {
		if ( ! is_numeric( $value ) ) {
			return __( 'Please enter a number.', 'fennec-forms' );
		}
		$config = $field['config'] ?? array();
		if ( is_numeric( $config['min'] ?? '' ) && (float) $value < (float) $config['min'] ) {
			/* translators: %s: minimum */
			return sprintf( __( 'Please enter %s or more.', 'fennec-forms' ), (string) $config['min'] );
		}
		if ( is_numeric( $config['max'] ?? '' ) && (float) $value > (float) $config['max'] ) {
			/* translators: %s: maximum */
			return sprintf( __( 'Please enter %s or less.', 'fennec-forms' ), (string) $config['max'] );
		}
		if ( is_numeric( $config['step'] ?? '' ) && (float) $config['step'] > 0 ) {
			$base  = is_numeric( $config['min'] ?? '' ) ? (float) $config['min'] : 0.0;
			$steps = ( (float) $value - $base ) / (float) $config['step'];
			if ( abs( $steps - round( $steps ) ) > 1e-9 ) {
				return __( 'Please enter a valid value.', 'fennec-forms' );
			}
		}
		return null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		$extra = '';
		foreach ( array( 'min', 'max', 'step' ) as $attr ) {
			if ( is_numeric( $field['config'][ $attr ] ?? '' ) ) {
				$extra .= sprintf( ' %s="%s"', $attr, esc_attr( (string) $field['config'][ $attr ] ) );
			}
		}
		return $this->input( 'number', $field, $value, $ctx, ( '' === $extra || false === strpos( $extra, 'step=' ) ? ' step="any"' : '' ) . $extra . ' inputmode="decimal"' );
	}
}
