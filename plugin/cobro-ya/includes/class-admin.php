<?php
/**
 * Admin screens: the CoDi box on each order and the list of pey transactions.
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shows merchants what happened with their CoDi payments without leaving WordPress. Only the refund guide, in its
 * own class, changes an order. The transactions page also works on sites without WooCommerce, which only use the shortcode.
 */
class Cobro_Ya_Admin {

	const TRANSACTIONS_PAGE = 'cobro-ya-transactions';

	/**
	 * Hooks the transactions page and, with WooCommerce, the order box.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( self::has_woocommerce() ) {
			add_action( 'add_meta_boxes', array( __CLASS__, 'add_order_box' ), 10, 2 );
		}
		add_action( 'admin_menu', array( __CLASS__, 'add_transactions_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Tells whether WooCommerce is active.
	 *
	 * @return bool
	 */
	private static function has_woocommerce() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Returns who can see the transactions: shop managers with WooCommerce, administrators without it.
	 *
	 * @return string
	 */
	private static function capability() {
		return self::has_woocommerce() ? 'manage_woocommerce' : 'manage_options';
	}

	/**
	 * Returns the menu that holds the transactions page: WooCommerce or, without it, CoDi payments.
	 *
	 * @return string
	 */
	private static function parent_menu() {
		return self::has_woocommerce() ? 'woocommerce' : 'edit.php?post_type=' . Cobro_Ya_Payments::POST_TYPE;
	}

	/**
	 * Loads the admin styles on the order screen and the transactions page.
	 *
	 * @return void
	 */
	public static function enqueue_assets() {
		$screen       = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$order_screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		$screen_id    = $screen ? $screen->id : '';
		if ( in_array( $screen_id, array( 'shop_order', $order_screen ), true ) || false !== strpos( $screen_id, self::TRANSACTIONS_PAGE ) ) {
			wp_enqueue_style( 'cobro-ya-admin', COBRO_YA_URL . 'assets/css/admin.css', array(), COBRO_YA_VERSION );
		}
	}

	/**
	 * Adds the CoDi box to the edit screen of orders paid (or to be paid) with Cobro Ya, with or without HPOS.
	 *
	 * @param string           $screen_id     Current screen.
	 * @param WP_Post|WC_Order $post_or_order Post (legacy storage) or order (HPOS).
	 * @return void
	 */
	public static function add_order_box( $screen_id, $post_or_order = null ) {
		$order = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof WC_Order || Cobro_Ya_Orders::GATEWAY_ID !== $order->get_payment_method() ) {
			return;
		}
		$order_screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		if ( ! in_array( $screen_id, array( 'shop_order', $order_screen ), true ) ) {
			return;
		}
		add_meta_box( 'cobro-ya-order', __( 'CoDi payment', 'cobro-ya' ), array( __CLASS__, 'render_order_box' ), $screen_id, 'side', 'high' );
	}

	/**
	 * Prints the CoDi box: status, method, amounts, deadline, attempts and the pey transactions of the order.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post (legacy storage) or order (HPOS).
	 * @return void
	 */
	public static function render_order_box( $post_or_order ) {
		$order = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$charge_id = (string) $order->get_meta( Cobro_Ya_Orders::META_CHARGE_ID );
		if ( '' === $charge_id ) {
			echo '<p>' . esc_html__( 'No CoDi charge was created for this order.', 'cobro-ya' ) . '</p>';
			return;
		}

		$currency   = array( 'currency' => $order->get_currency() );
		$payments   = $order->get_meta( Cobro_Ya_Orders::META_PAYMENTS );
		$payments   = is_array( $payments ) ? $payments : array();
		$expires_at = (int) $order->get_meta( Cobro_Ya_Orders::META_EXPIRES_AT );
		$status     = Cobro_Ya_Orders::public_status( $order );
		$rows       = array(
			__( 'Method', 'cobro-ya' )   => self::method_label( (string) $order->get_meta( Cobro_Ya_Orders::META_METHOD ) ),
			__( 'Amount', 'cobro-ya' )   => wp_kses_post( wc_price( $order->get_total(), $currency ) ),
			__( 'Received', 'cobro-ya' ) => wp_kses_post( wc_price( array_sum( $payments ), $currency ) ),
			__( 'Attempts', 'cobro-ya' ) => (string) max( 1, (int) $order->get_meta( Cobro_Ya_Orders::META_ATTEMPT ) ),
		);
		if ( $expires_at > 0 && ! $order->is_paid() ) {
			$rows[ __( 'Expires', 'cobro-ya' ) ] = esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $expires_at ) );
		}
		?>
		<p>
			<mark class="order-status <?php echo esc_attr( self::status_class( $status ) ); ?>"><span><?php echo esc_html( self::status_label( $status ) ); ?></span></mark>
		</p>
		<table class="cobro-ya-order-box">
			<?php foreach ( $rows as $label => $value ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $label ); ?></th>
					<td><?php echo $value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped when built above. ?></td>
				</tr>
			<?php endforeach; ?>
		</table>
		<?php if ( array() !== $payments ) : ?>
			<p class="cobro-ya-order-box-heading"><strong><?php esc_html_e( 'pey transactions', 'cobro-ya' ); ?></strong></p>
			<ul class="cobro-ya-order-box-list">
				<?php foreach ( $payments as $transaction_id => $amount ) : ?>
					<li><code><?php echo esc_html( (string) $transaction_id ); ?></code> · <?php echo wp_kses_post( wc_price( (float) $amount, $currency ) ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php
		Cobro_Ya_Plans::render_admin_links( $order );
		Cobro_Ya_Refunds::render_section( $order );
		?>
		<p class="cobro-ya-order-box-charge"><?php esc_html_e( 'Charge', 'cobro-ya' ); ?>: <code><?php echo esc_html( $charge_id ); ?></code></p>
		<?php
	}

	/**
	 * Adds CoDi transactions to the WooCommerce menu or, without WooCommerce, to the CoDi payments menu.
	 *
	 * @return void
	 */
	public static function add_transactions_page() {
		add_submenu_page( self::parent_menu(), __( 'CoDi transactions', 'cobro-ya' ), __( 'CoDi transactions', 'cobro-ya' ), self::capability(), self::TRANSACTIONS_PAGE, array( __CLASS__, 'render_transactions_page' ) );
	}

	/**
	 * Returns the URL of the transactions page.
	 *
	 * @param string $next_token Page token, empty for the newest transactions.
	 * @return string
	 */
	public static function transactions_url( $next_token = '' ) {
		$base = self::has_woocommerce() ? 'admin.php' : self::parent_menu();
		$url  = add_query_arg( 'page', self::TRANSACTIONS_PAGE, admin_url( $base ) );
		return '' === $next_token ? $url : add_query_arg( 'next', rawurlencode( $next_token ), $url );
	}

	/**
	 * Prints one page of the pey transactions of this store, newest first.
	 *
	 * @return void
	 */
	public static function render_transactions_page() {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}

		// Read-only page: the token only selects which page of transactions to show.
		$next_token = isset( $_GET['next'] ) ? sanitize_text_field( wp_unslash( $_GET['next'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'CoDi transactions', 'cobro-ya' ); ?></h1>
			<p><?php esc_html_e( 'Transactions of your pey API key, newest first. The money goes straight to your bank account.', 'cobro-ya' ); ?></p>
			<?php
			if ( ! Cobro_Ya_Settings::is_connected() ) {
				printf(
					'<div class="notice notice-warning inline"><p>%s <a href="%s">%s</a></p></div></div>',
					esc_html__( 'Connect your pey API key to see your transactions.', 'cobro-ya' ),
					esc_url( Cobro_Ya_Settings::page_url() ),
					esc_html__( 'Go to the Cobro Ya settings', 'cobro-ya' )
				);
				return;
			}

			$page = Cobro_Ya_Api_Client::from_settings()->list_transactions( $next_token );
			if ( is_wp_error( $page ) ) {
				printf(
					'<div class="notice notice-error inline"><p>%s</p></div></div>',
					esc_html__( 'We could not load your transactions from pey. Try again in a moment.', 'cobro-ya' )
				);
				return;
			}

			$items = isset( $page['items'] ) && is_array( $page['items'] ) ? $page['items'] : array();
			self::render_transactions_table( $items );

			$newer = '' !== $next_token;
			$older = ! empty( $page['nextToken'] ) && is_string( $page['nextToken'] );
			if ( $newer || $older ) :
				?>
				<p class="cobro-ya-pagination">
					<?php if ( $newer ) : ?>
						<a class="button" href="<?php echo esc_url( self::transactions_url() ); ?>"><?php esc_html_e( '« Newest', 'cobro-ya' ); ?></a>
					<?php endif; ?>
					<?php if ( $older ) : ?>
						<a class="button" href="<?php echo esc_url( self::transactions_url( $page['nextToken'] ) ); ?>"><?php esc_html_e( 'Older »', 'cobro-ya' ); ?></a>
					<?php endif; ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Prints the transactions table.
	 *
	 * @param array $items pey transactions.
	 * @return void
	 */
	private static function render_transactions_table( array $items ) {
		?>
		<table class="widefat striped cobro-ya-transactions">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Date', 'cobro-ya' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Amount', 'cobro-ya' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'cobro-ya' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Method', 'cobro-ya' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Order or payment', 'cobro-ya' ); ?></th>
					<th scope="col"><?php esc_html_e( 'pey transaction', 'cobro-ya' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( array() === $items ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'No transactions yet.', 'cobro-ya' ); ?></td></tr>
				<?php endif; ?>
				<?php
				foreach ( $items as $item ) :
					if ( ! is_array( $item ) ) {
						continue;
					}
					$paid      = 'PAID' === strtoupper( (string) ( $item['status'] ?? '' ) );
					$timestamp = (int) ( $paid && ! empty( $item['datePaid'] ) ? $item['datePaid'] : ( $item['dateCreated'] ?? 0 ) );
					$source    = self::source_of( $item );
					?>
					<tr>
						<td><?php echo esc_html( $timestamp > 0 ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ) : '—' ); ?></td>
						<td><?php echo esc_html( '$' . number_format_i18n( (float) ( $item['amount'] ?? 0 ), 2 ) . ' ' . (string) ( $item['currency'] ?? 'MXN' ) ); ?></td>
						<td>
							<mark class="order-status <?php echo esc_attr( $paid ? 'status-completed' : 'status-on-hold' ); ?>"><span><?php echo esc_html( $paid ? __( 'Paid', 'cobro-ya' ) : __( 'Pending', 'cobro-ya' ) ); ?></span></mark>
						</td>
						<td><?php echo esc_html( self::payable_label( $item ) ); ?></td>
						<td>
							<?php if ( $source ) : ?>
								<a href="<?php echo esc_url( $source['url'] ); ?>"><?php echo esc_html( $source['label'] ); ?></a>
							<?php else : ?>
								—
							<?php endif; ?>
						</td>
						<td><code><?php echo esc_html( (string) ( $item['id'] ?? '' ) ); ?></code></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Returns the order or shortcode payment of this site that a transaction paid, using the ids Cobro Ya sends to pey as metadata.
	 *
	 * @param array $item pey transaction.
	 * @return array|null Array with label and url.
	 */
	private static function source_of( array $item ) {
		$metadata = isset( $item['metadata'] ) && is_array( $item['metadata'] ) ? $item['metadata'] : array();
		$external = isset( $metadata['externalMetadata'] ) && is_array( $metadata['externalMetadata'] ) ? $metadata['externalMetadata'] : $metadata;
		$order_id = (string) ( $external['orderId'] ?? '' );

		if ( Cobro_Ya_Payments::handles( $order_id ) ) {
			$payment = Cobro_Ya_Payments::find_by_charge( $order_id, (string) ( $external['chargeId'] ?? '' ) );
			return $payment ? array(
				'label' => get_the_title( $payment ),
				'url'   => (string) get_edit_post_link( $payment, 'raw' ),
			) : null;
		}

		$order = self::has_woocommerce() && absint( $order_id ) ? wc_get_order( absint( $order_id ) ) : null;
		return $order instanceof WC_Order && Cobro_Ya_Orders::GATEWAY_ID === $order->get_payment_method() ? array(
			'label' => '#' . $order->get_order_number(),
			'url'   => $order->get_edit_order_url(),
		) : null;
	}

	/**
	 * Describes how a pey transaction was paid.
	 *
	 * @param array $item pey transaction.
	 * @return string
	 */
	private static function payable_label( array $item ) {
		if ( 'CARD' === strtoupper( (string) ( $item['paymentMethod'] ?? '' ) ) ) {
			return __( 'Card (pey payment page)', 'cobro-ya' );
		}
		switch ( strtoupper( (string) ( $item['payableType'] ?? '' ) ) ) {
			case 'API_CODI_QR':
				return __( 'CoDi QR code', 'cobro-ya' );
			case 'API_CODI_PN':
				return __( 'CoDi phone request', 'cobro-ya' );
			case 'PAYMENT_LINK':
				return __( 'CoDi (pey payment page)', 'cobro-ya' );
		}
		return 'CoDi';
	}

	/**
	 * Describes the payment method chosen for an order.
	 *
	 * @param string $method qr, pn or link.
	 * @return string
	 */
	private static function method_label( $method ) {
		$labels = array(
			Cobro_Ya_Gateway::METHOD_QR   => __( 'CoDi QR code', 'cobro-ya' ),
			Cobro_Ya_Gateway::METHOD_PUSH => __( 'CoDi phone request', 'cobro-ya' ),
			Cobro_Ya_Gateway::METHOD_LINK => __( 'pey payment page', 'cobro-ya' ),
		);
		return esc_html( $labels[ $method ] ?? 'CoDi' );
	}

	/**
	 * Translates the payment status of an order.
	 *
	 * @param string $status paid, partial, expired, cancelled or pending.
	 * @return string
	 */
	private static function status_label( $status ) {
		$labels = array(
			'paid'      => __( 'Paid', 'cobro-ya' ),
			'partial'   => __( 'Partially paid', 'cobro-ya' ),
			'expired'   => __( 'Expired without payment', 'cobro-ya' ),
			'cancelled' => __( 'Cancelled', 'cobro-ya' ),
			'pending'   => __( 'Waiting for payment', 'cobro-ya' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * Picks the WooCommerce status colour for a payment status.
	 *
	 * @param string $status paid, partial, expired, cancelled or pending.
	 * @return string
	 */
	private static function status_class( $status ) {
		$classes = array(
			'paid'      => 'status-completed',
			'partial'   => 'status-on-hold',
			'expired'   => 'status-failed',
			'cancelled' => 'status-cancelled',
		);
		return $classes[ $status ] ?? 'status-pending';
	}
}
