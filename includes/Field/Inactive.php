<?php
/**
 * Placeholder for fields whose type comes from an add-on that is not active.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the field (type and settings) through re-saves, renders nothing, and
 * collects nothing, so deactivating an add-on never destroys form data.
 */
class Inactive extends Layout {

	/**
	 * @param string $type_key The unknown type's key.
	 */
	public function __construct( private string $type_key = '' ) {}

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return $this->type_key;
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		/* translators: %s: field type key */
		return sprintf( __( '%s (add-on inactive)', 'fennec-forms' ), $this->type_key );
	}

	/**
	 * Settings of unknown shape: keep them, as plain text.
	 *
	 * {@inheritDoc}
	 */
	public function sanitize_config( array $raw ): array {
		return map_deep( $raw, static fn( $v ) => is_scalar( $v ) ? sanitize_text_field( (string) $v ) : '' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		return '';
	}
}
