<?php
/**
 * Plugin Name:       WP Consent Manager
 * Plugin URI:        https://example.com/wp-consent-manager
 * Description:       Универсальное управление согласиями на cookies и обработку персональных данных (152-ФЗ / GDPR): баннер без тёмных паттернов, журнал согласий, привязка к формам, сроки хранения, уничтожение ПДн с Актами и инвентаризацией.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            WP Consent Manager
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-consent-manager
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'WCM_VERSION', '1.0.0' );
define( 'WCM_FILE', __FILE__ );
define( 'WCM_DIR', plugin_dir_path( __FILE__ ) );
define( 'WCM_URL', plugin_dir_url( __FILE__ ) );
define( 'WCM_OPTION', 'wcm_settings' );
define( 'WCM_INVENTORY_OPTION', 'wcm_inventory' );

require_once WCM_DIR . 'includes/class-wcm-db.php';
require_once WCM_DIR . 'includes/class-wcm-install.php';
require_once WCM_DIR . 'includes/class-wcm-legal-data.php';
require_once WCM_DIR . 'includes/class-wcm-consent.php';
require_once WCM_DIR . 'includes/class-wcm-placeholders.php';
require_once WCM_DIR . 'includes/class-wcm-trackers.php';
require_once WCM_DIR . 'includes/class-wcm-forms.php';
require_once WCM_DIR . 'includes/class-wcm-purge.php';
require_once WCM_DIR . 'includes/class-wcm-acts.php';
require_once WCM_DIR . 'includes/class-wcm-banner.php';
require_once WCM_DIR . 'includes/class-wcm-rest.php';
require_once WCM_DIR . 'includes/class-wcm-cron.php';
require_once WCM_DIR . 'includes/class-wcm-admin.php';
require_once WCM_DIR . 'includes/class-wcm-plugin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once WCM_DIR . 'includes/class-wcm-cli.php';
}

register_activation_hook( __FILE__, array( 'WCM_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WCM_Install', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'WCM_Plugin', 'boot' ) );
