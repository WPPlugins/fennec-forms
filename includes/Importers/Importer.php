<?php
/**
 * Runs imports: creates Fennec forms and copies entries.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Importers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Forms\Admin_Actions;
use Fennec\Forms\Entries_Repository;
use Fennec\Forms\Fields;
use Fennec\Forms\Forms_Repository;
use Fennec\Forms\Uploads;
use Fennec\Toolkit\Audit_Log;
use Fennec\Toolkit\Events;

/**
 * Imported forms are saved as drafts (review, then swap the embed). The source
 * plugin's data is never changed. Re-running an import updates nothing twice:
 * forms already imported are reused and entries continue after the last one
 * copied, so a large import can be finished in several runs.
 */
final class Importer {

	public const OPTION     = 'fennec_forms_imports';
	public const MAPS       = 'fennec_forms_import_maps';
	public const BATCH      = 200;
	public const MAX_FIELDS = 500;
	public const MAX_FORMS  = 200;
	public const TIME_LIMIT = 20;

	/**
	 * @return array<string, Source>
	 */
	public static function sources(): array {
		$sources = array(
			'wpforms'      => new WPForms(),
			'gravityforms' => new Gravity_Forms(),
			'cf7'          => new Contact_Form_7(),
		);
		/**
		 * Importable form plugins.
		 *
		 * @param array<string, Source> $sources Sources keyed by id().
		 */
		return array_filter( (array) apply_filters( 'fennec_forms_import_sources', $sources ), static fn( $s ): bool => $s instanceof Source );
	}

	/**
	 * Map of "source:id" => [form_id, last_entry, total_entries].
	 *
	 * @return array<string, array<string, int>>
	 */
	public static function history(): array {
		$stored = get_option( self::OPTION, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $ref => $row ) {
			if ( is_array( $row ) && Forms_Repository::find( (int) ( $row['form_id'] ?? 0 ) ) ) {
				$out[ (string) $ref ] = array_map( 'intval', $row );
			}
		}
		return $out;
	}

	/**
	 * Import one form from a site source, with entries when asked.
	 *
	 * @param Source $source       Source.
	 * @param string $id           Source form ID.
	 * @param bool   $with_entries Copy entries too.
	 * @param int    $deadline     Stop copying entries at this Unix time; 0 for the usual limit from now.
	 * @return array<string, mixed> Report.
	 */
	public static function import_site_form( Source $source, string $id, bool $with_entries, int $deadline = 0 ): array {
		$deadline = $deadline > 0 ? $deadline : time() + self::TIME_LIMIT;
		$raw      = $source->load( $id );
		if ( null === $raw ) {
			return self::failed( $source->label(), $id, __( 'The form could not be read.', 'fennec-forms' ) );
		}
		$ref     = $source->id() . ':' . $id;
		$history = self::history();
		$mapped  = $source->map( $raw );
		$report  = self::report( $source->label(), $id, $mapped );

		if ( isset( $history[ $ref ] ) ) {
			$form_id           = (int) $history[ $ref ]['form_id'];
			$report['form_id'] = $form_id;
			$report['reused']  = true;
			// Entries go to the fields made by the first import, even if the source form has changed since.
			$maps              = get_option( self::MAPS, array() );
			$mapped->map       = is_array( $maps[ $ref ] ?? null ) ? $maps[ $ref ] : $mapped->map;
			$report['notes'][] = __( 'Already imported earlier — kept that form (delete it first to import again).', 'fennec-forms' );
		} else {
			$form_id = self::create_form( $mapped, $ref );
			if ( ! $form_id ) {
				return self::failed( $source->label(), $id, __( 'The form could not be saved.', 'fennec-forms' ) );
			}
			$report['form_id'] = $form_id;
			$history[ $ref ]   = array(
				'form_id'    => $form_id,
				'last_entry' => 0,
				'entries'    => 0,
			);
			self::save_history( $history );
			$maps         = get_option( self::MAPS, array() );
			$maps         = is_array( $maps ) ? array_intersect_key( $maps, $history ) : array();
			$maps[ $ref ] = $mapped->map;
			update_option( self::MAPS, $maps, false );
		}

		if ( $with_entries && $source->stores_entries() ) {
			$report['entries'] = self::copy_entries( $source, $id, $mapped, $form_id, $ref, $deadline );
		}

		Audit_Log::record(
			FENNEC_FORMS_SLUG,
			'import-form',
			array(
				'source'  => $ref,
				'form_id' => $form_id,
				'entries' => $report['entries']['imported'] ?? 0,
				'reused'  => ! empty( $report['reused'] ),
			),
			'executed'
		);
		return $report;
	}

	/**
	 * Import forms from an export file's decoded JSON (WPForms or Gravity Forms). Forms only.
	 *
	 * @param mixed $data Decoded JSON.
	 * @return list<array<string, mixed>> Reports (empty when nothing recognizable).
	 */
	public static function import_file( $data ): array {
		$items = array();
		if ( WPForms::is_form( $data ) || Gravity_Forms::is_form( $data ) ) {
			$items = array( $data );
		} elseif ( is_array( $data ) ) {
			$items = array_values( array_filter( $data, 'is_array' ) );
		}
		$reports = array();
		foreach ( array_slice( $items, 0, self::MAX_FORMS ) as $item ) {
			$source = WPForms::is_form( $item ) ? new WPForms() : ( Gravity_Forms::is_form( $item ) ? new Gravity_Forms() : null );
			if ( null === $source ) {
				continue;
			}
			$id = sanitize_text_field( Mapped_Form::str( $item['id'] ?? '' ) );
			if ( count( (array) $item['fields'] ) > self::MAX_FIELDS ) {
				/* translators: %d: number of fields */
				$reports[] = self::failed( $source->label(), $id, sprintf( __( 'This form has more than %d fields, so it was not imported.', 'fennec-forms' ), self::MAX_FIELDS ) );
				continue;
			}
			$mapped  = $source->map( $item );
			$report  = self::report( $source->label() . ' ' . __( '(export file)', 'fennec-forms' ), $id, $mapped );
			$form_id = self::create_form( $mapped, $source->id() . '-file:' . $id );
			if ( ! $form_id ) {
				$reports[] = self::failed( $source->label(), $id, __( 'The form could not be saved.', 'fennec-forms' ) );
				continue;
			}
			$report['form_id'] = $form_id;
			$reports[]         = $report;
			Audit_Log::record(
				FENNEC_FORMS_SLUG,
				'import-form',
				array(
					'source'  => $source->id() . '-file:' . $id,
					'form_id' => $form_id,
				),
				'executed'
			);
		}
		return $reports;
	}

	/**
	 * @param Mapped_Form $mapped Mapped form.
	 * @param string      $ref    Source reference.
	 * @return int Form ID.
	 */
	private static function create_form( Mapped_Form $mapped, string $ref ): int {
		$fields   = Fields::sanitize_definitions( $mapped->fields );
		$settings = array_merge(
			// The same rules as for settings typed into the builder.
			array_filter(
				Admin_Actions::clean_settings( $mapped->settings ),
				static fn( $value ): bool => '' !== $value
			),
			array(
				'imported_from' => $ref,
				'captcha'       => true,
			)
		);
		$defaults = Forms_Repository::default_settings();
		foreach ( array( 'submit_label', 'success_message', 'notify_subject', 'notify_message', 'confirm_subject', 'confirm_message' ) as $key ) {
			if ( '' === trim( (string) ( $settings[ $key ] ?? '' ) ) ) {
				$settings[ $key ] = $defaults[ $key ];
			}
		}
		if ( 'redirect' === ( $settings['confirmation'] ?? '' ) && '' === (string) ( $settings['redirect_url'] ?? '' ) ) {
			$settings['confirmation'] = 'message';
		}
		$form_id = Forms_Repository::save( sanitize_text_field( $mapped->title ), $fields, $settings, 'draft' );
		if ( $form_id && Uploads::has_file_field( $fields ) ) {
			Uploads::check_soon();
		}
		return $form_id;
	}

	/**
	 * Copy entries in batches until done or out of time; resumable. An entry that
	 * cannot be saved is reported and skipped.
	 *
	 * @param Source      $source   Source.
	 * @param string      $id       Source form ID.
	 * @param Mapped_Form $mapped   Mapped form.
	 * @param int         $form_id  Fennec form ID.
	 * @param string      $ref      Source reference.
	 * @param int         $deadline Unix time to stop at.
	 * @return array{imported: int, done: bool, failed: list<int>, error: string}
	 */
	private static function copy_entries( Source $source, string $id, Mapped_Form $mapped, int $form_id, string $ref, int $deadline ): array {
		$history  = self::history();
		$after    = (int) ( $history[ $ref ]['last_entry'] ?? 0 );
		$imported = 0;
		$done     = false;
		$failed   = array();
		$error    = '';

		while ( time() < $deadline ) {
			$batch = $source->entries( $id, $mapped, $after, self::BATCH );
			if ( is_wp_error( $batch ) ) {
				$error = $batch->get_error_message();
				break;
			}
			foreach ( $batch as $entry ) {
				$extra = array_merge(
					array(
						'status'     => $entry['status'],
						'is_starred' => $entry['starred'],
						'created_at' => $entry['created_at'],
					),
					$entry['payment']
				);
				if ( Entries_Repository::create( $form_id, $entry['values'], '', 'import:' . $ref, $extra ) ) {
					++$imported;
					$history[ $ref ]['entries'] = (int) ( $history[ $ref ]['entries'] ?? 0 ) + 1;
				} else {
					$failed[] = (int) $entry['source_id'];
				}
				// Saved after every entry, so an import that is cut off never copies one twice.
				$after                         = (int) $entry['source_id'];
				$history[ $ref ]['last_entry'] = $after;
				self::save_history( $history );
			}
			if ( count( $batch ) < self::BATCH ) {
				$done = true;
				break;
			}
		}

		if ( $imported > 0 ) {
			Events::emit(
				'fennec-forms/entries-imported',
				array(
					'form_id' => $form_id,
					'source'  => $ref,
					'count'   => $imported,
				)
			);
		}
		return array(
			'imported' => $imported,
			'done'     => $done,
			'failed'   => $failed,
			'error'    => $error,
		);
	}

	/**
	 * @param array<string, array<string, int>> $history History.
	 */
	private static function save_history( array $history ): void {
		update_option( self::OPTION, $history, false );
	}

	/**
	 * @param string      $source Source label.
	 * @param string      $id     Source form ID.
	 * @param Mapped_Form $mapped Mapped form.
	 * @return array<string, mixed>
	 */
	private static function report( string $source, string $id, Mapped_Form $mapped ): array {
		return array(
			'source'        => $source,
			'source_id'     => $id,
			'title'         => $mapped->title,
			'form_id'       => 0,
			'fields'        => count( $mapped->fields ),
			'mapped'        => $mapped->report['mapped'],
			'skipped'       => $mapped->report['skipped'],
			'logic'         => $mapped->report['logic'],
			'notifications' => $mapped->report['notifications'],
			'notes'         => $mapped->report['notes'],
			'entries'       => null,
			'error'         => '',
		);
	}

	/**
	 * @param string $source Source label.
	 * @param string $id     Source form ID.
	 * @param string $error  Message.
	 * @return array<string, mixed>
	 */
	private static function failed( string $source, string $id, string $error ): array {
		return array(
			'source'    => $source,
			'source_id' => $id,
			'title'     => '#' . $id,
			'form_id'   => 0,
			'error'     => $error,
		);
	}
}
