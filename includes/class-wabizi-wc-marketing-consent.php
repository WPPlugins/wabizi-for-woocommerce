<?php
if (!defined('ABSPATH')) exit;

/** Optional marketing permission on the WooCommerce checkout (classic and block checkout). */
final class Wabizi_WC_Marketing_Consent {
    const KEY = 'wabizi_whatsapp_marketing_optin';
    const OFFER = 'wabizi_offers_requested';
    const BLOCK_FIELD = 'wabizi/whatsapp-offers';
    const DEFAULT_TEXT = 'Send me {store} offers and updates on WhatsApp. I can opt out anytime.';
    const SOURCES = ['classic_checkout_single_v2', 'block_checkout_v1', 'checkout_auto_v1'];

    private static function mode() {
        return Wabizi_WC_Followups::settings()['optin_mode'];
    }

    /** The checkbox text from the settings (or the default), with {store} replaced by the site name. */
    public static function text() {
        $text = trim((string)(Wabizi_WC_Followups::settings()['consent_text'] ?? '')) ?: self::DEFAULT_TEXT;
        $store = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES) ?: 'our store';
        return (string)apply_filters('wabizi_oe_consent_text', str_replace('{store}', $store, $text));
    }

    public function __construct() {
        add_filter('woocommerce_checkout_fields', [$this, 'fields'], 30);
        add_action('woocommerce_checkout_create_order', [$this, 'save_order'], 30, 2);
        add_action('woocommerce_checkout_order_created', [$this, 'save_customer'], 30);
        // Block Checkout (WooCommerce 8.9+): an optional checkbox under the order notes.
        add_action('woocommerce_init', [$this, 'register_block_field']);
        add_action('woocommerce_set_additional_field_value', [$this, 'save_block_field'], 10, 4);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'save_customer'], 30);
        add_action('woocommerce_store_api_checkout_update_order_meta', [$this, 'save_block_auto'], 30);
        add_action('show_user_profile', [$this, 'profile']);
        add_action('edit_user_profile', [$this, 'profile']);
        add_action('personal_options_update', [$this, 'save_profile']);
        add_action('edit_user_profile_update', [$this, 'save_profile']);
        // Fill a previously blank key without changing webhook settings or enabling sending.
        $settings = get_option('wabizi_oe_followups', []);
        if (is_array($settings) && empty($settings['consent_key'])) {
            $settings['consent_key'] = self::KEY;
            update_option('wabizi_oe_followups', $settings, false);
        }
    }

    public function fields($fields) {
        unset($fields['billing']['wabizi_offers_confirmed']);
        if (self::mode() === 'hidden') return $fields;
        $fields['billing'][self::OFFER] = [
            'type' => 'checkbox', 'label' => self::text(),
            'required' => false, 'priority' => 190,
            // Store owner's choice (Marketing Follow-ups tab); WooCommerce may still pre-fill a returning customer's last answer.
            'default' => self::mode() === 'ticked' ? 1 : 0,
            'class' => ['form-row-wide'],
        ];
        return $fields;
    }

    public static function decision($data) {
        $checked = function ($value) {
            return in_array($value, [true, 1, '1', 'yes', 'on'], true);
        };
        $requested = $checked($data[self::OFFER] ?? false);
        return ['optin' => $requested, 'optout' => !$requested];
    }

    public function save_order($order, $data) {
        if (self::mode() === 'hidden') { self::auto($order); return; }
        // Checkout integrations without these fields must not revoke existing permission.
        if (!array_key_exists(self::OFFER, $data)) return;
        self::record($order, self::decision($data)['optin'], 'classic_checkout_single_v2');
    }

    private static function record($order, $optin, $source) {
        $order->update_meta_data(self::KEY, $optin ? '1' : '0');
        $order->update_meta_data('wabizi_marketing_optout', $optin ? '0' : '1');
        $order->update_meta_data('wabizi_marketing_consent_source', $source);
        if ($optin) {
            $order->update_meta_data('wabizi_marketing_consent_at', gmdate('c'));
            $order->update_meta_data('wabizi_marketing_consent_text', ($source === 'checkout_auto_v1' ? 'Automatic at checkout (no box shown): ' : '') . self::text());
        }
    }

    /** "No box" mode: the order is opted in unless this customer opted out before. */
    private static function auto($order) {
        $user_id = (int)$order->get_customer_id();
        if ($user_id && get_user_meta($user_id, 'wabizi_marketing_optout', true) === '1') return;
        self::record($order, true, 'checkout_auto_v1');
    }

    public function save_block_auto($order) {
        if (self::mode() === 'hidden') self::auto($order);
    }

    public function register_block_field() {
        if (self::mode() === 'hidden') return;
        if (!function_exists('woocommerce_register_additional_checkout_field')) return;
        try {
            woocommerce_register_additional_checkout_field([
                'id' => self::BLOCK_FIELD, 'label' => self::text(), 'optionalLabel' => self::text(),
                'location' => 'order', 'type' => 'checkbox', 'required' => false,
            ]);
        } catch (Throwable $e) {
            // Older WooCommerce versions: the classic checkout box still works.
        }
    }

    public function save_block_field($key, $value, $group, $object) {
        if ($key !== self::BLOCK_FIELD || !$object instanceof WC_Order || self::mode() === 'hidden') return;
        self::record($object, in_array($value, [true, 1, '1', 'yes', 'on'], true), 'block_checkout_v1');
    }

    public function save_customer($order) {
        if (!in_array($order->get_meta('wabizi_marketing_consent_source', true), self::SOURCES, true)) return;
        $user_id = (int)$order->get_customer_id();
        if (!$user_id) return; // Guest permission stays on the order.
        if ($order->get_meta(self::KEY, true) === '1') {
            update_user_meta($user_id, self::KEY, '1');
            update_user_meta($user_id, 'wabizi_marketing_optout', '0');
            update_user_meta($user_id, 'wabizi_marketing_consent_at', $order->get_meta('wabizi_marketing_consent_at', true));
            update_user_meta($user_id, 'wabizi_marketing_consent_text', $order->get_meta('wabizi_marketing_consent_text', true));
        } elseif ($order->get_meta('wabizi_marketing_optout', true) === '1') {
            update_user_meta($user_id, self::KEY, '0');
            update_user_meta($user_id, 'wabizi_marketing_optout', '1');
        }
    }

    public function profile($user) {
        if (!current_user_can('manage_woocommerce') || !current_user_can('edit_user', $user->ID)) return;
        $value = get_user_meta($user->ID, self::KEY, true);
        $value = in_array($value, ['1', '0'], true) ? $value : '';
        if (get_user_meta($user->ID, 'wabizi_marketing_optout', true) === '1') $value = '0';
        echo '<h2>Wabizi WhatsApp Marketing</h2><table class="form-table"><tr><th><label for="wabizi_profile_optin">WhatsApp Marketing</label></th><td>';
        wp_nonce_field('wabizi_marketing_profile_' . $user->ID, 'wabizi_marketing_nonce');
        echo '<select id="wabizi_profile_optin" name="wabizi_profile_optin">';
        foreach (['' => 'Not recorded', '1' => 'Yes — recorded permission', '0' => 'No — opted out'] as $key => $label) {
            echo '<option value="' . esc_attr($key) . '" ' . selected($value, (string)$key, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select><p class="description">Select Yes only when you have recorded the customer’s permission. Not recorded excludes this customer from marketing follow-ups.</p>';
        echo '<p class="description">Meta key: <code>' . esc_html(self::KEY) . '</code></p></td></tr></table>';
    }

    public function save_profile($user_id) {
        if (!current_user_can('manage_woocommerce') || !current_user_can('edit_user', $user_id)) return;
        if (!isset($_POST['wabizi_marketing_nonce'], $_POST['wabizi_profile_optin'])) return;
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wabizi_marketing_nonce'])), 'wabizi_marketing_profile_' . $user_id)) return;
        $value = sanitize_text_field(wp_unslash($_POST['wabizi_profile_optin']));
        if (!in_array($value, ['', '1', '0'], true)) return;
        $old = get_user_meta($user_id, self::KEY, true);
        $optout = get_user_meta($user_id, 'wabizi_marketing_optout', true);
        if ($old === $value && (($value === '0' && $optout === '1') || ($value !== '0' && $optout !== '1'))) return;
        // Unknown is stored explicitly so an older order cannot grant permission.
        update_user_meta($user_id, self::KEY, $value);
        update_user_meta($user_id, 'wabizi_marketing_optout', $value === '0' ? '1' : '0');
        update_user_meta($user_id, 'wabizi_marketing_consent_source', 'admin_profile');
        update_user_meta($user_id, 'wabizi_marketing_preference_updated_at', gmdate('c'));
        update_user_meta($user_id, 'wabizi_marketing_preference_updated_by', get_current_user_id());
    }
}
