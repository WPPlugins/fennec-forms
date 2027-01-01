<?php
/**
 * Abilities registration helpers (WordPress 6.9+).
 *
 * @package Fennec\Toolkit
 */

declare(strict_types=1);

namespace Fennec\Toolkit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrappers around core Abilities API so plugins share conventions.
 */
final class Abilities {

	/**
	 * Register a category if the Abilities API is available.
	 *
	 * @param string               $slug Category slug (e.g. fennec-forms).
	 * @param array<string, mixed> $args Arguments for wp_register_ability_category().
	 */
	public static function register_category( string $slug, array $args ): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category( $slug, $args );
	}

	/**
	 * Register an ability if the Abilities API is available.
	 *
	 * @param string               $name Ability name (namespace/action).
	 * @param array<string, mixed> $args Arguments for wp_register_ability().
	 * @return mixed Registration result or null when API missing.
	 */
	public static function register( string $name, array $args ) {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return null;
		}
		return wp_register_ability( $name, $args );
	}

	/**
	 * Default MCP meta for a non-destructive read ability.
	 *
	 * @return array<string, mixed>
	 */
	public static function readonly_mcp_meta(): array {
		return array(
			'mcp'         => array(
				'public' => true,
				'type'   => 'tool',
			),
			'annotations' => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
		);
	}

	/**
	 * Default MCP meta for a mutating ability that still may be agent-visible.
	 * Prefer Operator/Arbiter confirmation for destructive flows.
	 *
	 * @return array<string, mixed>
	 */
	public static function mutating_mcp_meta(): array {
		return array(
			'mcp'         => array(
				'public' => true,
				'type'   => 'tool',
			),
			'annotations' => array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => false,
			),
		);
	}
}
