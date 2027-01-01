<?php
/**
 * Registers the Fennec admin UI kit script and styles.
 *
 * @package Fennec\AdminUI
 */

declare(strict_types=1);

namespace Fennec\AdminUI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Each plugin that bundles the kit calls register() with the URL and path of its
 * copy (lib/fennec-admin-ui/). When several Fennec plugins are active, the newest
 * copy (by src/fennec-admin-ui.json "version") wins, so a screen never loads two
 * versions of the kit. PHP loads this class from whichever copy autoloads first,
 * which is why versions are read from each copy's files rather than a constant.
 */
final class Assets {

	public const HANDLE = 'fennec-admin-ui';

	/**
	 * Version of the copy that is currently registered.
	 *
	 * @var string
	 */
	private static string $registered = '';

	/**
	 * Register (or upgrade to) this copy of the kit. Safe to call more than once.
	 *
	 * @param string $base_url  URL of the package directory, with trailing slash.
	 * @param string $base_path Filesystem path of the package directory, with trailing slash.
	 */
	public static function register( string $base_url, string $base_path ): void {
		$version = self::version( $base_path );
		if ( '' !== self::$registered && version_compare( self::$registered, $version, '>=' ) ) {
			return;
		}
		$asset = self::asset( $base_path . 'build/index.asset.json' );
		if ( null === $asset ) {
			return;
		}
		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			wp_deregister_script( self::HANDLE );
			wp_deregister_style( self::HANDLE );
		}
		wp_register_script( self::HANDLE, $base_url . 'build/index.js', $asset['dependencies'], $asset['version'], true );
		wp_register_style( self::HANDLE, $base_url . 'build/index.css', array( 'wp-components' ), $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		self::$registered = $version;
	}

	/**
	 * Package version of one bundled copy.
	 *
	 * @param string $base_path Package directory, with trailing slash.
	 */
	public static function version( string $base_path ): string {
		$file = $base_path . 'src/fennec-admin-ui.json';
		$meta = is_readable( $file ) ? wp_json_file_decode( $file, array( 'associative' => true ) ) : null;
		return is_array( $meta ) ? (string) ( $meta['version'] ?? '0' ) : '0';
	}

	/**
	 * Read a build manifest (index.asset.json written by the JS build).
	 *
	 * @param string $file Path.
	 * @return array{dependencies: list<string>, version: string}|null
	 */
	public static function asset( string $file ): ?array {
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$data = wp_json_file_decode( $file, array( 'associative' => true ) );
		if ( ! is_array( $data ) ) {
			return null;
		}
		return array(
			'dependencies' => array_values( array_map( 'strval', (array) ( $data['dependencies'] ?? array() ) ) ),
			'version'      => (string) ( $data['version'] ?? '' ),
		);
	}
}
