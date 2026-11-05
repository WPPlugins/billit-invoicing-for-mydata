<?php
/**
 * Stores Billit credentials and performs signed HTTP requests to Billit.
 *
 * @package BillitWoo
 */

// phpcs:disable WordPress.Files.FileName -- filename intentionally matches the class name
// (BillitWoo\Connection), per the tiny spl_autoload_register in the main plugin file.

namespace BillitWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the connection to Billit: encrypted credential storage, the
 * connect/state handshake, and a signed HTTP client for talking to Billit.
 */
class Connection {

	/**
	 * Option name for the API token.
	 *
	 * @var string
	 */
	private const OPTION_TOKEN = 'billit_woo_token';

	/**
	 * Option name for the encrypted API secret.
	 *
	 * @var string
	 */
	private const OPTION_SECRET = 'billit_woo_secret';

	/**
	 * Option name for the tenant webhook endpoint.
	 *
	 * @var string
	 */
	private const OPTION_ENDPOINT = 'billit_woo_endpoint';

	/**
	 * Option name for the Billit app base URL.
	 *
	 * @var string
	 */
	private const OPTION_APP_URL = 'billit_woo_app_url';

	/**
	 * Option name for the persistent "needs reconnect" admin notice flag.
	 *
	 * @var string
	 */
	private const OPTION_RECONNECT_NEEDED = 'billit_woo_reconnect_needed';

	/**
	 * Transient name for the one-time connect handshake state.
	 *
	 * @var string
	 */
	private const STATE_TRANSIENT = 'billit_woo_connect_state';

	/**
	 * Default Billit app URL used when none has been configured.
	 *
	 * @var string
	 */
	private const DEFAULT_APP_URL = 'https://app.billit.io';

	/**
	 * Whether the site has stored Billit credentials.
	 *
	 * @return bool
	 */
	public function is_connected(): bool {
		return '' !== (string) get_option( self::OPTION_TOKEN, '' )
			&& '' !== (string) get_option( self::OPTION_SECRET, '' );
	}

	/**
	 * Store the token, secret, and webhook endpoint returned by Billit. The
	 * secret is encrypted at rest.
	 *
	 * @param string $token    The Bearer token used to authenticate requests to Billit.
	 * @param string $secret   The shared secret used to sign/verify requests.
	 * @param string $endpoint The tenant's webhook endpoint (…/woocommerce-hook).
	 * @return void
	 */
	public function store_credentials( string $token, string $secret, string $endpoint ): void {
		update_option( self::OPTION_TOKEN, $token, false );
		update_option( self::OPTION_SECRET, $this->encrypt( $secret ), false );
		update_option( self::OPTION_ENDPOINT, $endpoint, false );
	}

	/**
	 * Wipe stored credentials, disconnecting the site from Billit.
	 *
	 * @return void
	 */
	public function disconnect(): void {
		delete_option( self::OPTION_TOKEN );
		delete_option( self::OPTION_SECRET );
		delete_option( self::OPTION_ENDPOINT );
	}

	/**
	 * The stored tenant webhook endpoint, if any.
	 *
	 * @return ?string
	 */
	public function get_endpoint(): ?string {
		$endpoint = get_option( self::OPTION_ENDPOINT, '' );

		return '' === $endpoint ? null : (string) $endpoint;
	}

	/**
	 * The tenant webhook endpoint with the trailing `/woocommerce-hook`
	 * suffix removed, i.e. the base URL for other Billit API calls.
	 *
	 * @return ?string
	 */
	public function get_base(): ?string {
		$endpoint = $this->get_endpoint();

		if ( null === $endpoint ) {
			return null;
		}

		return preg_replace( '#/woocommerce-hook$#', '', $endpoint );
	}

	/**
	 * Build the Billit connect URL and store a one-time state transient to
	 * be validated when Billit calls back.
	 *
	 * @return string
	 */
	public function connect_url(): string {
		$state = wp_generate_password( 24, false );

		set_transient( self::STATE_TRANSIENT, $state, 10 * MINUTE_IN_SECONDS );

		$app_url = get_option( self::OPTION_APP_URL, self::DEFAULT_APP_URL );

		return add_query_arg(
			[
				'site_url'       => home_url(),
				'state'          => $state,
				'wc_version'     => WC()->version,
				'plugin_version' => BILLIT_WOO_VERSION,
			],
			trailingslashit( $app_url ) . 'woocommerce/connect'
		);
	}

	/**
	 * Validate and consume the one-time connect state. Valid once.
	 *
	 * @param string $state The state value returned by Billit.
	 * @return bool
	 */
	public function consume_state( string $state ): bool {
		$stored = get_transient( self::STATE_TRANSIENT );

		if ( ! is_string( $stored ) || '' === $stored || ! hash_equals( $stored, $state ) ) {
			return false;
		}

		delete_transient( self::STATE_TRANSIENT );

		return true;
	}

	/**
	 * POST a JSON payload to Billit, signed with a Bearer token and an HMAC
	 * signature computed over the exact raw request body.
	 *
	 * @param string               $url     The URL to POST to.
	 * @param array<string, mixed> $payload The payload to send as JSON.
	 * @return array{code: int, body: array}|\WP_Error
	 */
	public function post_signed( string $url, array $payload ) {
		$body      = wp_json_encode( $payload );
		$signature = $this->sign( $body );

		$response = wp_remote_post(
			$url,
			[
				'timeout' => 15,
				'headers' => [
					'Authorization'      => 'Bearer ' . $this->token(),
					'X-Billit-Signature' => $signature,
					'Content-Type'       => 'application/json',
				],
				'body'    => $body,
			]
		);

		return $this->to_result( $response );
	}

	/**
	 * GET a URL from Billit, signed with a Bearer token and an HMAC signature
	 * computed over an empty body (GET requests carry no signable payload).
	 *
	 * @param string               $url   The URL to GET.
	 * @param array<string, mixed> $query Query arguments to append to the URL.
	 * @return array{code: int, body: array}|\WP_Error
	 */
	public function get_signed( string $url, array $query ) {
		$signature = $this->sign( '' );

		$response = wp_remote_get(
			add_query_arg( $query, $url ),
			[
				'timeout' => 15,
				'headers' => [
					'Authorization'      => 'Bearer ' . $this->token(),
					'X-Billit-Signature' => $signature,
				],
			]
		);

		return $this->to_result( $response );
	}

	/**
	 * Verify an inbound request's signature against the stored secret.
	 * Rejects outright when no secret is configured: an empty secret would
	 * make `sign()` HMAC with an empty key, a signature trivially forgeable
	 * by anyone (the key is effectively public), so an unconnected/
	 * disconnected site must never be able to "verify" a signature.
	 *
	 * @param string $raw_body     The exact raw request body as received.
	 * @param string $header_value The value of the X-Billit-Signature header.
	 * @return bool
	 */
	public function verify_signature( string $raw_body, string $header_value ): bool {
		if ( '' === $this->secret() ) {
			return false;
		}

		return hash_equals( $this->sign( $raw_body ), $header_value );
	}

	/**
	 * Ping Billit's order status endpoint to verify the stored credentials
	 * are still valid. On a 401 response, the credentials are wiped and a
	 * persistent "needs reconnect" notice is flagged.
	 *
	 * @return void
	 */
	public function verification_ping(): void {
		$base = $this->get_base();

		if ( null === $base ) {
			return;
		}

		$result = $this->get_signed(
			$base . '/woocommerce-order-status',
			[
				'site_url' => home_url(),
				'order_id' => '0',
			]
		);

		if ( is_wp_error( $result ) ) {
			return;
		}

		if ( 401 === $result['code'] ) {
			$this->disconnect();
			update_option( self::OPTION_RECONNECT_NEEDED, 1 );
		}
	}

	/**
	 * The stored Bearer token.
	 *
	 * @return string
	 */
	private function token(): string {
		return (string) get_option( self::OPTION_TOKEN, '' );
	}

	/**
	 * The stored shared secret, decrypted.
	 *
	 * @return string
	 */
	private function secret(): string {
		$stored = get_option( self::OPTION_SECRET, '' );

		if ( '' === $stored ) {
			return '';
		}

		return $this->decrypt( (string) $stored ) ?? '';
	}

	/**
	 * Compute the HMAC signature Billit expects for a given raw body.
	 *
	 * @param string $raw_body The exact raw body to sign (empty string for GET).
	 * @return string
	 */
	private function sign( string $raw_body ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HMAC signature encoding, not obfuscation.
		return base64_encode( hash_hmac( 'sha256', $raw_body, $this->secret(), true ) );
	}

	/**
	 * Normalise a wp_remote_* response into the shape later tasks expect.
	 *
	 * @param array|\WP_Error $response The raw response from wp_remote_post()/wp_remote_get().
	 * @return array{code: int, body: array}|\WP_Error
	 */
	private function to_result( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return [
			'code' => wp_remote_retrieve_response_code( $response ),
			'body' => json_decode( wp_remote_retrieve_body( $response ), true ) ?? [],
		];
	}

	/**
	 * Encrypt a plaintext value for storage, using AES-256-CBC keyed from a
	 * site-specific salt (Spec §3.1: "encrypted with a site-specific salt").
	 *
	 * @param string $plain The plaintext value to encrypt.
	 * @return string
	 */
	private function encrypt( string $plain ): string {
		$key = hash( 'sha256', wp_salt( 'auth' ), true );
		$iv  = random_bytes( 16 );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- wrapping ciphertext for storage, not obfuscation.
		return base64_encode( $iv . openssl_encrypt( $plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv ) );
	}

	/**
	 * Decrypt a value previously encrypted by encrypt().
	 *
	 * @param string $stored The stored, base64-wrapped, IV-prepended ciphertext.
	 * @return ?string
	 */
	private function decrypt( string $stored ): ?string {
		$key = hash( 'sha256', wp_salt( 'auth' ), true );
		$raw = base64_decode( $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- unwrapping stored ciphertext, not obfuscation.

		if ( false === $raw || strlen( $raw ) <= 16 ) {
			return null;
		}

		$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );

		return false === $plain ? null : $plain;
	}
}
