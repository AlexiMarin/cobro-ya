<?php
/**
 * Store connection settings and the Settings → Cobro Ya screen.
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores the connection with the backend and renders the screen that creates it.
 */
class Cobro_Ya_Settings {

	const OPTION        = 'cobro_ya_settings';
	const PAGE          = 'cobro-ya';
	const CAPABILITY    = 'manage_options';
	const NOTICE_PREFIX = 'cobro_ya_notice_';

	/**
	 * Registers the admin hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_setup_notice' ) );
		add_action( 'admin_post_cobro_ya_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_cobro_ya_webhook_secret', array( __CLASS__, 'handle_webhook_secret' ) );
		add_action( 'admin_post_cobro_ya_api_key', array( __CLASS__, 'handle_api_key' ) );
		add_action( 'admin_post_cobro_ya_disconnect', array( __CLASS__, 'handle_disconnect' ) );
	}

	/**
	 * Returns every stored setting merged with its default.
	 *
	 * @return array
	 */
	public static function all() {
		$defaults = array(
			'api_url'            => '',
			'merchant_id'        => '',
			'site_token'         => '',
			'notify_secret'      => '',
			'webhook_url'        => '',
			'webhook_configured' => false,
		);

		$stored = get_option( self::OPTION, array() );

		return array_merge( $defaults, is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Returns one setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( $key ) {
		$settings = self::all();
		return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
	}

	/**
	 * Merges new values into the stored settings.
	 *
	 * @param array $values Settings to change.
	 * @return void
	 */
	public static function update( array $values ) {
		update_option( self::OPTION, array_merge( self::all(), $values ) );
	}

	/**
	 * Returns the backend URL. The COBRO_YA_API_URL constant wins over the stored value.
	 *
	 * @return string
	 */
	public static function api_url() {
		$url = defined( 'COBRO_YA_API_URL' ) ? (string) COBRO_YA_API_URL : (string) self::get( 'api_url' );

		return untrailingslashit( (string) apply_filters( 'cobro_ya_api_url', $url ) );
	}

	/**
	 * Tells whether the store is registered with the backend.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== self::api_url() && '' !== (string) self::get( 'site_token' );
	}

	/**
	 * Returns the URL of the settings screen.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/**
	 * Returns the REST URL that receives payment notifications from the backend.
	 *
	 * @return string
	 */
	public static function notify_url() {
		return rest_url( Cobro_Ya_Rest::NAMESPACE_V1 . '/notify' );
	}

	/**
	 * Registers this store with the backend and stores the credentials it returns.
	 *
	 * @param string $api_url     Backend base URL.
	 * @param string $pey_api_key Live pey API key.
	 * @return true|WP_Error
	 */
	public static function connect( $api_url, $pey_api_key ) {
		if ( ! defined( 'COBRO_YA_API_URL' ) ) {
			self::update( array( 'api_url' => untrailingslashit( $api_url ) ) );
		}

		if ( '' === self::api_url() || '' === $pey_api_key ) {
			return new WP_Error( 'cobro_ya_missing_fields', __( 'Enter the backend URL and your pey API key.', 'cobro-ya' ) );
		}

		$client   = new Cobro_Ya_Api_Client( self::api_url() );
		$response = $client->register_merchant( $pey_api_key, home_url( '/' ), self::notify_url() );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		foreach ( array( 'merchantId', 'siteToken', 'notifySecret', 'webhookUrl' ) as $field ) {
			if ( empty( $response[ $field ] ) || ! is_string( $response[ $field ] ) ) {
				return new WP_Error( 'cobro_ya_invalid_response', __( 'The Cobro Ya backend sent an invalid response.', 'cobro-ya' ) );
			}
		}

		self::update(
			array(
				'merchant_id'        => sanitize_text_field( $response['merchantId'] ),
				'site_token'         => $response['siteToken'],
				'notify_secret'      => $response['notifySecret'],
				'webhook_url'        => esc_url_raw( $response['webhookUrl'] ),
				'webhook_configured' => ! empty( $response['webhookConfigured'] ),
			)
		);

		return true;
	}

	/**
	 * Forgets the connection with the backend.
	 *
	 * @return void
	 */
	public static function disconnect() {
		self::update(
			array(
				'merchant_id'        => '',
				'site_token'         => '',
				'notify_secret'      => '',
				'webhook_url'        => '',
				'webhook_configured' => false,
			)
		);
	}

	/**
	 * Adds the Settings → Cobro Ya screen.
	 *
	 * @return void
	 */
	public static function add_page() {
		add_options_page( 'Cobro Ya', 'Cobro Ya', self::CAPABILITY, self::PAGE, array( __CLASS__, 'render_page' ) );
	}

	/**
	 * Reminds administrators to finish the setup.
	 *
	 * @return void
	 */
	public static function render_setup_notice() {
		if ( ! current_user_can( self::CAPABILITY ) || self::is_settings_screen() ) {
			return;
		}

		if ( self::is_connected() && self::get( 'webhook_configured' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'Cobro Ya is not ready to receive CoDi payments yet.', 'cobro-ya' ),
			esc_url( self::page_url() ),
			esc_html__( 'Finish the setup', 'cobro-ya' )
		);
	}

	/**
	 * Handles the "Connect" form.
	 *
	 * @return void
	 */
	public static function handle_connect() {
		check_admin_referer( 'cobro_ya_connect' );
		self::require_capability();

		$api_url     = isset( $_POST['api_url'] ) ? esc_url_raw( wp_unslash( $_POST['api_url'] ) ) : '';
		$pey_api_key = isset( $_POST['pey_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['pey_api_key'] ) ) ) : '';

		$result = self::connect( $api_url, $pey_api_key );

		if ( is_wp_error( $result ) ) {
			self::redirect_with_notice( 'error', $result->get_error_message() );
		}

		self::redirect_with_notice( 'success', __( 'Store connected. Now set up the webhook in the pey portal.', 'cobro-ya' ) );
	}

	/**
	 * Handles the webhook signing secret form.
	 *
	 * @return void
	 */
	public static function handle_webhook_secret() {
		check_admin_referer( 'cobro_ya_webhook_secret' );
		self::require_capability();

		$secret = isset( $_POST['webhook_secret'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['webhook_secret'] ) ) ) : '';

		if ( 0 !== strpos( $secret, 'whsec_' ) ) {
			self::redirect_with_notice( 'error', __( 'The webhook secret must start with whsec_.', 'cobro-ya' ) );
		}

		$response = Cobro_Ya_Api_Client::from_settings()->update_merchant( array( 'webhookSecret' => $secret ) );

		if ( is_wp_error( $response ) ) {
			self::redirect_with_notice( 'error', $response->get_error_message() );
		}

		self::update( array( 'webhook_configured' => true ) );
		self::redirect_with_notice( 'success', __( 'Webhook secret saved. Your store can now receive CoDi payments.', 'cobro-ya' ) );
	}

	/**
	 * Handles the form that replaces the pey API key.
	 *
	 * @return void
	 */
	public static function handle_api_key() {
		check_admin_referer( 'cobro_ya_api_key' );
		self::require_capability();

		$pey_api_key = isset( $_POST['pey_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['pey_api_key'] ) ) ) : '';

		if ( '' === $pey_api_key ) {
			self::redirect_with_notice( 'error', __( 'Enter your pey API key.', 'cobro-ya' ) );
		}

		$response = Cobro_Ya_Api_Client::from_settings()->update_merchant( array( 'peyApiKey' => $pey_api_key ) );

		if ( is_wp_error( $response ) ) {
			self::redirect_with_notice( 'error', $response->get_error_message() );
		}

		self::update( array( 'webhook_configured' => ! empty( $response['webhookConfigured'] ) ) );
		self::redirect_with_notice( 'success', __( 'API key updated. Check the webhook of the new key in the pey portal.', 'cobro-ya' ) );
	}

	/**
	 * Handles the "Disconnect" form.
	 *
	 * @return void
	 */
	public static function handle_disconnect() {
		check_admin_referer( 'cobro_ya_disconnect' );
		self::require_capability();
		self::disconnect();
		self::redirect_with_notice( 'success', __( 'Store disconnected.', 'cobro-ya' ) );
	}

	/**
	 * Renders the settings screen.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$settings = self::all();
		?>
		<div class="wrap">
			<h1>Cobro Ya</h1>
			<p><?php esc_html_e( 'Accept CoDi payments with pey. The money goes straight to your pey account.', 'cobro-ya' ); ?></p>
			<?php
			self::render_notice();

			if ( self::is_connected() ) {
				self::render_connected( $settings );
			} else {
				self::render_connect_form( $settings );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Renders step 1: connect the store with a pey API key.
	 *
	 * @param array $settings Stored settings.
	 * @return void
	 */
	private static function render_connect_form( array $settings ) {
		?>
		<h2><?php esc_html_e( 'Step 1: connect your store', 'cobro-ya' ); ?></h2>
		<p>
			<?php esc_html_e( 'Create a live API key in portal.pey.mx and paste it here. Cobro Ya stores it encrypted in the backend; it is not saved in WordPress.', 'cobro-ya' ); ?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cobro_ya_connect">
			<?php wp_nonce_field( 'cobro_ya_connect' ); ?>
			<table class="form-table" role="presentation">
				<?php if ( ! defined( 'COBRO_YA_API_URL' ) ) : ?>
					<tr>
						<th scope="row"><label for="cobro-ya-api-url"><?php esc_html_e( 'Backend URL', 'cobro-ya' ); ?></label></th>
						<td>
							<input type="url" id="cobro-ya-api-url" name="api_url" class="regular-text code" required value="<?php echo esc_attr( $settings['api_url'] ); ?>" placeholder="https://api.example.com">
						</td>
					</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><label for="cobro-ya-api-key"><?php esc_html_e( 'pey API key', 'cobro-ya' ); ?></label></th>
					<td>
						<input type="password" id="cobro-ya-api-key" name="pey_api_key" class="regular-text code" required autocomplete="off">
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Connect', 'cobro-ya' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Renders the status of a connected store, step 2 (webhook) and maintenance actions.
	 *
	 * @param array $settings Stored settings.
	 * @return void
	 */
	private static function render_connected( array $settings ) {
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Status', 'cobro-ya' ); ?></th>
				<td>
					<?php if ( $settings['webhook_configured'] ) : ?>
						<strong style="color:#008a20;">&#10003; <?php esc_html_e( 'Ready to receive payments', 'cobro-ya' ); ?></strong>
					<?php else : ?>
						<strong style="color:#996800;"><?php esc_html_e( 'Connected, webhook pending', 'cobro-ya' ); ?></strong>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Store ID', 'cobro-ya' ); ?></th>
				<td><code><?php echo esc_html( $settings['merchant_id'] ); ?></code></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Backend', 'cobro-ya' ); ?></th>
				<td><code><?php echo esc_html( self::api_url() ); ?></code></td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Step 2: set up the webhook in pey', 'cobro-ya' ); ?></h2>
		<ol>
			<li><?php esc_html_e( 'In portal.pey.mx, open the API key you connected and set this webhook URL:', 'cobro-ya' ); ?></li>
		</ol>
		<p>
			<input type="text" class="large-text code" readonly value="<?php echo esc_attr( $settings['webhook_url'] ); ?>" onclick="this.select();">
		</p>
		<ol start="2">
			<li><?php esc_html_e( 'Copy the webhook signing secret (it starts with whsec_) and paste it here:', 'cobro-ya' ); ?></li>
		</ol>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cobro_ya_webhook_secret">
			<?php wp_nonce_field( 'cobro_ya_webhook_secret' ); ?>
			<p>
				<label class="screen-reader-text" for="cobro-ya-webhook-secret"><?php esc_html_e( 'Webhook signing secret', 'cobro-ya' ); ?></label>
				<input type="password" id="cobro-ya-webhook-secret" name="webhook_secret" class="regular-text code" required autocomplete="off" placeholder="whsec_...">
				<?php submit_button( __( 'Save secret', 'cobro-ya' ), 'primary', 'submit', false ); ?>
			</p>
		</form>

		<?php if ( class_exists( 'WC_Payment_Gateway' ) ) : ?>
			<h2><?php esc_html_e( 'Step 3: enable CoDi at checkout', 'cobro-ya' ); ?></h2>
			<p>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=cobro_ya' ) ); ?>">
					<?php esc_html_e( 'Open the WooCommerce payment settings', 'cobro-ya' ); ?>
				</a>
			</p>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Maintenance', 'cobro-ya' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cobro_ya_api_key">
			<?php wp_nonce_field( 'cobro_ya_api_key' ); ?>
			<p>
				<label for="cobro-ya-new-api-key"><?php esc_html_e( 'Replace the pey API key', 'cobro-ya' ); ?></label><br>
				<input type="password" id="cobro-ya-new-api-key" name="pey_api_key" class="regular-text code" required autocomplete="off">
				<?php submit_button( __( 'Update key', 'cobro-ya' ), 'secondary', 'submit', false ); ?>
			</p>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cobro_ya_disconnect">
			<?php wp_nonce_field( 'cobro_ya_disconnect' ); ?>
			<?php submit_button( __( 'Disconnect store', 'cobro-ya' ), 'delete', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Prints the notice left by the last form submission.
	 *
	 * @return void
	 */
	private static function render_notice() {
		$key    = self::NOTICE_PREFIX . get_current_user_id();
		$notice = get_transient( $key );

		if ( ! is_array( $notice ) ) {
			return;
		}

		delete_transient( $key );

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			'success' === $notice['type'] ? 'success' : 'error',
			esc_html( $notice['message'] )
		);
	}

	/**
	 * Stops the request unless the user can manage the plugin.
	 *
	 * @return void
	 */
	private static function require_capability() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'cobro-ya' ), 403 );
		}
	}

	/**
	 * Stores a notice for the current user and goes back to the settings screen.
	 *
	 * @param string $type    "success" or "error".
	 * @param string $message Text to show.
	 * @return void
	 */
	private static function redirect_with_notice( $type, $message ) {
		set_transient(
			self::NOTICE_PREFIX . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Tells whether the current admin screen is the Cobro Ya settings screen.
	 *
	 * @return bool
	 */
	private static function is_settings_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && 'settings_page_' . self::PAGE === $screen->id;
	}
}
