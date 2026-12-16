<?php
/**
 * Plugin bootstrap.
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wires every component of the plugin into WordPress and WooCommerce.
 */
final class Cobro_Ya_Plugin {

	/**
	 * Registers the hooks the plugin needs on every request.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_woocommerce_compatibility' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'load_woocommerce_integration' ) );
		add_action( 'plugins_loaded', array( 'Cobro_Ya_Admin', 'boot' ) );
		add_action( 'rest_api_init', array( 'Cobro_Ya_Rest', 'register_routes' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( COBRO_YA_FILE ), array( __CLASS__, 'add_action_links' ) );

		Cobro_Ya_Settings::boot();
		Cobro_Ya_Payments::boot();
	}

	/**
	 * Loads the bundled translations from languages/{locale}.l10n.php. WordPress resolves the .mo path to the PHP translation file when it exists.
	 *
	 * @return void
	 */
	public static function load_textdomain() {
		$locale = determine_locale();
		load_textdomain( 'cobro-ya', COBRO_YA_DIR . 'languages/' . $locale . '.mo', $locale );
	}

	/**
	 * Declares support for High-Performance Order Storage and the block-based checkout.
	 *
	 * @return void
	 */
	public static function declare_woocommerce_compatibility() {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return;
		}

		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', COBRO_YA_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', COBRO_YA_FILE, true );
	}

	/**
	 * Registers the payment gateway and its block checkout integration when WooCommerce is active.
	 *
	 * @return void
	 */
	public static function load_woocommerce_integration() {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}

		require_once COBRO_YA_DIR . 'includes/class-gateway.php';

		Cobro_Ya_Plans::boot();
		Cobro_Ya_Refunds::boot();

		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( __CLASS__, 'register_blocks_integration' ) );
	}

	/**
	 * Adds the CoDi gateway to the list of WooCommerce payment gateways.
	 *
	 * @param array $gateways Registered gateway class names.
	 * @return array
	 */
	public static function register_gateway( $gateways ) {
		$gateways[] = 'Cobro_Ya_Gateway';
		return $gateways;
	}

	/**
	 * Registers the gateway with the WooCommerce block-based checkout.
	 *
	 * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry Payment method registry.
	 * @return void
	 */
	public static function register_blocks_integration( $registry ) {
		require_once COBRO_YA_DIR . 'includes/class-blocks-integration.php';
		$registry->register( new Cobro_Ya_Blocks_Integration() );
	}

	/**
	 * Adds a "Settings" link next to the plugin on the Plugins screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public static function add_action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( Cobro_Ya_Settings::page_url() ),
			esc_html__( 'Settings', 'cobro-ya' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}
}
