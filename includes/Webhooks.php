<?php
/**
 * Outgoing webhooks for form submissions.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Fennec\Toolkit\Events;
use Fennec\Toolkit\Webhook_Signature;

/**
 * Sends each submission once to every configured URL from WP-cron, so a slow
 * receiver never delays the visitor. Nothing about the send is stored: a failed
 * send is final. Extensions that want a log or retries listen to
 * `fennec_forms_webhook_sent` and call send() again themselves.
 *
 * The cron event carries only IDs (form, entry, URL, event id, time); the JSON
 * body is rebuilt from the stored entry when the event runs, so no entry data
 * sits in the autoloaded cron option and a deleted entry is never sent.
 */
final class Webhooks {

	public const CRON_HOOK = 'fennec_forms_deliver_webhook';

	/**
	 * Hook registration.
	 */
	public static function register(): void {
		add_action( Events::hook_name( 'fennec-forms/entry-submitted' ), array( self::class, 'queue' ) );
		add_action( self::CRON_HOOK, array( self::class, 'deliver' ) );
		add_filter( 'fennec_forms_sanitize_settings', array( self::class, 'sanitize_settings' ), 10, 3 );
		add_action( 'fennec_forms_builder_settings', array( self::class, 'builder_settings' ) );
	}

	/**
	 * @param array<string, mixed>      $settings Sanitized settings.
	 * @param array<string, mixed>      $raw      Raw settings input.
	 * @param array<string, mixed>|null $previous Stored form.
	 * @return array<string, mixed>
	 */
	public static function sanitize_settings( array $settings, array $raw, ?array $previous ): array {
		$secret                     = (string) ( $previous['settings']['webhook_secret'] ?? '' );
		$settings['webhook_urls']   = self::sanitize_urls( $raw['webhook_urls'] ?? '' );
		$settings['webhook_secret'] = '' === $secret || ! empty( $raw['webhook_regenerate'] ) ? self::generate_secret() : $secret;
		return $settings;
	}

	/**
	 * Webhooks section of the form builder.
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	public static function builder_settings( array $settings ): void {
		$urls   = (array) ( $settings['webhook_urls'] ?? array() );
		$secret = (string) ( $settings['webhook_secret'] ?? '' );

		echo '<h2>' . esc_html__( 'Webhooks', 'fennec-forms' ) . '</h2><table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row"><label for="fennec-webhook_urls">%s</label></th><td><textarea id="fennec-webhook_urls" name="settings[webhook_urls]" rows="3" class="large-text code" placeholder="https://">%s</textarea><p class="description">%s</p></td></tr>',
			esc_html__( 'Send submissions to', 'fennec-forms' ),
			esc_textarea( implode( "\n", $urls ) ),
			esc_html__( 'One URL per line — Zapier, Make, n8n, your CRM, or your own app. Each submission is POSTed once as signed JSON in the background.', 'fennec-forms' )
		);
		if ( '' !== $secret ) {
			printf(
				'<tr><th scope="row">%s</th><td><code class="fennec-secret">%s</code><p class="description">%s</p><label><input type="checkbox" name="settings[webhook_regenerate]" value="1"> %s</label></td></tr>',
				esc_html__( 'Signing secret', 'fennec-forms' ),
				esc_html( $secret ),
				esc_html__( 'Requests carry X-Fennec-Signature: t=<time>,v1=<HMAC-SHA256 of "<time>.<body>"> so the receiver can verify they came from this site.', 'fennec-forms' ),
				esc_html__( 'Generate a new secret on save', 'fennec-forms' )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Schedule one background send per configured URL.
	 *
	 * @param array<string, mixed> $envelope Event envelope.
	 */
	public static function queue( array $envelope ): void {
		$form = Forms_Repository::find( (int) ( $envelope['data']['form']['id'] ?? 0 ) );
		if ( ! $form || empty( $form['settings']['webhook_urls'] ) ) {
			return;
		}
		foreach ( (array) $form['settings']['webhook_urls'] as $url ) {
			wp_schedule_single_event( time(), self::CRON_HOOK, array( self::cron_args( $envelope, (string) $url ) ) );
		}
	}

	/**
	 * What a cron event carries: identifiers only, never the entry's values.
	 *
	 * @param array<string, mixed> $envelope Event envelope.
	 * @param string               $url      Destination.
	 * @return array{form_id: int, entry_id: int, url: string, event: string, event_id: string, ts: int}
	 */
	public static function cron_args( array $envelope, string $url ): array {
		$ts = isset( $envelope['occurred_at'] ) ? strtotime( (string) $envelope['occurred_at'] ) : false;
		return array(
			'form_id'  => (int) ( $envelope['data']['form']['id'] ?? 0 ),
			'entry_id' => (int) ( $envelope['data']['entry']['id'] ?? 0 ),
			'url'      => $url,
			'event'    => (string) ( $envelope['event'] ?? '' ),
			'event_id' => (string) ( $envelope['id'] ?? '' ),
			'ts'       => false === $ts ? time() : $ts,
		);
	}

	/**
	 * The envelope for a stored entry, identical in shape to the one the event
	 * bus emitted at submission time (same event id and time).
	 *
	 * @param array<string, mixed> $form  Form.
	 * @param array<string, mixed> $entry Stored entry.
	 * @param array<string, mixed> $args  cron_args().
	 * @return array<string, mixed>
	 */
	public static function envelope_for( array $form, array $entry, array $args ): array {
		$created  = strtotime( (string) $entry['created_at'] . ' UTC' );
		$envelope = Events::envelope(
			(string) ( $args['event'] ?? 'fennec-forms/entry-submitted' ),
			Submission_Handler::entry_event_data( $form, (int) $entry['id'], (array) map_deep( $entry['values'], static fn( $value ) => is_string( $value ) ? Fields::plain( $value ) : $value ), gmdate( 'c', false === $created ? (int) $args['ts'] : $created ) ),
			(string) ( $args['event_id'] ?? '' ),
			(int) ( $args['ts'] ?? time() )
		);
		// Events::emit() adds the site after building the envelope.
		$envelope['site'] = home_url();
		return $envelope;
	}

	/**
	 * Cron callback: rebuild the body from the stored entry, send once, then
	 * tell extensions how it went.
	 *
	 * @param mixed $delivery cron_args() array; an integer is a delivery row
	 *                        queued by Fennec Forms 1.0.1 before the update.
	 */
	public static function deliver( $delivery ): void {
		if ( is_int( $delivery ) || ( is_string( $delivery ) && ctype_digit( $delivery ) ) ) {
			self::deliver_legacy( (int) $delivery );
			return;
		}
		if ( ! is_array( $delivery ) || empty( $delivery['url'] ) ) {
			return;
		}

		$entry = Entries_Repository::find( (int) ( $delivery['entry_id'] ?? 0 ) );
		$form  = $entry ? Forms_Repository::find( (int) ( $delivery['form_id'] ?? 0 ) ) : null;
		if ( ! $entry || ! $form || (int) $entry['form_id'] !== (int) $form['id'] ) {
			// Deleted since it was queued: its data must not leave the site now.
			return;
		}

		$delivery['body'] = (string) wp_json_encode( self::envelope_for( $form, $entry, $delivery ) );
		$result           = self::send( $delivery );

		/**
		 * Fires after a webhook was sent (once per URL per submission), whether or not it succeeded.
		 *
		 * @param array<string, mixed> $result   `ok` (bool), `code` (HTTP status, 0 on transport error), `message` (response body or error, trimmed).
		 * @param array<string, mixed> $delivery `form_id`, `entry_id`, `event`, `event_id`, `url`, `body` (the JSON that was sent); `id` when re-sent from an existing delivery record.
		 */
		do_action( 'fennec_forms_webhook_sent', $result, $delivery );
	}

	/**
	 * A delivery queued by Fennec Forms 1.0.1 (cron arg = row ID in that
	 * version's fennec_form_deliveries table) is still sent once after the
	 * update, from the body stored in that row. The row is only read here.
	 *
	 * @param int $id Legacy delivery row ID.
	 */
	private static function deliver_legacy( int $id ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'fennec_form_deliveries';
		// Errors are suppressed because the table may already be gone.
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own 1.0.1 queue table: reads the one row a 1.0.1 event left scheduled, once, so there is nothing to cache.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, form_id, entry_id, event, url, body, status FROM %i WHERE id = %d', $table, $id ), ARRAY_A );
		$wpdb->suppress_errors( $suppress );
		if ( ! is_array( $row ) || ! in_array( (string) $row['status'], array( 'pending', 'retrying' ), true ) || '' === (string) $row['url'] ) {
			return;
		}
		$delivery = self::legacy_delivery( $row );
		do_action( 'fennec_forms_webhook_sent', self::send( $delivery ), $delivery );
	}

	/**
	 * A pre-1.0.2 queue row as a delivery description.
	 *
	 * @param array<string, mixed> $row Row from fennec_form_deliveries.
	 * @return array<string, mixed>
	 */
	public static function legacy_delivery( array $row ): array {
		$body    = (string) ( $row['body'] ?? '' );
		$decoded = json_decode( $body, true );
		return array(
			'id'       => (int) ( $row['id'] ?? 0 ),
			'form_id'  => (int) ( $row['form_id'] ?? 0 ),
			'entry_id' => (int) ( $row['entry_id'] ?? 0 ),
			'event'    => sanitize_text_field( '' !== (string) ( $row['event'] ?? '' ) ? (string) $row['event'] : (string) ( is_array( $decoded ) ? ( $decoded['event'] ?? '' ) : '' ) ),
			'event_id' => sanitize_text_field( (string) ( is_array( $decoded ) ? ( $decoded['id'] ?? '' ) : '' ) ),
			'url'      => esc_url_raw( (string) ( $row['url'] ?? '' ), array( 'http', 'https' ) ),
			'body'     => $body,
		);
	}

	/**
	 * POST one signed delivery and report the outcome. Public so an extension
	 * can send the same body again; the free plugin itself calls it once.
	 *
	 * @param array<string, mixed> $delivery `form_id`, `url`, `body`; optionally `event`, `event_id` (both read from the body when missing) and `id` (sent as X-Fennec-Delivery).
	 * @return array{ok: bool, code: int, message: string}
	 */
	public static function send( array $delivery ): array {
		$form = Forms_Repository::find( (int) ( $delivery['form_id'] ?? 0 ) );
		if ( ! $form ) {
			return array(
				'ok'      => false,
				'code'    => 0,
				'message' => 'Form no longer exists.',
			);
		}

		$body     = (string) ( $delivery['body'] ?? '' );
		$response = wp_safe_remote_post(
			(string) $delivery['url'],
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'user-agent'  => 'FennecForms/' . FENNEC_FORMS_VERSION . '; ' . home_url(),
				'headers'     => self::headers( $delivery, (string) ( $form['settings']['webhook_secret'] ?? '' ), time() ),
				'body'        => $body,
			)
		);

		$code    = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$message = is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_body( $response );

		return array(
			'ok'      => $code >= 200 && $code < 300,
			'code'    => $code,
			'message' => mb_substr( sanitize_text_field( (string) $message ), 0, 1000 ),
		);
	}

	/**
	 * Request headers for a delivery (pure, for tests). The event name and id
	 * fall back to the JSON body, so a re-send from a stored body carries the
	 * same X-Fennec-Event-Id the first attempt did.
	 *
	 * @param array<string, mixed> $delivery Delivery description.
	 * @param string               $secret   Form signing secret.
	 * @param int                  $now      Unix time for the signature.
	 * @return array<string, string>
	 */
	public static function headers( array $delivery, string $secret, int $now ): array {
		$body     = (string) ( $delivery['body'] ?? '' );
		$event    = (string) ( $delivery['event'] ?? '' );
		$event_id = (string) ( $delivery['event_id'] ?? '' );
		if ( '' === $event || '' === $event_id ) {
			$decoded  = json_decode( $body, true );
			$event    = '' !== $event ? $event : sanitize_text_field( (string) ( is_array( $decoded ) ? ( $decoded['event'] ?? '' ) : '' ) );
			$event_id = '' !== $event_id ? $event_id : sanitize_text_field( (string) ( is_array( $decoded ) ? ( $decoded['id'] ?? '' ) : '' ) );
		}
		$headers = array(
			'Content-Type'            => 'application/json',
			'X-Fennec-Event'          => $event,
			'X-Fennec-Event-Id'       => $event_id,
			Webhook_Signature::HEADER => Webhook_Signature::sign( $secret, $body, $now ),
		);
		if ( ! empty( $delivery['id'] ) ) {
			$headers['X-Fennec-Delivery'] = (string) (int) $delivery['id'];
		}
		return $headers;
	}

	/**
	 * Parse webhook URLs from builder input (one per line) or a list.
	 * Only explicit http(s) URLs with a host are kept (esc_url_raw alone would
	 * turn "not a url" into "http://not%20a%20url"); private/internal hosts are
	 * refused at send time by wp_safe_remote_post().
	 *
	 * @param mixed $raw Raw input.
	 * @return list<string>
	 */
	public static function sanitize_urls( $raw ): array {
		$lines = is_array( $raw ) ? $raw : preg_split( '/[\r\n]+/', (string) $raw );
		$urls  = array();
		foreach ( (array) $lines as $line ) {
			$line = trim( (string) $line );
			$url  = preg_match( '#^https?://[^\s/?\#]+#i', $line ) ? esc_url_raw( $line, array( 'http', 'https' ) ) : '';
			if ( '' !== $url && '' !== (string) wp_parse_url( $url, PHP_URL_HOST ) && ! in_array( $url, $urls, true ) ) {
				$urls[] = $url;
			}
		}
		return $urls;
	}

	/**
	 * New signing secret.
	 */
	public static function generate_secret(): string {
		return 'whsec_' . wp_generate_password( 32, false );
	}
}
