<?php
/**
 * Fennec Forms → Tools: import from other form plugins.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Importers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Forms\Admin;
use Fennec\Toolkit\Events;

/**
 * Screen and handler. Forms found in the database are listed per plugin;
 * WPForms and Gravity Forms export files can be uploaded too.
 */
final class Tools {

	public const PAGE = 'fennec-forms-tools';

	/**
	 * Condition operators of WPForms and Gravity Forms.
	 */
	private const OPERATORS = array( 'is', 'isnot', '>', '<', 'contains', 'starts_with', 'ends_with', '==', '!=', 'e', '!e', 'c', '!c', '^', '~' );

	/**
	 * Hook registrations.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
		add_action( 'admin_post_fennec_forms_import', array( self::class, 'import' ) );
		add_action( 'init', array( self::class, 'define_events' ) );
		add_filter( 'fennec_forms_admin_messages', array( self::class, 'messages' ) );
		add_filter( 'fennec_forms_admin_errors', array( self::class, 'errors' ) );
	}

	/**
	 * Submenu under Fennec Forms.
	 */
	public static function menu(): void {
		add_submenu_page( 'fennec-forms', __( 'Fennec Forms Tools', 'fennec-forms' ), __( 'Tools', 'fennec-forms' ), Admin::SETTINGS_CAP, self::PAGE, array( self::class, 'render' ) );
	}

	/**
	 * Declare the import event.
	 */
	public static function define_events(): void {
		Events::define(
			'fennec-forms/entries-imported',
			array(
				'label'       => __( 'Entries imported from another form plugin', 'fennec-forms' ),
				'data_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'form_id' => array( 'type' => 'integer' ),
						'source'  => array(
							'type'        => 'string',
							'description' => 'e.g. "gravityforms:3".',
						),
						'count'   => array( 'type' => 'integer' ),
					),
				),
			)
		);
	}

	/**
	 * @param array<string, string> $messages Notices.
	 * @return array<string, string>
	 */
	public static function messages( array $messages ): array {
		return array_merge(
			$messages,
			array(
				'imported' => __( 'Import finished. Imported forms are drafts: review them, publish, then swap the embed on your pages.', 'fennec-forms' ),
			)
		);
	}

	/**
	 * @param array<string, string> $errors Error notices.
	 * @return array<string, string>
	 */
	public static function errors( array $errors ): array {
		return array_merge(
			$errors,
			array(
				'import_nothing'  => __( 'Choose at least one form to import.', 'fennec-forms' ),
				'import_failed'   => __( 'None of the forms could be imported. The report below says why.', 'fennec-forms' ),
				'import_too_big'  => __( 'That file is too large to import (10 MB at most, or less if this server allows less). Nothing was imported.', 'fennec-forms' ),
				'import_bad_file' => __( 'That file is not a WPForms or Gravity Forms export (.json). Nothing was imported.', 'fennec-forms' ),
			)
		);
	}

	/**
	 * Tools screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( Admin::SETTINGS_CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to import forms.', 'fennec-forms' ) );
		}
		$history = Importer::history();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen link; nothing is changed.
		$message = isset( $_GET['message'] ) && is_string( $_GET['message'] ) ? sanitize_key( wp_unslash( $_GET['message'] ) ) : '';
		$reports = in_array( $message, array( 'imported', 'import_failed' ), true ) ? get_transient( self::report_key() ) : null;

		echo '<div class="wrap fennec-forms-admin fennec-tools">';
		echo '<h1>' . esc_html__( 'Tools', 'fennec-forms' ) . '</h1>';
		Admin::notice();

		if ( is_array( $reports ) && array() !== $reports ) {
			self::render_reports( $reports );
		}

		echo '<h2>' . esc_html__( 'Import from another form plugin', 'fennec-forms' ) . '</h2>';
		echo '<p class="fennec-tools__intro">' . esc_html__( 'Bring your forms over from WPForms, Contact Form 7, or Gravity Forms — fields, choices, required settings, conditional logic, notification emails, and (for WPForms Pro and Gravity Forms) entries. Imported forms are saved as drafts, and nothing in the other plugin changes, so you can compare side by side before switching.', 'fennec-forms' ) . '</p>';

		$found = 0;
		foreach ( Importer::sources() as $source ) {
			$forms = $source->forms();
			if ( array() === $forms ) {
				continue;
			}
			++$found;
			self::render_source( $source, $forms, $history );
		}
		if ( 0 === $found ) {
			echo '<div class="fennec-tools__empty"><p>' . esc_html__( 'No WPForms, Contact Form 7, or Gravity Forms forms were found in this site\'s database. Moving from another site? Upload an export file below.', 'fennec-forms' ) . '</p></div>';
		}

		// Export file upload.
		echo '<div class="fennec-tools__card">';
		echo '<h3>' . esc_html__( 'Import an export file', 'fennec-forms' ) . '</h3>';
		echo '<p>' . esc_html__( 'Upload a .json file from WPForms (Tools → Export) or Gravity Forms (Forms → Import/Export). Export files hold forms only, not entries.', 'fennec-forms' ) . '</p>';
		printf( '<form method="post" action="%s" enctype="multipart/form-data">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="fennec_forms_import"><input type="hidden" name="source" value="file">';
		wp_nonce_field( 'fennec_forms_import' );
		printf( '<label for="fennec-import-file" class="screen-reader-text">%s</label><input type="file" id="fennec-import-file" name="import_file" accept=".json,application/json" required> ', esc_html__( 'Export file', 'fennec-forms' ) );
		printf( '<button type="submit" class="button">%s</button></form>', esc_html__( 'Upload and import', 'fennec-forms' ) );
		echo '</div></div>';
	}

	/**
	 * One source's forms with checkboxes.
	 *
	 * @param Source                                               $source  Source.
	 * @param list<array{id: string, title: string, entries: int}> $forms   Forms.
	 * @param array<string, array<string, int>>                    $history Import history.
	 */
	private static function render_source( Source $source, array $forms, array $history ): void {
		$entries = $source->stores_entries();
		echo '<div class="fennec-tools__card">';
		printf( '<h3>%s <span class="count">(%s)</span></h3>', esc_html( $source->label() ), esc_html( number_format_i18n( count( $forms ) ) ) );
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="fennec_forms_import">';
		printf( '<input type="hidden" name="source" value="%s">', esc_attr( $source->id() ) );
		wp_nonce_field( 'fennec_forms_import' );
		echo '<table class="wp-list-table widefat striped fennec-tools__table"><thead><tr><td class="check-column"><span class="screen-reader-text">' . esc_html__( 'Select', 'fennec-forms' ) . '</span></td><th scope="col">' . esc_html__( 'Form', 'fennec-forms' ) . '</th>';
		if ( $entries ) {
			echo '<th scope="col">' . esc_html__( 'Entries', 'fennec-forms' ) . '</th>';
		}
		echo '<th scope="col">' . esc_html__( 'Status', 'fennec-forms' ) . '</th></tr></thead><tbody>';
		foreach ( $forms as $form ) {
			$ref  = $source->id() . ':' . $form['id'];
			$done = $history[ $ref ] ?? null;
			$id   = 'fennec-import-' . $source->id() . '-' . $form['id'];
			echo '<tr>';
			printf( '<th scope="row" class="check-column"><input type="checkbox" id="%s" name="forms[]" value="%s"%s></th>', esc_attr( $id ), esc_attr( $form['id'] ), null === $done ? ' checked' : '' );
			printf( '<td><label for="%s"><strong>%s</strong></label> <span class="fennec-muted">#%s</span></td>', esc_attr( $id ), esc_html( $form['title'] ), esc_html( $form['id'] ) );
			if ( $entries ) {
				$copied = (int) ( $done['entries'] ?? 0 );
				printf(
					'<td>%s%s</td>',
					esc_html( number_format_i18n( $form['entries'] ) ),
					null !== $done && $copied > 0 ? ' <span class="fennec-muted">' . esc_html( sprintf( /* translators: %s: count */ __( '(%s copied)', 'fennec-forms' ), number_format_i18n( $copied ) ) ) . '</span>' : ''
				);
			}
			if ( null === $done ) {
				echo '<td><span class="fennec-muted">' . esc_html__( 'Not imported', 'fennec-forms' ) . '</span></td>';
			} else {
				printf(
					'<td><span class="fennec-pay fennec-pay--paid">%s</span> <a href="%s">%s</a> · <a href="%s">%s</a></td>',
					esc_html__( 'Imported', 'fennec-forms' ),
					esc_url( Admin::builder_url( (int) $done['form_id'] ) ),
					esc_html( sprintf( /* translators: %d: form id */ __( 'Edit form #%d', 'fennec-forms' ), (int) $done['form_id'] ) ),
					esc_url( Admin::entries_url( (int) $done['form_id'] ) ),
					esc_html__( 'Entries', 'fennec-forms' )
				);
			}
			echo '</tr>';
		}
		echo '</tbody></table><p>';
		if ( $entries ) {
			printf( '<label><input type="checkbox" name="with_entries" value="1" checked> %s</label><br>', esc_html__( 'Copy entries too (already-copied entries are skipped, so it is safe to run again)', 'fennec-forms' ) );
		} elseif ( 'wpforms' === $source->id() ) {
			echo '<span class="description">' . esc_html__( 'WPForms Lite does not keep entries on your site, so only forms are imported.', 'fennec-forms' ) . '</span><br>';
		}
		/* translators: %s: plugin name */
		printf( '</p><button type="submit" class="button button-primary">%s</button></form></div>', esc_html( sprintf( __( 'Import from %s', 'fennec-forms' ), $source->label() ) ) );
	}

	/**
	 * Import reports from the last run.
	 *
	 * @param list<array<string, mixed>> $reports Reports.
	 */
	private static function render_reports( array $reports ): void {
		echo '<div class="fennec-import-report"><h2>' . esc_html__( 'Import report', 'fennec-forms' ) . '</h2>';
		foreach ( $reports as $report ) {
			echo '<section class="fennec-import-report__form">';
			printf( '<h3>%s <span class="fennec-muted">%s #%s</span></h3>', esc_html( (string) $report['title'] ), esc_html( (string) $report['source'] ), esc_html( (string) $report['source_id'] ) );
			if ( '' !== (string) ( $report['error'] ?? '' ) ) {
				echo '<p class="fennec-import-report__error">' . esc_html( (string) $report['error'] ) . '</p></section>';
				continue;
			}
			$summary = array();
			/* translators: %d: field count */
			$summary[] = sprintf( _n( '%d field', '%d fields', (int) $report['fields'], 'fennec-forms' ), (int) $report['fields'] );
			if ( is_array( $report['entries'] ?? null ) ) {
				/* translators: %s: entry count */
				$summary[] = sprintf( _n( '%s entry copied', '%s entries copied', (int) $report['entries']['imported'], 'fennec-forms' ), number_format_i18n( (int) $report['entries']['imported'] ) );
				if ( '' !== (string) ( $report['entries']['error'] ?? '' ) ) {
					$summary[] = (string) $report['entries']['error'];
				}
				if ( array() !== (array) ( $report['entries']['failed'] ?? array() ) ) {
					$failed = array_map( 'intval', (array) $report['entries']['failed'] );
					/* translators: 1: entry count, 2: entry numbers in the other plugin */
					$summary[] = sprintf( _n( '%1$s entry could not be saved (number %2$s in the other plugin)', '%1$s entries could not be saved (numbers %2$s in the other plugin)', count( $failed ), 'fennec-forms' ), number_format_i18n( count( $failed ) ), implode( ', ', array_slice( $failed, 0, 50 ) ) . ( count( $failed ) > 50 ? ' …' : '' ) );
				}
				if ( empty( $report['entries']['done'] ) ) {
					$summary[] = __( 'more entries remain — run the import again to continue', 'fennec-forms' );
				}
			}
			printf(
				'<p>%s — <a href="%s">%s</a> · <a href="%s">%s</a></p>',
				esc_html( implode( ', ', $summary ) ),
				esc_url( Admin::builder_url( (int) $report['form_id'] ) ),
				esc_html__( 'Review the form (draft)', 'fennec-forms' ),
				esc_url( Admin::entries_url( (int) $report['form_id'] ) ),
				esc_html__( 'Entries', 'fennec-forms' )
			);
			foreach ( array(
				'mapped'        => __( 'Mapped to the closest field type', 'fennec-forms' ),
				'skipped'       => __( 'Not imported', 'fennec-forms' ),
				'logic'         => __( 'Conditional logic', 'fennec-forms' ),
				'notifications' => __( 'Notifications', 'fennec-forms' ),
				'notes'         => __( 'Notes', 'fennec-forms' ),
			) as $section => $heading ) {
				$lines = array_values( array_unique( (array) ( $report[ $section ] ?? array() ) ) );
				if ( array() === $lines ) {
					continue;
				}
				printf( '<h4>%s</h4><ul class="fennec-import-report__list fennec-import-report__list--%s">', esc_html( $heading ), esc_attr( $section ) );
				foreach ( $lines as $line ) {
					echo '<li>' . esc_html( (string) $line ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</section>';
		}
		echo '</div>';
	}

	/**
	 * Handle an import request.
	 */
	public static function import(): void {
		// Nonce first, then capability (imports create forms and entries: manage_options).
		check_admin_referer( 'fennec_forms_import' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to import forms.', 'fennec-forms' ), 403 );
		}

		$source_id = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
		$reports   = array();

		if ( 'file' === $source_id ) {
			// Each part of the upload is sanitized at read (.json only, 10 MB), and the file
			// is used only when is_uploaded_file() confirms it. It is read where PHP put it
			// and never moved.
			$data  = null;
			$error = isset( $_FILES['import_file']['error'] ) ? absint( wp_unslash( $_FILES['import_file']['error'] ) ) : UPLOAD_ERR_NO_FILE;
			$name  = isset( $_FILES['import_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['import_file']['name'] ) ) : '';
			$size  = isset( $_FILES['import_file']['size'] ) ? absint( wp_unslash( $_FILES['import_file']['size'] ) ) : 0;
			$tmp   = isset( $_FILES['import_file']['tmp_name'] ) ? sanitize_text_field( $_FILES['import_file']['tmp_name'] ) : ''; // PHP's own path: WordPress does not slash it.
			if ( in_array( $error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) || $size > 10 * MB_IN_BYTES ) {
				wp_safe_redirect( self::url( 'import_too_big' ) );
				exit;
			}
			if ( UPLOAD_ERR_OK === $error && '' !== $tmp && is_uploaded_file( $tmp ) && self::acceptable_json( $name, (int) filesize( $tmp ) ) ) {
				$data = self::uploaded_json( $tmp );
			}
			if ( is_array( $data ) ) {
				$reports = Importer::import_file( $data );
			}
			if ( array() === $reports ) {
				wp_safe_redirect( self::url( 'import_bad_file' ) );
				exit;
			}
		} else {
			$sources      = Importer::sources();
			$ids          = isset( $_POST['forms'] ) && is_array( $_POST['forms'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['forms'] ) ) : array();
			$with_entries = isset( $_POST['with_entries'] ) && rest_sanitize_boolean( sanitize_text_field( wp_unslash( $_POST['with_entries'] ) ) );
			if ( ! isset( $sources[ $source_id ] ) || array() === $ids ) {
				wp_safe_redirect( self::url( 'import_nothing' ) );
				exit;
			}
			// Allow-list: only IDs the source itself reports.
			$deadline = time() + Importer::TIME_LIMIT;
			$known    = array_map( 'strval', array_column( $sources[ $source_id ]->forms(), 'id' ) );
			foreach ( array_intersect( $ids, $known ) as $id ) {
				$reports[] = Importer::import_site_form( $sources[ $source_id ], (string) $id, $with_entries, $deadline );
			}
		}

		set_transient( self::report_key(), array_map( array( self::class, 'clean_report' ), $reports ), HOUR_IN_SECONDS );
		$worked = array_filter( $reports, static fn( array $report ): bool => '' === (string) ( $report['error'] ?? '' ) );
		wp_safe_redirect( self::url( array() === $worked ? 'import_failed' : 'imported' ) );
		exit;
	}

	/**
	 * Whether an uploaded file may be an import file: .json by extension, at most
	 * 10 MB. Servers report JSON as text/plain or application/json, which
	 * WordPress's content sniffing would reject, so the content is validated by
	 * decoding it as JSON instead (anything else is refused).
	 *
	 * @param string $name Sanitized file name.
	 * @param int    $size Size in bytes.
	 */
	private static function acceptable_json( string $name, int $size ): bool {
		if ( 0 === $size || $size > 10 * MB_IN_BYTES ) {
			return false;
		}
		$check = wp_check_filetype( $name, array( 'json' => 'application/json' ) );
		return 'json' === $check['ext'];
	}

	/**
	 * The JSON export file, decoded and sanitized, or null. import() verifies the
	 * nonce and capability first. PHP removes the temporary file when the request ends.
	 *
	 * @param string $path Temporary path confirmed by is_uploaded_file().
	 * @return array<mixed>|null
	 */
	private static function uploaded_json( string $path ): ?array {
		$file = new \SplFileObject( $path, 'rb' );
		$data = json_decode( (string) $file->fread( max( 1, (int) $file->getSize() ) ), true );
		return is_array( $data ) ? self::clean_import( $data ) : null;
	}

	/**
	 * Sanitize every text in a decoded export file for what its key holds. Numbers,
	 * booleans and nulls are kept. The importers then map the result to form fields,
	 * which are sanitized again when they are saved.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @return array<mixed>
	 */
	public static function clean_import( array $data ): array {
		array_walk_recursive(
			$data,
			static function ( &$value, $key ): void {
				if ( ! is_string( $value ) ) {
					return;
				}
				switch ( (string) $key ) {
					case 'operator':
						$value = in_array( $value, self::OPERATORS, true ) ? $value : 'is';
						break;
					case 'url':
					case 'redirect':
						// May hold merge tags, which esc_url_raw() would cut; checked again as a redirect address when saved.
						$value = wp_strip_all_tags( $value );
						break;
					case 'label':
					case 'text':
					case 'description':
					case 'message':
					case 'content':
					case 'code':
						$value = wp_kses_post( Mapped_Form::unwrap_tags( $value ) );
						break;
					default:
						$value = sanitize_textarea_field( $value );
				}
			}
		);
		return $data;
	}

	/**
	 * Sanitize an import report before it is stored (strings only; numbers and
	 * nulls keep their type).
	 *
	 * @param mixed $value Report or part of one.
	 * @return mixed
	 */
	public static function clean_report( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'clean_report' ), $value );
		}
		return is_string( $value ) ? sanitize_text_field( $value ) : $value;
	}

	/**
	 * @param string $message Notice key.
	 */
	private static function url( string $message ): string {
		return admin_url( 'admin.php?page=' . self::PAGE . '&message=' . $message );
	}

	/**
	 * Per-user transient key for the last report.
	 */
	private static function report_key(): string {
		return 'fennec_forms_import_report_' . get_current_user_id();
	}
}
