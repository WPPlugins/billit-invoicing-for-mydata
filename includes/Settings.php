<?php
/**
 * The "Billit" tab under WooCommerce > Settings.
 *
 * @package BillitWoo
 */

// phpcs:disable WordPress.Files.FileName -- filename intentionally matches the class name
// (BillitWoo\Settings), per the tiny spl_autoload_register in the main plugin file.

namespace BillitWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the "Billit" WooCommerce settings tab: the connect
 * flow, the manual-credential fallback form, and the post-connect options.
 */
class Settings {

	/**
	 * Settings tab slug. BINDING: Billit's post-connect redirect targets
	 * `page=wc-settings&tab=billit&connected=1`.
	 *
	 * @var string
	 */
	private const TAB = 'billit';

	/**
	 * Nonce action for the manual-credential fallback form.
	 *
	 * @var string
	 */
	private const MANUAL_CONNECT_ACTION = 'billit_woo_manual_connect';

	/**
	 * Nonce action for the disconnect button.
	 *
	 * @var string
	 */
	private const DISCONNECT_ACTION = 'billit_woo_disconnect';

	/**
	 * The connection this tab manages.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * Constructor.
	 *
	 * @param Connection $connection The connection this tab manages.
	 */
	public function __construct( Connection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Wire this tab into WooCommerce's settings page and the admin-post
	 * handlers it needs.
	 *
	 * @return void
	 */
	public function register(): void {
		// Priority 99 keeps Billit at the end of the tab row: WooCommerce's own
		// settings pages register on this filter at priority 20, so a lower or
		// equal priority would place Billit before General.
		add_filter( 'woocommerce_settings_tabs_array', [ $this, 'add_tab' ], 99 );
		add_action( 'woocommerce_settings_tabs_' . self::TAB, [ $this, 'render' ] );
		add_action( 'woocommerce_update_options_' . self::TAB, [ $this, 'save' ] );
		add_action( 'admin_post_' . self::DISCONNECT_ACTION, [ $this, 'handle_disconnect' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
	}

	/**
	 * Enqueue the status checklist card styles, on the Billit settings tab only.
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only check of which admin screen is showing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'wc-settings' !== $page || self::TAB !== $tab ) {
			return;
		}

		wp_enqueue_style(
			'billit-woo-status-checklist',
			plugins_url( 'assets/css/status-checklist.css', BILLIT_WOO_FILE ),
			[],
			BILLIT_WOO_VERSION
		);
	}

	/**
	 * Add the "Billit" tab to the WooCommerce settings tabs.
	 *
	 * @param array<string, string> $tabs Existing settings tabs.
	 * @return array<string, string>
	 */
	public function add_tab( array $tabs ): array {
		$tabs[ self::TAB ] = __( 'Billit', 'billit-invoicing-for-mydata' );

		return $tabs;
	}

	/**
	 * Render the tab: the core WooCommerce fields plus the connect/disconnect
	 * controls that don't fit WC_Admin_Settings' field types.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( isset( $_GET['connected'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect flag, no state change.
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Connected to Billit.', 'billit-invoicing-for-mydata' ) . '</p></div>';
		}

		if ( isset( $_GET['billit_woo_synced'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect flag, no state change.
			$synced = (int) $_GET['billit_woo_synced']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect flag.
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of products queued for sync. */
					_n( '%d product queued for sync to Billit.', '%d products queued for sync to Billit.', max( 0, $synced ), 'billit-invoicing-for-mydata' ),
					max( 0, $synced )
				)
			) . '</p></div>';
		}

		\WC_Admin_Settings::output_fields( $this->get_settings() );

		if ( $this->connection->is_connected() ) {
			$this->render_connected_controls();
		} else {
			$this->render_connect_controls();
		}
	}

	/**
	 * Save the core WooCommerce fields for this tab.
	 *
	 * @return void
	 */
	public function save(): void {
		\WC_Admin_Settings::save_fields( $this->get_settings() );

		// Manual-connection fallback: the credential fields ride WooCommerce's own
		// settings form (no nested <form>, which would break the Save button), so
		// they arrive here on the same submit. WooCommerce has already verified the
		// woocommerce-settings nonce before firing this action.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by WooCommerce before woocommerce_update_options_billit fires.
		$token    = isset( $_POST['billit_woo_manual_token'] ) ? sanitize_text_field( wp_unslash( $_POST['billit_woo_manual_token'] ) ) : '';
		$secret   = isset( $_POST['billit_woo_manual_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['billit_woo_manual_secret'] ) ) : '';
		$endpoint = isset( $_POST['billit_woo_manual_endpoint'] ) ? esc_url_raw( wp_unslash( $_POST['billit_woo_manual_endpoint'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' !== $token && '' !== $secret && '' !== $endpoint ) {
			$this->connection->store_credentials( $token, $secret, $endpoint );
		}
	}

	/**
	 * The WC_Admin_Settings field definitions for the current connection
	 * state (mirrors how core WooCommerce settings tabs declare fields).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_settings(): array {
		$settings = [
			[
				'title' => __( 'Billit', 'billit-invoicing-for-mydata' ),
				'type'  => 'title',
				'id'    => 'billit_woo_options',
			],
		];

		if ( ! $this->connection->is_connected() ) {
			$settings[] = [
				'title'   => __( 'Billit URL', 'billit-invoicing-for-mydata' ),
				'desc'    => __( 'Only change this if instructed to by Billit support.', 'billit-invoicing-for-mydata' ),
				'id'      => 'billit_woo_app_url',
				'type'    => 'text',
				'default' => 'https://app.billit.io',
				'css'     => 'min-width:300px;',
			];
		} else {
			$settings[] = [
				'title'   => __( 'Send invoices when order is', 'billit-invoicing-for-mydata' ),
				'id'      => 'billit_woo_trigger',
				'type'    => 'select',
				'default' => 'completed',
				'options' => [
					'completed'  => __( 'Completed', 'billit-invoicing-for-mydata' ),
					'processing' => __( 'Processing', 'billit-invoicing-for-mydata' ),
				],
			];
			$settings[] = [
				'title'   => __( 'Customer email', 'billit-invoicing-for-mydata' ),
				'desc'    => __( 'Αποστολή PDF link στο email πελάτη', 'billit-invoicing-for-mydata' ),
				'id'      => 'billit_woo_email_link',
				'type'    => 'checkbox',
				'default' => 'no',
			];
		}

		$settings[] = [
			'type' => 'sectionend',
			'id'   => 'billit_woo_options',
		];

		return $settings;
	}

	/**
	 * Render the connect button and the collapsible manual-credential form
	 * shown when the site is not yet connected to Billit.
	 *
	 * @return void
	 */
	private function render_connect_controls(): void {
		?>
		<p style="margin-top:12px;font-size:14px;"><strong><?php echo esc_html__( 'Έχετε ήδη λογαριασμό Billit; Συνδέστε το κατάστημά σας.', 'billit-invoicing-for-mydata' ); ?></strong></p>
		<p>
			<a href="<?php echo esc_url( $this->connection->connect_url() ); ?>" class="button button-primary button-hero">
				<?php echo esc_html__( 'Σύνδεση με Billit', 'billit-invoicing-for-mydata' ); ?>
			</a>
		</p>

		<div class="billit-woo-onboard" style="max-width:640px;margin:24px 0;padding:20px 24px;border:1px solid #dcdcde;border-left:4px solid #7f54b3;background:#fff;border-radius:4px;">
			<h2 style="margin-top:0;"><?php echo esc_html__( 'Δεν έχετε ακόμα λογαριασμό Billit;', 'billit-invoicing-for-mydata' ); ?></h2>
			<p style="font-size:14px;">
				<?php
				printf(
					/* translators: %s: emphasised "free 14-day trial". */
					esc_html__( 'Το πρόσθετο είναι δωρεάν. Το Billit — που στέλνει τα παραστατικά σας στο myDATA — είναι υπηρεσία με συνδρομή, αλλά ξεκινάτε με %s.', 'billit-invoicing-for-mydata' ),
					'<strong>' . esc_html__( 'δωρεάν δοκιμή 14 ημερών', 'billit-invoicing-for-mydata' ) . '</strong>'
				);
				?>
			</p>
			<p>
				<a href="https://billit.io/tryit" class="button button-secondary button-hero" target="_blank" rel="noopener noreferrer">
					<?php echo esc_html__( 'Ξεκινήστε δωρεάν δοκιμή 14 ημερών →', 'billit-invoicing-for-mydata' ); ?>
				</a>
			</p>
			<p>
				<a href="https://billit.io/features" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Χαρακτηριστικά', 'billit-invoicing-for-mydata' ); ?></a>
				&nbsp;·&nbsp;
				<a href="https://billit.io/pricing" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Τιμές', 'billit-invoicing-for-mydata' ); ?></a>
			</p>
		</div>
		<details>
			<summary><?php echo esc_html__( 'Manual connection (advanced)', 'billit-invoicing-for-mydata' ); ?></summary>
			<p><?php echo esc_html__( 'Use this only if Billit could not reach your site automatically. Paste the values Billit showed you, then click "Save changes" below.', 'billit-invoicing-for-mydata' ); ?></p>
			<table class="form-table">
					<tr>
						<th scope="row">
							<label for="billit_woo_manual_token"><?php echo esc_html__( 'API token', 'billit-invoicing-for-mydata' ); ?></label>
						</th>
						<td><input type="text" id="billit_woo_manual_token" name="billit_woo_manual_token" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row">
							<label for="billit_woo_manual_secret"><?php echo esc_html__( 'API secret', 'billit-invoicing-for-mydata' ); ?></label>
						</th>
						<td><input type="password" id="billit_woo_manual_secret" name="billit_woo_manual_secret" class="regular-text" /></td>
					</tr>
					<tr>
						<th scope="row">
							<label for="billit_woo_manual_endpoint"><?php echo esc_html__( 'Webhook endpoint', 'billit-invoicing-for-mydata' ); ?></label>
						</th>
						<td><input type="url" id="billit_woo_manual_endpoint" name="billit_woo_manual_endpoint" class="regular-text" placeholder="https://tenant.billit.io/woocommerce-hook" /></td>
					</tr>
			</table>
		</details>
		<?php
	}

	/**
	 * Render the "connected" state: which host we're connected to and a
	 * disconnect button.
	 *
	 * @return void
	 */
	private function render_connected_controls(): void {
		$host = (string) wp_parse_url( (string) $this->connection->get_base(), PHP_URL_HOST );
		?>
		<p>
			<?php
			printf(
				/* translators: %s: the Billit tenant host the site is connected to. */
				esc_html__( 'Connected to %s.', 'billit-invoicing-for-mydata' ),
				'<strong>' . esc_html( $host ) . '</strong>'
			);
			?>
		</p>
		<?php ( new StatusChecklist( $this->connection ) )->render(); ?>
		<p><?php echo esc_html__( 'Στείλτε όλα τα προϊόντα σας στο Billit — χρήσιμο αν συνδέσατε ένα κατάστημα που είχε ήδη προϊόντα.', 'billit-invoicing-for-mydata' ); ?></p>
		<p>
			<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . ProductSync::SYNC_ACTION ), ProductSync::SYNC_ACTION ) ); ?>" class="button button-secondary">
				<?php echo esc_html__( 'Συγχρονισμός προϊόντων με Billit', 'billit-invoicing-for-mydata' ); ?>
			</a>
		</p>
		<p>
			<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISCONNECT_ACTION ), self::DISCONNECT_ACTION ) ); ?>" class="button button-secondary">
				<?php echo esc_html__( 'Disconnect', 'billit-invoicing-for-mydata' ); ?>
			</a>
		</p>
		<?php
	}

	/**
	 * Handle the disconnect button submission.
	 *
	 * @return void
	 */
	public function handle_disconnect(): void {
		check_admin_referer( self::DISCONNECT_ACTION );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'billit-invoicing-for-mydata' ) );
		}

		$this->connection->disconnect();

		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB ) );
		exit;
	}
}
