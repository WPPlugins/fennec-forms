<?php
/**
 * Base for layout-only types (no submitted value).
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Layout types are skipped by validation, entries, email, and export.
 */
abstract class Layout extends Type {

	/**
	 * {@inheritDoc}
	 */
	public function group(): string {
		return 'layout';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_input(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function sanitize( $raw, array $field ) {
		return '';
	}
}
