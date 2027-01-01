<?php
/**
 * Conditional logic: show or hide a field based on earlier answers.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure rule logic, mirrored in assets/js/front.js — keep the two in step.
 *
 * Rules may only reference fields above the field they belong to, so visibility
 * is decided in one ordered pass and a hidden field reads as empty to later rules.
 */
final class Conditions {

	public const OPERATORS = array( 'is', 'is_not', 'contains', 'not_contains', 'empty', 'not_empty', 'gt', 'lt' );

	/**
	 * @return array<string, string> operator => label.
	 */
	public static function labels(): array {
		return array(
			'is'           => __( 'is', 'fennec-forms' ),
			'is_not'       => __( 'is not', 'fennec-forms' ),
			'contains'     => __( 'contains', 'fennec-forms' ),
			'not_contains' => __( 'does not contain', 'fennec-forms' ),
			'empty'        => __( 'is empty', 'fennec-forms' ),
			'not_empty'    => __( 'is not empty', 'fennec-forms' ),
			'gt'           => __( 'is greater than', 'fennec-forms' ),
			'lt'           => __( 'is less than', 'fennec-forms' ),
		);
	}

	/**
	 * Normalize raw conditions. Returns null when there is nothing to apply.
	 *
	 * @param mixed    $raw          Raw conditions (builder POST or ability input).
	 * @param string[] $earlier_keys Keys of fields above this one.
	 * @return array{action: string, match: string, rules: list<array{field: string, operator: string, value: string}>}|null
	 */
	public static function sanitize( $raw, array $earlier_keys ): ?array {
		if ( ! is_array( $raw ) || ( array_key_exists( 'enabled', $raw ) && empty( $raw['enabled'] ) ) ) {
			return null;
		}

		$rules = array();
		foreach ( is_array( $raw['rules'] ?? null ) ? $raw['rules'] : array() as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$field    = sanitize_key( (string) ( $rule['field'] ?? '' ) );
			$operator = sanitize_key( (string) ( $rule['operator'] ?? 'is' ) );
			if ( ! in_array( $field, $earlier_keys, true ) || ! in_array( $operator, self::OPERATORS, true ) ) {
				continue;
			}
			$rules[] = array(
				'field'    => $field,
				'operator' => $operator,
				'value'    => in_array( $operator, array( 'empty', 'not_empty' ), true ) ? '' : sanitize_text_field( (string) ( $rule['value'] ?? '' ) ),
			);
		}

		if ( array() === $rules ) {
			return null;
		}

		return array(
			'action' => 'hide' === ( $raw['action'] ?? '' ) ? 'hide' : 'show',
			'match'  => 'any' === ( $raw['match'] ?? '' ) ? 'any' : 'all',
			'rules'  => $rules,
		);
	}

	/**
	 * @param array<string, mixed>|null $conditions Sanitized conditions.
	 * @param array<string, mixed>      $values     Values of visible fields so far.
	 */
	public static function is_visible( ?array $conditions, array $values ): bool {
		if ( null === $conditions || empty( $conditions['rules'] ) ) {
			return true;
		}

		$met = 'any' !== $conditions['match'];
		foreach ( $conditions['rules'] as $rule ) {
			$matches = self::rule_matches( $rule, $values[ $rule['field'] ] ?? '' );
			if ( 'any' === $conditions['match'] && $matches ) {
				$met = true;
				break;
			}
			if ( 'any' !== $conditions['match'] && ! $matches ) {
				$met = false;
				break;
			}
		}

		return 'hide' === $conditions['action'] ? ! $met : $met;
	}

	/**
	 * @param array{operator: string, value: string} $rule  Rule.
	 * @param mixed                                  $value Field value (string, or list for checkboxes).
	 */
	public static function rule_matches( array $rule, $value ): bool {
		// Checkbox lists and composite parts (name, address) are several items; blank parts never count.
		$items  = array_values( array_filter( array_map( 'strval', is_array( $value ) ? $value : array( $value ) ), 'strlen' ) );
		$target = trim( $rule['value'] );

		switch ( $rule['operator'] ) {
			case 'empty':
				return array() === $items;
			case 'not_empty':
				return array() !== $items;
			case 'is':
				return self::any( $items, static fn( string $item ): bool => 0 === strcasecmp( trim( $item ), $target ) );
			case 'is_not':
				return ! self::any( $items, static fn( string $item ): bool => 0 === strcasecmp( trim( $item ), $target ) );
			case 'contains':
				return '' !== $target && self::any( $items, static fn( string $item ): bool => false !== stripos( $item, $target ) );
			case 'not_contains':
				return '' === $target || ! self::any( $items, static fn( string $item ): bool => false !== stripos( $item, $target ) );
			case 'gt':
			case 'lt':
				if ( 1 !== count( $items ) || ! is_numeric( $items[0] ) || ! is_numeric( $target ) ) {
					return false;
				}
				return 'gt' === $rule['operator'] ? (float) $items[0] > (float) $target : (float) $items[0] < (float) $target;
		}
		return false;
	}

	/**
	 * @param string[] $items Items.
	 * @param callable $test  Predicate.
	 */
	private static function any( array $items, callable $test ): bool {
		foreach ( $items as $item ) {
			if ( $test( $item ) ) {
				return true;
			}
		}
		return false;
	}
}
