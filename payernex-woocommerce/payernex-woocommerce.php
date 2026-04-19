<?php
/**
 * Plugin Name:       PayerNex — Binance Pay C2C & USDT
 * Plugin URI:        https://github.com/umairabubakkar/payernex-woocommerce-plugin
 * Description:       Accept Binance Pay C2C, bank transfers, and TRC20/BEP20 USDT in WooCommerce via PayerNex. Non-custodial, zero monthly fees.
 * Version:           1.0.0
 * Author:            Umair Abubakkar
 * Author URI:        https://github.com/umairabubakkar
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       payernex-woocommerce
 * Domain Path:       /languages
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * WC tested up to:   9.5
 */

if (!defined('ABSPATH')) {
    exit;
}

define('PAYERNEX_WC_VERSION', '1.0.0');
define('PAYERNEX_WC_PATH', plugin_dir_path(__FILE__));
define('PAYERNEX_WC_URL', plugin_dir_url(__FILE__));
define('PAYERNEX_API_URL', 'https://payernex.com');

/**
 * Declare HPOS (High-Performance Order Storage) compatibility.
 * Must run before WooCommerce finishes initialising.
 */
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
    }
});

/**
 * Bootstrap the gateway after WooCommerce has loaded.
 */
add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    require_once PAYERNEX_WC_PATH . 'includes/class-payernex-logger.php';
    require_once PAYERNEX_WC_PATH . 'includes/class-payernex-api.php';
    require_once PAYERNEX_WC_PATH . 'includes/class-wc-gateway-payernex.php';
    require_once PAYERNEX_WC_PATH . 'includes/class-payernex-webhook.php';

    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'WC_Gateway_PayerNex';
        return $gateways;
    });

    add_action('woocommerce_api_payernex_webhook', ['Payernex_Webhook', 'handle']);
}, 11);

/**
 * Convenience link on the Plugins screen that jumps straight to the gateway settings.
 */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=payernex');
    array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'payernex-woocommerce') . '</a>');
    return $links;
});
