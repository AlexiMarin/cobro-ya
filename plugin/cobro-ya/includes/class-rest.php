<?php
/**
 * REST endpoints of the plugin.
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

/**
 * Receives signed notifications from the backend and answers the payment page about the order status.
 */
class Cobro_Ya_Rest {

	const NAMESPACE_V1          = 'cobro-ya/v1';
	const SIGNATURE_TOLERANCE   = 300;
	const BACKEND_CHECK_DELAY   = 20;
	const BACKEND_CHECK_SPACING = 15;
	const CHECK_PREFIX          = 'cobro_ya_checked_';

	/**
	 * Registers the REST routes.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/notify',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_notify' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/orders/(?P<id>\d+)/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'handle_order_status' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'key' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/orders/(?P<id>\d+)/qr',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_switch_to_qr' ),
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
	 * Creates a CoDi QR code for an order whose customer did not get the phone request, or whose time to pay ran out. An earlier request stays valid until it expires; a payment of both is recorded and noted on the order.
	 *
	 * @param WP_REST_Request $request Request with the order id and the order key.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_switch_to_qr( WP_REST_Request $request ) {
		$order = self::order_for_customer( $request );

		if ( ! $order ) {
			return new WP_Error( 'cobro_ya_not_found', 'Order not found.', array( 'status' => 404 ) );
		}

		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway  = $gateways[ Cobro_Ya_Orders::GATEWAY_ID ] ?? null;

		$is_push = Cobro_Ya_Gateway::METHOD_PUSH === (string) $order->get_meta( Cobro_Ya_Orders::META_METHOD );
		$expired = 'expired' === Cobro_Ya_Orders::public_status( $order );

		if ( ! $gateway instanceof Cobro_Ya_Gateway || ! ( $is_push || $expired ) || Cobro_Ya_Plans::is_active( $order ) || ! $gateway->can_switch_to_qr( $order ) ) {
			return new WP_Error( 'cobro_ya_not_allowed', 'A QR code is not available for this order.', array( 'status' => 409 ) );
		}

		if ( $expired ) {
			// The webhook of a payment made in the last seconds may still be on its way: ask before charging again.
			$previous = Cobro_Ya_Api_Client::from_settings()->get_charge( (string) $order->get_meta( Cobro_Ya_Orders::META_CHARGE_ID ) );
			$status   = is_wp_error( $previous ) ? null : Cobro_Ya_Orders::apply_charge( $order->get_id(), $previous );

			if ( null !== $status && 'expired' !== $status ) {
				return self::no_store( array( 'status' => $status ) );
			}

			$order = wc_get_order( $order->get_id() );
		}

		$charge = $gateway->start_charge( $order, Cobro_Ya_Gateway::METHOD_QR );

		if ( is_wp_error( $charge ) ) {
			return new WP_Error( 'cobro_ya_charge_failed', $charge->get_error_message(), array( 'status' => 502 ) );
		}

		return self::no_store( array( 'method' => Cobro_Ya_Gateway::METHOD_QR ) );
	}

	/**
	 * Returns the order of the request when it is paid with this gateway and the order key matches, so only its customer can use it.
	 *
	 * @param WP_REST_Request $request Request with the order id and the order key.
	 * @return WC_Order|null
	 */
	private static function order_for_customer( WP_REST_Request $request ) {
		$order = class_exists( 'WooCommerce' ) ? wc_get_order( absint( $request['id'] ) ) : null;

		if (
			! $order instanceof WC_Order
			|| Cobro_Ya_Orders::GATEWAY_ID !== $order->get_payment_method()
			|| ! hash_equals( $order->get_order_key(), (string) $request->get_param( 'key' ) )
		) {
			return null;
		}

		return $order;
	}

	/**
	 * Handles a payment notification from the backend. The body is trusted only after its HMAC signature is verified.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_notify( WP_REST_Request $request ) {
		$is_valid = self::is_valid_signature(
			(string) Cobro_Ya_Settings::get( 'notify_secret' ),
			(string) $request->get_header( 'x_cobro_ya_timestamp' ),
			(string) $request->get_header( 'x_cobro_ya_signature' ),
			$request->get_body()
		);

		if ( ! $is_valid ) {
			return new WP_Error( 'cobro_ya_invalid_signature', 'Invalid signature.', array( 'status' => 401 ) );
		}

		$payload = json_decode( $request->get_body(), true );

		if ( ! is_array( $payload ) || empty( $payload['chargeId'] ) ) {
			return new WP_Error( 'cobro_ya_invalid_payload', 'Invalid payload.', array( 'status' => 400 ) );
		}

		do_action( 'cobro_ya_notification', $payload );

		// A payment from the [cobro_ya] shortcode has no WooCommerce order: its own record is updated.
		if ( Cobro_Ya_Payments::handles( (string) ( $payload['orderId'] ?? '' ) ) ) {
			$status = Cobro_Ya_Payments::apply_notification( $payload );
			return self::no_store(
				null === $status
					? array(
						'handled' => false,
						'reason'  => 'payment_not_found',
					)
					: array(
						'handled' => true,
						'status'  => $status,
					)
			);
		}

		if ( ! class_exists( 'WooCommerce' ) || empty( $payload['orderId'] ) ) {
			return self::no_store( array( 'handled' => false ) );
		}

		$order = Cobro_Ya_Orders::find_by_charge( $payload['orderId'], (string) $payload['chargeId'] );

		if ( ! $order ) {
			return self::no_store(
				array(
					'handled' => false,
					'reason'  => 'order_not_found',
				)
			);
		}

		$status = Cobro_Ya_Orders::apply_charge( $order->get_id(), $payload );

		if ( null === $status ) {
			return new WP_Error( 'cobro_ya_busy', 'Order is being updated, retry later.', array( 'status' => 503 ) );
		}

		return self::no_store(
			array(
				'handled' => true,
				'status'  => $status,
			)
		);
	}

	/**
	 * Returns the status of an order to its payment page. If the notification has not arrived after a few seconds, it asks the backend directly.
	 *
	 * @param WP_REST_Request $request Request with the order id and the order key.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_order_status( WP_REST_Request $request ) {
		$order = self::order_for_customer( $request );

		if ( ! $order ) {
			return new WP_Error( 'cobro_ya_not_found', 'Order not found.', array( 'status' => 404 ) );
		}

		$status = Cobro_Ya_Orders::public_status( $order );

		if ( in_array( $status, array( 'pending', 'expired' ), true ) && self::should_check_backend( $order ) ) {
			$charge = Cobro_Ya_Api_Client::from_settings()->get_charge( (string) $order->get_meta( Cobro_Ya_Orders::META_CHARGE_ID ) );

			if ( ! is_wp_error( $charge ) ) {
				$status = Cobro_Ya_Orders::apply_charge( $order->get_id(), $charge ) ?? $status;
			}
		}

		return self::no_store(
			array(
				'status'      => $status,
				'version'     => Cobro_Ya_Plans::order_version( wc_get_order( $order->get_id() ) ),
				'redirectUrl' => 'paid' === $status ? $order->get_checkout_order_received_url() : null,
			)
		);
	}

	/**
	 * Verifies the signature of a notification: "v1=" followed by the hex HMAC-SHA256 of "{timestamp}.{body}". Several space-separated signatures are accepted so the secret can be rotated.
	 *
	 * @param string $secret    Shared secret issued at registration.
	 * @param string $timestamp Unix time sent by the backend.
	 * @param string $signature Signature header.
	 * @param string $body      Raw request body.
	 * @return bool
	 */
	public static function is_valid_signature( $secret, $timestamp, $signature, $body ) {
		if ( '' === $secret || ! ctype_digit( $timestamp ) || abs( time() - (int) $timestamp ) > self::SIGNATURE_TOLERANCE ) {
			return false;
		}

		$expected = 'v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );

		foreach ( explode( ' ', $signature ) as $candidate ) {
			if ( hash_equals( $expected, trim( $candidate ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Tells whether the order status should be confirmed with the backend: only after the notification is late, and at most once per interval.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function should_check_backend( WC_Order $order ) {
		$created_at = (int) $order->get_meta( Cobro_Ya_Orders::META_CREATED_AT );

		if ( '' === (string) $order->get_meta( Cobro_Ya_Orders::META_CHARGE_ID ) || time() - $created_at < self::BACKEND_CHECK_DELAY ) {
			return false;
		}

		$key = self::CHECK_PREFIX . $order->get_id();

		if ( false !== get_transient( $key ) ) {
			return false;
		}

		set_transient( $key, 1, self::BACKEND_CHECK_SPACING );
		return true;
	}

	/**
	 * Wraps data in a response that page caches and browsers must not store.
	 *
	 * @param array $data Response data.
	 * @return WP_REST_Response
	 */
	public static function no_store( array $data ) {
		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}
}
