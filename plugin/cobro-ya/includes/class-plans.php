<?php
/**
 * Orders paid in parts: split among several people, or a deposit now and the rest later.
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

/**
 * Each part has its own page, protected by its own key, so a customer can share it without showing the order.
 * The customer chooses the plan on the payment page; the order completes when its total is covered.
 */
class Cobro_Ya_Plans {

	const META_PLAN     = '_cobro_ya_plan';
	const TYPE_SPLIT    = 'split';
	const TYPE_DEPOSIT  = 'deposit';
	const TYPE_FULL     = 'full';
	const MIN_PEOPLE    = 2;
	const MAX_PEOPLE    = 50;
	const QUERY_PART    = 'cobro_ya_part';
	const CHECK_PREFIX  = 'cobro_ya_part_checked_';
	const LATE_WINDOW   = 900;
	const IDEM_WINDOW   = 300;
	const PART_READY    = 'ready';
	const PART_PENDING  = 'pending';
	const PART_PAID     = 'paid';
	const PART_LOCKED   = 'locked';
	const PART_CLOSED   = 'closed';
	const OPEN_STATUSES = array( 'pending', 'on-hold' );

	/**
	 * Registers the part page, its REST routes and the links in the customer's email.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render_part_page' ), 0 );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'render_email_links' ), 10, 3 );
	}

	/**
	 * Registers the REST routes.
	 *
	 * @return void
	 */
	public static function register_routes() {
		$key = array(
			'required' => true,
			'type'     => 'string',
		);

		register_rest_route(
			Cobro_Ya_Rest::NAMESPACE_V1,
			'/orders/(?P<id>\d+)/plan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_choose' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'key'    => $key,
					'type'   => array(
						'required' => true,
						'type'     => 'string',
						'enum'     => array( self::TYPE_SPLIT, self::TYPE_DEPOSIT, self::TYPE_FULL ),
					),
					'people' => array( 'type' => 'integer' ),
				),
			)
		);

		register_rest_route(
			Cobro_Ya_Rest::NAMESPACE_V1,
			'/parts/(?P<id>\d+)/(?P<part>\d+)/charge',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle_charge' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'key'    => $key,
					'method' => array(
						'required' => true,
						'type'     => 'string',
						'enum'     => array( 'qr', 'link' ),
					),
				),
			)
		);

		register_rest_route(
			Cobro_Ya_Rest::NAMESPACE_V1,
			'/parts/(?P<id>\d+)/(?P<part>\d+)/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'handle_status' ),
				'permission_callback' => '__return_true',
				'args'                => array( 'key' => $key ),
			)
		);
	}

	/**
	 * Returns the plan of an order, or null when it is paid in one go.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null Array with type and parts.
	 */
	public static function get( WC_Order $order ) {
		$plan = $order->get_meta( self::META_PLAN );
		return is_array( $plan ) && ! empty( $plan['parts'] ) ? $plan : null;
	}

	/**
	 * Tells whether an order is being paid in parts.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_active( WC_Order $order ) {
		return null !== self::get( $order );
	}

	/**
	 * Tells whether the customer ever chose to pay in parts, even if they went back to a single payment.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function was_used( WC_Order $order ) {
		return is_array( $order->get_meta( self::META_PLAN ) );
	}

	/**
	 * Splits a total in cents. A split gives the leftover cents to the first people; a deposit is rounded up.
	 *
	 * @param int    $total  Total in cents.
	 * @param string $type   split or deposit.
	 * @param int    $number People of the split, or percentage of the deposit.
	 * @return int[] Cents of each part, or an empty array when the total is too small to divide.
	 */
	public static function amounts( $total, $type, $number ) {
		if ( self::TYPE_DEPOSIT === $type ) {
			$deposit = (int) ceil( $total * $number / 100 );
			return $deposit > 0 && $deposit < $total ? array( $deposit, $total - $deposit ) : array();
		}

		if ( $number < 1 || $total < $number ) {
			return array();
		}

		$base  = intdiv( $total, $number );
		$extra = $total % $number;
		$parts = array();
		for ( $i = 0; $i < $number; $i++ ) {
			$parts[] = $base + ( $i < $extra ? 1 : 0 );
		}
		return $parts;
	}

	/**
	 * Returns among how many people a total can be split: at least one cent each, up to MAX_PEOPLE.
	 *
	 * @param int $total Total in cents.
	 * @return int
	 */
	private static function max_people( $total ) {
		return min( self::MAX_PEOPLE, $total );
	}

	/**
	 * Returns the CoDi gateway.
	 *
	 * @return Cobro_Ya_Gateway|null
	 */
	private static function gateway() {
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway  = $gateways[ Cobro_Ya_Orders::GATEWAY_ID ] ?? null;
		return $gateway instanceof Cobro_Ya_Gateway ? $gateway : null;
	}

	/**
	 * Returns the deposit percentage of the store, 0 when deposits are off.
	 *
	 * @param Cobro_Ya_Gateway $gateway Gateway.
	 * @return int
	 */
	private static function deposit_percent( Cobro_Ya_Gateway $gateway ) {
		return min( 99, absint( $gateway->get_option( 'deposit', 0 ) ) );
	}

	/**
	 * Tells whether the customer may still choose how to divide the payment: nothing was paid yet.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function can_choose( WC_Order $order ) {
		return $order->has_status( 'pending' ) && Cobro_Ya_Orders::total_received( $order ) <= 0;
	}

	/**
	 * Tells whether the order still accepts payments of its parts.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private static function accepts_payments( WC_Order $order ) {
		return $order->has_status( self::OPEN_STATUSES )
			&& Cobro_Ya_Refunds::total_cents( $order ) <= 0
			&& self::order_remaining( $order ) > 0;
	}

	/**
	 * Returns the cents the order still needs.
	 *
	 * @param WC_Order $order Order.
	 * @return int
	 */
	private static function order_remaining( WC_Order $order ) {
		return max( 0, self::cents( $order->get_total() ) - self::cents( Cobro_Ya_Orders::total_received( $order ) ) );
	}

	/**
	 * Converts an amount to cents.
	 *
	 * @param float|string $amount Amount.
	 * @return int
	 */
	public static function cents( $amount ) {
		return (int) round( (float) $amount * 100 );
	}

	/**
	 * Returns the cents a part still needs, never more than the order needs.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $part  Part.
	 * @return int
	 */
	private static function part_remaining( WC_Order $order, array $part ) {
		$paid = array_sum( array_intersect_key( Cobro_Ya_Orders::paid_by_charge( $order ), array_flip( $part['charges'] ) ) );
		return min( max( 0, (int) $part['cents'] - self::cents( $paid ) ), self::order_remaining( $order ) );
	}

	/**
	 * Returns the state of a part: paid, locked (the deposit goes first), closed, pending (has a live code) or ready.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $plan  Plan.
	 * @param int      $index Position of the part.
	 * @return string
	 */
	public static function part_state( WC_Order $order, array $plan, $index ) {
		$part = $plan['parts'][ $index ];

		if ( $order->is_paid() || self::part_remaining( $order, $part ) <= 0 ) {
			return self::PART_PAID;
		}
		if ( ! self::accepts_payments( $order ) ) {
			return self::PART_CLOSED;
		}
		if ( self::TYPE_DEPOSIT === $plan['type'] && $index > 0 && self::part_remaining( $order, $plan['parts'][0] ) > 0 ) {
			return self::PART_LOCKED;
		}
		return (int) ( $part['current']['expires_at'] ?? 0 ) > time() ? self::PART_PENDING : self::PART_READY;
	}

	/**
	 * Returns a text that changes when the order page must be refreshed.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function order_version( WC_Order $order ) {
		return $order->get_status() . ':' . self::cents( Cobro_Ya_Orders::total_received( $order ) );
	}

	/**
	 * Returns a text that changes when the page of a part must be refreshed.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $plan  Plan.
	 * @param int      $index Position of the part.
	 * @return string
	 */
	private static function part_version( WC_Order $order, array $plan, $index ) {
		return self::part_state( $order, $plan, $index ) . ':' . self::part_remaining( $order, $plan['parts'][ $index ] );
	}

	/**
	 * Returns the private page of a part.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $plan  Plan.
	 * @param int      $index Position of the part.
	 * @return string
	 */
	public static function part_url( WC_Order $order, array $plan, $index ) {
		return add_query_arg(
			array(
				self::QUERY_PART => $order->get_id() . '-' . $index,
				'key'            => $plan['parts'][ $index ]['key'],
			),
			home_url( '/' )
		);
	}

	/**
	 * Returns the name of a part.
	 *
	 * @param array $plan  Plan.
	 * @param int   $index Position of the part.
	 * @return string
	 */
	private static function part_label( array $plan, $index ) {
		if ( self::TYPE_DEPOSIT === $plan['type'] ) {
			return 0 === $index ? __( 'Deposit', 'cobro-ya' ) : __( 'Rest of the payment', 'cobro-ya' );
		}
		return sprintf( __( 'Person %1$d of %2$d', 'cobro-ya' ), $index + 1, count( $plan['parts'] ) );
	}

	/**
	 * Returns the text of the state of a part.
	 *
	 * @param string $state State.
	 * @return string
	 */
	private static function state_label( $state ) {
		$labels = array(
			self::PART_PAID    => __( 'Paid', 'cobro-ya' ),
			self::PART_PENDING => __( 'Waiting for payment', 'cobro-ya' ),
			self::PART_READY   => __( 'Not paid yet', 'cobro-ya' ),
			self::PART_LOCKED  => __( 'Available after the deposit', 'cobro-ya' ),
			self::PART_CLOSED  => __( 'Closed', 'cobro-ya' ),
		);
		return $labels[ $state ];
	}

	/**
	 * Formats cents in the currency of an order.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $cents Cents.
	 * @return string
	 */
	private static function price( WC_Order $order, $cents ) {
		return wc_price( $cents / 100, array( 'currency' => $order->get_currency() ) );
	}

	/**
	 * Chooses how the order is paid: split, deposit or everything at once.
	 *
	 * @param WP_REST_Request $request Request with the order id, the order key, the type and the number of people.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_choose( WP_REST_Request $request ) {
		$order   = wc_get_order( absint( $request['id'] ) );
		$gateway = self::gateway();

		if (
			! $gateway
			|| ! $order instanceof WC_Order
			|| Cobro_Ya_Orders::GATEWAY_ID !== $order->get_payment_method()
			|| ! hash_equals( $order->get_order_key(), (string) $request['key'] )
		) {
			return new WP_Error( 'cobro_ya_not_found', 'Order not found.', array( 'status' => 404 ) );
		}

		$type   = (string) $request['type'];
		$people = (int) $request['people'];
		$number = self::TYPE_DEPOSIT === $type ? self::deposit_percent( $gateway ) : $people;

		if (
			( self::TYPE_DEPOSIT === $type && $number < 1 )
			|| ( self::TYPE_SPLIT === $type && ( 'yes' !== $gateway->get_option( 'split' ) || $people < self::MIN_PEOPLE || $people > self::max_people( self::cents( $order->get_total() ) ) ) )
		) {
			return new WP_Error( 'cobro_ya_not_allowed', 'This option is not available.', array( 'status' => 400 ) );
		}

		$saved = Cobro_Ya_Orders::with_lock(
			$order->get_id(),
			static function ( WC_Order $order ) use ( $type, $number ) {
				if ( ! self::can_choose( $order ) ) {
					return false;
				}

				$parts = array();
				if ( self::TYPE_FULL !== $type ) {
					foreach ( self::amounts( self::cents( $order->get_total() ), $type, $number ) as $cents ) {
						$parts[] = array(
							'cents'   => $cents,
							'key'     => wp_generate_password( 32, false ),
							'charges' => array(),
							'attempt' => 0,
							'current' => array(),
						);
					}
					if ( array() === $parts ) {
						return false;
					}
				}

				$order->update_meta_data(
					self::META_PLAN,
					array(
						'type'  => $type,
						'parts' => $parts,
					)
				);
				$order->save();
				return true;
			}
		);

		if ( ! $saved ) {
			return new WP_Error( 'cobro_ya_not_allowed', 'This order can no longer be divided.', array( 'status' => null === $saved ? 503 : 409 ) );
		}
		return Cobro_Ya_Rest::no_store( array( 'ok' => true ) );
	}

	/**
	 * Finds the part a request refers to. The key of the part authorizes it.
	 *
	 * @param int    $order_id Order identifier.
	 * @param int    $index    Position of the part.
	 * @param string $key      Key of the part.
	 * @return array|null Order and plan.
	 */
	private static function find_part( $order_id, $index, $key ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || Cobro_Ya_Orders::GATEWAY_ID !== $order->get_payment_method() ) {
			return null;
		}

		$plan = self::get( $order );
		if ( null === $plan || ! isset( $plan['parts'][ $index ] ) || ! hash_equals( (string) $plan['parts'][ $index ]['key'], (string) $key ) ) {
			return null;
		}
		return array( $order, $plan );
	}

	/**
	 * Creates the CoDi code or the pey payment page of a part. A live one of the same method is reused.
	 *
	 * @param WP_REST_Request $request Request with the order id, the part, its key and the method.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_charge( WP_REST_Request $request ) {
		$index   = (int) $request['part'];
		$method  = (string) $request['method'];
		$found   = self::find_part( absint( $request['id'] ), $index, (string) $request['key'] );
		$gateway = self::gateway();

		if ( ! $found || ! $gateway ) {
			return new WP_Error( 'cobro_ya_not_found', 'Payment not found.', array( 'status' => 404 ) );
		}
		list( $order, $plan ) = $found;

		// The webhook of an earlier code may still be on its way: ask before charging again.
		if ( self::PART_READY === self::part_state( $order, $plan, $index ) && ! empty( $plan['parts'][ $index ]['current']['id'] ) ) {
			self::refresh_from_backend( $order, $plan['parts'][ $index ]['current']['id'] );
			$found = self::find_part( $order->get_id(), $index, (string) $request['key'] );
			if ( ! $found ) {
				return new WP_Error( 'cobro_ya_not_found', 'Payment not found.', array( 'status' => 404 ) );
			}
			list( $order, $plan ) = $found;
		}

		$part    = $plan['parts'][ $index ];
		$state   = self::part_state( $order, $plan, $index );
		$current = $part['current'];

		if ( self::PART_PAID === $state ) {
			return Cobro_Ya_Rest::no_store( array( 'ok' => true ) );
		}
		if ( ! in_array( $state, array( self::PART_READY, self::PART_PENDING ), true ) ) {
			return new WP_Error( 'cobro_ya_not_allowed', 'This payment is not available.', array( 'status' => 409 ) );
		}
		if ( self::PART_PENDING === $state && $current['method'] === $method ) {
			return Cobro_Ya_Rest::no_store(
				array(
					'ok'         => true,
					'paymentUrl' => $current['url'],
				)
			);
		}

		$fields = $gateway->charge_fields( $order, $method, self::part_remaining( $order, $part ) / 100 );

		if ( Cobro_Ya_Gateway::METHOD_LINK === $method ) {
			$fields['successUrl'] = self::part_url( $order, $plan, $index );
			$fields['backUrl']    = $fields['successUrl'];
		}

		$attempt = (int) $part['attempt'] + 1;
		// The part key changes with each plan; the time window avoids getting back an expired charge that was never saved.
		$idempotency = implode( ':', array( 'part', $order->get_id(), substr( $part['key'], 0, 16 ), $attempt, $method, intdiv( time(), self::IDEM_WINDOW ) ) );
		$charge      = Cobro_Ya_Api_Client::from_settings()->create_charge( $fields, $idempotency );

		if ( is_wp_error( $charge ) || empty( $charge['chargeId'] ) ) {
			return new WP_Error( 'cobro_ya_charge_failed', is_wp_error( $charge ) ? $charge->get_error_message() : 'Invalid response.', array( 'status' => 502 ) );
		}

		$saved = Cobro_Ya_Orders::with_lock(
			$order->get_id(),
			static function ( WC_Order $order ) use ( $index, $part, $charge, $method, $attempt ) {
				Cobro_Ya_Orders::link_charge( $order, $charge['chargeId'] );
				$plan = self::get( $order );

				// The plan may have changed meanwhile; the charge stays linked to the order either way.
				if ( null !== $plan && isset( $plan['parts'][ $index ] ) && $plan['parts'][ $index ]['key'] === $part['key'] ) {
					$qr_image = (string) ( $charge['qrImage'] ?? '' );

					$plan['parts'][ $index ]['charges'][] = (string) $charge['chargeId'];
					$plan['parts'][ $index ]['charges']   = array_values( array_unique( $plan['parts'][ $index ]['charges'] ) );
					$plan['parts'][ $index ]['attempt']   = $attempt;
					$plan['parts'][ $index ]['current']   = array(
						'id'         => (string) $charge['chargeId'],
						'method'     => $method,
						'expires_at' => absint( $charge['expiresAt'] ?? 0 ),
						'created_at' => time(),
						'qr'         => preg_match( '/^[A-Za-z0-9+\/=]+$/', $qr_image ) ? $qr_image : '',
						'url'        => esc_url_raw( (string) ( $charge['paymentUrl'] ?? '' ) ),
					);
					$order->update_meta_data( self::META_PLAN, $plan );
				}
				$order->save();
				return true;
			}
		);

		if ( ! $saved ) {
			return new WP_Error( 'cobro_ya_busy', 'Order is being updated, retry later.', array( 'status' => 503 ) );
		}
		return Cobro_Ya_Rest::no_store(
			array(
				'ok'         => true,
				'paymentUrl' => esc_url_raw( (string) ( $charge['paymentUrl'] ?? '' ) ),
			)
		);
	}

	/**
	 * Returns the version of a part to its page. If the notification is late, it asks the backend directly.
	 *
	 * @param WP_REST_Request $request Request with the order id, the part and its key.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_status( WP_REST_Request $request ) {
		$index = (int) $request['part'];
		$found = self::find_part( absint( $request['id'] ), $index, (string) $request['key'] );

		if ( ! $found ) {
			return new WP_Error( 'cobro_ya_not_found', 'Payment not found.', array( 'status' => 404 ) );
		}
		list( $order, $plan ) = $found;

		$current  = $plan['parts'][ $index ]['current'];
		$throttle = self::CHECK_PREFIX . $order->get_id() . '_' . $index;

		if (
			! empty( $current['id'] )
			&& in_array( self::part_state( $order, $plan, $index ), array( self::PART_PENDING, self::PART_READY ), true )
			&& time() - $current['created_at'] >= Cobro_Ya_Rest::BACKEND_CHECK_DELAY
			&& time() < $current['expires_at'] + self::LATE_WINDOW
			&& false === get_transient( $throttle )
		) {
			set_transient( $throttle, 1, Cobro_Ya_Rest::BACKEND_CHECK_SPACING );
			self::refresh_from_backend( $order, $current['id'] );
			$order = wc_get_order( $order->get_id() );
			$plan  = self::get( $order ) ?? $plan;
		}

		return Cobro_Ya_Rest::no_store( array( 'version' => self::part_version( $order, $plan, $index ) ) );
	}

	/**
	 * Applies the state the backend has for a charge.
	 *
	 * @param WC_Order $order     Order.
	 * @param string   $charge_id Charge identifier.
	 * @return void
	 */
	private static function refresh_from_backend( WC_Order $order, $charge_id ) {
		$charge = Cobro_Ya_Api_Client::from_settings()->get_charge( $charge_id );
		if ( ! is_wp_error( $charge ) ) {
			Cobro_Ya_Orders::apply_charge( $order->get_id(), $charge );
		}
	}

	/**
	 * Loads the script and styles of the panels.
	 *
	 * @return void
	 */
	private static function enqueue_assets() {
		wp_enqueue_style( 'cobro-ya-payment', COBRO_YA_URL . 'assets/css/payment.css', array(), COBRO_YA_VERSION );
		wp_enqueue_script( 'cobro-ya-plans', COBRO_YA_URL . 'assets/js/plans.js', array(), COBRO_YA_VERSION, true );
		wp_localize_script(
			'cobro-ya-plans',
			'cobroYaPlans',
			array(
				'copied'    => __( 'Copied', 'cobro-ya' ),
				'error'     => __( 'Something went wrong. Please try again.', 'cobro-ya' ),
				'expiresIn' => __( 'Expires in %s', 'cobro-ya' ),
			)
		);
	}

	/**
	 * Returns the URL that chooses a plan for an order.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type  Plan type.
	 * @return string
	 */
	private static function choose_url( WC_Order $order, $type ) {
		return add_query_arg(
			array(
				'key'  => $order->get_order_key(),
				'type' => $type,
			),
			rest_url( Cobro_Ya_Rest::NAMESPACE_V1 . '/orders/' . $order->get_id() . '/plan' )
		);
	}

	/**
	 * Offers the split and the deposit below the payment of the whole order.
	 *
	 * @param WC_Order         $order   Order.
	 * @param Cobro_Ya_Gateway $gateway Gateway.
	 * @return void
	 */
	public static function render_choices( WC_Order $order, Cobro_Ya_Gateway $gateway ) {
		$total   = self::cents( $order->get_total() );
		$percent = self::deposit_percent( $gateway );
		$split   = 'yes' === $gateway->get_option( 'split' ) && self::max_people( $total ) >= self::MIN_PEOPLE;
		$deposit = $percent > 0 ? self::amounts( $total, self::TYPE_DEPOSIT, $percent ) : array();

		if ( ! self::can_choose( $order ) || ( ! $split && array() === $deposit ) ) {
			return;
		}
		self::enqueue_assets();
		?>
		<div class="cobro-ya-choices">
			<p class="cobro-ya-choices__title"><?php esc_html_e( 'Other ways to pay', 'cobro-ya' ); ?></p>
			<?php if ( array() !== $deposit ) : ?>
				<p>
					<button type="button" class="button wp-element-button" data-cobro-ya-post="<?php echo esc_url( self::choose_url( $order, self::TYPE_DEPOSIT ) ); ?>">
						<?php echo wp_kses_post( sprintf( __( 'Pay a deposit of %s', 'cobro-ya' ), self::price( $order, $deposit[0] ) ) ); ?>
					</button>
				</p>
			<?php endif; ?>
			<?php if ( $split ) : ?>
				<p>
					<label>
						<?php esc_html_e( 'Split among', 'cobro-ya' ); ?>
						<input type="number" class="cobro-ya-choices__people" inputmode="numeric" required step="1" min="<?php echo esc_attr( (string) self::MIN_PEOPLE ); ?>" max="<?php echo esc_attr( (string) self::max_people( $total ) ); ?>" value="<?php echo esc_attr( (string) self::MIN_PEOPLE ); ?>">
						<?php esc_html_e( 'people', 'cobro-ya' ); ?>
					</label>
					<button type="button" class="button wp-element-button" data-people=".cobro-ya-choices__people" data-cobro-ya-post="<?php echo esc_url( self::choose_url( $order, self::TYPE_SPLIT ) ); ?>"><?php esc_html_e( 'Split the payment', 'cobro-ya' ); ?></button>
				</p>
			<?php endif; ?>
			<p class="cobro-ya-payment__error" role="alert" hidden></p>
		</div>
		<?php
	}

	/**
	 * Shows the parts of an order on its payment page, with the link of each one.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function render_order_panel( WC_Order $order ) {
		$plan = self::get( $order );
		self::enqueue_assets();

		$status_url = add_query_arg( 'key', $order->get_order_key(), rest_url( Cobro_Ya_Rest::NAMESPACE_V1 . '/orders/' . $order->get_id() . '/status' ) );
		$is_split   = self::TYPE_SPLIT === $plan['type'];
		?>
		<section class="cobro-ya-plan" data-cobro-ya-poll="<?php echo esc_url( $status_url ); ?>" data-version="<?php echo esc_attr( self::order_version( $order ) ); ?>">
			<h2 class="cobro-ya-payment__title"><?php echo esc_html( $is_split ? __( 'Split payment with CoDi®', 'cobro-ya' ) : __( 'Deposit with CoDi®', 'cobro-ya' ) ); ?></h2>
			<p><?php echo esc_html( $is_split ? __( 'Send each person their link. The order is confirmed when everyone pays.', 'cobro-ya' ) : __( 'Pay the deposit now. Keep the second link to pay the rest later.', 'cobro-ya' ) ); ?></p>
			<ul class="cobro-ya-plan__parts">
				<?php foreach ( $plan['parts'] as $index => $part ) : ?>
					<?php
					$state = self::part_state( $order, $plan, $index );
					$url   = self::part_url( $order, $plan, $index );
					$share = sprintf( __( 'Pay your part of the order at %1$s with CoDi: %2$s', 'cobro-ya' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $url );
					?>
					<li class="cobro-ya-plan__part" data-state="<?php echo esc_attr( $state ); ?>">
						<span><strong><?php echo esc_html( self::part_label( $plan, $index ) ); ?></strong> · <?php echo wp_kses_post( self::price( $order, $part['cents'] ) ); ?></span>
						<span class="cobro-ya-plan__state"><?php echo esc_html( self::state_label( $state ) ); ?></span>
						<?php if ( self::PART_PAID !== $state && self::PART_CLOSED !== $state ) : ?>
							<span class="cobro-ya-plan__actions">
								<?php if ( self::PART_LOCKED !== $state ) : ?>
									<a class="button wp-element-button" target="_blank" rel="noopener" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Pay', 'cobro-ya' ); ?></a>
								<?php endif; ?>
								<button type="button" class="button wp-element-button" data-cobro-ya-copy-link="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Copy link', 'cobro-ya' ); ?></button>
								<?php if ( $is_split ) : ?>
									<a class="button wp-element-button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $share ) ); ?>">WhatsApp</a>
								<?php endif; ?>
							</span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="cobro-ya-payment__amount"><?php echo wp_kses_post( sprintf( __( '%1$s of %2$s received', 'cobro-ya' ), self::price( $order, self::cents( Cobro_Ya_Orders::total_received( $order ) ) ), $order->get_formatted_order_total() ) ); ?></p>
			<?php if ( self::can_choose( $order ) ) : ?>
				<p><?php esc_html_e( 'Make the first payment soon: the order is cancelled if the time to pay runs out without any payment.', 'cobro-ya' ); ?></p>
				<p><button type="button" class="cobro-ya-button__link" data-cobro-ya-post="<?php echo esc_url( self::choose_url( $order, self::TYPE_FULL ) ); ?>"><?php esc_html_e( 'Pay everything at once instead', 'cobro-ya' ); ?></button></p>
			<?php endif; ?>
			<p class="cobro-ya-payment__error" role="alert" hidden></p>
		</section>
		<?php
	}

	/**
	 * Answers the private page of a part. It shows only the store, the amount and the code: nothing about the order.
	 *
	 * @return void
	 */
	public static function maybe_render_part_page() {
		// The key of the part authorizes the page, as the order key does in WooCommerce: there is no nonce.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$reference = isset( $_GET[ self::QUERY_PART ] ) && is_string( $_GET[ self::QUERY_PART ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_PART ] ) ) : '';
		$key       = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable

		if ( '' === $reference ) {
			return;
		}

		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );

		$found = preg_match( '/^(\d+)-(\d{1,2})$/', $reference, $matches ) ? self::find_part( (int) $matches[1], (int) $matches[2], $key ) : null;

		if ( ! $found ) {
			wp_die( esc_html__( 'This payment link is not valid.', 'cobro-ya' ), '', array( 'response' => 404 ) );
		}

		self::enqueue_assets();
		self::render_part_page( $found[0], $found[1], (int) $matches[2] );
		exit;
	}

	/**
	 * Prints the page of a part.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $plan  Plan.
	 * @param int      $index Position of the part.
	 * @return void
	 */
	private static function render_part_page( WC_Order $order, array $plan, $index ) {
		$part    = $plan['parts'][ $index ];
		$state   = self::part_state( $order, $plan, $index );
		$current = $part['current'];
		$base    = rest_url( Cobro_Ya_Rest::NAMESPACE_V1 . '/parts/' . $order->get_id() . '/' . $index );
		$key     = rawurlencode( $part['key'] );
		$amount  = self::PART_PAID === $state ? (int) $part['cents'] : self::part_remaining( $order, $part );
		$has_qr  = self::PART_PENDING === $state && 'qr' === $current['method'] && '' !== $current['qr'];
		$qr_url  = add_query_arg( array( 'method' => 'qr' ), $base . '/charge' );
		$pay_url = add_query_arg( array( 'method' => 'link' ), $base . '/charge' );
		$is_open = in_array( $state, array( self::PART_READY, self::PART_PENDING ), true );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php echo esc_html( __( 'Pay with CoDi®', 'cobro-ya' ) . ' · ' . get_bloginfo( 'name' ) ); ?></title>
		<?php wp_print_styles( 'cobro-ya-payment' ); ?>
</head>
<body class="cobro-ya-part-page">
	<main class="cobro-ya-plan" data-version="<?php echo esc_attr( self::part_version( $order, $plan, $index ) ); ?>" data-cobro-ya-poll="<?php echo esc_url( add_query_arg( 'key', $key, $base . '/status' ) ); ?>">
		<p><?php bloginfo( 'name' ); ?></p>
		<h1 class="cobro-ya-payment__title"><?php echo esc_html( self::part_label( $plan, $index ) ); ?></h1>
		<p class="cobro-ya-payment__amount"><?php echo wp_kses_post( self::price( $order, $amount ) ); ?></p>
		<?php if ( $has_qr ) : ?>
			<img class="cobro-ya-payment__qr" width="260" height="260" src="<?php echo esc_attr( 'data:image/png;base64,' . $current['qr'] ); ?>" alt="<?php esc_attr_e( 'CoDi QR code', 'cobro-ya' ); ?>">
			<p><?php esc_html_e( 'Open your bank app, choose CoDi and scan this code.', 'cobro-ya' ); ?></p>
		<?php endif; ?>
		<?php if ( self::PART_PENDING === $state ) : ?>
			<p class="cobro-ya-payment__countdown" data-cobro-ya-expires="<?php echo esc_attr( (string) $current['expires_at'] ); ?>"></p>
		<?php endif; ?>
		<?php if ( $is_open ) : ?>
			<?php if ( ! $has_qr ) : ?>
				<p><button type="button" class="button" data-cobro-ya-post="<?php echo esc_url( add_query_arg( 'key', $key, $qr_url ) ); ?>"><?php esc_html_e( 'Show my CoDi code', 'cobro-ya' ); ?></button></p>
			<?php endif; ?>
			<?php if ( 0 === strpos( home_url(), 'https://' ) ) : ?>
				<p><button type="button" class="button" data-cobro-ya-post="<?php echo esc_url( add_query_arg( 'key', $key, $pay_url ) ); ?>"><?php esc_html_e( 'Pay from this phone', 'cobro-ya' ); ?></button></p>
			<?php endif; ?>
			<p class="cobro-ya-payment__error" role="alert" hidden></p>
		<?php else : ?>
			<p class="cobro-ya-payment__state" role="status">
				<?php
				if ( self::PART_PAID === $state ) {
					esc_html_e( 'Payment received. Thank you!', 'cobro-ya' );
				} elseif ( self::PART_LOCKED === $state ) {
					esc_html_e( 'You can pay the rest once the deposit is paid.', 'cobro-ya' );
				} else {
					esc_html_e( 'This order no longer accepts payments. Contact the store.', 'cobro-ya' );
				}
				?>
			</p>
			<?php self::render_rest( $order, $plan, $index ); ?>
		<?php endif; ?>
	</main>
		<?php wp_print_scripts( 'cobro-ya-plans' ); ?>
</body>
</html>
		<?php
	}

	/**
	 * Gives the link of the rest to who just paid the deposit, so they do not depend on the order page to find it.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $plan  Plan.
	 * @param int      $index Position of the part being shown.
	 * @return void
	 */
	private static function render_rest( WC_Order $order, array $plan, $index ) {
		if (
			self::TYPE_DEPOSIT !== $plan['type']
			|| 0 !== $index
			|| ! in_array( self::part_state( $order, $plan, 1 ), array( self::PART_READY, self::PART_PENDING ), true )
		) {
			return;
		}
		$url = self::part_url( $order, $plan, 1 );
		?>
		<div class="cobro-ya-choices">
			<p><?php echo wp_kses_post( sprintf( __( 'You still owe %s. Save this link to pay it whenever you want.', 'cobro-ya' ), self::price( $order, self::part_remaining( $order, $plan['parts'][1] ) ) ) ); ?></p>
			<p><button type="button" class="button" data-cobro-ya-copy-link="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Copy link', 'cobro-ya' ); ?></button></p>
			<p><a class="button" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Pay the rest now', 'cobro-ya' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Adds the pending links to the "order on hold" email of the customer, so they can pay the rest later.
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether the email is for the store.
	 * @param bool     $plain_text    Whether the email is plain text.
	 * @return void
	 */
	public static function render_email_links( $order, $sent_to_admin = false, $plain_text = false ) {
		if ( $sent_to_admin || ! $order instanceof WC_Order || ! $order->has_status( 'on-hold' ) ) {
			return;
		}

		foreach ( self::pending_links( $order ) as $link ) {
			if ( $plain_text ) {
				echo esc_html( $link['label'] . ' (' . wp_strip_all_tags( html_entity_decode( $link['price'] ) ) . '): ' ) . esc_url_raw( $link['url'] ) . "\n\n";
			} else {
				echo '<p>' . esc_html( $link['label'] ) . ' (' . wp_kses_post( $link['price'] ) . '): <a href="' . esc_url( $link['url'] ) . '">' . esc_html__( 'Pay with CoDi®', 'cobro-ya' ) . '</a></p>';
			}
		}
	}

	/**
	 * Returns the parts that can still be paid.
	 *
	 * @param WC_Order $order Order.
	 * @return array[] Each with label, price and url.
	 */
	private static function pending_links( WC_Order $order ) {
		$plan  = self::get( $order );
		$links = array();

		foreach ( null === $plan ? array() : $plan['parts'] as $index => $part ) {
			if ( in_array( self::part_state( $order, $plan, $index ), array( self::PART_READY, self::PART_PENDING ), true ) ) {
				$links[] = array(
					'label' => self::part_label( $plan, $index ),
					'price' => self::price( $order, self::part_remaining( $order, $part ) ),
					'url'   => self::part_url( $order, $plan, $index ),
				);
			}
		}
		return $links;
	}

	/**
	 * Lists the parts in the CoDi box of the order, with the links that are still unpaid.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function render_admin_links( WC_Order $order ) {
		$plan = self::get( $order );
		if ( null === $plan ) {
			return;
		}
		?>
		<p class="cobro-ya-order-box-heading"><strong><?php echo esc_html( self::TYPE_SPLIT === $plan['type'] ? __( 'Split payment', 'cobro-ya' ) : __( 'Deposit', 'cobro-ya' ) ); ?></strong></p>
		<ul class="cobro-ya-order-box-list">
			<?php foreach ( $plan['parts'] as $index => $part ) : ?>
				<?php $state = self::part_state( $order, $plan, $index ); ?>
				<li>
					<?php echo esc_html( self::part_label( $plan, $index ) ); ?> · <?php echo wp_kses_post( self::price( $order, $part['cents'] ) ); ?> · <?php echo esc_html( self::state_label( $state ) ); ?>
					<?php if ( in_array( $state, array( self::PART_READY, self::PART_PENDING ), true ) ) : ?>
						· <a href="<?php echo esc_url( self::part_url( $order, $plan, $index ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Payment link', 'cobro-ya' ); ?></a>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}
}
