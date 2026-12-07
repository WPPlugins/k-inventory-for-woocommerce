<?php
/**
 * Settings screen, shown under WooCommerce > Settings > Integration.
 *
 * @package K_Inventory_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Declares the settings and checks the connection when they are saved.
 */
class KINV_Integration extends WC_Integration {

	/**
	 * What the settings screen read from K inventory for this page.
	 *
	 * @var array|null
	 */
	private static $remote_state = null;

	/**
	 * Registers the integration and its fields.
	 */
	public function __construct() {
		$this->id                 = 'kinv';
		$this->method_title       = __( 'K inventory', 'k-inventory-for-woocommerce' );
		$this->method_description = __( 'Sends orders to K inventory for picking and brings the picking status back.', 'k-inventory-for-woocommerce' );

		$this->init_form_fields();
		$this->init_settings();

		add_action( 'woocommerce_update_options_integration_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Declares the settings fields.
	 */
	public function init_form_fields() {
		$statuses = array();
		foreach ( wc_get_order_statuses() as $slug => $label ) {
			$statuses[ str_replace( 'wc-', '', $slug ) ] = $label;
		}

		$this->form_fields = array(
			'manual'             => array(
				'title'       => __( 'Manual setup', 'k-inventory-for-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'For a key created in K inventory under Settings > Connected tools. The sync runs as soon as the key is saved.', 'k-inventory-for-woocommerce' ),
			),
			'api_key'            => array(
				'title'       => __( 'API key', 'k-inventory-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'WooCommerce key created in K inventory, under Settings > Connected tools. It carries the rights the plugin needs, and the folder your products are stored in.', 'k-inventory-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'trigger_status'     => array(
				'title'       => __( 'Send when the order becomes', 'k-inventory-for-woocommerce' ),
				'type'        => 'select',
				'options'     => $statuses,
				'default'     => 'processing',
				'description' => __( 'The order is pushed to K inventory the first time it reaches this status.', 'k-inventory-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'order_prefix'       => array(
				'title'       => __( 'Order name prefix', 'k-inventory-for-woocommerce' ),
				'type'        => 'text',
				'default'     => 'WC-',
				'description' => __( 'Prepended to the order number, in the shop and in K inventory, so the order has the same name on both sides. The name must be unique in K inventory: give each shop its own prefix.', 'k-inventory-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'mapping'            => array(
				'title'       => __( 'Product mapping', 'k-inventory-for-woocommerce' ),
				'type'        => 'title',
				'description' => __( 'Product fields that feed the K inventory items. The identifier also matches order lines with the stock, so it must be unique in the shop. A change applies to each item the next time its product is saved, or to all of them with Send my products to K inventory. The stock quantity is only sent when an item is created: K inventory owns the stock afterwards.', 'k-inventory-for-woocommerce' ),
			),
			'name_source'        => array(
				'title'   => __( 'K inventory identifier', 'k-inventory-for-woocommerce' ),
				'type'    => 'select',
				'default' => 'title',
				'options' => array(
					'title' => __( 'Product name', 'k-inventory-for-woocommerce' ),
					'sku'   => __( 'SKU', 'k-inventory-for-woocommerce' ),
					'gtin'  => __( 'GTIN, UPC, EAN or ISBN', 'k-inventory-for-woocommerce' ),
				),
			),
			'tag_source'         => array(
				'title'   => __( 'K inventory barcode', 'k-inventory-for-woocommerce' ),
				'type'    => 'select',
				'default' => 'gtin',
				'options' => array(
					'gtin' => __( 'GTIN, UPC, EAN or ISBN', 'k-inventory-for-woocommerce' ),
					'sku'  => __( 'SKU', 'k-inventory-for-woocommerce' ),
					'none' => __( 'None', 'k-inventory-for-woocommerce' ),
				),
			),
			'description_source' => array(
				'title'   => __( 'K inventory description', 'k-inventory-for-woocommerce' ),
				'type'    => 'select',
				'default' => 'title',
				'options' => array(
					'title'             => __( 'Product name', 'k-inventory-for-woocommerce' ),
					'short_description' => __( 'Product short description', 'k-inventory-for-woocommerce' ),
					'description'       => __( 'Product description', 'k-inventory-for-woocommerce' ),
					'sku'               => __( 'SKU', 'k-inventory-for-woocommerce' ),
					'none'              => __( 'None', 'k-inventory-for-woocommerce' ),
				),
			),
			'price_field'        => array(
				'title'       => __( 'K inventory field of the price', 'k-inventory-for-woocommerce' ),
				'type'        => 'select',
				'default'     => '',
				'options'     => $this->price_field_options(),
				'description' => __( 'K inventory custom field that receives the regular price of the product. K inventory has no price of its own.', 'k-inventory-for-woocommerce' ),
				'desc_tip'    => true,
			),
		);

		// Left out of the form, the key keeps its saved value.
		if ( ! self::is_manual() ) {
			unset( $this->form_fields['manual'], $this->form_fields['api_key'] );
		}
	}

	/**
	 * Lists the K inventory custom fields that can hold a price, read on this settings screen only.
	 *
	 * @return array
	 */
	private function price_field_options() {
		$options = array(
			'' => __( 'Not sent', 'k-inventory-for-woocommerce' ),
		);

		$saved = kinv_get_setting( 'price_field' );
		if ( '' !== $saved ) {
			$options[ $saved ] = $saved;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, picks the screen.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// is_admin() is also true for a visitor calling admin-ajax.php: only a shop manager triggers the call.
		if ( ! is_admin() || 'kinv' !== $section || ! current_user_can( 'manage_woocommerce' ) ) {
			return $options;
		}

		foreach ( self::remote_state()['fields'] as $field ) {
			if ( ! empty( $field['name'] ) ) {
				$options[ $field['name'] ] = '' !== (string) ( $field['label'] ?? '' ) ? $field['label'] : $field['name'];
			}
		}

		return $options;
	}

	/**
	 * Reads what the settings screen shows from K inventory, in one call per page and with a short wait:
	 * the answer to the price fields also tells whether K inventory refuses the key.
	 * While K inventory does not answer, the screen stops asking for a minute: it has to open anyway.
	 *
	 * @return array Price fields of the items, whether K inventory refuses the key or why it blocks it,
	 *               and whether it answers.
	 */
	private static function remote_state() {
		if ( null !== self::$remote_state ) {
			return self::$remote_state;
		}

		$unreachable = (bool) get_transient( 'kinv_unreachable' );
		$fields      = array();
		if ( ! $unreachable && kinv_is_configured() ) {
			$fields = ( new KINV_Client( null, null, 5 ) )->price_fields();
			// An error that is not one of the plugin comes from the connection itself.
			$unreachable = is_wp_error( $fields ) && 0 !== strpos( $fields->get_error_code(), 'kinv_' );
			if ( $unreachable ) {
				set_transient( 'kinv_unreachable', 1, MINUTE_IN_SECONDS );
			}
		}
		$refusal = is_wp_error( $fields ) ? $fields->get_error_code() : '';

		self::$remote_state = array(
			'fields'      => is_wp_error( $fields ) ? array() : $fields,
			'key_refused' => 'kinv_unauthorized' === $refusal,
			'key_blocked' => 'kinv_key_blocked' === $refusal ? $fields->get_error_message() : '',
			'unreachable' => $unreachable,
		);

		return self::$remote_state;
	}

	/**
	 * Tells whether the key is entered by hand: asked for, or not obtained with the button.
	 * Never for a key obtained with the button, which a form would make readable: the shop disconnects first.
	 *
	 * @return bool
	 */
	private static function is_manual() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, picks the form.
		return null === KINV_Connect::connection() && ( isset( $_GET['kinv_manual'] ) || kinv_is_configured() );
	}

	/**
	 * Prints the connection state above the settings.
	 */
	public function admin_options() {
		echo '<h2>' . esc_html( $this->get_method_title() ) . '</h2>';
		echo wp_kses_post( wpautop( $this->get_method_description() ) );
		$this->render_connection();
		echo '<table class="form-table">' . $this->generate_settings_html( $this->get_form_fields(), false ) . '</table>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by WooCommerce.
	}

	/**
	 * Connection panel: connect, or the state of the connection with its actions.
	 */
	private function render_connection() {
		echo '<div class="card" style="max-width:none">';

		if ( get_option( 'kinv_trial_expired' ) ) {
			printf(
				'<p><strong>%1$s</strong> <a href="%2$s" target="_blank" rel="noopener">%3$s</a></p>',
				esc_html__( 'Your K inventory trial period has ended: orders and products are no longer sent.', 'k-inventory-for-woocommerce' ),
				esc_url( KINV_APP_URL ),
				esc_html__( 'Subscribe in K inventory', 'k-inventory-for-woocommerce' )
			);
		}

		if ( ! kinv_is_configured() ) {
			printf(
				'<p>%1$s</p><p><a class="button button-primary button-hero" href="%2$s">%3$s</a></p><p>%4$s <a href="%5$s">%6$s</a></p><p class="description"><a href="%7$s">%8$s</a></p>',
				esc_html__( 'Connect your shop to K inventory: you sign in, authorize the shop, and the plugin sets itself up.', 'k-inventory-for-woocommerce' ),
				esc_url( KINV_Connect::start_url() ),
				esc_html__( 'Connect to K inventory', 'k-inventory-for-woocommerce' ),
				esc_html__( 'No account yet?', 'k-inventory-for-woocommerce' ),
				esc_url( KINV_Connect::start_url( true ) ),
				esc_html__( 'Start a free 14-day trial', 'k-inventory-for-woocommerce' ),
				esc_url( kinv_settings_url( array( 'kinv_manual' => '1' ) ) ),
				esc_html__( 'Existing key? Set up by hand', 'k-inventory-for-woocommerce' )
			);
			echo '</div>';
			return;
		}

		$connection = KINV_Connect::connection();
		if ( null === $connection ) {
			echo '<p>' . esc_html__( 'Connected to K inventory with a key entered by hand.', 'k-inventory-for-woocommerce' ) . '</p>';
		} else {
			printf(
				'<p>%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: name of the K inventory company, 2: name of the creation folder. */
						__( 'Connected to the K inventory company "%1$s". Your products are stored in its "%2$s" folder.', 'k-inventory-for-woocommerce' ),
						$connection['company'],
						$connection['folder']
					)
				)
			);
		}

		if ( self::remote_state()['unreachable'] ) {
			echo '<p><strong>' . esc_html__( 'K inventory does not answer at the moment. Reload this page in a minute.', 'k-inventory-for-woocommerce' ) . '</strong></p>';
		}
		if ( self::remote_state()['key_refused'] ) {
			echo '<p><strong>' . esc_html__( 'K inventory refuses the API key of this shop: orders and products are no longer sent. Turn the key back on in K inventory, or reconnect the shop.', 'k-inventory-for-woocommerce' ) . '</strong></p>';
		}
		if ( '' !== self::remote_state()['key_blocked'] ) {
			printf(
				'<p><strong>%s</strong></p>',
				esc_html(
					sprintf(
						/* translators: %s: reason given by K inventory, a full sentence. */
						__( 'K inventory refuses the API key of this shop: orders and products are no longer sent. Reason given by K inventory: %s', 'k-inventory-for-woocommerce' ),
						self::remote_state()['key_blocked']
					)
				)
			);
		}
		$orders_refusal = kinv_orders_refusal_message();
		if ( '' !== $orders_refusal ) {
			echo '<p><strong>' . esc_html( $orders_refusal ) . '</strong></p>';
		}

		$this->render_catalog_progress();

		printf(
			'<p><a class="button button-primary" href="%1$s">%2$s</a> <a class="button" href="%3$s">%4$s</a> <a class="button" href="%5$s" data-kinv-confirm="%6$s">%7$s</a></p>',
			esc_url( KINV_Bulk_Sync::catalog_url() ),
			esc_html__( 'Send my products to K inventory', 'k-inventory-for-woocommerce' ),
			esc_url( KINV_Connect::start_url() ),
			esc_html__( 'Reconnect', 'k-inventory-for-woocommerce' ),
			esc_url( KINV_Connect::disconnect_url() ),
			esc_attr__( 'Disconnect the shop? Orders and products will no longer be sent to K inventory.', 'k-inventory-for-woocommerce' ),
			esc_html__( 'Disconnect', 'k-inventory-for-woocommerce' )
		);

		$failed = count( KINV_Bulk_Sync::failed_orders( 100 ) );
		if ( $failed > 0 ) {
			printf(
				'<p>%1$s <a class="button" href="%2$s">%3$s</a></p>',
				esc_html(
					sprintf(
						/* translators: %d: number of orders. */
						_n( '%d order waiting for picking could not be sent.', '%d orders waiting for picking could not be sent.', $failed, 'k-inventory-for-woocommerce' ),
						$failed
					)
				),
				esc_url( KINV_Bulk_Sync::resend_url() ),
				esc_html__( 'Send them again', 'k-inventory-for-woocommerce' )
			);
		}

		echo '</div>';
	}

	/**
	 * Progress of the catalogue send, or the outcome of the last one.
	 */
	private function render_catalog_progress() {
		$progress = KINV_Bulk_Sync::catalog_progress();
		if ( null === $progress ) {
			echo '<p>' . esc_html__( 'Send your products once, so that the orders find their stock in K inventory. Afterwards, each change follows by itself.', 'k-inventory-for-woocommerce' ) . '</p>';
			return;
		}

		$message = empty( $progress['running'] )
			/* translators: 1: products checked, 2: products that failed. */
			? __( 'Last send of the products: %1$d checked, %2$d failed.', 'k-inventory-for-woocommerce' )
			/* translators: 1: products handled so far, 2: total number of products. */
			: __( 'Sending the products: %1$d of %2$d. Reload the page to follow the progress.', 'k-inventory-for-woocommerce' );
		$values  = empty( $progress['running'] ) ? array( $progress['done'], $progress['failed'] ) : array( $progress['done'], $progress['total'] );

		echo '<p>' . esc_html( vsprintf( $message, $values ) ) . '</p>';
		if ( ! empty( $progress['last_error'] ) ) {
			echo '<p class="description">' . esc_html( $progress['last_error'] ) . '</p>';
		}
		if ( ! empty( $progress['refused'] ) ) {
			$refused = (int) $progress['refused'];
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %d: number of products. */
					_n(
						'K inventory refused the category of %d product, unknown or meant for another kind of item: it was saved without a category. Create or fix the category in K inventory, then save the product again.',
						'K inventory refused the category of %d products, unknown or meant for another kind of item: they were saved without a category. Create or fix the categories in K inventory, then save the products again.',
						$refused,
						'k-inventory-for-woocommerce'
					),
					$refused
				)
			) . '</p>';
		}
	}

	/**
	 * Saves the settings, then reports whether the credentials work.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();

		self::$remote_state = null;
		$this->init_settings();
		$key = $this->get_option( 'api_key' );

		if ( '' === $key ) {
			return $saved;
		}

		$client = new KINV_Client( null, $key );
		$folder = $client->creation_folder();

		if ( is_wp_error( $folder ) ) {
			WC_Admin_Settings::add_error(
				sprintf(
					/* translators: %s: error message returned by K inventory. */
					__( 'K inventory connection failed: %s', 'k-inventory-for-woocommerce' ),
					$folder->get_error_message()
				)
			);
			return $saved;
		}

		if ( null === $folder ) {
			WC_Admin_Settings::add_error( __( 'Connected to K inventory, but it has no folder yet: your products cannot be added until one exists.', 'k-inventory-for-woocommerce' ) );
		} else {
			WC_Admin_Settings::add_message(
				sprintf(
					/* translators: %s: name of the K inventory folder. */
					__( 'Connection to K inventory succeeded. Your products are stored in the "%s" folder of K inventory.', 'k-inventory-for-woocommerce' ),
					$folder['name']
				)
			);
		}

		return $saved;
	}
}
