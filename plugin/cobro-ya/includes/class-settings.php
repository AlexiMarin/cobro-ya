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
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_setup_notice' ) );
		add_action( 'admin_post_cobro_ya_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_cobro_ya_webhook_secret', array( __CLASS__, 'handle_webhook_secret' ) );
		add_action( 'admin_post_cobro_ya_api_key', array( __CLASS__, 'handle_api_key' ) );
		add_action( 'admin_post_cobro_ya_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_cobro_ya_api_url', array( __CLASS__, 'handle_api_url' ) );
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
	 * Returns the backend URL: the COBRO_YA_API_URL constant, then the stored value, then the production URL bundled with the plugin.
	 *
	 * @return string
	 */
	public static function api_url() {
		if ( defined( 'COBRO_YA_API_URL' ) ) {
			$url = (string) COBRO_YA_API_URL;
		} elseif ( '' !== (string) self::get( 'api_url' ) ) {
			$url = (string) self::get( 'api_url' );
		} else {
			$url = COBRO_YA_DEFAULT_API_URL;
		}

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
		if ( '' !== $api_url && ! defined( 'COBRO_YA_API_URL' ) ) {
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
	 * Loads the script and style of the settings screen.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( 'settings_page_' . self::PAGE !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'cobro-ya-admin', COBRO_YA_URL . 'assets/css/admin.css', array(), COBRO_YA_VERSION );
		wp_enqueue_script( 'cobro-ya-admin', COBRO_YA_URL . 'assets/js/admin.js', array(), COBRO_YA_VERSION, true );
	}

	/**
	 * Handles the form that changes the backend URL. The store stays connected only if the new backend knows it; the webhook URL is refreshed from the backend.
	 *
	 * @return void
	 */
	public static function handle_api_url() {
		check_admin_referer( 'cobro_ya_api_url' );
		self::require_capability();

		$api_url = isset( $_POST['api_url'] ) ? untrailingslashit( esc_url_raw( wp_unslash( $_POST['api_url'] ) ) ) : '';

		if ( defined( 'COBRO_YA_API_URL' ) || '' === $api_url ) {
			self::redirect_with_notice( 'error', __( 'Enter a valid backend URL.', 'cobro-ya' ) );
		}

		$client   = new Cobro_Ya_Api_Client( $api_url, (string) self::get( 'site_token' ) );
		$response = $client->get_merchant();

		if ( is_wp_error( $response ) ) {
			$data   = $response->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

			if ( in_array( $status, array( 401, 403, 404 ), true ) ) {
				self::disconnect();
				self::update( array( 'api_url' => $api_url ) );
				self::redirect_with_notice( 'success', __( 'Backend changed. This backend does not know your store yet: connect it again with your pey API key.', 'cobro-ya' ) );
			}

			self::redirect_with_notice( 'error', $response->get_error_message() );
		}

		$webhook_url = isset( $response['webhookUrl'] ) && is_string( $response['webhookUrl'] ) ? esc_url_raw( $response['webhookUrl'] ) : '';
		$changed     = '' !== $webhook_url && self::get( 'webhook_url' ) !== $webhook_url;

		self::update(
			array(
				'api_url'            => $api_url,
				'webhook_url'        => '' !== $webhook_url ? $webhook_url : self::get( 'webhook_url' ),
				'webhook_configured' => ! $changed && ! empty( $response['webhookConfigured'] ),
			)
		);

		self::redirect_with_notice(
			'success',
			$changed
				? __( 'Backend changed. The webhook URL changed too: update it in the pey portal.', 'cobro-ya' )
				: __( 'Backend changed.', 'cobro-ya' )
		);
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
		<div class="wrap cobro-ya-settings">
			<h1>Cobro Ya</h1>
			<p><?php esc_html_e( 'Accept CoDi payments with pey. The money goes straight to your pey account.', 'cobro-ya' ); ?></p>
			<?php
			self::render_notice();

			if ( self::is_connected() ) {
				self::render_steps( $settings );
				self::render_advanced( $settings );
			} else {
				self::render_connect_form();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Renders the form that connects the store with a pey API key. The backend URL is asked only when the plugin does not know it.
	 *
	 * @return void
	 */
	private static function render_connect_form() {
		?>
		<div class="cobro-ya-card">
			<h2><?php esc_html_e( 'Connect your store', 'cobro-ya' ); ?></h2>
			<p>
				<?php esc_html_e( 'Create a live API key in portal.pey.mx and paste it here.', 'cobro-ya' ); ?>
				<a href="<?php echo esc_url( self::pey_docs_url( '/docs/tutorials/getting-started/create-an-api-key/' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See the pey guide', 'cobro-ya' ); ?> <span aria-hidden="true">&#8599;</span><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'cobro-ya' ); ?></span></a>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cobro_ya_connect">
				<?php wp_nonce_field( 'cobro_ya_connect' ); ?>
				<?php if ( '' === self::api_url() ) : ?>
					<p>
						<label for="cobro-ya-api-url"><?php esc_html_e( 'Backend URL', 'cobro-ya' ); ?></label><br>
						<input type="url" id="cobro-ya-api-url" name="api_url" class="regular-text code" required placeholder="https://api.example.com">
					</p>
				<?php endif; ?>
				<p>
					<label for="cobro-ya-api-key"><?php esc_html_e( 'pey API key', 'cobro-ya' ); ?></label><br>
					<input type="password" id="cobro-ya-api-key" name="pey_api_key" class="regular-text code" required autocomplete="off">
				</p>
				<?php submit_button( __( 'Connect', 'cobro-ya' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders the setup checklist of a connected store, with the action of each pending step.
	 *
	 * @param array $settings Stored settings.
	 * @return void
	 */
	private static function render_steps( array $settings ) {
		$webhook_ready = (bool) $settings['webhook_configured'];
		$gateway_ready = self::is_gateway_enabled();
		$all_ready     = $webhook_ready && false !== $gateway_ready;
		?>
		<?php if ( $all_ready ) : ?>
			<p class="cobro-ya-ready">&#10003; <?php esc_html_e( 'Ready to receive payments', 'cobro-ya' ); ?></p>
		<?php endif; ?>
		<ol class="cobro-ya-steps">
			<li class="is-done">
				<strong><?php esc_html_e( 'Store connected with pey', 'cobro-ya' ); ?></strong>
			</li>
			<li class="<?php echo esc_attr( $webhook_ready ? 'is-done' : 'is-current' ); ?>">
				<strong><?php esc_html_e( 'Payment notifications from pey', 'cobro-ya' ); ?></strong>
				<?php if ( ! $webhook_ready ) : ?>
					<ol class="cobro-ya-substeps">
						<li>
							<button type="button" class="button" data-cobro-ya-copy="<?php echo esc_attr( $settings['webhook_url'] ); ?>" data-copied-label="<?php esc_attr_e( 'Copied!', 'cobro-ya' ); ?>">
								<?php esc_html_e( 'Copy webhook URL', 'cobro-ya' ); ?>
							</button>
						</li>
						<li>
							<?php
							echo wp_kses(
								__( 'In portal.pey.mx go to <strong>Developer</strong>, click the <strong>&#9881;</strong> of your API key, paste the URL and press <strong>Create Webhook</strong>.', 'cobro-ya' ),
								array( 'strong' => array() )
							);
							?>
						</li>
						<li>
							<?php esc_html_e( 'pey then shows a signing secret that starts with whsec_. Paste it here:', 'cobro-ya' ); ?>
							<?php self::render_webhook_secret_form( __( 'Save secret', 'cobro-ya' ), 'primary' ); ?>
						</li>
					</ol>
					<p>
						<?php esc_html_e( 'Can\'t find it?', 'cobro-ya' ); ?>
						<a href="<?php echo esc_url( self::pey_docs_url( '/docs/tutorials/getting-started/set-up-webhooks/' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See the pey guide', 'cobro-ya' ); ?> <span aria-hidden="true">&#8599;</span><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'cobro-ya' ); ?></span></a>
					</p>
				<?php endif; ?>
			</li>
			<?php if ( null !== $gateway_ready ) : ?>
				<li class="<?php echo esc_attr( $gateway_ready ? 'is-done' : ( $webhook_ready ? 'is-current' : '' ) ); ?>">
					<strong><?php esc_html_e( 'CoDi enabled at checkout', 'cobro-ya' ); ?></strong>
					<?php if ( ! $gateway_ready ) : ?>
						<p>
							<a class="button<?php echo $webhook_ready ? ' button-primary' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . Cobro_Ya_Orders::GATEWAY_ID ) ); ?>">
								<?php esc_html_e( 'Open the WooCommerce payment settings', 'cobro-ya' ); ?>
							</a>
						</p>
					<?php endif; ?>
				</li>
			<?php endif; ?>
		</ol>
		<?php
	}

	/**
	 * Renders the collapsed advanced section: identifiers, webhook URL, secret and key replacement, and disconnection.
	 *
	 * @param array $settings Stored settings.
	 * @return void
	 */
	private static function render_advanced( array $settings ) {
		?>
		<details class="cobro-ya-advanced">
			<summary><?php esc_html_e( 'Advanced settings', 'cobro-ya' ); ?></summary>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Store ID', 'cobro-ya' ); ?></th>
					<td><code><?php echo esc_html( $settings['merchant_id'] ); ?></code></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Webhook URL', 'cobro-ya' ); ?></th>
					<td>
						<code><?php echo esc_html( $settings['webhook_url'] ); ?></code>
						<button type="button" class="button button-small" data-cobro-ya-copy="<?php echo esc_attr( $settings['webhook_url'] ); ?>" data-copied-label="<?php esc_attr_e( 'Copied!', 'cobro-ya' ); ?>">
							<?php esc_html_e( 'Copy', 'cobro-ya' ); ?>
						</button>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cobro-ya-backend-url"><?php esc_html_e( 'Backend', 'cobro-ya' ); ?></label></th>
					<td>
						<?php if ( defined( 'COBRO_YA_API_URL' ) ) : ?>
							<code><?php echo esc_html( self::api_url() ); ?></code>
							<p class="description"><?php esc_html_e( 'Set by the COBRO_YA_API_URL constant in wp-config.php.', 'cobro-ya' ); ?></p>
						<?php else : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="cobro_ya_api_url">
								<?php wp_nonce_field( 'cobro_ya_api_url' ); ?>
								<input type="url" id="cobro-ya-backend-url" name="api_url" class="regular-text code" required value="<?php echo esc_attr( self::api_url() ); ?>">
								<?php submit_button( __( 'Change', 'cobro-ya' ), 'secondary', 'submit', false ); ?>
								<p class="description"><?php esc_html_e( 'Change it only if you run your own backend, for example a local one or one on your own domain. If the webhook URL changes, update it in pey afterwards.', 'cobro-ya' ); ?></p>
							</form>
						<?php endif; ?>
					</td>
				</tr>
				<?php if ( $settings['webhook_configured'] ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Webhook signing secret', 'cobro-ya' ); ?></th>
						<td>
							<?php self::render_webhook_secret_form( __( 'Change secret', 'cobro-ya' ), 'secondary' ); ?>
						</td>
					</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><label for="cobro-ya-new-api-key"><?php esc_html_e( 'pey API key', 'cobro-ya' ); ?></label></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="cobro_ya_api_key">
							<?php wp_nonce_field( 'cobro_ya_api_key' ); ?>
							<input type="password" id="cobro-ya-new-api-key" name="pey_api_key" class="regular-text code" required autocomplete="off">
							<?php submit_button( __( 'Replace key', 'cobro-ya' ), 'secondary', 'submit', false ); ?>
							<p class="description"><?php esc_html_e( 'Only if you regenerated or revoked your API key in pey. Your store ID and orders are kept; then set up the webhook of the new key.', 'cobro-ya' ); ?></p>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Disconnect', 'cobro-ya' ); ?></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-cobro-ya-confirm="<?php esc_attr_e( 'Disconnect this store? It will stop accepting CoDi payments until you connect it again.', 'cobro-ya' ); ?>">
							<input type="hidden" name="action" value="cobro_ya_disconnect">
							<?php wp_nonce_field( 'cobro_ya_disconnect' ); ?>
							<?php submit_button( __( 'Disconnect store', 'cobro-ya' ), 'delete', 'submit', false ); ?>
						</form>
					</td>
				</tr>
			</table>
		</details>
		<?php
	}

	/**
	 * Renders the form that sends the pey webhook signing secret to the backend.
	 *
	 * @param string $button_label Submit button text.
	 * @param string $button_type  "primary" or "secondary".
	 * @return void
	 */
	private static function render_webhook_secret_form( $button_label, $button_type ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="cobro_ya_webhook_secret">
			<?php wp_nonce_field( 'cobro_ya_webhook_secret' ); ?>
			<label class="screen-reader-text" for="cobro-ya-webhook-secret-<?php echo esc_attr( $button_type ); ?>"><?php esc_html_e( 'Webhook signing secret', 'cobro-ya' ); ?></label>
			<input type="password" id="cobro-ya-webhook-secret-<?php echo esc_attr( $button_type ); ?>" name="webhook_secret" class="regular-text code" required autocomplete="off" placeholder="whsec_...">
			<?php submit_button( $button_label, $button_type, 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Returns a page of the pey docs, in Spanish for Spanish locales and in English otherwise.
	 *
	 * @param string $path Path of the page, starting with /docs/.
	 * @return string
	 */
	private static function pey_docs_url( $path ) {
		return 0 === strpos( determine_locale(), 'es' ) ? 'https://docs.pey.mx' . $path : 'https://docs.pey.mx/en' . $path;
	}

	/**
	 * Tells whether the CoDi gateway is enabled in WooCommerce.
	 *
	 * @return bool|null Null when WooCommerce is not active.
	 */
	private static function is_gateway_enabled() {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return null;
		}

		$gateway_settings = get_option( 'woocommerce_' . Cobro_Ya_Orders::GATEWAY_ID . '_settings', array() );

		return is_array( $gateway_settings ) && isset( $gateway_settings['enabled'] ) && 'yes' === $gateway_settings['enabled'];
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
