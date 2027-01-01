<?php
/**
 * Optional usage settings.
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);
namespace Fennec\Forms;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Product-specific translations for the shared consent controller. */
final class Usage {
	/** Register the optional usage screen. */
	public static function register(): void {
		\Fennec\Toolkit\Usage_Consent::register(
			'fennec-forms',
			FENNEC_FORMS_VERSION,
			array(
				'title'       => __( 'Usage sharing', 'fennec-forms' ),
				'explanation' => __( 'Help improve this plugin by sharing a daily active signal and its version with Fennec Press. A random token distinguishes this installation. No site address, email, form entries, members or student data is sent. As with any web request, our server sees the IP address of your web server. This is optional and does not affect features.', 'fennec-forms' ),
				'withdrawal'  => __( 'Uncheck the box to stop reporting and request removal of your activity. A token hash is kept for up to 90 days to prevent delayed requests from restoring it. Failed removal requests retry while the plugin is active; activity expires from reports after 30 days and stored data after 90 days without a signal.', 'fennec-forms' ),
				'details'     => __( 'Read exactly what the plugins send', 'fennec-forms' ),
				'on'          => __( 'Usage sharing is enabled for this site. Signals are sent only in the production WordPress environment.', 'fennec-forms' ),
				'off'         => __( 'Usage sharing is off.', 'fennec-forms' ),
				'pending'     => __( 'Sharing has stopped. Removal is pending; keep the plugin active to retry. Re-enabling is unavailable until removal succeeds.', 'fennec-forms' ),
				'label'       => __( 'I agree to share this plugin’s daily active signal and version.', 'fennec-forms' ),
				'save'        => __( 'Save usage preference', 'fennec-forms' ),
				'forbidden'   => __( 'Sorry, you are not allowed to change the usage sharing setting.', 'fennec-forms' ),
			)
		);
	}
}
