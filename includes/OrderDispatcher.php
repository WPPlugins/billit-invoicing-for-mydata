<?php
/**
 * Pushes orders to Billit on the configured status transition, handles
 * Billit's response codes, and retries transient failures via Action
 * Scheduler.
 *
 * @package BillitWoo
 */

// phpcs:disable WordPress.Files.FileName -- filename intentionally matches the class name
// (BillitWoo\OrderDispatcher), per the tiny spl_autoload_register in the main plugin file.

namespace BillitWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the order-status trigger to PayloadBuilder + a signed push to Billit,
 * handling the response and scheduling retries for transient failures.
 */
class OrderDispatcher {

	/**
	 * Delay in seconds before each successive retry attempt.
	 *
	 * @var array<int, int>
	 */
	public const RETRY_DELAYS = [ 60, 300, 1800, 7200, 43200 ];

	/**
	 * Action Scheduler hook name for a queued push/retry.
	 *
	 * @var string
	 */
	private const HOOK = 'billit_woo_push_order';

	/**
	 * Action Scheduler group for all Billit actions.
	 *
	 * @var string
	 */
	private const GROUP = 'billit-woo';

	/**
	 * `_billit_status` values that mean "Billit already has this order" --
	 * the don't-double-push guard.
	 *
	 * @var array<int, string>
	 */
	private const DELIVERED_STATUSES = [ 'sent', 'issued', 'draft' ];

	/**
	 * `_billit_status` values on which push_order() must refuse to send
	 * another order.push -- DELIVERED_STATUSES (Billit already has this
	 * order) plus "cancelled" (a stale queued retry must not resurrect an
	 * order that was cancelled in WooCommerce as a fresh push). Guards against
	 * F2's stale-retry double-send/downgrade: a retry scheduled while the
	 * order was still pending must become a no-op if the order was, by the
	 * time it fires, already pushed (or cancelled) some other way.
	 *
	 * @var array<int, string>
	 */
	private const STALE_PUSH_GUARD_STATUSES = [ 'sent', 'issued', 'draft', 'cancelled' ];

	/**
	 * Option name for the persistent "store disconnected in Billit" notice,
	 * flagged on a 410 response.
	 *
	 * @var string
	 */
	public const OPTION_DISCONNECTED_NOTICE = 'billit_woo_store_disconnected';

	/**
	 * Order meta key: the current Billit push status.
	 *
	 * @var string
	 */
	private const META_STATUS = '_billit_status';

	/**
	 * Order meta key: the number of push attempts made so far.
	 *
	 * @var string
	 */
	private const META_ATTEMPTS = '_billit_attempts';

	/**
	 * Order meta key: the revision last sent to Billit, used in the
	 * idempotency key.
	 *
	 * @var string
	 */
	private const META_REVISION = '_billit_revision';

	/**
	 * Order meta key: the last error message recorded on failure.
	 *
	 * @var string
	 */
	private const META_LAST_ERROR = '_billit_last_error';

	/**
	 * The connection used to send signed requests to Billit.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * Constructor.
	 *
	 * @param Connection $connection The connection used to send signed requests to Billit.
	 */
	public function __construct( Connection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Wire the order-status trigger and the Action Scheduler retry hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_order_status_changed', [ $this, 'handle_status_changed' ], 10, 3 );
		add_action( self::HOOK, [ $this, 'push_order' ], 10, 2 );
	}

	/**
	 * On the configured trigger status, push the order (guarded against
	 * double-pushing an already-delivered order).
	 *
	 * @param int    $order_id The order that changed status.
	 * @param string $from     The previous status.
	 * @param string $to       The new status.
	 * @return void
	 */
	public function handle_status_changed( int $order_id, string $from, string $to ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$status  = (string) $order->get_meta( self::META_STATUS );
		$trigger = get_option( 'billit_woo_trigger', 'completed' );

		if ( $to === $trigger && ( '' === $status || 'failed' === $status ) ) {
			$this->dispatch( $order );
		}
	}

	/**
	 * Push the order inline. The HTTP call is 15s-bounded (see
	 * Connection::post_signed()), so pushing inline keeps zero-config sites
	 * working without WP-Cron tuning; only retries go through Action Scheduler.
	 *
	 * @param \WC_Order $order The order to push.
	 * @return void
	 */
	private function dispatch( \WC_Order $order ): void {
		$this->push_order( $order->get_id(), 0 );
	}

	/**
	 * Build the payload and send it to Billit, handling the response:
	 * 202 sent; 401 failed + verification ping; 410 failed + disconnect
	 * notice; 422 failed; WP_Error/5xx retried via the Action Scheduler
	 * ladder until exhausted, then failed. Public so Task 8's Retry button
	 * and Action Scheduler both call it.
	 *
	 * Before any of that, a pending push is refused outright in two cases a
	 * stale queued retry can land on (F2/F3): the order was cancelled or
	 * refunded since the push was queued (nothing to send -- there was never
	 * a successful push to correct), or Billit already has this order some
	 * other way (STALE_PUSH_GUARD_STATUSES) -- e.g. a manual Retry (which
	 * itself resets the status to "pending" first, so it is never caught
	 * here) already delivered it before this queued retry got a chance to run.
	 *
	 * @param int $order_id The order to push.
	 * @param int $attempt  The current retry attempt (0 for the first try).
	 * @return void
	 */
	public function push_order( int $order_id, int $attempt = 0 ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		if ( $this->refuse_stale_push( $order, $attempt ) ) {
			return;
		}

		$endpoint = $this->connection->get_endpoint();

		if ( ! $this->connection->is_connected() || null === $endpoint ) {
			$this->mark_failed( $order, __( 'Not connected to Billit.', 'billit-invoicing-for-mydata' ) );
			return;
		}

		$revision = max( 1, (int) $order->get_meta( self::META_REVISION ) );
		$payload  = PayloadBuilder::for_order( $order, 'order.push', $revision );

		$result = $this->connection->post_signed( $endpoint, $payload );

		if ( is_wp_error( $result ) || $result['code'] >= 500 ) {
			$this->retry_or_fail( $order, $attempt );
			return;
		}

		switch ( $result['code'] ) {
			case 202:
				$order->update_meta_data( self::META_STATUS, 'sent' );
				$order->update_meta_data( self::META_REVISION, $revision );
				$order->update_meta_data( self::META_ATTEMPTS, 0 );
				$order->delete_meta_data( self::META_LAST_ERROR );
				$order->save();
				$order->add_order_note( __( 'Billit: pushed successfully.', 'billit-invoicing-for-mydata' ) );
				break;

			case 401:
				$this->mark_failed( $order, __( 'Billit rejected the request as unauthorized.', 'billit-invoicing-for-mydata' ) );
				$this->connection->verification_ping();
				break;

			case 410:
				$this->mark_failed( $order, __( 'This store is disconnected from Billit.', 'billit-invoicing-for-mydata' ) );
				update_option( self::OPTION_DISCONNECTED_NOTICE, 1 );
				break;

			case 422:
				$this->mark_failed( $order, $this->error_message( $result ) );
				break;

			default:
				$this->retry_or_fail( $order, $attempt );
				break;
		}
	}

	/**
	 * Whether a pending push must be refused (F2/F3): the order was cancelled
	 * or refunded since it was queued, or Billit already has this order
	 * (STALE_PUSH_GUARD_STATUSES). Any queued retries are cancelled either
	 * way, since neither case is ever correctable by trying again.
	 *
	 * @param \WC_Order $order   The order a push was about to be sent for.
	 * @param int       $attempt The current retry attempt, used only to
	 *                           decide whether the stale-status skip leaves
	 *                           an order note (a retry landing after the
	 *                           order was already delivered some other way
	 *                           is worth surfacing; attempt 0 never actually
	 *                           reaches this branch in practice, since
	 *                           dispatch()/process_retry() only call
	 *                           push_order(…, 0) when the status permits it).
	 * @return bool
	 */
	private function refuse_stale_push( \WC_Order $order, int $attempt ): bool {
		if ( in_array( $order->get_status(), [ 'cancelled', 'refunded' ], true ) ) {
			$this->unschedule_pending_retries( $order->get_id() );
			$order->add_order_note( __( 'Η παραγγελία ακυρώθηκε πριν την αποστολή — δεν εστάλη παραστατικό.', 'billit-invoicing-for-mydata' ) );
			return true;
		}

		$status = (string) $order->get_meta( self::META_STATUS );

		if ( in_array( $status, self::STALE_PUSH_GUARD_STATUSES, true ) ) {
			if ( $attempt > 0 ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: the order's current Billit status. */
						__( 'Billit: stale retry skipped — order is already "%s".', 'billit-invoicing-for-mydata' ),
						$status
					)
				);
			}
			return true;
		}

		return false;
	}

	/**
	 * Cancel every pending Action Scheduler retry queued for this order.
	 * `as_unschedule_all_actions()`'s own `$args` filter requires an exact
	 * match, which can't express "any attempt number for this order id" --
	 * queued retries vary only in their `$attempt` arg -- so this queries by
	 * hook+group instead and filters down to this order's actions itself,
	 * cancelling each one individually via its exact args.
	 *
	 * Public: StatusDisplay's manual Retry calls this before resetting the
	 * order to pending and re-pushing, so a stale automatic retry that was
	 * already queued (e.g. from an earlier failed attempt) can't land after
	 * the manual retry and duplicate/undo it.
	 *
	 * @param int $order_id The order whose queued retries should be cancelled.
	 * @return void
	 */
	public function unschedule_pending_retries( int $order_id ): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}

		$actions = as_get_scheduled_actions(
			[
				'hook'   => self::HOOK,
				'group'  => self::GROUP,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			]
		);

		foreach ( $actions as $action ) {
			$args = $action->get_args();

			if ( isset( $args[0] ) && $order_id === (int) $args[0] ) {
				as_unschedule_action( self::HOOK, $args, self::GROUP );
			}
		}
	}

	/**
	 * Schedule the next retry if the ladder isn't exhausted, otherwise mark
	 * the order permanently failed.
	 *
	 * @param \WC_Order $order   The order being pushed.
	 * @param int       $attempt The attempt that just failed.
	 * @return void
	 */
	private function retry_or_fail( \WC_Order $order, int $attempt ): void {
		if ( $attempt < count( self::RETRY_DELAYS ) ) {
			$order->update_meta_data( self::META_ATTEMPTS, $attempt + 1 );
			$order->save();

			as_schedule_single_action(
				time() + self::RETRY_DELAYS[ $attempt ],
				self::HOOK,
				[ $order->get_id(), $attempt + 1 ],
				self::GROUP
			);
			return;
		}

		$this->mark_failed( $order, __( 'Billit did not respond after multiple attempts.', 'billit-invoicing-for-mydata' ) );
	}

	/**
	 * Mark the order failed with an error message and leave an order note --
	 * merchants live in the order screen.
	 *
	 * @param \WC_Order $order   The order to mark failed.
	 * @param string    $message The error message to record.
	 * @return void
	 */
	private function mark_failed( \WC_Order $order, string $message ): void {
		$order->update_meta_data( self::META_STATUS, 'failed' );
		$order->update_meta_data( self::META_LAST_ERROR, $message );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: %s: the error message returned by (or inferred from) Billit. */
				__( 'Billit push failed: %s', 'billit-invoicing-for-mydata' ),
				$message
			)
		);
	}

	/**
	 * Extract a human-readable error message from a Billit response body.
	 *
	 * @param array{code: int, body: array} $result The response from Connection::post_signed().
	 * @return string
	 */
	private function error_message( array $result ): string {
		// Billit's error responses use {"error": "..."}; "message" is read
		// only as a forward-compat fallback in case that ever changes.
		$message = $result['body']['error'] ?? $result['body']['message'] ?? null;

		return is_string( $message ) && '' !== $message
			? $message
			: __( 'Billit rejected the payload as invalid.', 'billit-invoicing-for-mydata' );
	}
}
