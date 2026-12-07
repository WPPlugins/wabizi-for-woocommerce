<?php
if (!defined('ABSPATH')) exit;

/**
 * Blocked checkout recovery: a shopper pressed "Place order" but checkout refused it (empty field,
 * error) and they have not ordered since. Another plugin on the site reports this through a
 * WordPress action; this class forwards it to a Wabizi webhook flow, which sends an approved
 * WhatsApp template with the recovery link.
 *
 * Sources (nothing happens when no source plugin is installed):
 * - do_action('wabizi_checkout_blocked', $payload, $source): generic, for any plugin.
 * - do_action('bazolko_checkout_blocked', $payload): sent by the bazolko-helper plugin (1.23.0+).
 * More can be added with the wabizi_oe_checkout_blocked_sources filter (action name => source label).
 *
 * Expected $payload keys (all optional except phone and a recovery link):
 * token, recover_url, time (ISO 8601), phone, first_name, last_name, email, fields (array),
 * missing_fields (WooCommerce field names), errors (strings), cart (product_id, variation_id,
 * name, qty, line_total), cart_total, currency.
 */
final class Wabizi_WC_Checkout_Blocked {
    const OPT = 'wabizi_oe_checkout_blocked';
    const LOG_OPT = 'wabizi_oe_checkout_blocked_log';
    const QUEUE_PREFIX = 'wabizi_oe_cb_q_';
    const GUARD_PREFIX = 'wabizi_oe_cb_g_';
    const TOKEN_PREFIX = 'wabizi_oe_cb_t_';
    const ACTION = 'wabizi_oe_checkout_blocked_send';
    const GROUP = 'wabizi-checkout-blocked';
    const QUIET_START = 22; // No messages from 22:00 ...
    const QUIET_END = 9;    // ... to 09:00 store time, when "quiet night" is on.

    public function __construct() {
        foreach (self::sources() as $hook => $label) {
            add_action($hook, function ($payload = [], $source = '') use ($label) {
                $this->receive($payload, is_string($source) && $source !== '' ? $source : $label);
            }, 10, 2);
        }
        add_action(self::ACTION, [$this, 'send'], 10, 2);
        add_action('admin_post_wabizi_checkout_blocked_save', [$this, 'save']);
        add_action('admin_post_wabizi_checkout_blocked_test', [$this, 'test']);
    }

    /** WordPress actions that report a blocked checkout => source label sent to Wabizi. */
    public static function sources() {
        $sources = apply_filters('wabizi_oe_checkout_blocked_sources', [
            'wabizi_checkout_blocked' => 'other',
            'bazolko_checkout_blocked' => 'bazolko-helper',
        ]);
        return is_array($sources) ? $sources : [];
    }

    /** True when a plugin that reports blocked checkouts is detected (shown on the settings page). */
    public static function source_detected() {
        return function_exists('bazolko_recover_get') || (bool)apply_filters('wabizi_oe_checkout_blocked_source_detected', false);
    }

    public static function settings() {
        $s = get_option(self::OPT, []);
        $s = is_array($s) ? $s : [];
        // 0.2.36/0.2.37 saved the gap in hours.
        if (!isset($s['guard_minutes']) && isset($s['guard_hours'])) $s['guard_minutes'] = (int)$s['guard_hours'] * 60;
        return wp_parse_args($s, [
            'enabled' => 'no', 'webhook_url' => '', 'guard_minutes' => 360, 'quiet_night' => 'yes',
            'stop_cart' => 'yes', 'phone_format' => 'international', 'test_phone' => '',
        ]);
    }

    /* ---------------------------------------------------------------- receive */

    public function receive($payload, $source) {
        $s = self::settings();
        if ($s['enabled'] !== 'yes' || $s['webhook_url'] === '' || !is_array($payload)) return;
        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
        $phone = Wabizi_WC_Phone::normalize((string)($payload['phone'] ?? ($fields['billing_phone'] ?? '')), (string)($fields['billing_country'] ?? ''));
        if ($phone === '') {
            self::log('SKIPPED source=' . $source . ' reason=no valid phone', 'warning');
            return;
        }
        // Keep the cart so the shopper can also finish the order inside WhatsApp (WhatsApp Orders tab).
        if (class_exists('Wabizi_WC_Chat_Order')) Wabizi_WC_Chat_Order::remember_cart($phone, $payload, $source);
        $link = esc_url_raw((string)($payload['recover_url'] ?? ''));
        if ($link === '') {
            self::log('SKIPPED source=' . $source . ' phone=' . self::mask($phone) . ' reason=no recover_url', 'warning');
            return;
        }
        // The same blocked attempt (token) is never sent twice.
        $token_key = self::token_key($payload);
        if ($token_key && get_transient($token_key)) {
            self::log('SKIPPED source=' . $source . ' phone=' . self::mask($phone) . ' reason=token already sent', 'info');
            return;
        }
        // Second guard: one message per number per guard period, even if the source sends again.
        $guard = self::GUARD_PREFIX . hash('sha256', $phone);
        if (get_transient($guard)) {
            self::remember($phone, 'skipped: already messaged in the last ' . (int)$s['guard_minutes'] . ' minutes');
            self::log('SKIPPED source=' . $source . ' phone=' . self::mask($phone) . ' reason=guard period', 'info');
            return;
        }
        set_transient($guard, time(), max(10, (int)$s['guard_minutes']) * MINUTE_IN_SECONDS);
        if ($token_key) set_transient($token_key, time(), 8 * DAY_IN_SECONDS);

        $id = wp_generate_uuid4();
        update_option(self::QUEUE_PREFIX . $id, ['payload' => $payload, 'source' => (string)$source, 'phone' => $phone, 'at' => time()], false);
        $when = self::not_at_night(time() + 5);
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action($when, self::ACTION, [$id, 1], self::GROUP);
        } else {
            wp_schedule_single_event($when, self::ACTION, [$id, 1]);
        }
        self::log('QUEUED source=' . $source . ' phone=' . self::mask($phone) . ' id=' . $id . ' due_in=' . ($when - time()) . 's');
    }

    /* ---------------------------------------------------------------- send */

    public function send($id, $attempt = 1) {
        $key = self::QUEUE_PREFIX . sanitize_key($id);
        $job = get_option($key);
        if (!is_array($job)) return;
        $s = self::settings();
        $phone = (string)$job['phone'];
        $guard = self::GUARD_PREFIX . hash('sha256', $phone);
        if ($s['enabled'] !== 'yes' || $s['webhook_url'] === '') {
            delete_option($key);
            delete_transient($guard);
            return;
        }
        $payload = (array)$job['payload'];
        $since = strtotime((string)($payload['time'] ?? '')) ?: (int)$job['at'];
        if (self::ordered_since($phone, $since)) {
            delete_option($key);
            self::remember($phone, 'skipped: ordered before the message went');
            self::log('SKIPPED id=' . $id . ' phone=' . self::mask($phone) . ' reason=order placed since the attempt');
            return;
        }
        $body = self::build($payload, (string)$job['source'], $phone, (string)$id, $s);
        $response = self::post($s['webhook_url'], $body, (string)$id);
        $code = is_wp_error($response) ? 0 : (int)wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            delete_option($key);
            if ($s['stop_cart'] === 'yes') self::stop_cart_reminders($phone);
            self::remember($phone, 'sent to Wabizi (HTTP ' . $code . ')', $body);
            self::log('ACCEPTED id=' . $id . ' phone=' . self::mask($phone) . ' HTTP=' . $code . ' (WhatsApp delivery is reported in Wabizi)');
            return;
        }
        $reason = is_wp_error($response) ? $response->get_error_message() : 'HTTP ' . $code;
        $delays = [1 => 300, 2 => 1800];
        if (($code === 0 || $code === 429 || $code >= 500) && isset($delays[(int)$attempt])) {
            as_schedule_single_action(time() + $delays[(int)$attempt], self::ACTION, [(string)$id, (int)$attempt + 1], self::GROUP);
            self::log('RETRY id=' . $id . ' attempt=' . ((int)$attempt + 1) . ' reason=' . $reason, 'warning');
            return;
        }
        delete_option($key);
        delete_transient($guard); // Let a later blocked attempt try again.
        $token_key = self::token_key((array)$job['payload']);
        if ($token_key) delete_transient($token_key);
        self::remember($phone, 'failed: ' . $reason);
        self::log('FAILED id=' . $id . ' phone=' . self::mask($phone) . ' reason=' . $reason, 'error');
    }

    /** Transient key for the source's attempt token, or '' when the source sends none. */
    private static function token_key($payload) {
        $token = is_array($payload) ? (string)($payload['token'] ?? '') : '';
        return $token === '' ? '' : self::TOKEN_PREFIX . hash('sha256', $token);
    }

    /** The JSON sent to Wabizi: the source's data plus ready-to-use template variables. */
    private static function build($p, $source, $phone, $id, $s) {
        $cart = [];
        $names = [];
        $qty = 0;
        foreach ((array)($p['cart'] ?? []) as $line) {
            if (!is_array($line)) continue;
            $name = sanitize_text_field((string)($line['name'] ?? ''));
            $q = max(1, (int)($line['qty'] ?? $line['quantity'] ?? 1));
            $cart[] = [
                'product_id' => (int)($line['product_id'] ?? 0),
                'variation_id' => (int)($line['variation_id'] ?? 0),
                'name' => $name,
                'quantity' => $q,
                'line_total' => (string)(float)($line['line_total'] ?? 0),
            ];
            if ($name !== '') $names[] = $name . ' x ' . $q;
            $qty += $q;
        }
        $first_line = $cart[0] ?? null;
        $image = '';
        if ($first_line) {
            $product = wc_get_product($first_line['variation_id'] ?: $first_line['product_id']);
            $image_id = $product ? $product->get_image_id() : 0;
            if (!$image_id && $product && $product->get_parent_id()) {
                $parent = wc_get_product($product->get_parent_id());
                $image_id = $parent ? $parent->get_image_id() : 0;
            }
            $image = $image_id ? (string)wp_get_attachment_image_url($image_id, 'full') : '';
        }
        $first = Wabizi_WC_Phone::clean_name(sanitize_text_field((string)($p['first_name'] ?? '')));
        $last = Wabizi_WC_Phone::clean_name(sanitize_text_field((string)($p['last_name'] ?? '')));
        $missing = array_values(array_filter(array_map('sanitize_key', (array)($p['missing_fields'] ?? []))));
        $errors = array_values(array_filter(array_map(function ($e) { return sanitize_text_field(wp_strip_all_tags((string)$e)); }, (array)($p['errors'] ?? []))));
        $fields = [];
        foreach ((array)($p['fields'] ?? []) as $k => $v) {
            if (is_scalar($v)) $fields[sanitize_key($k)] = sanitize_text_field((string)$v);
        }
        $total = (float)($p['cart_total'] ?? 0);
        $currency = sanitize_text_field((string)($p['currency'] ?? get_woocommerce_currency()));
        $body = [
            'event' => 'checkout_blocked',
            'event_id' => $id,
            'source' => $source,
            'phone' => Wabizi_WC_Phone::for_wabizi($phone, $s['phone_format']),
            'phone_international' => $phone,
            // "Hi there" reads better than "Hi Customer" when the shopper typed no name.
            'first_name' => $first ?: (string)apply_filters('wabizi_oe_checkout_blocked_no_name', 'there'),
            'last_name' => $last,
            'customer_name' => trim($first . ' ' . $last) ?: 'Customer',
            'email' => sanitize_email((string)($p['email'] ?? '')),
            'recover_url' => esc_url_raw((string)($p['recover_url'] ?? '')),
            'recover_token' => preg_replace('/[^A-Za-z0-9_-]/', '', (string)($p['token'] ?? '')),
            'product_name' => $first_line['name'] ?? '',
            // First product plus " +2 more" when the cart has more lines.
            'product_summary' => ($first_line['name'] ?? '') . (count($cart) > 1 ? ' +' . (count($cart) - 1) . ' more' : ''),
            'product_names' => implode(', ', $names),
            'product_image' => $image,
            'total_products' => count($cart),
            'total_quantity' => $qty,
            'cart_total' => floor($total) == $total ? (string)(int)$total : number_format($total, 2, '.', ''),
            'currency' => $currency,
            'currency_symbol' => html_entity_decode(get_woocommerce_currency_symbol($currency), ENT_QUOTES, 'UTF-8'),
            'missing_fields' => $missing,
            'missing_fields_text' => implode(', ', array_map([__CLASS__, 'field_label'], $missing)),
            'errors' => $errors,
            'errors_text' => implode(' ', $errors),
            'missing_reason' => self::reason($missing, $errors),
            'attempt_time' => sanitize_text_field((string)($p['time'] ?? '')),
            'fields' => $fields,
            'cart' => $cart,
            'site' => home_url('/'),
        ];
        return apply_filters('wabizi_oe_checkout_blocked_payload', $body, $p, $source);
    }

    /**
     * One line that is never empty, for a WhatsApp template variable: "Address and PIN code were not filled",
     * "Email was not filled", else the first checkout error, else a general sentence.
     */
    public static function reason($missing, $errors) {
        $labels = array_values(array_unique(array_map([__CLASS__, 'field_label'], (array)$missing)));
        if ($labels) {
            $last = array_pop($labels);
            $list = $labels ? implode(', ', $labels) . ' and ' . $last : $last;
            $text = $list . ($labels ? ' were' : ' was') . ' not filled';
        } elseif (!empty($errors[0])) {
            $text = rtrim(trim(preg_replace('/\s+/', ' ', (string)$errors[0])), '.');
            if (function_exists('mb_strlen') && mb_strlen($text) > 150) $text = mb_substr($text, 0, 147) . '...';
        } else {
            $text = 'The checkout could not be completed';
        }
        return (string)apply_filters('wabizi_oe_checkout_blocked_reason', $text, $missing, $errors);
    }

    /** Plain label for a WooCommerce checkout field name, e.g. billing_address_1 => Address. */
    public static function field_label($field) {
        $labels = [
            'first_name' => 'Name', 'last_name' => 'Name', 'phone' => 'Mobile number', 'email' => 'Email',
            'address_1' => 'Address', 'address_2' => 'Apartment / area', 'city' => 'City', 'state' => 'State',
            'postcode' => 'PIN code', 'country' => 'Country', 'company' => 'Company',
        ];
        $short = preg_replace('/^(billing|shipping)_/', '', (string)$field);
        $label = $labels[$short] ?? ucfirst(str_replace('_', ' ', $short));
        return (string)apply_filters('wabizi_oe_checkout_field_label', $label, $field);
    }

    private static function post($url, $body, $id) {
        $headers = ['Content-Type' => 'application/json', 'X-Wabizi-Event-ID' => $id];
        $main = get_option('wabizi_oe_settings', []);
        if (is_array($main) && !empty($main['secret'])) $headers['X-Wabizi-Secret'] = $main['secret'];
        return wp_safe_remote_post($url, ['timeout' => 20, 'redirection' => 0, 'headers' => $headers,
            'body' => wp_json_encode($body), 'data_format' => 'body']);
    }

    /** An order from this phone was placed after $since (e.g. the shopper finished on their own). */
    private static function ordered_since($phone, $since) {
        foreach (Wabizi_WC_Phone::variants($phone) as $variant) {
            $found = wc_get_orders([
                'billing_phone' => $variant, 'limit' => 1, 'return' => 'ids', 'type' => 'shop_order',
                'status' => array_diff(array_keys(wc_get_order_statuses()), ['wc-failed', 'wc-cancelled', 'wc-checkout-draft']),
                'date_created' => '>' . (int)$since,
            ]);
            if ($found) return true;
        }
        return false;
    }

    /** The WhatsApp recovery message replaces this number's open abandoned cart reminders. */
    private static function stop_cart_reminders($phone) {
        if (!class_exists('Wabizi_WC_Cart_Recovery')) return;
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE %i SET status='replaced', updated_at=%s WHERE phone=%s AND status IN ('pending','sent')",
            Wabizi_WC_Cart_Recovery::table(), current_time('mysql'), $phone));
    }

    private static function not_at_night($at) {
        if (self::settings()['quiet_night'] !== 'yes') return $at;
        $local = (new DateTimeImmutable('@' . $at))->setTimezone(wp_timezone());
        $hour = (int)$local->format('G');
        if ($hour >= self::QUIET_START) return $local->modify('+1 day')->setTime(self::QUIET_END, 0)->getTimestamp();
        if ($hour < self::QUIET_END) return $local->setTime(self::QUIET_END, 0)->getTimestamp();
        return $at;
    }

    private static function mask($phone) {
        return strlen($phone) > 4 ? str_repeat('x', strlen($phone) - 4) . substr($phone, -4) : 'xxxx';
    }

    private static function log($message, $level = 'info') {
        if (function_exists('wc_get_logger')) wc_get_logger()->log($level, $message, ['source' => self::GROUP]);
    }

    /** Last 20 results for the settings page (phone masked). */
    private static function remember($phone, $result, $body = null) {
        $list = get_option(self::LOG_OPT, []);
        $list = is_array($list) ? $list : [];
        array_unshift($list, ['at' => time(), 'phone' => self::mask($phone), 'result' => $result,
            'product' => is_array($body) ? (string)$body['product_name'] : '', 'missing' => is_array($body) ? (string)$body['missing_fields_text'] : '']);
        update_option(self::LOG_OPT, array_slice($list, 0, 20), false);
    }

    /* ---------------------------------------------------------------- admin */

    private static function guard($action) {
        if (!current_user_can(Wabizi_WC_Order_Events::capability())) wp_die('Not allowed.');
        check_admin_referer($action);
    }

    private static function back($notice = '') {
        $url = admin_url('admin.php?page=wabizi-order-events&tab=blocked');
        if ($notice !== '') $url = add_query_arg('wabizi_cb', $notice, $url);
        wp_safe_redirect($url);
        exit;
    }

    public function save() {
        self::guard('wabizi_checkout_blocked_save');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in self::guard().
        $invalid = false;
        $url = Wabizi_WC_Order_Events::public_url(wp_unslash($_POST['webhook_url'] ?? ''), $invalid);
        $test = Wabizi_WC_Phone::normalize(sanitize_text_field(wp_unslash($_POST['test_phone'] ?? '')));
        update_option(self::OPT, [
            'enabled' => !empty($_POST['enabled']) ? 'yes' : 'no',
            'webhook_url' => $url,
            'guard_minutes' => min(10080, max(10, absint($_POST['guard_minutes'] ?? 360))),
            'quiet_night' => !empty($_POST['quiet_night']) ? 'yes' : 'no',
            'stop_cart' => !empty($_POST['stop_cart']) ? 'yes' : 'no',
            'phone_format' => sanitize_key(wp_unslash($_POST['phone_format'] ?? '')) === 'national' ? 'national' : 'international',
            'test_phone' => $test,
        ], false);
        // phpcs:enable
        self::back($invalid ? 'bad_url' : 'saved');
    }

    /** Sends a sample blocked checkout for the test phone straight away (ignores guard and night). */
    public function test() {
        self::guard('wabizi_checkout_blocked_test');
        $s = self::settings();
        if ($s['webhook_url'] === '' || $s['test_phone'] === '') self::back('test_missing');
        $product = null;
        $ids = wc_get_products(['limit' => 1, 'status' => 'publish', 'return' => 'ids']);
        if ($ids) $product = wc_get_product($ids[0]);
        $price = $product ? (float)$product->get_price() : 499;
        $sample = [
            'token' => 'test', 'recover_url' => wc_get_checkout_url(), 'time' => gmdate('c'),
            'phone' => $s['test_phone'], 'first_name' => 'Test', 'last_name' => 'Customer', 'email' => '',
            'fields' => ['billing_first_name' => 'Test', 'billing_phone' => $s['test_phone']],
            'missing_fields' => ['billing_address_1', 'billing_postcode'], 'errors' => ['Billing Address is a required field.'],
            'cart' => [['product_id' => $product ? $product->get_id() : 0, 'variation_id' => 0, 'name' => $product ? $product->get_name() : 'Sample product', 'qty' => 1, 'line_total' => $price]],
            'cart_total' => $price, 'currency' => get_woocommerce_currency(),
        ];
        $body = self::build($sample, 'test', $s['test_phone'], wp_generate_uuid4(), $s);
        $body['test'] = true;
        $response = self::post($s['webhook_url'], $body, (string)$body['event_id']);
        $code = is_wp_error($response) ? 0 : (int)wp_remote_retrieve_response_code($response);
        self::remember($s['test_phone'], 'TEST ' . ($code >= 200 && $code < 300 ? 'sent to Wabizi (HTTP ' . $code . ')' : 'failed (' . (is_wp_error($response) ? $response->get_error_message() : 'HTTP ' . $code) . ')'), $body);
        self::back($code >= 200 && $code < 300 ? 'test_ok' : 'test_failed');
    }

    public static function render_page() {
        $s = self::settings();
        $log = get_option(self::LOG_OPT, []);
        $notices = [
            'saved' => ['success', 'Saved.'],
            'bad_url' => ['error', 'The webhook URL was not a valid public URL and was not saved.'],
            'test_missing' => ['error', 'Save a webhook URL and a test phone first.'],
            'test_ok' => ['success', 'Test sent to Wabizi. The WhatsApp message should arrive on the test phone in a few seconds.'],
            'test_failed' => ['error', 'Test failed. See the list below for the reason.'],
        ];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $notice = isset($_GET['wabizi_cb']) ? sanitize_key(wp_unslash($_GET['wabizi_cb'])) : '';
        ?>
        <div class="wrap"><h1>Wabizi – Blocked Checkout</h1>
        <?php Wabizi_WC_Order_Events::tabs('blocked'); ?>
        <?php if (isset($notices[$notice])) : ?><div class="notice notice-<?php echo esc_attr($notices[$notice][0]); ?>"><p><?php echo esc_html($notices[$notice][1]); ?></p></div><?php endif; ?>
        <p>When a shopper presses "Place order" but checkout refuses it (an empty field or an error) and they do not order afterwards, Wabizi sends them a WhatsApp message with a link that brings back their cart.</p>
        <p class="description">This needs a plugin on your site that reports blocked checkouts (for example bazolko-helper 1.23.0 or later, or any plugin that calls <code>do_action('wabizi_checkout_blocked', $data)</code>).
            <?php if (self::source_detected()) : ?><strong style="color:#008a20">Detected on this site.</strong><?php else : ?><strong>Not detected on this site, so nothing will be sent yet.</strong><?php endif; ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="wabizi_checkout_blocked_save"><?php wp_nonce_field('wabizi_checkout_blocked_save'); ?>
            <table class="form-table">
            <tr><th>Enable</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked($s['enabled'], 'yes'); ?>> Send blocked checkouts to Wabizi</label></td></tr>
            <tr><th>Wabizi webhook URL</th><td><input class="regular-text" type="url" name="webhook_url" value="<?php echo esc_attr($s['webhook_url']); ?>" placeholder="https://wabizi.com/api/webhook/webhook/..."></td></tr>
            <tr><th>One message per number</th><td>at most once every <input type="number" min="10" max="10080" style="width:80px" name="guard_minutes" value="<?php echo esc_attr($s['guard_minutes']); ?>"> minutes <p class="description">For example 30. The message itself goes out within seconds of the blocked checkout being reported; how long after the attempt that happens is set in the plugin that reports it.</p></td></tr>
            <tr><th>Quiet night</th><td><label><input type="checkbox" name="quiet_night" value="1" <?php checked($s['quiet_night'], 'yes'); ?>> Do not message between 22:00 and 09:00 (store time); send at 09:00 instead, unless the shopper ordered by then</label></td></tr>
            <tr><th>Abandoned cart</th><td><label><input type="checkbox" name="stop_cart" value="1" <?php checked($s['stop_cart'], 'yes'); ?>> After this message, stop abandoned cart reminders for the same number (so the shopper does not get two messages)</label></td></tr>
            <tr><th>Phone format</th><td><select name="phone_format">
                <option value="international" <?php selected($s['phone_format'], 'international'); ?>>With country code (e.g. 919140412084)</option>
                <option value="national" <?php selected($s['phone_format'], 'national'); ?>>Without country code for <?php echo esc_html(WC()->countries->get_base_country()); ?> numbers</option>
            </select></td></tr>
            <tr><th>Test phone</th><td><input type="text" name="test_phone" value="<?php echo esc_attr($s['test_phone']); ?>" placeholder="Your WhatsApp number"></td></tr>
            </table>
            <p><button class="button button-primary">Save</button></p>
        </form>
        <?php if ($s['webhook_url'] && $s['test_phone']) : ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="wabizi_checkout_blocked_test"><?php wp_nonce_field('wabizi_checkout_blocked_test'); ?>
            <p><button class="button">Send test now</button> <span class="description">Sends a sample to the test phone straight away.</span></p>
        </form>
        <?php endif; ?>
        <h2>Wabizi flow setup</h2>
        <p><strong>Important:</strong> the flow must start with <em>Webhook Automation</em>, connected to the next node, or Wabizi receives the data but sends nothing. Initial Node phone path: <code>{{{phone}}}</code>. Then a <em>Send WA Template</em> node with an approved Utility template.</p>
        <p>Variables: <code>{{{first_name}}}</code> <code>{{{customer_name}}}</code> <code>{{{product_summary}}}</code> (first item + "+2 more") <code>{{{product_name}}}</code> (first item) <code>{{{product_names}}}</code> <code>{{{product_image}}}</code> <code>{{{cart_total}}}</code> <code>{{{currency_symbol}}}</code> <code>{{{recover_url}}}</code> <code>{{{recover_token}}}</code> <code>{{{missing_reason}}}</code> (never empty, e.g. "Address and PIN code were not filled") <code>{{{missing_fields_text}}}</code> (e.g. Email, Address; can be empty) <code>{{{errors_text}}}</code> <code>{{{email}}}</code> <code>{{{source}}}</code>.</p>
        <p>Example template: <em>Hi {{1}}, your order for {{2}} ({{3}}) did not go through. Reason: {{4}}. Don't worry, your cart is saved. Tap the button below to finish your order in one step, or reply here and we'll place it for you on WhatsApp.</em> with {{1}} = first_name, {{2}} = product_summary, {{3}} = cart_total, {{4}} = missing_reason, and a button with the full link <code>{{{recover_url}}}</code> (or a dynamic URL button whose fixed part is the link without the token, and {{1}} = <code>{{{recover_token}}}</code>).</p>
        <h2>Last results</h2>
        <?php if (!$log) : ?><p class="description">Nothing yet.</p><?php else : ?>
        <table class="widefat striped" style="max-width:900px"><thead><tr><th>Time</th><th>Phone</th><th>Product</th><th>Missing</th><th>Result</th></tr></thead><tbody>
        <?php foreach ((array)$log as $row) : ?>
            <tr><td><?php echo esc_html(wp_date('j M, g:i A', (int)$row['at'])); ?></td><td><?php echo esc_html($row['phone']); ?></td><td><?php echo esc_html($row['product'] ?? ''); ?></td><td><?php echo esc_html($row['missing'] ?? ''); ?></td><td><?php echo esc_html($row['result']); ?></td></tr>
        <?php endforeach; ?>
        </tbody></table><?php endif; ?>
        <p><a href="<?php echo esc_url(admin_url('admin.php?page=wc-status&tab=logs')); ?>">WooCommerce Logs</a>, source <code><?php echo esc_html(self::GROUP); ?></code>.</p>
        </div>
        <?php
    }
}
