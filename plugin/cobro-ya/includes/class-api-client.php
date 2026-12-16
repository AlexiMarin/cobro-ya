<?php
/**
 * HTTP client for the Cobro Ya backend.
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the Cobro Ya backend (API Gateway + Lambda). The pey API key never travels through this client after registration.
 */
class Cobro_Ya_Api_Client {

	/**
	 * Seconds to wait for the backend before giving up.
	 */
	const TIMEOUT = 15;

	/**
	 * Backend base URL without a trailing slash.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * Store credential issued by the backend at registration.
	 *
	 * @var string
	 */
	private $site_token;

	/**
	 * Creates a client for the given backend.
	 *
	 * @param string $base_url   Backend base URL.
	 * @param string $site_token Store credential, empty before registration.
	 */
	public function __construct( $base_url, $site_token = '' ) {
		$this->base_url   = untrailingslashit( (string) $base_url );
		$this->site_token = (string) $site_token;
	}

	/**
	 * Creates a client using the stored settings.
	 *
	 * @return self
	 */
	public static function from_settings() {
		return new self( Cobro_Ya_Settings::api_url(), (string) Cobro_Ya_Settings::get( 'site_token' ) );
	}

	/**
	 * Registers this store. The backend validates the pey API key against pey and stores it encrypted.
	 *
	 * @param string $pey_api_key Live pey API key of the store.
	 * @param string $site_url    Public URL of the store.
	 * @param string $notify_url  REST URL that receives payment notifications.
	 * @return array|WP_Error Array with merchantId, siteToken, notifySecret and webhookUrl.
	 */
	public function register_merchant( $pey_api_key, $site_url, $notify_url ) {
		return $this->request(
			'POST',
			'/v1/merchants',
			array(
				'peyApiKey' => $pey_api_key,
				'siteUrl'   => $site_url,
				'notifyUrl' => $notify_url,
			)
		);
	}

	/**
	 * Returns the registration status of this store.
	 *
	 * @return array|WP_Error
	 */
	public function get_merchant() {
		return $this->request( 'GET', '/v1/merchants/me' );
	}

	/**
	 * Updates the registration of this store.
	 *
	 * @param array $fields Any of peyApiKey, webhookSecret, notifyUrl, siteUrl, bankAccountId.
	 * @return array|WP_Error
	 */
	public function update_merchant( array $fields ) {
		return $this->request( 'PUT', '/v1/merchants/me', $fields );
	}

	/**
	 * Creates a CoDi charge (QR, push notification or payment link).
	 *
	 * @param array  $charge          Charge fields: orderId, method, amount, currency, concept, numRef, expiration and, depending on the method, phoneNumber, successUrl and backUrl.
	 * @param string $idempotency_key Key that makes retries of the same attempt return the same charge.
	 * @return array|WP_Error Array with chargeId, method, status, expiresAt and qrImage, qrString or paymentUrl.
	 */
	public function create_charge( array $charge, $idempotency_key ) {
		return $this->request( 'POST', '/v1/charges', $charge, array( 'Idempotency-Key' => $idempotency_key ) );
	}

	/**
	 * Returns the current state of a charge.
	 *
	 * @param string $charge_id Charge identifier issued by the backend.
	 * @return array|WP_Error
	 */
	public function get_charge( $charge_id ) {
		return $this->request( 'GET', '/v1/charges/' . rawurlencode( $charge_id ) );
	}

	/**
	 * Returns the payer account of each payment of a charge, which the backend reads from pey and does not store.
	 *
	 * @param string $charge_id Charge identifier issued by the backend.
	 * @return array|WP_Error Array with payments: transactionId, amount, clabe, bankCode and trackingKey.
	 */
	public function get_refund_info( $charge_id ) {
		return $this->request( 'GET', '/v1/charges/' . rawurlencode( $charge_id ) . '/refund-info' );
	}

	/**
	 * Lists the pey transactions of this store, newest first.
	 *
	 * @param string $next_token Pagination token from a previous page.
	 * @return array|WP_Error Array with items and nextToken.
	 */
	public function list_transactions( $next_token = '' ) {
		$path = '/v1/transactions';
		if ( '' !== $next_token ) {
			$path = add_query_arg( 'nextToken', rawurlencode( $next_token ), $path );
		}
		return $this->request( 'GET', $path );
	}

	/**
	 * Sends a JSON request and decodes the JSON response.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path relative to the base URL.
	 * @param array|null $body    JSON body, if any.
	 * @param array      $headers Extra headers.
	 * @return array|WP_Error Decoded body on 2xx, WP_Error otherwise.
	 */
	private function request( $method, $path, $body = null, array $headers = array() ) {
		if ( '' === $this->base_url ) {
			return new WP_Error( 'cobro_ya_not_configured', __( 'The Cobro Ya backend URL is not configured.', 'cobro-ya' ) );
		}

		$headers = array_merge(
			array(
				'Accept'     => 'application/json',
				'User-Agent' => 'CobroYa/' . COBRO_YA_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
			),
			$headers
		);

		if ( '' !== $this->site_token ) {
			$headers['Authorization'] = 'Bearer ' . $this->site_token;
		}

		$args = array(
			'method'  => $method,
			'timeout' => self::TIMEOUT,
			'headers' => $headers,
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->base_url . $path, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'cobro_ya_unreachable',
				__( 'Could not reach the Cobro Ya backend. Please try again in a moment.', 'cobro-ya' ),
				array( 'reason' => $response->get_error_message() )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status < 200 || $status >= 300 ) {
			$error = is_array( $data ) && isset( $data['error'] ) && is_array( $data['error'] ) ? $data['error'] : array();

			return new WP_Error(
				'cobro_ya_http_' . $status,
				isset( $error['message'] )
					? (string) $error['message']
					: sprintf( __( 'The Cobro Ya backend answered with HTTP %d.', 'cobro-ya' ), $status ),
				array(
					'status' => $status,
					'code'   => isset( $error['code'] ) ? (string) $error['code'] : '',
				)
			);
		}

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'cobro_ya_invalid_response', __( 'The Cobro Ya backend sent an invalid response.', 'cobro-ya' ) );
		}

		return $data;
	}
}
