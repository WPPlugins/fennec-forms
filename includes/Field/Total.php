<?php
/**
 * Order total.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Forms\Payments\Money;
use Fennec\Forms\Payments\Settings;

/**
 * Shows the running total live and stores the amount that was charged. The
 * browser's number is display only: Payments\Controller recomputes it from the
 * product fields on submit.
 */
class Total extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'total';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Total', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function group(): string {
		return 'payment';
	}

	/**
	 * {@inheritDoc}
	 */
	public function config_schema(): array {
		/**
		 * Settings of the Total field (none in this plugin).
		 *
		 * @param array<string, array<string, mixed>> $schema Settings schema.
		 */
		return (array) apply_filters( 'fennec_forms_total_config_schema', array() );
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize_config( array $raw ): array {
		$config = parent::sanitize_config( $raw );
		if ( isset( $raw['calculation'] ) && ! isset( $config['calculation'] ) ) {
			// Set by an add-on: keep it while that add-on is inactive.
			$config['calculation'] = sanitize_key( (string) $raw['calculation'] );
		}
		if ( isset( $config['calculation'] ) ) {
			$config['calculation'] = sanitize_key( (string) $config['calculation'] );
		}
		return $config;
	}

	/**
	 * Computed on the server; the browser value is ignored.
	 *
	 * {@inheritDoc}
	 */
	public function sanitize( $raw, array $field ) {
		return '';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_empty( $value ): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		$currency = Settings::currency();
		return sprintf(
			'<output class="fennec-form__total" id="%s" aria-live="polite" data-fennec-total="%s" data-symbol="%s" data-decimals="%d" data-calculation="%s">%s</output>',
			esc_attr( $ctx['id'] ),
			esc_attr( $field['key'] ),
			esc_attr( Money::symbol( $currency ) ),
			Money::decimals( $currency ),
			esc_attr( (string) ( $field['config']['calculation'] ?? '' ) ),
			esc_html( Money::format( 0, $currency ) )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function format( $value, array $field ): string {
		if ( ! is_scalar( $value ) || '' === (string) $value || ! is_numeric( $value ) ) {
			return '';
		}
		$currency = Settings::currency();
		return Money::format( Money::to_minor( (string) $value, $currency ), $currency );
	}
}
