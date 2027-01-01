<?php
/**
 * Autoloader for Fennec Forms and its bundled libraries in lib/.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * The bundled libraries (Fennec\Toolkit, Fennec\AdminUI) are shared by every
 * Fennec plugin on purpose: they carry the event bus the plugins use to talk to
 * each other. So that two Fennec plugins bundling different copies can be
 * active together, each plugin registers its copy and version here, and the
 * classes are loaded once, from the newest registered copy. A class that is
 * already defined is never loaded again.
 */
$fennec_forms_libraries = array(
	'Fennec\\Toolkit\\' => dirname( __DIR__ ) . '/lib/fennec-wp-toolkit/src/',
	'Fennec\\AdminUI\\' => dirname( __DIR__ ) . '/lib/fennec-admin-ui/src/',
);
if ( ! isset( $GLOBALS['fennec_shared_libraries'] ) || ! is_array( $GLOBALS['fennec_shared_libraries'] ) ) {
	$GLOBALS['fennec_shared_libraries'] = array();
}
foreach ( $fennec_forms_libraries as $fennec_forms_prefix => $fennec_forms_dir ) {
	$fennec_forms_version = is_readable( $fennec_forms_dir . 'version.php' ) ? (string) include $fennec_forms_dir . 'version.php' : '0';
	$fennec_forms_current = $GLOBALS['fennec_shared_libraries'][ $fennec_forms_prefix ] ?? null;
	if ( ! is_array( $fennec_forms_current ) || version_compare( $fennec_forms_version, (string) $fennec_forms_current['version'], '>' ) ) {
		$GLOBALS['fennec_shared_libraries'][ $fennec_forms_prefix ] = array(
			'version' => $fennec_forms_version,
			'dir'     => $fennec_forms_dir,
		);
	}
}
$fennec_forms_own = $fennec_forms_libraries;
unset( $fennec_forms_libraries, $fennec_forms_prefix, $fennec_forms_dir, $fennec_forms_version, $fennec_forms_current );

spl_autoload_register(
	static function ( string $class_name ) use ( $fennec_forms_own ): void {
		$prefixes = array( 'Fennec\\Forms\\' => dirname( __DIR__ ) . '/includes/' );
		foreach ( (array) ( $GLOBALS['fennec_shared_libraries'] ?? array() ) as $shared_prefix => $library ) {
			if ( is_array( $library ) && isset( $library['dir'] ) ) {
				$prefixes[ (string) $shared_prefix ] = (string) $library['dir'];
			}
		}

		foreach ( $prefixes as $prefix => $base_dir ) {
			$len = strlen( $prefix );
			if ( 0 !== strncmp( $prefix, $class_name, $len ) ) {
				continue;
			}
			$relative = str_replace( '\\', '/', substr( $class_name, $len ) );
			$file     = $base_dir . $relative . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
				return;
			}
			// Try WordPress-style class-foo-bar.php for Forms.
			$wp_file = $base_dir . 'class-' . strtolower( str_replace( '_', '-', $relative ) ) . '.php';
			if ( is_readable( $wp_file ) ) {
				require_once $wp_file;
				return;
			}
			// The newest shared copy may no longer have a class this plugin uses: load its own.
			if ( isset( $fennec_forms_own[ $prefix ] ) && is_readable( $fennec_forms_own[ $prefix ] . $relative . '.php' ) ) {
				require_once $fennec_forms_own[ $prefix ] . $relative . '.php';
				return;
			}
		}
	}
);
unset( $fennec_forms_own );
