<?php
/**
 * Suite-wide event bus.
 *
 * @package Fennec\Toolkit
 */

declare(strict_types=1);

namespace Fennec\Toolkit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every Fennec plugin announces what happened through one envelope shape, so
 * webhooks, Automate, and Operator can consume any plugin's events without
 * knowing its internals.
 *
 * Listen to everything:  add_action( 'fennec_event', fn( array $envelope ) => … );
 * Listen to one event:   add_action( 'fennec_event_fennec_forms_entry_submitted', … );
 *                        (Events::hook_name( 'fennec-forms/entry-submitted' ))
 */
final class Events {

	public const HOOK = 'fennec_event';

	/**
	 * Declared events, for discovery (trigger pickers, agents).
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static array $definitions = array();

	/**
	 * Declare an event so tools can list it. Emitting does not require this.
	 *
	 * @param string               $name Event name, "plugin-slug/event-name".
	 * @param array<string, mixed> $args label, description, data_schema (JSON Schema of `data`).
	 */
	public static function define( string $name, array $args ): void {
		self::$definitions[ $name ] = array(
			'name'        => $name,
			'plugin'      => self::plugin_of( $name ),
			'label'       => (string) ( $args['label'] ?? $name ),
			'description' => (string) ( $args['description'] ?? '' ),
			'data_schema' => is_array( $args['data_schema'] ?? null ) ? $args['data_schema'] : array( 'type' => 'object' ),
		);
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		return self::$definitions;
	}

	/**
	 * Fire an event. Returns the envelope that listeners received.
	 *
	 * @param string               $name Event name.
	 * @param array<string, mixed> $data Event data.
	 * @return array<string, mixed>
	 */
	public static function emit( string $name, array $data ): array {
		$envelope         = self::envelope( $name, $data, wp_generate_uuid4(), time() );
		$envelope['site'] = home_url();

		do_action( 'fennec_event', $envelope );
		do_action( 'fennec_event_' . self::event_slug( $name ), $envelope );

		return $envelope;
	}

	/**
	 * The per-event action name: fennec_event_ plus the event name in lowercase
	 * with every character other than a-z and 0-9 replaced by an underscore
	 * (fennec-forms/entry-submitted -> fennec_event_fennec_forms_entry_submitted).
	 *
	 * @param string $name Event name.
	 */
	public static function hook_name( string $name ): string {
		return 'fennec_event_' . self::event_slug( $name );
	}

	/**
	 * The event name in lowercase with every run of characters other than
	 * a-z and 0-9 replaced by one underscore.
	 *
	 * @param string $name Event name.
	 */
	public static function event_slug( string $name ): string {
		return (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $name ) );
	}

	/**
	 * Envelope shape shared by every consumer (pure, for tests).
	 *
	 * @param string               $name      Event name.
	 * @param array<string, mixed> $data      Event data.
	 * @param string               $id        Unique event ID.
	 * @param int                  $timestamp Unix time.
	 * @return array<string, mixed>
	 */
	public static function envelope( string $name, array $data, string $id, int $timestamp ): array {
		return array(
			'id'          => $id,
			'event'       => $name,
			'plugin'      => self::plugin_of( $name ),
			'occurred_at' => gmdate( 'c', $timestamp ),
			'data'        => $data,
		);
	}

	/**
	 * @param string $name Event name.
	 */
	private static function plugin_of( string $name ): string {
		$slash = strpos( $name, '/' );
		return false === $slash ? '' : substr( $name, 0, $slash );
	}
}
