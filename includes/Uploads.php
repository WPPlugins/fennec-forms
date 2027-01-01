<?php
/**
 * Protected storage for uploaded files.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Forms\Field\File;
use Fennec\Toolkit\Events;

/**
 * Files live in a plugin-specific folder inside the uploads directory
 * (wp_upload_dir()['basedir']/fennec-forms-private-{random}), protected by an
 * index.php, an Apache .htaccess deny and an IIS web.config deny. Random folders
 * keep every path unguessable.
 *
 * Some servers (Nginx, for one) ignore .htaccess, so uploads are accepted only
 * while a recent check shows that the web server refuses to serve the folder.
 * The check requests test files from this site. It runs when an administrator
 * saves a form with a File field or presses "Check now", and once a day while a
 * published form has a File field. A visitor's request only reads the result.
 * Administrators download files through a handler that checks a nonce and the
 * capability.
 */
final class Uploads {

	/**
	 * Prefix of the relative path stored with each entry ({DIR}/{form}/{hex}/{name}).
	 */
	public const DIR = 'fennec-forms';

	/**
	 * Name of the storage folder inside uploads, before its random suffix.
	 */
	public const PRIVATE_DIR_PREFIX = 'fennec-forms-private-';

	/**
	 * Option holding the random suffix of the storage folder.
	 */
	public const SUFFIX_OPTION = 'fennec_forms_private_dir_suffix';

	/**
	 * Option tracking the move of files from pre-1.1.4 locations.
	 */
	public const MIGRATION_OPTION = 'fennec_forms_storage_migration';

	/**
	 * Option holding the last storage check: {key, url, status, checked_at}.
	 */
	public const CHECK_OPTION = 'fennec_forms_storage_check';

	/**
	 * Cron hook of the storage check (daily, and once after an update).
	 */
	public const CHECK_HOOK = 'fennec_forms_check_storage';

	/**
	 * Cron hook of the move of files from pre-1.1.4 locations.
	 */
	public const MIGRATE_HOOK = 'fennec_forms_migrate_storage';

	/**
	 * Admin-post action of the "Check now" button.
	 */
	public const CHECK_ACTION = 'fennec_forms_check_storage_now';

	/**
	 * How long a "blocked" result allows uploads.
	 */
	public const CHECK_MAX_AGE = 7 * DAY_IN_SECONDS;

	/**
	 * File types the check requests: servers often treat them differently.
	 */
	private const PROBE_TYPES = array( 'txt', 'pdf', 'jpg', 'zip' );

	/**
	 * Entries examined per migration run.
	 */
	private const MIGRATION_BATCH = 100;

	/**
	 * Files that protect a storage folder (never treated as stored files).
	 */
	private const GUARD_FILES = array( '.htaccess', 'index.php', 'web.config' );

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		add_action( 'admin_post_fennec_forms_download', array( self::class, 'download' ) );
		add_action( 'fennec_forms_before_entry_delete', array( self::class, 'delete_entry_files' ) );
		add_action( Events::hook_name( 'fennec-forms/form-deleted' ), array( self::class, 'delete_form_files' ) );
		add_action( self::CHECK_HOOK, array( self::class, 'scheduled_check' ) );
		add_action( self::MIGRATE_HOOK, array( self::class, 'maybe_migrate' ) );
		add_action( 'admin_post_' . self::CHECK_ACTION, array( self::class, 'check_now' ) );
		add_action( 'admin_notices', array( self::class, 'storage_notice' ) );
	}

	/**
	 * Whether any form with this status ('' = any) has a File field.
	 *
	 * @param string $status Form status.
	 */
	public static function in_use( string $status = 'publish' ): bool {
		foreach ( Forms_Repository::all( $status ) as $form ) {
			if ( self::has_file_field( (array) $form['fields'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<mixed> $fields Field definitions.
	 */
	public static function has_file_field( array $fields ): bool {
		return in_array( 'file', array_column( $fields, 'type' ), true );
	}

	/**
	 * Keep the daily check scheduled while a published form accepts files, and
	 * not otherwise. Called when forms are saved or deleted, on activation and
	 * after an update.
	 */
	public static function sync_schedule(): void {
		$scheduled = (bool) wp_next_scheduled( self::CHECK_HOOK, array( 'daily' ) );
		$needed    = self::in_use();
		if ( $needed && ! $scheduled ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CHECK_HOOK, array( 'daily' ) );
		} elseif ( ! $needed && $scheduled ) {
			wp_unschedule_hook( self::CHECK_HOOK );
		}
	}

	/**
	 * Run the check in the background as soon as possible.
	 */
	public static function check_soon(): void {
		if ( ! wp_next_scheduled( self::CHECK_HOOK ) ) {
			wp_schedule_single_event( time(), self::CHECK_HOOK );
		}
	}

	/**
	 * After an update or activation: keep an earlier "blocked" result valid while
	 * a new check is on its way, and continue moving old files.
	 */
	public static function after_upgrade(): void {
		delete_transient( self::probe_key( self::base_dir() ) ); // Used before 1.1.15.
		$check = get_option( self::CHECK_OPTION, array() );
		if ( is_array( $check ) && isset( $check['status'] ) && ! isset( $check['checked_at'] ) ) {
			$check['checked_at'] = time();
			$check['url']        = self::public_url_for( self::base_dir() );
			update_option( self::CHECK_OPTION, $check, false );
		}
		self::sync_schedule();
		if ( self::in_use( '' ) ) {
			self::check_soon();
		}
		$state = get_option( self::MIGRATION_OPTION, array() );
		if ( empty( is_array( $state ) ? ( $state['done'] ?? false ) : false ) && array() !== self::legacy_roots() && ! wp_next_scheduled( self::MIGRATE_HOOK ) ) {
			wp_schedule_single_event( time(), self::MIGRATE_HOOK );
		}
	}

	/**
	 * Cron callback.
	 */
	public static function scheduled_check(): void {
		if ( ! self::in_use( '' ) ) {
			return;
		}
		$before = self::status();
		$after  = self::run_check();
		if ( 'unknown' === $after && ! wp_next_scheduled( self::CHECK_HOOK ) ) {
			// One failed request must not stop uploads for a day.
			wp_schedule_single_event( time() + ( 'blocked' === $before ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS ), self::CHECK_HOOK );
		}
	}

	/**
	 * Handle the "Check now" button.
	 */
	public static function check_now(): void {
		check_admin_referer( self::CHECK_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
		self::run_check();
		$back = wp_get_referer();
		wp_safe_redirect( add_query_arg( 'message', 'storage_checked', $back ? $back : admin_url( 'admin.php?page=fennec-forms' ) ) );
		exit;
	}

	/**
	 * Check now unless a check from today already shows the folder is blocked
	 * (after an administrator saved a form with a File field).
	 */
	public static function check_if_due(): void {
		$check = get_option( self::CHECK_OPTION, array() );
		if ( 'blocked' !== self::status() || time() - (int) ( $check['checked_at'] ?? 0 ) > DAY_IN_SECONDS ) {
			self::run_check();
		}
	}

	/**
	 * Create the folder, check it, keep the result.
	 *
	 * @return string The new status.
	 */
	private static function run_check(): string {
		$dir    = self::base_dir();
		$status = self::unavailable( $dir );
		if ( '' === $status ) {
			$status = self::protect( $dir ) ? self::probe( $dir ) : 'folder';
		}
		$check = get_option( self::CHECK_OPTION, array() );
		$kept  = is_array( $check ) && ( $check['key'] ?? '' ) === self::probe_key( $dir ) ? (string) ( $check['status'] ?? '' ) : '';
		$next  = self::next_check( $kept, $status, self::probe_key( $dir ), self::public_url_for( $dir ), time() );
		update_option( self::CHECK_OPTION, $next, false );
		return $next['status'];
	}

	/**
	 * Why the folder cannot be used at all, or ''.
	 *
	 * @param string $dir Storage directory.
	 * @return string stream (uploads live in remote storage, which this plugin cannot protect), filesystem, or ''.
	 */
	private static function unavailable( string $dir ): string {
		if ( wp_is_stream( $dir ) ) {
			return 'stream';
		}
		return null === self::filesystem() ? 'filesystem' : '';
	}

	/**
	 * The result to keep after a check. An inconclusive check never clears
	 * "exposed", and never leaves an older "blocked" in place: it refuses uploads.
	 *
	 * @param string $previous Last kept status, or ''.
	 * @param string $status   New status: blocked, exposed, unknown, or why the folder cannot be used.
	 * @param string $key      Identifies the storage folder.
	 * @param string $url      Public address of the folder that was checked.
	 * @param int    $now      Unix time of the check.
	 * @return array{key: string, url: string, status: string, checked_at: int}
	 */
	public static function next_check( string $previous, string $status, string $key, string $url, int $now ): array {
		return array(
			'key'        => $key,
			'url'        => $url,
			'status'     => 'unknown' === $status && 'exposed' === $previous ? $previous : $status,
			'checked_at' => $now,
		);
	}

	/**
	 * Pure: what a stored check result means now.
	 *
	 * @param mixed  $check Stored result.
	 * @param string $key   Identifies the storage folder in use.
	 * @param string $url   Its public address.
	 * @param int    $now   Unix time.
	 * @return string '' (never checked, or for another folder or address), old (blocked, but too long ago), or the stored status.
	 */
	public static function check_status( $check, string $key, string $url, int $now ): string {
		if ( ! is_array( $check ) || ( $check['key'] ?? '' ) !== $key || ( $check['url'] ?? '' ) !== $url ) {
			return '';
		}
		$status = (string) ( $check['status'] ?? '' );
		$age    = $now - (int) ( $check['checked_at'] ?? 0 );
		return 'blocked' === $status && ( $age > self::CHECK_MAX_AGE || $age < -DAY_IN_SECONDS ) ? 'old' : $status;
	}

	/**
	 * Status of the storage folder: only 'blocked' accepts uploads.
	 */
	public static function status(): string {
		$dir = self::base_dir();
		return self::check_status( get_option( self::CHECK_OPTION, array() ), self::probe_key( $dir ), self::public_url_for( $dir ), time() );
	}

	/**
	 * Per-field lists of uploads from $_FILES['fennec_f'] (PHP's nested layout).
	 *
	 * @param array<string, mixed> $files $_FILES['fennec_f'] or empty.
	 * @return array<string, list<array<string, mixed>>>
	 */
	public static function from_request( array $files ): array {
		$out = array();
		foreach ( (array) ( $files['name'] ?? array() ) as $key => $names ) {
			$field = sanitize_key( (string) $key );
			foreach ( (array) $names as $index => $name ) {
				$tmp_name        = $files['tmp_name'][ $key ][ $index ] ?? '';
				$out[ $field ][] = array(
					'name'     => sanitize_file_name( (string) $name ),
					'tmp_name' => is_string( $tmp_name ) && is_uploaded_file( $tmp_name ) ? $tmp_name : '',
					'size'     => absint( $files['size'][ $key ][ $index ] ?? 0 ),
					'error'    => (int) ( $files['error'][ $key ][ $index ] ?? UPLOAD_ERR_NO_FILE ),
					'type'     => sanitize_mime_type( (string) ( $files['type'][ $key ][ $index ] ?? '' ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Move validated uploads into storage; returns values with stored file lists,
	 * or a field-keyed error. Nothing is kept if any file fails.
	 *
	 * @param array<string, mixed> $form   Form.
	 * @param array<string, mixed> $values Validated values.
	 * @return array{values: array<string, mixed>, errors: array<string, string>}
	 */
	public static function store( array $form, array $values ): array {
		$stored = array();
		foreach ( $form['fields'] as $field ) {
			if ( 'file' !== $field['type'] || empty( $values[ $field['key'] ] ) ) {
				continue;
			}
			$saved = array();
			foreach ( (array) $values[ $field['key'] ] as $upload ) {
				$result = self::move( (int) $form['id'], $field, $upload );
				if ( is_string( $result ) ) {
					self::delete_files( array_merge( $stored, $saved ) );
					return array(
						'values' => $values,
						'errors' => array( $field['key'] => $result ),
					);
				}
				$saved[] = $result;
			}
			$values[ $field['key'] ] = $saved;
			$stored                  = array_merge( $stored, $saved );
		}
		return array(
			'values' => $values,
			'errors' => array(),
		);
	}

	/**
	 * The $_FILES-shaped array wp_handle_upload() expects, built from a pending
	 * upload. Validated uploads carry no `type`: the browser-supplied MIME type
	 * is dropped in File::sanitize() and WordPress detects the real one itself.
	 *
	 * @param array<string, mixed> $upload Pending upload {name, tmp_name, size, error[, type]}.
	 * @return array{name: string, type: string, tmp_name: string, error: int, size: int}
	 */
	public static function file_array( array $upload ): array {
		return array(
			'name'     => (string) ( $upload['name'] ?? '' ),
			'type'     => (string) ( $upload['type'] ?? '' ),
			'tmp_name' => (string) ( $upload['tmp_name'] ?? '' ),
			'error'    => (int) ( $upload['error'] ?? UPLOAD_ERR_NO_FILE ),
			'size'     => (int) ( $upload['size'] ?? 0 ),
		);
	}

	/**
	 * @param int                  $form_id Form ID.
	 * @param array<string, mixed> $field   Field.
	 * @param array<string, mixed> $upload  Pending upload.
	 * @return array<string, mixed>|string Stored file, or an error message.
	 */
	private static function move( int $form_id, array $field, array $upload ) {
		if ( ! self::ensure_storage() ) {
			return __( 'Secure file storage is unavailable. Please contact the site administrator.', 'fennec-forms' );
		}

		$hex      = bin2hex( random_bytes( 16 ) );
		$folder   = self::DIR . '/' . $form_id . '/' . $hex;
		$form_dir = self::base_dir() . '/' . $form_id;
		$dest_dir = $form_dir . '/' . $hex;
		if ( ! self::protect( $form_dir ) || ! self::protect( $dest_dir ) ) {
			return __( 'Secure file storage is unavailable. Please contact the site administrator.', 'fennec-forms' );
		}

		$mimes = array();
		foreach ( get_allowed_mime_types() as $pattern => $mime ) {
			if ( array_intersect( explode( '|', $pattern ), File::extensions( $field ) ) ) {
				$mimes[ $pattern ] = $mime;
			}
		}

		$file = self::file_array( $upload );

		// Route WordPress' uploader into our private folder inside uploads (not the
		// media library: no attachment post and no public URL). wp_handle_upload
		// runs is_uploaded_file, the type checks and unique naming.
		$upload_dir_filter = static function ( $dirs ) use ( $dest_dir ) {
			$dirs['path']    = $dest_dir;
			$dirs['url']     = '';
			$dirs['subdir']  = '';
			$dirs['basedir'] = $dest_dir;
			$dirs['baseurl'] = '';
			$dirs['error']   = false;
			return $dirs;
		};
		add_filter( 'upload_dir', $upload_dir_filter );

		// Not loaded on the front end, where visitors submit forms.
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$result = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'test_type' => true,
				'mimes'     => $mimes,
			)
		);

		remove_filter( 'upload_dir', $upload_dir_filter );

		if ( isset( $result['error'] ) ) {
			return sprintf(
				/* translators: 1: file name, 2: error detail */
				__( '%1$s could not be saved: %2$s', 'fennec-forms' ),
				$upload['name'],
				$result['error']
			);
		}

		$dest     = (string) ( $result['file'] ?? '' );
		$filename = basename( $dest );
		if ( '' === $dest || '' === $filename || ! is_readable( $dest ) ) {
			/* translators: %s: file name */
			return sprintf( __( '%s could not be saved.', 'fennec-forms' ), $upload['name'] );
		}

		$fs   = self::filesystem();
		$mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
		if ( $fs ) {
			$fs->chmod( $dest, $mode );
		}

		return array(
			'name' => $filename,
			'file' => $folder . '/' . $filename,
			'size' => (int) filesize( $dest ),
			'type' => (string) ( $result['type'] ?? '' ),
		);
	}

	/**
	 * Stream a stored file to an admin.
	 */
	public static function download(): void {
		// Nonce first (its action carries the entry ID), then capability, then input.
		check_admin_referer( 'fennec_forms_download_' . ( isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0 ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), 403 );
		}
		$entry_id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
		$key      = isset( $_GET['field'] ) ? sanitize_key( wp_unslash( $_GET['field'] ) ) : '';
		$index    = isset( $_GET['i'] ) ? absint( $_GET['i'] ) : 0;

		$entry = Entries_Repository::find( $entry_id );
		$form  = $entry ? Forms_Repository::find( (int) $entry['form_id'] ) : null;
		// Only a file field of the entry's form, and only an index it holds.
		$file_keys = $form ? array_column( array_filter( $form['fields'], static fn( array $field ): bool => 'file' === $field['type'] ), 'key' ) : array();
		$files     = in_array( $key, $file_keys, true ) && is_array( $entry['values'][ $key ] ?? null ) ? array_values( $entry['values'][ $key ] ) : array();
		$file      = $index < count( $files ) ? $files[ $index ] : null;
		$path      = is_array( $file ) ? self::path( (string) ( $file['file'] ?? '' ) ) : '';
		if ( '' === $path || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'File not found.', 'fennec-forms' ), 404 );
		}

		self::clear_output();
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( (string) $file['name'] ) . '"' );
		if ( ! ini_get( 'zlib.output_compression' ) ) {
			header( 'Content-Length: ' . (string) filesize( $path ) );
		}
		header( 'X-Content-Type-Options: nosniff' );
		$stream = new \SplFileObject( $path, 'rb' );
		$stream->fpassthru();
		exit;
	}

	/**
	 * Drop anything already buffered, so a download holds only the file.
	 */
	public static function clear_output(): void {
		while ( ob_get_level() > 0 ) {
			if ( ! ob_end_clean() ) {
				return; // A buffer that cannot be removed, such as zlib's.
			}
		}
	}

	/**
	 * Delete the files of an entry that is about to be deleted.
	 *
	 * @param array<string, mixed> $entry Entry.
	 */
	public static function delete_entry_files( array $entry ): void {
		self::delete_files( self::entry_files( $entry ) );
	}

	/**
	 * Files stored for an entry, whichever field holds them: the field, or the
	 * whole form, may have been removed since. Only paths in the folder of the
	 * entry's own form count.
	 *
	 * @param array<string, mixed> $entry Entry.
	 * @return list<array<string, mixed>>
	 */
	public static function entry_files( array $entry ): array {
		$files = array();
		foreach ( (array) ( $entry['values'] ?? array() ) as $value ) {
			foreach ( is_array( $value ) ? $value : array() as $item ) {
				if ( is_array( $item ) && is_string( $item['file'] ?? null ) && 0 === strpos( self::tail( $item['file'] ), (int) $entry['form_id'] . '/' ) ) {
					$files[] = $item;
				}
			}
		}
		return $files;
	}

	/**
	 * How many of an entry's files are still on this server.
	 *
	 * @param array<string, mixed> $entry Entry.
	 */
	public static function files_left( array $entry ): int {
		$left = 0;
		clearstatcache();
		foreach ( self::entry_files( $entry ) as $file ) {
			foreach ( self::roots() as $root ) {
				$left += '' !== self::existing_in( $root, self::tail( (string) $file['file'] ) ) ? 1 : 0;
			}
		}
		return $left;
	}

	/**
	 * @param array<string, mixed> $envelope form-deleted event.
	 */
	public static function delete_form_files( array $envelope ): void {
		$form_id = (int) $envelope['data']['form_id'];
		foreach ( self::roots() as $root ) {
			self::delete_tree( $root . '/' . $form_id );
		}
	}

	/**
	 * Absolute path of a stored file, confined to known storage directories.
	 * Files not yet moved from a pre-1.1.4 location are found there.
	 *
	 * @param string $relative Stored relative path (fennec-forms/{form}/{hex}/{name}).
	 */
	public static function path( string $relative ): string {
		$tail = self::tail( $relative );
		if ( '' === $tail ) {
			return '';
		}
		foreach ( self::roots() as $root ) {
			$found = self::existing_in( $root, $tail );
			if ( '' !== $found ) {
				return $found;
			}
		}
		// Paths that do not exist yet resolve into the active storage folder.
		return self::base_dir() . '/' . $tail;
	}

	/**
	 * Storage folder for new uploads: a plugin-specific folder inside the uploads
	 * directory (not configurable).
	 */
	public static function base_dir(): string {
		return self::default_dir();
	}

	/**
	 * Move files referenced by entries from pre-1.1.4 locations into the current
	 * storage folder, a batch per background run until done. Each file is copied,
	 * verified (size and SHA-256) and only then deleted at the old location. An
	 * old folder is removed only once nothing but its protection files is left.
	 */
	public static function maybe_migrate(): void {
		$state = get_option( self::MIGRATION_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		if ( ! empty( $state['done'] ) ) {
			return;
		}
		if ( (int) ( $state['retry_after'] ?? 0 ) > time() ) {
			self::migrate_at( (int) $state['retry_after'] );
			return;
		}
		if ( ! self::legacy_roots() ) {
			update_option( self::MIGRATION_OPTION, array( 'done' => true ), false );
			return;
		}
		if ( get_transient( 'fennec_forms_storage_migrating' ) ) {
			return;
		}
		set_transient( 'fennec_forms_storage_migrating', 1, 5 * MINUTE_IN_SECONDS );
		$state = self::migrate_batch( $state );
		update_option( self::MIGRATION_OPTION, $state, false );
		delete_transient( 'fennec_forms_storage_migrating' );
		if ( empty( $state['done'] ) ) {
			self::migrate_at( max( time() + 10, (int) ( $state['retry_after'] ?? 0 ) ) );
		}
	}

	/**
	 * @param int $time When to continue moving files (Unix time).
	 */
	private static function migrate_at( int $time ): void {
		if ( ! wp_next_scheduled( self::MIGRATE_HOOK ) ) {
			wp_schedule_single_event( $time, self::MIGRATE_HOOK );
		}
	}

	/**
	 * One migration step.
	 *
	 * @param array<string, mixed> $state {cursor, failed}.
	 * @return array<string, mixed> Next state.
	 */
	public static function migrate_batch( array $state ): array {
		global $wpdb;
		$cursor = (int) ( $state['cursor'] ?? 0 );
		$failed = (int) ( $state['failed'] ?? 0 );
		if ( ! self::protect( self::base_dir() ) ) {
			return array(
				'cursor'      => 0,
				'failed'      => 0,
				'retry_after' => time() + HOUR_IN_SECONDS,
			);
		}

		$cache_key = Schema::cache_key( 'migration', array( $cursor, self::MIGRATION_BATCH ) );
		$rows      = wp_cache_get( $cache_key, Schema::CACHE_GROUP, false, $found );
		if ( ! $found ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own custom table (no WordPress API exists); prepared with %i/%d and cached in the object cache.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, fields FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', Schema::entries_table(), $cursor, self::MIGRATION_BATCH ), ARRAY_A );
			if ( '' === $wpdb->last_error ) {
				wp_cache_set( $cache_key, $rows, Schema::CACHE_GROUP, Schema::CACHE_TTL );
			}
		}
		$rows = is_array( $rows ) ? $rows : array();
		foreach ( $rows as $row ) {
			$cursor = (int) $row['id'];
			$values = json_decode( (string) $row['fields'], true );
			foreach ( is_array( $values ) ? $values : array() as $value ) {
				foreach ( is_array( $value ) ? $value : array() as $item ) {
					if ( is_array( $item ) && isset( $item['file'] ) && is_string( $item['file'] ) && ! self::migrate_file( $item['file'] ) ) {
						++$failed;
					}
				}
			}
		}

		if ( count( $rows ) === self::MIGRATION_BATCH ) {
			return array(
				'cursor' => $cursor,
				'failed' => $failed,
			);
		}
		if ( $failed > 0 ) {
			// Files that could not be moved stay where they were (and stay
			// downloadable); try again tomorrow.
			return array(
				'cursor'      => 0,
				'failed'      => 0,
				'retry_after' => time() + DAY_IN_SECONDS,
			);
		}
		foreach ( self::legacy_roots() as $root ) {
			self::remove_if_empty( $root );
		}
		return array(
			'done'     => true,
			'leftover' => self::count_files( self::legacy_roots() ),
		);
	}

	/**
	 * Files in these folders that are not protection files.
	 *
	 * @param string[] $dirs Folders.
	 */
	private static function count_files( array $dirs ): int {
		$count = 0;
		foreach ( $dirs as $dir ) {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD ) as $file ) {
				if ( $file->isFile() && ! in_array( $file->getFilename(), self::GUARD_FILES, true ) ) {
					++$count;
				}
			}
		}
		return $count;
	}

	/**
	 * Move one stored file into the current storage folder.
	 *
	 * @param string $relative Stored relative path.
	 * @return bool False when the file exists at an old location and could not be moved.
	 */
	private static function migrate_file( string $relative ): bool {
		$tail = self::tail( $relative );
		if ( '' === $tail ) {
			return true;
		}
		$base   = self::base_dir();
		$target = $base . '/' . $tail;
		foreach ( self::legacy_roots() as $root ) {
			$source = self::existing_in( $root, $tail );
			if ( '' === $source ) {
				continue;
			}
			$hash = hash_file( 'sha256', $source );
			if ( ! file_exists( $target ) ) {
				$dir  = dirname( $target );
				$mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
				$fs   = self::filesystem();
				if ( ! $fs || ! self::protect( dirname( $dir ) ) || ! self::protect( $dir ) || ! $fs->copy( $source, $target, false, $mode ) ) {
					return false;
				}
			}
			clearstatcache( true, $target );
			if ( false === $hash || filesize( $target ) !== filesize( $source ) || hash_file( 'sha256', $target ) !== $hash ) {
				return false;
			}
			wp_delete_file( $source );
			self::remove_if_empty( $root . '/' . dirname( $tail ) );
		}
		return true;
	}

	/**
	 * On Fennec Forms screens, explain why uploads are refused, while a published
	 * form has a File field.
	 */
	public static function storage_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'fennec-forms' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::leftover_notice();
		$status = self::status();
		if ( 'blocked' === $status || ! self::in_use() ) {
			return;
		}
		printf(
			'<div class="notice notice-%1$s"><p>%2$s</p>',
			esc_attr( 'exposed' === $status ? 'error' : 'warning' ),
			esc_html( self::status_message( $status ) )
		);
		if ( 'exposed' === $status ) {
			$url_path = (string) wp_parse_url( self::public_url_for( self::base_dir() ), PHP_URL_PATH );
			printf( '<p><code>%s</code></p>', esc_html( 'location ^~ ' . $url_path . '/ { deny all; }' ) );
		}
		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( self::CHECK_ACTION ) );
		wp_nonce_field( self::CHECK_ACTION );
		printf( '<p><button type="submit" class="button">%s</button></p></form></div>', esc_html__( 'Check now', 'fennec-forms' ) );
	}

	/**
	 * Why uploads are refused, for administrators ('' while they are accepted).
	 *
	 * @param string $status Status from status().
	 */
	public static function status_message( string $status ): string {
		switch ( $status ) {
			case 'blocked':
				return '';
			case 'exposed':
				return __( 'Fennec Forms is refusing file uploads: your web server serves the private upload folder directly (it ignores .htaccess and web.config). Block the folder in the server configuration, for example on Nginx with the rule below, then check again.', 'fennec-forms' );
			case 'stream':
				return __( 'Fennec Forms is refusing file uploads: this site keeps its uploads in remote storage, and Fennec Forms cannot keep files private there.', 'fennec-forms' );
			case 'filesystem':
				return __( 'Fennec Forms is refusing file uploads: WordPress cannot write to the uploads folder directly on this server. Ask your host to let PHP write to it.', 'fennec-forms' );
			case 'folder':
				return __( 'Fennec Forms is refusing file uploads: it could not create its private folder, or the files that protect it, inside the uploads folder. Check that the uploads folder is writable.', 'fennec-forms' );
			case 'old':
				return __( 'Fennec Forms is refusing file uploads: the last check of the private upload folder is more than a week old. The check runs daily through WP-Cron, which does not seem to be running on this site.', 'fennec-forms' );
			case 'unknown':
				return __( 'Fennec Forms is refusing file uploads: it could not confirm that your private upload folder is blocked from the web, because a test request from this site to itself got no clear answer. Maintenance mode, a login wall, an invalid security certificate or a host that blocks such requests can cause this (Tools > Site Health reports loopback problems).', 'fennec-forms' );
		}
		return __( 'Fennec Forms is refusing file uploads until it has checked that your private upload folder is blocked from the web.', 'fennec-forms' );
	}

	/**
	 * Name the old upload folder when files that belong to no entry are left in it.
	 */
	private static function leftover_notice(): void {
		$state    = get_option( self::MIGRATION_OPTION, array() );
		$leftover = is_array( $state ) ? (int) ( $state['leftover'] ?? 0 ) : 0;
		if ( $leftover < 1 || array() === self::legacy_roots() ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: number of files, 2: folder */
					_n( '%1$s file in the upload folder used by earlier versions belongs to no entry and was left in place: %2$s. Delete it if you no longer need it.', '%1$s files in the upload folder used by earlier versions belong to no entry and were left in place: %2$s. Delete them if you no longer need them.', $leftover, 'fennec-forms' ),
					number_format_i18n( $leftover ),
					implode( ', ', self::legacy_roots() )
				)
			)
		);
	}

	/**
	 * @param list<array<string, mixed>> $files Stored files.
	 */
	private static function delete_files( array $files ): void {
		foreach ( $files as $file ) {
			$tail = self::tail( (string) ( $file['file'] ?? '' ) );
			if ( '' === $tail ) {
				continue;
			}
			foreach ( self::roots() as $root ) {
				$path = self::existing_in( $root, $tail );
				if ( '' !== $path ) {
					wp_delete_file( $path );
					self::delete_tree( $root . '/' . dirname( $tail ) );
				}
			}
		}
	}

	/**
	 * Create and verify private storage before accepting uploads.
	 */
	private static function ensure_storage(): bool {
		$dir = self::base_dir();
		return 'blocked' === self::status() && '' === self::unavailable( $dir ) && self::protect( $dir );
	}

	/**
	 * Default storage: a folder with a random, per-site name inside uploads.
	 */
	private static function default_dir(): string {
		$basedir = (string) wp_upload_dir( null, false )['basedir'];
		return trailingslashit( wp_normalize_path( $basedir ) ) . self::PRIVATE_DIR_PREFIX . self::suffix();
	}

	/**
	 * Random suffix of the storage folder, created once per site.
	 */
	private static function suffix(): string {
		$suffix = (string) get_option( self::SUFFIX_OPTION, '' );
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $suffix ) ) {
			add_option( self::SUFFIX_OPTION, bin2hex( random_bytes( 16 ) ), '', false );
			$suffix = (string) get_option( self::SUFFIX_OPTION, '' );
		}
		return $suffix;
	}

	/**
	 * Current storage first, then pre-1.1.4 locations (read only).
	 *
	 * @return list<string>
	 */
	private static function roots(): array {
		return array_merge( array( self::base_dir() ), self::legacy_roots() );
	}

	/**
	 * Folders earlier versions stored files in, that still exist. They are only
	 * read, to move their files into the current folder, and removed once empty.
	 * The only one is uploads/fennec-forms (every public release up to 1.1.1);
	 * the 1.1.2 and 1.1.3 review builds that used other locations were never
	 * published.
	 *
	 * @return list<string>
	 */
	private static function legacy_roots(): array {
		$candidates = array(
			trailingslashit( (string) wp_upload_dir( null, false )['basedir'] ) . self::DIR,
		);
		$base       = self::base_dir();
		$roots      = array();
		foreach ( $candidates as $candidate ) {
			$candidate = untrailingslashit( wp_normalize_path( $candidate ) );
			if ( $candidate !== $base && is_dir( $candidate ) && ! in_array( $candidate, $roots, true ) ) {
				$roots[] = $candidate;
			}
		}
		return $roots;
	}

	/**
	 * "{form}/{hex}/{name}" from a stored relative path, or empty when invalid.
	 *
	 * @param string $relative Stored relative path.
	 */
	private static function tail( string $relative ): string {
		if ( ! preg_match( '#^' . self::DIR . '/(\d+)/([a-f0-9]{32})/([^/]+)$#', $relative, $m ) ) {
			return '';
		}
		return $m[1] . '/' . $m[2] . '/' . $m[3];
	}

	/**
	 * Real path of $root/$tail when that file exists inside $root.
	 *
	 * @param string $root Storage root.
	 * @param string $tail {form}/{hex}/{name}.
	 */
	private static function existing_in( string $root, string $tail ): string {
		$real_root = realpath( $root );
		$real_path = realpath( $root . '/' . $tail );
		if ( false === $real_root || false === $real_path || ! is_file( $real_path ) ) {
			return '';
		}
		return 0 === strpos( $real_path, $real_root . DIRECTORY_SEPARATOR ) ? $real_path : '';
	}

	/**
	 * Remove a storage folder, and its parents up to the storage root, when it
	 * holds nothing but protection files (and folders that are empty that way).
	 *
	 * @param string $dir Folder.
	 */
	private static function remove_if_empty( string $dir ): void {
		$dir = untrailingslashit( wp_normalize_path( $dir ) );
		if ( ! self::inside_roots( $dir ) || ! self::prune( $dir ) ) {
			return;
		}
		if ( ! in_array( $dir, self::roots(), true ) ) {
			self::remove_if_empty( dirname( $dir ) );
		}
	}

	/**
	 * Delete a folder whose tree holds only protection files.
	 *
	 * @param string $dir Folder.
	 * @return bool True when the folder is gone.
	 */
	private static function prune( string $dir ): bool {
		$fs = self::filesystem();
		if ( ! $fs ) {
			return false;
		}
		if ( ! $fs->is_dir( $dir ) ) {
			return true;
		}
		$keep = false;
		foreach ( (array) $fs->dirlist( $dir, true ) as $name => $info ) {
			$name = (string) $name;
			if ( is_array( $info ) && 'd' === ( $info['type'] ?? '' ) ) {
				$keep = ! self::prune( $dir . '/' . $name ) || $keep;
			} elseif ( ! in_array( $name, self::GUARD_FILES, true ) ) {
				$keep = true;
			}
		}
		if ( $keep ) {
			return false;
		}
		foreach ( self::GUARD_FILES as $name ) {
			if ( $fs->exists( $dir . '/' . $name ) ) {
				$fs->delete( $dir . '/' . $name );
			}
		}
		return $fs->rmdir( $dir );
	}

	/**
	 * Create a directory that refuses directory listing and direct access on
	 * Apache (.htaccess) and IIS (web.config).
	 *
	 * @param string $dir Directory.
	 */
	private static function protect( string $dir ): bool {
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$fs = self::filesystem();
		if ( ! $fs ) {
			return false;
		}
		$mode  = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
		$files = array(
			'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<requestFiltering>\n\t\t\t\t<fileExtensions allowUnlisted=\"false\" />\n\t\t\t</requestFiltering>\n\t\t</security>\n\t\t<directoryBrowse enabled=\"false\" />\n\t</system.webServer>\n</configuration>\n",
		);
		foreach ( $files as $name => $rules ) {
			if ( $fs->get_contents( $dir . '/' . $name ) !== $rules && ! $fs->put_contents( $dir . '/' . $name, $rules, $mode ) ) {
				return false;
			}
		}
		if ( ! $fs->exists( $dir . '/index.php' ) && ! $fs->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n", $mode ) ) {
			return false;
		}
		foreach ( $files as $name => $rules ) {
			if ( $fs->get_contents( $dir . '/' . $name ) !== $rules ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Ask this site for test files in the storage folder, then for one in an
	 * ordinary uploads folder: "refused" only means something on a server that
	 * serves ordinary uploads.
	 *
	 * @param string $dir Storage directory.
	 * @return string blocked, exposed, or unknown.
	 */
	private static function probe( string $dir ): string {
		$url = self::public_url_for( $dir );
		if ( '' === $url ) {
			// No public URL for the folder (it is not under the uploads URL).
			return 'unknown';
		}
		foreach ( self::PROBE_TYPES as $type ) {
			$token  = bin2hex( random_bytes( 16 ) );
			$answer = self::request_file( $dir, $url, $token, $type );
			$status = null === $answer ? 'unknown' : self::classify( $answer['code'], $answer['body'], $token, true );
			if ( 'blocked' !== $status ) {
				return $status;
			}
		}

		$fs      = self::filesystem();
		$name    = 'fennec-forms-check-' . bin2hex( random_bytes( 8 ) );
		$control = dirname( $dir ) . '/' . $name;
		if ( ! $fs || ! wp_mkdir_p( $control ) ) {
			return 'unknown';
		}
		$served = false;
		foreach ( array( 'txt', 'jpg' ) as $type ) {
			$token  = bin2hex( random_bytes( 16 ) );
			$answer = self::request_file( $control, dirname( $url ) . '/' . $name, $token, $type );
			$served = null !== $answer && 200 === $answer['code'] && false !== strpos( $answer['body'], $token );
			if ( $served ) {
				break;
			}
		}
		$fs->delete( $control, true );
		return $served ? 'blocked' : 'unknown';
	}

	/**
	 * Write a test file, request it over HTTP, delete it.
	 *
	 * @param string $dir   Folder.
	 * @param string $url   Its public address.
	 * @param string $token Contents of the file.
	 * @param string $type  File extension.
	 * @return array{code: int, body: string}|null Null when the file could not be written or the site did not answer.
	 */
	private static function request_file( string $dir, string $url, string $token, string $type ): ?array {
		$fs   = self::filesystem();
		$mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
		// An ordinary file name: many servers refuse dotfiles but serve everything else.
		$file = $dir . '/fennec-probe-' . bin2hex( random_bytes( 8 ) ) . '.' . $type;
		if ( ! $fs || ! $fs->put_contents( $file, $token, $mode ) ) {
			return null;
		}
		$response = wp_safe_remote_get(
			trailingslashit( $url ) . basename( $file ),
			array(
				'timeout'     => 5,
				'redirection' => 3,
				'cookies'     => array(),
				'sslverify'   => ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ),
			)
		);
		$fs->delete( $file );
		return is_wp_error( $response ) ? null : array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'body' => (string) wp_remote_retrieve_body( $response ),
		);
	}

	/**
	 * What the answer to a request for the test file means.
	 *
	 * @param int    $code  HTTP status.
	 * @param string $body  Response body.
	 * @param string $token Contents of the test file.
	 * @param bool   $served Whether the same server serves a test file in an ordinary uploads folder.
	 * @return string blocked (the server refused the file or says it is not there), exposed, or
	 *                unknown (a page, a redirect, a rate limit or a server error proves nothing).
	 */
	public static function classify( int $code, string $body, string $token, bool $served ): string {
		if ( false !== strpos( $body, $token ) ) {
			return 'exposed';
		}
		return $served && in_array( $code, array( 401, 403, 404, 410 ), true ) ? 'blocked' : 'unknown';
	}

	/**
	 * @param string $dir Storage directory.
	 */
	private static function probe_key( string $dir ): string {
		return 'fennec_forms_probe_' . md5( $dir );
	}

	/**
	 * Public URL of a directory inside uploads, or empty.
	 *
	 * @param string $dir Absolute directory.
	 */
	private static function public_url_for( string $dir ): string {
		$dir     = wp_normalize_path( $dir );
		$uploads = wp_upload_dir( null, false );
		$basedir = trailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) );
		if ( 0 !== strpos( trailingslashit( $dir ), $basedir ) ) {
			return '';
		}
		return trailingslashit( (string) $uploads['baseurl'] ) . ltrim( substr( $dir, strlen( $basedir ) ), '/' );
	}

	/**
	 * @param string $dir Directory.
	 */
	private static function inside_roots( string $dir ): bool {
		$dir = trailingslashit( wp_normalize_path( $dir ) );
		foreach ( self::roots() as $root ) {
			if ( 0 === strpos( $dir, trailingslashit( $root ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $dir Directory to remove recursively (only inside known storage).
	 */
	private static function delete_tree( string $dir ): void {
		$fs = self::filesystem();
		if ( ! $fs || ! $fs->is_dir( $dir ) || ! self::inside_roots( $dir ) ) {
			return;
		}
		$fs->delete( $dir, true );
	}

	/**
	 * WordPress's direct filesystem for the uploads folder, or null when WordPress
	 * would need FTP or SSH credentials; callers then refuse the upload.
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	private static function filesystem() {
		global $wp_filesystem;
		static $direct = null;
		if ( null === $direct ) {
			$direct = false;
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$basedir = (string) wp_upload_dir( null, false )['basedir'];
			$ready   = $wp_filesystem instanceof \WP_Filesystem_Base && 'direct' === $wp_filesystem->method;
			// Asked for the uploads folder itself: its owner can differ from the owner of WordPress's own files.
			if ( $ready || ( wp_mkdir_p( $basedir ) && WP_Filesystem( false, $basedir, true ) ) ) {
				$direct = $wp_filesystem instanceof \WP_Filesystem_Base && 'direct' === $wp_filesystem->method ? $wp_filesystem : false;
			}
		}
		return $direct instanceof \WP_Filesystem_Base ? $direct : null;
	}
}
