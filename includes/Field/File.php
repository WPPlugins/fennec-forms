<?php
/**
 * File upload.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Upload one or more files. During validation the value is the list of pending
 * uploads; Uploads::store() moves them into protected storage after the whole
 * form validates, and the stored value becomes a list of
 * {name, file (relative path), size, type}.
 */
class File extends Type {

	public const DEFAULT_TYPES = 'pdf, jpg, jpeg, png, gif, webp, heic, doc, docx, xls, xlsx, ppt, pptx, txt, csv, zip';

	/**
	 * {@inheritDoc}
	 */
	public function key(): string {
		return 'file';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'File upload', 'fennec-forms' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function group(): string {
		return 'advanced';
	}

	/**
	 * {@inheritDoc}
	 */
	public function needs_multipart(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function config_schema(): array {
		return array(
			'types'     => array(
				'type'    => 'text',
				'label'   => __( 'Allowed file types (extensions)', 'fennec-forms' ),
				'default' => self::DEFAULT_TYPES,
			),
			'max_mb'    => array(
				'type'    => 'number',
				'label'   => __( 'Maximum size per file (MB)', 'fennec-forms' ),
				'default' => 10,
				'help'    => self::server_limit_help(),
			),
			'multiple'  => array(
				'type'    => 'bool',
				'label'   => __( 'Allow several files', 'fennec-forms' ),
				'default' => false,
			),
			'max_files' => array(
				'type'    => 'number',
				'label'   => __( 'Maximum number of files', 'fennec-forms' ),
				'default' => 5,
			),
		);
	}

	/**
	 * Allowed extensions for a field: configured list ∩ what WordPress allows.
	 *
	 * @param array<string, mixed> $field Definition.
	 * @return list<string>
	 */
	public static function extensions( array $field ): array {
		$wanted  = array_filter( array_map( static fn( string $e ): string => strtolower( trim( ltrim( $e, '. ' ) ) ), explode( ',', (string) ( $field['config']['types'] ?? self::DEFAULT_TYPES ) ) ) );
		$allowed = array();
		foreach ( array_keys(
			function_exists( 'get_allowed_mime_types' ) ? get_allowed_mime_types() : array(
				'pdf'          => '',
				'jpg|jpeg|jpe' => '',
				'png'          => '',
			)
		) as $pattern ) {
			$allowed = array_merge( $allowed, explode( '|', $pattern ) );
		}
		return array_values( array_intersect( array_unique( $wanted ), $allowed ) );
	}

	/**
	 * Largest upload the server accepts (PHP upload_max_filesize / post_max_size), 0 when unknown.
	 */
	public static function server_limit(): int {
		return function_exists( 'wp_max_upload_size' ) ? max( 0, (int) wp_max_upload_size() ) : 0;
	}

	/**
	 * Builder help under the size setting, so the limit shown there matches the live form.
	 */
	private static function server_limit_help(): string {
		$server = self::server_limit();
		if ( $server <= 0 || ! function_exists( 'size_format' ) ) {
			return '';
		}
		return sprintf(
			/* translators: %s: size like "2 MB" */
			__( 'Your server accepts files up to %s, so a larger setting is capped at that.', 'fennec-forms' ),
			size_format( $server )
		);
	}

	/**
	 * Largest file this field accepts, in bytes (never above the server limit).
	 *
	 * @param array<string, mixed> $field Definition.
	 */
	public static function max_bytes( array $field ): int {
		$configured = (float) ( $field['config']['max_mb'] ?? 10 );
		$bytes      = (int) ( ( $configured > 0 ? $configured : 10 ) * 1024 * 1024 );
		$server     = self::server_limit();
		return $server > 0 ? min( $bytes, $server ) : $bytes;
	}

	/**
	 * Pending uploads for this field (entries from the normalized $_FILES list).
	 *
	 * @param mixed                $raw   List of {name, tmp_name, size, error, type} or stored values on re-render.
	 * @param array<string, mixed> $field Definition.
	 * @return list<array<string, mixed>>
	 */
	public function sanitize( $raw, array $field ) {
		$files = array();
		foreach ( is_array( $raw ) ? $raw : array() as $upload ) {
			if ( ! is_array( $upload ) || ! isset( $upload['error'] ) || UPLOAD_ERR_NO_FILE === (int) $upload['error'] ) {
				continue;
			}
			$files[] = array(
				'name'     => sanitize_file_name( (string) ( $upload['name'] ?? '' ) ),
				'tmp_name' => (string) ( $upload['tmp_name'] ?? '' ),
				'size'     => (int) ( $upload['size'] ?? 0 ),
				'error'    => (int) $upload['error'],
			);
		}
		return $files;
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_empty( $value ): bool {
		return array() === (array) $value;
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( $value, array $field ): ?string {
		$files = (array) $value;
		$max   = empty( $field['config']['multiple'] ) ? 1 : max( 1, (int) ( $field['config']['max_files'] ?? 5 ) );
		if ( count( $files ) > $max ) {
			/* translators: %d: maximum number of files */
			return sprintf( _n( 'Please choose at most %d file.', 'Please choose at most %d files.', $max, 'fennec-forms' ), $max );
		}
		$extensions = self::extensions( $field );
		$limit      = self::max_bytes( $field );
		foreach ( $files as $file ) {
			if ( in_array( $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) || $file['size'] > $limit ) {
				/* translators: 1: file name, 2: size limit like "10 MB" */
				return sprintf( __( '%1$s is larger than %2$s.', 'fennec-forms' ), $file['name'], size_format( $limit ) );
			}
			if ( UPLOAD_ERR_OK !== $file['error'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
				/* translators: %s: file name */
				return sprintf( __( '%s could not be uploaded. Please try again.', 'fennec-forms' ), $file['name'] );
			}
			$extension = strtolower( (string) pathinfo( $file['name'], PATHINFO_EXTENSION ) );
			if ( ! in_array( $extension, $extensions, true ) ) {
				/* translators: 1: file name, 2: allowed extensions */
				return sprintf( __( '%1$s is not an allowed file type (%2$s).', 'fennec-forms' ), $file['name'], implode( ', ', $extensions ) );
			}
		}
		return null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function render( array $field, $value, array $ctx ): string {
		$multiple = ! empty( $field['config']['multiple'] );
		$accept   = implode( ',', array_map( static fn( string $e ): string => '.' . $e, self::extensions( $field ) ) );
		$hint     = sprintf(
			/* translators: 1: allowed extensions, 2: max size like "10 MB" */
			$multiple ? __( 'Allowed: %1$s. Up to %2$s each.', 'fennec-forms' ) : __( 'Allowed: %1$s. Up to %2$s.', 'fennec-forms' ),
			implode( ', ', self::extensions( $field ) ),
			size_format( self::max_bytes( $field ) )
		);
		return sprintf(
			'<input type="file" id="%s" name="%s"%s accept="%s" data-max-bytes="%d"%s><p class="fennec-form__hint">%s</p>',
			esc_attr( $ctx['id'] ),
			esc_attr( $ctx['name'] . '[]' ),
			$multiple ? ' multiple' : '',
			esc_attr( $accept ),
			self::max_bytes( $field ),
			$ctx['attrs'],
			esc_html( $hint )
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function format( $value, array $field ): string {
		// Imported entries keep links to files that stayed in the other plugin's upload folder.
		return implode( ', ', array_map( static fn( $file ): string => is_array( $file ) ? (string) ( $file['name'] ?? '' ) : ( is_string( $file ) ? $file : '' ), (array) $value ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function admin_html( $value, array $field, array $entry ): string {
		$links = array();
		foreach ( (array) $value as $index => $file ) {
			if ( is_string( $file ) && '' !== esc_url( $file ) ) {
				$links[] = sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a> <span class="description">(%s)</span>', esc_url( $file ), esc_html( wp_basename( (string) wp_parse_url( $file, PHP_URL_PATH ) ) ), esc_html__( 'imported link', 'fennec-forms' ) );
				continue;
			}
			if ( ! is_array( $file ) || empty( $file['file'] ) ) {
				continue;
			}
			$url     = wp_nonce_url( admin_url( 'admin-post.php?action=fennec_forms_download&entry=' . (int) $entry['id'] . '&field=' . rawurlencode( (string) $field['key'] ) . '&i=' . (int) $index ), 'fennec_forms_download_' . (int) $entry['id'] );
			$links[] = sprintf( '<a href="%s">%s</a> <span class="description">(%s)</span>', esc_url( $url ), esc_html( (string) $file['name'] ), esc_html( size_format( (int) ( $file['size'] ?? 0 ) ) ) );
		}
		unset( $entry );
		return implode( '<br>', $links );
	}
}
