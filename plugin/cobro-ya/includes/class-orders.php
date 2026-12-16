<?php
/**
 * WooCommerce order state for CoDi charges.
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

/**
 * Links orders to backend charges and applies charge updates to orders exactly once.
 */
class Cobro_Ya_Orders {

	const GATEWAY_ID       = 'cobro_ya';
	const META_CHARGE_IDS  = '_cobro_ya_charge_ids';
	const META_CHARGE_ID   = '_cobro_ya_charge_id';
	const META_METHOD      = '_cobro_ya_method';
	const META_QR_IMAGE    = '_cobro_ya_qr_image';
	const META_PAYMENT_URL = '_cobro_ya_payment_url';
	const META_EXPIRES_AT  = '_cobro_ya_expires_at';
	const META_CREATED_AT  = '_cobro_ya_created_at';
	const META_ATTEMPT     = '_cobro_ya_attempt';
	const META_PAYMENTS    = '_cobro_ya_payments';
	const META_CHARGE_PAID = '_cobro_ya_charge_paid';
	const META_CLOSED      = '_cobro_ya_closed_charges';
	const LOCK_PREFIX      = 'cobro_ya_lock_';
	const LOCK_TTL         = 30;
	const AMOUNT_TOLERANCE = 0.009;

	/**
	 * Stores a newly created charge on its order. Earlier charges stay valid, because a CoDi QR can be paid until it expires.
	 *
	 * @param WC_Order $order   Order being paid.
	 * @param array    $charge  Charge returned by the backend.
	 * @param int      $attempt Attempt number used in the idempotency key.
	 * @return void
	 */
	public static function remember_charge( WC_Order $order, array $charge, $attempt ) {
		$charge_id  = (string) $charge['chargeId'];
		$charge_ids = self::charge_ids( $order );

		if ( ! in_array( $charge_id, $charge_ids, true ) ) {
			$charge_ids[] = $charge_id;
		}

		$order->update_meta_data( self::META_CHARGE_IDS, $charge_ids );
		$order->update_meta_data( self::META_CHARGE_ID, $charge_id );
		$order->update_meta_data( self::META_METHOD, sanitize_key( (string) ( $charge['method'] ?? '' ) ) );
		$order->update_meta_data( self::META_EXPIRES_AT, absint( $charge['expiresAt'] ?? 0 ) );
		$order->update_meta_data( self::META_CREATED_AT, time() );
		$order->update_meta_data( self::META_ATTEMPT, (int) $attempt );

		if ( ! empty( $charge['qrImage'] ) && is_string( $charge['qrImage'] ) && preg_match( '/^[A-Za-z0-9+\/=]+$/', $charge['qrImage'] ) ) {
			$order->update_meta_data( self::META_QR_IMAGE, $charge['qrImage'] );
		} else {
			$order->delete_meta_data( self::META_QR_IMAGE );
		}

		if ( ! empty( $charge['paymentUrl'] ) && is_string( $charge['paymentUrl'] ) ) {
			$order->update_meta_data( self::META_PAYMENT_URL, esc_url_raw( $charge['paymentUrl'] ) );
		}

		$order->save();
	}

	/**
	 * Returns every charge identifier created for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	public static function charge_ids( WC_Order $order ) {
		$charge_ids = $order->get_meta( self::META_CHARGE_IDS );
		return is_array( $charge_ids ) ? array_map( 'strval', $charge_ids ) : array();
	}

	/**
	 * Finds the order a charge belongs to.
	 *
	 * @param int|string $order_id  Order identifier.
	 * @param string     $charge_id Charge identifier.
	 * @return WC_Order|null
	 */
	public static function find_by_charge( $order_id, $charge_id ) {
		$order = wc_get_order( absint( $order_id ) );

		if ( ! $order instanceof WC_Order || self::GATEWAY_ID !== $order->get_payment_method() ) {
			return null;
		}

		return in_array( (string) $charge_id, self::charge_ids( $order ), true ) ? $order : null;
	}

	/**
	 * Applies a charge update to its order while holding a per-order lock, so a notification and a status check that arrive together are applied once.
	 *
	 * @param int   $order_id Order identifier.
	 * @param array $charge   Charge state from a notification or from the backend.
	 * @return string|null Public status of the order after the update, or null when another request holds the lock and the update must be retried.
	 */
	public static function apply_charge( $order_id, array $charge ) {
		$order_id = absint( $order_id );

		if ( ! self::acquire_lock( $order_id ) ) {
			return null;
		}

		try {
			$order = wc_get_order( $order_id );

			if ( ! $order instanceof WC_Order ) {
				return 'pending';
			}

			$status = strtolower( (string) ( $charge['status'] ?? '' ) );

			if ( 'paid' === $status || 'partial' === $status ) {
				self::record_payment( $order, $charge );
			} elseif ( 'expired' === $status ) {
				self::cancel_expired( $order, (string) ( $charge['chargeId'] ?? '' ) );
			}

			return self::public_status( $order );
		} finally {
			self::release_lock( $order_id );
		}
	}

	/**
	 * Runs a change on a freshly loaded order while holding its lock, waiting about a second for another request to finish.
	 *
	 * @param int      $order_id Order identifier.
	 * @param callable $change   Receives the order and returns the result.
	 * @return mixed|null Result of the change, or null when the lock could not be taken or the order does not exist.
	 */
	public static function with_lock( $order_id, callable $change ) {
		$order_id = absint( $order_id );
		$tries    = 5;

		while ( ! self::acquire_lock( $order_id ) ) {
			if ( --$tries <= 0 ) {
				return null;
			}
			usleep( 250000 );
		}

		try {
			$order = wc_get_order( $order_id );
			return $order instanceof WC_Order ? $change( $order ) : null;
		} finally {
			self::release_lock( $order_id );
		}
	}

	/**
	 * Links one more charge to an order without making it the main charge of its payment page.
	 *
	 * @param WC_Order $order     Order. The caller saves it.
	 * @param string   $charge_id Charge identifier.
	 * @return void
	 */
	public static function link_charge( WC_Order $order, $charge_id ) {
		$charge_ids   = self::charge_ids( $order );
		$charge_ids[] = (string) $charge_id;
		$order->update_meta_data( self::META_CHARGE_IDS, array_values( array_unique( $charge_ids ) ) );
	}

	/**
	 * Returns how much each charge of an order has received, keyed by charge identifier.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, float>
	 */
	public static function paid_by_charge( WC_Order $order ) {
		$paid = $order->get_meta( self::META_CHARGE_PAID );

		if ( is_array( $paid ) ) {
			return $paid;
		}

		// Orders with payments recorded before version 0.4.0 only know the total: it belongs to their latest charge.
		$total     = self::total_received( $order );
		$charge_id = (string) $order->get_meta( self::META_CHARGE_ID );
		return $total > 0 && '' !== $charge_id ? array( $charge_id => $total ) : array();
	}

	/**
	 * Returns the total received by CoDi for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return float
	 */
	public static function total_received( WC_Order $order ) {
		return round( array_sum( self::payments( $order ) ), 2 );
	}

	/**
	 * Returns the status the payment page shows: paid, partial, expired, cancelled or pending.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function public_status( WC_Order $order ) {
		if ( $order->is_paid() ) {
			return 'paid';
		}

		if ( $order->has_status( array( 'cancelled', 'failed', 'refunded' ) ) ) {
			return 'cancelled';
		}

		if ( $order->has_status( 'on-hold' ) && array() !== self::payments( $order ) ) {
			return 'partial';
		}

		$expires_at = (int) $order->get_meta( self::META_EXPIRES_AT );

		if ( $expires_at > 0 && $expires_at < time() ) {
			return 'expired';
		}

		return 'pending';
	}

	/**
	 * Records one pey transaction on the order and completes the payment when the order total is covered.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $charge Charge state.
	 * @return void
	 */
	private static function record_payment( WC_Order $order, array $charge ) {
		$transaction_id = sanitize_text_field( (string) ( $charge['transactionId'] ?? '' ) );
		$charge_id      = sanitize_text_field( (string) ( $charge['chargeId'] ?? '' ) );
		$charge_total   = round( (float) ( $charge['paidAmount'] ?? $charge['amount'] ?? 0 ), 2 );
		$payment_key    = '' !== $transaction_id ? $transaction_id : 'charge:' . $charge_id;
		$paid_by_charge = self::paid_by_charge( $order );
		// The backend reports everything the charge has received, so only the difference is new.
		$paid_amount = round( $charge_total - (float) ( $paid_by_charge[ $charge_id ] ?? 0 ), 2 );
		$payments    = self::payments( $order );

		if ( isset( $payments[ $payment_key ] ) || $paid_amount <= 0 ) {
			return;
		}

		$payments[ $payment_key ] = $paid_amount;
		$order->update_meta_data( self::META_PAYMENTS, $payments );
		$paid_by_charge[ $charge_id ] = $charge_total;
		$order->update_meta_data( self::META_CHARGE_PAID, $paid_by_charge );

		$amount_text = wc_price( $paid_amount, array( 'currency' => $order->get_currency() ) );

		if ( $order->is_paid() ) {
			$order->add_order_note(
				sprintf(
					__( 'Extra CoDi payment of %1$s received (pey transaction %2$s). The order was already paid: refund the difference to the customer manually.', 'cobro-ya' ),
					$amount_text,
					$transaction_id
				)
			);
			$order->save();
			return;
		}

		$total_paid = array_sum( $payments );

		if ( $total_paid + self::AMOUNT_TOLERANCE >= (float) $order->get_total() ) {
			$order->add_order_note(
				sprintf(
					__( 'CoDi payment of %1$s received (pey transaction %2$s).', 'cobro-ya' ),
					$amount_text,
					$transaction_id
				)
			);
			$order->delete_meta_data( self::META_QR_IMAGE );
			$order->payment_complete( $transaction_id );
			return;
		}

		$note = sprintf(
			Cobro_Ya_Plans::is_active( $order )
				? __( 'CoDi payment in parts: %1$s received of %2$s (pey transaction %3$s). The order completes when the rest is paid.', 'cobro-ya' )
				: __( 'Partial CoDi payment: %1$s received of %2$s (pey transaction %3$s). Collect the difference or refund the customer manually.', 'cobro-ya' ),
			wc_price( $total_paid, array( 'currency' => $order->get_currency() ) ),
			wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ),
			$transaction_id
		);

		if ( $order->has_status( 'on-hold' ) ) {
			$order->add_order_note( $note );
			$order->save();
			return;
		}

		$order->update_status( 'on-hold', $note );
	}

	/**
	 * Cancels an order whose latest charge expired unpaid, so WooCommerce puts its items back in stock. An order
	 * that is paid, on hold or has a newer charge (the customer generated a new code) is left as it is.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge the backend closed as expired.
	 * @return void
	 */
	private static function cancel_expired( WC_Order $order, $charge_id ) {
		if ( Cobro_Ya_Plans::was_used( $order ) ) {
			if ( ! self::all_charges_closed( $order, $charge_id ) ) {
				return;
			}
			self::cancel_unpaid( $order );
			return;
		}

		$expires_at = (int) $order->get_meta( self::META_EXPIRES_AT );

		if (
			$order->is_paid()
			|| ! $order->has_status( 'pending' )
			|| '' === $charge_id
			|| (string) $order->get_meta( self::META_CHARGE_ID ) !== $charge_id
			|| $expires_at <= 0
			|| $expires_at > time()
		) {
			return;
		}

		self::cancel_unpaid( $order );
	}

	/**
	 * Marks a charge of an order paid in parts as closed and tells whether none of its charges can be paid any more.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge the backend closed as expired.
	 * @return bool True when the order is still unpaid and every charge was closed.
	 */
	private static function all_charges_closed( WC_Order $order, $charge_id ) {
		$closed   = $order->get_meta( self::META_CLOSED );
		$closed   = is_array( $closed ) ? $closed : array();
		$closed[] = (string) $charge_id;
		$order->update_meta_data( self::META_CLOSED, array_values( array_unique( $closed ) ) );
		$order->save();

		return $order->has_status( 'pending' )
			&& array() === self::payments( $order )
			&& array() === array_diff( self::charge_ids( $order ), $closed );
	}

	/**
	 * Cancels an unpaid order, unless the store opted out with a filter.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private static function cancel_unpaid( WC_Order $order ) {
		/**
		 * Filters whether Cobro Ya cancels an order whose CoDi payment time ran out without a payment.
		 *
		 * @param bool     $cancel True to cancel the order.
		 * @param WC_Order $order  Order.
		 */
		if ( ! apply_filters( 'cobro_ya_cancel_expired_order', true, $order ) ) {
			return;
		}

		$order->delete_meta_data( self::META_QR_IMAGE );
		$order->update_status( 'cancelled', __( 'Cancelled: the time to pay with CoDi ran out without a payment.', 'cobro-ya' ) );
	}

	/**
	 * Returns the pey transactions already recorded on an order, keyed by transaction identifier.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, float>
	 */
	private static function payments( WC_Order $order ) {
		$payments = $order->get_meta( self::META_PAYMENTS );
		return is_array( $payments ) ? $payments : array();
	}

	/**
	 * Takes the per-order lock. Option names are unique, so add_option is atomic across PHP processes.
	 *
	 * @param int $order_id Order identifier.
	 * @return bool True when the lock was taken.
	 */
	private static function acquire_lock( $order_id ) {
		$name = self::LOCK_PREFIX . $order_id;

		if ( add_option( $name, time(), '', false ) ) {
			return true;
		}

		$locked_at = (int) get_option( $name );

		if ( $locked_at > 0 && $locked_at < time() - self::LOCK_TTL ) {
			delete_option( $name );
			return add_option( $name, time(), '', false );
		}

		return false;
	}

	/**
	 * Releases the per-order lock.
	 *
	 * @param int $order_id Order identifier.
	 * @return void
	 */
	private static function release_lock( $order_id ) {
		delete_option( self::LOCK_PREFIX . $order_id );
	}
}
