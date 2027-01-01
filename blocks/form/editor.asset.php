<?php
/**
 * Editor script dependencies (hand-maintained; no build step yet).
 *
 * @package Fennec\Forms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
	'version'      => defined( 'FENNEC_FORMS_VERSION' ) ? FENNEC_FORMS_VERSION : '1.0.0',
);
