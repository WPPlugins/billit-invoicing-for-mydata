<?php // phpcs:ignore Squiz.Commenting.FileComment.MissingPackageTag -- this doc comment is
// the required WordPress plugin header block; its exact content/order is mandated and not
// a free-form file docblock, so it intentionally has no @package tag. (Must sit on the
// opening tag's own line: a disable/enable pair placed around the docblock instead makes
// the sniff misdetect the docblock entirely, per Squiz.Commenting.FileComment's `$ignore`
// handling of the token immediately preceding it).
/**
 * Plugin Name: Billit Invoicing for myDATA
 * Plugin URI: https://billit.io
 * Description: Αυτόματα παραστατικά myDATA για παραγγελίες WooCommerce μέσω Billit.
 * Version: 1.0.1
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * Author: Billit
 * License: GPL-2.0-or-later
 * Text Domain: billit-invoicing-for-mydata
 * Domain Path: /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'BILLIT_WOO_VERSION', '1.0.1' );
define( 'BILLIT_WOO_FILE', __FILE__ );
define( 'BILLIT_WOO_DIR', plugin_dir_path( __FILE__ ) );

spl_autoload_register(
	// phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.classFound -- `$class` here is the clearest name for an spl_autoload_register callback and does not collide with the `class` keyword in this context.
	function ( $class ) {
		if ( 0 !== strpos( $class, 'BillitWoo\\' ) ) {
			return;
		}
		$relative = substr( $class, strlen( 'BillitWoo\\' ) );
		$path     = BILLIT_WOO_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( file_exists( $path ) ) {
			require $path;
		}
	}
);

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Billit Invoicing for myDATA requires WooCommerce to be active.', 'billit-invoicing-for-mydata' ) . '</p></div>';
				}
			);
			return;
		}
		\BillitWoo\Plugin::instance()->init();
	}
);
