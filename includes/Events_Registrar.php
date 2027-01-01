<?php
/**
 * Declares the events Fennec Forms emits.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Toolkit\Events;

/**
 * Declarations let trigger pickers (Automate) and agents discover what Forms emits.
 */
final class Events_Registrar {

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'define' ) );
	}

	/**
	 * Declare events.
	 */
	public static function define(): void {
		$id = array( 'type' => 'integer' );

		Events::define(
			'fennec-forms/entry-submitted',
			array(
				'label'       => __( 'Form entry submitted', 'fennec-forms' ),
				'description' => __( 'A visitor submitted a form and the entry was stored. Fields hidden by conditional logic are not included.', 'fennec-forms' ),
				'data_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'form'   => array(
							'type'       => 'object',
							'properties' => array(
								'id'    => $id,
								'title' => array( 'type' => 'string' ),
							),
						),
						'entry'  => array(
							'type'       => 'object',
							'properties' => array(
								'id'         => $id,
								'created_at' => array(
									'type'   => 'string',
									'format' => 'date-time',
								),
							),
						),
						'values' => array(
							'type'        => 'object',
							'description' => 'Field key => value (string, or list of strings for checkboxes).',
						),
						'labels' => array(
							'type'        => 'object',
							'description' => 'Field key => field label.',
						),
					),
				),
			)
		);
		Events::define(
			'fennec-forms/form-saved',
			array(
				'label'       => __( 'Form created or updated', 'fennec-forms' ),
				'data_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'form_id' => $id,
						'title'   => array( 'type' => 'string' ),
						'status'  => array( 'type' => 'string' ),
						'created' => array( 'type' => 'boolean' ),
					),
				),
			)
		);
		Events::define(
			'fennec-forms/form-deleted',
			array(
				'label'       => __( 'Form deleted', 'fennec-forms' ),
				'data_schema' => array(
					'type'       => 'object',
					'properties' => array( 'form_id' => $id ),
				),
			)
		);
		Events::define(
			'fennec-forms/entry-deleted',
			array(
				'label'       => __( 'Form entry deleted', 'fennec-forms' ),
				'data_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'entry_id' => $id,
						'form_id'  => $id,
					),
				),
			)
		);
	}
}
