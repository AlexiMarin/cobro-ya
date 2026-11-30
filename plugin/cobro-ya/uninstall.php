<?php
/**
 * Removes the plugin settings when the plugin is deleted. Order notes and payment data stay on the orders.
 *
 * @package CobroYa
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'cobro_ya_settings' );
delete_option( 'woocommerce_cobro_ya_settings' );
