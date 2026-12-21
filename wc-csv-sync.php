<?php
/**
 * Plugin Name:          CSV Sync for WooCommerce
 * Plugin URI:           https://github.com/Erothan-11/wc-csv-sync
 * Description:          Update price, sale price, stock and status of existing products from a supplier CSV, with a preview, batch processing, a downloadable report and one-click revert.
 * Version:              1.0.0
 * Requires at least:    6.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Fran Rudes
 * Author URI:           https://github.com/Erothan-11
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          wc-csv-sync
 * Domain Path:          /languages
 * WC requires at least: 7.0
 * WC tested up to:      11.4
 *
 * Copyright (c) 2026 Fran Rudes (@Erothan-11)
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * @package WC_CSV_Sync
 */

defined( 'ABSPATH' ) || exit;

define( 'WCCS_VERSION', '1.0.0' );
define( 'WCCS_FILE', __FILE__ );
define( 'WCCS_DIR', plugin_dir_path( __FILE__ ) );

require_once WCCS_DIR . 'includes/class-wccs-parser.php';
require_once WCCS_DIR . 'includes/class-wccs-fields.php';
require_once WCCS_DIR . 'includes/class-wccs-store.php';
require_once WCCS_DIR . 'includes/class-wccs-planner.php';
require_once WCCS_DIR . 'includes/class-wccs-applier.php';
require_once WCCS_DIR . 'includes/class-wccs-report.php';
require_once WCCS_DIR . 'includes/class-wccs-admin.php';

register_activation_hook( __FILE__, array( 'WCCS_Store', 'install' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WCCS_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WCCS_FILE, true );
		}
	}
);

add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'wc-csv-sync', false, dirname( plugin_basename( WCCS_FILE ) ) . '/languages' );
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					if ( current_user_can( 'activate_plugins' ) ) {
						echo '<div class="notice notice-warning"><p>' . esc_html__( 'CSV Sync for WooCommerce needs WooCommerce to be installed and active.', 'wc-csv-sync' ) . '</p></div>';
					}
				}
			);
			return;
		}

		WCCS_Store::maybe_install();
		WCCS_Applier::init();
		if ( is_admin() ) {
			WCCS_Admin::init();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once WCCS_DIR . 'includes/class-wccs-cli.php';
			WP_CLI::add_command( 'csv-sync', 'WCCS_CLI' );
		}
	}
);
