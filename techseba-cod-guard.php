<?php
/**
 * Plugin Name:       Techseba COD Guard for WooCommerce
 * Plugin URI:        https://wordpress.org/plugins/techseba-cod-guard-for-woocommerce/
 * Description:       Reduce fake cash-on-delivery orders in Bangladeshi WooCommerce stores with mobile number validation, duplicate order detection, a phone blocklist and order risk notes.
 * Version:           1.1.0
 * Author:            Techseba
 * Author URI:        https://www.facebook.com/thetechseba
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       techseba-cod-guard-for-woocommerce
 * Domain Path:       /languages
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package Techseba_COD_Guard
 */

defined( 'ABSPATH' ) || exit;

define( 'TECHSEBA_COD_GUARD_VERSION', '1.1.0' );
define( 'TECHSEBA_COD_GUARD_FILE', __FILE__ );
define( 'TECHSEBA_COD_GUARD_PATH', plugin_dir_path( __FILE__ ) );
define( 'TECHSEBA_COD_GUARD_URL', plugin_dir_url( __FILE__ ) );

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage
 * (HPOS) and the Cart & Checkout blocks. All order reads/writes in this
 * plugin go through WooCommerce CRUD APIs (wc_get_orders(), WC_Order
 * methods), never direct post/meta queries.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TECHSEBA_COD_GUARD_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TECHSEBA_COD_GUARD_FILE, true );
		}
	}
);

/**
 * Boot the plugin once all plugins are loaded. WooCommerce is required;
 * without it we only show an admin notice and do nothing else.
 */
add_action(
	'plugins_loaded',
	static function () {
		load_plugin_textdomain( 'techseba-cod-guard-for-woocommerce', false, dirname( plugin_basename( TECHSEBA_COD_GUARD_FILE ) ) . '/languages' );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', 'techseba_cod_guard_missing_woocommerce_notice' );
			return;
		}

		require_once TECHSEBA_COD_GUARD_PATH . 'includes/class-techseba-cod-guard.php';
		require_once TECHSEBA_COD_GUARD_PATH . 'includes/class-techseba-cod-guard-settings.php';

		Techseba_COD_Guard::instance();
		Techseba_COD_Guard_Settings::instance();
	}
);

/**
 * Admin notice shown when WooCommerce is not active.
 */
function techseba_cod_guard_missing_woocommerce_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	?>
	<div class="notice notice-error">
		<p>
			<?php
			esc_html_e( 'Techseba COD Guard for WooCommerce requires WooCommerce to be installed and active.', 'techseba-cod-guard-for-woocommerce' );
			?>
		</p>
	</div>
	<?php
}
