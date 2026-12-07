<?php
/**
 * Plugin Name:          K inventory: Order Picking for WooCommerce
 * Plugin URI:           https://www.k-inventory.com/logiciel-de-stock-et-inventaire-e-commerce-retail
 * Description:          Connects WooCommerce to K inventory: orders are sent for picking, products are kept in line with stock references, and the picking status comes back into the order.
 * Version:              1.0.2
 * Author:               K inventory
 * Author URI:           https://www.k-inventory.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          k-inventory-for-woocommerce
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.1
 *
 * @package K_Inventory_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'KINV_VERSION', '1.0.2' );
define( 'KINV_PLUGIN_FILE', __FILE__ );
define( 'KINV_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

define( 'KINV_META_GUID', '_kinv_order_guid' );
define( 'KINV_META_STATUS', '_kinv_order_status' );
define( 'KINV_META_ERROR', '_kinv_last_error' );

// A test environment overrides them in wp-config.php.
if ( ! defined( 'KINV_APP_URL' ) ) {
	define( 'KINV_APP_URL', 'https://app.k-inventory.com' );
}
if ( ! defined( 'KINV_API_URL' ) ) {
	define( 'KINV_API_URL', 'https://api.k-inventory.com' );
}

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', 'kinv_bootstrap' );

/**
 * Loads the plugin once WooCommerce is known to be present.
 */
function kinv_bootstrap() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'kinv_missing_woocommerce_notice' );
		return;
	}

	require_once KINV_PLUGIN_DIR . 'includes/class-kinv-client.php';
	require_once KINV_PLUGIN_DIR . 'includes/class-kinv-integration.php';
	require_once KINV_PLUGIN_DIR . 'includes/class-kinv-order-sync.php';
	require_once KINV_PLUGIN_DIR . 'includes/class-kinv-cron.php';
	require_once KINV_PLUGIN_DIR . 'includes/class-kinv-product-sync.php';
	require_once KINV_PLUGIN_DIR . 'includes/class-kinv-connect.php';
	require_once KINV_PLUGIN_DIR . 'includes/class-kinv-bulk-sync.php';

	add_filter(
		'woocommerce_integrations',
		function ( $integrations ) {
			$integrations[] = 'KINV_Integration';
			return $integrations;
		}
	);

	KINV_Order_Sync::init();
	KINV_Product_Sync::init();
	KINV_Cron::init();
	KINV_Connect::init();
	KINV_Bulk_Sync::init();

	add_action( 'admin_notices', 'kinv_render_admin_notices' );
	add_action( 'admin_notices', 'kinv_render_status_notices' );
	add_action( 'admin_enqueue_scripts', 'kinv_enqueue_notice_dismissal' );
	add_action( 'admin_enqueue_scripts', 'kinv_enqueue_disconnect_confirmation' );
	add_action( 'wp_ajax_kinv_dismiss_notice', 'kinv_dismiss_notice' );
	add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', 'kinv_apply_posts_meta_query', 10, 2 );
	add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'kinv_plugin_action_links' );
	add_action( 'admin_init', 'kinv_add_privacy_policy_content' );
}

/**
 * Suggests a paragraph for the privacy policy of the shop, under Settings > Privacy.
 */
function kinv_add_privacy_policy_content() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}

	$content = sprintf(
		'<p class="privacy-policy-tutorial">%1$s</p><p>%2$s</p>',
		esc_html__( 'K inventory for WooCommerce sends the orders of the shop to K inventory for picking. You can add this paragraph to your privacy policy.', 'k-inventory-for-woocommerce' ),
		sprintf(
			/* translators: %s: address of the K inventory privacy policy. */
			esc_html__( 'This shop uses K inventory to pick and ship orders. When you place an order, your name, email address, phone number, shipping address and the content of your order are sent to K inventory (K inventory SAS, France), which processes them on our behalf. K inventory privacy policy: %s', 'k-inventory-for-woocommerce' ),
			'<a href="https://www.k-inventory.com/politique-de-confidentialite">https://www.k-inventory.com/politique-de-confidentialite</a>'
		)
	);

	wp_add_privacy_policy_content( __( 'K inventory for WooCommerce', 'k-inventory-for-woocommerce' ), wp_kses_post( $content ) );
}

/**
 * Adds a link to the settings in the row of the plugin, on the Plugins screen.
 *
 * @param array $links Links of the row.
 * @return array
 */
function kinv_plugin_action_links( $links ) {
	$settings = sprintf(
		'<a href="%s">%s</a>',
		esc_url( kinv_settings_url() ),
		esc_html__( 'Settings', 'k-inventory-for-woocommerce' )
	);
	array_unshift( $links, $settings );

	return $links;
}

/**
 * Queues a message for the next admin page, as product saves end with a redirect.
 *
 * @param string $message Message.
 * @param string $type    error, warning or success.
 */
function kinv_add_admin_notice( $message, $type = 'error' ) {
	$user_id = get_current_user_id();
	if ( ! $user_id ) {
		return;
	}

	$notices = get_transient( 'kinv_notices_' . $user_id );
	$notices = is_array( $notices ) ? $notices : array();
	$notice  = array(
		'message' => $message,
		'type'    => $type,
	);
	if ( in_array( $notice, $notices, true ) ) {
		return;
	}
	$notices[] = $notice;
	set_transient( 'kinv_notices_' . $user_id, $notices, HOUR_IN_SECONDS );
}

/**
 * Prints and forgets the queued messages.
 */
function kinv_render_admin_notices() {
	$key     = 'kinv_notices_' . get_current_user_id();
	$notices = get_transient( $key );
	if ( ! is_array( $notices ) ) {
		return;
	}

	delete_transient( $key );
	foreach ( $notices as $notice ) {
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $notice['type'] ),
			esc_html( $notice['message'] )
		);
	}
}

/**
 * Invites to connect the shop, and warns while the trial is over or K inventory refuses the orders.
 */
function kinv_render_status_notices() {
	if ( ! current_user_can( 'manage_woocommerce' ) || kinv_is_settings_screen() ) {
		return;
	}

	$screen    = get_current_screen();
	$screen_id = $screen ? $screen->id : '';
	$user_id   = get_current_user_id();

	$trial_expired = (int) get_option( 'kinv_trial_expired' );
	if ( $trial_expired ) {
		// The option holds when the trial was found over: a later expiry shows the notice again.
		$dismissed = (int) get_user_meta( $user_id, 'kinv_dismissed_trial', true ) === $trial_expired;
		if ( ! $dismissed && in_array( $screen_id, array( 'plugins', 'dashboard', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			printf(
				'<div class="notice notice-error is-dismissible" data-kinv-notice="trial"><p>%1$s <a href="%2$s" target="_blank" rel="noopener">%3$s</a></p></div>',
				esc_html__( 'Your K inventory trial period has ended: orders and products are no longer sent.', 'k-inventory-for-woocommerce' ),
				esc_url( KINV_APP_URL ),
				esc_html__( 'Subscribe in K inventory', 'k-inventory-for-woocommerce' )
			);
		}
		return;
	}

	// The button starts the connection itself, as the one of the settings does: no detour through them.
	if ( ! kinv_is_configured() && ! get_user_meta( $user_id, 'kinv_dismissed_connect', true ) && in_array( $screen_id, array( 'plugins', 'plugin-install', 'dashboard' ), true ) ) {
		printf(
			'<div class="notice notice-info is-dismissible" data-kinv-notice="connect"><p>%1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a> %4$s <a href="%5$s">%6$s</a></p></div>',
			esc_html__( 'K inventory for WooCommerce is active. Connect your shop to send orders to K inventory for picking and follow their picking from the shop.', 'k-inventory-for-woocommerce' ),
			esc_url( KINV_Connect::start_url() ),
			esc_html__( 'Connect to K inventory', 'k-inventory-for-woocommerce' ),
			esc_html__( 'No account yet?', 'k-inventory-for-woocommerce' ),
			esc_url( KINV_Connect::start_url( true ) ),
			esc_html__( 'Start a free 14-day trial', 'k-inventory-for-woocommerce' )
		);
	}

	// Shown where it matters, not on every screen: a shop may sync its products only, on purpose.
	$orders_refusal = kinv_orders_refusal_message();
	if ( '' !== $orders_refusal && in_array( $screen_id, array( 'plugins', 'dashboard', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
		printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $orders_refusal ) );
	}
}

/**
 * Remembers the closing of a status notice: WordPress only hides it until the next page.
 */
function kinv_enqueue_notice_dismissal() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	$script = sprintf(
		'jQuery( document ).on( "click", "[data-kinv-notice] .notice-dismiss", function () {' .
		' jQuery.post( ajaxurl, { action: "kinv_dismiss_notice", notice: jQuery( this ).closest( "[data-kinv-notice]" ).data( "kinvNotice" ), _ajax_nonce: %s } );' .
		' } );',
		wp_json_encode( wp_create_nonce( 'kinv_dismiss_notice' ) )
	);
	wp_add_inline_script( 'common', $script );
}

/**
 * Asks for confirmation before the shop is disconnected.
 * Not limited to the settings screen: WooCommerce also shows them without the section in the address.
 */
function kinv_enqueue_disconnect_confirmation() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	wp_add_inline_script(
		'common',
		'jQuery( document ).on( "click", "[data-kinv-confirm]", function () { return window.confirm( jQuery( this ).data( "kinvConfirm" ) ); } );'
	);
}

/**
 * Records that the current user closed a status notice.
 */
function kinv_dismiss_notice() {
	check_ajax_referer( 'kinv_dismiss_notice' );
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( null, 403 );
	}

	$notice  = isset( $_POST['notice'] ) ? sanitize_key( wp_unslash( $_POST['notice'] ) ) : '';
	$user_id = get_current_user_id();
	if ( 'trial' === $notice ) {
		update_user_meta( $user_id, 'kinv_dismissed_trial', (int) get_option( 'kinv_trial_expired' ) );
	} elseif ( 'connect' === $notice ) {
		update_user_meta( $user_id, 'kinv_dismissed_connect', 1 );
	}

	wp_send_json_success();
}

/**
 * Records why K inventory refuses the orders of the shop, or that it accepts them again, once per change.
 *
 * @param string $reason Message of K inventory, empty when it accepts the orders.
 */
function kinv_set_orders_refusal( $reason ) {
	if ( (string) get_option( 'kinv_orders_refusal', '' ) === $reason ) {
		return;
	}

	if ( '' === $reason ) {
		delete_option( 'kinv_orders_refusal' );
	} else {
		update_option( 'kinv_orders_refusal', $reason, false );
	}
}

/**
 * Tells that the orders are not created in K inventory, with the reason it gave.
 *
 * @return string Empty while K inventory accepts the orders.
 */
function kinv_orders_refusal_message() {
	$reason = (string) get_option( 'kinv_orders_refusal', '' );
	if ( '' === $reason ) {
		return '';
	}

	return sprintf(
		/* translators: %s: reason given by K inventory, a full sentence. */
		__( 'K inventory does not accept the orders of this shop: they are not created in K inventory, while your products are still synchronized. Reason given by K inventory: %s', 'k-inventory-for-woocommerce' ),
		$reason
	);
}

/**
 * Records whether K inventory refuses the key because the trial is over, once per change.
 *
 * @param bool $expired Whether the last answer was a refusal for an expired trial.
 */
function kinv_set_trial_expired( $expired ) {
	if ( (bool) get_option( 'kinv_trial_expired' ) === $expired ) {
		return;
	}

	if ( $expired ) {
		update_option( 'kinv_trial_expired', time() );
	} else {
		delete_option( 'kinv_trial_expired' );
	}
}

/**
 * Finds orders by their meta data, whichever way the shop stores its orders.
 *
 * @param array $args       Arguments of wc_get_orders().
 * @param array $meta_query Meta query clauses.
 * @return array
 */
function kinv_get_orders_by_meta( $args, $meta_query ) {
	$args['meta_query']      = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- read by the orders table.
	$args['kinv_meta_query'] = $meta_query;
	return wc_get_orders( $args );
}

/**
 * Passes the meta query on to the posts query: shops storing orders as posts ignore meta_query.
 *
 * @param array $query      WP_Query arguments.
 * @param array $query_vars Arguments of wc_get_orders().
 * @return array
 */
function kinv_apply_posts_meta_query( $query, $query_vars ) {
	if ( ! empty( $query_vars['kinv_meta_query'] ) ) {
		$query['meta_query'] = array_merge( isset( $query['meta_query'] ) ? $query['meta_query'] : array(), $query_vars['kinv_meta_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- same query as with the orders table.
	}
	return $query;
}

/**
 * Stops unless the request comes from an administrator of the shop, through one of the buttons.
 *
 * @param string $action Nonce action.
 */
function kinv_check_admin_request( $action ) {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You are not allowed to manage the K inventory connection.', 'k-inventory-for-woocommerce' ), 403 );
	}
	check_admin_referer( $action );
}

/**
 * Address of the settings of the plugin.
 *
 * @param array $args Extra query arguments.
 * @return string
 */
function kinv_settings_url( $args = array() ) {
	return add_query_arg( $args, admin_url( 'admin.php?page=wc-settings&tab=integration&section=kinv' ) );
}

/**
 * Tells whether the current screen is the settings of the plugin, which show the state themselves.
 *
 * @return bool
 */
function kinv_is_settings_screen() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only, picks the screen.
	$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	return 'wc-settings' === $page && 'kinv' === $section;
}

/**
 * Tells the administrator why the plugin is idle.
 */
function kinv_missing_woocommerce_notice() {
	echo '<div class="notice notice-error"><p>';
	esc_html_e( 'K inventory for WooCommerce requires WooCommerce to be installed and active.', 'k-inventory-for-woocommerce' );
	echo '</p></div>';
}

/**
 * Reads one plugin setting.
 *
 * @param string $key     Setting name.
 * @param string $default Value returned when the setting was never saved.
 * @return string
 */
function kinv_get_setting( $key, $default = '' ) {
	$settings = get_option( 'woocommerce_kinv_settings', array() );
	return isset( $settings[ $key ] ) && '' !== $settings[ $key ] ? $settings[ $key ] : $default;
}

/**
 * Tells whether the plugin can call K inventory: the sync runs as soon as the key is set.
 *
 * @return bool
 */
function kinv_is_configured() {
	return '' !== kinv_get_setting( 'api_key' );
}

register_deactivation_hook( __FILE__, 'kinv_deactivate' );

/**
 * Removes the scheduled poll so a deactivated plugin stops calling K inventory.
 */
function kinv_deactivate() {
	wp_clear_scheduled_hook( 'kinv_poll_orders' );
}
