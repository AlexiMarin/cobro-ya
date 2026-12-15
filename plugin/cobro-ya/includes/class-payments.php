<?php
/**
 * CoDi payments without WooCommerce: the [cobro_ya] shortcode for any WordPress page.
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

/**
 * A "Pay with CoDi" button for donations, courses, appointments or services. Each payment is a private record
 * (Cobro Ya > CoDi payments). The amount and concept come from the shortcode and are signed, so a visitor cannot
 * change them; the backend notifies the result with the same signed notification used for WooCommerce orders.
 */
class Cobro_Ya_Payments {

	const POST_TYPE          = 'cobro_ya_payment';
	const SHORTCODE          = 'cobro_ya';
	const ORDER_PREFIX       = 'pay-';
	const EXPIRATION         = 900;
	const MAX_AMOUNT_CENTS   = 100000000;
	const CREATES_PER_HOUR   = 60;
	const CONCEPT_MAX_LENGTH = 40;
	const REFERENCE_DIGITS   = 7;
	const META_AMOUNT_CENTS  = '_cobro_ya_amount_cents';
	const META_CONCEPT       = '_cobro_ya_concept';
	const META_METHOD        = '_cobro_ya_method';
	const META_KEY           = '_cobro_ya_key';
	const META_CHARGE_ID     = '_cobro_ya_charge_id';
	const META_STATUS        = '_cobro_ya_status';
	const META_EXPIRES_AT    = '_cobro_ya_expires_at';
	const META_CREATED_AT    = '_cobro_ya_created_at';
	const META_PAID_AMOUNT   = '_cobro_ya_paid_amount';
	const META_TRANSACTION   = '_cobro_ya_transaction_id';
	const STATUSES           = array( 'pending', 'paid', 'partial', 'expired', 'failed' );

	/**
	 * Registers the record type, the shortcode, its REST routes and the admin columns.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_action( 'init', array( __CLASS__, 'register_shortcode' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( __CLASS__, 'admin_columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'render_admin_column' ), 10, 2 );
	}

	/**
	 * Registers the private record of each payment. Payments are created only by the shortcode.
	 *
	 * @return void
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'          => __( 'CoDi payments', 'cobro-ya' ),
					'singular_name' => __( 'CoDi payment', 'cobro-ya' ),
					'menu_name'     => __( 'CoDi payments', 'cobro-ya' ),
					'not_found'     => __( 'No CoDi payments yet.', 'cobro-ya' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => true,
				'menu_position'   => 58,
				'menu_icon'       => 'dashicons-money-alt',
				'supports'        => array( 'title' ),
				'capability_type' => 'post',
				'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
				'map_meta_cap'    => true,
			)
		);
	}

	/**
	 * Registers [cobro_ya monto="150" concepto="Donación"].
	 *
	 * @return void
	 */
	public static function register_shortcode() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'render_shortcode' ) );
	}

	/**
	 * Prints the payment box: the amount, a button for the QR code and, on HTTPS sites, a button for the pey payment
	 * page. A buyer who comes back from pey sees the status of their payment.
	 *
	 * @param array|string $atts Shortcode attributes: monto (amount), concepto (concept) and boton (button text).
	 * @return string
	 */
	public static function render_shortcode( $atts ) {
		$atts         = is_array( $atts ) ? $atts : array();
		$amount_cents = (int) round( (float) str_replace( ',', '', (string) ( $atts['monto'] ?? $atts['amount'] ?? 0 ) ) * 100 );
		$concept      = sanitize_text_field( (string) ( $atts['concepto'] ?? $atts['concept'] ?? __( 'Payment', 'cobro-ya' ) ) );
		$button       = sanitize_text_field( (string) ( $atts['boton'] ?? $atts['button'] ?? __( 'Pay with CoDi®', 'cobro-ya' ) ) );

		if ( $amount_cents <= 0 || $amount_cents > self::MAX_AMOUNT_CENTS ) {
			return current_user_can( 'edit_posts' ) ? '<p>' . esc_html__( 'Cobro Ya: the shortcode needs an amount, for example [cobro_ya monto="150"].', 'cobro-ya' ) . '</p>' : '';
		}

		if ( ! Cobro_Ya_Settings::is_connected() ) {
			return current_user_can( 'manage_options' ) ? '<p>' . esc_html__( 'Cobro Ya: connect your pey API key in Settings > Cobro Ya to accept payments.', 'cobro-ya' ) . '</p>' : '';
		}

		self::enqueue_assets();

		$returning = self::returning_payment();
		$is_https  = 0 === strpos( home_url(), 'https://' );

		ob_start();
		?>
		<div class="cobro-ya-payment cobro-ya-button" data-status="<?php echo esc_attr( $returning ? $returning['status'] : 'idle' ); ?>"
			data-amount="<?php echo esc_attr( (string) $amount_cents ); ?>"
			data-concept="<?php echo esc_attr( $concept ); ?>"
			data-signature="<?php echo esc_attr( self::sign( $amount_cents, $concept ) ); ?>"
			<?php if ( $returning ) : ?>
				data-payment-id="<?php echo esc_attr( (string) $returning['id'] ); ?>"
				data-key="<?php echo esc_attr( $returning['key'] ); ?>"
			<?php endif; ?>
		>
			<p class="cobro-ya-button__concept"><?php echo esc_html( $concept ); ?></p>
			<p class="cobro-ya-payment__amount"><?php echo esc_html( self::format_amount( $amount_cents ) ); ?></p>
			<div class="cobro-ya-button__actions"<?php echo $returning ? ' hidden' : ''; ?>>
				<p><button type="button" class="wp-element-button cobro-ya-button__qr"><?php echo esc_html( $button ); ?></button></p>
				<?php if ( $is_https ) : ?>
					<p class="cobro-ya-button__phone"><?php esc_html_e( 'On your phone?', 'cobro-ya' ); ?>
						<button type="button" class="cobro-ya-button__link"><?php esc_html_e( 'Pay from this phone', 'cobro-ya' ); ?></button>
					</p>
				<?php endif; ?>
			</div>
			<div class="cobro-ya-button__panel"<?php echo $returning ? '' : ' hidden'; ?>>
				<img class="cobro-ya-payment__qr" width="260" height="260" alt="<?php esc_attr_e( 'CoDi QR code', 'cobro-ya' ); ?>" hidden>
				<p class="cobro-ya-button__scan" hidden><?php esc_html_e( 'Open your bank app, choose CoDi and scan this code.', 'cobro-ya' ); ?></p>
				<p class="cobro-ya-payment__countdown" hidden></p>
				<p class="cobro-ya-payment__state" role="status" aria-live="polite"></p>
			</div>
			<p class="cobro-ya-payment__error" role="alert" hidden></p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Returns the payment a buyer comes back to from the pey payment page, when its key matches.
	 *
	 * @return array|null Array with id, key and status.
	 */
	private static function returning_payment() {
		// The key in the URL is the secret that lets this buyer see their own payment; nothing is changed here.
		$id   = isset( $_GET['cobro_ya_payment'] ) ? absint( $_GET['cobro_ya_payment'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key  = isset( $_GET['cobro_ya_key'] ) ? sanitize_key( wp_unslash( $_GET['cobro_ya_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post = $id ? self::payment_for_key( $id, $key ) : null;
		return $post ? array(
			'id'     => $post->ID,
			'key'    => $key,
			'status' => (string) get_post_meta( $post->ID, self::META_STATUS, true ),
		) : null;
	}

	/**
	 * Loads the script and style of the payment box.
	 *
	 * @return void
	 */
	private static function enqueue_assets() {
		wp_enqueue_style( 'cobro-ya-payment', COBRO_YA_URL . 'assets/css/payment.css', array(), COBRO_YA_VERSION );
		wp_enqueue_script( 'cobro-ya-shortcode', COBRO_YA_URL . 'assets/js/shortcode.js', array(), COBRO_YA_VERSION, true );
		wp_localize_script(
			'cobro-ya-shortcode',
			'cobroYaShortcode',
			array(
				'createUrl' => rest_url( Cobro_Ya_Rest::NAMESPACE_V1 . '/payments' ),
				'statusUrl' => rest_url( Cobro_Ya_Rest::NAMESPACE_V1 . '/payments/%d/status' ),
				'expiresIn' => __( 'Time left to pay: %s', 'cobro-ya' ),
				'error'     => __( 'We could not start the payment. Try again in a moment.', 'cobro-ya' ),
				'messages'  => array(
					'pending' => __( 'Waiting for your payment…', 'cobro-ya' ),
					'paid'    => __( 'Payment received. Thank you!', 'cobro-ya' ),
					'partial' => __( 'We received part of the payment. Contact us to complete it.', 'cobro-ya' ),
					'expired' => __( 'The time to pay ran out and nothing was charged. You can try again.', 'cobro-ya' ),
					'failed'  => __( 'We could not start the payment. Try again in a moment.', 'cobro-ya' ),
				),
			)
		);
	}

	/**
	 * Registers POST /payments and GET /payments/{id}/status.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			Cobro_Ya_Rest::NAMESPACE_V1,
			'/payments',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_create' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			Cobro_Ya_Rest::NAMESPACE_V1,
			'/payments/(?P<id>\d+)/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'handle_status' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'key' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
	}

	/**
	 * Creates a payment and its CoDi charge. Only amounts and concepts signed by a shortcode of this site are accepted.
	 *
	 * @param WP_REST_Request $request Request with amount (cents), concept, signature, method (qr or link) and pageUrl.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_create( WP_REST_Request $request ) {
		$amount_cents = absint( $request->get_param( 'amount' ) );
		$concept      = sanitize_text_field( (string) $request->get_param( 'concept' ) );
		$method       = 'link' === $request->get_param( 'method' ) ? 'link' : 'qr';
		$signature    = (string) $request->get_param( 'signature' );

		if ( $amount_cents <= 0 || $amount_cents > self::MAX_AMOUNT_CENTS || ! hash_equals( self::sign( $amount_cents, $concept ), $signature ) ) {
			return new WP_Error( 'cobro_ya_invalid_payment', 'Invalid payment.', array( 'status' => 400 ) );
		}
		if ( ! Cobro_Ya_Settings::is_connected() || ! Cobro_Ya_Settings::get( 'webhook_configured' ) ) {
			return new WP_Error( 'cobro_ya_not_configured', 'Cobro Ya is not configured.', array( 'status' => 409 ) );
		}

		$page_url = esc_url_raw( (string) $request->get_param( 'pageUrl' ) );
		if ( 'link' === $method && ! self::is_own_https_url( $page_url ) ) {
			return new WP_Error( 'cobro_ya_invalid_page', 'The payment page needs an HTTPS page of this site.', array( 'status' => 400 ) );
		}
		if ( ! self::take_rate_limit() ) {
			return new WP_Error( 'cobro_ya_rate_limited', 'Too many payments. Try again later.', array( 'status' => 429 ) );
		}

		$key        = strtolower( wp_generate_password( 24, false ) );
		$payment_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => $concept . ' · ' . self::format_amount( $amount_cents ),
				'meta_input'  => array(
					self::META_AMOUNT_CENTS => $amount_cents,
					self::META_CONCEPT      => $concept,
					self::META_METHOD       => $method,
					self::META_KEY          => wp_hash( $key ),
					self::META_STATUS       => 'pending',
					self::META_CREATED_AT   => time(),
				),
			),
			true
		);
		if ( is_wp_error( $payment_id ) ) {
			return new WP_Error( 'cobro_ya_payment_failed', 'Could not save the payment.', array( 'status' => 500 ) );
		}

		$charge = array(
			'orderId'    => self::ORDER_PREFIX . $payment_id,
			'method'     => $method,
			'amount'     => $amount_cents / 100,
			'currency'   => 'MXN',
			'concept'    => self::concept_for_pey( $concept ),
			'numRef'     => (string) ( $payment_id % ( 10 ** self::REFERENCE_DIGITS ) ),
			'expiration' => self::EXPIRATION,
		);
		if ( 'link' === $method ) {
			$return_url           = add_query_arg(
				array(
					'cobro_ya_payment' => $payment_id,
					'cobro_ya_key'     => $key,
				),
				$page_url
			);
			$charge['successUrl'] = $return_url;
			$charge['backUrl']    = $return_url;
		}

		$response = Cobro_Ya_Api_Client::from_settings()->create_charge( $charge, 'payment:' . $payment_id );
		if ( is_wp_error( $response ) || empty( $response['chargeId'] ) || ( 'link' === $method && empty( $response['paymentUrl'] ) ) ) {
			update_post_meta( $payment_id, self::META_STATUS, 'failed' );
			return new WP_Error( 'cobro_ya_charge_failed', 'Could not create the CoDi charge.', array( 'status' => 502 ) );
		}

		update_post_meta( $payment_id, self::META_CHARGE_ID, sanitize_text_field( (string) $response['chargeId'] ) );
		update_post_meta( $payment_id, self::META_EXPIRES_AT, absint( $response['expiresAt'] ?? 0 ) );

		return self::no_store(
			array(
				'paymentId'  => $payment_id,
				'key'        => $key,
				'status'     => 'pending',
				'qrImage'    => 'qr' === $method ? (string) ( $response['qrImage'] ?? '' ) : '',
				'paymentUrl' => 'link' === $method ? esc_url_raw( (string) $response['paymentUrl'] ) : '',
				'expiresAt'  => absint( $response['expiresAt'] ?? 0 ),
			)
		);
	}

	/**
	 * Returns the status of a payment to its buyer. If the notification is late, it asks the backend directly.
	 *
	 * @param WP_REST_Request $request Request with the payment id and its key.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_status( WP_REST_Request $request ) {
		$post = self::payment_for_key( absint( $request['id'] ), (string) $request->get_param( 'key' ) );
		if ( ! $post ) {
			return new WP_Error( 'cobro_ya_not_found', 'Payment not found.', array( 'status' => 404 ) );
		}

		$status = self::status( $post->ID );
		if ( in_array( $status, array( 'pending', 'expired' ), true ) && self::should_check_backend( $post->ID ) ) {
			$charge = Cobro_Ya_Api_Client::from_settings()->get_charge( (string) get_post_meta( $post->ID, self::META_CHARGE_ID, true ) );
			if ( ! is_wp_error( $charge ) ) {
				$status = self::apply_charge( $post->ID, $charge );
			}
		}

		return self::no_store( array( 'status' => $status ) );
	}

	/**
	 * Tells whether a notification from the backend belongs to a shortcode payment.
	 *
	 * @param string $order_id The orderId of the charge.
	 * @return bool
	 */
	public static function handles( $order_id ) {
		return 0 === strpos( (string) $order_id, self::ORDER_PREFIX );
	}

	/**
	 * Returns the payment record of a charge. The charge must match, because several sites can share a pey API key.
	 *
	 * @param string $order_id  The orderId of the charge.
	 * @param string $charge_id Charge identifier.
	 * @return WP_Post|null
	 */
	public static function find_by_charge( $order_id, $charge_id ) {
		$payment_id = absint( substr( $order_id, strlen( self::ORDER_PREFIX ) ) );
		$post       = $payment_id ? get_post( $payment_id ) : null;
		if ( ! $post || self::POST_TYPE !== $post->post_type || '' === $charge_id ) {
			return null;
		}
		return (string) get_post_meta( $post->ID, self::META_CHARGE_ID, true ) === $charge_id ? $post : null;
	}

	/**
	 * Applies a signed notification from the backend to its payment.
	 *
	 * @param array $payload Notification with orderId, chargeId, status, paidAmount and transactionId.
	 * @return string|null The new status, or null when the payment is unknown.
	 */
	public static function apply_notification( array $payload ) {
		$payment_id = absint( substr( (string) $payload['orderId'], strlen( self::ORDER_PREFIX ) ) );
		$post       = $payment_id ? get_post( $payment_id ) : null;
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		return self::apply_charge( $post->ID, $payload );
	}

	/**
	 * Stores the state of the charge of a payment. A paid payment never goes back to another status.
	 *
	 * @param int   $payment_id Payment record.
	 * @param array $charge     Charge state from the backend: chargeId, status, paidAmount and transactionId.
	 * @return string The payment status.
	 */
	private static function apply_charge( $payment_id, array $charge ) {
		$current = self::status( $payment_id );
		if ( (string) ( $charge['chargeId'] ?? '' ) !== (string) get_post_meta( $payment_id, self::META_CHARGE_ID, true ) || 'paid' === $current ) {
			return $current;
		}

		$status = sanitize_key( (string) ( $charge['status'] ?? '' ) );
		if ( ! in_array( $status, array( 'pending', 'paid', 'partial', 'expired' ), true ) ) {
			return $current;
		}

		update_post_meta( $payment_id, self::META_STATUS, $status );
		if ( isset( $charge['paidAmount'] ) ) {
			update_post_meta( $payment_id, self::META_PAID_AMOUNT, round( (float) $charge['paidAmount'], 2 ) );
		}
		if ( ! empty( $charge['transactionId'] ) ) {
			update_post_meta( $payment_id, self::META_TRANSACTION, sanitize_text_field( (string) $charge['transactionId'] ) );
		}
		return $status;
	}

	/**
	 * Adds amount, status, method and transaction columns to Cobro Ya > CoDi payments.
	 *
	 * @param array $columns Default columns.
	 * @return array
	 */
	public static function admin_columns( $columns ) {
		return array(
			'cb'                   => $columns['cb'] ?? '',
			'title'                => __( 'Concept', 'cobro-ya' ),
			'cobro_ya_amount'      => __( 'Amount', 'cobro-ya' ),
			'cobro_ya_status'      => __( 'Status', 'cobro-ya' ),
			'cobro_ya_method'      => __( 'Method', 'cobro-ya' ),
			'cobro_ya_transaction' => __( 'pey transaction', 'cobro-ya' ),
			'date'                 => __( 'Date', 'cobro-ya' ),
		);
	}

	/**
	 * Prints one admin column.
	 *
	 * @param string $column  Column name.
	 * @param int    $post_id Payment record.
	 * @return void
	 */
	public static function render_admin_column( $column, $post_id ) {
		switch ( $column ) {
			case 'cobro_ya_amount':
				echo esc_html( self::format_amount( (int) get_post_meta( $post_id, self::META_AMOUNT_CENTS, true ) ) );
				break;
			case 'cobro_ya_status':
				echo esc_html( self::status_label( self::status( $post_id ) ) );
				break;
			case 'cobro_ya_method':
				echo esc_html( 'link' === get_post_meta( $post_id, self::META_METHOD, true ) ? __( 'pey payment page', 'cobro-ya' ) : __( 'CoDi QR code', 'cobro-ya' ) );
				break;
			case 'cobro_ya_transaction':
				$transaction = (string) get_post_meta( $post_id, self::META_TRANSACTION, true );
				echo '' === $transaction ? '—' : '<code>' . esc_html( $transaction ) . '</code>';
				break;
		}
	}

	/**
	 * Returns the status of a payment. A pending payment past its deadline shows as expired.
	 *
	 * @param int $payment_id Payment record.
	 * @return string
	 */
	private static function status( $payment_id ) {
		$status     = (string) get_post_meta( $payment_id, self::META_STATUS, true );
		$expires_at = (int) get_post_meta( $payment_id, self::META_EXPIRES_AT, true );
		if ( 'pending' === $status && $expires_at > 0 && $expires_at < time() ) {
			return 'expired';
		}
		return in_array( $status, self::STATUSES, true ) ? $status : 'pending';
	}

	/**
	 * Translates a payment status.
	 *
	 * @param string $status Payment status.
	 * @return string
	 */
	private static function status_label( $status ) {
		$labels = array(
			'pending' => __( 'Waiting for payment', 'cobro-ya' ),
			'paid'    => __( 'Paid', 'cobro-ya' ),
			'partial' => __( 'Partially paid', 'cobro-ya' ),
			'expired' => __( 'Expired without payment', 'cobro-ya' ),
			'failed'  => __( 'Not started', 'cobro-ya' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * Returns a payment record when the key matches the one given to its buyer.
	 *
	 * @param int    $payment_id Payment record.
	 * @param string $key        Key given to the buyer.
	 * @return WP_Post|null
	 */
	private static function payment_for_key( $payment_id, $key ) {
		$post = $payment_id ? get_post( $payment_id ) : null;
		if ( ! $post || self::POST_TYPE !== $post->post_type || '' === $key ) {
			return null;
		}
		return hash_equals( (string) get_post_meta( $post->ID, self::META_KEY, true ), wp_hash( $key ) ) ? $post : null;
	}

	/**
	 * Signs an amount and concept so the browser cannot change them.
	 *
	 * @param int    $amount_cents Amount in cents.
	 * @param string $concept      Concept.
	 * @return string
	 */
	private static function sign( $amount_cents, $concept ) {
		return hash_hmac( 'sha256', $amount_cents . '|' . $concept, wp_salt( 'auth' ) . '|cobro-ya-shortcode' );
	}

	/**
	 * Allows a limited number of new payments per visitor IP and hour, so the button cannot be used to flood pey.
	 *
	 * @return bool True when the visitor may create one more payment.
	 */
	private static function take_rate_limit() {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$name  = 'cobro_ya_rate_' . md5( $ip );
		$count = (int) get_transient( $name );
		if ( $count >= (int) apply_filters( 'cobro_ya_payments_per_hour', self::CREATES_PER_HOUR ) ) {
			return false;
		}
		set_transient( $name, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Tells whether the status should be confirmed with the backend: only after the notification is late, and at
	 * most once every 15 seconds.
	 *
	 * @param int $payment_id Payment record.
	 * @return bool
	 */
	private static function should_check_backend( $payment_id ) {
		$created_at = (int) get_post_meta( $payment_id, self::META_CREATED_AT, true );
		if ( '' === (string) get_post_meta( $payment_id, self::META_CHARGE_ID, true ) || time() - $created_at < Cobro_Ya_Rest::BACKEND_CHECK_DELAY ) {
			return false;
		}
		$name = Cobro_Ya_Rest::CHECK_PREFIX . 'payment_' . $payment_id;
		if ( false !== get_transient( $name ) ) {
			return false;
		}
		set_transient( $name, 1, Cobro_Ya_Rest::BACKEND_CHECK_SPACING );
		return true;
	}

	/**
	 * Tells whether a URL is an HTTPS page of this site, so pey only sends buyers back here.
	 *
	 * @param string $url URL sent by the browser.
	 * @return bool
	 */
	private static function is_own_https_url( $url ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return '' !== $url && 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) && wp_parse_url( $url, PHP_URL_HOST ) === $host;
	}

	/**
	 * Builds the concept pey accepts: letters, numbers and basic punctuation.
	 *
	 * @param string $concept Concept from the shortcode.
	 * @return string
	 */
	private static function concept_for_pey( $concept ) {
		$concept = preg_replace( '/[^A-Za-z0-9 .,#\-]/', '', remove_accents( $concept ) );
		return trim( substr( (string) $concept, 0, self::CONCEPT_MAX_LENGTH ) );
	}

	/**
	 * Formats an amount in Mexican pesos.
	 *
	 * @param int $amount_cents Amount in cents.
	 * @return string
	 */
	private static function format_amount( $amount_cents ) {
		return '$' . number_format_i18n( $amount_cents / 100, 2 ) . ' MXN';
	}

	/**
	 * Wraps data in a response that page caches and browsers must not store.
	 *
	 * @param array $data Response data.
	 * @return WP_REST_Response
	 */
	private static function no_store( array $data ) {
		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}
}
