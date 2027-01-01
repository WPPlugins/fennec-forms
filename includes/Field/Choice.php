<?php
/**
 * Base for fields with an options list.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Options come from the definition's `options` list; values outside it are rejected.
 */
abstract class Choice extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function group(): string {
		return 'choice';
	}

	/**
	 * {@inheritDoc}
	 */
	public function has_options(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function config_schema(): array {
		return array(
			'default' => array(
				'type'    => 'text',
				'label'   => __( 'Selected by default (option label; comma-separate for checkboxes)', 'fennec-forms' ),
				'default' => '',
			),
		);
	}

	/**
	 * Default selection when the form is first shown (never after a submit).
	 *
	 * @param array<string, mixed> $field Definition.
	 * @param mixed                $value Submitted value, or null on first render.
	 * @return list<string>
	 */
	protected function initial( array $field, $value ): array {
		if ( null !== $value ) {
			return array_map( 'strval', (array) $value );
		}
		$defaults = array_map( 'trim', explode( ',', (string) ( $field['config']['default'] ?? '' ) ) );
		return array_values( array_intersect( (array) ( $field['options'] ?? array() ), $defaults ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field ): ?string {
		foreach ( (array) $value as $item ) {
			if ( ! in_array( $item, (array) ( $field['options'] ?? array() ), true ) ) {
				return __( 'Please choose from the listed options.', 'fennec-forms' );
			}
		}
		return null;
	}
}
