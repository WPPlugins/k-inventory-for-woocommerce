<?php
/**
 * Keeps the K inventory references in line with the WooCommerce catalogue.
 *
 * @package K_Inventory_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates, updates and deletes references when products change. The quantity is only sent at creation.
 */
class KINV_Product_Sync {

	/**
	 * Reference the product was last synced under, needed to rename it.
	 */
	const META_REFERENCE = '_kinv_sku';

	/**
	 * Fingerprint of the catalogue data last sent.
	 */
	const META_FINGERPRINT = '_kinv_fingerprint';

	/**
	 * Set when K inventory refused the category of the product being saved.
	 *
	 * @var bool
	 */
	private static $category_rejected = false;

	/**
	 * Hooks product creation, update and removal.
	 */
	public static function init() {
		add_action( 'woocommerce_new_product', array( __CLASS__, 'on_product_saved' ), 20, 2 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product_saved' ), 20, 2 );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'on_product_saved' ), 20, 2 );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'on_product_saved' ), 20, 2 );
		add_action( 'untrashed_post', array( __CLASS__, 'on_post_restored' ) );

		add_action( 'wp_trash_post', array( __CLASS__, 'on_post_removed' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'on_post_removed' ) );
	}

	/**
	 * Creates the reference, or updates it when K inventory already has it.
	 *
	 * @param int        $product_id Product id.
	 * @param WC_Product $product    Product object.
	 */
	public static function on_product_saved( $product_id, $product = null ) {
		$product = $product instanceof WC_Product ? $product : wc_get_product( $product_id );
		$result  = self::sync( $product );
		if ( is_wp_error( $result ) ) {
			self::fail( $product, $result );
		}
	}

	/**
	 * Sends a product to K inventory, unless it is not a stock reference or did not change.
	 *
	 * @param WC_Product|false|null $product Product.
	 * @return bool|WP_Error Whether something was sent.
	 */
	public static function sync( $product ) {
		if ( ! kinv_is_configured() || ! self::is_stock_reference( $product ) ) {
			return false;
		}

		$reference   = self::reference( $product );
		$fingerprint = self::fingerprint( $product );
		if ( '' === $reference || get_post_meta( $product->get_id(), self::META_FINGERPRINT, true ) === $fingerprint ) {
			return false;
		}

		$client   = new KINV_Client();
		$previous = (string) get_post_meta( $product->get_id(), self::META_REFERENCE, true );
		$known    = '' !== $previous ? $previous : $reference;
		$items    = $client->find_references( array( $known ) );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$items = $items[ $known ];

		self::$category_rejected = false;
		$result                  = empty( $items ) ? self::create( $product, $client ) : self::update( $product, $items, $client );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		update_post_meta( $product->get_id(), self::META_REFERENCE, $reference );
		if ( self::$category_rejected ) {
			delete_post_meta( $product->get_id(), self::META_FINGERPRINT );
		} else {
			update_post_meta( $product->get_id(), self::META_FINGERPRINT, $fingerprint );
		}

		return true;
	}

	/**
	 * Builds the line of a product for a batch sent to K inventory.
	 *
	 * K inventory creates or updates it by name in the creation folder, and only uses the quantity at creation.
	 *
	 * @param WC_Product|false|null $product Product.
	 * @return array|null Null when the product is not a stock reference or has no reference.
	 */
	public static function bulk_row( $product ) {
		if ( ! self::is_stock_reference( $product ) || '' === self::reference( $product ) ) {
			return null;
		}

		$row = array_merge(
			array( 'ref' => (string) $product->get_id() ),
			self::catalogue_fields( $product ),
			array( 'quantity' => $product->managing_stock() ? max( 0, (int) $product->get_stock_quantity() ) : 0 )
		);

		// Lets K inventory rename the item instead of creating a second one.
		$previous = (string) get_post_meta( $product->get_id(), self::META_REFERENCE, true );
		if ( '' !== $previous && $previous !== $row['name'] ) {
			$row['previousName'] = $previous;
		}

		$price_field = kinv_get_setting( 'price_field' );
		$price       = self::price( $product );
		if ( '' !== $price_field && '' !== $price ) {
			$row['attributes'] = array( $price_field => $price );
		}

		return $row;
	}

	/**
	 * Records what K inventory holds of a product, once the batch that carried it went through.
	 *
	 * @param int    $product_id       Product id.
	 * @param string $reference        Reference sent.
	 * @param string $fingerprint      Fingerprint of the product when it was sent.
	 * @param bool   $category_refused Whether K inventory saved it without its category.
	 */
	public static function mark_synced( $product_id, $reference, $fingerprint, $category_refused ) {
		update_post_meta( $product_id, self::META_REFERENCE, $reference );
		if ( $category_refused ) {
			// The next save of the product sends it again, once the category exists.
			delete_post_meta( $product_id, self::META_FINGERPRINT );
		} else {
			update_post_meta( $product_id, self::META_FINGERPRINT, $fingerprint );
		}
	}

	/**
	 * Summarizes the catalogue data of a product, to skip a save that changes none of it.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function fingerprint( $product ) {
		return md5( wp_json_encode( array( self::catalogue_fields( $product ), kinv_get_setting( 'price_field' ), self::price( $product ) ) ) );
	}

	/**
	 * Resyncs a product taken out of the trash.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_post_restored( $post_id ) {
		if ( ! in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) ) {
			return;
		}

		$product = wc_get_product( $post_id );
		$ids     = $product && $product->is_type( 'variable' ) ? $product->get_children() : array( $post_id );
		foreach ( $ids as $id ) {
			delete_post_meta( $id, self::META_FINGERPRINT );
			self::on_product_saved( $id );
		}
	}

	/**
	 * Deletes the reference when the product is trashed or deleted.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_post_removed( $post_id ) {
		if ( ! kinv_is_configured() ) {
			return;
		}

		$type = get_post_type( $post_id );
		if ( ! in_array( $type, array( 'product', 'product_variation' ), true ) ) {
			return;
		}

		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}

		$products = $product->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', $product->get_children() ) ) : array( $product );
		foreach ( $products as $one ) {
			self::remove( $one );
		}
	}

	/**
	 * Deletes the stock lines of one product, only when no unit is left.
	 *
	 * @param WC_Product $product Product being removed.
	 */
	private static function remove( $product ) {
		$reference = (string) get_post_meta( $product->get_id(), self::META_REFERENCE, true );
		$reference = '' !== $reference ? $reference : self::reference( $product );
		if ( '' === $reference ) {
			return;
		}

		$client = new KINV_Client();
		$items  = $client->find_references( array( $reference ) );
		if ( is_wp_error( $items ) ) {
			self::fail( $product, $items );
			return;
		}
		$items = $items[ $reference ];

		$left = 0;
		foreach ( $items as $item ) {
			$left += max( 0, (int) ( isset( $item['quantity'] ) ? $item['quantity'] : 0 ) );
		}

		if ( $left > 0 ) {
			kinv_add_admin_notice(
				sprintf(
					/* translators: 1: product reference, 2: units left in stock. */
					__( 'Product %1$s was kept in K inventory: %2$d units are still in stock. Delete it there once the stock is cleared.', 'k-inventory-for-woocommerce' ),
					$reference,
					$left
				),
				'warning'
			);
			return;
		}

		foreach ( $items as $item ) {
			$deleted = $client->delete_item( $item['guid'] );
			if ( is_wp_error( $deleted ) ) {
				self::fail( $product, $deleted );
				return;
			}
		}

		delete_post_meta( $product->get_id(), self::META_REFERENCE );
		delete_post_meta( $product->get_id(), self::META_FINGERPRINT );
	}

	/**
	 * Creates the reference in the creation folder of the key.
	 *
	 * @param WC_Product  $product Product.
	 * @param KINV_Client $client  REST client.
	 * @return true|WP_Error
	 */
	private static function create( $product, $client ) {
		$folder = $client->creation_folder();
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}

		if ( null === $folder ) {
			return new WP_Error( 'kinv_no_folder', __( 'K inventory has no folder to store the product in.', 'k-inventory-for-woocommerce' ) );
		}

		$item = array_merge(
			self::catalogue_fields( $product ),
			array(
				'type'     => 'product',
				'parent'   => $folder['guid'],
				'quantity' => $product->managing_stock() ? max( 0, (int) $product->get_stock_quantity() ) : 0,
			)
		);

		$price_field = kinv_get_setting( 'price_field' );
		$price       = self::price( $product );
		if ( '' !== $price_field && '' !== $price ) {
			$item['attributes'] = array( $price_field => $price );
		}

		return self::send_with_category(
			$product,
			$item,
			function ( $payload ) use ( $client ) {
				return $client->create_item( $payload );
			}
		);
	}

	/**
	 * Updates every stock line of the reference.
	 *
	 * @param WC_Product  $product Product.
	 * @param array       $items   Stock lines found under the previous reference.
	 * @param KINV_Client $client  REST client.
	 * @return true|WP_Error
	 */
	private static function update( $product, $items, $client ) {
		$fields      = self::catalogue_fields( $product );
		$price_field = kinv_get_setting( 'price_field' );
		$price       = self::price( $product );

		foreach ( $items as $item ) {
			$payload = $fields;

			// K inventory replaces all the custom fields of an item with the ones sent.
			if ( '' !== $price_field && '' !== $price && isset( $item['attributes'] ) && is_array( $item['attributes'] ) ) {
				$payload['attributes'] = array_merge( $item['attributes'], array( $price_field => $price ) );
			}

			$updated = self::send_with_category(
				$product,
				$payload,
				function ( $fields_to_send ) use ( $client, $item ) {
					return $client->update_item( $item['guid'], $fields_to_send );
				}
			);
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}
		}

		return true;
	}

	/**
	 * Sends an item, and sends it again without category when K inventory refuses it.
	 *
	 * @param WC_Product $product Product, for the notice.
	 * @param array      $payload Item fields.
	 * @param callable   $send    Receives the fields, returns the result of the call.
	 * @return true|WP_Error
	 */
	private static function send_with_category( $product, $payload, $send ) {
		$result = $send( $payload );
		if ( ! isset( $payload['category'] ) || ! self::is_category_rejected( $result ) ) {
			return is_wp_error( $result ) ? $result : true;
		}

		self::$category_rejected = true;
		kinv_add_admin_notice(
			sprintf(
				/* translators: 1: category name, 2: product name. */
				__( 'K inventory refused category "%1$s", unknown or meant for another kind of item: "%2$s" was saved without a category. Create or fix the category in K inventory, then save the product again.', 'k-inventory-for-woocommerce' ),
				$payload['category'],
				$product->get_name()
			),
			'warning'
		);

		unset( $payload['category'] );
		$result = $send( $payload );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Tells whether K inventory rejected the item because of its category.
	 *
	 * @param mixed $result Result of a call.
	 * @return bool
	 */
	private static function is_category_rejected( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}

		$data     = $result->get_error_data();
		$response = is_array( $data ) && isset( $data['response'] ) ? $data['response'] : $data;
		$errors   = is_array( $response ) && isset( $response['errors'] ) ? (array) $response['errors'] : array();
		foreach ( $errors as $error ) {
			if ( is_array( $error ) && isset( $error['field'] ) && 'category' === $error['field'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Reads the item fields the shop owns. Empty values are left out so they never erase K inventory.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	private static function catalogue_fields( $product ) {
		$fields = array(
			'name'        => self::reference( $product ),
			'tag'         => self::barcode( $product ),
			'description' => self::description( $product ),
			'category'    => self::category( $product ),
		);
		$fields = array_filter(
			$fields,
			function ( $value ) {
				return '' !== $value;
			}
		);

		$threshold = self::threshold( $product );
		if ( null !== $threshold ) {
			$fields['threshold'] = $threshold;
		}

		return $fields;
	}

	/**
	 * Tells whether the product is a physical reference: a simple product or a variation.
	 *
	 * @param WC_Product|false $product Product.
	 * @return bool
	 */
	private static function is_stock_reference( $product ) {
		if ( ! $product || ! $product->is_type( array( 'simple', 'variation' ) ) ) {
			return false;
		}

		$status = $product->is_type( 'variation' ) ? get_post_status( $product->get_parent_id() ) : $product->get_status();
		return ! in_array( $status, array( 'auto-draft', 'trash' ), true );
	}

	/**
	 * Reads the value that becomes the K inventory reference, the item name.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function reference( $product ) {
		return self::mapped_value( $product, 'name', 'title' );
	}

	/**
	 * Reads the value that becomes the K inventory barcode, the item tag.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function barcode( $product ) {
		return self::mapped_value( $product, 'tag', 'gtin' );
	}

	/**
	 * Reads the value that becomes the K inventory description, as plain text of 255 characters at most.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	private static function description( $product ) {
		$text = wp_strip_all_tags( html_entity_decode( self::mapped_value( $product, 'description', 'title' ), ENT_QUOTES, 'UTF-8' ) );
		return trim( mb_substr( (string) preg_replace( '/\s+/u', ' ', $text ), 0, 255 ) );
	}

	/**
	 * Reads the regular price.
	 *
	 * @param WC_Product $product Product.
	 * @return string Empty when the product has no price.
	 */
	private static function price( $product ) {
		$price = (string) $product->get_regular_price( 'edit' );
		return is_numeric( $price ) ? $price : '';
	}

	/**
	 * Reads the low stock threshold of the product, or of its parent for a variation, never the store-wide one.
	 *
	 * @param WC_Product $product Product.
	 * @return int|null Null when the product has none of its own.
	 */
	private static function threshold( $product ) {
		$threshold = $product->get_low_stock_amount( 'edit' );
		if ( '' === $threshold && $product->is_type( 'variation' ) ) {
			$parent    = wc_get_product( $product->get_parent_id() );
			$threshold = $parent ? $parent->get_low_stock_amount( 'edit' ) : '';
		}

		return is_numeric( $threshold ) ? max( 0, (int) $threshold ) : null;
	}

	/**
	 * Reads the first category of the product, or of its parent for a variation, skipping the default one.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	private static function category( $product ) {
		$source = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
		if ( ! $source ) {
			return '';
		}

		$default = (int) get_option( 'default_product_cat', 0 );
		foreach ( $source->get_category_ids( 'edit' ) as $category_id ) {
			if ( (int) $category_id === $default ) {
				continue;
			}
			$term = get_term( $category_id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				return $term->name;
			}
		}

		return '';
	}

	/**
	 * Reads the product field the settings map onto a K inventory field.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $field   K inventory field: name, tag or description.
	 * @param string     $default Source used until the settings are saved.
	 * @return string
	 */
	private static function mapped_value( $product, $field, $default ) {
		$source = kinv_get_setting( $field . '_source', $default );
		switch ( $source ) {
			case 'sku':
				$value = $product->get_sku( 'edit' );
				break;
			case 'gtin':
				// The GTIN field only exists since WooCommerce 9.2.
				$value = method_exists( $product, 'get_global_unique_id' ) ? $product->get_global_unique_id( 'edit' ) : '';
				break;
			case 'title':
				$value = $product->get_name( 'edit' );
				break;
			case 'short_description':
			case 'description':
				$getter = 'get_' . $source;
				$value  = $product->$getter( 'edit' );
				if ( '' === (string) $value && $product->is_type( 'variation' ) ) {
					$parent = wc_get_product( $product->get_parent_id() );
					$value  = $parent ? $parent->$getter( 'edit' ) : '';
				}
				break;
			default:
				$value = '';
		}

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Reports a failure to the administrator.
	 *
	 * @param WC_Product $product Product.
	 * @param WP_Error   $error   Failure.
	 */
	private static function fail( $product, $error ) {
		kinv_add_admin_notice(
			sprintf(
				/* translators: 1: product name, 2: error message. */
				__( 'K inventory could not sync "%1$s": %2$s', 'k-inventory-for-woocommerce' ),
				$product->get_name(),
				$error->get_error_message()
			),
			'error'
		);
	}
}
