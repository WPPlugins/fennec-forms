<?php
/**
 * Main plugin bootstrap.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms;

use Fennec\Toolkit\Audit_Log;
use Fennec\Toolkit\Events;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Singleton plugin container.
 */
final class Plugin {

	/**
	 * Opt-in (Settings → Data): uninstall.php deletes forms, entries, files and settings only when this is on.
	 */
	public const DELETE_DATA_OPTION = 'fennec_forms_delete_data_on_uninstall';

	/**
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Singleton; use instance().
	 */
	private function __construct() {}

	/**
	 * The one capability every Fennec Forms screen and handler requires.
	 * Fixed (not filterable) so a menu page and the handler behind it can never
	 * disagree, and no add-on can lower it below site administrator.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Capability required for every Fennec Forms screen, handler and ability.
	 */
	public static function capability(): string {
		return self::CAPABILITY;
	}

	/**
	 * Wire hooks.
	 */
	public function init(): void {
		add_action( 'init', array( Usage::class, 'register' ) );
		Admin::register();
		Admin_Builder::register();
		Abilities_Registrar::register();
		Events_Registrar::register();
		Front_End::register();
		Submission_Handler::register();
		Conditional_Logic::register();
		Webhooks::register();
		Uploads::register();
		Privacy::register();
		Entries_Actions::register();
		Payments\Controller::register();
		Importers\Tools::register();
		Review_Prompt::register();
		Welcome::register();

		add_action( 'init', array( $this, 'maybe_upgrade' ), 1 ); // Before anything reads the tables.
		add_action( 'admin_notices', array( self::class, 'tables_notice' ) );
		add_action( 'wp_initialize_site', array( self::class, 'new_site' ), 200 );
		add_filter( 'wpmu_drop_tables', array( self::class, 'drop_tables' ), 10, 2 );
		add_action( Events::hook_name( 'fennec-forms/form-saved' ), array( Uploads::class, 'sync_schedule' ) );
		add_action( Events::hook_name( 'fennec-forms/form-deleted' ), array( Uploads::class, 'sync_schedule' ) );
		add_action( 'init', array( self::class, 'guard_outdated_pro' ) );
		// WordPress's own daily clean-up event.
		add_action( 'wp_scheduled_delete', array( self::class, 'prune_log' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FENNEC_FORMS_FILE ), array( self::class, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( self::class, 'row_meta' ), 10, 2 );
	}

	/**
	 * Keep a year of this plugin's audit log.
	 */
	public static function prune_log(): void {
		if ( method_exists( Audit_Log::class, 'prune' ) ) { // Another Fennec plugin may have loaded an older copy of the library.
			Audit_Log::prune( FENNEC_FORMS_SLUG, 365 );
		}
	}

	/**
	 * Plugins-screen row meta: a link to the docs.
	 *
	 * @param string[] $meta Existing row meta.
	 * @param string   $file Plugin basename.
	 * @return string[]
	 */
	public static function row_meta( array $meta, string $file ): array {
		if ( plugin_basename( FENNEC_FORMS_FILE ) === $file ) {
			$meta[] = sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( self::docs_url() ), esc_html__( 'Docs', 'fennec-forms' ) );
		}
		return $meta;
	}

	/**
	 * Plugins-screen links: Forms, plus one Pro link while Pro is not installed.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( array $links ): array {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=fennec-forms' ) ), esc_html__( 'Forms', 'fennec-forms' ) ) );
		if ( ! self::pro_active() ) {
			$links[] = sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( self::pro_url() ), esc_html__( 'Go Pro', 'fennec-forms' ) );
		}
		return $links;
	}

	/**
	 * Fennec Forms Pro 1.0.x read a webhook delivery table this version no longer
	 * keeps; its delivery-log panel would fail until the add-on is updated. Detach
	 * that panel and ask for the update instead of breaking the entry screen.
	 */
	public static function guard_outdated_pro(): void {
		if ( ! defined( 'FENNEC_FORMS_PRO_VERSION' ) || version_compare( (string) FENNEC_FORMS_PRO_VERSION, '1.2.1', '>=' ) ) {
			return;
		}
		// Before 1.2.1 the add-on left it to this plugin to read the calculation a total charges.
		add_filter(
			'fennec_forms_total_amount',
			static function ( $amount, array $field, array $values, array $fields ) {
				$types  = array_column( $fields, 'type', 'key' );
				$source = (string) ( $field['config']['calculation'] ?? '' );
				return 'calculation' === ( $types[ $source ] ?? '' ) ? ( $values[ $source ] ?? '0' ) : $amount;
			},
			10,
			4
		);
		if ( version_compare( (string) FENNEC_FORMS_PRO_VERSION, '1.1.0', '>=' ) ) {
			return;
		}
		remove_action( 'fennec_forms_entry_panels', array( 'Fennec\Forms_Pro\Delivery_Log', 'render' ) );
		remove_action( 'admin_post_fennec_forms_retry_delivery', array( 'Fennec\Forms_Pro\Delivery_Log', 'retry' ) );
		add_action(
			'admin_notices',
			static function (): void {
				$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				$id     = $screen ? (string) $screen->id : '';
				// Only on the Plugins screen and Fennec Forms' own screens.
				if ( ( 'plugins' === $id || false !== strpos( $id, 'fennec-forms' ) ) && current_user_can( 'manage_options' ) ) {
					echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Fennec Forms Pro needs updating to 1.1.0 or later to work with this version of Fennec Forms: the webhook delivery log is off until then.', 'fennec-forms' ) . '</p></div>';
				}
			}
		);
	}

	/**
	 * Whether the Fennec Forms Pro add-on is running (used only to hide upgrade hints).
	 */
	public static function pro_active(): bool {
		return (bool) did_action( 'fennec_forms_pro_loaded' );
	}

	/**
	 * Page about the Fennec Forms Pro add-on.
	 */
	public static function pro_url(): string {
		return 'https://fennecpress.com/plugins/fennec-forms';
	}

	/**
	 * Fennec Forms docs on fennecpress.com.
	 */
	public static function docs_url(): string {
		return 'https://fennecpress.com/docs/fennec-forms';
	}

	/**
	 * Run schema upgrades when the stored version is behind. One request does the
	 * work; after a failure it is tried again five minutes later.
	 */
	public function maybe_upgrade(): void {
		$current = (string) get_option( 'fennec_forms_db_version', '' );
		if ( version_compare( $current, Activator::DB_VERSION, '>=' ) || get_transient( Activator::FAILED_TRANSIENT ) ) {
			return;
		}
		$lock = 'fennec_forms_upgrade_lock';
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( time() - (int) get_option( $lock, 0 ) < 5 * MINUTE_IN_SECONDS ) {
				return;
			}
			update_option( $lock, time(), false ); // Left behind by a request that died.
		}
		if ( Activator::install() ) {
			Uploads::after_upgrade();
		}
		delete_option( $lock );
	}

	/**
	 * Say so when the database tables could not be created.
	 */
	public static function tables_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( ( 'plugins' !== $id && false === strpos( $id, 'fennec-forms' ) ) || ! current_user_can( 'manage_options' ) || ! get_transient( Activator::FAILED_TRANSIENT ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Fennec Forms could not create its database tables, so forms cannot be saved or submitted. Ask your host whether the WordPress database user may create tables. Fennec Forms tries again every few minutes.', 'fennec-forms' )
		);
	}

	/**
	 * Create the tables for a site added to a network where the plugin is network-active.
	 *
	 * @param \WP_Site $site New site.
	 */
	public static function new_site( $site ): void {
		$network = (array) get_site_option( 'active_sitewide_plugins', array() );
		if ( ! $site instanceof \WP_Site || ! isset( $network[ plugin_basename( FENNEC_FORMS_FILE ) ] ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		Activator::install();
		restore_current_blog();
	}

	/**
	 * Tables WordPress drops together with a site of a network.
	 *
	 * @param mixed $tables  Table names.
	 * @param int   $site_id Site being deleted.
	 * @return array<mixed>
	 */
	public static function drop_tables( $tables, $site_id ): array {
		global $wpdb;
		$prefix = $wpdb->get_blog_prefix( (int) $site_id );
		$tables = (array) $tables;
		foreach ( array( Schema::FORMS_SUFFIX, Schema::ENTRIES_SUFFIX, Schema::NOTES_SUFFIX, 'fennec_audit_log', 'fennec_form_deliveries' ) as $suffix ) {
			$tables[] = $prefix . $suffix;
		}
		return array_values( array_unique( $tables ) );
	}
}
