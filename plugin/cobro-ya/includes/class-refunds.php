<?php
/**
 * Guided refunds: pey has no refunds API, so the store sends a SPEI transfer and records it here.
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shows the account each CoDi payment came from and records the transfer as a WooCommerce refund. It never moves money,
 * and the payer's account is read from pey when asked and never stored in WordPress.
 */
class Cobro_Ya_Refunds {

	const META_REFUNDS = '_cobro_ya_refunds';
	const NONCE        = 'cobro_ya_refund_';

	/**
	 * Banks by the last three digits of the Banxico key, which are also the first three of the CLABE.
	 */
	const BANKS = array(
		'002' => 'Banamex',
		'012' => 'BBVA México',
		'014' => 'Santander',
		'021' => 'HSBC',
		'030' => 'BanBajío',
		'036' => 'Inbursa',
		'044' => 'Scotiabank',
		'058' => 'Banregio',
		'062' => 'Afirme',
		'072' => 'Banorte',
		'127' => 'Banco Azteca',
		'137' => 'BanCoppel',
		'638' => 'Nu México',
		'646' => 'STP',
		'722' => 'Mercado Pago',
	);

	/**
	 * Registers the admin requests and the script.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'wp_ajax_cobro_ya_refund_info', array( __CLASS__, 'ajax_info' ) );
		add_action( 'wp_ajax_cobro_ya_refund_record', array( __CLASS__, 'ajax_record' ) );
	}

	/**
	 * Returns the refunds recorded on an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array[] Each with cents, excess (cents above the order total), tracking and date.
	 */
	private static function records( WC_Order $order ) {
		$records = $order->get_meta( self::META_REFUNDS );
		return is_array( $records ) ? $records : array();
	}

	/**
	 * Returns the cents already refunded with the guide.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	public static function total_cents( WC_Order $order ) {
		return (int) array_sum( array_column( self::records( $order ), 'cents' ) );
	}

	/**
	 * Returns the cents received by CoDi and not refunded yet.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	private static function refundable_cents( WC_Order $order ) {
		return max( 0, Cobro_Ya_Plans::cents( Cobro_Ya_Orders::total_received( $order ) ) - self::total_cents( $order ) );
	}

	/**
	 * Prints the refund guide inside the CoDi box of the order.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function render_section( WC_Order $order ) {
		$refundable = self::refundable_cents( $order );
		$currency   = array( 'currency' => $order->get_currency() );

		foreach ( self::records( $order ) as $record ) {
			?>
			<p><?php echo wp_kses_post( sprintf( __( 'Refunded %1$s · SPEI %2$s', 'cobro-ya' ), wc_price( $record['cents'] / 100, $currency ), '<code>' . esc_html( $record['tracking'] ) . '</code>' ) ); ?></p>
			<?php
		}

		if ( $refundable <= 0 || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		wp_enqueue_script( 'cobro-ya-admin', COBRO_YA_URL . 'assets/js/admin.js', array(), COBRO_YA_VERSION, true );
		wp_enqueue_script( 'cobro-ya-refund', COBRO_YA_URL . 'assets/js/refund.js', array( 'cobro-ya-admin' ), COBRO_YA_VERSION, true );
		wp_localize_script(
			'cobro-ya-refund',
			'cobroYaRefund',
			array(
				'url'     => admin_url( 'admin-ajax.php' ),
				'error'   => __( 'Something went wrong. Please try again.', 'cobro-ya' ),
				'confirm' => __( 'Did you already send the transfer from your bank? This only records it.', 'cobro-ya' ),
				'copy'    => __( 'Copy', 'cobro-ya' ),
				'copied'  => __( 'Copied', 'cobro-ya' ),
				'noClabe' => __( 'pey did not send the account of this payment. Ask the customer for their CLABE.', 'cobro-ya' ),
				'labels'  => array(
					'amount'      => __( 'Amount', 'cobro-ya' ),
					'bank'        => __( 'Bank', 'cobro-ya' ),
					'clabe'       => __( 'CLABE', 'cobro-ya' ),
					'trackingKey' => __( 'Tracking key of the payment', 'cobro-ya' ),
				),
			)
		);
		?>
		<div class="cobro-ya-refund" data-order="<?php echo esc_attr( (string) $order->get_id() ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE . $order->get_id() ) ); ?>">
			<p class="cobro-ya-order-box-heading"><strong><?php esc_html_e( 'Refund with CoDi', 'cobro-ya' ); ?></strong></p>
			<p><button type="button" class="button cobro-ya-refund__start"><?php esc_html_e( 'See how to refund', 'cobro-ya' ); ?></button></p>
			<div class="cobro-ya-refund__guide" hidden>
				<p><?php esc_html_e( '1. Send a SPEI transfer from your bank to the account that paid:', 'cobro-ya' ); ?></p>
				<div class="cobro-ya-refund__payments"></div>
				<p class="description"><?php esc_html_e( 'pey does not share the name of the account holder. Confirm it with the customer before you send the money.', 'cobro-ya' ); ?></p>
				<p><?php esc_html_e( '2. Record the transfer:', 'cobro-ya' ); ?></p>
				<p>
					<label><?php esc_html_e( 'Amount refunded', 'cobro-ya' ); ?>
						<input type="number" class="widefat cobro-ya-refund__amount" min="0.01" step="0.01" max="<?php echo esc_attr( number_format( $refundable / 100, 2, '.', '' ) ); ?>" value="<?php echo esc_attr( number_format( $refundable / 100, 2, '.', '' ) ); ?>">
					</label>
				</p>
				<p>
					<label><?php esc_html_e( 'Tracking key of your SPEI transfer', 'cobro-ya' ); ?>
						<input type="text" class="widefat cobro-ya-refund__tracking" maxlength="30" autocomplete="off">
					</label>
				</p>
				<p><button type="button" class="button button-primary cobro-ya-refund__record"><?php esc_html_e( 'Record refund', 'cobro-ya' ); ?></button></p>
			</div>
			<p class="cobro-ya-refund__error" role="alert" hidden></p>
		</div>
		<?php
	}

	/**
	 * Checks the nonce and the permission of an admin request and returns its order, or answers with an error.
	 *
	 * @return WC_Order
	 */
	private static function authorized_order() {
		$order_id = isset( $_POST['order'] ) ? absint( $_POST['order'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below; the nonce depends on the order.
		check_ajax_referer( self::NONCE . $order_id, 'nonce' );

		$order = current_user_can( 'edit_shop_orders' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order || Cobro_Ya_Orders::GATEWAY_ID !== $order->get_payment_method() ) {
			wp_send_json_error( array( 'message' => __( 'You cannot refund this order.', 'cobro-ya' ) ), 403 );
		}
		return $order;
	}

	/**
	 * Returns the account of each payment of the order.
	 *
	 * @return void
	 */
	public static function ajax_info() {
		$order    = self::authorized_order();
		$client   = Cobro_Ya_Api_Client::from_settings();
		$payments = array();

		foreach ( array_keys( Cobro_Ya_Orders::paid_by_charge( $order ) ) as $charge_id ) {
			$info = $client->get_refund_info( (string) $charge_id );
			if ( is_wp_error( $info ) ) {
				wp_send_json_error( array( 'message' => $info->get_error_message() ), 502 );
			}
			foreach ( (array) ( $info['payments'] ?? array() ) as $payment ) {
				$bank_code  = (string) ( $payment['bankCode'] ?? '' );
				$payments[] = array(
					'amount'      => number_format( (float) ( $payment['amount'] ?? 0 ), 2, '.', '' ),
					'clabe'       => (string) ( $payment['clabe'] ?? '' ),
					'bank'        => self::BANKS[ substr( $bank_code, -3 ) ] ?? $bank_code,
					'trackingKey' => (string) ( $payment['trackingKey'] ?? '' ),
				);
			}
		}

		nocache_headers();
		wp_send_json_success( array( 'payments' => $payments ) );
	}

	/**
	 * Records a transfer the store already sent. Money received above the order total is refunded first and only leaves
	 * a note, because WooCommerce cannot refund more than the total of the order.
	 *
	 * @return void
	 */
	public static function ajax_record() {
		$order = self::authorized_order();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in authorized_order().
		$amount   = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '';
		$tracking = isset( $_POST['tracking'] ) ? sanitize_text_field( wp_unslash( $_POST['tracking'] ) ) : '';
		// phpcs:enable
		$cents = is_numeric( $amount ) ? Cobro_Ya_Plans::cents( $amount ) : 0;

		if ( ! preg_match( '/^[A-Za-z0-9\-]{1,30}$/', $tracking ) ) {
			wp_send_json_error( array( 'message' => __( 'Enter the tracking key of your SPEI transfer.', 'cobro-ya' ) ), 400 );
		}

		$result = Cobro_Ya_Orders::with_lock(
			$order->get_id(),
			static function ( WC_Order $order ) use ( $cents, $tracking ) {
				return self::record( $order, $cents, $tracking );
			}
		);

		if ( null === $result ) {
			wp_send_json_error( array( 'message' => __( 'The order is being updated. Try again in a moment.', 'cobro-ya' ) ), 503 );
		}
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		wp_send_json_success();
	}

	/**
	 * Records a refund on an order.
	 *
	 * @param WC_Order $order    Order, locked.
	 * @param int      $cents    Cents refunded.
	 * @param string   $tracking Tracking key of the transfer.
	 * @return true|WP_Error
	 */
	public static function record( WC_Order $order, $cents, $tracking ) {
		$records = self::records( $order );

		if ( in_array( $tracking, array_column( $records, 'tracking' ), true ) ) {
			return new WP_Error( 'cobro_ya_repeated', __( 'A refund with this tracking key was already recorded.', 'cobro-ya' ) );
		}
		if ( $cents <= 0 || $cents > self::refundable_cents( $order ) ) {
			return new WP_Error( 'cobro_ya_amount', __( 'The amount must not be greater than what is left to refund.', 'cobro-ya' ) );
		}

		$received    = Cobro_Ya_Plans::cents( Cobro_Ya_Orders::total_received( $order ) );
		$excess_left = max( 0, $received - Cobro_Ya_Plans::cents( $order->get_total() ) - (int) array_sum( array_column( $records, 'excess' ) ) );
		$excess      = min( $excess_left, $cents );
		$from_order  = $cents - $excess;

		if ( $from_order > 0 ) {
			$refund = wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => number_format( $from_order / 100, 2, '.', '' ),
					'reason'         => sprintf( __( 'SPEI transfer %s', 'cobro-ya' ), $tracking ),
					'refund_payment' => false,
					'restock_items'  => false,
				)
			);
			if ( is_wp_error( $refund ) ) {
				return $refund;
			}
		}

		// wc_create_refund may have changed the status of the order: continue with its current version.
		$order     = wc_get_order( $order->get_id() );
		$records[] = array(
			'cents'    => $cents,
			'excess'   => $excess,
			'tracking' => $tracking,
			'date'     => time(),
		);
		$order->update_meta_data( self::META_REFUNDS, $records );
		$order->add_order_note(
			sprintf(
				__( 'Refund of %1$s recorded. SPEI transfer %2$s, sent by the store from its bank.', 'cobro-ya' ),
				wc_price( $cents / 100, array( 'currency' => $order->get_currency() ) ),
				$tracking
			),
			0,
			true
		);
		$order->save();
		return true;
	}
}
