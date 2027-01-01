<?php
/**
 * Single line text.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single line text.
 */
class Text extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'text';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Single line text', 'fennec-forms' );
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
			'max_length' => array(
				'type'    => 'number',
				'label'   => __( 'Maximum characters', 'fennec-forms' ),
				'default' => '',
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		$max = (int) ( $field['config']['max_length'] ?? 0 );
		return $this->input( 'text', $field, $value, $ctx, $max > 0 ? sprintf( ' maxlength="%d"', $max ) : '' );
	}
}
