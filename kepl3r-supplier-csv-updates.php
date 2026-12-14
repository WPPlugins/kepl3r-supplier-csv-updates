<?php
/**
 * Plugin Name: Kepl3r Supplier CSV Updates for WooCommerce
 * Description: Preview a supplier CSV, update WooCommerce products and undo eligible changes from the import history.
 * Version: 1.0.2
 * Requires at least: 6.6
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 9.1
 * WC tested up to: 11.3
 * Author: kepl3r
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: kepl3r-supplier-csv-updates
 *
 * @package Kepl3rSupplierCSV
 */
namespace Kepl3rSupplierCSV;

defined( 'ABSPATH' ) || exit;
define( 'KEPL3R_CSV_FILE', __FILE__ );
define( 'KEPL3R_CSV_VERSION', '1.0.2' );

require_once __DIR__ . '/includes/class-store.php';
require_once __DIR__ . '/includes/class-observer.php';

register_activation_hook( __FILE__, static function ( $network_wide ) {
	if ( defined( 'SLFREE_FILE' ) ) {
		wp_die( esc_html__( 'Deactivate the earlier Supplier Ledger free plugin before activating Kepl3r Supplier CSV Updates. Your import history will be retained.', 'kepl3r-supplier-csv-updates' ) );
	}
	Store::activate( $network_wide );
} );
register_deactivation_hook( __FILE__, static function () {
	if ( ! defined( 'SLFREE_FILE' ) ) {
		Store::deactivate();
	}
} );
add_action( 'before_woocommerce_init', static function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', KEPL3R_CSV_FILE, true );
	}
} );
add_action( 'plugins_loaded', static function () {
	if ( defined( 'SLFREE_FILE' ) ) {
		add_action( 'admin_notices', static function () {
			$screen = get_current_screen();
			if ( $screen && 'plugins' === $screen->base && current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'Both free importers are active. Deactivate the earlier Supplier Ledger free plugin to use Kepl3r Supplier CSV Updates.', 'kepl3r-supplier-csv-updates' ) . '</p></div>';
			}
		} );
		return;
	}
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	Observer::register();
	add_action( 'slfree_cleanup', array( Store::class, 'cleanup' ) );
	if ( is_admin() ) {
		require_once __DIR__ . '/includes/class-screen.php';
		// An earlier free build can clear the shared cleanup event when it is deactivated.
		add_action( 'admin_init', array( Store::class, 'ensure_cleanup_scheduled' ) );
		Screen::register();
		// Pro 1.0.0 uses the original version flag to show its link to manual import history.
		add_action( 'current_screen', static function ( $screen ) {
			if ( defined( 'SLI_VERSION' ) && preg_match( '/_page_supplier-ledger$/', $screen->id ) && ! defined( 'SLFREE_VERSION' ) ) {
				define( 'SLFREE_VERSION', KEPL3R_CSV_VERSION );
			}
		} );
	}
} );
