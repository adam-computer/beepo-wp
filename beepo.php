<?php
/**
 * Plugin Name:       Beepo – Phone alerts for your site
 * Plugin URI:        https://beepo.dev/recipes/wordpress
 * Description:       Get a push on your phone for what matters on your site: PHP errors, failed emails, downtime, security events, form entries, comments, WooCommerce orders and bookings. With buttons that act on the site.
 * Version:           0.4.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Beepo
 * Author URI:        https://beepo.dev
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       beepo
 *
 * @package Beepo
 */

defined( 'ABSPATH' ) || exit;

define( 'BEEPO_VERSION', '0.4.0' );
define( 'BEEPO_FILE', __FILE__ );
define( 'BEEPO_DIR', plugin_dir_path( __FILE__ ) );

require_once BEEPO_DIR . 'includes/class-beepo-settings.php';
require_once BEEPO_DIR . 'includes/class-beepo-log.php';
require_once BEEPO_DIR . 'includes/class-beepo-client.php';
require_once BEEPO_DIR . 'includes/class-beepo-queue.php';
require_once BEEPO_DIR . 'includes/class-beepo-events.php';
require_once BEEPO_DIR . 'includes/class-beepo-actions.php';
require_once BEEPO_DIR . 'includes/class-beepo-heartbeat.php';
require_once BEEPO_DIR . 'includes/class-beepo-enroll.php';
require_once BEEPO_DIR . 'includes/class-beepo-site-health.php';
require_once BEEPO_DIR . 'includes/class-beepo-admin.php';
require_once BEEPO_DIR . 'includes/integrations/class-beepo-integration.php';
require_once BEEPO_DIR . 'includes/integrations/class-beepo-site.php';
require_once BEEPO_DIR . 'includes/integrations/class-beepo-security.php';
require_once BEEPO_DIR . 'includes/integrations/class-beepo-content.php';
require_once BEEPO_DIR . 'includes/integrations/class-beepo-forms.php';
require_once BEEPO_DIR . 'includes/integrations/class-beepo-woo.php';
require_once BEEPO_DIR . 'includes/integrations/class-beepo-bookings.php';
require_once BEEPO_DIR . 'includes/integrations/class-beepo-mainwp.php';
require_once BEEPO_DIR . 'includes/class-beepo-plugin.php';

register_activation_hook( __FILE__, array( 'Beepo_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Beepo_Plugin', 'deactivate' ) );

// Fatal errors are caught as early as possible, before other plugins load.
Beepo_Site::watch_fatal_errors();

add_action( 'plugins_loaded', array( 'Beepo_Plugin', 'boot' ) );

// Orders are read with wc_get_order() and the order hooks, so WooCommerce's order tables (HPOS) work.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

/**
 * Sends a card to your Beepo chat from your own code.
 *
 * @param array $card Beepo event fields: title (required), message, event, priority, group, url, data, actions.
 * @return bool True when the card was queued.
 */
function beepo_send( array $card ) {
	return Beepo_Queue::push( $card );
}
