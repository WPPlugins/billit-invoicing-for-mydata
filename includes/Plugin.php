<?php
/**
 * Main plugin singleton.
 *
 * @package BillitWoo
 */

// phpcs:disable WordPress.Files.FileName -- filename intentionally matches the class name
// (BillitWoo\Plugin), per the tiny spl_autoload_register in the main plugin file.

namespace BillitWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Boots and wires up the plugin's components.
 */
class Plugin {

	/**
	 * The singleton instance.
	 *
	 * @var ?Plugin
	 */
	private static ?Plugin $instance = null;

	/**
	 * Get (and lazily create) the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialise the plugin. Later tasks will register components here.
	 *
	 * @return void
	 */
	public function init(): void {

		$connection = new Connection();
		$dispatcher = new OrderDispatcher( $connection );
		$rest_api   = new RestApi( $connection );

		$product_hooks = new ProductHooks( $connection );

		( new Settings( $connection ) )->register();
		$rest_api->register();
		( new CheckoutFields() )->register();
		$dispatcher->register();
		$product_hooks->register();
		( new ProductSync( $connection, $product_hooks ) )->register();
		( new StatusDisplay( $connection, $dispatcher, $rest_api ) )->register();

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_checkout_assets' ] );
	}

	/**
	 * Enqueue the ΑΦΜ autofill / conditional-visibility script on checkout
	 * pages only, localized with the REST URL and a `wp_rest` nonce (works
	 * for logged-out checkout visitors).
	 *
	 * @return void
	 */
	public function enqueue_checkout_assets(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}

		wp_enqueue_script(
			'billit-woo-checkout',
			plugins_url( 'assets/js/checkout.js', BILLIT_WOO_FILE ),
			[],
			BILLIT_WOO_VERSION,
			true
		);

		wp_localize_script(
			'billit-woo-checkout',
			'billitWooCheckout',
			[
				'restUrl' => esc_url_raw( rest_url() ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
			]
		);
	}
}
