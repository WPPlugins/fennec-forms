<?php
/**
 * What a submission costs.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Payments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure: turns a form and its validated values into order lines and a total
 * (integer minor units), and an order into Stripe Checkout Session parameters.
 */
final class Order {

	/**
	 * @param array<string, mixed> $form     Form (fields, title, settings).
	 * @param array<string, mixed> $values   Validated, normalized values (hidden fields absent).
	 * @param string               $currency ISO code.
	 * @return array{currency: string, lines: list<array{key: string, name: string, unit: int, quantity: int, amount: int}>, total: int, combined: bool, discounted: bool}
	 */
	public static function from_submission( array $form, array $values, string $currency ): array {
		$lines     = array();
		$sum       = 0;
		$total_key = '';
		foreach ( (array) $form['fields'] as $field ) {
			$key = (string) ( $field['key'] ?? '' );
			if ( 'total' === ( $field['type'] ?? '' ) && array_key_exists( $key, $values ) && '' === $total_key ) {
				$total_key = $key;
			}
			if ( 'product' !== ( $field['type'] ?? '' ) || ! is_array( $values[ $key ] ?? null ) || ! isset( $values[ $key ]['amount'] ) ) {
				continue;
			}
			$value   = $values[ $key ];
			$amount  = Money::to_minor( (string) $value['amount'], $currency );
			$lines[] = array(
				'key'      => $key,
				'name'     => (string) $value['product'],
				'unit'     => Money::to_minor( (string) $value['price'], $currency ),
				'quantity' => max( 1, (int) $value['quantity'] ),
				'amount'   => $amount,
			);
			$sum    += $amount;
		}

		$total = $sum;
		if ( '' !== $total_key && is_numeric( $values[ $total_key ] ?? null ) ) {
			$total = Money::to_minor( (string) $values[ $total_key ], $currency );
		}
		// Stripe takes no negative line, so an order with a discount is charged as one
		// line, and so is a total that is not the sum of the products.
		$discounted = array() !== $lines && min( array_column( $lines, 'amount' ) ) < 0;
		$combined   = $discounted || $total !== $sum;
		if ( $combined ) {
			$lines = array(
				array(
					'key'      => $total_key,
					'name'     => (string) ( $form['title'] ?? '' ),
					'unit'     => $total,
					'quantity' => 1,
					'amount'   => $total,
				),
			);
		}

		return array(
			'currency'   => strtolower( $currency ),
			'lines'      => $total > 0 ? $lines : array(),
			'total'      => max( 0, $total ),
			'combined'   => $combined,
			'discounted' => $discounted,
		);
	}

	/**
	 * What Stripe would charge for these line items (minor units).
	 *
	 * @param list<array<string, mixed>> $items Checkout line items.
	 */
	public static function items_total( array $items ): int {
		$sum = 0;
		foreach ( $items as $item ) {
			$sum += (int) $item['quantity'] * (int) $item['price_data']['unit_amount'];
		}
		return $sum;
	}

	/**
	 * Whether a form collects payments (has a product field).
	 *
	 * @param array<string, mixed> $form Form.
	 */
	public static function form_has_products( array $form ): bool {
		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			if ( 'product' === ( $field['type'] ?? '' ) || 'total' === ( $field['type'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stripe Checkout Session parameters. Prices are sent inline (price_data),
	 * so admins never create Products or Prices in the Stripe dashboard.
	 * No Stripe Connect and no application fee: the payment goes to the site
	 * owner's own account, in full.
	 *
	 * @param array<string, mixed> $order    From from_submission().
	 * @param array<string, mixed> $context  form_id, entry_id, site, description, email, success_url, cancel_url.
	 * @return array<string, mixed>
	 */
	public static function checkout_params( array $order, array $context ): array {
		$metadata = array(
			'fennec_form_id'  => (string) (int) $context['form_id'],
			'fennec_entry_id' => (string) (int) $context['entry_id'],
			'fennec_site'     => (string) $context['site'],
		);
		$items    = array();
		foreach ( $order['lines'] as $line ) {
			if ( $line['unit'] <= 0 ) {
				continue; // Free options are recorded on the entry but not sent as zero-price lines.
			}
			$items[] = array(
				'quantity'   => $line['quantity'],
				'price_data' => array(
					'currency'     => $order['currency'],
					'unit_amount'  => $line['unit'],
					'product_data' => array( 'name' => mb_substr( '' !== $line['name'] ? $line['name'] : (string) $context['description'], 0, 250 ) ),
				),
			);
		}

		$params = array(
			'mode'                => 'payment',
			'line_items'          => $items,
			'success_url'         => (string) $context['success_url'],
			'cancel_url'          => (string) $context['cancel_url'],
			'client_reference_id' => (string) (int) $context['entry_id'],
			'metadata'            => $metadata,
			'payment_intent_data' => array(
				'metadata'    => $metadata,
				'description' => mb_substr( (string) $context['description'], 0, 1000 ),
			),
		);
		if ( '' !== (string) ( $context['email'] ?? '' ) ) {
			$params['customer_email'] = (string) $context['email'];
		}
		return $params;
	}
}
