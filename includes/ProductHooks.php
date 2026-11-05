<?php
/**
 * Pushes WooCommerce product creates/updates to Billit as product.push
 * events, and trashes/deletes as product.deleted, so Billit can match
 * invoice line items against known products.
 *
 * @package BillitWoo
 */

// phpcs:disable WordPress.Files.FileName -- filename intentionally matches the class name
// (BillitWoo\ProductHooks), per the tiny spl_autoload_register in the main plugin file.

namespace BillitWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Wires WooCommerce product save/trash/delete hooks to a signed push to
 * Billit. Fire-and-forget: any failure is logged and swallowed rather than
 * thrown, since a broken push must never break the product-edit screen --
 * products re-sync on the next save, and Billit tolerates an unknown
 * product id by drafting the line item instead of rejecting it.
 */
class ProductHooks {

	/**
	 * Seconds a rapid double-save is debounced for, so e.g. Woo firing
	 * `woocommerce_new_product` and then `woocommerce_update_product` for
	 * the same save sends at most one push.
	 *
	 * @var int
	 */
	private const DEBOUNCE_SECONDS = 5;

	/**
	 * `WC_Data::get_changes()` keys that mean "only stock/sales bookkeeping
	 * changed" -- the safe-to-skip subset for `handle_product_saved()`'s
	 * stock-only guard (see its docblock). Anything outside this set (a real
	 * catalog field: name, price, sku, description, status, ...) still pushes.
	 *
	 * `date_modified` is included defensively: nothing in this codebase sets
	 * it explicitly, but a stock-only batch job that also bumps it must still
	 * be treated as stock-only.
	 *
	 * @var array<int, string>
	 */
	private const STOCK_ONLY_CHANGE_PROPS = [ 'stock_quantity', 'stock_status', 'total_sales', 'date_modified' ];

	/**
	 * The connection used to send signed requests to Billit.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * The changed-prop names captured from the current `WC_Product::save()`
	 * call's `woocommerce_before_product_object_save` action, keyed by
	 * `spl_object_id()` of the product instance -- read (and discarded) by
	 * `handle_product_saved()`, which fires later in the same `save()` call
	 * with the identical object instance. `WC_Data::apply_changes()` (called
	 * by the data store between these two hooks) clears `get_changes()`
	 * before `woocommerce_new_product`/`woocommerce_update_product` fire, so
	 * that changeset must be captured here, earlier, or it's unrecoverable.
	 *
	 * @var array<int, array<int, string>>
	 */
	private array $pending_changes = [];

	/**
	 * Constructor.
	 *
	 * @param Connection $connection The connection used to send signed requests to Billit.
	 */
	public function __construct( Connection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Wire the product save/trash/delete triggers.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_before_product_object_save', [ $this, 'capture_pending_changes' ] );
		add_action( 'woocommerce_new_product', [ $this, 'handle_product_saved' ], 10, 2 );
		add_action( 'woocommerce_update_product', [ $this, 'handle_product_saved' ], 10, 2 );
		add_action( 'wp_trash_post', [ $this, 'handle_post_deleted' ] );
		add_action( 'before_delete_post', [ $this, 'handle_post_deleted' ] );
	}

	/**
	 * Capture the product's pending changeset before the data store applies
	 * and clears it, for `handle_product_saved()`'s stock-only guard to read
	 * once the corresponding new/update action fires later in the same
	 * `save()` call.
	 *
	 * @param \WC_Product $product The product about to be saved.
	 * @return void
	 */
	public function capture_pending_changes( \WC_Product $product ): void {
		$this->pending_changes[ spl_object_id( $product ) ] = array_keys( $product->get_changes() );
	}

	/**
	 * Push a product.push event for a newly created or updated product,
	 * debounced against a rapid double-save on the same product id. The
	 * entire payload-build-and-send path runs inside the fire-and-forget
	 * guard -- a throw from a product getter or a WC_Tax call must never
	 * escape into the product-save flow any more than a transport failure
	 * would.
	 *
	 * Returns early, before any of that, when the save's changeset is a
	 * subset of STOCK_ONLY_CHANGE_PROPS -- this hook also fires from
	 * `wc_update_product_stock()`, which WooCommerce calls on every checkout
	 * stock reduction, so without this guard a purchase blocks on one
	 * inline, 15s-timeout HTTP push per line item. A missing/unknown
	 * changeset (`capture_pending_changes()` didn't run first, which
	 * shouldn't happen but isn't guaranteed by any contract) fails open --
	 * it still pushes, matching this method's existing fire-and-forget
	 * philosophy of never silently dropping a product Billit should know
	 * about.
	 *
	 * @param int         $product_id The saved product's id.
	 * @param \WC_Product $product    The saved product.
	 * @return void
	 */
	public function handle_product_saved( int $product_id, \WC_Product $product ): void {
		$changed = $this->pending_changes[ spl_object_id( $product ) ] ?? null;
		unset( $this->pending_changes[ spl_object_id( $product ) ] );

		if ( null !== $changed && [] === array_diff( $changed, self::STOCK_ONLY_CHANGE_PROPS ) ) {
			return;
		}

		$endpoint = $this->connected_endpoint();

		if ( null === $endpoint ) {
			return;
		}

		$debounce_key = 'billit_woo_product_push_' . $product_id;

		if ( false !== get_transient( $debounce_key ) ) {
			return;
		}

		set_transient( $debounce_key, 1, self::DEBOUNCE_SECONDS );

		try {
			$this->send( $endpoint, $this->product_push_payload( $product ) );
		} catch ( \Throwable $e ) {
			$this->log_failure( sprintf( 'threw: %s', $e->getMessage() ) );
		}
	}

	/**
	 * Push a single product to Billit by id, bypassing the save-flow debounce
	 * and stock-only guard. Used by the manual bulk-sync (ProductSync) to
	 * back-fill products that existed before the store connected. Fire-and-
	 * forget like the save-driven push: a missing product or a throw is
	 * logged and swallowed, never propagated to the caller's batch loop.
	 *
	 * @param int $product_id The product to push.
	 * @return void
	 */
	public function push_product_by_id( int $product_id ): void {
		$endpoint = $this->connected_endpoint();

		if ( null === $endpoint ) {
			return;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		try {
			$this->send( $endpoint, $this->product_push_payload( $product ) );
		} catch ( \Throwable $e ) {
			$this->log_failure( sprintf( 'threw: %s', $e->getMessage() ) );
		}
	}

	/**
	 * Build the product.push envelope for a product.
	 *
	 * @param \WC_Product $product The product to serialize.
	 * @return array<string, mixed>
	 */
	private function product_push_payload( \WC_Product $product ): array {
		$product_id = $product->get_id();

		return $this->build_envelope(
			'product.push',
			$product_id,
			[
				'id'        => $product_id,
				'sku'       => $product->get_sku(),
				'name'      => $product->get_name(),
				'price'     => $this->price_for( $product ),
				'tax_class' => $product->get_tax_class(),
				'tax_rate'  => $this->tax_rate_for( $product ),
				'status'    => $product->get_status(),
			]
		);
	}

	/**
	 * Push a product.deleted event when a `product` post is trashed or
	 * permanently deleted. Guarded to the `product` post type since both
	 * `wp_trash_post` and `before_delete_post` fire for every post type.
	 * The payload build and send both run inside the fire-and-forget guard.
	 *
	 * @param int $post_id The post being trashed/deleted.
	 * @return void
	 */
	public function handle_post_deleted( int $post_id ): void {
		if ( 'product' !== get_post_type( $post_id ) ) {
			return;
		}

		$endpoint = $this->connected_endpoint();

		if ( null === $endpoint ) {
			return;
		}

		try {
			$payload = $this->build_envelope( 'product.deleted', $post_id, [ 'id' => $post_id ] );

			$this->send( $endpoint, $payload );
		} catch ( \Throwable $e ) {
			$this->log_failure( sprintf( 'threw: %s', $e->getMessage() ) );
		}
	}

	/**
	 * The stored Billit endpoint, or null when the site isn't connected --
	 * the shared "not connected → no request at all" guard for both
	 * handlers.
	 *
	 * @return ?string
	 */
	private function connected_endpoint(): ?string {
		if ( ! $this->connection->is_connected() ) {
			return null;
		}

		return $this->connection->get_endpoint();
	}

	/**
	 * Build the contract envelope shared by both events.
	 *
	 * @param string               $event The event name, "product.push" or "product.deleted".
	 * @param int                  $id    The product id, used in the idempotency key.
	 * @param array<string, mixed> $data  The event-specific data payload.
	 * @return array<string, mixed>
	 */
	private function build_envelope( string $event, int $id, array $data ): array {
		return [
			'schema_version'  => 1,
			'event'           => $event,
			'site_url'        => home_url(),
			'plugin_version'  => BILLIT_WOO_VERSION,
			'wc_version'      => WC()->version,
			'idempotency_key' => sprintf( '%s:product:%d:v1', wp_parse_url( home_url(), PHP_URL_HOST ), $id ),
			'data'            => $data,
		];
	}

	/**
	 * The 2-decimal-string catalog price for a product: `get_price()` rather
	 * than `get_regular_price()`, so a WC_Product_Variable parent (whose own
	 * regular_price is always empty) reports its variations' minimum price
	 * instead of `""`. Falls back to `0` when even that is empty (no price
	 * set at all), since the contract's `price` field is always a 2-decimal
	 * string -- invoice line prices come from the order payload, this field
	 * is catalog metadata only.
	 *
	 * @param \WC_Product $product The product to resolve a catalog price for.
	 * @return string
	 */
	private function price_for( \WC_Product $product ): string {
		$price = $product->get_price();

		return (string) wc_format_decimal( '' !== $price ? $price : 0, 2 );
	}

	/**
	 * The percent-string tax rate for a product's tax class: the first row
	 * from `WC_Tax::get_rates_for_tax_class()` for that class (an empty
	 * class means "standard"), or `""` if that class has no rate rows
	 * configured. A non-standard class is never backfilled with the
	 * standard rate -- an exempt/reduced class with no rows configured
	 * means "no rate known for this class", not "assume standard".
	 *
	 * @param \WC_Product $product The product to resolve a tax rate for.
	 * @return string
	 */
	private function tax_rate_for( \WC_Product $product ): string {
		$rates = \WC_Tax::get_rates_for_tax_class( $product->get_tax_class() );

		if ( empty( $rates ) ) {
			return '';
		}

		$percent = \WC_Tax::get_rate_percent_value( reset( $rates ) );

		return rtrim( rtrim( number_format( (float) $percent, 4, '.', '' ), '0' ), '.' );
	}

	/**
	 * Send the payload to Billit, logging (never throwing) on a transport
	 * failure or a non-2xx response.
	 *
	 * @param string               $endpoint The Billit endpoint to POST to.
	 * @param array<string, mixed> $payload  The envelope to send.
	 * @return void
	 */
	private function send( string $endpoint, array $payload ): void {
		$result = $this->connection->post_signed( $endpoint, $payload );

		if ( is_wp_error( $result ) ) {
			$this->log_failure( sprintf( 'failed: %s', $result->get_error_message() ) );
			return;
		}

		if ( $result['code'] >= 400 ) {
			$this->log_failure( sprintf( 'rejected with status %d', $result['code'] ) );
		}
	}

	/**
	 * Log a fire-and-forget push failure. Never throws.
	 *
	 * @param string $message The failure detail to log.
	 * @return void
	 */
	private function log_failure( string $message ): void {
		// Only write to the log when the site asked for debug output --
		// wordpress.org rejects plugins that log unconditionally in production.
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- fire-and-forget push failure, no order note to attach it to.
		error_log( 'Billit: product push ' . $message );
	}
}
