<?php
/**
 * Email address.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email address.
 */
class Email extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'email';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Email', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function group(): string {
		return 'contact';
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
	public function validate( $value, array $field ): ?string {
		return is_email( (string) $value ) ? null : __( 'Please enter a valid email address.', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function normalize( $value, array $field ) {
		return sanitize_email( (string) $value );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		return $this->input( 'email', $field, $value, $ctx, ' autocomplete="email"' );
	}
}
