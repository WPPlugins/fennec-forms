<?php
/**
 * Page break (multi-step forms).
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Starts a new step. The label is the next step's title (shown in the progress bar).
 * The renderer splits the form at these; the field itself outputs nothing.
 */
class Page_Break extends Layout {

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'page_break';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Page break (new step)', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		return '';
	}
}
