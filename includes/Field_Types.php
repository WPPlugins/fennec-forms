<?php
/**
 * Field type registry.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Forms\Field\Type;

/**
 * All field types, keyed by machine name. Extensions add types through
 * `fennec_forms_field_types` (array of Type instances keyed by key()).
 */
final class Field_Types {

	/**
	 * @var array<string, Type>|null
	 */
	private static ?array $types = null;

	/**
	 * @return array<string, Type>
	 */
	public static function all(): array {
		if ( null === self::$types ) {
			$core = array();
			foreach ( array( 'Text', 'Textarea', 'Email', 'Number', 'Phone', 'Url', 'Date', 'Time', 'Name', 'Address', 'Select', 'Radio', 'Checkbox', 'File', 'Consent', 'Hidden', 'Section', 'Html', 'Page_Break', 'Product', 'Total' ) as $class ) {
				$fqcn                 = __NAMESPACE__ . '\\Field\\' . $class;
				$type                 = new $fqcn();
				$core[ $type->key() ] = $type;
			}
			/**
			 * Register field types.
			 *
			 * @param array<string, Type> $types Types keyed by key().
			 */
			$types       = apply_filters( 'fennec_forms_field_types', $core );
			self::$types = array_filter( (array) $types, static fn( $type ): bool => $type instanceof Type );
		}
		return self::$types;
	}

	/**
	 * @param string $key Type key.
	 */
	public static function get( string $key ): ?Type {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Builder groups in display order.
	 *
	 * @return array<string, string>
	 */
	public static function groups(): array {
		return array(
			'basic'    => __( 'Basic', 'fennec-forms' ),
			'contact'  => __( 'Contact', 'fennec-forms' ),
			'choice'   => __( 'Choices', 'fennec-forms' ),
			'payment'  => __( 'Payments', 'fennec-forms' ),
			'advanced' => __( 'Advanced', 'fennec-forms' ),
			'layout'   => __( 'Layout', 'fennec-forms' ),
		);
	}

	/**
	 * Forget cached types (tests).
	 */
	public static function reset(): void {
		self::$types = null;
	}
}
