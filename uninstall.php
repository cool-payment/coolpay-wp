<?php
/**
 * Uninstall: removes the plugin settings and caches. Order data (meta and notes) is kept, it is part of the
 * store's records.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_coolpay_settings' );
delete_option( 'coolpay_wc_merchant_codes' );
delete_option( 'coolpay_wc_site_url' );
delete_transient( 'coolpay_wc_poll_scheduled' );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup of this plugin's transients and lock rows.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_coolpay_wc_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_coolpay_wc_' ) . '%',
		$wpdb->esc_like( 'coolpay_wc_lock_' ) . '%',
		$wpdb->esc_like( '_site_transient_coolpay_wc_' ) . '%',
		$wpdb->esc_like( '_site_transient_timeout_coolpay_wc_' ) . '%'
	)
);

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'coolpay_wc_poll_pending', array(), 'coolpay-for-woocommerce' );
}
