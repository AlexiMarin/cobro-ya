<?php
/**
 * Plugin Name:          Cobro Ya
 * Description:          Accept CoDi payments in WordPress and WooCommerce through pey. Each store uses its own pey API key and receives the money in its own account.
 * Version:              0.4.2
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Author:               Cobro Ya
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          cobro-ya
 * Domain Path:          /languages
 * WC requires at least: 8.3
 *
 * @package CobroYa
 */

defined( 'ABSPATH' ) || exit;

define( 'COBRO_YA_VERSION', '0.4.2' );
define( 'COBRO_YA_FILE', __FILE__ );
define( 'COBRO_YA_DIR', plugin_dir_path( __FILE__ ) );
define( 'COBRO_YA_URL', plugin_dir_url( __FILE__ ) );
define( 'COBRO_YA_DEFAULT_API_URL', 'https://paga-ya-api.aleximarin.com' );

require_once COBRO_YA_DIR . 'includes/class-settings.php';
require_once COBRO_YA_DIR . 'includes/class-api-client.php';
require_once COBRO_YA_DIR . 'includes/class-orders.php';
require_once COBRO_YA_DIR . 'includes/class-plans.php';
require_once COBRO_YA_DIR . 'includes/class-refunds.php';
require_once COBRO_YA_DIR . 'includes/class-rest.php';
require_once COBRO_YA_DIR . 'includes/class-payments.php';
require_once COBRO_YA_DIR . 'includes/class-admin.php';
require_once COBRO_YA_DIR . 'includes/class-plugin.php';

Cobro_Ya_Plugin::boot();
