<?php
/**
 * A one-time, per-user request for a WordPress.org review.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shown only inside Fennec Forms' own screens (Forms list, Entries list), never as a
 * dashboard-wide notice, and only after the plugin has done real work for the site:
 * at least MIN_ENTRIES entries received and the plugin active for MIN_DAYS days.
 *
 * Each user answers once: "Leave a review" and "Don't ask again" end it for good,
 * "Maybe later" hides it for SNOOZE_DAYS. Nothing is sent anywhere; the answer is user meta.
 *
 * Turn it off with `define( 'FENNEC_FORMS_DISABLE_REVIEW_PROMPT', true );` or
 * `add_filter( 'fennec_forms_review_prompt_enabled', '__return_false' );`.
 */
final class Review_Prompt {

	public const META        = 'fennec_forms_review_prompt';
	public const NONCE       = 'fennec_forms_review_nonce';
	public const ACTION      = 'fennec_forms_review_prompt';
	public const MIN_ENTRIES = 10;
	public const MIN_DAYS    = 7;
	public const SNOOZE_DAYS = 30;
	public const REVIEW_URL  = 'https://wordpress.org/support/plugin/fennec-forms/reviews/#new-post';

	/**
	 * Hook registrations.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Whether the prompt may appear at all on this site.
	 */
	public static function enabled(): bool {
		if ( defined( 'FENNEC_FORMS_DISABLE_REVIEW_PROMPT' ) && FENNEC_FORMS_DISABLE_REVIEW_PROMPT ) {
			return false;
		}
		/**
		 * Show the one-time review request on Fennec Forms screens.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'fennec_forms_review_prompt_enabled', true );
	}

	/**
	 * Pure eligibility rule.
	 *
	 * @param int                  $entries      Entries received (spam and trash excluded).
	 * @param int                  $active_since Unix time the plugin was activated (0 = unknown).
	 * @param int                  $now          Unix time now.
	 * @param array<string, mixed> $state        This user's saved answer (META), or empty.
	 */
	public static function eligible( int $entries, int $active_since, int $now, array $state ): bool {
		$status = (string) ( $state['status'] ?? '' );
		if ( 'done' === $status ) {
			return false;
		}
		if ( 'snoozed' === $status && $now < (int) ( $state['until'] ?? 0 ) ) {
			return false;
		}
		if ( $active_since <= 0 || $now - $active_since < self::MIN_DAYS * DAY_IN_SECONDS ) {
			return false;
		}
		return $entries >= self::MIN_ENTRIES;
	}

	/**
	 * The saved state after a user's choice; null for an unknown choice.
	 *
	 * @param string $choice review|later|never.
	 * @param int    $now    Unix time now.
	 * @return array<string, mixed>|null
	 */
	public static function next_state( string $choice, int $now ): ?array {
		switch ( $choice ) {
			case 'review':
			case 'never':
				return array(
					'status' => 'done',
					'choice' => $choice,
					'at'     => $now,
				);
			case 'later':
				return array(
					'status' => 'snoozed',
					'until'  => $now + self::SNOOZE_DAYS * DAY_IN_SECONDS,
					'at'     => $now,
				);
		}
		return null;
	}

	/**
	 * Whether to show the prompt to the current user now.
	 */
	public static function should_show(): bool {
		if ( ! self::enabled() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		$state = get_user_meta( get_current_user_id(), self::META, true );
		$state = is_array( $state ) ? $state : array();
		$since = self::active_since();
		$now   = time();
		// Cheap checks first; count entries only when everything else already allows it.
		if ( ! self::eligible( PHP_INT_MAX, $since, $now, $state ) ) {
			return false;
		}
		return self::eligible( Entries_Repository::count_received(), $since, $now, $state );
	}

	/**
	 * When the plugin was activated on this site (recorded now if it never was).
	 */
	private static function active_since(): int {
		$stored = (string) get_option( 'fennec_forms_activated_at', '' );
		$time   = '' !== $stored ? strtotime( $stored ) : false;
		if ( false === $time ) {
			update_option( 'fennec_forms_activated_at', gmdate( 'c' ), false );
			return time();
		}
		return (int) $time;
	}

	/**
	 * Print the prompt when the current user is eligible.
	 */
	public static function render(): void {
		if ( ! self::should_show() ) {
			return;
		}
		printf(
			'<div class="notice notice-info inline fennec-review-prompt" aria-live="off"><h2 id="fennec-review-prompt-title">%s</h2><p>%s</p>',
			esc_html__( 'Is Fennec Forms working well for you?', 'fennec-forms' ),
			esc_html__( 'Your forms have collected 10 or more entries. If Fennec Forms has been useful, a short review on WordPress.org helps other site owners find it. It takes a minute.', 'fennec-forms' )
		);
		printf( '<form method="post" action="%s" class="fennec-review-prompt__actions" aria-labelledby="fennec-review-prompt-title">', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::ACTION ) );
		wp_nonce_field( self::ACTION, self::NONCE );
		printf(
			'<button type="submit" name="choice" value="review" class="button button-primary">%s<span class="screen-reader-text"> %s</span></button> ',
			esc_html__( 'Leave a review', 'fennec-forms' ),
			esc_html__( '(opens WordPress.org)', 'fennec-forms' )
		);
		printf( '<button type="submit" name="choice" value="later" class="button">%s</button> ', esc_html__( 'Maybe later', 'fennec-forms' ) );
		printf( '<button type="submit" name="choice" value="never" class="button-link">%s</button>', esc_html__( 'Don\'t ask again', 'fennec-forms' ) );
		echo '</form></div>';
	}

	/**
	 * Save the current user's answer, then go to WordPress.org (review) or back.
	 */
	public static function handle(): void {
		check_admin_referer( self::ACTION, self::NONCE );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'fennec-forms' ), '', array( 'response' => 403 ) );
		}
		$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
		$state  = self::next_state( $choice, time() );
		if ( null !== $state ) {
			update_user_meta( get_current_user_id(), self::META, $state );
		}
		if ( 'review' === $choice ) {
			// A fixed WordPress.org URL, not user input; only that host is allowed.
			add_filter( 'allowed_redirect_hosts', array( self::class, 'allow_review_host' ) );
			wp_safe_redirect( self::REVIEW_URL );
			exit;
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=fennec-forms' ) );
		exit;
	}

	/**
	 * Allow the redirect to the WordPress.org review page.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_review_host( array $hosts ): array {
		$hosts[] = (string) wp_parse_url( self::REVIEW_URL, PHP_URL_HOST );
		return $hosts;
	}
}
