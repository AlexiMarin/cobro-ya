<?php
/**
 * WooCommerce block checkout integration.
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Makes the CoDi gateway available in the block-based checkout.
 */
final class Cobro_Ya_Blocks_Integration extends AbstractPaymentMethodType {

	/**
	 * Payment method name, equal to the gateway id.
	 *
	 * @var string
	 */
	protected $name = Cobro_Ya_Orders::GATEWAY_ID;

	/**
	 * Loads the gateway settings.
	 *
	 * @return void
	 */
	public function initialize() {
		$settings       = get_option( 'woocommerce_' . Cobro_Ya_Orders::GATEWAY_ID . '_settings', array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	/**
	 * Tells whether the payment method is enabled. WooCommerce still checks the gateway availability on the server.
	 *
	 * @return bool
	 */
	public function is_active() {
		return 'yes' === $this->get_setting( 'enabled' ) && Cobro_Ya_Settings::is_connected();
	}

	/**
	 * Registers the script that renders the payment method in the checkout block.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'cobro-ya-blocks',
			COBRO_YA_URL . 'assets/js/blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			COBRO_YA_VERSION,
			true
		);

		return array( 'cobro-ya-blocks' );
	}

	/**
	 * Data available to the checkout script as getSetting( 'cobro_ya_data' ).
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'        => $this->get_setting( 'title', __( 'Pay with CoDi®', 'cobro-ya' ) ),
			'description'  => $this->get_setting( 'description', '' ),
			'methods'      => Cobro_Ya_Gateway::methods_from_settings( $this->settings ),
			'methodLabels' => Cobro_Ya_Gateway::customer_method_labels(),
			'methodsLabel' => __( 'How do you want to pay?', 'cobro-ya' ),
			'phoneLabel'   => __( 'Mobile number linked to your bank (10 digits)', 'cobro-ya' ),
			'phoneError'   => __( 'Enter the 10-digit mobile number linked to your bank.', 'cobro-ya' ),
			'supports'     => array( 'products' ),
		);
	}
}
