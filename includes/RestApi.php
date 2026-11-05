<?php
/**
 * REST API receivers for Billit's connect callback and order status pushes.
 *
 * @package BillitWoo
 */

// phpcs:disable WordPress.Files.FileName -- filename intentionally matches the class name
// (BillitWoo\RestApi), per the tiny spl_autoload_register in the main plugin file.

namespace BillitWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `billit/v1` REST routes Billit calls back into: the
 * connect-callback handshake and the order-status push receiver.
 */
class RestApi {

	/**
	 * The connection these routes verify against and store credentials in.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * Constructor.
	 *
	 * @param Connection $connection The connection these routes verify against and store credentials in.
	 */
	public function __construct( Connection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Register the REST routes.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action(
			'rest_api_init',
			function () {
				register_rest_route(
					'billit/v1',
					'/connect-callback',
					[
						'methods'             => 'POST',
						'permission_callback' => '__return_true',
						'callback'            => [ $this, 'connect_callback' ],
					]
				);
				register_rest_route(
					'billit/v1',
					'/order-status',
					[
						'methods'             => 'POST',
						'permission_callback' => '__return_true',
						'callback'            => [ $this, 'order_status' ],
					]
				);
				register_rest_route(
					'billit/v1',
					'/vat-lookup',
					[
						'methods'             => 'POST',
						// nonce checked by WP core for cookie-auth; endpoint is rate-limited
						// upstream and validates input hard (checksum, then is_connected()).
						'permission_callback' => '__return_true',
						'callback'            => [ $this, 'vat_lookup' ],
						'args'                => [
							'afm' => [
								'required' => true,
								'type'     => 'string',
							],
						],
					]
				);
			}
		);
	}

	/**
	 * Handle Billit's connect callback: either an unsigned "disconnected"
	 * hint (verified via a ping rather than trusted outright) or the signed
	 * handshake payload that stores credentials once the one-time state
	 * checks out.
	 *
	 * @param \WP_REST_Request $request The incoming REST request.
	 * @return \WP_REST_Response
	 */
	public function connect_callback( \WP_REST_Request $request ): \WP_REST_Response {
		$body = $request->get_json_params() ?? [];

		// Unsigned disconnect hint: never wipe credentials on say-so -- verify with Billit instead.
		if ( ! empty( $body['disconnected'] ) ) {
			$this->connection->verification_ping();

			return new \WP_REST_Response( [ 'received' => true ], 202 );
		}

		foreach ( [ 'token', 'secret', 'state', 'billit_endpoint' ] as $key ) {
			if ( empty( $body[ $key ] ) || ! is_string( $body[ $key ] ) ) {
				return new \WP_REST_Response( [ 'error' => 'invalid payload' ], 422 );
			}
		}

		if ( ! $this->connection->consume_state( $body['state'] ) ) {
			return new \WP_REST_Response( [ 'error' => 'invalid state' ], 403 );
		}

		$this->connection->store_credentials( $body['token'], $body['secret'], esc_url_raw( $body['billit_endpoint'] ) );

		return new \WP_REST_Response( [ 'connected' => true ], 200 );
	}

	/**
	 * Handle a Billit order-status push: verify the HMAC signature over the
	 * exact raw body before trusting anything, then apply the status update.
	 *
	 * @param \WP_REST_Request $request The incoming REST request.
	 * @return \WP_REST_Response
	 */
	public function order_status( \WP_REST_Request $request ): \WP_REST_Response {
		// Explicit intent: an unconnected/disconnected site has nothing valid
		// to verify a signature against, so refuse outright rather than rely
		// solely on verify_signature()'s empty-secret guard.
		if ( ! $this->connection->is_connected() ) {
			return new \WP_REST_Response( [ 'error' => 'not connected' ], 403 );
		}

		$raw       = $request->get_body();
		$signature = (string) $request->get_header( 'X-Billit-Signature' );

		if ( ! $this->connection->verify_signature( $raw, $signature ) ) {
			return new \WP_REST_Response( [ 'error' => 'invalid signature' ], 403 );
		}

		$body = json_decode( $raw, true ) ?? [];

		if ( ! $this->apply_order_status( $body ) ) {
			return new \WP_REST_Response( [ 'error' => 'order not found' ], 404 );
		}

		return new \WP_REST_Response( [ 'received' => true ], 200 );
	}

	/**
	 * Handle an ΑΦΜ autofill lookup: verify the `X-WP-Nonce` header (checkout.js
	 * always sends one) and a per-IP rate limit before validating the ΑΦΜ
	 * locally (format + checksum) -- this route has no capability check
	 * (checkout is used by logged-out visitors), so without both of these an
	 * unauthenticated caller could hammer it as an unthrottled oracle for
	 * harvesting valid ΑΦΜ/company data. Only after both checks pass is the
	 * ΑΦΜ validated locally, before ever touching the network -- Billit
	 * throttles this endpoint to 30/min, so junk input must never burn that
	 * budget. Valid input is served from a 7-day transient cache when
	 * available, otherwise proxied server-side to Billit (the Bearer
	 * token/secret never reach the browser).
	 *
	 * @param \WP_REST_Request $request The incoming REST request.
	 * @return \WP_REST_Response
	 */
	public function vat_lookup( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! wp_verify_nonce( (string) $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) ) {
			return new \WP_REST_Response( [ 'error' => 'invalid nonce' ], 403 );
		}

		if ( $this->rate_limit_exceeded() ) {
			return new \WP_REST_Response( [ 'error' => 'too many requests' ], 429 );
		}

		$afm = sanitize_text_field( (string) $request->get_param( 'afm' ) );

		if ( 1 !== preg_match( '/^\d{9}$/', $afm ) || ! CheckoutFields::afm_checksum_valid( $afm ) ) {
			return new \WP_REST_Response( [ 'error' => 'invalid afm' ], 422 );
		}

		if ( ! $this->connection->is_connected() ) {
			return new \WP_REST_Response(
				[
					'found'  => false,
					'reason' => 'unavailable',
				],
				503
			);
		}

		$cache_key = 'billit_afm_' . $afm;
		$cached    = get_transient( $cache_key );

		if ( false !== $cached ) {
			return new \WP_REST_Response( $cached, 200 );
		}

		$base = (string) $this->connection->get_base();

		$result = $this->connection->post_signed(
			$base . '/woocommerce-vat-lookup',
			[
				'site_url' => home_url(),
				'afm'      => $afm,
			]
		);

		if ( is_wp_error( $result ) || 503 === $result['code'] ) {
			return new \WP_REST_Response(
				[
					'found'  => false,
					'reason' => 'unavailable',
				],
				503
			);
		}

		if ( 200 === $result['code'] ) {
			set_transient( $cache_key, $result['body'], 7 * DAY_IN_SECONDS );

			return new \WP_REST_Response( $result['body'], 200 );
		}

		$body = [ 'found' => false ];
		set_transient( $cache_key, $body, DAY_IN_SECONDS );

		return new \WP_REST_Response( $body, 200 );
	}

	/**
	 * Whether the calling IP has made 10 or more vat_lookup() requests within
	 * the current 60-second window. A simple transient counter keyed by an
	 * md5 hash of the IP (never store the raw IP in an option/transient
	 * name); each call within the window re-arms the 60s expiry, so a
	 * caller sustaining the limit stays capped rather than getting a fresh
	 * budget every 60s on the dot -- fine here, since a genuine checkout
	 * visitor never approaches 10 lookups in a minute.
	 *
	 * @return bool
	 */
	private function rate_limit_exceeded(): bool {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- wp_unslash() is applied above.

		$key   = 'billit_afm_rl_' . md5( $ip );
		$count = (int) get_transient( $key );

		if ( $count >= 10 ) {
			return true;
		}

		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );

		return false;
	}

	/**
	 * Apply an order-status payload to the matching order's Billit meta.
	 * Public: Task 8's poll fallback reuses this against status it fetches
	 * directly from Billit instead of via this push route.
	 *
	 * @param array<string, mixed> $body The decoded order-status payload.
	 * @return bool Whether an order matched `order_id` and was updated.
	 */
	public function apply_order_status( array $body ): bool {
		$order = wc_get_order( absint( $body['order_id'] ?? 0 ) );

		if ( ! $order ) {
			return false;
		}

		$status = in_array( $body['status'] ?? '', [ 'issued', 'draft', 'pending' ], true ) ? $body['status'] : 'pending';
		$order->update_meta_data( '_billit_status', $status );
		$order->update_meta_data( '_billit_mark', sanitize_text_field( (string) ( $body['mark'] ?? '' ) ) );
		$order->update_meta_data( '_billit_invoice_url', esc_url_raw( (string) ( $body['invoice_url'] ?? '' ) ) );
		$order->save();

		return true;
	}
}
