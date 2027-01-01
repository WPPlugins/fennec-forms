<?php
/**
 * Optional per-plugin installation heartbeats. Never a feature gate.
 *
 * @package Fennec\Toolkit
 */

declare(strict_types=1);

namespace Fennec\Toolkit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Explicit consent, local clone detection and bounded delivery. */
final class Usage_Consent {
	public const ENDPOINT = 'https://fennecpress.com/api/plugins/usage';

	/**
	 * Register one product. UI translations are supplied by its own text domain.
	 *
	 * @param string                $slug Plugin slug.
	 * @param string                $version Released version.
	 * @param array<string, string> $text Translated copy.
	 */
	public static function register( string $slug, string $version, array $text ): void {
		// Nothing is scheduled and no sender is attached until an administrator opts in
		// (or a withdrawal is still pending). schedule() also clears any stale event.
		$state = self::state( $slug );
		if ( ! empty( $state['enabled'] ) || ! empty( $state['pending_delete'] ) ) {
			add_action(
				self::hook( $slug ),
				static function () use ( $slug, $version ): void {
					self::send( $slug, $version );
				}
			);
		}
		self::schedule( $slug );
		add_action(
			'admin_menu',
			static function () use ( $slug, $text ): void {
				add_submenu_page(
					$slug,
					$text['title'],
					$text['title'],
					'manage_options',
					$slug . '-usage',
					static function () use ( $slug, $text ): void {
						if ( ! current_user_can( 'manage_options' ) ) {
							return;
						}
						$state = self::state( $slug );
						echo '<div class="wrap"><h1>' . esc_html( $text['title'] ) . '</h1><p>' . esc_html( $text['explanation'] ) . '</p><p>' . esc_html( $text['withdrawal'] ) . '</p>';
						echo '<p><a href="https://fennecpress.com/legal/plugin-data" target="_blank" rel="noopener noreferrer">' . esc_html( $text['details'] ) . '</a></p>';
						echo '<p><strong>' . esc_html( ! empty( $state['enabled'] ) ? $text['on'] : $text['off'] ) . '</strong></p>';
						if ( ! empty( $state['pending_delete'] ) ) {
							echo '<p>' . esc_html( $text['pending'] ) . '</p>';
						}
						echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
						echo '<input type="hidden" name="action" value="' . esc_attr( $slug . '-usage-save' ) . '">';
						wp_nonce_field( $slug . '-usage-save' );
						echo '<label><input type="checkbox" name="usage_enabled" value="1" ' . checked( ! empty( $state['enabled'] ), true, false ) . '> ' . esc_html( $text['label'] ) . '</label>';
						submit_button( $text['save'] );
						echo '</form></div>';
					}
				);
			}
		);
		add_action(
			'admin_post_' . $slug . '-usage-save',
			static function () use ( $slug, $version, $text ): void {
				check_admin_referer( $slug . '-usage-save' );
				if ( ! current_user_can( 'manage_options' ) ) {
					// The message is translated by the calling plugin's own text domain (see register()).
					wp_die( esc_html( $text['forbidden'] ?? 'Sorry, you are not allowed to change this setting.' ), '', array( 'response' => 403 ) );
				}
				$enabled = isset( $_POST['usage_enabled'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['usage_enabled'] ) );
				self::set_consent( $slug, $version, $enabled );
				wp_safe_redirect( admin_url( 'admin.php?page=' . $slug . '-usage' ) );
				exit;
			}
		);
	}

	/**
	 * Plugin identifier.
	 *
	 * @param string $slug Plugin slug.
	 */
	public static function hook( string $slug ): string {
		return str_replace( '-', '_', $slug ) . '_usage_heartbeat';
	}

	/**
	 * Plugin identifier.
	 *
	 * @param string $slug Plugin slug.
	 */
	public static function option( string $slug ): string {
		return str_replace( '-', '_', $slug ) . '_usage_consent';
	}

	/**
	 * Read local consent.
	 *
	 * @param string $slug Plugin slug.
	 * @return array<string, mixed>
	 */
	public static function state( string $slug ): array {
		$state = get_option( self::option( $slug ), array() );
		return is_array( $state ) ? $state : array();
	}

	/** Local only: a cloned or moved site must consent again. */
	private static function site_hash(): string {
		// The stored address, not home_url(): multilingual plugins filter that one per language.
		return hash( 'sha256', trailingslashit( (string) get_option( 'home' ) ) );
	}

	/**
	 * Whether consent was given on this site. Versions before 1.1.15 of Fennec Forms
	 * stored a hash of home_url(); that one is accepted and replaced.
	 *
	 * @param string               $slug  Plugin slug.
	 * @param array<string, mixed> $state Stored consent.
	 */
	private static function same_site( string $slug, array $state ): bool {
		$stored = (string) ( $state['site_hash'] ?? '' );
		if ( self::site_hash() === $stored ) {
			return true;
		}
		if ( hash( 'sha256', home_url( '/' ) ) !== $stored ) {
			return false;
		}
		$state['site_hash'] = self::site_hash();
		update_option( self::option( $slug ), $state, false );
		return true;
	}

	/**
	 * Plugin identifier.
	 *
	 * @param string $slug Plugin slug.
	 */
	public static function schedule( string $slug ): void {
		$state = self::state( $slug );
		if ( $state && ! self::same_site( $slug, $state ) ) {
			// Never revoke the original site's token from its clone.
			delete_option( self::option( $slug ) );
			wp_clear_scheduled_hook( self::hook( $slug ) );
			return;
		}
		if ( wp_get_environment_type() !== 'production' || ( empty( $state['enabled'] ) && empty( $state['pending_delete'] ) ) ) {
			wp_clear_scheduled_hook( self::hook( $slug ) );
			return;
		}
		$event = wp_get_scheduled_event( self::hook( $slug ) );
		if ( empty( $state['enabled'] ) ) {
			// Withdrawn after a prior opt-in: no recurring job exists without consent.
			// One single event sends only the deletion request (it is queued again
			// on a later load only if that request has not gone through yet).
			if ( $event && false !== $event->schedule ) {
				wp_clear_scheduled_hook( self::hook( $slug ) );
				$event = false;
			}
			if ( ! $event ) {
				wp_schedule_single_event( time() + 300, self::hook( $slug ) );
			}
			return;
		}
		if ( ! $event ) {
			wp_schedule_event( time() + 300, 'daily', self::hook( $slug ) );
		}
	}

	/**
	 * Store the choice before any network request. Re-enabling uses a new token.
	 *
	 * @param string $slug Plugin slug.
	 * @param string $version Plugin version.
	 * @param bool   $enabled Explicit administrator choice.
	 */
	public static function set_consent( string $slug, string $version, bool $enabled ): void {
		self::schedule( $slug );
		$state = self::state( $slug );
		if ( $enabled ) {
			// Finish a pending withdrawal before creating a new identity.
			if ( ! empty( $state['pending_delete'] ) ) {
				self::send( $slug, $version );
				if ( ! empty( self::state( $slug )['pending_delete'] ) ) {
					return;
				}
			}
			if ( empty( $state['enabled'] ) ) {
				update_option(
					self::option( $slug ),
					array(
						'enabled'   => true,
						'token'     => bin2hex( random_bytes( 32 ) ),
						'site_hash' => self::site_hash(),
					),
					false
				);
			}
		} elseif ( ! empty( $state['token'] ) ) {
			$state['enabled']        = false;
			$state['pending_delete'] = true;
			update_option( self::option( $slug ), $state, false );
			self::send( $slug, $version );
		}
		self::schedule( $slug );
	}

	/**
	 * Only opted-in production sites send heartbeats; disabled sites can only withdraw.
	 *
	 * @param string $slug Plugin slug.
	 * @param string $version Plugin version.
	 */
	public static function send( string $slug, string $version ): void {
		$state = self::state( $slug );
		if ( empty( $state['token'] ) || ! self::same_site( $slug, $state ) || wp_get_environment_type() !== 'production' ) {
			return;
		}
		$revoke = ! empty( $state['pending_delete'] );
		if ( ! $revoke && empty( $state['enabled'] ) ) {
			return;
		}
		$body = array(
			'plugin' => $slug,
			'token'  => $state['token'],
		);
		if ( ! $revoke ) {
			$body['consent'] = true;
			$body['version'] = $version;
		}
		$response = wp_safe_remote_request(
			self::ENDPOINT,
			array(
				'method'              => $revoke ? 'DELETE' : 'POST',
				'timeout'             => 3,
				'redirection'         => 0,
				'user-agent'          => 'Fennec-Usage/1',
				'headers'             => array( 'Content-Type' => 'application/json' ),
				'body'                => wp_json_encode( $body ),
				'limit_response_size' => 1024,
			)
		);
		if ( ! is_wp_error( $response ) && 204 === wp_remote_retrieve_response_code( $response ) && $revoke
			&& ( self::state( $slug )['token'] ?? '' ) === $state['token'] && ! empty( self::state( $slug )['pending_delete'] ) ) {
			delete_option( self::option( $slug ) );
			wp_clear_scheduled_hook( self::hook( $slug ) );
		}
	}

	/**
	 * Deactivation stops reporting; failed withdrawal ages out server-side.
	 *
	 * @param string $slug Plugin slug.
	 * @param bool   $network Network-wide deactivation.
	 */
	public static function deactivate( string $slug, bool $network = false ): void {
		if ( $network && is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::deactivate( $slug );
				restore_current_blog();
			}
			return;
		}
		self::set_consent( $slug, '0.0.0', false );
		wp_clear_scheduled_hook( self::hook( $slug ) );
	}
}
