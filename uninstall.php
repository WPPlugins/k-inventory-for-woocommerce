<?php
/**
 * Revokes the key of the connection and removes the plugin settings, product marks and scheduled task when the plugin is deleted.
 *
 * @package K_Inventory_For_WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// A key created by the connection serves this shop only: it is revoked, so that no valid key outlives the plugin.
// A key entered by hand may serve elsewhere and is left alone.
$kinv_settings = get_option( 'woocommerce_kinv_settings' );
if ( is_array( get_option( 'kinv_connection' ) ) && ! empty( $kinv_settings['api_key'] ) ) {
	require_once __DIR__ . '/includes/class-kinv-client.php';
	// The plugin file is not loaded here: only wp-config.php may have defined the address.
	wp_remote_request(
		KINV_Client::normalize_url( defined( 'KINV_API_URL' ) ? KINV_API_URL : 'https://api.k-inventory.com' ) . 'apiKeys/me',
		array(
			'method'  => 'DELETE',
			'timeout' => 10,
			'headers' => array( 'X-API-KEY' => $kinv_settings['api_key'] ),
		)
	);
}

delete_option( 'woocommerce_kinv_settings' );
delete_option( 'kinv_connection' );
delete_option( 'kinv_trial_expired' );
delete_option( 'kinv_orders_refusal' );
delete_option( 'kinv_catalog_sync' );
delete_metadata( 'user', 0, 'kinv_dismissed_trial', '', true );
delete_metadata( 'user', 0, 'kinv_dismissed_connect', '', true );
// Without them, a shop that installs the plugin again would take its products for already sent.
delete_post_meta_by_key( '_kinv_sku' );
delete_post_meta_by_key( '_kinv_fingerprint' );
wp_clear_scheduled_hook( 'kinv_poll_orders' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'k-inventory' );
}
