<?php
/**
 * Sends the whole catalogue, and resends the orders that failed, in the background.
 *
 * @package K_Inventory_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs the long sends with Action Scheduler, which ships with WooCommerce.
 *
 * The catalogue goes in batches that K inventory processes in the background: the plugin sends a batch, reads
 * its state every minute, records the products that went through, then sends the next one.
 */
class KINV_Bulk_Sync {

	/**
	 * Progress of the last catalogue send.
	 */
	const OPTION_CATALOG = 'kinv_catalog_sync';

	/**
	 * Orders resent per batch, so that one batch stays well within the PHP time limit.
	 */
	const BATCH_SIZE = 20;

	/**
	 * Products read per page of the catalogue: a page gives one batch, more when its variations exceed LOT_SIZE.
	 */
	const PAGE_SIZE = 200;

	/**
	 * References sent per batch. K inventory accepts 500 at most.
	 */
	const LOT_SIZE = 200;

	/**
	 * Seconds between two reads of the state of a batch.
	 */
	const CHECK_DELAY = 60;

	/**
	 * Action Scheduler group of the plugin.
	 */
	const GROUP = 'k-inventory';

	/**
	 * Product statuses that make up the catalogue.
	 */
	const PRODUCT_STATUSES = array( 'publish', 'private', 'draft', 'pending' );

	/**
	 * Hooks the admin buttons and the background actions.
	 */
	public static function init() {
		add_action( 'admin_post_kinv_sync_catalog', array( __CLASS__, 'start_catalog' ) );
		add_action( 'admin_post_kinv_resend_orders', array( __CLASS__, 'start_resend' ) );
		add_action( 'kinv_sync_catalog_batch', array( __CLASS__, 'run_catalog_batch' ) );
		add_action( 'kinv_check_catalog_batch', array( __CLASS__, 'check_catalog_batch' ) );
		add_action( 'kinv_resend_orders', array( __CLASS__, 'run_resend' ) );
	}

	/**
	 * Address of the button that sends the catalogue.
	 *
	 * @return string
	 */
	public static function catalog_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=kinv_sync_catalog' ), 'kinv_sync_catalog' );
	}

	/**
	 * Address of the button that resends the failed orders.
	 *
	 * @return string
	 */
	public static function resend_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=kinv_resend_orders' ), 'kinv_resend_orders' );
	}

	/**
	 * Progress of the last catalogue send.
	 *
	 * @return array|null Total, done, failed, last error and whether it still runs, plus where the send stands.
	 */
	public static function catalog_progress() {
		$progress = get_option( self::OPTION_CATALOG );
		return is_array( $progress ) ? $progress : null;
	}

	/**
	 * Orders that could not be sent and still wait for picking in the shop.
	 *
	 * @param int $limit Maximum number of orders.
	 * @return int[] Order ids.
	 */
	public static function failed_orders( $limit ) {
		return kinv_get_orders_by_meta(
			array(
				'limit'  => $limit,
				'return' => 'ids',
				'status' => array( 'wc-' . kinv_get_setting( 'trigger_status', 'processing' ) ),
			),
			array(
				array(
					'key'     => KINV_META_ERROR,
					'value'   => '',
					'compare' => '!=',
				),
				array(
					'key'     => KINV_META_GUID,
					'compare' => 'NOT EXISTS',
				),
			)
		);
	}

	/**
	 * Starts sending the catalogue.
	 */
	public static function start_catalog() {
		kinv_check_admin_request( 'kinv_sync_catalog' );

		$progress = self::catalog_progress();
		// A send that stopped moving, after a crash for instance, can be started again.
		$stalled = null !== $progress && ( empty( $progress['updated_at'] ) || $progress['updated_at'] < time() - 30 * MINUTE_IN_SECONDS );
		if ( kinv_is_configured() && ( null === $progress || empty( $progress['running'] ) || $stalled ) ) {
			$total = wc_get_products(
				array(
					'status'   => self::PRODUCT_STATUSES,
					'type'     => array( 'simple', 'variable' ),
					'limit'    => 1,
					'paginate' => true,
					'return'   => 'ids',
				)
			)->total;
			self::save(
				array(
					'total'      => (int) $total,
					'done'       => 0,
					'failed'     => 0,
					'refused'    => 0,
					'last_error' => '',
					'running'    => true,
					'page'       => 1,
					'offset'     => 0,
					'batch'      => '',
					'sent'       => array(),
					'retried'    => false,
					'adopted'    => false,
				)
			);
			// The actions of a stalled send would run beside the new one, on the same progress.
			as_unschedule_all_actions( 'kinv_sync_catalog_batch', array(), self::GROUP );
			as_unschedule_all_actions( 'kinv_check_catalog_batch', array(), self::GROUP );
			as_enqueue_async_action( 'kinv_sync_catalog_batch', array(), self::GROUP );
			kinv_add_admin_notice( __( 'Your products are being sent to K inventory in the background. You can leave this page.', 'k-inventory-for-woocommerce' ), 'success' );
		}

		self::back();
	}

	/**
	 * Sends the next batch of the catalogue, from where the send stands.
	 */
	public static function run_catalog_batch() {
		$progress = self::catalog_progress();
		if ( null === $progress || empty( $progress['running'] ) ) {
			return;
		}

		$lot = self::next_lot( $progress );
		if ( null === $lot ) {
			self::finish( $progress );
			return;
		}

		$batch = ( new KINV_Client() )->send_items_batch( $lot['rows'] );
		if ( is_wp_error( $batch ) && 'kinv_batch_in_progress' === $batch->get_error_code() ) {
			// A batch of an earlier send is still running: wait for it, then send this one.
			$progress['batch']   = (string) $batch->get_error_data();
			$progress['adopted'] = true;
			self::wait( $progress );
			return;
		}
		if ( is_wp_error( $batch ) ) {
			self::stop_or_retry( $progress, $batch, 'kinv_sync_catalog_batch' );
			return;
		}

		$progress['attempts'] = 0;
		$progress['batch']    = $batch['guid'];
		$progress['sent']     = $lot['sent'];
		$progress['count']   = $lot['count'];
		$progress['parents'] = $lot['parents'];
		self::wait( $progress );
	}

	/**
	 * Reads the state of the batch sent last, then records it and goes on, or waits again.
	 */
	public static function check_catalog_batch() {
		$progress = self::catalog_progress();
		if ( null === $progress || empty( $progress['running'] ) || empty( $progress['batch'] ) ) {
			return;
		}

		$batch = ( new KINV_Client() )->get_items_batch( $progress['batch'] );
		if ( is_wp_error( $batch ) ) {
			self::stop_or_retry( $progress, $batch, 'kinv_check_catalog_batch' );
			return;
		}
		$progress['attempts'] = 0;

		if ( in_array( $batch['status'], array( 'not_started', 'in_progress' ), true ) ) {
			self::wait( $progress );
			return;
		}

		if ( ! empty( $progress['adopted'] ) ) {
			// The batch of an earlier send is over: this send goes on from where it stood.
			self::send_next( $progress, false );
			return;
		}

		// K inventory creates or updates by name: sending a stopped batch once more doubles nothing.
		if ( 'failed' === $batch['status'] && empty( $progress['retried'] ) ) {
			$progress['retried'] = true;
			self::send_next( $progress, false );
			return;
		}

		self::record( $progress, $batch );
		self::send_next( $progress, true );
	}

	/**
	 * Starts resending the failed orders.
	 */
	public static function start_resend() {
		kinv_check_admin_request( 'kinv_resend_orders' );

		if ( kinv_is_configured() ) {
			as_enqueue_async_action( 'kinv_resend_orders', array(), self::GROUP );
			kinv_add_admin_notice( __( 'The orders that failed are being sent again in the background. Each order shows the result in its notes.', 'k-inventory-for-woocommerce' ), 'success' );
		}

		self::back();
	}

	/**
	 * Resends one batch of failed orders, then the next one while some get through.
	 */
	public static function run_resend() {
		$ids  = self::failed_orders( self::BATCH_SIZE );
		$sent = 0;
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order && true === KINV_Order_Sync::push_order( $order ) ) {
				++$sent;
			}
		}

		// Stops when nothing gets through, for instance while the trial is over.
		if ( count( $ids ) === self::BATCH_SIZE && $sent > 0 ) {
			as_enqueue_async_action( 'kinv_resend_orders', array(), self::GROUP );
		}
	}

	/**
	 * Finds the next lines to send: up to LOT_SIZE references of the page the send stands on.
	 *
	 * @param array $progress Progress, moved past the pages that have nothing to send.
	 * @return array|null Lines; what was sent of each product (reference and fingerprint, by product id), to mark
	 *                    it once the batch went through; number of references and of products of the page. Null at
	 *                    the end of the catalogue.
	 */
	private static function next_lot( &$progress ) {
		while ( true ) {
			$ids = wc_get_products(
				array(
					'status'  => self::PRODUCT_STATUSES,
					'type'    => array( 'simple', 'variable' ),
					'limit'   => self::PAGE_SIZE,
					'page'    => (int) $progress['page'],
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'ids',
				)
			);
			if ( empty( $ids ) ) {
				return null;
			}

			$rows  = array();
			$marks = array();
			foreach ( $ids as $id ) {
				$product  = wc_get_product( $id );
				$products = $product && $product->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', $product->get_children() ) ) : array( $product );
				foreach ( $products as $one ) {
					$row = KINV_Product_Sync::bulk_row( $one );
					if ( null !== $row ) {
						$rows[]  = $row;
						$marks[] = array(
							'reference'   => $row['name'],
							'fingerprint' => KINV_Product_Sync::fingerprint( $one ),
						);
					}
				}
			}

			$lot = array_slice( $rows, (int) $progress['offset'], self::LOT_SIZE );
			if ( ! empty( $lot ) ) {
				return array(
					'rows'    => $lot,
					'sent'    => array_combine(
						array_map( 'intval', wp_list_pluck( $lot, 'ref' ) ),
						array_slice( $marks, (int) $progress['offset'], self::LOT_SIZE )
					),
					'count'   => count( $rows ),
					'parents' => count( $ids ),
				);
			}

			$progress['done']  += count( $ids );
			$progress['page']   = (int) $progress['page'] + 1;
			$progress['offset'] = 0;
		}
	}

	/**
	 * Records a finished batch: the products that went through, and the ones K inventory refused.
	 *
	 * @param array $progress Progress.
	 * @param array $batch    State of the batch.
	 */
	private static function record( &$progress, $batch ) {
		if ( 'failed' === $batch['status'] ) {
			// The batch stopped: which products K inventory saved is unknown, so none is marked as synced.
			$saved                   = (int) $batch['created'] + (int) $batch['updated'];
			$progress['failed']     += max( 0, count( (array) $progress['sent'] ) - $saved );
			$progress['last_error']  = ! empty( $batch['error'] ) ? (string) $batch['error'] : __( 'K inventory stopped the processing of a batch of products. Send them again.', 'k-inventory-for-woocommerce' );
			return;
		}

		$failed  = array();
		$refused = array();
		foreach ( (array) $batch['rows'] as $row ) {
			$ref = isset( $row['ref'] ) ? (string) $row['ref'] : '';
			if ( isset( $row['status'] ) && 'failed' === $row['status'] ) {
				$failed[ $ref ] = $row;
			} elseif ( in_array( 'category', isset( $row['warnings'] ) ? (array) $row['warnings'] : array(), true ) ) {
				$refused[ $ref ] = true;
			}
		}

		// Marked with what was sent: a change made while K inventory processed the batch is sent at its own save.
		foreach ( (array) $progress['sent'] as $id => $mark ) {
			if ( ! isset( $failed[ (string) $id ] ) ) {
				KINV_Product_Sync::mark_synced( (int) $id, $mark['reference'], $mark['fingerprint'], isset( $refused[ (string) $id ] ) );
			}
		}

		$progress['failed'] += count( $failed );
		if ( ! empty( $failed ) ) {
			$first                  = reset( $failed );
			$progress['last_error'] = $first['name'] . ' : ' . implode( ' ', isset( $first['errors'] ) ? (array) $first['errors'] : array() );
		}

		// Shown with the outcome of the send in the settings: a notice would need a signed-in user.
		$progress['refused'] = ( isset( $progress['refused'] ) ? (int) $progress['refused'] : 0 ) + count( $refused );
	}

	/**
	 * Sends the next batch, after moving past the one just recorded when asked.
	 *
	 * @param array $progress Progress.
	 * @param bool  $advance  Whether the batch just read is done with.
	 */
	private static function send_next( $progress, $advance ) {
		if ( $advance ) {
			$progress['offset']  = (int) $progress['offset'] + self::LOT_SIZE;
			$progress['retried'] = false;
			if ( $progress['offset'] >= (int) $progress['count'] ) {
				$progress['done']  += (int) $progress['parents'];
				$progress['page']   = (int) $progress['page'] + 1;
				$progress['offset'] = 0;
			}
		}

		$progress['batch']   = '';
		$progress['sent']    = array();
		$progress['adopted'] = false;
		self::save( $progress );
		as_enqueue_async_action( 'kinv_sync_catalog_batch', array(), self::GROUP );
	}

	/**
	 * Tries the same step again in a minute when K inventory could not be reached, three times at most; otherwise
	 * ends the send with the error.
	 *
	 * @param array    $progress Progress.
	 * @param WP_Error $error    Error of the call.
	 * @param string   $step     Action that failed.
	 */
	private static function stop_or_retry( $progress, $error, $step ) {
		$data      = $error->get_error_data();
		$status    = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		$transient = 'http_request_failed' === $error->get_error_code() || 'kinv_bad_response' === $error->get_error_code() || $status >= 500;
		$attempts  = isset( $progress['attempts'] ) ? (int) $progress['attempts'] : 0;

		if ( ! $transient || $attempts >= 3 ) {
			$progress['last_error'] = $error->get_error_message();
			self::finish( $progress );
			return;
		}

		$progress['attempts'] = $attempts + 1;
		self::save( $progress );
		as_schedule_single_action( time() + self::CHECK_DELAY, $step, array(), self::GROUP );
	}

	/**
	 * Reads the state of the batch again in a minute.
	 *
	 * @param array $progress Progress.
	 */
	private static function wait( $progress ) {
		self::save( $progress );
		as_schedule_single_action( time() + self::CHECK_DELAY, 'kinv_check_catalog_batch', array(), self::GROUP );
	}

	/**
	 * Ends the send.
	 *
	 * @param array $progress Progress.
	 */
	private static function finish( $progress ) {
		$progress['running'] = false;
		$progress['batch']   = '';
		$progress['sent']    = array();
		self::save( $progress );
	}

	/**
	 * Saves the progress, with the time it last moved.
	 *
	 * @param array $progress Progress.
	 */
	private static function save( $progress ) {
		$progress['updated_at'] = time();
		update_option( self::OPTION_CATALOG, $progress, false );
	}

	/**
	 * Goes back to the settings.
	 */
	private static function back() {
		wp_safe_redirect( kinv_settings_url() );
		exit;
	}
}
