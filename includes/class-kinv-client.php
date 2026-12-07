<?php
/**
 * REST client for the K inventory API, authenticated with a connector API key.
 *
 * @package K_Inventory_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends the HTTP calls and unwraps the K inventory response envelope.
 */
class KINV_Client {

	/**
	 * API root, always ending with a slash, e.g. https://inventory.example.com/api/v1/.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * Connector API key sent as X-API-KEY.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Seconds a call may take.
	 *
	 * @var int
	 */
	private $timeout;

	/**
	 * Rows asked per page of a search.
	 */
	const PAGE_SIZE = 100;

	/**
	 * Pages read at most by one search.
	 */
	const MAX_PAGES = 50;

	/**
	 * Creation folders read during this request, per instance and key.
	 *
	 * @var array
	 */
	private static $folders = array();

	/**
	 * Builds a client, from the K inventory address and the saved key unless they are given.
	 *
	 * @param string $base_url K inventory URL, with or without the /api/v1 suffix.
	 * @param string $api_key  Connector API key.
	 * @param int    $timeout  Seconds a call may take.
	 */
	public function __construct( $base_url = null, $api_key = null, $timeout = 20 ) {
		$base_url       = null === $base_url ? KINV_API_URL : $base_url;
		$this->api_key  = null === $api_key ? kinv_get_setting( 'api_key' ) : $api_key;
		$this->base_url = self::normalize_url( $base_url );
		$this->timeout  = $timeout;
	}

	/**
	 * Returns the API root of a K inventory URL.
	 *
	 * @param string $url Raw setting value.
	 * @return string
	 */
	public static function normalize_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}

		$url = untrailingslashit( $url );
		if ( ! preg_match( '#/api/v1$#', $url ) ) {
			$url .= '/api/v1';
		}

		return $url . '/';
	}

	/**
	 * Reads the folder new references go to, set on the key. Also tests the connection.
	 *
	 * @return array|null|WP_Error Folder with its guid and name, null when the
	 *                             company has no folder.
	 */
	public function creation_folder() {
		// Asked once per request: the new products of a batch share the answer.
		$cache = md5( $this->base_url . $this->api_key );
		if ( isset( self::$folders[ $cache ] ) ) {
			return self::$folders[ $cache ];
		}

		$response = $this->request( 'GET', 'apiKeys/me' );
		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && 404 === $data['status'] ) {
				return new WP_Error( 'kinv_not_connector_key', __( 'This key is not a connector key. Create one in K inventory, under Settings > Connected tools.', 'k-inventory-for-woocommerce' ) );
			}
			return $response;
		}

		if ( ! isset( $response['creationFolder']['guid'] ) ) {
			return null;
		}

		self::$folders[ $cache ] = $response['creationFolder'];
		return self::$folders[ $cache ];
	}

	/**
	 * Revokes the key the client uses, when the shop disconnects.
	 *
	 * @return true|WP_Error
	 */
	public function revoke_key() {
		$response = $this->request( 'DELETE', 'apiKeys/me' );
		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Exchanges the one-time code of the connection for a key. Sent without any key.
	 *
	 * @param string $code          Code received on the return address.
	 * @param string $code_verifier Secret the code challenge was derived from.
	 * @param string $redirect_uri  Return address, exactly as sent with the request.
	 * @return array|WP_Error Key, creation folder and company.
	 */
	public function exchange_code( $code, $code_verifier, $redirect_uri ) {
		return $this->request(
			'POST',
			'apiKeys/token',
			array(
				'code'         => $code,
				'codeVerifier' => $code_verifier,
				'redirectUri'  => $redirect_uri,
			),
			false
		);
	}

	/**
	 * Lists the custom fields that can hold a price, for the settings screen.
	 *
	 * @return array|WP_Error Fields with their technical name, label and type.
	 */
	public function price_fields() {
		return $this->search(
			'fields',
			array(
				array(
					'field'    => 'type',
					'operator' => 'in',
					'value'    => 'price;number',
				),
			)
		);
	}

	/**
	 * Finds every stock line of some references, one line per folder holding each of them.
	 *
	 * @param string[] $references Item names.
	 * @return array|WP_Error Stock lines of each reference, keyed by the reference as asked;
	 *                        none for a reference K inventory does not have.
	 */
	public function find_references( $references ) {
		$lines = array_fill_keys( $references, array() );

		// A name holding the separator of the "in" operator is searched alone.
		$alone  = array_filter(
			$references,
			function ( $reference ) {
				return false !== strpos( $reference, ';' );
			}
		);
		$groups = array_merge( array_chunk( array_values( array_diff( $references, $alone ) ), 50 ), array_chunk( array_values( $alone ), 1 ) );

		foreach ( $groups as $group ) {
			$rows = $this->search(
				'items',
				array(
					array(
						'field'    => 'type',
						'operator' => 'in',
						'value'    => 'product;variant_and_lot;equipment',
					),
					array(
						'field'    => 'subType',
						'operator' => 'empty',
						'value'    => '',
					),
					array(
						'field'    => 'name',
						'operator' => 1 === count( $group ) ? 'equals' : 'in',
						'value'    => implode( ';', $group ),
					),
				)
			);
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}

			foreach ( $rows as $row ) {
				foreach ( $group as $reference ) {
					// Asked alone, every line is the one of the reference. Otherwise K inventory matched the names
					// without case, accents or trailing spaces: the same comparison tells which reference a line is.
					if ( 1 === count( $group ) || self::comparable( $reference ) === self::comparable( isset( $row['name'] ) ? $row['name'] : '' ) ) {
						$lines[ $reference ][] = $row;
					}
				}
			}
		}

		return $lines;
	}

	/**
	 * Reduces a name to what K inventory compares.
	 *
	 * @param string $name Item name.
	 * @return string
	 */
	private static function comparable( $name ) {
		$name = rtrim( remove_accents( (string) $name ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name );
	}

	/**
	 * Runs a search and returns all its rows, page after page.
	 *
	 * @param string $target Search target.
	 * @param array  $rules  Filter rules, combined with AND.
	 * @return array|WP_Error
	 */
	private function search( $target, $rules ) {
		// The search endpoint expects an explicit sort order.
		$body = array(
			'target'  => $target,
			'filters' => array(
				'filters' => array(
					'condition' => 'AND',
					'rules'     => $rules,
				),
				'orders'  => array(
					array(
						'field' => 'createdAt',
						'dir'   => 'ASC',
					),
				),
			),
		);

		$rows = array();
		for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
			$response = $this->request( 'POST', 'search?page=' . $page . '&size=' . self::PAGE_SIZE, $body );
			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$data = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
			$rows = array_merge( $rows, $data );
			if ( count( $data ) < self::PAGE_SIZE ) {
				break;
			}
		}

		return $rows;
	}

	/**
	 * Creates a customer order.
	 *
	 * @param array $order Payload following the customerOrder:create contract.
	 * @return array|WP_Error Created order, including its guid.
	 */
	public function create_order( $order ) {
		$response = $this->order_request( 'POST', 'customerOrders', $order );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return isset( $response['customerOrder'] ) ? $response['customerOrder'] : array();
	}

	/**
	 * Updates a customer order. A list of articles, when sent, replaces the previous one.
	 *
	 * @param string $guid  K inventory order guid.
	 * @param array  $order Fields to change.
	 * @return array|WP_Error Updated order.
	 */
	public function update_order( $guid, $order ) {
		$response = $this->order_request( 'PUT', 'customerOrders/' . rawurlencode( $guid ), $order );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return isset( $response['customerOrder'] ) ? $response['customerOrder'] : array();
	}

	/**
	 * Reads customer orders by their guid, in one search whatever their number.
	 *
	 * @param string[] $guids K inventory order guids.
	 * @return array|WP_Error For each guid, the order, or a WP_Error when K inventory no longer has it.
	 */
	public function get_orders( $guids ) {
		$orders = array_fill_keys( $guids, new WP_Error( 'kinv_order_missing', __( 'K inventory no longer has this order.', 'k-inventory-for-woocommerce' ) ) );

		foreach ( array_chunk( $guids, 50 ) as $chunk ) {
			$rows = $this->search(
				'customer_orders',
				array(
					array(
						'field'    => 'guid',
						'operator' => 'in',
						'value'    => implode( ';', $chunk ),
					),
				)
			);
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}

			foreach ( $rows as $row ) {
				if ( isset( $row['guid'], $orders[ $row['guid'] ] ) ) {
					$orders[ $row['guid'] ] = $row;
				}
			}
		}

		return $orders;
	}

	/**
	 * Creates a stock line.
	 *
	 * @param array $item Payload following the item:create contract.
	 * @return array|WP_Error Created item.
	 */
	public function create_item( $item ) {
		$response = $this->request( 'POST', 'items', $item );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return isset( $response['item'] ) ? $response['item'] : array();
	}

	/**
	 * Hands a batch of products to K inventory, which creates or updates them in the background.
	 *
	 * @param array $items Lines of the batch: item fields, plus "ref", "previousName" and "attributes".
	 * @return array|WP_Error The batch, with its guid. A WP_Error kinv_batch_in_progress carries, as its data,
	 *                        the guid of a batch of this key that K inventory is still processing.
	 */
	public function send_items_batch( $items ) {
		$response = $this->request( 'POST', 'items/batches', array( 'items' => array_values( $items ) ) );
		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			$body = is_array( $data ) && isset( $data['response'] ) && is_array( $data['response'] ) ? $data['response'] : array();
			if ( isset( $body['code'], $body['batch']['guid'] ) && 'batch_in_progress' === $body['code'] ) {
				return new WP_Error( 'kinv_batch_in_progress', $response->get_error_message(), $body['batch']['guid'] );
			}
			return $response;
		}

		return isset( $response['batch']['guid'] ) ? $response['batch'] : self::unreadable();
	}

	/**
	 * Reads the state of a batch: status, counters, and the lines in error or with a warning.
	 *
	 * @param string $guid Batch guid.
	 * @return array|WP_Error
	 */
	public function get_items_batch( $guid ) {
		$response = $this->request( 'GET', 'items/batches/' . rawurlencode( $guid ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return isset( $response['batch']['status'] ) ? $response['batch'] : self::unreadable();
	}

	/**
	 * Updates a stock line. Fields left out keep their value.
	 *
	 * @param string $guid   Item guid.
	 * @param array  $fields Fields to change.
	 * @return array|WP_Error Updated item.
	 */
	public function update_item( $guid, $fields ) {
		$response = $this->request( 'PUT', 'items/' . rawurlencode( $guid ), $fields );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return isset( $response['item'] ) ? $response['item'] : array();
	}

	/**
	 * Deletes a stock line.
	 *
	 * @param string $guid Item guid.
	 * @return true|WP_Error
	 */
	public function delete_item( $guid ) {
		$response = $this->request( 'DELETE', 'items/' . rawurlencode( $guid ) );
		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Finds a customer by email.
	 *
	 * @param string $email Billing email.
	 * @return string Customer guid, empty when unknown.
	 */
	public function find_customer_guid( $email ) {
		if ( '' === $email ) {
			return '';
		}

		$customers = $this->search(
			'customers',
			array(
				array(
					'field'    => 'email',
					'operator' => 'equals',
					'value'    => $email,
				),
			)
		);

		return is_wp_error( $customers ) || empty( $customers[0]['guid'] ) ? '' : $customers[0]['guid'];
	}

	/**
	 * Creates a customer.
	 *
	 * @param array $customer Payload following the customer:create contract.
	 * @return string|WP_Error Customer guid.
	 */
	public function create_customer( $customer ) {
		$response = $this->order_request( 'POST', 'customers', $customer );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return isset( $response['customer']['guid'] ) ? $response['customer']['guid'] : '';
	}

	/**
	 * Calls a route of the customer orders and remembers whether K inventory refuses them,
	 * as it does while the Customer orders module is off for the account.
	 *
	 * @param string     $method HTTP verb.
	 * @param string     $path   Path relative to the API root.
	 * @param array|null $body   Payload, encoded as JSON.
	 * @return array|WP_Error
	 */
	private function order_request( $method, $path, $body = null ) {
		$response = $this->request( $method, $path, $body );
		$code     = is_wp_error( $response ) ? $response->get_error_code() : '';

		if ( 'kinv_forbidden' === $code ) {
			kinv_set_orders_refusal( $response->get_error_message() );
		} elseif ( in_array( $code, array( '', 'kinv_http_error', 'kinv_rejected' ), true ) ) {
			// K inventory handled the call, whatever it answered: the orders are open.
			kinv_set_orders_refusal( '' );
		}

		return $response;
	}

	/**
	 * Performs the call and turns any failure, including result=false, into a WP_Error.
	 *
	 * @param string     $method        HTTP verb.
	 * @param string     $path          Path relative to the API root.
	 * @param array|null $body          Payload, encoded as JSON.
	 * @param bool       $authenticated Whether the call sends the key.
	 * @return array|WP_Error
	 */
	private function request( $method, $path, $body = null, $authenticated = true ) {
		if ( '' === $this->base_url || ( $authenticated && '' === $this->api_key ) ) {
			return new WP_Error( 'kinv_not_configured', __( 'The K inventory API key is missing.', 'k-inventory-for-woocommerce' ) );
		}

		$headers = array(
			'Content-Type'    => 'application/json',
			'Accept'          => 'application/json',
			// K inventory answers in this language: its messages are shown to the shop manager.
			'Accept-Language' => strtok( get_locale(), '_' ),
		);
		if ( $authenticated ) {
			$headers['X-API-KEY'] = $this->api_key;
		}

		$args = array(
			'method'  => $method,
			'timeout' => $this->timeout,
			'headers' => $headers,
		);

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->base_url . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code    = wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 402 === $code ) {
			kinv_set_trial_expired( true );
			return new WP_Error( 'kinv_trial_expired', __( 'The K inventory trial period has ended: subscribe in K inventory to resume the sync.', 'k-inventory-for-woocommerce' ) );
		}

		if ( 401 === $code ) {
			return new WP_Error( 'kinv_unauthorized', __( 'K inventory refused the API key.', 'k-inventory-for-woocommerce' ) );
		}

		// The key is valid: K inventory refuses this operation and says why, a module that is off for instance.
		// Without the API module, it refuses the key itself, whatever the operation.
		if ( 403 === $code ) {
			$blocked = isset( $decoded['error']['code'] ) && 'api_module_disabled' === $decoded['error']['code'];
			return new WP_Error(
				$blocked ? 'kinv_key_blocked' : 'kinv_forbidden',
				isset( $decoded['error']['message'] ) ? (string) $decoded['error']['message'] : __( 'K inventory refused this operation.', 'k-inventory-for-woocommerce' )
			);
		}

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'kinv_http_error',
				is_array( $decoded ) && ! empty( $decoded['errors'] ) ? self::format_errors( $decoded ) : sprintf(
					/* translators: %d: HTTP status code. */
					__( 'K inventory answered with HTTP %d.', 'k-inventory-for-woocommerce' ),
					$code
				),
				array(
					'status'   => $code,
					'response' => $decoded,
				)
			);
		}

		if ( $authenticated ) {
			kinv_set_trial_expired( false );
		}

		if ( ! is_array( $decoded ) ) {
			return self::unreadable();
		}

		if ( isset( $decoded['result'] ) && false === $decoded['result'] ) {
			return new WP_Error( 'kinv_rejected', self::format_errors( $decoded ), $decoded );
		}

		return $decoded;
	}

	/**
	 * Flattens the errors K inventory returns into one message.
	 *
	 * @param array $decoded Decoded response.
	 * @return string
	 */
	private static function format_errors( $decoded ) {
		if ( empty( $decoded['errors'] ) ) {
			return __( 'K inventory rejected the request.', 'k-inventory-for-woocommerce' );
		}

		$messages = array();
		foreach ( (array) $decoded['errors'] as $error ) {
			if ( is_string( $error ) ) {
				$messages[] = $error;
			} elseif ( is_array( $error ) && isset( $error['message'] ) ) {
				$messages[] = $error['message'];
			}
		}

		return implode( ' | ', $messages );
	}

	/**
	 * Error of a response the plugin cannot read.
	 *
	 * @return WP_Error
	 */
	private static function unreadable() {
		return new WP_Error( 'kinv_bad_response', __( 'K inventory returned an unreadable response.', 'k-inventory-for-woocommerce' ) );
	}
}
