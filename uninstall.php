<?php
/**
 * Uninstall routine: removes every option and cached transient this plugin
 * created, and cancels any pending Action Scheduler retries. Order meta
 * (`_billit_status`, `_billit_mark`, etc.) is deliberately left alone -- it's
 * the merchant's own business/accounting record, not plugin configuration,
 * and uninstalling the plugin must never erase evidence of what was
 * actually invoiced.
 *
 * @package BillitWoo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove this plugin's options, cached transients, and scheduled retries
 * from the current site (called once per site on multisite).
 *
 * @return void
 */
function billit_woo_uninstall_current_site(): void {
	global $wpdb;

	// The fixed-name options Connection/Settings/OrderDispatcher store --
	// see Connection::OPTION_*, OrderDispatcher::OPTION_DISCONNECTED_NOTICE,
	// and the "billit_woo_trigger"/"billit_woo_email_link" WC_Admin_Settings
	// fields Settings::get_settings() declares.
	$options = [
		'billit_woo_token',
		'billit_woo_secret',
		'billit_woo_endpoint',
		'billit_woo_app_url',
		'billit_woo_reconnect_needed',
		'billit_woo_store_disconnected',
		'billit_woo_trigger',
		'billit_woo_email_link',
	];

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// The one-time connect-handshake transient (Connection::STATE_TRANSIENT)
	// -- a fixed name, so delete_transient() (rather than a LIKE query)
	// covers it.
	delete_transient( 'billit_woo_connect_state' );

	// The vat-lookup cache (RestApi::vat_lookup(), "billit_afm_{afm}") and
	// the per-IP rate-limit counter ("billit_afm_rl_{md5(ip)}", also matched
	// by this prefix) are both dynamically named per ΑΦΜ/IP, so there is no
	// WP API for "delete every transient matching this prefix" -- the names
	// are found with a direct, prepared LIKE query against the options
	// table, then each is removed via delete_transient() (rather than a raw
	// DELETE) so both its value AND timeout rows are removed together and
	// any persistent object cache is invalidated correctly.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall routine; finding the dynamically-named transients to delete has no non-direct-query API.
	$transient_names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( '_transient_billit_afm_' ) . '%'
		)
	);

	foreach ( $transient_names as $option_name ) {
		delete_transient( substr( $option_name, strlen( '_transient_' ) ) );
	}

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'billit_woo_push_order', null, 'billit-woo' );
	}
}

if ( is_multisite() ) {
	// Prefixed because uninstall.php runs at global scope, so these become globals.
	$billit_woo_site_ids = get_sites( [ 'fields' => 'ids' ] );

	foreach ( $billit_woo_site_ids as $billit_woo_site_id ) {
		switch_to_blog( (int) $billit_woo_site_id );
		billit_woo_uninstall_current_site();
		restore_current_blog();
	}
} else {
	billit_woo_uninstall_current_site();
}
