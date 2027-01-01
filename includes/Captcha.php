<?php
/**
 * CAPTCHA providers: Cloudflare Turnstile, hCaptcha, Google reCAPTCHA v3.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Off until an admin picks a provider and enters keys (Fennec Forms → Settings).
 * Then every form shows the widget unless the form opts out, and submissions
 * are verified server-side with the provider before anything is stored.
 */
final class Captcha {

	public const OPTION = 'fennec_forms_settings';

	/**
	 * Provider definitions.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function providers(): array {
		return array(
			'turnstile' => array(
				'label'    => 'Cloudflare Turnstile',
				'script'   => 'https://challenges.cloudflare.com/turnstile/v0/api.js', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- remote script by design: Cloudflare requires the Turnstile widget script to load from its own host (it cannot be bundled). Loaded only after the site owner picks Turnstile and enters keys; disclosed under External services.
				'class'    => 'cf-turnstile',
				'response' => 'cf-turnstile-response',
				'verify'   => 'https://challenges.cloudflare.com/turnstile/v0/siteverify', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- not an asset: Turnstile's server-side siteverify API, called with wp_safe_remote_post(); Plugin Check flags any cloudflare.com URL. Disclosed under External services.
			),
			'hcaptcha'  => array(
				'label'    => 'hCaptcha',
				'script'   => 'https://js.hcaptcha.com/1/api.js',
				'class'    => 'h-captcha',
				'response' => 'h-captcha-response',
				'verify'   => 'https://api.hcaptcha.com/siteverify',
			),
			'recaptcha' => array(
				'label'    => 'Google reCAPTCHA v3',
				'script'   => 'https://www.google.com/recaptcha/api.js',
				'class'    => '',
				'response' => 'g-recaptcha-response',
				'verify'   => 'https://www.google.com/recaptcha/api/siteverify',
			),
		);
	}

	/**
	 * @return array{provider: string, site_key: string, secret_key: string, min_score: float}
	 */
	public static function settings(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'provider'   => isset( self::providers()[ $stored['captcha_provider'] ?? '' ] ) ? (string) $stored['captcha_provider'] : '',
			'site_key'   => (string) ( $stored['captcha_site_key'] ?? '' ),
			'secret_key' => (string) ( $stored['captcha_secret_key'] ?? '' ),
			'min_score'  => isset( $stored['captcha_min_score'] ) ? (float) $stored['captcha_min_score'] : 0.5,
		);
	}

	/**
	 * POST key that carries the configured provider's response token ('' when off).
	 */
	public static function response_key(): string {
		$provider = self::settings()['provider'];
		return '' !== $provider ? (string) self::providers()[ $provider ]['response'] : '';
	}

	/**
	 * Whether a form should show and verify a CAPTCHA.
	 *
	 * @param array<string, mixed> $form Form.
	 */
	public static function enabled_for( array $form ): bool {
		$settings = self::settings();
		return '' !== $settings['provider'] && '' !== $settings['site_key'] && '' !== $settings['secret_key']
			&& ! empty( $form['settings']['captcha'] ?? true );
	}

	/**
	 * Widget markup (and script) for a form.
	 *
	 * @param array<string, mixed> $form Form.
	 */
	public static function render( array $form ): string {
		if ( ! self::enabled_for( $form ) ) {
			return '';
		}
		$settings = self::settings();
		$provider = self::providers()[ $settings['provider'] ];

		if ( 'recaptcha' === $settings['provider'] ) {
			// v3 is invisible: fetch a token on submit (assets/js/captcha.js).
			// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- remote provider script: the provider versions it; a ?ver= of this plugin's version would be meaningless.
			wp_enqueue_script( 'fennec-forms-recaptcha', add_query_arg( 'render', rawurlencode( $settings['site_key'] ), $provider['script'] ), array(), null, true );
			wp_enqueue_script( 'fennec-forms-captcha', FENNEC_FORMS_URL . 'assets/js/captcha.js', array( 'fennec-forms-recaptcha' ), FENNEC_FORMS_VERSION, true );
			return sprintf( '<input type="hidden" name="g-recaptcha-response" value="" data-fennec-recaptcha="%s">', esc_attr( $settings['site_key'] ) );
		}

		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- remote provider script: the provider versions it; a ?ver= of this plugin's version would be meaningless.
		wp_enqueue_script( 'fennec-forms-captcha-' . $settings['provider'], $provider['script'], array(), null, array( 'strategy' => 'defer' ) );
		return sprintf( '<div class="fennec-form__captcha %s" data-sitekey="%s"></div>', esc_attr( $provider['class'] ), esc_attr( $settings['site_key'] ) );
	}

	/**
	 * Verify the submitted token. Returns an error message, or null when OK.
	 *
	 * @param array<string, mixed> $form  Form.
	 * @param string               $token The provider's response token (sanitized by the caller).
	 * @param string               $ip    Client IP.
	 */
	public static function verify( array $form, string $token, string $ip ): ?string {
		if ( ! self::enabled_for( $form ) ) {
			return null;
		}
		$settings = self::settings();
		$provider = self::providers()[ $settings['provider'] ];
		$token    = trim( $token );
		$failed   = __( 'Please complete the verification and try again.', 'fennec-forms' );
		if ( '' === $token ) {
			return $failed;
		}

		$response = wp_safe_remote_post(
			$provider['verify'],
			array(
				'timeout' => 10,
				'body'    => array_filter(
					array(
						'secret'   => $settings['secret_key'],
						'response' => $token,
						'remoteip' => $ip,
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			// Provider unreachable: fail closed, but say so (spam protection must not silently disappear).
			return __( 'Verification service is unavailable. Please try again in a moment.', 'fennec-forms' );
		}
		$result = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return self::passed( is_array( $result ) ? $result : array(), $settings ) ? null : $failed;
	}

	/**
	 * Interpret a siteverify response (pure, for tests).
	 *
	 * @param array<string, mixed> $result   Decoded response.
	 * @param array<string, mixed> $settings Settings.
	 */
	public static function passed( array $result, array $settings ): bool {
		if ( empty( $result['success'] ) ) {
			return false;
		}
		if ( 'recaptcha' === ( $settings['provider'] ?? '' ) ) {
			// v3 always returns a score; without one (v2 keys) there is nothing to check.
			return isset( $result['score'] ) && (float) $result['score'] >= (float) ( $settings['min_score'] ?? 0.5 );
		}
		return true;
	}
}
