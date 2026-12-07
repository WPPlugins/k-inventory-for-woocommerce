<?php
/**
 * Brings the picking status back from K inventory.
 *
 * @package K_Inventory_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the schedule and updates the orders still being picked.
 */
class KINV_Cron {

	/**
	 * Statuses after which an order is no longer polled.
	 *
	 * @var array
	 */
	private static $final_statuses = array( 'completed', 'cancelled' );

	/**
	 * Hooks the schedule and the poll.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
		add_action( 'kinv_poll_orders', array( __CLASS__, 'poll' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Schedules the poll on init: during activation the custom interval is not declared yet.
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( 'kinv_poll_orders' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'kinv_fifteen_minutes', 'kinv_poll_orders' );
		}
	}

	/**
	 * Declares the interval used by the scheduled event.
	 *
	 * @param array $schedules Existing schedules.
	 * @return array
	 */
	public static function add_schedule( $schedules ) {
		$schedules['kinv_fifteen_minutes'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every fifteen minutes (K inventory)', 'k-inventory-for-woocommerce' ),
		);

		return $schedules;
	}

	/**
	 * Reads the status of every order still being picked.
	 */
	public static function poll() {
		if ( ! kinv_is_configured() ) {
			return;
		}

		$orders = kinv_get_orders_by_meta(
			array( 'limit' => 50 ),
			array(
				array(
					'key'     => KINV_META_GUID,
					'compare' => 'EXISTS',
				),
				array(
					'key'     => KINV_META_STATUS,
					'value'   => self::$final_statuses,
					'compare' => 'NOT IN',
				),
			)
		);

		$guids = array();
		foreach ( $orders as $order ) {
			$guids[] = (string) $order->get_meta( KINV_META_GUID );
		}
		$guids = array_values( array_filter( $guids, 'strlen' ) );
		if ( empty( $guids ) ) {
			return;
		}

		// One search for all of them, not one read per order.
		$remotes = ( new KINV_Client() )->get_orders( $guids );
		foreach ( $orders as $order ) {
			self::refresh( $order, $remotes );
		}
	}

	/**
	 * Updates one order from its K inventory counterpart.
	 *
	 * @param WC_Order       $order   Order to refresh.
	 * @param array|WP_Error $remotes K inventory orders by guid, or why they could not be read.
	 */
	private static function refresh( $order, $remotes ) {
		$guid = (string) $order->get_meta( KINV_META_GUID );
		if ( '' === $guid ) {
			return;
		}

		$remote = is_wp_error( $remotes ) ? $remotes : $remotes[ $guid ];
		if ( is_wp_error( $remote ) ) {
			$order->update_meta_data( KINV_META_ERROR, $remote->get_error_message() );
			$order->save();
			return;
		}

		// The read went through: the error an earlier read left on the order no longer holds.
		$had_error = '' !== (string) $order->get_meta( KINV_META_ERROR );
		$order->delete_meta_data( KINV_META_ERROR );

		$status = isset( $remote['status'] ) ? $remote['status'] : '';
		if ( '' === $status || $status === (string) $order->get_meta( KINV_META_STATUS ) ) {
			if ( $had_error ) {
				$order->save();
			}
			return;
		}

		$order->update_meta_data( KINV_META_STATUS, $status );
		$order->add_order_note(
			sprintf(
				/* translators: %s: picking status reported by K inventory. */
				__( 'K inventory picking status: %s', 'k-inventory-for-woocommerce' ),
				self::status_label( $status )
			)
		);
		// A cancelled, refunded or failed order keeps its status: the shop decided it.
		if ( 'completed' === $status && $order->has_status( array( 'pending', 'on-hold', 'processing' ) ) ) {
			$order->set_status( 'completed', __( 'Shipped from K inventory.', 'k-inventory-for-woocommerce' ) );
		}
		$order->save();

		/**
		 * Fires when K inventory reports a new picking status for the order.
		 *
		 * @param string   $status K inventory status.
		 * @param WC_Order $order  WooCommerce order.
		 */
		do_action( 'kinv_picking_status_changed', $status, $order );
	}

	/**
	 * Turns a K inventory status code into a readable label.
	 *
	 * @param string $status K inventory status code.
	 * @return string
	 */
	private static function status_label( $status ) {
		$labels = array(
			'pending'     => __( 'waiting for picking', 'k-inventory-for-woocommerce' ),
			'in_progress' => __( 'picking in progress', 'k-inventory-for-woocommerce' ),
			'completed'   => __( 'picked and shipped', 'k-inventory-for-woocommerce' ),
			'cancelled'   => __( 'cancelled', 'k-inventory-for-woocommerce' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}
}
