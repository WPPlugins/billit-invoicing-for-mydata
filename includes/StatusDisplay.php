<?php
/**
 * Shows the Billit push status on the orders list/edit screens, offers a
 * manual Retry and a poll-fallback "check status" action, and appends the
 * invoice link to the customer email.
 *
 * @package BillitWoo
 */

// phpcs:disable WordPress.Files.FileName -- filename intentionally matches the class name
// (BillitWoo\StatusDisplay), per the tiny spl_autoload_register in the main plugin file.

namespace BillitWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Billit orders-list column, order metabox, the Retry/
 * check-status admin-post handlers, the customer-email invoice link, and the
 * reconnect-needed admin notice -- for both the legacy (`shop_order` post
 * type) and HPOS (`wc-orders`) admin screens.
 */
class StatusDisplay {

	/**
	 * Order meta key: the current Billit push status.
	 *
	 * @var string
	 */
	private const META_STATUS = '_billit_status';

	/**
	 * Order meta key: the myDATA MARK returned by Billit once issued.
	 *
	 * @var string
	 */
	private const META_MARK = '_billit_mark';

	/**
	 * Order meta key: the invoice/receipt view URL.
	 *
	 * @var string
	 */
	private const META_INVOICE_URL = '_billit_invoice_url';

	/**
	 * Order meta key: the last error message recorded on failure.
	 *
	 * @var string
	 */
	private const META_LAST_ERROR = '_billit_last_error';

	/**
	 * Order meta key: the revision last sent to Billit.
	 *
	 * @var string
	 */
	private const META_REVISION = '_billit_revision';

	/**
	 * The `_billit_status` values apply_order_status() will actually persist;
	 * used to gate the poll fallback so a stray/unexpected status from
	 * Billit's status endpoint is never blindly applied.
	 *
	 * @var array<int, string>
	 */
	private const KNOWN_STATUSES = [ 'issued', 'draft', 'pending' ];

	/**
	 * Admin-post action for the metabox's Retry button.
	 *
	 * @var string
	 */
	private const RETRY_ACTION = 'billit_woo_retry';

	/**
	 * Admin-post action for the metabox's "check status" (poll fallback) button.
	 *
	 * @var string
	 */
	private const CHECK_STATUS_ACTION = 'billit_woo_check_status';

	/**
	 * The orders-list column key.
	 *
	 * @var string
	 */
	private const COLUMN = 'billit_woo_status';

	/**
	 * The metabox id.
	 *
	 * @var string
	 */
	private const META_BOX_ID = 'billit-woo-status';

	/**
	 * The connection used for the poll-fallback signed GET.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * The dispatcher Retry re-pushes the order through.
	 *
	 * @var OrderDispatcher
	 */
	private OrderDispatcher $dispatcher;

	/**
	 * The REST API instance whose apply_order_status() the poll fallback reuses.
	 *
	 * @var RestApi
	 */
	private RestApi $rest_api;

	/**
	 * Constructor.
	 *
	 * @param Connection      $connection The connection used for the poll-fallback signed GET.
	 * @param OrderDispatcher $dispatcher The dispatcher Retry re-pushes the order through.
	 * @param RestApi         $rest_api   The REST API instance whose apply_order_status() the poll fallback reuses.
	 */
	public function __construct( Connection $connection, OrderDispatcher $dispatcher, RestApi $rest_api ) {
		$this->connection = $connection;
		$this->dispatcher = $dispatcher;
		$this->rest_api   = $rest_api;
	}

	/**
	 * Wire the orders-list column, metabox, admin-post handlers, email link,
	 * and reconnect notice -- for both legacy and HPOS screens.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'manage_edit-shop_order_columns', [ $this, 'add_column' ] );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', [ $this, 'add_column' ] );
		add_action( 'manage_shop_order_posts_custom_column', [ $this, 'render_column' ], 10, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', [ $this, 'render_column' ], 10, 2 );

		add_action( 'add_meta_boxes', [ $this, 'register_meta_box' ] );

		add_action( 'admin_post_' . self::RETRY_ACTION, [ $this, 'handle_retry' ] );
		add_action( 'admin_post_' . self::CHECK_STATUS_ACTION, [ $this, 'handle_check_status' ] );

		add_action( 'woocommerce_email_after_order_table', [ $this, 'render_email_link' ], 10, 4 );

		add_action( 'admin_notices', [ $this, 'render_reconnect_notice' ] );
	}

	/**
	 * Add the «Billit» column to the orders list (legacy and HPOS share this
	 * callback -- both filters pass the same `$columns` shape).
	 *
	 * @param array<string, string> $columns Existing orders-list columns.
	 * @return array<string, string>
	 */
	public function add_column( array $columns ): array {
		$columns[ self::COLUMN ] = __( 'Billit', 'billit-invoicing-for-mydata' );

		return $columns;
	}

	/**
	 * Render the «Billit» column cell: legacy passes a post ID, HPOS passes
	 * the WC_Order directly -- wc_get_order() normalises either.
	 *
	 * @param string              $column          The column being rendered.
	 * @param int|\WC_Order|mixed $post_or_order The post ID (legacy) or order (HPOS).
	 * @return void
	 */
	public function render_column( string $column, $post_or_order ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$order = wc_get_order( $post_or_order );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$status = (string) $order->get_meta( self::META_STATUS );

		switch ( $status ) {
			case 'issued':
				printf(
					'<a href="%1$s">%2$s</a>',
					esc_url( (string) $order->get_meta( self::META_INVOICE_URL ) ),
					esc_html( '✓ ' . $order->get_meta( self::META_MARK ) )
				);
				break;

			case 'draft':
				printf(
					'<a href="%1$s">%2$s</a>',
					esc_url( (string) $order->get_meta( self::META_INVOICE_URL ) ),
					esc_html__( 'Πρόχειρο — χρειάζεται έλεγχο', 'billit-invoicing-for-mydata' )
				);
				break;

			case 'pending':
			case 'sent':
				echo esc_html__( 'Σε αναμονή', 'billit-invoicing-for-mydata' );
				break;

			case 'failed':
				printf(
					'<span title="%1$s">%2$s</span>',
					esc_attr( (string) $order->get_meta( self::META_LAST_ERROR ) ),
					esc_html__( 'Απέτυχε', 'billit-invoicing-for-mydata' )
				);
				break;

			default:
				echo '&mdash;';
				break;
		}
	}

	/**
	 * Register the metabox on both the legacy `shop_order` edit screen and
	 * the HPOS `wc-orders` edit screen.
	 *
	 * @return void
	 */
	public function register_meta_box(): void {
		add_meta_box(
			self::META_BOX_ID,
			__( 'Billit', 'billit-invoicing-for-mydata' ),
			[ $this, 'render_meta_box' ],
			[ 'shop_order', wc_get_page_screen_id( 'shop-order' ) ],
			'side'
		);
	}

	/**
	 * Render the metabox: status/MARK/invoice link/last error, and
	 * (capability-gated) the Retry and check-status buttons.
	 *
	 * @param int|\WC_Order|mixed $post_or_order The post (legacy) or order (HPOS) the metabox was registered for.
	 * @return void
	 */
	public function render_meta_box( $post_or_order ): void {
		$order = wc_get_order( $post_or_order );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$order_id = $order->get_id();
		$status   = (string) $order->get_meta( self::META_STATUS );
		$mark     = (string) $order->get_meta( self::META_MARK );
		$url      = (string) $order->get_meta( self::META_INVOICE_URL );
		$error    = (string) $order->get_meta( self::META_LAST_ERROR );

		echo '<p><strong>' . esc_html__( 'Status', 'billit-invoicing-for-mydata' ) . ':</strong> ' . esc_html( '' === $status ? '—' : $status ) . '</p>';

		if ( '' !== $mark ) {
			echo '<p><strong>MARK:</strong> ' . esc_html( $mark ) . '</p>';
		}

		if ( '' !== $url ) {
			printf(
				'<p><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>',
				esc_url( $url ),
				esc_html__( 'Προβολή παραστατικού', 'billit-invoicing-for-mydata' )
			);
		}

		if ( 'failed' === $status && '' !== $error ) {
			echo '<p class="billit-woo-error">' . esc_html( $error ) . '</p>';
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// Retry re-sends the order to Billit. Offer it ONLY after a transport
		// failure — never once the invoice is issued (a MARK exists), drafted,
		// or cancelled, where a resend risks a duplicate document.
		if ( 'failed' === $status ) {
			$this->render_action_form( $order_id, self::RETRY_ACTION, __( 'Retry', 'billit-invoicing-for-mydata' ) );
		}

		// "Check status" only polls Billit read-only, and helps only while the
		// outcome is still in flight (no MARK yet).
		if ( in_array( $status, array( 'pending', 'sent', 'failed' ), true ) ) {
			$this->render_action_form( $order_id, self::CHECK_STATUS_ACTION, __( 'Έλεγχος κατάστασης', 'billit-invoicing-for-mydata' ) );
		}
	}

	/**
	 * Render one of the metabox's admin-post actions (Retry / check status) as a
	 * nonce-protected link rather than a form.
	 *
	 * WordPress renders meta boxes INSIDE the order-edit screen's own <form>, so a
	 * nested <form> here would close that outer form early and break WooCommerce's
	 * "Update" button. A GET link to admin-post.php carries the same action,
	 * order_id and nonce; the handlers read them from $_REQUEST and verify the
	 * nonce with check_admin_referer(), which works for GET.
	 *
	 * @param int    $order_id The order the action acts on.
	 * @param string $action   The admin-post action name.
	 * @param string $label    The button label.
	 * @return void
	 */
	private function render_action_form( int $order_id, string $action, string $label ): void {
		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=' . rawurlencode( $action ) . '&order_id=' . $order_id ),
			$action . '_' . $order_id
		);

		printf(
			'<p><a href="%1$s" class="button button-secondary">%2$s</a></p>',
			esc_url( $url ),
			esc_html( $label )
		);
	}

	/**
	 * Admin-post handler for the Retry button: verify the nonce+cap, then
	 * bump the revision and re-push via process_retry(), and redirect back.
	 *
	 * @return void
	 */
	public function handle_retry(): void {
		$order_id = isset( $_REQUEST['order_id'] ) ? absint( $_REQUEST['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified immediately below via check_admin_referer().

		check_admin_referer( self::RETRY_ACTION . '_' . $order_id );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'billit-invoicing-for-mydata' ) );
		}

		$this->process_retry( $order_id );

		wp_safe_redirect( $this->redirect_url( $order_id, 'billit_woo_retried' ) );
		$this->terminate();
	}

	/**
	 * Bump `_billit_revision`, reset the status to pending, and re-push the
	 * order. Public/separated from handle_retry() so it can be exercised
	 * directly without a real admin-post round trip.
	 *
	 * Cancels any already-queued Action Scheduler retry for this order
	 * first (F2): otherwise a stale automatic retry queued from an earlier
	 * failed attempt could still fire later and, depending on timing,
	 * duplicate or clash with this manual push. Resetting the status to
	 * "pending" here (rather than leaving it "failed") is what keeps this
	 * push_order() call itself from being caught by push_order()'s own
	 * stale-push guard, which only refuses a pending order.push when the
	 * status is already sent/issued/draft/cancelled.
	 *
	 * @param int $order_id The order to retry.
	 * @return void
	 */
	public function process_retry( int $order_id ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$this->dispatcher->unschedule_pending_retries( $order_id );

		$order->update_meta_data( self::META_REVISION, ( (int) $order->get_meta( self::META_REVISION ) ) + 1 );
		$order->update_meta_data( self::META_STATUS, 'pending' );
		$order->save();

		$this->dispatcher->push_order( $order_id, 0 );
	}

	/**
	 * Admin-post handler for the "check status" (poll fallback) button:
	 * verify the nonce+cap, poll Billit via process_check_status(), and
	 * redirect back.
	 *
	 * @return void
	 */
	public function handle_check_status(): void {
		$order_id = isset( $_REQUEST['order_id'] ) ? absint( $_REQUEST['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified immediately below via check_admin_referer().

		check_admin_referer( self::CHECK_STATUS_ACTION . '_' . $order_id );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'billit-invoicing-for-mydata' ) );
		}

		$this->process_check_status( $order_id );

		wp_safe_redirect( $this->redirect_url( $order_id, 'billit_woo_checked' ) );
		$this->terminate();
	}

	/**
	 * Poll Billit's order-status endpoint directly (bypassing the normal
	 * webhook push) and apply the result via RestApi::apply_order_status().
	 * Public/separated from handle_check_status() so it can be exercised
	 * directly without a real admin-post round trip.
	 *
	 * @param int $order_id The order to check.
	 * @return void
	 */
	public function process_check_status( int $order_id ): void {
		$base = $this->connection->get_base();

		if ( null === $base ) {
			return;
		}

		$result = $this->connection->get_signed(
			$base . '/woocommerce-order-status',
			[
				'site_url' => home_url(),
				'order_id' => (string) $order_id,
			]
		);

		if ( is_wp_error( $result ) || 200 !== $result['code'] ) {
			return;
		}

		$status = $result['body']['status'] ?? '';

		if ( ! in_array( $status, self::KNOWN_STATUSES, true ) ) {
			return;
		}

		$this->rest_api->apply_order_status( array_merge( $result['body'], [ 'order_id' => $order_id ] ) );
	}

	/**
	 * Append the invoice link to the customer order-confirmation/status
	 * emails, when the merchant enabled it and the order has one. Plain-text
	 * emails (`$plain_text`) get a bare label-plus-URL line -- printing the
	 * HTML `<a>` markup used for the HTML version would inject raw tags into
	 * a plain-text body instead of a clickable link.
	 *
	 * @param \WC_Order  $order         The order the email is for.
	 * @param bool       $sent_to_admin Whether this copy is the admin notification (never gets the link).
	 * @param bool       $plain_text    Whether this is the plain-text version of the email.
	 * @param ?\WC_Email $email         The email object being rendered (unused; part of the hook's signature).
	 * @return void
	 */
	public function render_email_link( \WC_Order $order, bool $sent_to_admin, bool $plain_text = false, $email = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $email is part of the woocommerce_email_after_order_table hook's fixed signature, unused here.
		if ( $sent_to_admin ) {
			return;
		}

		if ( 'yes' !== get_option( 'billit_woo_email_link', 'no' ) ) {
			return;
		}

		$url = (string) $order->get_meta( self::META_INVOICE_URL );

		if ( '' === $url ) {
			return;
		}

		if ( $plain_text ) {
			// esc_url_raw(), not esc_url(): the latter HTML-entity-encodes "&"
			// for display context, which would print literal "&#038;" in a
			// plain-text body instead of a working URL.
			echo esc_html__( 'Το παραστατικό σας:', 'billit-invoicing-for-mydata' ) . ' ' . esc_url_raw( $url ) . "\n\n";
			return;
		}

		printf(
			'<p>%1$s <a href="%2$s">%3$s</a></p>',
			esc_html__( 'Το παραστατικό σας:', 'billit-invoicing-for-mydata' ),
			esc_url( $url ),
			esc_html( $url )
		);
	}

	/**
	 * Render the dismissible "needs reconnect" admin notice when Billit's
	 * verification ping has flagged the stored credentials as invalid.
	 *
	 * @return void
	 */
	public function render_reconnect_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( 1 !== (int) get_option( 'billit_woo_reconnect_needed' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error is-dismissible"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'Billit Invoicing for myDATA: the connection needs to be re-established.', 'billit-invoicing-for-mydata' ),
			esc_url( admin_url( 'admin.php?page=wc-settings&tab=billit' ) ),
			esc_html__( 'Reconnect', 'billit-invoicing-for-mydata' )
		);
	}

	/**
	 * The URL to redirect back to after an admin-post action: the order's
	 * edit screen (HPOS-safe), with a notice query arg appended.
	 *
	 * @param int    $order_id The order just acted on.
	 * @param string $notice   The notice query arg value.
	 * @return string
	 */
	private function redirect_url( int $order_id, string $notice ): string {
		return add_query_arg( 'billit_woo_notice', $notice, \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url( $order_id ) );
	}

	/**
	 * Thin wrapper around `exit` so the admin-post handlers are unit-
	 * testable: tests override this via a partial mock instead of a real
	 * `exit` terminating the test process.
	 *
	 * @return void
	 */
	protected function terminate(): void {
		exit;
	}
}
