<?php
/**
 * One-click connection: the merchant signs in to K inventory, authorizes the shop, and the key comes back.
 *
 * @package K_Inventory_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs the authorization code flow with PKCE against K inventory, and the disconnection.
 */
class KINV_Connect {

	/**
	 * Company and creation folder of a key obtained by the connection. Absent for a key entered by hand.
	 */
	const OPTION_CONNECTION = 'kinv_connection';

	/**
	 * Connector of the plugin in the K inventory catalogue.
	 */
	const CONNECTOR = 'woocommerce';

	/**
	 * Hooks the admin actions.
	 */
	public static function init() {
		add_action( 'admin_post_kinv_connect_start', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_kinv_connect', array( __CLASS__, 'finish' ) );
		add_action( 'admin_post_kinv_disconnect', array( __CLASS__, 'disconnect' ) );
	}

	/**
	 * Address of the button that starts the connection.
	 *
	 * @param bool $signup Whether K inventory opens on the sign-up form rather than the sign-in.
	 * @return string
	 */
	public static function start_url( $signup = false ) {
		$url = admin_url( 'admin-post.php?action=kinv_connect_start' );
		return wp_nonce_url( $signup ? add_query_arg( 'signup', '1', $url ) : $url, 'kinv_connect_start' );
	}

	/**
	 * Address of the button that disconnects the shop.
	 *
	 * @return string
	 */
	public static function disconnect_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=kinv_disconnect' ), 'kinv_disconnect' );
	}

	/**
	 * Company the shop is connected to, when connected with the button.
	 *
	 * @return array|null Company and creation folder names.
	 */
	public static function connection() {
		$connection = get_option( self::OPTION_CONNECTION );
		return is_array( $connection ) ? $connection : null;
	}

	/**
	 * Sends the merchant to the consent page of K inventory.
	 */
	public static function start() {
		kinv_check_admin_request( 'kinv_connect_start' );

		$verifier = self::base64url( random_bytes( 32 ) );
		$state    = wp_generate_password( 32, false );
		set_transient(
			self::pending_key(),
			array(
				'state'    => $state,
				'verifier' => $verifier,
			),
			10 * MINUTE_IN_SECONDS
		);

		// WordPress stores the shop name HTML-encoded; K inventory takes plain text, 100 characters at most.
		$name  = wp_strip_all_tags( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		$name  = trim( mb_substr( str_replace( array( '<', '>' ), '', $name ), 0, 100 ) );
		$query = array(
			'client_name'           => '' !== $name ? $name : wp_parse_url( home_url(), PHP_URL_HOST ),
			'redirect_uri'          => self::redirect_uri(),
			'state'                 => $state,
			'code_challenge'        => self::base64url( hash( 'sha256', $verifier, true ) ),
			'code_challenge_method' => 'S256',
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in kinv_check_admin_request().
		if ( isset( $_GET['signup'] ) ) {
			$query['prompt'] = 'create';
		}

		self::redirect( untrailingslashit( KINV_APP_URL ) . '/#/connect/' . self::CONNECTOR . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) );
	}

	/**
	 * Return address of the consent page: exchanges the code for the key and saves it.
	 */
	public static function finish() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage the K inventory connection.', 'k-inventory-for-woocommerce' ), 403 );
		}

		$pending = get_transient( self::pending_key() );
		delete_transient( self::pending_key() );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- coming back from K inventory, the state stands for the nonce.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! is_array( $pending ) || '' === $state || ! hash_equals( $pending['state'], $state ) ) {
			self::back( __( 'This connection request has expired or was not started from this shop. Start the connection again.', 'k-inventory-for-woocommerce' ), 'error' );
		}

		if ( $error || '' === $code ) {
			self::back( __( 'The connection was cancelled in K inventory.', 'k-inventory-for-woocommerce' ), 'warning' );
		}

		$result = ( new KINV_Client( KINV_API_URL, '' ) )->exchange_code( $code, $pending['verifier'], self::redirect_uri() );
		if ( is_wp_error( $result ) || empty( $result['key'] ) ) {
			self::back(
				sprintf(
					/* translators: %s: error message returned by K inventory. */
					__( 'K inventory connection failed: %s', 'k-inventory-for-woocommerce' ),
					is_wp_error( $result ) ? $result->get_error_message() : __( 'K inventory returned an unreadable response.', 'k-inventory-for-woocommerce' )
				),
				'error'
			);
		}

		self::revoke_connected_key();

		$settings            = get_option( 'woocommerce_kinv_settings', array() );
		$settings            = is_array( $settings ) ? $settings : array();
		$settings['api_key'] = $result['key'];
		update_option( 'woocommerce_kinv_settings', $settings );

		$company = isset( $result['company']['name'] ) ? (string) $result['company']['name'] : '';
		update_option(
			self::OPTION_CONNECTION,
			array(
				'company' => $company,
				'folder'  => isset( $result['creationFolder']['name'] ) ? (string) $result['creationFolder']['name'] : '',
			)
		);
		kinv_set_trial_expired( false );

		self::back(
			sprintf(
				/* translators: %s: name of the K inventory company. */
				__( 'Your shop is connected to K inventory (%s). Send your products now, so that the orders find their stock.', 'k-inventory-for-woocommerce' ),
				$company
			),
			'success'
		);
	}

	/**
	 * Forgets the key, and revokes it in K inventory when the connection created it.
	 */
	public static function disconnect() {
		kinv_check_admin_request( 'kinv_disconnect' );

		self::revoke_connected_key();

		$settings = get_option( 'woocommerce_kinv_settings', array() );
		if ( is_array( $settings ) ) {
			$settings['api_key'] = '';
			update_option( 'woocommerce_kinv_settings', $settings );
		}
		delete_option( self::OPTION_CONNECTION );
		kinv_set_trial_expired( false );
		kinv_set_orders_refusal( '' );

		self::back( __( 'Your shop is disconnected from K inventory: nothing is sent any more.', 'k-inventory-for-woocommerce' ), 'success' );
	}

	/**
	 * Revokes the current key when the connection created it. A key entered by hand may serve elsewhere.
	 */
	private static function revoke_connected_key() {
		if ( null !== self::connection() && kinv_is_configured() ) {
			( new KINV_Client() )->revoke_key();
		}
	}

	/**
	 * Return address sent to K inventory, which must match exactly when the code is exchanged.
	 *
	 * @return string
	 */
	private static function redirect_uri() {
		return admin_url( 'admin-post.php?action=kinv_connect' );
	}

	/**
	 * Transient holding the state and the verifier of the connection in progress, per administrator.
	 *
	 * @return string
	 */
	private static function pending_key() {
		return 'kinv_connect_' . get_current_user_id();
	}

	/**
	 * Goes back to the settings with a message.
	 *
	 * @param string $message Message.
	 * @param string $type    error, warning or success.
	 */
	private static function back( $message, $type ) {
		kinv_add_admin_notice( $message, $type );
		self::redirect( kinv_settings_url() );
	}

	/**
	 * Redirects, to the settings or to K inventory, and stops.
	 *
	 * @param string $url Address.
	 */
	private static function redirect( $url ) {
		add_filter(
			'allowed_redirect_hosts',
			function ( $hosts ) {
				$hosts[] = wp_parse_url( KINV_APP_URL, PHP_URL_HOST );
				return $hosts;
			}
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Encodes bytes as base64url, without padding.
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE encoding.
	}
}
