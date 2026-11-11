<?php
// Removes this plugin's settings and send history when it is deleted from WordPress > Plugins.
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

// Another copy (e.g. the older wabizi-woocommerce-order-events folder, or this one after a move) still uses the same settings.
if (!function_exists('get_plugins')) require_once ABSPATH . 'wp-admin/includes/plugin.php';
foreach (array_keys(get_plugins()) as $wabizi_oe_file) {
    if ($wabizi_oe_file !== WP_UNINSTALL_PLUGIN && in_array(basename($wabizi_oe_file), ['wabizi-for-woocommerce.php', 'wabizi-woocommerce-order-events.php'], true)) return;
}

global $wpdb;
foreach (['wabizi_oe_settings', 'wabizi_oe_followups', 'wabizi_oe_contact_sync', 'wabizi_oe_contact_sync_queue', 'wabizi_ac_settings', 'wabizi_ac_db_version'] as $wabizi_oe_option) {
    delete_option($wabizi_oe_option);
}
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('wabizi_oe_followup_') . '%'));
if (function_exists('as_unschedule_all_actions')) {
    foreach (['wabizi-order-events', 'wabizi-followups', 'wabizi-contact-sync', 'wabizi'] as $wabizi_oe_group) as_unschedule_all_actions('', [], $wabizi_oe_group);
}
wp_clear_scheduled_hook('wabizi_oe_followup_scan');
delete_metadata('user', 0, 'wabizi_oe_hide_more_from_team', '', true);
if (!class_exists('Wabizi_WC_Abandoned_Cart')) {
    // Saved abandoned carts (only when the old separate Abandoned Cart plugin is not using the table).
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}wabizi_abandoned_carts");
}
// Customer and order opt-in records stay: they are the store's consent history.
