<?php
/**
 * Content block.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Free content (links, emphasis, lists). The label is only shown in the builder.
 */
class Html extends Layout {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'html';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Content block', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function config_schema(): array {
		return array(
			'content' => array(
				'type'    => 'html',
				'label'   => __( 'Content (basic HTML allowed)', 'fennec-forms' ),
				'default' => '',
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		return '<div class="fennec-form__content">' . wp_kses_post( wpautop( (string) ( $field['config']['content'] ?? '' ) ) ) . '</div>';
	}
}
