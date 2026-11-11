<?php
/**
 * Plugin Name: Wabizi for WooCommerce
 * Description: Connects your WooCommerce store to Wabizi WhatsApp CRM: order updates, abandoned carts, marketing follow-ups and customer contacts.
 * Version: 0.2.35
 * Author: Wabizi
 * Author URI: https://wabizi.com/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wabizi-for-woocommerce
 * WC tested up to: 9.8
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 */

if (!defined('ABSPATH')) exit;

if (defined('WABIZI_OE_FILE') || class_exists('Wabizi_WC_Order_Events')) {
    // Another copy (e.g. the older wabizi-woocommerce-order-events folder) is already active.
    add_action('admin_notices', function () {
        if (!current_user_can('activate_plugins')) return;
        echo '<div class="notice notice-error"><p>' . esc_html__('Wabizi for WooCommerce is installed twice. Please deactivate and delete the older copy; your settings are kept.', 'wabizi-for-woocommerce') . '</p></div>';
    });
    return;
}
define('WABIZI_OE_FILE', __FILE__);
define('WABIZI_OE_VERSION', '0.2.35');

require_once __DIR__ . '/includes/class-wabizi-wc-order-events.php';

new Wabizi_WC_Order_Events();

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=wabizi-order-events')) . '">Settings</a>');
    return $links;
});

register_deactivation_hook(__FILE__, function () {
    // Stop the hourly check but keep "Enable follow-ups" as it was; it restarts when the plugin is active again.
    // (0.2.24 and earlier switched follow-ups off here, so moving to a new copy left them off.)
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('wabizi_oe_followup_scan', [], 'wabizi-followups');
    }
    wp_clear_scheduled_hook('wabizi_oe_followup_scan');
});
