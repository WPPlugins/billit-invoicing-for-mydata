<?php
/**
 * Manual, on-demand bulk product sync: pushes every published product to Billit
 * so a shop that connected AFTER its catalog already existed can back-fill it.
 *
 * Deliberately manual (a button), never automatic on connect: only an
 * authenticated admin can trigger it, so a misconfigured or hostile connect
 * cannot make the site flood Billit with its whole catalog.
 *
 * @package BillitWoo
 */

// phpcs:disable WordPress.Files.FileName -- filename intentionally matches the class name
// (BillitWoo\ProductSync), per the tiny spl_autoload_register in the main plugin file.

namespace BillitWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the "sync products" admin-post button to a batched Action Scheduler run.
 */
class ProductSync {

	/**
	 * The admin-post action fired by the settings button.
	 *
	 * @var string
	 */
	public const SYNC_ACTION = 'billit_woo_sync_products';

	/**
	 * Action Scheduler hook each batch runs under.
	 *
	 * @var string
	 */
	public const BATCH_HOOK = 'billit_woo_sync_products_batch';

	/**
	 * Products pushed per scheduled batch. Small enough that one batch never
	 * ties up a queue runner, so even a very large catalog drains steadily.
	 *
	 * @var int
	 */
	private const BATCH_SIZE = 20;

	/**
	 * Action Scheduler group, shared with the order-push retries.
	 *
	 * @var string
	 */
	private const AS_GROUP = 'billit-woo';

	/**
	 * The Billit connection.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * The product pusher (reused from the save-driven hooks).
	 *
	 * @var ProductHooks
	 */
	private ProductHooks $product_hooks;

	/**
	 * Constructor.
	 *
	 * @param Connection   $connection    The Billit connection.
	 * @param ProductHooks $product_hooks The product pusher.
	 */
	public function __construct( Connection $connection, ProductHooks $product_hooks ) {
		$this->connection    = $connection;
		$this->product_hooks = $product_hooks;
	}

	/**
	 * Wire the button handler and the batch runner.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::SYNC_ACTION, [ $this, 'handle_sync_request' ] );
		add_action( self::BATCH_HOOK, [ $this, 'run_batch' ] );
	}

	/**
	 * Admin-post handler for the "sync products" button: verify nonce + cap,
	 * schedule the batches, and redirect back with the queued count (-1 when
	 * not connected).
	 *
	 * @return void
	 */
	public function handle_sync_request(): void {
		check_admin_referer( self::SYNC_ACTION );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'billit-invoicing-for-mydata' ) );
		}

		$count = $this->connection->is_connected() ? $this->schedule_all() : -1;

		wp_safe_redirect(
			add_query_arg(
				'billit_woo_synced',
				$count,
				admin_url( 'admin.php?page=wc-settings&tab=billit' )
			)
		);
		$this->terminate();
	}

	/**
	 * Schedule one async Action Scheduler batch per chunk of published product
	 * ids. Returns the number of products queued.
	 *
	 * @return int
	 */
	public function schedule_all(): int {
		$ids = wc_get_products(
			[
				'status' => 'publish',
				'limit'  => -1,
				'return' => 'ids',
			]
		);

		foreach ( array_chunk( $ids, self::BATCH_SIZE ) as $chunk ) {
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::BATCH_HOOK, [ $chunk ], self::AS_GROUP );
			} else {
				$this->run_batch( $chunk );
			}
		}

		return count( $ids );
	}

	/**
	 * Push one batch of products. Registered as the Action Scheduler callback.
	 *
	 * @param array<int, int|string> $product_ids The product ids in this batch.
	 * @return void
	 */
	public function run_batch( array $product_ids ): void {
		foreach ( $product_ids as $product_id ) {
			$this->product_hooks->push_product_by_id( (int) $product_id );
		}
	}

	/**
	 * Thin wrapper around exit so the admin-post handler is unit-testable.
	 *
	 * @return void
	 */
	protected function terminate(): void {
		exit;
	}
}
