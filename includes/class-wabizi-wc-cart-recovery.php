<?php
if (!defined('ABSPATH')) exit;

/**
 * Abandoned carts (merged from the separate "Wabizi - WooCommerce Abandoned Cart" 0.1.4 plugin).
 * Captures the cart once the checkout has a phone number, and sends it to a Wabizi webhook
 * when no order follows within the delay. Same settings option, table and scheduled hook as
 * 0.1.4, so captured carts and settings carry over.
 */
final class Wabizi_WC_Cart_Recovery {
    const OPT = 'wabizi_ac_settings';
    const TABLE = 'wabizi_abandoned_carts';
    const ACTION = 'wabizi_ac_check_cart';
    const GROUP = 'wabizi';
    const DB_VERSION = '3';
    const MAX_REMINDERS = 4;
    const QUIET_START = 22; // No cart messages from 22:00 ...
    const QUIET_END = 9;    // ... to 09:00 store time, when "quiet night" is on.

    public function __construct() {
        add_action('admin_init', [$this, 'register_settings']);
        add_action('init', [__CLASS__, 'maybe_install'], 5);
        // Classic checkout.
        add_action('woocommerce_checkout_update_order_review', [$this, 'capture_checkout'], 20, 1);
        add_action('woocommerce_before_checkout_form', [$this, 'capture_existing_customer'], 20);
        // Block Checkout sends the address (with phone) through the Store API.
        add_action('woocommerce_store_api_cart_update_customer_from_request', [$this, 'capture_store_api'], 20, 2);
        // Any placed order (classic, block, admin or another plugin) closes the open cart.
        add_action('woocommerce_checkout_order_processed', [$this, 'converted_from_session'], 20, 3);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'converted_from_session'], 20);
        add_action('woocommerce_new_order', [$this, 'converted_by_phone'], 30, 2);
        add_action(self::ACTION, [$this, 'check_and_send'], 10, 1);
        add_action('template_redirect', [$this, 'recover_cart']);
        add_filter('woocommerce_rest_shop_coupon_object_query', [$this, 'hide_from_rest'], 10, 2);
    }

    /* ---------------------------------------------------------------- setup */

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    /** Creates the table on first use (also after updating from a plugin without it). */
    public static function maybe_install() {
        if (get_option('wabizi_ac_db_version') === self::DB_VERSION) return;
        global $wpdb;
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            token VARCHAR(64) NOT NULL,
            session_key VARCHAR(191) DEFAULT '',
            phone VARCHAR(32) DEFAULT '',
            customer_name VARCHAR(191) DEFAULT '',
            cart_json LONGTEXT NOT NULL,
            cart_total DECIMAL(18,2) DEFAULT 0,
            recovery_url TEXT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'pending',
            order_id BIGINT UNSIGNED DEFAULT 0,
            webhook_response LONGTEXT NULL,
            reminders_sent TINYINT UNSIGNED NOT NULL DEFAULT 0,
            coupon_code VARCHAR(40) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token (token),
            KEY session_key (session_key),
            KEY status (status)
        ) $charset;");
        update_option('wabizi_ac_db_version', self::DB_VERSION, true);
    }

    public static function settings() {
        $s = get_option(self::OPT, []);
        $s = wp_parse_args(is_array($s) ? $s : [], [
            'enabled' => 'yes', 'webhook_url' => '', 'delay_minutes' => 15, 'secret' => '', 'phone_format' => 'international',
            'more_hours' => [0, 0, 0], 'names' => [], 'quiet_night' => 'yes',
            'coupon_amounts' => null, 'coupon_type' => 'percent', 'coupon_hours' => 24,
        ]);
        if (!is_array($s['coupon_amounts'])) {
            // 0.2.30 had one amount "from reminder N on".
            $step = absint($s['coupon_step'] ?? 0);
            $s['coupon_amounts'] = [];
            for ($n = 1; $n <= self::MAX_REMINDERS; $n++) $s['coupon_amounts'][] = $step && $n >= $step ? (float)($s['coupon_amount'] ?? 0) : 0;
        }
        return $s;
    }

    public function register_settings() {
        register_setting('wabizi_ac_group', self::OPT, ['type' => 'array', 'sanitize_callback' => [$this, 'sanitize_settings'], 'default' => []]);
    }

    public function sanitize_settings($in) {
        $in = is_array($in) ? $in : [];
        $invalid = false;
        $url = Wabizi_WC_Order_Events::public_url($in['webhook_url'] ?? '', $invalid);
        if ($invalid) add_settings_error(self::OPT, 'url', 'The abandoned cart webhook URL is not valid and was not saved.');
        return [
            'enabled' => !empty($in['enabled']) ? 'yes' : 'no',
            'webhook_url' => $url,
            'delay_minutes' => min(10080, max(1, absint($in['delay_minutes'] ?? 15))),
            'secret' => sanitize_text_field($in['secret'] ?? ''),
            'phone_format' => ($in['phone_format'] ?? '') === 'national' ? 'national' : 'international',
            // Reminders 2-4: hours after the previous reminder; 0 = off.
            'more_hours' => array_map(function ($h) { return min(720, absint($h)); },
                array_slice(array_pad(array_values((array)($in['more_hours'] ?? [])), self::MAX_REMINDERS - 1, 0), 0, self::MAX_REMINDERS - 1)),
            'names' => array_map('sanitize_text_field', array_slice(array_values((array)($in['names'] ?? [])), 0, self::MAX_REMINDERS)),
            'quiet_night' => !empty($in['quiet_night']) ? 'yes' : 'no',
            // Discount per reminder (0 = no coupon in that reminder).
            'coupon_amounts' => array_map(function ($a) { return min(100000, max(0, round((float)$a, 2))); },
                array_slice(array_pad(array_values((array)($in['coupon_amounts'] ?? [])), self::MAX_REMINDERS, 0), 0, self::MAX_REMINDERS)),
            'coupon_type' => ($in['coupon_type'] ?? '') === 'fixed_cart' ? 'fixed_cart' : 'percent',
            'coupon_hours' => min(720, max(1, absint($in['coupon_hours'] ?? 24))),
        ];
    }

    /* ---------------------------------------------------------------- coupon */

    /** Coupon amount for reminder $number (0 = none). */
    private static function coupon_amount($number) {
        $amounts = (array)self::settings()['coupon_amounts'];
        return (float)($amounts[$number - 1] ?? 0);
    }

    /** A cart coupon that can still be used: exists, not expired, not used. */
    private static function usable_coupon($code) {
        if ($code === '' || !class_exists('WC_Coupon')) return null;
        $coupon = new WC_Coupon($code);
        if (!$coupon->get_id() || $coupon->get_usage_count() > 0) return null;
        $expires = $coupon->get_date_expires();
        return ($expires && $expires->getTimestamp() <= time()) ? null : $coupon;
    }

    /**
     * This cart's coupon for reminder $number: single use, cannot be combined with other coupons,
     * expires after coupon_hours. The same code is reused while its discount stays the same;
     * a bigger discount in a later reminder gets a new code and the old one is removed. '' when off.
     */
    private static function coupon_for($row, $number) {
        $s = self::settings();
        $amount = self::coupon_amount($number);
        if ($amount <= 0 || !class_exists('WC_Coupon') || (function_exists('wc_coupons_enabled') && !wc_coupons_enabled())) return '';
        $old = self::usable_coupon((string)($row->coupon_code ?? ''));
        if ($old && (float)$old->get_amount() === $amount && $old->get_discount_type() === $s['coupon_type']) return $row->coupon_code;
        $code = '';
        for ($try = 0; $try < 5 && $code === ''; $try++) {
            $candidate = 'CART' . strtoupper(wp_generate_password(6, false, false));
            if (!wc_get_coupon_id_by_code($candidate)) $code = $candidate;
        }
        if ($code === '') return '';
        $coupon = new WC_Coupon();
        $coupon->set_code($code);
        $coupon->set_discount_type($s['coupon_type']);
        $coupon->set_amount($amount);
        $coupon->set_individual_use(true); // No first-order or other coupons together with it.
        $coupon->set_usage_limit(1);
        $coupon->set_usage_limit_per_user(1);
        $coupon->set_date_expires(time() + (int)$s['coupon_hours'] * HOUR_IN_SECONDS);
        $coupon->set_description('Wabizi abandoned cart #' . (int)$row->id . ' (hidden from coupon lists)');
        $coupon->update_meta_data('_wabizi_cart_coupon', (int)$row->id);
        $coupon->save();
        if (!$coupon->get_id()) return '';
        if ($old) wp_delete_post($old->get_id(), true); // Only the newest offer stays valid.
        global $wpdb;
        $wpdb->update(self::table(), ['coupon_code' => $code], ['id' => $row->id]);
        $row->coupon_code = $code;
        return $code;
    }

    /** Applies this phone's unused cart coupon at checkout once per session, even without the link. */
    private static function apply_phone_coupon($phone) {
        if (!WC()->cart || !WC()->session || (function_exists('wc_coupons_enabled') && !wc_coupons_enabled())) return;
        global $wpdb;
        $code = (string)$wpdb->get_var($wpdb->prepare(
            "SELECT coupon_code FROM %i WHERE phone=%s AND coupon_code<>'' AND status IN ('pending','sent','replaced') ORDER BY id DESC LIMIT 1",
            self::table(), $phone));
        if ($code === '' || WC()->session->get('wabizi_ac_applied_' . $code) || !self::usable_coupon($code)) return;
        WC()->session->set('wabizi_ac_applied_' . $code, 1); // If the customer removes it, it is not added again.
        if (!WC()->cart->has_discount($code)) WC()->cart->apply_coupon($code);
    }

    /**
     * Keeps cart coupons out of coupon lists read through the WooCommerce REST API (apps such as MStore).
     * Apps usually connect with an admin key, so this applies to every REST request; they stay visible in WP admin.
     */
    public function hide_from_rest($args, $request = null) {
        if (!apply_filters('wabizi_ac_hide_coupons_in_rest', true, $request)) return $args;
        $args['meta_query'] = array_merge((array)($args['meta_query'] ?? []), [['key' => '_wabizi_cart_coupon', 'compare' => 'NOT EXISTS']]);
        return $args;
    }

    /** Deletes this plugin's cart coupons that expired more than 7 days ago (at most 50 per day). */
    private static function cleanup_coupons() {
        if (get_transient('wabizi_ac_coupon_cleanup')) return;
        set_transient('wabizi_ac_coupon_cleanup', 1, DAY_IN_SECONDS);
        $ids = get_posts(['post_type' => 'shop_coupon', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => 50,
            'meta_query' => [
                ['key' => '_wabizi_cart_coupon', 'compare' => 'EXISTS'],
                ['key' => 'date_expires', 'value' => time() - 7 * DAY_IN_SECONDS, 'compare' => '<', 'type' => 'NUMERIC'],
            ]]);
        foreach ($ids as $id) wp_delete_post($id, true);
    }

    /** Minutes to wait before each reminder: [first, second, ...]. Later ones stop at the first that is off. */
    private static function delays() {
        $s = self::settings();
        $out = [max(1, absint($s['delay_minutes']))];
        foreach ((array)$s['more_hours'] as $hours) {
            if (absint($hours) < 1) break;
            $out[] = absint($hours) * 60;
        }
        return $out;
    }

    private static function reminder_name($number) {
        $names = (array)self::settings()['names'];
        $name = trim((string)($names[$number - 1] ?? ''));
        return $name !== '' ? $name : 'cart_reminder_' . $number;
    }

    /** Timestamp to send at: $at, moved to the next morning when it falls in the quiet night hours. */
    private static function not_at_night($at) {
        if (self::settings()['quiet_night'] !== 'yes') return $at;
        $time = (new DateTimeImmutable('@' . $at))->setTimezone(wp_timezone());
        $hour = (int)$time->format('G');
        if ($hour >= self::QUIET_START) $time = $time->modify('+1 day');
        elseif ($hour >= self::QUIET_END) return $at;
        return $time->setTime(self::QUIET_END, wp_rand(0, 29), 0)->getTimestamp();
    }

    private static function active() {
        $s = self::settings();
        return $s['enabled'] === 'yes' && $s['webhook_url'] !== '';
    }

    /* ---------------------------------------------------------------- capture */

    public function capture_checkout($post_data) {
        parse_str((string)$post_data, $data);
        $country = $data['billing_country'] ?? '';
        $name = trim(($data['billing_first_name'] ?? '') . ' ' . ($data['billing_last_name'] ?? ''));
        $this->capture($data['billing_phone'] ?? '', $name, $country);
    }

    public function capture_existing_customer() {
        if (!WC()->customer) return;
        $customer = WC()->customer;
        $phone = $customer->get_billing_phone();
        if ($phone === '' && $customer->get_id()) $phone = Wabizi_WC_Phone::from_user($customer->get_id());
        $this->capture($phone, $customer->get_billing_first_name() . ' ' . $customer->get_billing_last_name(), $customer->get_billing_country());
    }

    public function capture_store_api($customer, $request = null) {
        if (!$customer) return;
        $phone = $customer->get_billing_phone() ?: $customer->get_shipping_phone();
        $this->capture($phone, $customer->get_billing_first_name() . ' ' . $customer->get_billing_last_name(),
            $customer->get_billing_country() ?: $customer->get_shipping_country());
    }

    private function capture($phone, $name = '', $country = '') {
        if (!self::active() || !function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) return;
        $phone = Wabizi_WC_Phone::normalize($phone, $country);
        if ($phone === '') return;
        $session_key = WC()->session ? (string)WC()->session->get_customer_id() : '';
        if ($session_key === '') return;
        // Logged-in customers who opted out of marketing are not followed up.
        $user_id = get_current_user_id();
        if ($user_id && get_user_meta($user_id, 'wabizi_marketing_optout', true) === '1') return;
        self::apply_phone_coupon($phone);

        $items = [];
        foreach (WC()->cart->get_cart() as $cart_item) {
            $product = $cart_item['data'] ?? null;
            if (!$product || !is_a($product, 'WC_Product')) continue;
            $image_id = $product->get_image_id();
            if (!$image_id && $product->get_parent_id()) {
                $parent = wc_get_product($product->get_parent_id());
                $image_id = $parent ? $parent->get_image_id() : 0;
            }
            $items[] = [
                'product_id' => (int)($cart_item['product_id'] ?? $product->get_id()),
                'variation_id' => (int)($cart_item['variation_id'] ?? 0),
                'variation' => is_array($cart_item['variation'] ?? null) ? $cart_item['variation'] : [],
                'name' => $product->get_name(),
                'quantity' => (int)($cart_item['quantity'] ?? 1),
                'price' => (string)wc_get_price_to_display($product),
                'image' => $image_id ? (string)wp_get_attachment_image_url($image_id, 'full') : '',
            ];
        }
        if (!$items) return;

        global $wpdb;
        $table = self::table();
        $existing = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i WHERE session_key=%s AND status='pending' ORDER BY id DESC LIMIT 1", $table, $session_key));
        $token = $existing ? $existing->token : wp_generate_password(32, false, false);
        $now = current_time('mysql');
        $row = [
            'token' => $token, 'session_key' => $session_key, 'phone' => $phone,
            'customer_name' => Wabizi_WC_Phone::clean_name(sanitize_text_field($name)),
            'cart_json' => wp_json_encode($items),
            'cart_total' => (float)WC()->cart->get_total('edit'),
            'recovery_url' => add_query_arg('wabizi_recover_cart', rawurlencode($token), wc_get_checkout_url()),
            'status' => 'pending', 'updated_at' => $now,
        ];
        if ($existing) {
            $wpdb->update($table, $row, ['id' => $existing->id]);
            $id = (int)$existing->id;
        } else {
            // A new cart replaces this customer's earlier one; its remaining reminders stop.
            $wpdb->query($wpdb->prepare(
                "UPDATE %i SET status='replaced', updated_at=%s WHERE status='sent' AND (session_key=%s OR phone=%s)", $table, $now, $session_key, $phone));
            $row['created_at'] = $now;
            $row['coupon_code'] = (string)$wpdb->get_var($wpdb->prepare(
                "SELECT coupon_code FROM %i WHERE phone=%s AND coupon_code<>'' AND status IN ('sent','replaced') ORDER BY id DESC LIMIT 1", $table, $phone));
            $wpdb->insert($table, $row);
            $id = (int)$wpdb->insert_id;
        }
        if (!$id) return;

        // The delay counts from the latest checkout activity.
        $delay = max(1, absint(self::settings()['delay_minutes'])) * MINUTE_IN_SECONDS;
        as_unschedule_all_actions(self::ACTION, [$id], self::GROUP);
        as_schedule_single_action(self::not_at_night(time() + $delay), self::ACTION, [$id], self::GROUP);
    }

    /* ---------------------------------------------------------------- conversion */

    public function converted_from_session($order, $posted = null, $order_obj = null) {
        $order = $order_obj ?: (is_object($order) ? $order : wc_get_order($order));
        if (!$order || !function_exists('WC') || empty(WC()->session)) return;
        $session_key = (string)WC()->session->get_customer_id();
        if ($session_key === '') return;
        global $wpdb;
        $table = self::table();
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status='converted', order_id=%d, updated_at=%s WHERE session_key=%s AND status IN ('pending','sent')", $table,
            $order->get_id(), current_time('mysql'), $session_key));
    }

    /** An order from the same phone (e.g. placed later from another device) also closes the cart. */
    public function converted_by_phone($order_id, $order = null) {
        $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);
        if (!$order || in_array($order->get_status(), Wabizi_WC_Order_Events::DRAFT_STATUSES, true)) return;
        $phone = Wabizi_WC_Phone::from_order($order);
        if ($phone === '') return;
        global $wpdb;
        $table = self::table();
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status='converted', order_id=%d, updated_at=%s WHERE phone=%s AND status IN ('pending','sent')", $table,
            $order->get_id(), current_time('mysql'), $phone));
    }

    /* ---------------------------------------------------------------- send */

    private static function payload($row) {
        $items = json_decode($row->cart_json, true);
        if (!is_array($items) || !$items) return null;
        $first = $items[0];
        $products = [];
        $total_quantity = 0;
        foreach ($items as $item) {
            $key = (int)($item['product_id'] ?? 0) . ':' . (int)($item['variation_id'] ?? 0);
            if (!isset($products[$key])) $products[$key] = ['name' => (string)($item['name'] ?? ''), 'quantity' => 0];
            $products[$key]['quantity'] += (int)($item['quantity'] ?? 0);
            $total_quantity += (int)($item['quantity'] ?? 0);
        }
        $names = [];
        foreach ($products as $product) if ($product['name'] !== '') $names[] = $product['name'] . ' - ' . $product['quantity'];
        // Rows captured by 0.1.4 hold only digits; normalise them the same way.
        $phone = Wabizi_WC_Phone::normalize($row->phone);
        $image = (string)($first['image'] ?? '');
        if ($image === '') {
            $followups = Wabizi_WC_Followups::settings();
            $image = (string)$followups['banner_url'];
        }
        $name = Wabizi_WC_Phone::clean_name($row->customer_name);
        return [
            'event' => 'abandoned_cart',
            'phone' => Wabizi_WC_Phone::for_wabizi($phone, self::settings()['phone_format']),
            'phone_international' => $phone,
            'customer_name' => $name ?: 'Customer',
            'first_name' => $name ? strtok($name, ' ') : 'Customer',
            'cart_total' => (string)$row->cart_total,
            'currency' => get_woocommerce_currency(),
            'product_name' => (string)($first['name'] ?? ''),
            'product_names' => implode(', ', $names),
            'total_products' => count($products),
            'total_quantity' => $total_quantity,
            'product_image' => $image,
            'quantity' => (int)($first['quantity'] ?? 1),
            'recovery_url' => (string)$row->recovery_url,
            // For a WhatsApp dynamic URL button: https://yourstore.com/checkout/?wabizi_recover_cart={{1}}
            'recovery_token' => (string)$row->token,
            'items' => $items,
            'reminder_number' => (int)($row->reminders_sent ?? 0) + 1,
            'reminder_name' => self::reminder_name((int)($row->reminders_sent ?? 0) + 1),
        ] + self::coupon_fields($row);
    }

    /** coupon_code / coupon_discount / coupon_expiry for the payload (empty strings when no coupon). */
    private static function coupon_fields($row) {
        $code = self::coupon_for($row, (int)($row->reminders_sent ?? 0) + 1);
        $out = ['coupon_code' => $code, 'coupon_discount' => '', 'coupon_expiry' => ''];
        if ($code === '') return $out;
        $coupon = new WC_Coupon($code);
        $amount = (float)$coupon->get_amount();
        $amount_text = rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
        $out['coupon_discount'] = $coupon->get_discount_type() === 'percent'
            ? $amount_text . '%' : html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8') . $amount_text;
        $expires = $coupon->get_date_expires();
        if ($expires) $out['coupon_expiry'] = wp_date('j M, g:i A', $expires->getTimestamp());
        return $out;
    }

    private static function post($payload) {
        $s = self::settings();
        $secret = $s['secret'];
        if ($secret === '') {
            $main = get_option('wabizi_oe_settings', []);
            $secret = is_array($main) ? (string)($main['secret'] ?? '') : '';
        }
        $headers = ['Content-Type' => 'application/json'];
        if ($secret !== '') $headers['X-Wabizi-Secret'] = $secret;
        return wp_safe_remote_post($s['webhook_url'], [
            'timeout' => 20, 'redirection' => 0, 'headers' => $headers,
            'body' => wp_json_encode(apply_filters('wabizi_ac_payload', $payload)), 'data_format' => 'body',
        ]);
    }

    public function check_and_send($id) {
        global $wpdb;
        $table = self::table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d", $table, absint($id)));
        if (!$row || !in_array($row->status, ['pending', 'sent'], true) || !self::active()) return;
        $delays = self::delays();
        $done = (int)($row->reminders_sent ?? 0);
        if ($done >= count($delays) || ($row->status === 'sent' && $done < 1)) return;
        $at = self::not_at_night(time());
        if ($at > time() + 60) { // Night time: wait for the morning.
            as_schedule_single_action($at, self::ACTION, [(int)$row->id], self::GROUP);
            return;
        }
        self::cleanup_coupons();
        $payload = self::payload($row);
        if (!$payload || $payload['phone'] === '') return;

        $retried = strpos((string)($row->webhook_response ?? ''), 'RETRIED') === 0;
        $res = self::post($payload);
        $code = is_wp_error($res) ? 0 : (int)wp_remote_retrieve_response_code($res);
        $ok = $code >= 200 && $code < 300;
        $wpdb->update($table, [
            'status' => $ok || $done ? 'sent' : 'pending',
            'reminders_sent' => $ok ? $done + 1 : $done,
            'webhook_response' => is_wp_error($res) ? $res->get_error_message() : 'HTTP ' . $code . ' ' . substr((string)wp_remote_retrieve_body($res), 0, 4000),
            'updated_at' => current_time('mysql'),
        ], ['id' => $row->id]);
        // Next reminder, unless the customer orders first (the order marks the cart converted).
        if ($ok && isset($delays[$done + 1])) {
            as_schedule_single_action(self::not_at_night(time() + $delays[$done + 1] * MINUTE_IN_SECONDS), self::ACTION, [(int)$row->id], self::GROUP);
        }
        // One retry after 15 minutes for network errors and Wabizi server errors.
        if (!$ok && ($code === 0 || $code >= 500) && !$retried) {
            $wpdb->update($table, ['webhook_response' => 'RETRIED ' . ($code ? 'HTTP ' . $code : 'network error')], ['id' => $row->id]);
            as_schedule_single_action(time() + 15 * MINUTE_IN_SECONDS, self::ACTION, [(int)$row->id], self::GROUP);
        }
    }

    /* ---------------------------------------------------------------- recovery link */

    public function recover_cart() {
        if (!isset($_GET['wabizi_recover_cart']) || !function_exists('WC')) return;
        nocache_headers(); // Never let a page cache serve this request or the redirect.
        // The token is 32 letters/digits. Also accept a full cart link pasted into a template variable by mistake.
        $raw = rawurldecode(sanitize_text_field(wp_unslash($_GET['wabizi_recover_cart'])));
        $token = preg_match_all('/[A-Za-z0-9]{32}/', $raw, $m) ? end($m[0]) : '';
        global $wpdb;
        $table = self::table();
        $row = $token !== '' ? $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE token=%s LIMIT 1", $table, $token)) : null;
        if (!WC()->cart && function_exists('wc_load_cart')) wc_load_cart();
        // A first visit from another phone or browser has no WooCommerce session yet; start one before filling the cart.
        if (WC()->session && !WC()->session->has_session()) WC()->session->set_customer_session_cookie(true);
        $items = $row ? json_decode($row->cart_json, true) : null;
        if (!is_array($items) || !$items) {
            self::log('RESTORE_FAILED ' . ($token === '' ? 'no token in link (value: ' . substr($raw, 0, 60) . ')' : 'cart not found for token ' . substr($token, 0, 6) . '...'), 'warning');
            if (WC()->session) wc_add_notice('This cart link is not valid any more. Please add the products again.', 'notice');
            wp_safe_redirect(wc_get_cart_url());
            exit;
        }
        if (WC()->cart && WC()->session) {
            WC()->cart->empty_cart();
            $restored = 0; $failed = [];
            foreach ($items as $item) {
                $product_id = absint($item['product_id'] ?? 0);
                $variation_id = absint($item['variation_id'] ?? 0);
                $variation = is_array($item['variation'] ?? null) ? $item['variation'] : [];
                // Older captures stored the variation ID in both fields.
                if ($variation_id && $product_id === $variation_id) {
                    $variation_product = wc_get_product($variation_id);
                    if ($variation_product && $variation_product->is_type('variation')) {
                        $product_id = $variation_product->get_parent_id();
                        if (!$variation) $variation = $variation_product->get_variation_attributes();
                    }
                }
                if (WC()->cart->add_to_cart($product_id, max(1, absint($item['quantity'] ?? 1)), $variation_id, $variation)) $restored++;
                else $failed[] = $product_id . ($variation_id ? '/' . $variation_id : '');
            }
            self::log('RESTORED cart #' . (int)$row->id . ' ' . $restored . ' of ' . count($items) . ' products' . ($failed ? ' (not added: ' . implode(', ', $failed) . ')' : ''),
                $restored ? 'info' : 'warning');
            if ($restored) {
                WC()->cart->calculate_totals();
                WC()->cart->set_session();
                if ($restored < count($items)) wc_add_notice('Some saved products could not be restored. Please check their availability.', 'notice');
                if (!empty($row->coupon_code) && !WC()->cart->has_discount($row->coupon_code)) WC()->cart->apply_coupon($row->coupon_code);
            } else {
                wc_add_notice('The saved products could not be added to your cart. Please check their availability.', 'error');
            }
        }
        wp_safe_redirect(wc_get_checkout_url());
        exit;
    }

    private static function log($message, $level = 'info') {
        if (function_exists('wc_get_logger')) wc_get_logger()->log($level, $message, ['source' => 'wabizi-cart']);
    }

    /* ---------------------------------------------------------------- admin */

    private static function counts() {
        global $wpdb;
        $table = self::table();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT status, COUNT(*) AS n FROM %i WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY status", $table));
        $out = ['pending' => 0, 'sent' => 0, 'converted' => 0, 'replaced' => 0];
        foreach ((array)$rows as $r) $out[$r->status] = (int)$r->n;
        return $out;
    }

    public static function render_page() {
        $s = self::settings();
        $o = esc_attr(self::OPT);
        $c = self::counts();
        ?>
        <div class="wrap"><h1>Wabizi – Abandoned Cart</h1>
        <?php Wabizi_WC_Order_Events::tabs('cart'); settings_errors(self::OPT); ?>
        <p>When a customer enters a phone number at checkout but does not place the order, the cart is sent to your Wabizi webhook after the delay. If any order with that phone is placed first, nothing is sent.</p>
        <p class="description">Last 30 days: <?php echo (int)$c['pending']; ?> waiting, <?php echo (int)$c['sent']; ?> sent to Wabizi, <?php echo (int)$c['converted']; ?> ordered.</p>
        <form method="post" action="options.php"><?php settings_fields('wabizi_ac_group'); ?>
        <table class="form-table">
        <tr><th>Enable</th><td><label><input type="checkbox" name="<?php echo esc_attr($o); ?>[enabled]" value="1" <?php checked($s['enabled'], 'yes'); ?>> Send abandoned carts to Wabizi</label></td></tr>
        <tr><th>Wabizi webhook URL</th><td><input class="regular-text" type="url" name="<?php echo esc_attr($o); ?>[webhook_url]" value="<?php echo esc_attr($s['webhook_url']); ?>" placeholder="https://wabizi.com/api/webhook/webhook/..."></td></tr>
        <tr><th>Reminder 1</th><td><input type="number" min="1" max="10080" style="width:90px" name="<?php echo esc_attr($o); ?>[delay_minutes]" value="<?php echo esc_attr($s['delay_minutes']); ?>"> minutes after the customer leaves the checkout
            &nbsp; name <input type="text" style="width:170px" name="<?php echo esc_attr($o); ?>[names][0]" value="<?php echo esc_attr($s['names'][0] ?? ''); ?>" placeholder="cart_reminder_1">
            <p class="description">For a test use 2 minutes; afterwards 30 to 60 minutes works well.</p></td></tr>
        <?php for ($i = 0; $i < self::MAX_REMINDERS - 1; $i++) : ?>
        <tr><th>Reminder <?php echo (int)($i + 2); ?></th><td><input type="number" min="0" max="720" style="width:90px" name="<?php echo esc_attr($o); ?>[more_hours][<?php echo (int)$i; ?>]" value="<?php echo esc_attr($s['more_hours'][$i] ?? 0); ?>"> hours after reminder <?php echo (int)($i + 1); ?> (0 = off)
            &nbsp; name <input type="text" style="width:170px" name="<?php echo esc_attr($o); ?>[names][<?php echo (int)($i + 1); ?>]" value="<?php echo esc_attr($s['names'][$i + 1] ?? ''); ?>" placeholder="cart_reminder_<?php echo (int)($i + 2); ?>">
            <?php if ($i === 0) : ?><p class="description">Example: 24 hours, then 48, then 72. Reminders stop as soon as the customer places an order or starts a new cart.</p><?php endif; ?></td></tr>
        <?php endfor; ?>
        <tr><th>Discount coupon</th><td>
            <?php for ($n = 1; $n <= self::MAX_REMINDERS; $n++) : ?>
            Reminder <?php echo (int)$n; ?>: <input type="number" min="0" step="0.01" style="width:80px" name="<?php echo esc_attr($o); ?>[coupon_amounts][]" value="<?php echo esc_attr($s['coupon_amounts'][$n - 1] ?? 0); ?>"> &nbsp;
            <?php endfor; ?>
            <select name="<?php echo esc_attr($o); ?>[coupon_type]">
                <option value="percent" <?php selected($s['coupon_type'], 'percent'); ?>>% off</option>
                <option value="fixed_cart" <?php selected($s['coupon_type'], 'fixed_cart'); ?>><?php echo esc_html(html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8')); ?> off</option>
            </select>
            &nbsp; expires after <input type="number" min="1" max="720" style="width:80px" name="<?php echo esc_attr($o); ?>[coupon_hours]" value="<?php echo esc_attr($s['coupon_hours']); ?>"> hours
            <p class="description">0 = no coupon in that reminder. Example: 0, 0, 4, 10 (reminder 3 offers 4%, reminder 4 offers 10%). Each cart gets its own code (e.g. CARTX7K2QP): one use only, cannot be combined with any other coupon, and a bigger offer replaces the earlier code. It is applied automatically when the customer opens the cart link or reaches checkout with the same phone. Cart coupons are hidden from coupon lists that apps read through the WooCommerce API. Template variables: <code>{{{coupon_code}}}</code> <code>{{{coupon_discount}}}</code> <code>{{{coupon_expiry}}}</code>.</p></td></tr>
        <tr><th>Quiet at night</th><td><label><input type="checkbox" name="<?php echo esc_attr($o); ?>[quiet_night]" value="1" <?php checked($s['quiet_night'], 'yes'); ?>> No cart messages between 22:00 and 09:00; they go out next morning</label></td></tr>
        <tr><th>Phone format</th><td><select name="<?php echo esc_attr($o); ?>[phone_format]">
            <option value="international" <?php selected($s['phone_format'], 'international'); ?>>With country code (e.g. 919876543210)</option>
            <option value="national" <?php selected($s['phone_format'], 'national'); ?>>Without country code</option>
        </select></td></tr>
        <tr><th>Webhook secret (optional)</th><td><input class="regular-text" type="password" autocomplete="new-password" name="<?php echo esc_attr($o); ?>[secret]" value="<?php echo esc_attr($s['secret']); ?>"><p class="description">Sent as the X-Wabizi-Secret header. Empty uses the Order Events secret.</p></td></tr>
        </table><?php submit_button(); ?></form>
        <h2>Wabizi flow</h2>
        <p><strong>Important:</strong> the flow must start with <em>Webhook Automation</em>, connected to the next node, or Wabizi receives the data but sends nothing. Initial Node phone path: <code>{{{phone}}}</code>. Variables: <code>{{{customer_name}}}</code> <code>{{{first_name}}}</code> <code>{{{product_name}}}</code> <code>{{{product_names}}}</code> <code>{{{total_products}}}</code> <code>{{{total_quantity}}}</code> <code>{{{quantity}}}</code> <code>{{{cart_total}}}</code> <code>{{{currency}}}</code> <code>{{{recovery_url}}}</code> <code>{{{recovery_token}}}</code> <code>{{{reminder_number}}}</code> (1 to 4) <code>{{{reminder_name}}}</code>. Link button in a WhatsApp template: dynamic URL <code><?php echo esc_html(wc_get_checkout_url()); ?>?wabizi_recover_cart={{1}}</code> with <code>{{1}}</code> = <code>{{{recovery_token}}}</code>. It opens the checkout with the cart and the coupon filled in. For a different message per reminder, add a Condition Router on <code>{{{reminder_name}}}</code> with one approved template per name. Image header: <code>{{{product_image}}}</code> (falls back to the default banner from Marketing Follow-ups; WhatsApp accepts JPG or PNG only).</p>
        </div>
        <?php
    }
}
