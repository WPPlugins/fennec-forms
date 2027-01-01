<?php
/**
 * Conditional logic wiring: builder editor, sanitizing, rendering, evaluation.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugs Conditions into the core through the same public hooks any extension
 * uses, so add-ons can build on the same rules.
 */
final class Conditional_Logic {

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		add_filter( 'fennec_forms_sanitize_field', array( self::class, 'sanitize_field' ), 10, 3 );
		add_filter( 'fennec_forms_field_visible', array( self::class, 'field_visible' ), 10, 3 );
		add_filter( 'fennec_forms_field_attributes', array( self::class, 'field_attributes' ), 10, 2 );
		add_filter( 'fennec_forms_field_input_schema', array( self::class, 'input_schema' ) );
		add_action( 'fennec_forms_enqueue_form_assets', array( self::class, 'enqueue_front' ) );
		add_action( 'fennec_forms_builder_field_panels', array( self::class, 'builder_panel' ), 10, 2 );
		add_action( 'fennec_forms_builder_templates', array( self::class, 'builder_templates' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_builder' ), 20 );
	}

	/**
	 * @param array<string, mixed> $clean   Sanitized core definition.
	 * @param array<string, mixed> $raw     Raw input.
	 * @param string[]             $earlier Keys of fields above.
	 * @return array<string, mixed>
	 */
	public static function sanitize_field( array $clean, array $raw, array $earlier ): array {
		$clean['conditions'] = in_array( $clean['type'], array( 'hidden', 'page_break' ), true ) ? null : Conditions::sanitize( $raw['conditions'] ?? null, $earlier );
		return $clean;
	}

	/**
	 * @param bool                 $visible Current visibility.
	 * @param array<string, mixed> $field   Field.
	 * @param array<string, mixed> $values  Values of visible fields above.
	 */
	public static function field_visible( bool $visible, array $field, array $values ): bool {
		return $visible && Conditions::is_visible( $field['conditions'] ?? null, $values );
	}

	/**
	 * @param array<string, string> $attributes Attributes.
	 * @param array<string, mixed>  $field      Field.
	 * @return array<string, string>
	 */
	public static function field_attributes( array $attributes, array $field ): array {
		if ( ! empty( $field['conditions'] ) ) {
			$attributes['data-fennec-conditions'] = (string) wp_json_encode( $field['conditions'] );
		}
		return $attributes;
	}

	/**
	 * @param array<string, mixed> $form Form.
	 */
	public static function enqueue_front( array $form ): void {
		foreach ( $form['fields'] as $field ) {
			if ( ! empty( $field['conditions'] ) ) {
				wp_enqueue_script( 'fennec-forms-front', FENNEC_FORMS_URL . 'assets/js/front.js', array(), FENNEC_FORMS_VERSION, true );
				return;
			}
		}
	}

	/**
	 * @param array<string, mixed> $properties Field properties schema.
	 * @return array<string, mixed>
	 */
	public static function input_schema( array $properties ): array {
		$properties['conditions'] = array(
			'type'        => 'object',
			'description' => 'Show or hide this field based on fields above it. Rules referencing later fields are dropped.',
			'properties'  => array(
				'action' => array(
					'type' => 'string',
					'enum' => array( 'show', 'hide' ),
				),
				'match'  => array(
					'type' => 'string',
					'enum' => array( 'all', 'any' ),
				),
				'rules'  => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'required'   => array( 'field', 'operator' ),
						'properties' => array(
							'field'    => array( 'type' => 'string' ),
							'operator' => array(
								'type' => 'string',
								'enum' => Conditions::OPERATORS,
							),
							'value'    => array( 'type' => 'string' ),
						),
					),
				),
			),
		);
		return $properties;
	}

	/**
	 * Builder logic script, whenever the core builder script is on the page.
	 */
	public static function enqueue_builder(): void {
		if ( ! wp_script_is( 'fennec-forms-builder', 'enqueued' ) ) {
			return;
		}
		wp_enqueue_script( 'fennec-forms-builder-logic', FENNEC_FORMS_URL . 'assets/js/builder-logic.js', array( 'fennec-forms-builder' ), FENNEC_FORMS_VERSION, true );
		wp_localize_script( 'fennec-forms-builder-logic', 'fennecFormsLogic', array( 'chooseField' => __( '— Field above —', 'fennec-forms' ) ) );
	}

	/**
	 * Rule row template for the builder JS.
	 */
	public static function builder_templates(): void {
		echo wp_kses( '<template id="fennec-rule-template">' . self::rule_row( '__PREFIX__', '__RULE__', array() ) . '</template>', Renderer::admin_allowed_html() );
	}

	/**
	 * Conditional logic editor for one field row.
	 *
	 * @param string               $index Row index.
	 * @param array<string, mixed> $field Field definition.
	 */
	public static function builder_panel( string $index, array $field ): void {
		$conditions = $field['conditions'] ?? null;
		$prefix     = 'fields[' . $index . '][conditions]';
		$action     = $conditions['action'] ?? 'show';
		$match      = $conditions['match'] ?? 'all';
		$rules      = $conditions['rules'] ?? array( array() );

		printf( '<details class="fennec-field-logic"%s><summary>%s</summary>', null !== $conditions ? ' open' : '', esc_html__( 'Conditional logic', 'fennec-forms' ) );
		printf(
			'<p><input type="hidden" name="%1$s" value="0"><label><input type="checkbox" name="%1$s" value="1"%2$s class="fennec-logic-enabled"> %3$s</label></p>',
			esc_attr( $prefix . '[enabled]' ),
			checked( null !== $conditions, true, false ),
			esc_html__( 'Use conditional logic for this field', 'fennec-forms' )
		);
		printf(
			'<p class="fennec-logic-sentence"><select name="%s" aria-label="%s"><option value="show"%s>%s</option><option value="hide"%s>%s</option></select> %s <select name="%s" aria-label="%s"><option value="all"%s>%s</option><option value="any"%s>%s</option></select> %s</p>',
			esc_attr( $prefix . '[action]' ),
			esc_attr__( 'Show or hide', 'fennec-forms' ),
			selected( $action, 'show', false ),
			esc_html__( 'Show', 'fennec-forms' ),
			selected( $action, 'hide', false ),
			esc_html__( 'Hide', 'fennec-forms' ),
			esc_html__( 'this field if', 'fennec-forms' ),
			esc_attr( $prefix . '[match]' ),
			esc_attr__( 'All or any', 'fennec-forms' ),
			selected( $match, 'all', false ),
			esc_html__( 'all', 'fennec-forms' ),
			selected( $match, 'any', false ),
			esc_html__( 'any', 'fennec-forms' ),
			esc_html__( 'of these rules match:', 'fennec-forms' )
		);
		echo '<div class="fennec-rules">';
		foreach ( array_values( $rules ) as $rule_index => $rule ) {
			echo wp_kses( self::rule_row( 'fields[' . $index . ']', (string) $rule_index, $rule ), Renderer::admin_allowed_html() );
		}
		echo '</div>';
		printf(
			'<p><button type="button" class="button fennec-add-rule">%s</button> <span class="description">%s</span></p></details>',
			esc_html__( '+ Add rule', 'fennec-forms' ),
			esc_html__( 'Rules can use fields above this one.', 'fennec-forms' )
		);
	}

	/**
	 * One rule (also the JS template with __PREFIX__ / __RULE__).
	 *
	 * @param string               $prefix     Field name prefix, e.g. fields[3].
	 * @param string               $rule_index Rule index.
	 * @param array<string, mixed> $rule       Rule.
	 */
	private static function rule_row( string $prefix, string $rule_index, array $rule ): string {
		$name     = static function ( string $prop ) use ( $prefix, $rule_index ): string {
			return $prefix . '[conditions][rules][' . $rule_index . '][' . $prop . ']';
		};
		$field    = (string) ( $rule['field'] ?? '' );
		$operator = (string) ( $rule['operator'] ?? 'is' );

		$allowed   = array(
			'option' => array(
				'value'    => array(),
				'selected' => array(),
			),
		);
		$operators = '';
		foreach ( Conditions::labels() as $value => $label ) {
			$operators .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $operator, $value, false ), esc_html( $label ) );
		}

		return sprintf(
			'<div class="fennec-rule"><select name="%1$s" class="fennec-rule-field" data-selected="%2$s" aria-label="%3$s">%4$s</select><select name="%5$s" class="fennec-rule-operator" aria-label="%6$s">%7$s</select><input type="text" name="%8$s" value="%9$s" class="fennec-rule-value" aria-label="%10$s"><button type="button" class="button-link button-link-delete fennec-remove-rule" aria-label="%11$s">&times;</button></div>',
			esc_attr( $name( 'field' ) ),
			esc_attr( $field ),
			esc_attr__( 'Field', 'fennec-forms' ),
			wp_kses( '' !== $field ? sprintf( '<option value="%1$s" selected>%1$s</option>', esc_attr( $field ) ) : '', $allowed ),
			esc_attr( $name( 'operator' ) ),
			esc_attr__( 'Comparison', 'fennec-forms' ),
			wp_kses( $operators, $allowed ),
			esc_attr( $name( 'value' ) ),
			esc_attr( (string) ( $rule['value'] ?? '' ) ),
			esc_attr__( 'Value', 'fennec-forms' ),
			esc_attr__( 'Remove rule', 'fennec-forms' )
		);
	}
}
