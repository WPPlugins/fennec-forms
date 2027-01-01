<?php
/**
 * WordPress Abilities registration for Fennec Forms.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Toolkit\Abilities;
use Fennec\Toolkit\Audit_Log;

/**
 * Registers the fennec-forms ability category and abilities (WP 6.9+).
 */
final class Abilities_Registrar {

	/**
	 * Hook into Abilities API lifecycle.
	 */
	public static function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'categories' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'abilities' ) );
	}

	/**
	 * Register ability category.
	 */
	public static function categories(): void {
		Abilities::register_category(
			'fennec-forms',
			array(
				'label'       => __( 'Fennec Forms', 'fennec-forms' ),
				'description' => __( 'Form building and entry capabilities from Fennec Forms.', 'fennec-forms' ),
			)
		);
	}

	/**
	 * Register abilities.
	 */
	public static function abilities(): void {
		$permission = static function (): bool {
			return current_user_can( 'manage_options' );
		};

		Abilities::register(
			'fennec-forms/list-forms',
			array(
				'label'               => __( 'List forms', 'fennec-forms' ),
				'description'         => __( 'Lists Fennec Forms definitions on this site with their fields and entry counts.', 'fennec-forms' ),
				'category'            => 'fennec-forms',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'status' => array(
							'type' => 'string',
							'enum' => Forms_Repository::STATUSES,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'forms' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
					),
				),
				'execute_callback'    => array( self::class, 'list_forms' ),
				'permission_callback' => $permission,
				'meta'                => Abilities::readonly_mcp_meta(),
			)
		);

		Abilities::register(
			'fennec-forms/create-form',
			array(
				'label'               => __( 'Create form', 'fennec-forms' ),
				'description'         => __( 'Creates a new form as a draft. A person must review and publish it before it accepts submissions.', 'fennec-forms' ),
				'category'            => 'fennec-forms',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'title', 'fields' ),
					'properties' => array(
						'title'  => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'fields' => array(
							'type'     => 'array',
							'minItems' => 1,
							'items'    => array(
								'type'       => 'object',
								'required'   => array( 'label' ),
								/**
								 * JSON Schema properties for one field in create-form input (extensions add theirs).
								 *
								 * @param array<string, mixed> $properties Properties.
								 */
								'properties' => apply_filters(
									'fennec_forms_field_input_schema',
									array(
										'label'       => array( 'type' => 'string' ),
										'type'        => array(
											'type' => 'string',
											'enum' => Fields::types(),
										),
										'required'    => array( 'type' => 'boolean' ),
										'placeholder' => array( 'type' => 'string' ),
										'description' => array( 'type' => 'string' ),
										'width'       => array(
											'type' => 'string',
											'enum' => Fields::WIDTHS,
										),
										'config'      => array(
											'type'        => 'object',
											'description' => 'Type-specific settings, e.g. number min/max/step, date min/max, name format, consent text, content block HTML.',
										),
										'options'     => array(
											'type'  => 'array',
											'items' => array( 'type' => 'string' ),
										),
									)
								),
							),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'id'        => array( 'type' => 'integer' ),
						'status'    => array( 'type' => 'string' ),
						'shortcode' => array( 'type' => 'string' ),
						'edit_url'  => array( 'type' => 'string' ),
						'fields'    => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( self::class, 'create_form' ),
				'permission_callback' => $permission,
				'meta'                => Abilities::mutating_mcp_meta(),
			)
		);

		$entries_meta                  = Abilities::readonly_mcp_meta();
		$entries_meta['mcp']['public'] = (bool) apply_filters( 'fennec_forms_expose_entries_to_mcp', false );

		Abilities::register(
			'fennec-forms/list-entries',
			array(
				'label'               => __( 'List entries', 'fennec-forms' ),
				'description'         => __( 'Lists submitted entries for a form, newest first. Entries can contain personal data.', 'fennec-forms' ),
				'category'            => 'fennec-forms',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'form_id' ),
					'properties' => array(
						'form_id' => array( 'type' => 'integer' ),
						'limit'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 20,
						),
						'offset'  => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'total'   => array( 'type' => 'integer' ),
						'entries' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
					),
				),
				'execute_callback'    => array( self::class, 'list_entries' ),
				'permission_callback' => $permission,
				'meta'                => $entries_meta,
			)
		);
	}

	/**
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>
	 */
	public static function list_forms( $input = null ): array {
		$input  = is_array( $input ) ? $input : array();
		$status = isset( $input['status'] ) && in_array( $input['status'], Forms_Repository::STATUSES, true ) ? $input['status'] : '';

		$forms = array();
		foreach ( Forms_Repository::all( $status ) as $form ) {
			$forms[] = array(
				'id'      => $form['id'],
				'title'   => $form['title'],
				'status'  => $form['status'],
				'fields'  => $form['fields'],
				'entries' => Entries_Repository::count( $form['id'] ),
			);
		}
		return array( 'forms' => $forms );
	}

	/**
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_form( $input = null ) {
		$input  = is_array( $input ) ? $input : array();
		$title  = sanitize_text_field( (string) ( $input['title'] ?? '' ) );
		$fields = Fields::sanitize_definitions( Fields::clean_input( $input['fields'] ?? array() ) );

		if ( '' === $title || array() === $fields ) {
			return new \WP_Error( 'fennec_forms_invalid', __( 'A form needs a title and at least one valid field. Choice fields need options.', 'fennec-forms' ) );
		}

		$id = Forms_Repository::save( $title, $fields, Forms_Repository::default_settings(), 'draft' );
		if ( ! $id ) {
			return new \WP_Error( 'fennec_forms_save_failed', __( 'The form could not be saved.', 'fennec-forms' ) );
		}
		if ( Uploads::has_file_field( $fields ) ) {
			Uploads::check_soon();
		}

		Audit_Log::record(
			FENNEC_FORMS_SLUG,
			'create-form',
			array(
				'form_id' => $id,
				'title'   => $title,
				'via'     => 'ability',
			),
			'executed'
		);

		return array(
			'id'        => $id,
			'status'    => 'draft',
			'shortcode' => sprintf( '[fennec_form id="%d"]', $id ),
			'edit_url'  => Admin::builder_url( $id ),
			'fields'    => $fields,
		);
	}

	/**
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_entries( $input = null ) {
		$input   = is_array( $input ) ? $input : array();
		$form_id = absint( $input['form_id'] ?? 0 );
		if ( ! Forms_Repository::find( $form_id ) ) {
			return new \WP_Error( 'fennec_forms_not_found', __( 'Form not found.', 'fennec-forms' ) );
		}
		$limit  = min( 100, max( 1, (int) ( $input['limit'] ?? 20 ) ) );
		$offset = max( 0, (int) ( $input['offset'] ?? 0 ) );

		return array(
			'total'   => Entries_Repository::count( $form_id ),
			'entries' => array_map(
				static function ( array $entry ): array {
					$entry['values'] = Submission_Handler::public_values( $entry['values'] );
					return $entry;
				},
				Entries_Repository::for_form( $form_id, $limit, $offset )
			),
		);
	}
}
