<?php
/**
 * Builds the contract-exact JSON envelope pushed to Billit for an order.
 *
 * @package BillitWoo
 */

// phpcs:disable WordPress.Files.FileName -- filename intentionally matches the class name
// (BillitWoo\PayloadBuilder), per the tiny spl_autoload_register in the main plugin file.

namespace BillitWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Translates a WC_Order into the wire envelope Billit expects: envelope
 * metadata, order/billing/billit-specific fields, and money-as-string line
 * items, shipping lines, fee lines, and coupon lines.
 */
class PayloadBuilder {

	/**
	 * Build the full envelope for a given order and event.
	 *
	 * @param \WC_Order $order    The order to build the payload for.
	 * @param string    $event    The event name, e.g. "order.push".
	 * @param int       $revision The push revision, used in the idempotency key.
	 * @return array<string, mixed>
	 */
	public static function for_order( \WC_Order $order, string $event, int $revision ): array {
		$money = static fn ( $value ): string => (string) wc_format_decimal( $value, 2 );

		$line_items = [];
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$line_items[] = [
				'product_id' => $item->get_product_id(),
				'sku'        => $item->get_product() ? $item->get_product()->get_sku() : '',
				'name'       => $item->get_name(),
				'quantity'   => $item->get_quantity(),
				'subtotal'   => $money( $item->get_subtotal() ),
				'total'      => $money( $item->get_total() ),
				'total_tax'  => $money( $item->get_total_tax() ),
				'tax_rates'  => self::tax_rates_for( $item ),
			];
		}

		$shipping_lines = [];
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$shipping_lines[] = [
				'method_title' => $item->get_method_title(),
				'total'        => $money( $item->get_total() ),
				'total_tax'    => $money( $item->get_total_tax() ),
				'tax_rates'    => self::tax_rates_for( $item ),
			];
		}

		$fee_lines = [];
		foreach ( $order->get_items( 'fee' ) as $item ) {
			$fee_lines[] = [
				'name'      => $item->get_name(),
				'total'     => $money( $item->get_total() ),
				'total_tax' => $money( $item->get_total_tax() ),
				'tax_rates' => self::tax_rates_for( $item ),
			];
		}

		$coupon_lines = [];
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$coupon_lines[] = [
				'code'     => $item->get_code(),
				'discount' => $money( $item->get_discount() ),
			];
		}

		$is_invoice = 'invoice' === $order->get_meta( '_billit_document_type' );

		return [
			'schema_version'  => 1,
			'event'           => $event,
			'site_url'        => home_url(),
			'plugin_version'  => BILLIT_WOO_VERSION,
			'wc_version'      => WC()->version,
			'idempotency_key' => sprintf( '%s:order:%d:v%d', wp_parse_url( home_url(), PHP_URL_HOST ), $order->get_id(), $revision ),
			'data'            => [
				'order'          => [
					'id'                 => $order->get_id(),
					'number'             => $order->get_order_number(),
					'status'             => $order->get_status(),
					'currency'           => $order->get_currency(),
					'prices_include_tax' => $order->get_prices_include_tax(),
					'date_created'       => $order->get_date_created() ? $order->get_date_created()->format( 'Y-m-d\TH:i:s' ) : null,
					'date_paid'          => $order->get_date_paid() ? $order->get_date_paid()->format( 'Y-m-d\TH:i:s' ) : null,
					'customer_note'      => $order->get_customer_note(),
					'total'              => $money( $order->get_total() ),
					'total_tax'          => $money( $order->get_total_tax() ),
					'discount_total'     => $money( $order->get_discount_total() ),
					'shipping_total'     => $money( $order->get_shipping_total() ),
				],
				'billing'        => [
					'first_name' => $order->get_billing_first_name(),
					'last_name'  => $order->get_billing_last_name(),
					'company'    => $order->get_billing_company(),
					'address_1'  => $order->get_billing_address_1(),
					'address_2'  => $order->get_billing_address_2(),
					'city'       => $order->get_billing_city(),
					'postcode'   => $order->get_billing_postcode(),
					'country'    => $order->get_billing_country(),
					'email'      => $order->get_billing_email(),
					'phone'      => $order->get_billing_phone(),
				],
				'billit_fields'  => [
					'document_type' => $is_invoice ? 'invoice' : 'receipt',
					'vat_number'    => $is_invoice ? self::meta_or_null( $order, '_billit_vat_number' ) : null,
					'tax_office'    => $is_invoice ? self::meta_or_null( $order, '_billit_tax_office' ) : null,
					'company_name'  => $is_invoice ? self::meta_or_null( $order, '_billit_company_name' ) : null,
					'activity'      => $is_invoice ? self::meta_or_null( $order, '_billit_activity' ) : null,
				],
				'line_items'     => $line_items,
				'shipping_lines' => $shipping_lines,
				'fee_lines'      => $fee_lines,
				'coupon_lines'   => $coupon_lines,
				'payment'        => [
					'method_id'    => $order->get_payment_method(),
					'method_title' => $order->get_payment_method_title(),
				],
			],
		];
	}

	/**
	 * An order meta value, or null when it's unset/empty.
	 *
	 * @param \WC_Order $order The order to read meta from.
	 * @param string    $key   The meta key.
	 * @return ?string
	 */
	private static function meta_or_null( \WC_Order $order, string $key ): ?string {
		$value = (string) $order->get_meta( $key );

		return '' === $value ? null : $value;
	}

	/**
	 * Percent-string rates ("24" not "24.00") with 2-decimal string amounts,
	 * per the contract.
	 *
	 * @param \WC_Order_Item $item The line/shipping/fee item to read taxes from.
	 * @return array<int, array{rate: string, amount: string}>
	 */
	private static function tax_rates_for( \WC_Order_Item $item ): array {
		$rates = [];
		$taxes = $item->get_taxes();

		foreach ( ( $taxes['total'] ?? [] ) as $rate_id => $amount ) {
			if ( '' === $amount || null === $amount ) {
				continue;
			}
			$percent = \WC_Tax::get_rate_percent_value( $rate_id );
			$rates[] = [
				'rate'   => rtrim( rtrim( number_format( (float) $percent, 4, '.', '' ), '0' ), '.' ),
				'amount' => (string) wc_format_decimal( $amount, 2 ),
			];
		}

		return $rates;
	}
}
