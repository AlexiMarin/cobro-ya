<?php
/**
 * WooCommerce payment gateway.
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

/**
 * "Pay with CoDi" at checkout: on-screen QR, push notification to the customer's phone, or pey payment link.
 */
class Cobro_Ya_Gateway extends WC_Payment_Gateway {

	const METHOD_QR          = 'qr';
	const METHOD_PUSH        = 'pn';
	const METHOD_LINK        = 'link';
	const MIN_EXPIRATION     = 6;
	const MAX_EXPIRATION     = 60;
	const CONCEPT_MAX_LENGTH = 40;
	const REFERENCE_DIGITS   = 7;

	/**
	 * Sets up the gateway.
	 */
	public function __construct() {
		$this->id                 = Cobro_Ya_Orders::GATEWAY_ID;
		$this->method_title       = __( 'Cobro Ya — CoDi® payments', 'cobro-ya' );
		$this->method_description = __( 'Accept CoDi payments with pey. The money goes straight to your pey account.', 'cobro-ya' );
		$this->has_fields         = true;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'render_payment_panel' ) );
	}

	/**
	 * Defines the gateway settings shown in WooCommerce → Settings → Payments.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable', 'cobro-ya' ),
				'type'    => 'checkbox',
				'label'   => __( 'Accept CoDi payments', 'cobro-ya' ),
				'default' => 'no',
			),
			'title'       => array(
				'title'   => __( 'Title', 'cobro-ya' ),
				'type'    => 'text',
				'default' => __( 'Pay with CoDi®', 'cobro-ya' ),
			),
			'description' => array(
				'title'   => __( 'Description', 'cobro-ya' ),
				'type'    => 'textarea',
				'default' => __( 'Pay from your bank app with CoDi. No card needed.', 'cobro-ya' ),
			),
			'method'      => array(
				'title'   => __( 'How the customer pays', 'cobro-ya' ),
				'type'    => 'select',
				'default' => self::METHOD_QR,
				'options' => array(
					self::METHOD_QR   => __( 'QR code on screen', 'cobro-ya' ),
					self::METHOD_PUSH => __( 'Payment request to the customer\'s phone', 'cobro-ya' ),
					self::METHOD_LINK => __( 'pey payment page (CoDi and cards)', 'cobro-ya' ),
				),
			),
			'expiration'  => array(
				'title'             => __( 'Minutes to pay', 'cobro-ya' ),
				'type'              => 'number',
				'default'           => '10',
				'description'       => __( 'Between 6 and 60 minutes. After that the QR code or payment request expires.', 'cobro-ya' ),
				'custom_attributes' => array(
					'min' => self::MIN_EXPIRATION,
					'max' => self::MAX_EXPIRATION,
				),
			),
		);
	}

	/**
	 * Returns the configured payment method: qr, pn or link.
	 *
	 * @return string
	 */
	public function get_method() {
		$method = $this->get_option( 'method', self::METHOD_QR );
		return in_array( $method, array( self::METHOD_QR, self::METHOD_PUSH, self::METHOD_LINK ), true ) ? $method : self::METHOD_QR;
	}

	/**
	 * Returns the charge lifetime in seconds, within the limits pey accepts.
	 *
	 * @return int
	 */
	public function get_expiration_seconds() {
		$minutes = min( self::MAX_EXPIRATION, max( self::MIN_EXPIRATION, absint( $this->get_option( 'expiration', 10 ) ) ) );
		return $minutes * MINUTE_IN_SECONDS;
	}

	/**
	 * Offers the gateway only when the store is connected and the currency is Mexican pesos.
	 *
	 * @return bool
	 */
	public function is_available() {
		return parent::is_available() && Cobro_Ya_Settings::is_connected() && 'MXN' === get_woocommerce_currency();
	}

	/**
	 * Prints the description and, for push payments, the phone field on the classic checkout.
	 *
	 * @return void
	 */
	public function payment_fields() {
		if ( $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}

		if ( self::METHOD_PUSH !== $this->get_method() ) {
			return;
		}

		?>
		<p class="form-row form-row-wide">
			<label for="cobro-ya-phone"><?php esc_html_e( 'Mobile number linked to your bank (10 digits)', 'cobro-ya' ); ?> <span class="required">*</span></label>
			<input id="cobro-ya-phone" name="cobro_ya_phone" type="tel" inputmode="numeric" autocomplete="tel-national" maxlength="14" class="input-text">
		</p>
		<?php
	}

	/**
	 * Validates the phone number for push payments.
	 *
	 * @return bool
	 */
	public function validate_fields() {
		if ( self::METHOD_PUSH === $this->get_method() && 10 !== strlen( $this->posted_phone() ) ) {
			wc_add_notice( __( 'Enter the 10-digit mobile number linked to your bank.', 'cobro-ya' ), 'error' );
			return false;
		}

		return true;
	}

	/**
	 * Creates the CoDi charge in the backend and sends the customer to the payment page.
	 *
	 * @param int $order_id Order identifier.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order   = wc_get_order( $order_id );
		$method  = $this->get_method();
		$attempt = (int) $order->get_meta( Cobro_Ya_Orders::META_ATTEMPT ) + 1;

		$charge = array(
			'orderId'    => (string) $order->get_id(),
			'method'     => $method,
			'amount'     => round( (float) $order->get_total(), 2 ),
			'currency'   => $order->get_currency(),
			'concept'    => $this->build_concept( $order ),
			'numRef'     => $this->build_reference( $order ),
			'expiration' => $this->get_expiration_seconds(),
		);

		if ( self::METHOD_PUSH === $method ) {
			$charge['phoneNumber'] = $this->posted_phone();
		}

		if ( self::METHOD_LINK === $method ) {
			$charge['successUrl'] = $this->get_return_url( $order );
			$charge['backUrl']    = $order->get_cancel_order_url_raw();

			if ( 0 !== strpos( $charge['successUrl'], 'https://' ) ) {
				return $this->fail( $order, __( 'The pey payment page requires the store to use HTTPS.', 'cobro-ya' ) );
			}
		}

		$response = Cobro_Ya_Api_Client::from_settings()->create_charge( $charge, $order->get_order_key() . ':' . $attempt );

		if ( is_wp_error( $response ) ) {
			return $this->fail( $order, $response->get_error_message() );
		}

		if ( empty( $response['chargeId'] ) || ( self::METHOD_LINK === $method && empty( $response['paymentUrl'] ) ) ) {
			return $this->fail( $order, __( 'The Cobro Ya backend sent an invalid response.', 'cobro-ya' ) );
		}

		$response['method'] = $method;
		Cobro_Ya_Orders::remember_charge( $order, $response, $attempt );

		$order->add_order_note(
			sprintf(
				__( 'CoDi charge %1$s created (%2$s). Waiting for the payment.', 'cobro-ya' ),
				sanitize_text_field( (string) $response['chargeId'] ),
				$this->method_label( $method )
			)
		);

		return array(
			'result'   => 'success',
			'redirect' => self::METHOD_LINK === $method ? esc_url_raw( $response['paymentUrl'] ) : $this->get_return_url( $order ),
		);
	}

	/**
	 * Shows the QR code, or the push or link instructions, with a live status on the order received page.
	 *
	 * @param int $order_id Order identifier.
	 * @return void
	 */
	public function render_payment_panel( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || '' === (string) $order->get_meta( Cobro_Ya_Orders::META_CHARGE_ID ) ) {
			return;
		}

		$status     = Cobro_Ya_Orders::public_status( $order );
		$method     = (string) $order->get_meta( Cobro_Ya_Orders::META_METHOD );
		$qr_image   = (string) $order->get_meta( Cobro_Ya_Orders::META_QR_IMAGE );
		$status_url = add_query_arg( 'key', $order->get_order_key(), rest_url( Cobro_Ya_Rest::NAMESPACE_V1 . '/orders/' . $order->get_id() . '/status' ) );

		$this->enqueue_payment_assets();

		?>
		<section class="cobro-ya-payment" data-status="<?php echo esc_attr( $status ); ?>" data-status-url="<?php echo esc_url( $status_url ); ?>" data-expires-at="<?php echo esc_attr( (string) (int) $order->get_meta( Cobro_Ya_Orders::META_EXPIRES_AT ) ); ?>">
			<h2 class="cobro-ya-payment__title"><?php esc_html_e( 'Pay with CoDi®', 'cobro-ya' ); ?></h2>
			<?php if ( 'paid' !== $status ) : ?>
				<div class="cobro-ya-payment__pending">
					<?php if ( self::METHOD_QR === $method && '' !== $qr_image ) : ?>
						<img class="cobro-ya-payment__qr" width="260" height="260" src="<?php echo esc_attr( 'data:image/png;base64,' . $qr_image ); ?>" alt="<?php esc_attr_e( 'CoDi QR code', 'cobro-ya' ); ?>">
						<p><?php esc_html_e( 'Open your bank app, choose CoDi and scan this code.', 'cobro-ya' ); ?></p>
					<?php elseif ( self::METHOD_PUSH === $method ) : ?>
						<p><?php esc_html_e( 'We sent a payment request to your phone. Open your bank app and accept it.', 'cobro-ya' ); ?></p>
					<?php else : ?>
						<p><?php esc_html_e( 'We are confirming your payment with pey.', 'cobro-ya' ); ?></p>
					<?php endif; ?>
					<p class="cobro-ya-payment__amount"><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></p>
					<p class="cobro-ya-payment__countdown" hidden></p>
				</div>
			<?php endif; ?>
			<p class="cobro-ya-payment__state" role="status" aria-live="polite"><?php echo esc_html( $this->status_message( $status ) ); ?></p>
		</section>
		<?php
	}

	/**
	 * Loads the script and style of the payment panel.
	 *
	 * @return void
	 */
	private function enqueue_payment_assets() {
		wp_enqueue_style( 'cobro-ya-payment', COBRO_YA_URL . 'assets/css/payment.css', array(), COBRO_YA_VERSION );
		wp_enqueue_script( 'cobro-ya-payment', COBRO_YA_URL . 'assets/js/payment.js', array(), COBRO_YA_VERSION, true );
		wp_localize_script(
			'cobro-ya-payment',
			'cobroYaPayment',
			array(
				'messages'  => array(
					'pending'   => $this->status_message( 'pending' ),
					'paid'      => $this->status_message( 'paid' ),
					'partial'   => $this->status_message( 'partial' ),
					'expired'   => $this->status_message( 'expired' ),
					'cancelled' => $this->status_message( 'cancelled' ),
				),
				'expiresIn' => __( 'Expires in %s', 'cobro-ya' ),
			)
		);
	}

	/**
	 * Returns the text the payment panel shows for a status.
	 *
	 * @param string $status Public status.
	 * @return string
	 */
	private function status_message( $status ) {
		switch ( $status ) {
			case 'paid':
				return __( 'Payment received. Thank you!', 'cobro-ya' );
			case 'partial':
				return __( 'We received a partial payment. The store will contact you.', 'cobro-ya' );
			case 'expired':
				return __( 'The time to pay ran out. Place the order again to get a new code.', 'cobro-ya' );
			case 'cancelled':
				return __( 'This order was cancelled.', 'cobro-ya' );
			default:
				return __( 'Waiting for your payment…', 'cobro-ya' );
		}
	}

	/**
	 * Returns a readable name for a payment method.
	 *
	 * @param string $method Payment method.
	 * @return string
	 */
	private function method_label( $method ) {
		$options = $this->form_fields['method']['options'];
		return isset( $options[ $method ] ) ? $options[ $method ] : $method;
	}

	/**
	 * Builds the concept shown in the customer's bank app, at most 40 characters without accents.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function build_concept( WC_Order $order ) {
		$concept = sprintf( __( 'Order %1$s %2$s', 'cobro-ya' ), $order->get_order_number(), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		$concept = preg_replace( '/[^A-Za-z0-9 .,#\-]/', '', remove_accents( $concept ) );
		return trim( substr( (string) $concept, 0, self::CONCEPT_MAX_LENGTH ) );
	}

	/**
	 * Builds the numeric reference pey requires (1 to 7 digits) from the order id.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function build_reference( WC_Order $order ) {
		return (string) ( $order->get_id() % ( 10 ** self::REFERENCE_DIGITS ) );
	}

	/**
	 * Reads the phone number from the checkout (classic form or block checkout payment data) and keeps the last 10 digits.
	 *
	 * @return string
	 */
	private function posted_phone() {
		$raw    = isset( $_POST['cobro_ya_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['cobro_ya_phone'] ) ) : '';
		$digits = (string) preg_replace( '/\D+/', '', $raw );
		return strlen( $digits ) > 10 ? substr( $digits, -10 ) : $digits;
	}

	/**
	 * Shows an error at checkout, leaves a note on the order and tells WooCommerce the payment did not start.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $message Error message.
	 * @return array
	 */
	private function fail( WC_Order $order, $message ) {
		wc_add_notice(
			sprintf( __( 'We could not start the CoDi payment: %s', 'cobro-ya' ), $message ),
			'error'
		);
		$order->add_order_note( sprintf( __( 'CoDi charge could not be created: %s', 'cobro-ya' ), $message ) );

		return array( 'result' => 'failure' );
	}
}
