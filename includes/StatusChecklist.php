<?php
/**
 * Post-connect setup checklist: fetches the account readiness from Billit and
 * renders it as a card on the connected settings screen, so the merchant sees
 * at a glance what still needs setting up (and where to fix it).
 *
 * @package BillitWoo
 */

// phpcs:disable WordPress.Files.FileName -- filename intentionally matches the class name
// (BillitWoo\StatusChecklist), per the tiny spl_autoload_register in the main plugin file.

namespace BillitWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Billit readiness checklist card.
 */
class StatusChecklist {

	/**
	 * Transient the fetched status is cached under.
	 *
	 * @var string
	 */
	private const CACHE_KEY = 'billit_woo_status';

	/**
	 * Cache lifetime, seconds. Short so a fix made in Billit shows up soon; a
	 * "refresh" link clears it on demand.
	 *
	 * @var int
	 */
	private const CACHE_TTL = 300;

	/**
	 * Step-by-step setup guide, linked for merchants who have not configured
	 * anything in Billit yet.
	 *
	 * @var string
	 */
	private const HELP_URL = 'https://blog.billit.io/woocommerce-billit-setup';

	/**
	 * The Billit connection.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * Constructor.
	 *
	 * @param Connection $connection The Billit connection.
	 */
	public function __construct( Connection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Render the checklist card. Silently renders nothing usable (a retry link)
	 * when the status can't be fetched -- it is informational, never blocking.
	 *
	 * @return void
	 */
	public function render(): void {
		$status = $this->fetch();

		if ( null === $status ) {
			echo '<p style="color:#646970;">'
				. esc_html__( 'Δεν ήταν δυνατή η φόρτωση της κατάστασης από το Billit.', 'billit-invoicing-for-mydata' )
				. ' <a href="' . esc_url( $this->refresh_url() ) . '">' . esc_html__( 'Δοκιμάστε ξανά', 'billit-invoicing-for-mydata' ) . '</a></p>';
			return;
		}

		?>
		<div class="billit-status">
			<h2><?php echo esc_html__( 'Κατάσταση εγκατάστασης Billit', 'billit-invoicing-for-mydata' ); ?></h2>
			<p class="billit-status__intro">
				<?php echo esc_html__( 'Μόλις ξεκινήσατε;', 'billit-invoicing-for-mydata' ); ?>
				<a href="<?php echo esc_url( self::HELP_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Δείτε τον οδηγό ρύθμισης βήμα-βήμα.', 'billit-invoicing-for-mydata' ); ?></a>
			</p>

			<?php if ( ! empty( $status['testing_mode'] ) ) : ?>
				<div class="notice notice-warning inline" style="margin:10px 0;">
					<p><?php echo esc_html__( 'Δοκιμαστική λειτουργία ενεργή — τα παραστατικά δημιουργούνται αλλά ΔΕΝ στέλνονται στο myDATA. Απενεργοποιήστε την στο Billit για πραγματική αποστολή.', 'billit-invoicing-for-mydata' ); ?></p>
				</div>
			<?php endif; ?>

			<div class="billit-status__grid">
				<?php foreach ( $this->items( $status ) as $item ) : ?>
					<div class="billit-status__item">
						<span class="dashicons <?php echo esc_attr( $this->icon( $item ) ); ?>" style="color:<?php echo esc_attr( $this->color( $item ) ); ?>;"></span>
						<span class="billit-status__txt">
							<strong><?php echo esc_html( $item['label'] ); ?></strong><br>
							<span class="billit-status__sub"><?php echo esc_html( $item['sub'] ); ?></span>
						</span>
						<?php if ( ! $item['ok'] && 'info' !== $item['severity'] && '' !== $item['fix'] ) : ?>
							<a href="<?php echo esc_url( $item['fix'] ); ?>" class="button button-small" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html__( 'Ρυθμίστε στο Billit', 'billit-invoicing-for-mydata' ); ?>
							</a>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>

			<p style="margin:16px 0 0;">
				<a href="<?php echo esc_url( $this->refresh_url() ); ?>"><?php echo esc_html__( '↻ Ανανέωση κατάστασης', 'billit-invoicing-for-mydata' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Build the checklist rows from the status payload.
	 *
	 * @param array<string, mixed> $status The status payload from Billit.
	 * @return array<int, array{label:string, ok:bool, sub:string, fix:string, severity:string}>
	 */
	private function items( array $status ): array {
		$fix     = isset( $status['fix_urls'] ) && is_array( $status['fix_urls'] ) ? $status['fix_urls'] : [];
		$channel = $status['mydata']['channel'] ?? null;

		$channel_label = [
			'direct' => __( 'Απευθείας στο myDATA', 'billit-invoicing-for-mydata' ),
			'ilyda'  => __( 'Μέσω πιστοποιημένου παρόχου (Ilyda)', 'billit-invoicing-for-mydata' ),
			'both'   => __( 'Απευθείας & μέσω Ilyda', 'billit-invoicing-for-mydata' ),
		][ $channel ] ?? __( 'Δεν έχει ρυθμιστεί κανάλι αποστολής', 'billit-invoicing-for-mydata' );

		return [
			[
				'label'    => 'myDATA',
				'ok'       => ! empty( $status['mydata']['connected'] ),
				'sub'      => $channel_label,
				'fix'      => (string) ( $fix['mydata'] ?? '' ),
				'severity' => 'required',
			],
			[
				'label'    => __( 'Τύποι παραστατικών', 'billit-invoicing-for-mydata' ),
				'ok'       => ! empty( $status['invoice_types']['receipt'] ) && ! empty( $status['invoice_types']['invoice'] ),
				'sub'      => __( 'ΑΛΠ (απόδειξη) & Τιμολόγιο', 'billit-invoicing-for-mydata' ),
				'fix'      => (string) ( $fix['invoice_types'] ?? '' ),
				'severity' => 'required',
			],
			[
				'label'    => 'GSIS',
				'ok'       => ! empty( $status['gsis'] ),
				'sub'      => __( 'Αυτόματη συμπλήρωση στοιχείων από ΑΦΜ', 'billit-invoicing-for-mydata' ),
				'fix'      => (string) ( $fix['gsis'] ?? '' ),
				'severity' => 'recommended',
			],
			[
				'label'    => __( 'Αντιστοίχιση myDATA', 'billit-invoicing-for-mydata' ),
				'ok'       => ! empty( $status['default_mapping'] ),
				'sub'      => __( 'Προεπιλεγμένη αντιστοίχιση χαρακτηρισμών', 'billit-invoicing-for-mydata' ),
				'fix'      => (string) ( $fix['mapping'] ?? '' ),
				'severity' => 'recommended',
			],
			[
				'label'    => 'OSS',
				'ok'       => ! empty( $status['oss'] ),
				'sub'      => __( 'Διασυνοριακές πωλήσεις σε ιδιώτες ΕΕ (προαιρετικό)', 'billit-invoicing-for-mydata' ),
				'fix'      => (string) ( $fix['oss'] ?? '' ),
				'severity' => 'info',
			],
		];
	}

	/**
	 * The dashicon for a row's state.
	 *
	 * @param array{ok:bool, severity:string} $item The row.
	 * @return string
	 */
	private function icon( array $item ): string {
		if ( $item['ok'] ) {
			return 'dashicons-yes-alt';
		}

		return 'info' === $item['severity'] ? 'dashicons-minus' : 'dashicons-warning';
	}

	/**
	 * The colour for a row's state: green ok, red required-missing, amber
	 * recommended-missing, grey informational-off.
	 *
	 * @param array{ok:bool, severity:string} $item The row.
	 * @return string
	 */
	private function color( array $item ): string {
		if ( $item['ok'] ) {
			return '#00a32a';
		}

		if ( 'required' === $item['severity'] ) {
			return '#d63638';
		}

		return 'recommended' === $item['severity'] ? '#dba617' : '#a7aaad';
	}

	/**
	 * Fetch the status from Billit, cached, with an opt-in refresh.
	 *
	 * @return ?array<string, mixed>
	 */
	private function fetch(): ?array {
		if ( ! $this->connection->is_connected() ) {
			return null;
		}

		$base = $this->connection->get_base();

		if ( null === $base ) {
			return null;
		}

		if ( isset( $_GET['billit_woo_refresh_status'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display refresh, no state change.
			delete_transient( self::CACHE_KEY );
		}

		$cached = get_transient( self::CACHE_KEY );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$result = $this->connection->get_signed( $base . '/woocommerce-status', [ 'site_url' => home_url() ] );

		if ( is_wp_error( $result ) || 200 !== ( $result['code'] ?? 0 ) || ! is_array( $result['body'] ?? null ) ) {
			return null;
		}

		set_transient( self::CACHE_KEY, $result['body'], self::CACHE_TTL );

		return $result['body'];
	}

	/**
	 * The settings-tab URL that force-refreshes the cached status.
	 *
	 * @return string
	 */
	private function refresh_url(): string {
		return add_query_arg(
			'billit_woo_refresh_status',
			1,
			admin_url( 'admin.php?page=wc-settings&tab=billit' )
		);
	}
}
