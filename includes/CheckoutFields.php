<?php
/**
 * Greek checkout fields: document type (receipt/invoice) selection, invoice
 * details (ΑΦΜ, ΔΟΥ, company name, activity), validation, and the `_billit_*`
 * order meta that PayloadBuilder (Task 7) reads. Wired for both classic and
 * block (Additional Checkout Fields) checkout.
 *
 * @package BillitWoo
 */

// phpcs:disable WordPress.Files.FileName -- filename intentionally matches the class name
// (BillitWoo\CheckoutFields), per the tiny spl_autoload_register in the main plugin file.

namespace BillitWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Registers, validates, and persists the Greek checkout fields.
 */
class CheckoutFields {

	/**
	 * Meta key: document type ('receipt' default | 'invoice').
	 *
	 * @var string
	 */
	private const META_DOCUMENT_TYPE = '_billit_document_type';

	/**
	 * Meta key: ΑΦΜ (VAT number).
	 *
	 * @var string
	 */
	private const META_VAT_NUMBER = '_billit_vat_number';

	/**
	 * Meta key: ΔΟΥ (tax office).
	 *
	 * @var string
	 */
	private const META_TAX_OFFICE = '_billit_tax_office';

	/**
	 * Meta key: company name.
	 *
	 * @var string
	 */
	private const META_COMPANY_NAME = '_billit_company_name';

	/**
	 * Meta key: activity (δραστηριότητα).
	 *
	 * @var string
	 */
	private const META_ACTIVITY = '_billit_activity';

	/**
	 * The five `billit/*` block-checkout field ids, in the order the
	 * `_billit_*` meta keys they mirror to are written.
	 *
	 * @var array<string, string>
	 */
	private const BLOCK_FIELD_META_MAP = [
		'billit/vat-number'   => self::META_VAT_NUMBER,
		'billit/tax-office'   => self::META_TAX_OFFICE,
		'billit/company-name' => self::META_COMPANY_NAME,
		'billit/activity'     => self::META_ACTIVITY,
	];

	/**
	 * Wire the classic and block checkout hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_checkout_fields', [ $this, 'add_classic_fields' ] );
		add_action( 'woocommerce_after_checkout_validation', [ $this, 'validate_classic_fields' ], 10, 2 );
		add_action( 'woocommerce_checkout_create_order', [ $this, 'save_classic_fields' ], 10, 2 );

		add_action( 'woocommerce_init', [ $this, 'register_block_fields' ] );
		add_action( 'woocommerce_validate_additional_field', [ $this, 'validate_block_vat_number' ], 10, 3 );
		add_action( 'woocommerce_checkout_validate_order_before_payment', [ $this, 'validate_block_order_before_payment' ], 10, 2 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'save_block_fields' ] );
	}

	/**
	 * Validate a Greek ΑΦΜ (VAT number) using the standard mod-11 checksum:
	 * the same algorithm as Billit's own endpoint, so both sides agree on
	 * what counts as a valid number.
	 *
	 * @param string $afm The ΑΦΜ to validate.
	 * @return bool
	 */
	public static function afm_checksum_valid( string $afm ): bool {
		if ( 1 !== preg_match( '/^\d{9}$/', $afm ) ) {
			return false;
		}

		$digits = array_map( 'intval', str_split( $afm ) );
		$sum    = 0;

		for ( $i = 0; $i < 8; $i++ ) {
			$sum += $digits[ $i ] * ( 2 ** ( 8 - $i ) );
		}

		return ( $sum % 11 ) % 10 === $digits[8];
	}

	/**
	 * Append the document-type select and the four invoice-detail fields to
	 * the billing section of classic checkout. All fields are registered as
	 * not required -- requiredness for the invoice fields is enforced
	 * conditionally in validate_classic_fields().
	 *
	 * @param array<string, array<string, array<string, mixed>>> $fields Checkout fields keyed by section.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public function add_classic_fields( array $fields ): array {
		$fields['billing']['billit_document_type'] = [
			'type'     => 'select',
			'label'    => __( 'Τύπος παραστατικού', 'billit-invoicing-for-mydata' ),
			'options'  => [
				'receipt' => __( 'Απόδειξη', 'billit-invoicing-for-mydata' ),
				'invoice' => __( 'Τιμολόγιο', 'billit-invoicing-for-mydata' ),
			],
			'default'  => 'receipt',
			'required' => false,
			'class'    => [ 'form-row-wide', 'billit-doc-type' ],
			'priority' => 5,
		];

		$fields['billing']['billit_vat_number'] = [
			'type'     => 'text',
			'label'    => __( 'ΑΦΜ', 'billit-invoicing-for-mydata' ),
			'required' => false,
			'class'    => [ 'form-row-wide', 'billit-invoice-only' ],
			'priority' => 6,
		];

		$fields['billing']['billit_tax_office'] = [
			'type'     => 'text',
			'label'    => __( 'ΔΟΥ', 'billit-invoicing-for-mydata' ),
			'required' => false,
			'class'    => [ 'form-row-wide', 'billit-invoice-only' ],
			'priority' => 7,
		];

		$fields['billing']['billit_company_name'] = [
			'type'     => 'text',
			'label'    => __( 'Επωνυμία εταιρείας', 'billit-invoicing-for-mydata' ),
			'required' => false,
			'class'    => [ 'form-row-wide', 'billit-invoice-only' ],
			'priority' => 8,
		];

		$fields['billing']['billit_activity'] = [
			'type'     => 'text',
			'label'    => __( 'Δραστηριότητα', 'billit-invoicing-for-mydata' ),
			'required' => false,
			'class'    => [ 'form-row-wide', 'billit-invoice-only' ],
			'priority' => 9,
		];

		return $fields;
	}

	/**
	 * When the posted document type is "invoice", require a checksum-valid
	 * ΑΦΜ and a company name.
	 *
	 * @param array<string, mixed> $data   Posted checkout data.
	 * @param \WP_Error            $errors Error collector.
	 * @return void
	 */
	public function validate_classic_fields( array $data, \WP_Error $errors ): void {
		if ( ! isset( $data['billit_document_type'] ) || 'invoice' !== $data['billit_document_type'] ) {
			return;
		}

		$afm = isset( $data['billit_vat_number'] ) ? sanitize_text_field( (string) $data['billit_vat_number'] ) : '';

		if ( ! self::afm_checksum_valid( $afm ) ) {
			$errors->add( 'billit_afm', __( 'Το ΑΦΜ δεν είναι έγκυρο.', 'billit-invoicing-for-mydata' ) );
		}

		$company_name = isset( $data['billit_company_name'] ) ? sanitize_text_field( (string) $data['billit_company_name'] ) : '';

		if ( '' === $company_name ) {
			$errors->add( 'billit_company_name', __( 'Η επωνυμία εταιρείας είναι υποχρεωτική.', 'billit-invoicing-for-mydata' ) );
		}
	}

	/**
	 * Copy the posted document type (and, for invoices, the four invoice
	 * details) into `_billit_*` order meta.
	 *
	 * @param \WC_Order            $order The order being created.
	 * @param array<string, mixed> $data  Posted checkout data.
	 * @return void
	 */
	public function save_classic_fields( \WC_Order $order, array $data ): void {
		$document_type = ( isset( $data['billit_document_type'] ) && 'invoice' === $data['billit_document_type'] ) ? 'invoice' : 'receipt';

		$order->update_meta_data( self::META_DOCUMENT_TYPE, $document_type );

		if ( 'invoice' !== $document_type ) {
			return;
		}

		$order->update_meta_data( self::META_VAT_NUMBER, sanitize_text_field( (string) ( $data['billit_vat_number'] ?? '' ) ) );
		$order->update_meta_data( self::META_TAX_OFFICE, sanitize_text_field( (string) ( $data['billit_tax_office'] ?? '' ) ) );
		$order->update_meta_data( self::META_COMPANY_NAME, sanitize_text_field( (string) ( $data['billit_company_name'] ?? '' ) ) );
		$order->update_meta_data( self::META_ACTIVITY, sanitize_text_field( (string) ( $data['billit_activity'] ?? '' ) ) );
	}

	/**
	 * Register the five `billit/*` block checkout (Additional Checkout
	 * Fields) fields, all at the "order" location.
	 *
	 * Known v1 limitation: the Additional Checkout Fields API has no stable
	 * conditional-visibility contract yet, so the four invoice-detail fields
	 * ship always-visible with "(μόνο για τιμολόγιο)" in the label, rather
	 * than hidden until the document-type field is set to "invoice" (classic
	 * checkout gets that toggle from assets/js/checkout.js, Task 6).
	 *
	 * CHECK-point resolved against the installed WooCommerce version
	 * (11.0.1): the block API's `register_checkout_field()` does not support
	 * a `default` option for select fields (confirmed by reading
	 * `src/Blocks/Domain/Services/CheckoutFields.php` -- only `checkbox`/
	 * `select` post-processing exists, neither reads a `default` key), so the
	 * "default receipt" behaviour is supplied via the documented
	 * `woocommerce_get_default_value_for_{$key}` filter instead.
	 *
	 * @return void
	 */
	public function register_block_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		add_filter( 'woocommerce_get_default_value_for_billit/document-type', [ $this, 'default_document_type' ] );

		woocommerce_register_additional_checkout_field(
			[
				'id'       => 'billit/document-type',
				'label'    => __( 'Τύπος παραστατικού', 'billit-invoicing-for-mydata' ),
				'location' => 'order',
				'type'     => 'select',
				'required' => false,
				'options'  => [
					[
						'value' => 'receipt',
						'label' => __( 'Απόδειξη', 'billit-invoicing-for-mydata' ),
					],
					[
						'value' => 'invoice',
						'label' => __( 'Τιμολόγιο', 'billit-invoicing-for-mydata' ),
					],
				],
			]
		);

		woocommerce_register_additional_checkout_field(
			[
				'id'       => 'billit/vat-number',
				'label'    => __( 'ΑΦΜ (μόνο για τιμολόγιο)', 'billit-invoicing-for-mydata' ),
				'location' => 'order',
				'type'     => 'text',
				'required' => false,
			]
		);

		woocommerce_register_additional_checkout_field(
			[
				'id'       => 'billit/tax-office',
				'label'    => __( 'ΔΟΥ (μόνο για τιμολόγιο)', 'billit-invoicing-for-mydata' ),
				'location' => 'order',
				'type'     => 'text',
				'required' => false,
			]
		);

		woocommerce_register_additional_checkout_field(
			[
				'id'       => 'billit/company-name',
				'label'    => __( 'Επωνυμία εταιρείας (μόνο για τιμολόγιο)', 'billit-invoicing-for-mydata' ),
				'location' => 'order',
				'type'     => 'text',
				'required' => false,
			]
		);

		woocommerce_register_additional_checkout_field(
			[
				'id'       => 'billit/activity',
				'label'    => __( 'Δραστηριότητα (μόνο για τιμολόγιο)', 'billit-invoicing-for-mydata' ),
				'location' => 'order',
				'type'     => 'text',
				'required' => false,
			]
		);
	}

	/**
	 * Early per-field UX check on the block checkout ΑΦΜ field: when
	 * non-empty, it must pass the checksum. This is a courtesy check only --
	 * this hook fires per field with no document-type context, so it cannot
	 * see (and therefore cannot enforce) that an ΑΦΜ is *required* for
	 * invoices; a blank value always passes here. The actual required/
	 * checksum/company-name gate that blocks checkout is
	 * validate_block_order_before_payment(), below.
	 *
	 * CHECK-point resolved against the installed WooCommerce version
	 * (11.0.1): the brief's guessed hook name
	 * (`woocommerce_blocks_validate_additional_field`) is the deprecated
	 * pre-8.7.0 name; the graduated hook actually fired by
	 * `CheckoutFields::validate_field()` is `woocommerce_validate_additional_field`
	 * with args `( $errors, $field_key, $field_value )`.
	 *
	 * @param \WP_Error $errors      Error collector.
	 * @param string    $field_key   The block field id being validated.
	 * @param mixed     $field_value The posted value for that field.
	 * @return void
	 */
	public function validate_block_vat_number( \WP_Error $errors, string $field_key, $field_value ): void {
		if ( 'billit/vat-number' !== $field_key ) {
			return;
		}

		$vat_number = is_string( $field_value ) ? $field_value : '';

		if ( '' === $vat_number || self::afm_checksum_valid( $vat_number ) ) {
			return;
		}

		$errors->add( 'billit_afm', __( 'Το ΑΦΜ δεν είναι έγκυρο.', 'billit-invoicing-for-mydata' ) );
	}

	/**
	 * The actual gate for block checkout: invoice orders must have a
	 * checksum-valid ΑΦΜ and a non-empty company name, checked together once
	 * all posted values are available on the order, and genuinely blocks
	 * checkout (a non-empty `$errors` here makes the Store API return a 400
	 * and refuse to take payment -- see `OrderController::perform_custom_order_validation()`).
	 *
	 * CHECK-point resolved against the installed WooCommerce version
	 * (11.0.1): the per-field `woocommerce_validate_additional_field` hook
	 * (see validate_block_vat_number(), above) fires once per field with only
	 * `( $errors, $field_key, $field_value )` -- no document-type context, so
	 * cross-field "required when invoice" validation isn't possible there.
	 * `woocommerce_checkout_validate_order_before_payment` fires later, from
	 * `StoreApi\Utilities\OrderController::perform_custom_order_validation()`,
	 * with the fully-populated `$order` and a `$errors` collector -- by this
	 * point `StoreApi\Routes\V1\Checkout::process_order()` has already called
	 * `update_order_from_request()` (which persists the additional fields),
	 * so every `billit/*` value is readable via `get_field_from_object()`.
	 * This hook only fires for Store API (block) checkout, never for classic.
	 *
	 * @param \WC_Order $order  The order being validated before payment.
	 * @param \WP_Error $errors Error collector; a non-empty result blocks checkout.
	 * @return void
	 */
	public function validate_block_order_before_payment( \WC_Order $order, \WP_Error $errors ): void {
		$checkout_fields = $this->block_checkout_fields_service();

		if ( ! $checkout_fields ) {
			return;
		}

		$document_type = (string) $checkout_fields->get_field_from_object( 'billit/document-type', $order );

		if ( 'invoice' !== $document_type ) {
			return;
		}

		$vat_number = (string) $checkout_fields->get_field_from_object( 'billit/vat-number', $order );

		if ( ! self::afm_checksum_valid( $vat_number ) ) {
			$errors->add( 'billit_afm', __( 'Το ΑΦΜ δεν είναι έγκυρο.', 'billit-invoicing-for-mydata' ) );
		}

		$company_name = (string) $checkout_fields->get_field_from_object( 'billit/company-name', $order );

		if ( '' === trim( $company_name ) ) {
			$errors->add( 'billit_company_name', __( 'Η επωνυμία εταιρείας είναι υποχρεωτική.', 'billit-invoicing-for-mydata' ) );
		}
	}

	/**
	 * Bridge: mirror the block checkout's `billit/*` field values into the
	 * same `_billit_*` order meta classic checkout writes, so PayloadBuilder
	 * has one source of truth regardless of which checkout was used.
	 *
	 * CHECK-point resolved against the installed WooCommerce version
	 * (11.0.1): `woocommerce_store_api_checkout_order_processed` fires with
	 * the order as its only argument (`src/StoreApi/Routes/V1/Checkout.php`);
	 * values are read via
	 * `Package::container()->get( CheckoutFields::class )->get_field_from_object( $key, $order )`
	 * -- block "order"-location fields live in the "other" group (the
	 * default), stored as `_wc_other/billit/*` meta.
	 *
	 * @param \WC_Order $order The order the Store API just processed.
	 * @return void
	 */
	public function save_block_fields( \WC_Order $order ): void {
		$checkout_fields = $this->block_checkout_fields_service();

		if ( ! $checkout_fields ) {
			return;
		}

		$document_type = (string) $checkout_fields->get_field_from_object( 'billit/document-type', $order );
		$document_type = 'invoice' === $document_type ? 'invoice' : 'receipt';

		$order->update_meta_data( self::META_DOCUMENT_TYPE, $document_type );

		if ( 'invoice' === $document_type ) {
			foreach ( self::BLOCK_FIELD_META_MAP as $field_id => $meta_key ) {
				$order->update_meta_data( $meta_key, sanitize_text_field( (string) $checkout_fields->get_field_from_object( $field_id, $order ) ) );
			}
		}

		$order->save();
	}

	/**
	 * The WooCommerce Blocks additional-checkout-fields service, or null when
	 * it isn't available (older WooCommerce without the Blocks package).
	 *
	 * @return ?\Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields
	 */
	private function block_checkout_fields_service(): ?\Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Package::class ) ) {
			return null;
		}

		return \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
	}

	/**
	 * Default value for the `billit/document-type` block checkout field: the
	 * block Additional Checkout Fields API has no per-field `default` option
	 * (see register_block_fields()), so the default is supplied via the
	 * `woocommerce_get_default_value_for_{$key}` filter instead.
	 *
	 * @return string
	 */
	public function default_document_type(): string {
		return 'receipt';
	}
}
