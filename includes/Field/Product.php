<?php
/**
 * Product (a priced item).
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
 * A fixed price, or a choice of priced options ("Name | price" per line), with
 * an optional quantity. A fixed price without a quantity is always charged when
 * the field is required (a fee), otherwise it is an add-on the visitor ticks.
 * Prices always come from the field settings, never from
 * the browser, so a visitor cannot change what they are charged.
 *
 * Stored value: product, option, price (unit, decimal string), quantity, amount.
 */
class Product extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'product';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Product', 'fennec-forms' );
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
		$schema = array(
			'price'        => array(
				'type'    => 'number',
				'label'   => __( 'Price (mark the field Required to always charge it; otherwise visitors tick a box to add it)', 'fennec-forms' ),
				'default' => '',
			),
			'choices'      => array(
				'type'    => 'textarea',
				'label'   => __( 'Or offer options — one per line as Name | price (replaces the price above)', 'fennec-forms' ),
				'default' => '',
			),
			'display'      => array(
				'type'    => 'select',
				'label'   => __( 'Show options as', 'fennec-forms' ),
				'default' => 'radio',
				'choices' => array(
					'radio'  => __( 'Radio buttons', 'fennec-forms' ),
					'select' => __( 'Dropdown', 'fennec-forms' ),
				),
			),
			'quantity'     => array(
				'type'    => 'bool',
				'label'   => __( 'Let visitors choose a quantity', 'fennec-forms' ),
				'default' => false,
			),
			'max_quantity' => array(
				'type'    => 'number',
				'label'   => __( 'Maximum quantity (empty for no limit)', 'fennec-forms' ),
				'default' => '',
			),
		);
		/**
		 * Extra product settings (for add-ons).
		 *
		 * @param array<string, array<string, mixed>> $schema Settings schema.
		 */
		return (array) apply_filters( 'fennec_forms_product_config_schema', $schema );
	}

	/**
	 * Priced options: name => decimal price. Empty for a fixed-price product.
	 *
	 * @param array<string, mixed> $field Definition.
	 * @return array<string, string>
	 */
	public static function choices( array $field ): array {
		$currency = self::currency();
		$out      = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $field['config']['choices'] ?? '' ) ) as $line ) {
			$parts = explode( '|', (string) $line, 2 );
			$name  = trim( sanitize_text_field( $parts[0] ) );
			if ( '' === $name || isset( $out[ $name ] ) ) {
				continue;
			}
			$price        = Money::parse( trim( $parts[1] ?? '0' ), $currency );
			$out[ $name ] = '' === $price ? Money::from_minor( 0, $currency ) : $price;
		}
		return $out;
	}

	/**
	 * Labels of products that have neither a price nor options.
	 *
	 * @param array<mixed> $fields Field definitions.
	 * @return list<string>
	 */
	public static function without_price( array $fields ): array {
		$labels = array();
		foreach ( $fields as $field ) {
			if ( is_array( $field ) && 'product' === ( $field['type'] ?? '' ) && array() === self::choices( $field ) && '' === Money::parse( $field['config']['price'] ?? '', self::currency() ) ) {
				$labels[] = (string) ( $field['label'] ?? '' );
			}
		}
		return $labels;
	}

	/**
	 * Unit price for a chosen option (or the fixed price), decimal string.
	 *
	 * @param array<string, mixed> $field  Definition.
	 * @param string               $option Chosen option ('' for fixed price).
	 */
	public static function unit_price( array $field, string $option ): string {
		$choices = self::choices( $field );
		if ( array() !== $choices ) {
			return $choices[ $option ] ?? '';
		}
		$price = Money::parse( $field['config']['price'] ?? '', self::currency() );
		return '' === $price ? Money::from_minor( 0, self::currency() ) : $price;
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize_config( array $raw ): array {
		$config = parent::sanitize_config( $raw );
		// Keep the price the admin typed, normalized ("49" or "$49" -> "49.00"), or empty.
		$config['price'] = is_scalar( $raw['price'] ?? null ) ? Money::parse( (string) $raw['price'], self::currency() ) : '';
		return $config;
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize( $raw, array $field ) {
		$raw     = is_array( $raw ) ? $raw : array();
		$choices = self::choices( $field );
		$option  = array() !== $choices && is_scalar( $raw['option'] ?? null ) ? sanitize_text_field( (string) $raw['option'] ) : '';
		if ( ! empty( $field['config']['quantity'] ) ) {
			$quantity = is_scalar( $raw['quantity'] ?? null ) ? trim( sanitize_text_field( (string) $raw['quantity'] ) ) : '';
		} elseif ( array() === $choices && ! self::is_always_charged( $field ) ) {
			// An optional fixed-price add-on: ordered only when its box is ticked.
			$quantity = '1' === ( is_scalar( $raw['quantity'] ?? null ) ? (string) $raw['quantity'] : '' ) ? '1' : '';
		} else {
			$quantity = '1';
		}
		if ( ( array() !== $choices && '' === $option ) || '' === $quantity || '0' === $quantity ) {
			return '';
		}
		return array(
			'option'   => self::limit( $option, 200 ),
			'quantity' => self::limit( $quantity, 10 ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field ): ?string {
		if ( ! is_array( $value ) ) {
			return __( 'Please choose an option.', 'fennec-forms' );
		}
		$choices = self::choices( $field );
		if ( array() !== $choices && ! isset( $choices[ (string) $value['option'] ] ) ) {
			return __( 'Please choose from the listed options.', 'fennec-forms' );
		}
		$quantity = (string) $value['quantity'];
		if ( ! ctype_digit( $quantity ) || (int) $quantity < 1 ) {
			return __( 'Please enter a whole number of 1 or more.', 'fennec-forms' );
		}
		$max = $field['config']['max_quantity'] ?? '';
		if ( is_numeric( $max ) && (int) $max > 0 && (int) $quantity > (int) $max ) {
			/* translators: %d: maximum quantity */
			return sprintf( __( 'You can order at most %d.', 'fennec-forms' ), (int) $max );
		}
		return null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function normalize( $value, array $field ) {
		$currency = self::currency();
		$option   = (string) $value['option'];
		$quantity = (int) $value['quantity'];
		$unit     = self::unit_price( $field, $option );
		return array(
			'product'  => '' !== $option ? $option : (string) $field['label'],
			'option'   => $option,
			'price'    => $unit,
			'quantity' => $quantity,
			'amount'   => Money::from_minor( Money::to_minor( $unit, $currency ) * $quantity, $currency ),
			'currency' => $currency,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		$currency = self::currency();
		$choices  = self::choices( $field );
		$value    = is_array( $value ) ? $value : array();
		$suffix   = self::price_suffix( $field );
		$html     = sprintf( '<div class="fennec-form__product" data-fennec-product="%s" data-currency="%s">', esc_attr( $field['key'] ), esc_attr( $currency ) );
		$has_qty  = ! empty( $field['config']['quantity'] );

		if ( array() !== $choices ) {
			$current = (string) ( $value['option'] ?? '' );
			if ( 'select' === ( $field['config']['display'] ?? 'radio' ) ) {
				$html .= sprintf( '<select id="%s" name="%s"%s><option value="">%s</option>', esc_attr( $ctx['id'] ), esc_attr( $ctx['name'] . '[option]' ), $ctx['attrs'], esc_html__( '— Select —', 'fennec-forms' ) );
				foreach ( $choices as $name => $price ) {
					$html .= sprintf(
						'<option value="%s" data-price="%s"%s>%s</option>',
						esc_attr( $name ),
						esc_attr( $price ),
						selected( $current, $name, false ),
						esc_html( $name . ' — ' . Money::format( Money::to_minor( $price, $currency ), $currency ) . $suffix )
					);
				}
				$html .= '</select>';
			} else {
				$html .= sprintf( '<div class="fennec-form__choices" role="radiogroup" aria-label="%s">', esc_attr( (string) $field['label'] ) );
				$index = 0;
				foreach ( $choices as $name => $price ) {
					$html .= sprintf(
						'<label class="fennec-form__choice"><input type="radio" id="%s" name="%s" value="%s" data-price="%s"%s%s> <span class="fennec-form__choice-label">%s</span> <span class="fennec-form__price">%s</span></label>',
						esc_attr( 0 === $index ? $ctx['id'] : $ctx['id'] . '-' . $index ),
						esc_attr( $ctx['name'] . '[option]' ),
						esc_attr( $name ),
						esc_attr( $price ),
						checked( $current, $name, false ),
						0 === $index ? $ctx['required_attr'] : '',
						esc_html( $name ),
						esc_html( Money::format( Money::to_minor( $price, $currency ), $currency ) . $suffix )
					);
					++$index;
				}
				$html .= '</div>';
			}
		} elseif ( ! $has_qty && ! self::is_always_charged( $field ) ) {
			// Optional add-on: a checkbox, so nothing is charged unless the visitor asks for it.
			$price = self::unit_price( $field, '' );
			$html .= sprintf(
				'<label class="fennec-form__choice fennec-form__addon"><input type="checkbox" id="%s" name="%s" value="1" data-price="%s"%s%s> <span class="fennec-form__choice-label">%s</span> <span class="fennec-form__price">%s</span></label>',
				esc_attr( $ctx['id'] ),
				esc_attr( $ctx['name'] . '[quantity]' ),
				esc_attr( $price ),
				checked( '1', (string) ( $value['quantity'] ?? '' ), false ),
				$ctx['attrs'],
				esc_html__( 'Add to my order', 'fennec-forms' ),
				esc_html( Money::format( Money::to_minor( $price, $currency ), $currency ) . $suffix )
			);
		} else {
			$price = self::unit_price( $field, '' );
			$html .= sprintf(
				'<p class="fennec-form__price" data-price="%s"%s>%s</p>',
				esc_attr( $price ),
				$has_qty ? '' : sprintf( ' id="%s"', esc_attr( $ctx['id'] ) ),
				esc_html( Money::format( Money::to_minor( $price, $currency ), $currency ) . $suffix )
			);
		}

		if ( $has_qty ) {
			$qty_id = array() !== $choices ? $ctx['id'] . '-qty' : $ctx['id'];
			$max    = $field['config']['max_quantity'] ?? '';
			$html  .= sprintf(
				'<div class="fennec-form__quantity"><label class="fennec-form__sublabel" for="%s">%s</label><input type="number" id="%s" name="%s" value="%s" min="%d" step="1" inputmode="numeric"%s%s></div>',
				esc_attr( $qty_id ),
				esc_html__( 'Quantity', 'fennec-forms' ),
				esc_attr( $qty_id ),
				esc_attr( $ctx['name'] . '[quantity]' ),
				esc_attr( (string) ( $value['quantity'] ?? ( empty( $field['required'] ) ? '' : '1' ) ) ),
				empty( $field['required'] ) ? 0 : 1,
				is_numeric( $max ) && (int) $max > 0 ? sprintf( ' max="%d"', (int) $max ) : '',
				array() !== $choices ? '' : $ctx['attrs']
			);
		}

		return $html . '</div>';
	}

	/**
	 * {@inheritDoc}
	 */
	public function format( $value, array $field ): string {
		if ( ! is_array( $value ) || ! isset( $value['amount'] ) ) {
			return '';
		}
		// The currency the visitor saw; entries from before 1.1.15 do not hold it.
		$currency = isset( Money::CURRENCIES[ $value['currency'] ?? '' ] ) ? (string) $value['currency'] : self::currency();
		$amount   = Money::format( Money::to_minor( (string) $value['amount'], $currency ), $currency ) . self::price_suffix( $field );
		$quantity = (int) ( $value['quantity'] ?? 1 );
		return $quantity > 1
			? sprintf( '%s × %d — %s', (string) $value['product'], $quantity, $amount )
			: sprintf( '%s — %s', (string) $value['product'], $amount );
	}

	/**
	 * A fixed-price product without a quantity is charged on every submission
	 * when it is required (a fee); otherwise it is an add-on the visitor ticks.
	 *
	 * @param array<string, mixed> $field Definition.
	 */
	public static function is_always_charged( array $field ): bool {
		return ! empty( $field['required'] );
	}

	/**
	 * Text after a price, added by add-ons (for example " / month").
	 *
	 * @param array<string, mixed> $field Definition.
	 */
	public static function price_suffix( array $field ): string {
		/**
		 * Text shown after a product's price.
		 *
		 * @param string               $suffix Default ''.
		 * @param array<string, mixed> $field  Product field.
		 */
		return (string) apply_filters( 'fennec_forms_product_price_suffix', '', $field );
	}

	/**
	 * Store currency.
	 */
	private static function currency(): string {
		return Settings::currency();
	}
}
