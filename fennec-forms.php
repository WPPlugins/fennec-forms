<?php
/**
 * Plugin Name:       Fennec Forms
 * Plugin URI:        https://fennecpress.com/plugins/fennec-forms
 * Description:       Modern professional forms for WordPress. Part of the Fennec Suite.
 * Version:           1.1.16
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Fennec Press
 * Author URI:        https://fennecpress.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fennec-forms
 *
 * @package FennecForms
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'FENNEC_FORMS_VERSION', '1.1.16' );
define( 'FENNEC_FORMS_FILE', __FILE__ );
define( 'FENNEC_FORMS_PATH', plugin_dir_path( __FILE__ ) );
define( 'FENNEC_FORMS_URL', plugin_dir_url( __FILE__ ) );
define( 'FENNEC_FORMS_SLUG', 'fennec-forms' );

require_once FENNEC_FORMS_PATH . 'includes/autoload.php';

register_activation_hook( __FILE__, array( \Fennec\Forms\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Fennec\Forms\Activator::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		\Fennec\Forms\Plugin::instance()->init();
	}
);
