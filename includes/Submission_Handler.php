<?php
/**
 * Front-end submission processing.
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
 * Handles POSTs to the page the form is on (PRG on success).
 *
 * Every form carries a standard WordPress nonce (fennec_nonce, action
 * NONCE_ACTION). It is verified before anything else is read, and a request
 * that fails it is always refused. Pages can sit in a full-page cache for longer
 * than a nonce lives, so front.js fetches a fresh one when the visitor starts
 * filling in the form (see send_nonce()).
 *
 * Spam checks come after that: a honeypot, a signed render time (fennec_ts +
 * fennec_sig) that refuses forms sent within MIN_SECONDS, and a limit per IP
 * address.
 */
final class Submission_Handler {

	public const MIN_SECONDS = 2;

	/**
	 * Submissions accepted per IP address in RATE_WINDOW, unless the site sets another number.
	 */
	public const RATE_LIMIT = 10;

	/**
	 * Length of the rate limit window, in seconds.
	 */
	public const RATE_WINDOW = 10 * MINUTE_IN_SECONDS;

	/**
	 * Option: when a submission was last refused by the rate limit (Unix time, shown in Settings).
	 */
	public const RATE_LIMITED_OPTION = 'fennec_forms_rate_limited_at';

	/**
	 * Nonce action of the public form.
	 */
	public const NONCE_ACTION = 'fennec_forms_submit';

	/**
	 * Public AJAX action that hands a visitor a fresh NONCE_ACTION nonce.
	 */
	public const NONCE_AJAX = 'fennec_forms_nonce';

	/**
	 * Nonce action of the confirmation / payment-return URLs (query arg _fennec_nonce).
	 */
	public const RETURN_NONCE_ACTION = 'fennec_forms_return';

	/**
	 * Per-request validation state for re-rendering with errors.
	 *
	 * @var array<int, array{errors: array<string, string>, values: array<string, mixed>}>
	 */
	private static array $state = array();

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_handle' ), 1 );
		add_action( 'wp_ajax_' . self::NONCE_AJAX, array( self::class, 'send_nonce' ) );
		add_action( 'wp_ajax_nopriv_' . self::NONCE_AJAX, array( self::class, 'send_nonce' ) );
	}

	/**
	 * Give the current visitor a fresh form nonce, for pages served from a cache.
	 * The same value is printed in every form; no input is read and nothing changes.
	 */
	public static function send_nonce(): void {
		nocache_headers();
		wp_send_json_success( wp_create_nonce( self::NONCE_ACTION ) );
	}

	/**
	 * @param int $form_id Form ID.
	 * @return array{errors: array<string, string>, values: array<string, mixed>}
	 */
	public static function state( int $form_id ): array {
		return self::$state[ $form_id ] ?? array(
			'errors' => array(),
			'values' => array(),
		);
	}

	/**
	 * @param int $form_id   Form ID.
	 * @param int $timestamp Render time.
	 */
	public static function sign( int $form_id, int $timestamp ): string {
		return hash_hmac( 'sha256', $form_id . '|' . $timestamp, wp_salt( 'nonce' ) );
	}

	/**
	 * Data of the entry-submitted event (also rebuilt by Webhooks from the
	 * stored entry, so both must come from here).
	 *
	 * @param array<string, mixed> $form       Form.
	 * @param int                  $entry_id   Entry ID.
	 * @param array<string, mixed> $values     Sanitized values.
	 * @param string               $created_at ISO 8601 (UTC).
	 * @return array<string, mixed>
	 */
	public static function entry_event_data( array $form, int $entry_id, array $values, string $created_at ): array {
		$labels = array();
		foreach ( (array) $form['fields'] as $field ) {
			if ( array_key_exists( $field['key'], $values ) ) {
				$labels[ $field['key'] ] = $field['label'];
			}
		}
		return array(
			'form'   => array(
				'id'    => (int) $form['id'],
				'title' => $form['title'],
			),
			'entry'  => array(
				'id'         => $entry_id,
				'created_at' => $created_at,
			),
			'values' => self::public_values( $values ),
			'labels' => $labels,
		);
	}

	/**
	 * Values as other systems may see them: an uploaded file keeps its name, size
	 * and type, but not where it is stored on this server.
	 *
	 * @param array<string, mixed> $values Entry values.
	 * @return array<string, mixed>
	 */
	public static function public_values( array $values ): array {
		foreach ( $values as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			foreach ( $value as $index => $item ) {
				if ( is_array( $item ) && isset( $item['file'], $item['name'] ) ) {
					unset( $values[ $key ][ $index ]['file'] );
				}
			}
		}
		return $values;
	}

	/**
	 * Process a submission if this request carries one.
	 */
	public static function maybe_handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'post' !== $method || ! isset( $_POST['fennec_form_id'] ) ) {
			return;
		}
		$form_id = absint( $_POST['fennec_form_id'] );
		if ( 0 === $form_id ) {
			return;
		}
		if ( ! wp_verify_nonce( isset( $_POST['fennec_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['fennec_nonce'] ) ) : '', self::NONCE_ACTION ) ) {
			self::$state[ $form_id ] = array(
				'errors' => array( '_form' => __( 'Your answers were not sent because this page had been open for too long. Please fill in the form and submit it again.', 'fennec-forms' ) ),
				'values' => array(),
			);
			return;
		}

		$form = Forms_Repository::find( $form_id );
		if ( ! $form || 'publish' !== $form['status'] || ! Renderer::can_view( $form ) ) {
			return;
		}

		// Spam checks: an empty honeypot, and a render time this site signed at least MIN_SECONDS ago.
		$timestamp = isset( $_POST['fennec_ts'] ) ? absint( $_POST['fennec_ts'] ) : 0;
		$signature = isset( $_POST['fennec_sig'] ) ? sanitize_text_field( wp_unslash( $_POST['fennec_sig'] ) ) : '';
		$sig_ok    = hash_equals( self::sign( $form_id, $timestamp ), $signature );
		$honeypot  = isset( $_POST['fennec_hp'] ) ? sanitize_text_field( wp_unslash( $_POST['fennec_hp'] ) ) : '';
		if ( '' !== $honeypot || ! $sig_ok || time() - $timestamp < self::MIN_SECONDS ) {
			// Look successful so bots get no signal; store nothing.
			self::redirect_success( $form_id );
		}

		// Sanitized at read; each field type then validates its own value.
		$submitted = isset( $_POST['fennec_f'] ) && is_array( $_POST['fennec_f'] ) ? map_deep( wp_unslash( $_POST['fennec_f'] ), 'sanitize_textarea_field' ) : array();

		foreach ( $form['fields'] as $field ) {
			$key = (string) $field['key'];
			if ( Fields::type( $field )->needs_multipart() ) {
				// Files come only from $_FILES below, never from posted text.
				unset( $submitted[ $key ] );
			} elseif ( 'url' === $field['type'] && isset( $_POST['fennec_f'][ $key ] ) && is_string( $_POST['fennec_f'][ $key ] ) ) {
				// A web address takes the URL sanitizer: the text sanitizer drops "%20".
				$address = sanitize_url( wp_strip_all_tags( wp_unslash( $_POST['fennec_f'][ $key ] ) ), array( 'https', 'http' ) );
				// Text that is not a usable address stays as read above, so validation can say so.
				if ( '' !== $address ) {
					$submitted[ $key ] = $address;
				}
			}
		}

		// File fields: PHP's nested $_FILES layout, each part sanitized as it is read.
		// Uploads::from_request() groups them per field and keeps a tmp_name only when
		// is_uploaded_file() confirms that PHP stored it for this request.
		$files = array();
		if ( isset( $_FILES['fennec_f'] ) && is_array( $_FILES['fennec_f'] ) ) {
			$files = Uploads::from_request(
				array(
					'name'     => isset( $_FILES['fennec_f']['name'] ) ? map_deep( wp_unslash( $_FILES['fennec_f']['name'] ), 'sanitize_file_name' ) : array(),
					'type'     => isset( $_FILES['fennec_f']['type'] ) ? map_deep( wp_unslash( $_FILES['fennec_f']['type'] ), 'sanitize_mime_type' ) : array(),
					'tmp_name' => isset( $_FILES['fennec_f']['tmp_name'] ) ? map_deep( $_FILES['fennec_f']['tmp_name'], 'sanitize_text_field' ) : array(),
					'error'    => isset( $_FILES['fennec_f']['error'] ) ? map_deep( wp_unslash( $_FILES['fennec_f']['error'] ), 'absint' ) : array(),
					'size'     => isset( $_FILES['fennec_f']['size'] ) ? map_deep( wp_unslash( $_FILES['fennec_f']['size'] ), 'absint' ) : array(),
				)
			);
		}
		$captcha_key   = Captcha::response_key();
		$captcha_token = '' !== $captcha_key && isset( $_POST[ $captcha_key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $captcha_key ] ) ) : '';

		// Sanitized at read, then validated as an IP address ('' when it is not one).
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = false !== rest_is_ip_address( $ip ) ? $ip : '';
		if ( self::rate_limited( $ip ) ) {
			update_option( self::RATE_LIMITED_OPTION, time(), false );
			self::$state[ $form_id ] = array(
				'errors' => array( '_form' => __( 'Too many submissions. Please wait a few minutes and try again.', 'fennec-forms' ) ),
				'values' => self::redisplay_values( $form, $submitted ),
			);
			return;
		}

		$captcha = Captcha::verify( $form, $captcha_token, $ip );
		if ( null !== $captcha ) {
			self::$state[ $form_id ] = array(
				'errors' => array( '_form' => $captcha ),
				'values' => self::redisplay_values( $form, $submitted ),
			);
			return;
		}

		// Union, not array_merge(): a field key can be a number ("2024"), which array_merge() would renumber.
		$submitted = $files + $submitted;
		$result    = Fields::validate_submission( $form['fields'], $submitted );
		if ( array() === $result['errors'] ) {
			/**
			 * Refuse a valid submission before anything is stored.
			 *
			 * @param string|null          $error  Message for the visitor, null to accept.
			 * @param array<string, mixed> $form   Form.
			 * @param array<string, mixed> $values Values.
			 */
			$refused = apply_filters( 'fennec_forms_submission_error', null, $form, $result['values'] );
			if ( is_string( $refused ) && '' !== $refused ) {
				$result['errors']['_form'] = $refused;
			}
		}
		if ( array() === $result['errors'] ) {
			$result = Uploads::store( $form, $result['values'] );
		}
		if ( array() !== $result['errors'] ) {
			self::$state[ $form_id ] = $result;
			return;
		}

		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$entry_id   = Entries_Repository::create( $form_id, $result['values'], $ip, $user_agent );
		if ( ! $entry_id ) {
			self::$state[ $form_id ] = array(
				'errors' => array( '_form' => __( 'Your submission could not be saved. Please try again.', 'fennec-forms' ) ),
				'values' => $result['values'],
			);
			return;
		}
		self::count_accepted( $ip );

		/**
		 * Whether to send notification emails now (Payments holds them until the payment is confirmed).
		 *
		 * @param bool                 $send     Default true.
		 * @param array<string, mixed> $form     Form.
		 * @param array<string, mixed> $values   Sanitized values.
		 * @param int                  $entry_id Entry ID.
		 */
		if ( apply_filters( 'fennec_forms_send_notifications', true, $form, $result['values'], $entry_id ) ) {
			Notifications::send( $form, $result['values'], $entry_id );
		}

		/**
		 * Fires after an entry is stored and notifications are sent.
		 *
		 * @param int                  $entry_id Entry ID.
		 * @param array<string, mixed> $form     Form.
		 * @param array<string, mixed> $values   Sanitized values.
		 */
		do_action( 'fennec_forms_after_submission', $entry_id, $form, $result['values'] );

		Events::emit( 'fennec-forms/entry-submitted', self::entry_event_data( $form, $entry_id, $result['values'], gmdate( 'c' ) ) );

		/**
		 * Take over the response after the entry is stored (e.g. send the visitor to a payment page).
		 *
		 * @param string|\WP_Error|null $response Null to show the normal confirmation, an absolute URL to redirect to, or an error to show on the form.
		 * @param array<string, mixed>  $form     Form.
		 * @param array<string, mixed>  $values   Sanitized values.
		 * @param int                   $entry_id Entry ID.
		 */
		$response = apply_filters( 'fennec_forms_submission_response', null, $form, $result['values'], $entry_id );
		if ( is_wp_error( $response ) ) {
			self::$state[ $form_id ] = array(
				'errors' => array( '_form' => $response->get_error_message() ),
				'values' => $result['values'],
			);
			return;
		}
		if ( is_string( $response ) && '' !== $response ) {
			$host = (string) wp_parse_url( $response, PHP_URL_HOST );
			add_filter( 'allowed_redirect_hosts', static fn( array $hosts ): array => array_merge( $hosts, array( $host ) ) );
			wp_safe_redirect( $response, 303 );
			exit;
		}

		self::redirect_success( $form_id, $form, $result['values'], $entry_id );
	}

	/**
	 * Show a form again with earlier answers (e.g. after a cancelled payment).
	 *
	 * @param int                  $form_id Form ID.
	 * @param array<string, mixed> $values  Values keyed by field key.
	 */
	public static function restore( int $form_id, array $values ): void {
		self::$state[ $form_id ] = array(
			'errors' => array(),
			'values' => $values,
		);
	}

	/**
	 * Values to show again when a submission is refused before validation
	 * (rate limit, CAPTCHA): only what each field type accepts, never raw input.
	 *
	 * @param array<string, mixed> $form      Form.
	 * @param array<mixed>         $submitted Sanitized input keyed by field key.
	 * @return array<string, mixed>
	 */
	private static function redisplay_values( array $form, array $submitted ): array {
		$fields = array_values( array_filter( $form['fields'], static fn( array $field ): bool => ! Fields::type( $field )->needs_multipart() ) );
		return Fields::validate_submission( $fields, $submitted )['values'];
	}

	/**
	 * Submissions accepted per IP address in RATE_WINDOW.
	 */
	public static function rate_limit(): int {
		$stored = get_option( Captcha::OPTION, array() );
		$limit  = is_array( $stored ) && ! empty( $stored['rate_limit'] ) ? absint( $stored['rate_limit'] ) : self::RATE_LIMIT;
		/**
		 * Max submissions per IP address per 10 minutes (requests without a valid IP share one count).
		 *
		 * @param int $limit The number from Settings; default 10.
		 */
		return (int) apply_filters( 'fennec_forms_rate_limit', $limit );
	}

	/**
	 * Whether this address must wait: it reached the limit of accepted
	 * submissions, or sent far more attempts than anyone fixing a mistake would.
	 *
	 * @param string $ip Client IP.
	 */
	private static function rate_limited( string $ip ): bool {
		$limit    = self::rate_limit();
		$accepted = self::window( get_transient( self::rate_key( 'ok', $ip ) ), time() );
		if ( $accepted['count'] >= $limit ) {
			return true;
		}
		return self::bump( self::rate_key( 'try', $ip ) ) > max( 60, min( $limit, 10000 ) * 6 );
	}

	/**
	 * Count a stored submission towards the limit.
	 *
	 * @param string $ip Client IP.
	 */
	private static function count_accepted( string $ip ): void {
		self::bump( self::rate_key( 'ok', $ip ) );
	}

	/**
	 * @param string $kind ok|try.
	 * @param string $ip   Client IP.
	 */
	private static function rate_key( string $kind, string $ip ): string {
		return 'fennec_forms_rl_' . $kind . '_' . md5( Entries_Repository::hash_ip( $ip ) );
	}

	/**
	 * Add one to a counter and return the new count. The window starts with the
	 * first request and is not extended by later ones.
	 *
	 * @param string $key Transient name.
	 */
	private static function bump( string $key ): int {
		$now    = time();
		$window = self::window( get_transient( $key ), $now );
		++$window['count'];
		set_transient( $key, $window, max( 1, $window['start'] + self::RATE_WINDOW - $now ) );
		return $window['count'];
	}

	/**
	 * Pure: the counter to continue with, or a new one when the window is over.
	 *
	 * @param mixed $stored Stored counter.
	 * @param int   $now    Unix time.
	 * @return array{start: int, count: int}
	 */
	public static function window( $stored, int $now ): array {
		if ( is_array( $stored ) && isset( $stored['start'], $stored['count'] ) && $now - (int) $stored['start'] < self::RATE_WINDOW && (int) $stored['start'] <= $now ) {
			return array(
				'start' => (int) $stored['start'],
				'count' => (int) $stored['count'],
			);
		}
		return array(
			'start' => $now,
			'count' => 0,
		);
	}

	/**
	 * Whether a redirect setting is a site path or an absolute http(s) URL whose
	 * host is written out. Merge tags are fine after the host, never in it: a
	 * visitor's answer must not choose the site they are sent to.
	 *
	 * @param string $url Redirect setting, before merge tags are filled.
	 */
	public static function is_redirect( string $url ): bool {
		return 1 === preg_match( '~^(?:https?://[^\s/?#{}]+(?:[/?#]\S*)?|/\S*)$~i', $url );
	}

	/**
	 * The redirect confirmation URL with its merge tags filled, or ''.
	 *
	 * @param string               $url      Redirect setting.
	 * @param array<string, mixed> $form     Form.
	 * @param array<string, mixed> $values   Values.
	 * @param int                  $entry_id Entry ID.
	 */
	public static function redirect_target( string $url, array $form, array $values, int $entry_id ): string {
		if ( ! self::is_redirect( $url ) ) {
			return '';
		}
		$target = Merge_Tags::replace( $url, $form, $values, $entry_id, 'url' );
		return esc_url_raw( 0 === strpos( $target, '/' ) ? home_url( $target ) : $target, array( 'http', 'https' ) );
	}

	/**
	 * Post/Redirect/Get to the confirmation: the form's redirect URL, or back to
	 * this page with a short-lived entry token for the success message.
	 * Bots get the same response with no entry.
	 *
	 * @param int                  $form_id  Form ID.
	 * @param array<string, mixed> $form     Form (empty for bots).
	 * @param array<string, mixed> $values   Values.
	 * @param int                  $entry_id Entry ID (0 for bots).
	 * @return never
	 */
	private static function redirect_success( int $form_id, array $form = array(), array $values = array(), int $entry_id = 0 ): void {
		$settings = $form['settings'] ?? array();
		if ( $entry_id && 'redirect' === ( $settings['confirmation'] ?? '' ) && '' !== (string) ( $settings['redirect_url'] ?? '' ) ) {
			$target = self::redirect_target( (string) $settings['redirect_url'], $form, $values, $entry_id );
			$host   = (string) wp_parse_url( $target, PHP_URL_HOST );
			if ( '' !== $host ) {
				add_filter( 'allowed_redirect_hosts', static fn( array $hosts ): array => array_merge( $hosts, array( $host ) ) );
				wp_safe_redirect( $target, 303 );
				exit;
			}
		}

		$args = array(
			'fennec_submitted' => $form_id,
			'_fennec_nonce'    => wp_create_nonce( self::RETURN_NONCE_ACTION ),
		);
		if ( $entry_id ) {
			$args['fennec_entry'] = Merge_Tags::entry_token( $form_id, $entry_id, time() );
		}
		$url = add_query_arg( $args, self::current_url() );
		wp_safe_redirect( $url . '#fennec-form-' . $form_id, 303 );
		exit;
	}

	/**
	 * The page the form was posted to, built with home_url() (scheme, host and
	 * port from the site settings; path and query from the request).
	 */
	private static function current_url(): string {
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		// home_url() already holds a subdirectory install's path; drop it from the request path.
		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		if ( '' !== $home_path && 0 === strpos( $path, $home_path ) ) {
			$path = (string) substr( $path, strlen( $home_path ) );
		}
		$url = home_url( '' !== $path ? $path : '/' );
		return '' !== $query ? $url . '?' . $query : $url;
	}
}
