<?php
/**
 * Payment settings (Fennec Forms -> Settings -> Payments).
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Payments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Forms\Plugin;
use Fennec\Toolkit\Audit_Log;
use Fennec\Toolkit\Stripe\Client;

/**
 * The site owner's own Stripe keys. Payments go straight to their Stripe
 * account: no Stripe Connect, no platform or application fee.
 */
final class Settings {

	public const OPTION = 'fennec_forms_payments';

	private const SECRET_KEYS = array( 'test_secret', 'test_webhook_secret', 'live_secret', 'live_webhook_secret' );

	/**
	 * Nonce action and field of the Payments section (verified by save() itself).
	 */
	public const NONCE_ACTION = 'fennec_forms_save_payments';

	/**
	 * Nonce field name.
	 */
	public const NONCE_FIELD = '_fennec_payments_nonce';

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		add_action( 'fennec_forms_settings_sections', array( self::class, 'render' ) );
		add_action( 'fennec_forms_settings_saved', array( self::class, 'save' ) );
	}

	/**
	 * @return array<string, string>
	 */
	public static function defaults(): array {
		return array(
			'mode'                => 'test',
			'currency'            => 'usd',
			'test_secret'         => '',
			'test_webhook_secret' => '',
			'live_secret'         => '',
			'live_webhook_secret' => '',
		);
	}

	/**
	 * @return array<string, string>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? array_map( 'strval', $stored ) : array() );
	}

	/**
	 * @param string $key Setting.
	 */
	public static function get( string $key ): string {
		return (string) ( self::all()[ $key ] ?? '' );
	}

	/**
	 * Current mode: test or live.
	 */
	public static function mode(): string {
		return 'live' === self::get( 'mode' ) ? 'live' : 'test';
	}

	/**
	 * Lower-case ISO currency code.
	 */
	public static function currency(): string {
		$currency = strtolower( self::get( 'currency' ) );
		return isset( Money::CURRENCIES[ $currency ] ) ? $currency : 'usd';
	}

	/**
	 * Whether a secret key is set for a mode (default: current mode).
	 *
	 * @param string $mode test|live.
	 */
	public static function is_configured( string $mode = '' ): bool {
		$mode = '' === $mode ? self::mode() : $mode;
		return '' !== self::get( $mode . '_secret' );
	}

	/**
	 * Where Stripe sends events.
	 */
	public static function webhook_url(): string {
		return rest_url( Stripe_Gateway::ROUTE_NAMESPACE . Stripe_Gateway::ROUTE );
	}

	/**
	 * Settings section inside the Fennec Forms settings form.
	 */
	public static function render(): void {
		$settings = self::all();
		$mode     = self::mode();

		echo '<h2 id="payments">' . esc_html__( 'Payments', 'fennec-forms' ) . '</h2>';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false );
		$rejected = get_transient( 'fennec_forms_payments_rejected_' . get_current_user_id() );
		if ( is_array( $rejected ) && array() !== $rejected ) {
			delete_transient( 'fennec_forms_payments_rejected_' . get_current_user_id() );
			printf(
				'<div class="notice notice-warning inline"><p>%s <code>%s</code></p></div>',
				esc_html__( 'These keys were not saved because they are not the expected kind of Stripe key for their mode (check test vs live):', 'fennec-forms' ),
				esc_html( implode( ', ', array_map( 'strval', $rejected ) ) )
			);
		}
		echo '<p>' . esc_html__( 'Take payments with Stripe Checkout. Money goes straight to your own Stripe account: Fennec takes no fee and card details never touch your site.', 'fennec-forms' ) . '</p>';

		if ( self::is_configured() && '' === $settings[ $mode . '_webhook_secret' ] ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s</p></div>',
				esc_html( 'live' === $mode ? __( 'Almost connected (live mode): real cards are charged, but the webhook signing secret is missing. Until you add it, a payment is confirmed only when the visitor returns to this site, or by a check one hour and one day later. Refunds made in Stripe are not recorded.', 'fennec-forms' ) : __( 'Almost connected (test mode): the webhook signing secret is missing. Until you add it, a payment is confirmed only when the visitor returns to this site, or by a check one hour and one day later. Refunds made in Stripe are not recorded.', 'fennec-forms' ) )
			);
		} elseif ( self::is_configured() ) {
			printf(
				'<p class="fennec-payments-status fennec-payments-status--ok"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> %s</p>',
				esc_html( 'live' === $mode ? __( 'Connected (live mode) — real cards are charged.', 'fennec-forms' ) : __( 'Connected (test mode) — use Stripe test cards.', 'fennec-forms' ) )
			);
		} else {
			echo '<p class="fennec-payments-status">' . esc_html__( 'Not connected. Add your Stripe API keys below to start taking payments.', 'fennec-forms' ) . '</p>';
		}

		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">%s</th><td><fieldset><label><input type="radio" name="fennec_payments[mode]" value="test"%s> %s</label><br><label><input type="radio" name="fennec_payments[mode]" value="live"%s> %s</label></fieldset></td></tr>',
			esc_html__( 'Mode', 'fennec-forms' ),
			checked( 'test', $mode, false ),
			esc_html__( 'Test — no real money moves', 'fennec-forms' ),
			checked( 'live', $mode, false ),
			esc_html__( 'Live', 'fennec-forms' )
		);
		echo '<tr><th scope="row"><label for="fennec-payments-currency">' . esc_html__( 'Currency', 'fennec-forms' ) . '</label></th><td><select id="fennec-payments-currency" name="fennec_payments[currency]">';
		foreach ( Money::CURRENCIES as $code => $currency ) {
			printf( '<option value="%s"%s>%s — %s</option>', esc_attr( $code ), selected( self::currency(), $code, false ), esc_html( strtoupper( $code ) ), esc_html( Money::label( (string) $code ) ) );
		}
		echo '</select></td></tr>';

		foreach ( array(
			'test' => __( 'Test keys', 'fennec-forms' ),
			'live' => __( 'Live keys', 'fennec-forms' ),
		) as $key_mode => $heading ) {
			printf( '<tr><th scope="row" colspan="2" class="fennec-payments-keys-heading">%s</th></tr>', esc_html( $heading ) );
			self::key_row( $key_mode . '_secret', __( 'Secret key', 'fennec-forms' ), $settings, 'sk_' . $key_mode . '_… / rk_' . $key_mode . '_…' );
			self::key_row( $key_mode . '_webhook_secret', __( 'Webhook signing secret', 'fennec-forms' ), $settings, 'whsec_…' );
		}

		printf(
			'<tr><th scope="row">%s</th><td><code class="fennec-copy">%s</code><p class="description">%s</p><p class="description"><code>%s</code></p></td></tr>',
			esc_html__( 'Webhook endpoint', 'fennec-forms' ),
			esc_html( self::webhook_url() ),
			esc_html__( 'In Stripe → Developers → Webhooks, add this URL and send these events, then paste the endpoint\'s signing secret above:', 'fennec-forms' ),
			esc_html( implode( ', ', Stripe_Gateway::events() ) )
		);
		echo '</tbody></table>';
	}

	/**
	 * @param string                $key         Setting key.
	 * @param string                $label       Label.
	 * @param array<string, string> $settings    Current settings.
	 * @param string                $placeholder Placeholder.
	 */
	private static function key_row( string $key, string $label, array $settings, string $placeholder ): void {
		$secret = in_array( $key, self::SECRET_KEYS, true );
		$saved  = '' !== $settings[ $key ];
		printf(
			'<tr><th scope="row"><label for="fennec-payments-%1$s">%2$s</label></th><td><input type="%3$s" id="fennec-payments-%1$s" name="fennec_payments[%1$s]" value="%4$s" class="regular-text code" autocomplete="off" placeholder="%5$s">%6$s</td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $secret ? 'password' : 'text' ),
			esc_attr( $secret ? '' : $settings[ $key ] ),
			esc_attr( $secret && $saved ? __( 'Saved — leave blank to keep', 'fennec-forms' ) : $placeholder ),
			wp_kses(
				$secret && $saved ? sprintf( ' <label class="fennec-payments-clear"><input type="checkbox" name="fennec_payments[clear_%s]" value="1"> %s</label>', esc_attr( $key ), esc_html__( 'Remove', 'fennec-forms' ) ) : '',
				array(
					'label' => array( 'class' => array() ),
					'input' => array(
						'type'  => array(),
						'name'  => array(),
						'value' => array(),
					),
				)
			)
		);
	}

	/**
	 * Save the section (hooked to `fennec_forms_settings_saved`, which runs only
	 * after Admin_Actions::save_settings() has verified its own nonce and
	 * capability). Runs when the Payments section was posted, and then verifies
	 * the section's own nonce and the plugin capability, stopping the request
	 * with a 403 if either fails, before reading any input.
	 */
	public static function save(): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}
		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'fennec-forms' ), 403 );
		}
		$raw = isset( $_POST['fennec_payments'] ) && is_array( $_POST['fennec_payments'] ) ? map_deep( wp_unslash( $_POST['fennec_payments'] ), 'sanitize_text_field' ) : null;
		if ( null === $raw ) {
			return;
		}
		$result = self::sanitize( $raw, self::all() );
		update_option( self::OPTION, $result['settings'], false );
		if ( array() !== $result['rejected'] ) {
			// Only the setting names are kept, never the submitted values.
			set_transient( 'fennec_forms_payments_rejected_' . get_current_user_id(), array_values( array_map( 'sanitize_key', $result['rejected'] ) ), MINUTE_IN_SECONDS );
		}
		Audit_Log::record(
			FENNEC_FORMS_SLUG,
			'save-payment-settings',
			array(
				'mode'       => $result['settings']['mode'],
				'currency'   => $result['settings']['currency'],
				'configured' => '' !== $result['settings'][ $result['settings']['mode'] . '_secret' ],
			),
			'executed'
		);
	}

	/**
	 * Pure: validate submitted settings against the stored ones.
	 * Secrets left blank keep their stored value; keys of the wrong kind are refused.
	 *
	 * @param array<string, mixed>  $raw     Sanitized text input.
	 * @param array<string, string> $current Stored settings.
	 * @return array{settings: array<string, string>, rejected: list<string>}
	 */
	public static function sanitize( array $raw, array $current ): array {
		$out      = array_merge( self::defaults(), $current );
		$rejected = array();

		$out['mode']     = 'live' === ( $raw['mode'] ?? '' ) ? 'live' : 'test';
		$currency        = strtolower( (string) ( $raw['currency'] ?? '' ) );
		$out['currency'] = isset( Money::CURRENCIES[ $currency ] ) ? $currency : 'usd';

		foreach ( array( 'test', 'live' ) as $mode ) {
			foreach ( array(
				'secret'         => 'secret',
				'webhook_secret' => 'webhook',
			) as $suffix => $kind ) {
				$key   = $mode . '_' . $suffix;
				$value = trim( (string) ( $raw[ $key ] ?? '' ) );
				if ( ! empty( $raw[ 'clear_' . $key ] ) ) {
					$out[ $key ] = '';
					continue;
				}
				if ( '' === $value ) {
					continue; // Blank secret: keep the stored one.
				}
				if ( Client::key_matches( $value, $kind, $mode ) ) {
					$out[ $key ] = $value;
				} else {
					$rejected[] = $key;
				}
			}
		}

		return array(
			'settings' => $out,
			'rejected' => $rejected,
		);
	}
}
