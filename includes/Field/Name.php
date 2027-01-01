<?php
/**
 * Name (first + last, or full).
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Person's name.
 */
class Name extends Composite {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'name';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Name', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function config_schema(): array {
		return array(
			'format' => array(
				'type'    => 'select',
				'label'   => __( 'Format', 'fennec-forms' ),
				'default' => 'first_last',
				'choices' => array(
					'first_last' => __( 'First and last', 'fennec-forms' ),
					'full'       => __( 'Single full-name box', 'fennec-forms' ),
				),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function parts( array $field ): array {
		if ( 'full' === ( $field['config']['format'] ?? 'first_last' ) ) {
			return array(
				'full' => array(
					'label'        => __( 'Full name', 'fennec-forms' ),
					'autocomplete' => 'name',
					'required'     => true,
					'width'        => 'full',
				),
			);
		}
		return array(
			'first' => array(
				'label'        => __( 'First', 'fennec-forms' ),
				'autocomplete' => 'given-name',
				'required'     => true,
				'width'        => 'half',
			),
			'last'  => array(
				'label'        => __( 'Last', 'fennec-forms' ),
				'autocomplete' => 'family-name',
				'required'     => true,
				'width'        => 'half',
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function format( $value, array $field ): string {
		return trim( implode( ' ', array_filter( array_map( 'strval', (array) $value ), 'strlen' ) ) );
	}
}
