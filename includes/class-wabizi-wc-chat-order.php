<?php
if (!defined('ABSPATH')) exit;

/**
 * WhatsApp orders: a Wabizi flow (Make Request node) asks this store to turn the customer's saved
 * cart into a real WooCommerce order, after collecting the address and COD/online in chat.
 *
 * POST /wp-json/wabizi/v1/chat-order   header X-Wabizi-Secret: <Order Events webhook secret>
 * { "phone": "919876543210", "first_name": "", "last_name": "", "address_1": "", "address_2": "",
 *   "city": "", "state": "", "postcode": "", "email": "", "payment": "cod" | "online", "preview": false }
 *
 * The saved cart is the number's latest blocked checkout (Blocked Checkout tab) or abandoned cart,
 * from the last 7 days. Fields left empty are filled from what the shopper typed at checkout.
 * Always answers HTTP 200 (except a wrong secret) with "ok", "status" and a ready-to-send "message",
 * so the flow can branch with a Condition node and reply with {{{message}}}.
 */
final class Wabizi_WC_Chat_Order {
    const OPT = 'wabizi_oe_chat_order';
    const CART_PREFIX = 'wabizi_oe_co_cart_';
    const DONE_PREFIX = 'wabizi_oe_co_done_';
    const PART_PREFIX = 'wabizi_oe_co_part_';
    const FIELDS = ['first_name', 'last_name', 'address_1', 'address_2', 'city', 'state', 'postcode', 'email', 'country'];
    const KEEP_DAYS = 7;

    public function __construct() {
        add_action('rest_api_init', [$this, 'routes']);
        add_action('admin_post_wabizi_chat_order_save', [$this, 'save']);
    }

    public static function settings() {
        $s = get_option(self::OPT, []);
        return wp_parse_args(is_array($s) ? $s : [], [
            'enabled' => 'no', 'cod' => 'yes', 'online' => 'yes', 'shipping_fee' => 0, 'cod_fee' => 0,
        ]);
    }

    public static function url() {
        return rest_url('wabizi/v1/chat-order');
    }

    private static function secret() {
        $main = get_option('wabizi_oe_settings', []);
        return is_array($main) ? (string)($main['secret'] ?? '') : '';
    }

    /** Called by Wabizi_WC_Checkout_Blocked for every reported blocked checkout. */
    public static function remember_cart($phone, $payload, $source) {
        if ($phone === '' || !is_array($payload) || empty($payload['cart'])) return;
        $lines = [];
        foreach ((array)$payload['cart'] as $line) {
            if (!is_array($line)) continue;
            $lines[] = ['product_id' => (int)($line['product_id'] ?? 0), 'variation_id' => (int)($line['variation_id'] ?? 0),
                'variation' => is_array($line['variation'] ?? null) ? $line['variation'] : [],
                'quantity' => max(1, (int)($line['qty'] ?? $line['quantity'] ?? 1)), 'name' => (string)($line['name'] ?? '')];
        }
        if (!$lines) return;
        $fields = [];
        foreach ((array)($payload['fields'] ?? []) as $k => $v) if (is_scalar($v)) $fields[sanitize_key($k)] = sanitize_text_field((string)$v);
        foreach (['first_name', 'last_name', 'email'] as $k) {
            if (empty($fields['billing_' . $k]) && !empty($payload[$k])) $fields['billing_' . $k] = sanitize_text_field((string)$payload[$k]);
        }
        set_transient(self::CART_PREFIX . hash('sha256', $phone), [
            'lines' => $lines, 'fields' => $fields, 'coupons' => array_map('strval', (array)($payload['coupons'] ?? [])),
            'token' => (string)($payload['token'] ?? ''), 'source' => (string)$source, 'at' => time(),
        ], self::KEEP_DAYS * DAY_IN_SECONDS);
    }

    public function routes() {
        register_rest_route('wabizi/v1', '/chat-order', [
            'methods' => 'POST',
            'callback' => [$this, 'handle'],
            'permission_callback' => [$this, 'allowed'],
        ]);
    }

    /** Only Wabizi (with the store's webhook secret) may create orders. */
    public function allowed($request) {
        $secret = self::secret();
        $given = (string)$request->get_header('x_wabizi_secret');
        if (self::settings()['enabled'] !== 'yes') {
            return new WP_Error('wabizi_off', 'WhatsApp orders are switched off in WooCommerce > Wabizi.', ['status' => 403]);
        }
        if ($secret === '' || $given === '' || !hash_equals($secret, $given)) {
            return new WP_Error('wabizi_secret', 'Wrong or missing X-Wabizi-Secret header.', ['status' => 401]);
        }
        return true;
    }

    public function handle($request) {
        $s = self::settings();
        $in = (array)$request->get_json_params();
        if (!$in) $in = (array)$request->get_body_params();
        $phone = Wabizi_WC_Phone::normalize(sanitize_text_field((string)($in['phone'] ?? '')));
        if ($phone === '') return self::answer('error', 'Phone number missing.');

        // The same request repeated (retry, double tap): answer with the order already made.
        $done = (int)get_transient(self::DONE_PREFIX . hash('sha256', $phone));
        if ($done && ($order = wc_get_order($done))) return self::order_answer($order, true);

        $cart = self::find_cart($phone);
        if (!$cart) {
            return self::answer('no_cart', (string)apply_filters('wabizi_oe_chat_order_text_no_cart',
                'Sorry, we could not find your saved cart. Please tell us what you would like to order and our team will help you.'));
        }

        // Answers are collected over several messages: keep what came earlier (1 hour).
        $part_key = self::PART_PREFIX . hash('sha256', $phone);
        $part = get_transient($part_key);
        $part = is_array($part) ? $part : [];
        // "reply" = the customer's latest message ({{{senderMessage}}}).
        $reply = self::blank($in['reply'] ?? '') ? '' : trim(sanitize_text_field((string)$in['reply']));
        $is_start = $reply !== '' && preg_match('/place\s*order|order\s*for\s*me/i', $reply);
        if ($is_start) $part = []; // A new "Place order for me" starts a fresh conversation.
        foreach (array_merge(self::FIELDS, ['payment']) as $k) {
            if (self::blank($in[$k] ?? '') && !empty($part[$k])) $in[$k] = $part[$k];
        }
        $payment = self::payment_choice($in['payment'] ?? '');
        $allowed_pay = array_keys(array_filter(['cod' => $s['cod'] === 'yes', 'online' => $s['online'] === 'yes']));
        $asking = (string)($part['asking'] ?? '');
        $invalid = '';
        if ($reply !== '' && !$is_start) {
            if ($asking !== '') {
                // The plugin asked one question last time: this reply is its answer.
                if (!self::take_answer($asking, $reply, $in, $payment, $allowed_pay)) $invalid = $asking;
            } else {
                self::guess_answer($reply, $in, $payment);
            }
        }
        $address = self::address($in, $cart['fields']);
        $required = (array)apply_filters('wabizi_oe_chat_order_required', ['first_name', 'address_1', 'city', 'postcode']);
        $missing = [];
        foreach ($required as $k) if (($address[$k] ?? '') === '') $missing[] = 'billing_' . $k;
        $next = $missing ? substr($missing[0], 8) : (in_array($payment, $allowed_pay, true) ? '' : 'payment');
        $keep = ['payment' => $payment, 'asking' => $next];
        foreach (self::FIELDS as $k) if (!self::blank($in[$k] ?? '')) $keep[$k] = sanitize_text_field((string)$in[$k]);
        if ($address['postcode'] !== '') $keep['postcode'] = $address['postcode'];
        if ($address['city'] === '') unset($keep['city']);
        set_transient($part_key, $keep, HOUR_IN_SECONDS);

        $summary = self::summary($cart['lines']);
        $base = ['product_summary' => $summary['text'], 'items' => $summary['items'], 'cart_source' => $cart['source'],
            'missing' => $missing, 'missing_text' => self::labels($missing), 'asking' => $next,
            'payment_options' => $allowed_pay, 'address_text' => self::address_text($address)];

        if (!empty($in['preview'])) {
            $total = self::estimate($cart['lines'], $s, $payment);
            return self::answer('preview', $summary['text'] . ' - ' . self::money($total), $base + ['estimated_total' => self::number($total)]);
        }
        if ($next !== '') {
            $text = self::question($next, $allowed_pay, $address['country']);
            if ($invalid === $next) $text = self::retry_text($next, $address['country']) . "\n" . $text;
            if ($is_start || !$part) {
                $text = 'Sure! Let\'s place your order for *' . $summary['text'] . '* (' . self::money(self::estimate($cart['lines'], $s, '')) . ").\n\n" . $text;
            }
            $text = (string)apply_filters('wabizi_oe_chat_order_text_' . ($next === 'payment' ? 'payment' : 'missing'), $text, $next, $missing);
            return self::answer($next === 'payment' ? 'payment' : 'missing', $text, $base);
        }

        try {
            $order = self::create_order($cart, $address, $payment, $phone, $s);
        } catch (Throwable $e) {
            self::log('FAILED phone=' . substr($phone, -4) . ' reason=' . $e->getMessage(), 'error');
            return self::answer('error', (string)apply_filters('wabizi_oe_chat_order_text_error',
                'Sorry, we could not place the order automatically. Our team will place it for you shortly.'), $base + ['reason' => $e->getMessage()]);
        }
        set_transient(self::DONE_PREFIX . hash('sha256', $phone), $order->get_id(), 30 * MINUTE_IN_SECONDS);
        delete_transient($part_key);
        delete_transient(self::CART_PREFIX . hash('sha256', $phone));
        if (!empty($cart['row_id']) && class_exists('Wabizi_WC_Cart_Recovery')) {
            global $wpdb;
            $wpdb->update(Wabizi_WC_Cart_Recovery::table(), ['status' => 'converted', 'order_id' => $order->get_id(),
                'updated_at' => current_time('mysql')], ['id' => (int)$cart['row_id']]);
        }
        self::log('PLACED order=#' . $order->get_order_number() . ' payment=' . $payment . ' phone=xxxx' . substr($phone, -4) . ' from=' . $cart['source']);
        return self::order_answer($order, false, $base);
    }

    /* ---------------------------------------------------------------- cart */

    /** Latest saved cart for this number: blocked checkout first, then abandoned cart (7 days). */
    private static function find_cart($phone) {
        $saved = get_transient(self::CART_PREFIX . hash('sha256', $phone));
        $blocked = is_array($saved) && !empty($saved['lines']) ? $saved : null;
        $abandoned = null;
        if (class_exists('Wabizi_WC_Cart_Recovery')) {
            global $wpdb;
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM %i WHERE phone=%s AND status IN ('pending','sent','replaced') AND created_at >= %s ORDER BY id DESC LIMIT 1",
                Wabizi_WC_Cart_Recovery::table(), $phone, gmdate('Y-m-d H:i:s', current_time('timestamp') - self::KEEP_DAYS * DAY_IN_SECONDS)));
            $items = $row ? json_decode((string)$row->cart_json, true) : null;
            if (is_array($items) && $items) {
                $lines = [];
                foreach ($items as $i) {
                    $lines[] = ['product_id' => (int)($i['product_id'] ?? 0), 'variation_id' => (int)($i['variation_id'] ?? 0),
                        'variation' => is_array($i['variation'] ?? null) ? $i['variation'] : [],
                        'quantity' => max(1, (int)($i['quantity'] ?? 1)), 'name' => (string)($i['name'] ?? '')];
                }
                $name = Wabizi_WC_Phone::clean_name((string)$row->customer_name);
                $abandoned = ['lines' => $lines, 'fields' => ['billing_first_name' => (string)strtok($name, ' '),
                    'billing_last_name' => trim(substr($name, strlen((string)strtok($name, ' '))))],
                    'coupons' => $row->coupon_code ? [(string)$row->coupon_code] : [], 'source' => 'abandoned_cart',
                    'row_id' => (int)$row->id, 'at' => strtotime(get_gmt_from_date((string)$row->updated_at))];
            }
        }
        if ($blocked && (!$abandoned || (int)$blocked['at'] >= (int)$abandoned['at'] - 3600)) {
            // A blocked checkout usually has the richer data (typed fields); keep its abandoned row to close it too.
            if ($abandoned) $blocked['row_id'] = $abandoned['row_id'];
            $blocked['source'] = 'blocked_checkout';
            return $blocked;
        }
        return $abandoned;
    }

    private static function product_for($line) {
        $product = wc_get_product($line['variation_id'] ?: $line['product_id']);
        return ($product && $product->is_purchasable()) ? $product : null;
    }

    private static function summary($lines) {
        $items = [];
        foreach ($lines as $line) {
            $product = self::product_for($line);
            $items[] = ($product ? $product->get_name() : $line['name']) . ' x ' . (int)$line['quantity'];
        }
        $first = $lines ? (($p = self::product_for($lines[0])) ? $p->get_name() : $lines[0]['name']) : '';
        return ['text' => $first . (count($lines) > 1 ? ' +' . (count($lines) - 1) . ' more' : ''), 'items' => implode(', ', $items)];
    }

    private static function estimate($lines, $s, $payment) {
        $total = 0;
        foreach ($lines as $line) {
            $product = self::product_for($line);
            if ($product) $total += (float)wc_get_price_to_display($product) * (int)$line['quantity'];
        }
        $total += (float)$s['shipping_fee'];
        if ($payment === 'cod') $total += (float)$s['cod_fee'];
        return $total;
    }

    /** The one question for the next missing detail. */
    private static function question($field, $allowed_pay, $country) {
        switch ($field) {
            case 'first_name': return 'Please send your *full name*.';
            case 'address_1': return 'Please send your *full address* (house no., street, area, landmark).';
            case 'city': return 'Please send your *city*.';
            case 'postcode': return $country === 'IN' ? 'Please send your *6-digit PIN code*.' : 'Please send your *postcode*.';
            case 'payment':
                $options = [];
                foreach (array_values($allowed_pay) as $i => $p) {
                    $options[] = '*' . ($i + 1) . '* for ' . ($p === 'cod' ? 'Cash on Delivery' : 'Online payment');
                }
                return 'How would you like to pay? Reply ' . implode(' or ', $options) . '.';
        }
        return 'Please send your ' . strtolower(Wabizi_WC_Checkout_Blocked::field_label($field)) . '.';
    }

    private static function retry_text($field, $country) {
        if ($field === 'postcode') return $country === 'IN' ? 'That does not look like a PIN code.' : 'That does not look like a postcode.';
        if ($field === 'payment') return 'Sorry, I did not understand that.';
        return 'Sorry, that does not look right.';
    }

    /** Puts the customer's reply into the field that was asked. False when it does not fit (asked again). */
    private static function take_answer($field, $reply, &$in, &$payment, $allowed_pay) {
        switch ($field) {
            case 'first_name':
                $name = Wabizi_WC_Phone::clean_name($reply);
                if ($name === '' || strlen($name) > 60) return false;
                $parts = explode(' ', $name, 2);
                $in['first_name'] = $parts[0];
                $in['last_name'] = $parts[1] ?? '';
                return true;
            case 'address_1':
                if (strlen($reply) < 5) return false;
                $in['address_1'] = $reply;
                return true;
            case 'city':
                if (preg_match('/\b(\d{3})\s?(\d{3})\b/', $reply, $m) && self::blank($in['postcode'] ?? '')) $in['postcode'] = $m[1] . $m[2];
                $city = trim(preg_replace('/\d+/', '', $reply), " ,.-");
                if ($city === '' || strlen($city) > 40) return false;
                $in['city'] = $city;
                return true;
            case 'postcode':
                $india = strtoupper((string)($in['country'] ?? '')) === 'IN' || (self::blank($in['country'] ?? '') && WC()->countries->get_base_country() === 'IN');
                if (!preg_match('/\b(\d{3})\s?(\d{3})\b/', $reply, $m) && ($india || !preg_match('/^[A-Za-z0-9 -]{3,10}$/', $reply))) return false;
                $in['postcode'] = isset($m[1]) ? $m[1] . $m[2] : $reply;
                return true;
            case 'payment':
                $choice = self::payment_choice($reply);
                if ($choice === '' && preg_match('/^\s*([12])\s*$/', $reply, $m)) $choice = (string)(array_values($allowed_pay)[(int)$m[1] - 1] ?? '');
                if (!in_array($choice, $allowed_pay, true)) return false;
                $payment = $choice;
                return true;
        }
        $in[$field] = $reply;
        return true;
    }

    /** Older flows that ask their own questions: fill whatever the reply seems to answer. */
    private static function guess_answer($reply, &$in, &$payment) {
        if (self::payment_choice($reply) !== '' && strlen($reply) <= 30) {
            if ($payment === '') $payment = self::payment_choice($reply); // A payment answer is never an address.
        } elseif (self::blank($in['address_1'] ?? '')) {
            $in['address_1'] = $reply;
        } elseif (self::blank($in['postcode'] ?? '') && preg_match('/\b(\d{3})\s?(\d{3})\b/', $reply, $m)) {
            $in['postcode'] = $m[1] . $m[2];
            $rest = trim(preg_replace('/\b\d{3}\s?\d{3}\b/', '', $reply), " ,.-");
            if ($rest !== '' && self::blank($in['city'] ?? '') && strlen($rest) <= 40) $in['city'] = $rest;
        } elseif (self::blank($in['city'] ?? '') && strlen($reply) <= 40 && !preg_match('/\d{4,}/', $reply)) {
            $in['city'] = $reply;
        }
    }

    /** Empty, or a Wabizi variable it could not fill ({{{name}}}). */
    private static function blank($v) {
        $v = trim((string)$v);
        return $v === '' || strpos($v, '{{{') !== false;
    }

    /** Accepts the customer's own button text too: "COD", "Cash on Delivery", "Online", "Pay online", "UPI". */
    private static function payment_choice($text) {
        $text = strtolower(trim((string)$text));
        if (self::blank($text)) return '';
        if (preg_match('/\bcod\b|cash/', $text)) return 'cod';
        if (preg_match('/online|upi|card|prepaid|pay/', $text)) return 'online';
        return '';
    }

    /* ---------------------------------------------------------------- order */

    private static function address($in, $fields) {
        $out = [];
        foreach (self::FIELDS as $k) {
            $v = sanitize_text_field((string)($in[$k] ?? ''));
            if ($v === '' || $v === '{{{' . $k . '}}}') $v = (string)($fields['billing_' . $k] ?? '');
            $out[$k] = trim($v);
        }
        // Wabizi sends unknown variables as {{{name}}}; treat them as empty.
        foreach ($out as $k => $v) if (preg_match('/^\{\{\{.*\}\}\}$/', $v)) $out[$k] = '';
        $out['country'] = strtoupper($out['country']) ?: WC()->countries->get_base_country();
        // One answer for the whole address: take the PIN code (6 digits in India, filter for others) out of it.
        $pin_pattern = (string)apply_filters('wabizi_oe_chat_order_postcode_pattern', $out['country'] === 'IN' ? '/\b(\d{3})\s?(\d{3})\b/' : '', $out['country']);
        if ($pin_pattern !== '') {
            // "Lucknow 226018" in the PIN answer, or the PIN inside the address line.
            $pin = '';
            foreach ([$out['postcode'], $out['city'], $out['address_1']] as $text) {
                if (preg_match($pin_pattern, $text, $m)) { $pin = $m[1] . ($m[2] ?? ''); break; }
            }
            $out['postcode'] = $pin;
            // A city answer that also holds the PIN: keep only the words.
            $out['city'] = trim(preg_replace($pin_pattern, '', $out['city']), " ,.-");
        }
        if ($out['city'] === $out['address_1'] || preg_match('/^\d*$/', $out['city'])) $out['city'] = ''; // Not a city.
        $out['state'] = self::state_code($out['country'], $out['state']);
        $out['postcode'] = wc_format_postcode($out['postcode'], $out['country']);
        $out['email'] = is_email($out['email']) ? $out['email'] : '';
        if ($out['first_name'] !== '' && $out['last_name'] === '' && strpos($out['first_name'], ' ') !== false) {
            [$out['first_name'], $out['last_name']] = array_map('trim', explode(' ', $out['first_name'], 2));
        }
        return $out;
    }

    /** "Uttar Pradesh" / "up" / "UP" => "UP"; unknown text is kept as typed. */
    private static function state_code($country, $state) {
        $states = WC()->countries->get_states($country);
        if (!$state || !is_array($states) || !$states) return $state;
        foreach ($states as $code => $name) {
            if (strcasecmp($code, $state) === 0 || strcasecmp(html_entity_decode($name), $state) === 0) return $code;
        }
        return $state;
    }

    private static function create_order($cart, $a, $payment, $phone, $s) {
        $order = wc_create_order(['status' => 'pending', 'created_via' => 'wabizi-whatsapp']);
        if (is_wp_error($order)) throw new Exception($order->get_error_message());
        $added = 0;
        foreach ($cart['lines'] as $line) {
            $product = self::product_for($line);
            if (!$product || !$product->is_in_stock()) continue;
            $order->add_product($product, (int)$line['quantity'], $line['variation'] ? ['variation' => $line['variation']] : []);
            $added++;
        }
        if (!$added) {
            $order->delete(true);
            throw new Exception('No product in the cart is available now.');
        }
        $national = Wabizi_WC_Phone::for_wabizi($phone, 'national');
        foreach (['billing', 'shipping'] as $type) {
            $order->set_address([
                'first_name' => $a['first_name'], 'last_name' => $a['last_name'], 'address_1' => $a['address_1'],
                'address_2' => $a['address_2'], 'city' => $a['city'], 'state' => $a['state'], 'postcode' => $a['postcode'],
                'country' => $a['country'], 'phone' => $national, 'email' => $type === 'billing' ? $a['email'] : '',
            ], $type);
        }
        // Link a matching account for COD only: a payment link for an account order would ask the customer to log in.
        $user = $payment === 'cod' && $a['email'] !== '' ? get_user_by('email', $a['email']) : false;
        if ($user) $order->set_customer_id($user->ID);
        if ((float)$s['shipping_fee'] > 0) {
            $ship = new WC_Order_Item_Shipping();
            $ship->set_method_title('Shipping');
            $ship->set_method_id('flat_rate');
            $ship->set_total((float)$s['shipping_fee']);
            $order->add_item($ship);
        }
        if ($payment === 'cod' && (float)$s['cod_fee'] > 0) {
            $fee = new WC_Order_Item_Fee();
            $fee->set_name('Cash on Delivery charge');
            $fee->set_total((float)$s['cod_fee']);
            $fee->set_tax_status('none');
            $order->add_item($fee);
        }
        $order->calculate_totals();
        foreach ((array)$cart['coupons'] as $code) {
            if ($code !== '') $order->apply_coupon(wc_format_coupon_code($code)); // An expired coupon is skipped.
        }
        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        if ($payment === 'cod') {
            $order->set_payment_method('cod');
            $order->set_payment_method_title(isset($gateways['cod']) ? $gateways['cod']->get_title() : 'Cash on delivery');
        }
        $order->update_meta_data('_wabizi_whatsapp_order', 'yes');
        if (!empty($cart['token'])) $order->update_meta_data('_wabizi_recover_token', sanitize_text_field($cart['token']));
        $order->add_order_note('Placed on WhatsApp through Wabizi (' . ($payment === 'cod' ? 'Cash on Delivery' : 'online payment link sent') . ', cart from ' . str_replace('_', ' ', $cart['source']) . ').');
        $order->save();
        // COD orders are confirmed at once (like the checkout does); online ones wait for payment.
        if ($payment === 'cod') $order->update_status(apply_filters('wabizi_oe_chat_order_cod_status', 'processing'));
        do_action('wabizi_oe_chat_order_created', $order, $cart, $payment);
        return $order;
    }

    private static function order_answer($order, $repeat, $base = []) {
        $total = self::money((float)$order->get_total());
        $pay_url = $order->needs_payment() && $order->get_payment_method() !== 'cod' ? $order->get_checkout_payment_url() : '';
        if ($pay_url) {
            $status = 'payment_pending';
            $msg = 'Your order #' . $order->get_order_number() . ' is ready. Please pay ' . $total . ' here to confirm it: ' . $pay_url;
        } else {
            $status = 'placed';
            $msg = 'Your order #' . $order->get_order_number() . ' is placed ✅ Total ' . $total
                . ($order->get_payment_method() === 'cod' ? ' (Cash on Delivery)' : '') . '. You will get updates here on WhatsApp.';
        }
        $msg = (string)apply_filters('wabizi_oe_chat_order_text_' . $status, $msg, $order);
        return self::answer($status, $msg, $base + [
            'order_id' => $order->get_id(), 'order_number' => (string)$order->get_order_number(),
            'total' => self::number((float)$order->get_total()), 'currency' => $order->get_currency(),
            'payment_url' => $pay_url, 'repeat' => $repeat,
        ]);
    }

    private static function answer($status, $message, $extra = []) {
        $ok = in_array($status, ['placed', 'payment_pending', 'preview'], true);
        // "done" = the conversation is over (order placed, payment link sent, or nothing more to do here).
        $done = in_array($status, ['placed', 'payment_pending', 'no_cart', 'error'], true) ? 'yes' : 'no';
        return new WP_REST_Response(array_merge([
            'ok' => $ok, 'status' => $status, 'done' => $done, 'message' => $message, 'order_id' => 0, 'order_number' => '', 'total' => '',
            'payment_url' => '', 'missing' => [], 'missing_text' => '',
        ], $extra, ['ok' => $ok, 'status' => $status, 'done' => $done, 'message' => $message]), 200);
    }

    private static function labels($fields) {
        $labels = array_values(array_unique(array_map(['Wabizi_WC_Checkout_Blocked', 'field_label'], (array)$fields)));
        if (!$labels) return '';
        $last = array_pop($labels);
        return $labels ? implode(', ', $labels) . ' and ' . $last : $last;
    }

    private static function address_text($a) {
        return implode(', ', array_filter([trim($a['first_name'] . ' ' . $a['last_name']), $a['address_1'], $a['address_2'], $a['city'], $a['state'], $a['postcode']]));
    }

    private static function number($n) {
        return floor($n) == $n ? (string)(int)$n : number_format($n, 2, '.', '');
    }

    private static function money($n) {
        return html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8') . self::number($n);
    }

    private static function log($message, $level = 'info') {
        if (function_exists('wc_get_logger')) wc_get_logger()->log($level, $message, ['source' => 'wabizi-chat-order']);
    }

    /* ---------------------------------------------------------------- admin */

    public function save() {
        if (!current_user_can(Wabizi_WC_Order_Events::capability())) wp_die('Not allowed.');
        check_admin_referer('wabizi_chat_order_save');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above.
        update_option(self::OPT, [
            'enabled' => !empty($_POST['enabled']) ? 'yes' : 'no',
            'cod' => !empty($_POST['cod']) ? 'yes' : 'no',
            'online' => !empty($_POST['online']) ? 'yes' : 'no',
            'shipping_fee' => max(0, round((float)wp_unslash($_POST['shipping_fee'] ?? 0), 2)),
            'cod_fee' => max(0, round((float)wp_unslash($_POST['cod_fee'] ?? 0), 2)),
        ], false);
        // phpcs:enable
        wp_safe_redirect(admin_url('admin.php?page=wabizi-order-events&tab=chatorder&saved=1'));
        exit;
    }

    public static function render_page() {
        $s = self::settings();
        $has_secret = self::secret() !== '';
        ?>
        <div class="wrap"><h1>Wabizi – WhatsApp Orders</h1>
        <?php Wabizi_WC_Order_Events::tabs('chatorder'); ?>
        <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        if (isset($_GET['saved'])) : ?><div class="notice notice-success"><p>Saved.</p></div><?php endif; ?>
        <p>Customers who left a cart (Blocked Checkout or Abandoned Cart) can finish the order inside WhatsApp. Your Wabizi flow collects the address and Cash on Delivery or online payment, then asks this store to create a normal WooCommerce order from the saved cart. The order shows in WooCommerce > Orders like any website order.</p>
        <?php if (!$has_secret) : ?><div class="notice notice-warning inline"><p><strong>First set a Webhook secret</strong> on the <a href="<?php echo esc_url(admin_url('admin.php?page=wabizi-order-events&tab=events')); ?>">Order Events</a> tab. Wabizi must send it, so nobody else can create orders.</p></div><?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="wabizi_chat_order_save"><?php wp_nonce_field('wabizi_chat_order_save'); ?>
            <table class="form-table">
            <tr><th>Enable</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked($s['enabled'], 'yes'); ?>> Allow Wabizi to create orders from WhatsApp</label></td></tr>
            <tr><th>Payment</th><td><label><input type="checkbox" name="cod" value="1" <?php checked($s['cod'], 'yes'); ?>> Cash on Delivery</label><br>
                <label><input type="checkbox" name="online" value="1" <?php checked($s['online'], 'yes'); ?>> Online payment (the customer gets a payment link)</label></td></tr>
            <tr><th>Shipping charge</th><td><input type="number" min="0" step="0.01" style="width:100px" name="shipping_fee" value="<?php echo esc_attr($s['shipping_fee']); ?>"> <span class="description">Added to every WhatsApp order (0 = free shipping).</span></td></tr>
            <tr><th>COD charge</th><td><input type="number" min="0" step="0.01" style="width:100px" name="cod_fee" value="<?php echo esc_attr($s['cod_fee']); ?>"> <span class="description">Extra for Cash on Delivery (0 = none).</span></td></tr>
            </table>
            <p><button class="button button-primary">Save</button></p>
        </form>
        <h2>Wabizi flow setup</h2>
        <p>The plugin asks the questions itself, one at a time, and only for what is missing (name, address, city, PIN code, payment). Details the shopper typed at checkout are not asked again.</p>
        <ol>
            <li>Initial Node (Chatbot) &rarr; <em>Condition Router</em> on <code>{{{senderMessage}}}</code> = <code>Place order for me</code> (switch ON).</li>
            <li><em>Make Request</em> (switch ON): POST <code><?php echo esc_html(self::url()); ?></code>, header <code>X-Wabizi-Secret</code> = your webhook secret, JSON body <code>{"phone": "{{{senderMobile}}}", "reply": "{{{senderMessage}}}"}</code>. Save response variables <code>message</code> = <code>body.message</code> and <code>done</code> = <code>body.done</code>.</li>
            <li><em>Condition Router</em> on <code>{{{done}}}</code> = <code>yes</code> (switch ON): the <code>yes</code> path goes to a <em>Send Message</em> <code>{{{message}}}</code> (switch ON) and then <em>Reset Session</em>. The Default Path goes to a <em>Send Message</em> <code>{{{message}}}</code> with the switch <strong>OFF</strong> (it waits for the answer), connected back to the same <em>Make Request</em>.</li>
        </ol>
        <p class="description">Response fields: <code>status</code> (missing, payment, placed, payment_pending, no_cart, error), <code>done</code>, <code>message</code>, <code>asking</code>, <code>order_number</code>, <code>payment_url</code>, <code>product_summary</code>. Flows that ask their own questions can still send <code>first_name</code>, <code>address_1</code>, <code>city</code>, <code>postcode</code> and <code>payment</code>.</p>
        <p><a href="<?php echo esc_url(admin_url('admin.php?page=wc-status&tab=logs')); ?>">WooCommerce Logs</a>, source <code>wabizi-chat-order</code>.</p>
        </div>
        <?php
    }
}
