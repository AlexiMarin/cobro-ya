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
	 * Order confirmation blocks hidden until the order is paid: summary, items, addresses and extra fields.
	 */
	const DETAIL_BLOCKS = array( 'summary', 'totals-wrapper', 'billing-wrapper', 'shipping-wrapper', 'downloads-wrapper', 'additional-fields-wrapper' );

	/**
	 * Orders whose payment panel was already printed in this request.
	 *
	 * @var array<int, bool>
	 */
	private static $rendered_panels = array();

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
		// Block themes: the default order confirmation template has no block that fires woocommerce_thankyou_{gateway}.
		add_filter( 'render_block_woocommerce/order-confirmation-status', array( $this, 'append_payment_panel' ) );

		// Until the order is paid, the order received page asks for the payment instead of confirming the order.
		add_filter( 'woocommerce_thankyou_order_received_title', array( $this, 'filter_received_title' ), 10, 2 );
		add_filter( 'woocommerce_thankyou_order_received_text', array( $this, 'filter_received_text' ), 10, 2 );
		add_filter( 'woocommerce_endpoint_order-received_title', array( $this, 'filter_received_title' ) );
		foreach ( self::DETAIL_BLOCKS as $block ) {
			add_filter( 'render_block_woocommerce/order-confirmation-' . $block, array( $this, 'hide_until_paid' ) );
		}
		add_action( 'woocommerce_thankyou', array( $this, 'hide_classic_details_until_paid' ), 1 );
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
			'methods'     => array(
				'title'       => __( 'Payment methods offered', 'cobro-ya' ),
				'type'        => 'multiselect',
				'class'       => 'wc-enhanced-select',
				'default'     => array( self::METHOD_QR, self::METHOD_PUSH ),
				'description' => __( 'If you offer more than one, the customer chooses at checkout.', 'cobro-ya' ),
				'options'     => array(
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
			'split'       => array(
				'title'       => __( 'Split payment', 'cobro-ya' ),
				'type'        => 'checkbox',
				'label'       => __( 'Let customers split the total among several people', 'cobro-ya' ),
				'default'     => 'no',
				'description' => __( 'Each person gets a link with their own CoDi code. The order stays on hold until everyone pays.', 'cobro-ya' ),
			),
			'deposit'     => array(
				'title'             => __( 'Deposit (%)', 'cobro-ya' ),
				'type'              => 'number',
				'default'           => '0',
				'description'       => __( 'Percentage customers can pay now, between 1 and 99. They pay the rest later from a link. 0 turns deposits off.', 'cobro-ya' ),
				'custom_attributes' => array(
					'min' => 0,
					'max' => 99,
				),
			),
		);
	}

	/**
	 * Returns the payment methods the store offers, in display order.
	 *
	 * @return string[]
	 */
	public function get_methods() {
		return self::methods_from_settings( $this->settings );
	}

	/**
	 * Reads the offered payment methods from the saved gateway settings. Stores saved before version 0.2.0 keep their single "method" setting.
	 *
	 * @param array $settings Gateway settings.
	 * @return string[] At least one of qr, pn and link.
	 */
	public static function methods_from_settings( array $settings ) {
		$all = array( self::METHOD_QR, self::METHOD_PUSH, self::METHOD_LINK );

		if ( isset( $settings['methods'] ) ) {
			$saved = (array) $settings['methods'];
		} elseif ( isset( $settings['method'] ) ) {
			$saved = array( (string) $settings['method'] );
		} else {
			$saved = array( self::METHOD_QR, self::METHOD_PUSH );
		}

		$methods = array_values( array_intersect( $all, array_map( 'strval', $saved ) ) );
		return array() !== $methods ? $methods : array( self::METHOD_QR );
	}

	/**
	 * Returns the names of the payment methods as the customer sees them at checkout.
	 *
	 * @return array<string, string>
	 */
	public static function customer_method_labels() {
		return array(
			self::METHOD_QR   => __( 'Scan a QR code with my bank app', 'cobro-ya' ),
			self::METHOD_PUSH => __( 'Get a payment request on my phone', 'cobro-ya' ),
			self::METHOD_LINK => __( 'Pay on the pey payment page', 'cobro-ya' ),
		);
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
	 * Prints the description, the choice of payment method when there is more than one, and the phone field for push payments on the classic checkout.
	 *
	 * @return void
	 */
	public function payment_fields() {
		if ( $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}

		$methods = $this->get_methods();
		$labels  = self::customer_method_labels();

		if ( count( $methods ) > 1 ) {
			?>
			<fieldset class="cobro-ya-methods">
				<legend class="screen-reader-text"><?php esc_html_e( 'How do you want to pay?', 'cobro-ya' ); ?></legend>
				<?php foreach ( $methods as $index => $method ) : ?>
					<p class="form-row form-row-wide cobro-ya-methods__option">
						<label>
							<input type="radio" name="cobro_ya_method" value="<?php echo esc_attr( $method ); ?>" <?php checked( 0, $index ); ?>>
							<?php echo esc_html( $labels[ $method ] ); ?>
						</label>
					</p>
				<?php endforeach; ?>
			</fieldset>
			<?php
		}

		if ( ! in_array( self::METHOD_PUSH, $methods, true ) ) {
			return;
		}

		$phone = function_exists( 'WC' ) && WC()->customer ? (string) preg_replace( '/\D+/', '', WC()->customer->get_billing_phone() ) : '';

		if ( count( $methods ) > 1 ) {
			// The phone field is shown only while the push option is selected. Plain CSS keeps working after WooCommerce refreshes the checkout with AJAX.
			?>
			<style>
				.cobro-ya-phone { display: none; }
				.payment_box:has(input[name="cobro_ya_method"][value="pn"]:checked) .cobro-ya-phone { display: block; }
			</style>
			<?php
		}

		?>
		<p class="form-row form-row-wide cobro-ya-phone">
			<label for="cobro-ya-phone"><?php esc_html_e( 'Mobile number linked to your bank (10 digits)', 'cobro-ya' ); ?> <span class="required">*</span></label>
			<input id="cobro-ya-phone" name="cobro_ya_phone" type="tel" inputmode="numeric" autocomplete="tel-national" maxlength="14" class="input-text" value="<?php echo esc_attr( substr( $phone, -10 ) ); ?>">
		</p>
		<?php
	}

	/**
	 * Validates the chosen payment method and, for push payments, the phone number.
	 *
	 * @return bool
	 */
	public function validate_fields() {
		$method = $this->posted_method();

		if ( '' === $method ) {
			wc_add_notice( __( 'Choose how to pay with CoDi.', 'cobro-ya' ), 'error' );
			return false;
		}

		if ( self::METHOD_PUSH === $method && 10 !== strlen( $this->posted_phone() ) ) {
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
		$order  = wc_get_order( $order_id );
		$method = $this->posted_method();

		if ( '' === $method ) {
			return $this->fail( $order, __( 'Choose how to pay with CoDi.', 'cobro-ya' ) );
		}

		$response = $this->start_charge( $order, $method, $this->posted_phone() );

		if ( is_wp_error( $response ) ) {
			return $this->fail( $order, $response->get_error_message() );
		}

		return array(
			'result'   => 'success',
			'redirect' => self::METHOD_LINK === $method ? esc_url_raw( $response['paymentUrl'] ) : $this->get_return_url( $order ),
		);
	}

	/**
	 * Creates a CoDi charge for an order in the backend and stores it on the order. Used at checkout and when the customer switches from the phone request to a QR code.
	 *
	 * @param WC_Order $order  Order being paid.
	 * @param string   $method Payment method: qr, pn or link.
	 * @param string   $phone  10-digit phone number, only for push payments.
	 * @return array|WP_Error Charge returned by the backend.
	 */
	public function start_charge( WC_Order $order, $method, $phone = '' ) {
		$attempt = (int) $order->get_meta( Cobro_Ya_Orders::META_ATTEMPT ) + 1;

		$charge = $this->charge_fields( $order, $method, (float) $order->get_total() );

		if ( self::METHOD_PUSH === $method ) {
			$charge['phoneNumber'] = $phone;
		}

		if ( self::METHOD_LINK === $method ) {
			$charge['successUrl'] = $this->get_return_url( $order );
			$charge['backUrl']    = $order->get_cancel_order_url_raw();

			if ( 0 !== strpos( $charge['successUrl'], 'https://' ) ) {
				return new WP_Error( 'cobro_ya_https_required', __( 'The pey payment page requires the store to use HTTPS.', 'cobro-ya' ) );
			}
		}

		$response = Cobro_Ya_Api_Client::from_settings()->create_charge( $charge, $order->get_order_key() . ':' . $attempt );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['chargeId'] ) || ( self::METHOD_LINK === $method && empty( $response['paymentUrl'] ) ) ) {
			return new WP_Error( 'cobro_ya_invalid_response', __( 'The Cobro Ya backend sent an invalid response.', 'cobro-ya' ) );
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

		return $response;
	}

	/**
	 * Returns the fields every charge of an order has in common.
	 *
	 * @param WC_Order $order  Order being paid.
	 * @param string   $method Payment method: qr, pn or link.
	 * @param float    $amount Amount to charge.
	 * @return array
	 */
	public function charge_fields( WC_Order $order, $method, $amount ) {
		return array(
			'orderId'    => (string) $order->get_id(),
			'method'     => $method,
			'amount'     => round( $amount, 2 ),
			'currency'   => $order->get_currency(),
			'concept'    => $this->build_concept( $order ),
			'numRef'     => $this->build_reference( $order ),
			'expiration' => $this->get_expiration_seconds(),
		);
	}

	/**
	 * Adds the payment panel below the status block of the block based order received page.
	 *
	 * @param string $content Rendered status block.
	 * @return string
	 */
	public function append_payment_panel( $content ) {
		$order = $this->received_page_order();

		if ( ! $order ) {
			return $content;
		}

		if ( $this->awaits_payment( $order ) ) {
			// Guests get "Great news! Your order has been received..." with no filter to change it: not true yet.
			$notice  = esc_html__( 'Great news! Your order has been received, and a confirmation will be sent to your email address.', 'woocommerce' ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- The exact text WooCommerce prints.
			$content = (string) preg_replace( '#<p>\s*' . preg_quote( $notice, '#' ) . '.*?</p>#s', '', $content );
		}

		ob_start();
		$this->render_payment_panel( $order->get_id() );
		return $content . ob_get_clean();
	}

	/**
	 * Returns the order of the order received page when it is paid with this gateway and the URL carries its key.
	 *
	 * @return WC_Order|null
	 */
	private function received_page_order() {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return null;
		}

		$order = wc_get_order( absint( get_query_var( 'order-received' ) ) );
		// The order key authorizes the page, as in WooCommerce: there is no nonce.
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $order instanceof WC_Order || $this->id !== $order->get_payment_method() || ! hash_equals( $order->get_order_key(), (string) $key ) ) {
			return null;
		}

		return $order;
	}

	/**
	 * Tells whether an order of this gateway still waits for its CoDi payment. Without an order (guests that cannot see
	 * the order details), it looks at the order of the order received page.
	 *
	 * @param WC_Order|null $order Order, if the caller has it.
	 * @return bool
	 */
	private function awaits_payment( $order = null ) {
		if ( ! $order instanceof WC_Order ) {
			$order = $this->received_page_order();
		}

		return $order instanceof WC_Order
			&& $this->id === $order->get_payment_method()
			&& ! $order->is_paid()
			&& $order->has_status( 'pending' );
	}

	/**
	 * Replaces "Order received" while the order waits for its payment.
	 *
	 * @param string             $title Title.
	 * @param WC_Order|bool|null $order Order, when WooCommerce passes it.
	 * @return string
	 */
	public function filter_received_title( $title, $order = null ) {
		return $this->awaits_payment( $order instanceof WC_Order ? $order : null ) ? __( 'Complete your payment', 'cobro-ya' ) : $title;
	}

	/**
	 * Replaces "Thank you. Your order has been received." while the order waits for its payment.
	 *
	 * @param string        $text  Text.
	 * @param WC_Order|null $order Order, or null when the visitor cannot see the order details.
	 * @return string
	 */
	public function filter_received_text( $text, $order = null ) {
		return $this->awaits_payment( $order ) ? __( 'Your order is reserved. Pay it with CoDi® to confirm it.', 'cobro-ya' ) : $text;
	}

	/**
	 * Hides an order details block of the order received page while the order waits for its payment.
	 *
	 * @param string $content Rendered block.
	 * @return string
	 */
	public function hide_until_paid( $content ) {
		return $this->awaits_payment() ? '' : $content;
	}

	/**
	 * Classic themes: removes the order details table from the order received page while the order waits for its payment.
	 *
	 * @param int $order_id Order identifier.
	 * @return void
	 */
	public function hide_classic_details_until_paid( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( $this->awaits_payment( $order instanceof WC_Order ? $order : null ) ) {
			remove_action( 'woocommerce_thankyou', 'woocommerce_order_details_table', 10 );
		}
	}

	/**
	 * Shows the QR code, or the push or link instructions, with a live status on the order received page.
	 *
	 * Prints once per order, whether it is called from the woocommerce_thankyou hook (classic themes, or the
	 * Additional information block) or from the status block (block themes).
	 *
	 * @param int $order_id Order identifier.
	 * @return void
	 */
	public function render_payment_panel( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || '' === (string) $order->get_meta( Cobro_Ya_Orders::META_CHARGE_ID ) ) {
			return;
		}

		if ( isset( self::$rendered_panels[ $order->get_id() ] ) ) {
			return;
		}
		self::$rendered_panels[ $order->get_id() ] = true;

		if ( Cobro_Ya_Plans::is_active( $order ) && ! $order->is_paid() && ! $order->has_status( array( 'cancelled', 'failed', 'refunded' ) ) ) {
			Cobro_Ya_Plans::render_order_panel( $order );
			return;
		}

		$status      = Cobro_Ya_Orders::public_status( $order );
		$method      = (string) $order->get_meta( Cobro_Ya_Orders::META_METHOD );
		$qr_image    = (string) $order->get_meta( Cobro_Ya_Orders::META_QR_IMAGE );
		$status_url  = add_query_arg( 'key', $order->get_order_key(), rest_url( Cobro_Ya_Rest::NAMESPACE_V1 . '/orders/' . $order->get_id() . '/status' ) );
		$offers_qr   = self::METHOD_PUSH === $method && $this->can_switch_to_qr( $order );
		$qr_endpoint = add_query_arg( 'key', $order->get_order_key(), rest_url( Cobro_Ya_Rest::NAMESPACE_V1 . '/orders/' . $order->get_id() . '/qr' ) );
		$qr_url      = $offers_qr ? $qr_endpoint : '';
		$renew_url   = $this->can_switch_to_qr( $order ) ? $qr_endpoint : '';

		$this->enqueue_payment_assets();

		?>
		<section class="cobro-ya-payment" data-status="<?php echo esc_attr( $status ); ?>" data-status-url="<?php echo esc_url( $status_url ); ?>" data-qr-url="<?php echo esc_url( $qr_url ); ?>" data-renew-url="<?php echo esc_url( $renew_url ); ?>" data-expires-at="<?php echo esc_attr( (string) (int) $order->get_meta( Cobro_Ya_Orders::META_EXPIRES_AT ) ); ?>">
			<h2 class="cobro-ya-payment__title"><?php esc_html_e( 'Pay with CoDi®', 'cobro-ya' ); ?></h2>
			<?php if ( 'pending' === $status ) : ?>
				<div class="cobro-ya-payment__pending">
					<?php if ( self::METHOD_QR === $method && '' !== $qr_image ) : ?>
						<img class="cobro-ya-payment__qr" width="260" height="260" src="<?php echo esc_attr( 'data:image/png;base64,' . $qr_image ); ?>" alt="<?php esc_attr_e( 'CoDi QR code', 'cobro-ya' ); ?>">
						<p><?php esc_html_e( 'Open your bank app, choose CoDi and scan this code.', 'cobro-ya' ); ?></p>
					<?php elseif ( self::METHOD_PUSH === $method ) : ?>
						<p><?php esc_html_e( 'We sent a payment request to your phone. Open your bank app and accept it.', 'cobro-ya' ); ?></p>
						<?php if ( $offers_qr ) : ?>
							<p>
								<button type="button" class="button wp-element-button cobro-ya-payment__switch"><?php esc_html_e( 'Didn\'t get it? Show a QR code', 'cobro-ya' ); ?></button>
							</p>
							<p class="cobro-ya-payment__error" role="alert" hidden></p>
						<?php endif; ?>
					<?php else : ?>
						<p><?php esc_html_e( 'We are confirming your payment with pey.', 'cobro-ya' ); ?></p>
					<?php endif; ?>
					<p class="cobro-ya-payment__amount"><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></p>
					<p class="cobro-ya-payment__countdown" hidden></p>
				</div>
			<?php endif; ?>
			<p class="cobro-ya-payment__state" role="status" aria-live="polite"><?php echo esc_html( $this->status_message( $status ) ); ?></p>
			<?php if ( '' !== $renew_url ) : ?>
				<div class="cobro-ya-payment__renew"<?php echo 'expired' === $status ? '' : ' hidden'; ?>>
					<p><button type="button" class="button wp-element-button cobro-ya-payment__renew-button"><?php esc_html_e( 'Generate a new code', 'cobro-ya' ); ?></button></p>
					<p class="cobro-ya-payment__error" role="alert" hidden></p>
				</div>
			<?php endif; ?>
			<?php Cobro_Ya_Plans::render_choices( $order, $this ); ?>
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
				'qrError'   => __( 'We could not create the QR code. Please try again.', 'cobro-ya' ),
			)
		);
	}

	/**
	 * Tells whether a customer waiting for a phone request may get a QR code for the same order instead: the store offers QR codes and the order can still be paid.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public function can_switch_to_qr( WC_Order $order ) {
		return in_array( self::METHOD_QR, $this->get_methods(), true )
			&& in_array( Cobro_Ya_Orders::public_status( $order ), array( 'pending', 'expired' ), true )
			&& ! $order->has_status( array( 'processing', 'completed', 'on-hold', 'cancelled', 'failed', 'refunded' ) );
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
				return __( 'The time to pay ran out.', 'cobro-ya' );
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
		$options = $this->form_fields['methods']['options'];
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
	 * Reads the payment method chosen at checkout (classic form or block checkout payment data). With a single offered method the customer does not choose.
	 *
	 * @return string The method, or an empty string when the choice is not one of the offered methods.
	 */
	private function posted_method() {
		$methods = $this->get_methods();

		if ( 1 === count( $methods ) ) {
			return $methods[0];
		}

		// Nonce checked by WooCommerce before it processes the checkout.
		$posted = isset( $_POST['cobro_ya_method'] ) ? sanitize_key( wp_unslash( $_POST['cobro_ya_method'] ) ) : $methods[0];
		return in_array( $posted, $methods, true ) ? $posted : '';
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
