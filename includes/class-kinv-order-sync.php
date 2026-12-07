<?php
/**
 * Maps a WooCommerce order to a K inventory customer order and sends it.
 *
 * @package K_Inventory_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the payload, resolves stock locations and pushes the order.
 */
class KINV_Order_Sync {

	/**
	 * Fingerprint of what was last sent, so saving an unchanged order sends nothing.
	 */
	const META_FINGERPRINT = '_kinv_fingerprint';

	/**
	 * Set while the plugin saves an order itself, so that save is not synced back.
	 *
	 * @var bool
	 */
	private static $syncing = false;

	/**
	 * Hooks creation, update and cancellation.
	 */
	public static function init() {
		$status = kinv_get_setting( 'trigger_status', 'processing' );
		add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'on_status_reached' ), 10, 2 );

		// After a numbering plugin, which may change the number itself.
		add_filter( 'woocommerce_order_number', array( __CLASS__, 'prefixed_number' ), 20 );
		// Before the order list reads its search.
		add_action( 'admin_init', array( __CLASS__, 'search_without_prefix' ) );

		add_action( 'woocommerce_update_order', array( __CLASS__, 'on_order_updated' ), 10, 2 );

		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_order_cancelled' ) );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'on_order_cancelled' ) );
		add_action( 'woocommerce_trash_order', array( __CLASS__, 'on_order_cancelled' ) );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'on_order_cancelled' ) );

		// Shops that still store orders as posts do not fire the two hooks above.
		add_action( 'wp_trash_post', array( __CLASS__, 'on_post_removed' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'on_post_removed' ) );
	}

	/**
	 * Pushes the order the first time it reaches the configured status.
	 *
	 * @param int      $order_id WooCommerce order id.
	 * @param WC_Order $order    Order object.
	 */
	public static function on_status_reached( $order_id, $order = null ) {
		$order = self::synced_order( $order_id, $order );
		if ( ! $order ) {
			return;
		}

		if ( '' !== (string) $order->get_meta( KINV_META_GUID ) ) {
			return;
		}

		self::push_order( $order );
	}

	/**
	 * Sends one order and records the outcome on it.
	 *
	 * @param WC_Order $order Order to send.
	 * @return true|WP_Error
	 */
	public static function push_order( $order ) {
		$client  = new KINV_Client();
		$payload = self::build_payload( $order, $client );

		if ( is_wp_error( $payload ) ) {
			self::record_failure( $order, $payload );
			return $payload;
		}

		$created = $client->create_order( $payload );
		if ( is_wp_error( $created ) ) {
			self::record_failure( $order, $created );
			return $created;
		}

		$guid = isset( $created['guid'] ) ? $created['guid'] : '';
		$order->update_meta_data( KINV_META_GUID, $guid );
		$order->update_meta_data( KINV_META_STATUS, isset( $created['status'] ) ? $created['status'] : 'pending' );
		$order->update_meta_data( self::META_FINGERPRINT, self::fingerprint( $order ) );
		$order->delete_meta_data( KINV_META_ERROR );
		$order->add_order_note(
			sprintf(
				/* translators: %s: K inventory order identifier. */
				__( 'Sent to K inventory (order %s).', 'k-inventory-for-woocommerce' ),
				$payload['name']
			)
		);
		self::save( $order );

		return true;
	}

	/**
	 * Sends the changes of an order K inventory knows, only while it waits for picking.
	 *
	 * @param int      $order_id WooCommerce order id.
	 * @param WC_Order $order    Order object.
	 */
	public static function on_order_updated( $order_id, $order = null ) {
		$order = self::synced_order( $order_id, $order );
		if ( ! $order || '' === (string) $order->get_meta( KINV_META_GUID ) ) {
			return;
		}

		if ( in_array( $order->get_status(), array( 'cancelled', 'refunded', 'trash' ), true ) ) {
			return;
		}

		$fingerprint = self::fingerprint( $order );
		if ( $fingerprint === $order->get_meta( self::META_FINGERPRINT ) ) {
			return;
		}

		$client = new KINV_Client();
		$remote = self::remote_order( $client, (string) $order->get_meta( KINV_META_GUID ) );
		if ( is_wp_error( $remote ) ) {
			self::record_failure( $order, $remote );
			return;
		}

		$status = isset( $remote['status'] ) ? $remote['status'] : '';
		$order->delete_meta_data( KINV_META_ERROR );
		$order->update_meta_data( KINV_META_STATUS, $status );
		$order->update_meta_data( self::META_FINGERPRINT, $fingerprint );

		if ( 'pending' !== $status ) {
			$order->add_order_note(
				__( 'This change was not sent to K inventory: picking has already started. Update the order there by hand if needed.', 'k-inventory-for-woocommerce' )
			);
			self::save( $order );
			return;
		}

		$payload = self::build_payload( $order, $client );
		$updated = is_wp_error( $payload ) ? $payload : $client->update_order( $order->get_meta( KINV_META_GUID ), $payload );
		if ( is_wp_error( $updated ) ) {
			$order->delete_meta_data( self::META_FINGERPRINT );
			self::record_failure( $order, $updated );
			return;
		}

		$order->add_order_note( __( 'Changes sent to K inventory.', 'k-inventory-for-woocommerce' ) );
		self::save( $order );
	}

	/**
	 * Cancels the K inventory order when the WooCommerce order is cancelled, refunded, trashed or deleted.
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	public static function on_order_cancelled( $order_id ) {
		$order = self::synced_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$guid = (string) $order->get_meta( KINV_META_GUID );
		if ( '' === $guid || in_array( $order->get_meta( KINV_META_STATUS ), array( 'cancelled', 'completed' ), true ) ) {
			return;
		}

		$client = new KINV_Client();
		$remote = self::remote_order( $client, $guid );
		if ( is_wp_error( $remote ) ) {
			self::record_failure( $order, $remote );
			return;
		}

		$status = isset( $remote['status'] ) ? $remote['status'] : '';
		$order->delete_meta_data( KINV_META_ERROR );
		if ( 'completed' === $status ) {
			$order->update_meta_data( KINV_META_STATUS, $status );
			$order->add_order_note( __( 'Cancellation not sent to K inventory: the order has already been shipped.', 'k-inventory-for-woocommerce' ) );
			self::save( $order );
			return;
		}

		if ( 'cancelled' !== $status ) {
			$cancelled = $client->update_order( $guid, array( 'status' => 'cancelled' ) );
			if ( is_wp_error( $cancelled ) ) {
				self::record_failure( $order, $cancelled );
				return;
			}
			$order->add_order_note( __( 'Order cancelled in K inventory.', 'k-inventory-for-woocommerce' ) );
		}

		$order->update_meta_data( KINV_META_STATUS, 'cancelled' );
		self::save( $order );
	}

	/**
	 * Routes a trashed or deleted post to the cancellation when it is an order.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_post_removed( $post_id ) {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			self::on_order_cancelled( $post_id );
		}
	}

	/**
	 * Shows the order number with the prefix, so the shop and K inventory give the order the same name.
	 *
	 * @param string $number Order number.
	 * @return string
	 */
	public static function prefixed_number( $number ) {
		$prefix = (string) kinv_get_setting( 'order_prefix', 'WC-' );
		$number = (string) $number;
		if ( '' === $prefix || 0 === strpos( $number, $prefix ) || ! kinv_is_configured() ) {
			return $number;
		}
		return $prefix . $number;
	}

	/**
	 * Finds an order searched by its prefixed number, VC-23 for instance: WooCommerce only searches the number.
	 */
	public static function search_without_prefix() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a search only reads the order list.
		$search = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$type   = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$prefix = (string) kinv_get_setting( 'order_prefix', 'WC-' );
		$list   = 'wc-orders' === $page || 'shop_order' === $type;
		if ( '' === $prefix || ! $list || 0 !== stripos( $search, $prefix ) || ! kinv_is_configured() ) {
			return;
		}

		$number = substr( $search, strlen( $prefix ) );
		if ( ctype_digit( $number ) ) {
			$_GET['s']     = $number;
			$_REQUEST['s'] = $number;
		}
	}

	/**
	 * Returns the order when the sync is on and the call does not come from the plugin.
	 *
	 * @param int           $order_id WooCommerce order id.
	 * @param WC_Order|null $order    Order object, when the hook provides it.
	 * @return WC_Order|null
	 */
	private static function synced_order( $order_id, $order = null ) {
		if ( self::$syncing || ! kinv_is_configured() ) {
			return null;
		}

		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * Saves an order without triggering the sync again.
	 *
	 * @param WC_Order $order Order to save.
	 */
	private static function save( $order ) {
		self::$syncing = true;
		$order->save();
		self::$syncing = false;
	}

	/**
	 * Summarizes what the K inventory order is built from.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function fingerprint( $order ) {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$lines[] = array( $product ? KINV_Product_Sync::reference( $product ) : '', (int) $item->get_quantity() );
		}

		return md5(
			wp_json_encode(
				array(
					$lines,
					$order->get_order_number(),
					$order->get_billing_first_name(),
					$order->get_billing_last_name(),
					$order->get_billing_email(),
					$order->get_billing_phone(),
					$order->get_address( 'billing' ),
					$order->get_address( 'shipping' ),
					$order->get_customer_note(),
				)
			)
		);
	}

	/**
	 * Reads the K inventory counterpart of an order.
	 *
	 * @param KINV_Client $client REST client.
	 * @param string      $guid   K inventory order guid.
	 * @return array|WP_Error
	 */
	private static function remote_order( $client, $guid ) {
		$remotes = $client->get_orders( array( $guid ) );
		return is_wp_error( $remotes ) ? $remotes : $remotes[ $guid ];
	}

	/**
	 * Turns a WooCommerce order into the customerOrder:create payload.
	 *
	 * @param WC_Order    $order  Source order.
	 * @param KINV_Client $client Used to resolve stock locations.
	 * @return array|WP_Error
	 */
	private static function build_payload( $order, $client ) {
		$articles   = array();
		$missing    = array();
		$references = array();

		foreach ( $order->get_items() as $id => $item ) {
			$product           = $item->get_product();
			$references[ $id ] = $product ? KINV_Product_Sync::reference( $product ) : '';
		}

		// One search for all the lines of the order.
		$found = $client->find_references( array_values( array_unique( array_filter( $references, 'strlen' ) ) ) );
		if ( is_wp_error( $found ) ) {
			return $found;
		}

		foreach ( $order->get_items() as $id => $item ) {
			$reference = $references[ $id ];
			if ( '' === $reference ) {
				$missing[] = $item->get_name();
				continue;
			}

			$quantity = (int) $item->get_quantity();
			$items    = $found[ $reference ];

			if ( empty( $items ) ) {
				$missing[] = $reference;
				continue;
			}

			$articles[] = array(
				'name'           => substr( $reference, 0, 100 ),
				'tag'            => substr( (string) self::first_tag( $items ), 0, 100 ),
				'quantity'       => $quantity,
				'pickedQuantity' => 0,
				'type'           => self::article_type( $items ),
				'locations'      => self::build_locations( $items, $quantity ),
			);
		}

		if ( ! empty( $missing ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: comma separated list of product references. */
					__( 'Not found in K inventory, left out of the order: %s', 'k-inventory-for-woocommerce' ),
					implode( ', ', $missing )
				)
			);
		}

		if ( empty( $articles ) ) {
			return new WP_Error( 'kinv_no_article', __( 'No line of this order could be matched in K inventory.', 'k-inventory-for-woocommerce' ) );
		}

		$customer = self::resolve_customer( $order, $client );
		if ( is_wp_error( $customer ) ) {
			return $customer;
		}

		$description = sprintf(
			/* translators: 1: WooCommerce order number, 2: link to the order in the shop back office. */
			__( 'WooCommerce order #%1$s - %2$s', 'k-inventory-for-woocommerce' ),
			$order->get_order_number(),
			$order->get_edit_order_url()
		);
		$note = trim( (string) $order->get_customer_note() );
		if ( '' !== $note ) {
			$description = $note . "\n\n" . $description;
		}

		return array(
			// Already prefixed, see prefixed_number().
			'name'        => substr( $order->get_order_number(), 0, 200 ),
			'status'      => 'pending',
			'orderDate'   => $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d H:i:s' ) : gmdate( 'Y-m-d H:i:s' ),
			// K inventory keeps 4096 characters.
			'description' => function_exists( 'mb_substr' ) ? mb_substr( $description, 0, 4096 ) : substr( $description, 0, 4096 ),
			'customer'    => $customer,
			'articles'    => $articles,
		);
	}

	/**
	 * Returns the K inventory customer of the order, found by email or created.
	 *
	 * @param WC_Order    $order  Source order.
	 * @param KINV_Client $client REST client.
	 * @return string|WP_Error Customer identifier, empty when the order has no email.
	 */
	private static function resolve_customer( $order, $client ) {
		$email = $order->get_billing_email();
		if ( '' === $email ) {
			return '';
		}

		$guid = $client->find_customer_guid( $email );
		if ( '' !== $guid ) {
			return $guid;
		}

		return $client->create_customer( self::build_customer( $order ) );
	}

	/**
	 * Spreads the ordered quantity over the folders holding the reference, fullest first.
	 *
	 * @param array $items    Item rows returned by the search.
	 * @param int   $quantity Ordered quantity.
	 * @return array
	 */
	private static function build_locations( $items, $quantity ) {
		usort(
			$items,
			function ( $a, $b ) {
				return (int) self::value( $b, 'quantityAvailable' ) <=> (int) self::value( $a, 'quantityAvailable' );
			}
		);

		$locations = array();
		$remaining = $quantity;

		foreach ( $items as $item ) {
			$parent = isset( $item['parent'] ) && is_array( $item['parent'] ) ? $item['parent'] : array();
			if ( empty( $parent['guid'] ) ) {
				continue;
			}

			$available = (int) self::value( $item, 'quantityAvailable' );
			$take      = $remaining > 0 ? min( $remaining, max( $available, 0 ) ) : 0;
			if ( 0 === $take ) {
				continue;
			}

			$locations[] = array(
				'guid'              => $parent['guid'],
				'name'              => isset( $parent['name'] ) ? $parent['name'] : '',
				'quantity'          => $take,
				'quantityAvailable' => $available,
				'pickedQuantity'    => 0,
			);

			$remaining -= $take;
		}

		// Short stock: the remainder is still asked from the fullest folder, so the picker sees the gap.
		if ( $remaining > 0 ) {
			if ( empty( $locations ) ) {
				$fallback = self::empty_location( $items );
				if ( null === $fallback ) {
					return array();
				}
				$locations[] = $fallback;
			}
			$locations[0]['quantity'] += $remaining;
		}

		return $locations;
	}

	/**
	 * Builds a location for a reference out of stock everywhere.
	 *
	 * @param array $items Item rows, already sorted by availability.
	 * @return array|null
	 */
	private static function empty_location( $items ) {
		foreach ( $items as $item ) {
			$parent = isset( $item['parent'] ) && is_array( $item['parent'] ) ? $item['parent'] : array();
			if ( ! empty( $parent['guid'] ) ) {
				return array(
					'guid'              => $parent['guid'],
					'name'              => isset( $parent['name'] ) ? $parent['name'] : '',
					'quantity'          => 0,
					'quantityAvailable' => (int) self::value( $item, 'quantityAvailable' ),
					'pickedQuantity'    => 0,
				);
			}
		}

		return null;
	}

	/**
	 * Reads the barcode of the first matching item.
	 *
	 * @param array $items Item rows.
	 * @return string
	 */
	private static function first_tag( $items ) {
		foreach ( $items as $item ) {
			if ( '' !== (string) self::value( $item, 'tag' ) ) {
				return self::value( $item, 'tag' );
			}
		}

		return '';
	}

	/**
	 * K inventory accepts only product or equipment on an order line.
	 *
	 * @param array $items Item rows.
	 * @return string
	 */
	private static function article_type( $items ) {
		foreach ( $items as $item ) {
			if ( 'equipment' === self::value( $item, 'type' ) ) {
				return 'equipment';
			}
		}

		return 'product';
	}

	/**
	 * Maps the buyer to a K inventory customer, preferring the shipping address.
	 *
	 * @param WC_Order $order Source order.
	 * @return array
	 */
	private static function build_customer( $order ) {
		return array(
			'firstName'  => $order->get_billing_first_name(),
			'lastName'   => $order->get_billing_last_name(),
			'email'      => $order->get_billing_email(),
			'phone'      => $order->get_billing_phone(),
			'address'    => $order->get_shipping_address_1() ? $order->get_shipping_address_1() : $order->get_billing_address_1(),
			'address2'   => $order->get_shipping_address_2() ? $order->get_shipping_address_2() : $order->get_billing_address_2(),
			'postalCode' => $order->get_shipping_postcode() ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
			'town'       => $order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city(),
			'country'    => $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country(),
			'active'     => true,
		);
	}

	/**
	 * Reads a key from an item row.
	 *
	 * @param array  $item Item row.
	 * @param string $key  Key to read.
	 * @return mixed
	 */
	private static function value( $item, $key ) {
		return isset( $item[ $key ] ) ? $item[ $key ] : '';
	}

	/**
	 * Records a failure on the order.
	 *
	 * @param WC_Order $order Order that failed.
	 * @param WP_Error $error Failure.
	 */
	private static function record_failure( $order, $error ) {
		$order->update_meta_data( KINV_META_ERROR, $error->get_error_message() );
		$order->add_order_note(
			sprintf(
				/* translators: %s: error message. */
				__( 'K inventory sync failed for this order: %s', 'k-inventory-for-woocommerce' ),
				$error->get_error_message()
			)
		);
		self::save( $order );
	}
}
