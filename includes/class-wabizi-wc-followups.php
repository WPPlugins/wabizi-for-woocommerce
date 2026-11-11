<?php
if (!defined('ABSPATH')) exit;

/**
 * Opt-in-only marketing follow-ups, organised as campaigns. Each campaign has its own rule
 * (no order for X days, reward points balance, registered but never ordered), Wabizi webhook,
 * repeat gap and daily limit.
 */
final class Wabizi_WC_Followups {
    const OPT = 'wabizi_oe_followups';
    const SCAN = 'wabizi_oe_followup_scan';
    const SEND = 'wabizi_oe_followup_send';
    const GROUP = 'wabizi-followups';
    const QUALIFIED = ['processing', 'completed', 'delivered', 'on-hold'];
    const TYPES = [
        'winback' => 'No order for X days (win-back)',
        'points' => 'Reward points balance (WooCommerce Points and Rewards)',
        'never_ordered' => 'Registered X days ago, never ordered',
        'all_optin' => 'All opted-in customers (sale / festival)',
        'everyone' => 'All customers with a number (old and new, except opted out)',
        'selected' => 'Selected customers (paste phone numbers)',
    ];
    const SEGMENTS = ['winback' => 'past_customer', 'points' => 'reward_points', 'never_ordered' => 'never_ordered',
        'all_optin' => 'all_customers', 'selected' => 'selected_customers', 'everyone' => 'everyone'];
    /** Types without a date anchor: first message as soon as the customer qualifies. */
    const UNANCHORED = ['points', 'all_optin', 'selected', 'everyone'];
    const SKIP_LABELS = [
        'no_permission' => 'no permission for offers', 'not_due' => 'not due yet (X days / send again every)',
        'min_gap' => 'got a message in the last "minimum gap" days', 'already_queued' => 'already queued',
        'test_phone' => 'not the test phone', 'opted_out' => 'opted out',
    ];
    /** Why customers were left out in the last candidates() calls: reason => count. */
    private static $skipped = [];

    public function __construct() {
        add_action('admin_init', [$this, 'register']);
        add_action('init', [$this, 'ensure_schedule'], 30);
        add_action(self::SCAN, [$this, 'scan']);
        add_action(self::SEND, [$this, 'send'], 10, 5);
        add_action('admin_post_wabizi_followup_test', [$this, 'send_test']);
        add_action('admin_post_wabizi_export_contacts', [$this, 'export_contacts']);
    }

    /* ---------------------------------------------------------------- settings */

    public static function settings() {
        $stored = get_option(self::OPT, []);
        $stored = is_array($stored) ? $stored : [];
        $settings = wp_parse_args($stored, [
            'enabled' => 'no', 'consent_key' => 'wabizi_whatsapp_marketing_optin',
            'daily_limit' => 50, 'test_phone' => '', 'banner_url' => '',
            'shop_url' => home_url('/'), 'app_url' => '',
            'optin_default' => 'yes', 'optin_mode' => '', 'phone_format' => 'international', 'timezone' => self::site_timezone(), 'consent_text' => '',
            'window_start' => 19, 'window_end' => 22, 'min_gap_days' => 7,
            'webhook_url' => '', 'campaigns' => null, 'followup_webhook' => '',
        ]);
        if (!is_array($settings['campaigns'])) $settings['campaigns'] = self::legacy_campaigns($settings);
        $settings['consent_key'] = sanitize_key(apply_filters('wabizi_oe_consent_key', $settings['consent_key'])) ?: 'wabizi_whatsapp_marketing_optin';
        // Checkout box: ticked / unticked / hidden (every checkout customer opted in). 0.2.12 and earlier stored only optin_default.
        if (!in_array($settings['optin_mode'], ['ticked', 'unticked', 'hidden'], true)) {
            $settings['optin_mode'] = $settings['optin_default'] === 'no' ? 'unticked' : 'ticked';
        }
        $settings['optin_default'] = $settings['optin_mode'] === 'unticked' ? 'no' : 'yes';
        // Test phones saved by 0.2.3 were 10 digits without the country code.
        $settings['test_phone'] = self::phone($settings['test_phone']);
        return $settings;
    }

    /** The WordPress site time zone when it is a named zone, else UTC. */
    public static function site_timezone() {
        $name = function_exists('wp_timezone_string') ? wp_timezone_string() : '';
        return in_array($name, timezone_identifiers_list(), true) ? $name : 'UTC';
    }

    /** Settings from 0.2.4 and earlier (one webhook, 60 then every 30 days) become two campaigns. */
    private static function legacy_campaigns($settings) {
        if (empty($settings['webhook_url'])) return [];
        $base = ['enabled' => 'yes', 'webhook_url' => $settings['webhook_url'], 'days' => 60, 'repeat_days' => 30,
            'min_points' => 0, 'daily_limit' => (int)$settings['daily_limit'], 'banner_url' => '', 'legacy' => 1];
        return [
            array_merge($base, ['id' => 'winback-legacy', 'name' => 'Win-back (previous buyers)', 'type' => 'winback']),
            array_merge($base, ['id' => 'never-ordered-legacy', 'name' => 'Never ordered', 'type' => 'never_ordered']),
        ];
    }

    public function register() {
        register_setting('wabizi_oe_followups_group', self::OPT, ['type' => 'array', 'sanitize_callback' => [$this, 'sanitize'], 'default' => []]);
    }

    public function sanitize($raw) {
        $raw = is_array($raw) ? $raw : [];
        $old = self::settings();
        $entered_test_phone = trim((string)($raw['test_phone'] ?? ''));
        $timezone = sanitize_text_field($raw['timezone'] ?? '');
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = self::site_timezone();
            add_settings_error(self::OPT, 'timezone', 'Unknown time zone; ' . $timezone . ' was used.');
        }
        $start = min(23, absint($raw['window_start'] ?? 19));
        $end = min(24, absint($raw['window_end'] ?? 22));
        if ($end <= $start) {
            add_settings_error(self::OPT, 'window', 'The sending window must end after it starts; 19:00–22:00 was kept.');
            $start = 19; $end = 22;
        }
        $value = [
            'enabled' => !empty($raw['enabled']) ? 'yes' : 'no',
            // Not on the page since 0.2.28; a key saved earlier is kept. Developers can use the wabizi_oe_consent_key filter.
            'consent_key' => sanitize_key($raw['consent_key'] ?? $old['consent_key']) ?: 'wabizi_whatsapp_marketing_optin',
            'daily_limit' => min(1000, max(1, absint($raw['daily_limit'] ?? 50))),
            'test_phone' => self::phone($raw['test_phone'] ?? ''),
            // Not on the page since 0.2.27 (the banner lives in the Wabizi template); earlier values are kept and still sent.
            'banner_url' => Wabizi_WC_Order_Events::public_url($raw['banner_url'] ?? $old['banner_url']),
            'shop_url' => Wabizi_WC_Order_Events::public_url($raw['shop_url'] ?? $old['shop_url']),
            'app_url' => Wabizi_WC_Order_Events::public_url($raw['app_url'] ?? $old['app_url']),
            'optin_mode' => in_array($raw['optin_mode'] ?? '', ['ticked', 'unticked', 'hidden'], true) ? $raw['optin_mode'] : 'ticked',
            'consent_text' => sanitize_text_field($raw['consent_text'] ?? ''),
            'phone_format' => ($raw['phone_format'] ?? '') === 'national' ? 'national' : 'international',
            'timezone' => $timezone, 'window_start' => $start, 'window_end' => $end,
            'min_gap_days' => min(365, absint($raw['min_gap_days'] ?? 7)),
            'webhook_url' => '', 'campaigns' => [],
            'followup_webhook' => Wabizi_WC_Order_Events::public_url($raw['followup_webhook'] ?? ''),
        ];
        if (trim((string)($raw['followup_webhook'] ?? '')) !== '' && !$value['followup_webhook']) {
            add_settings_error(self::OPT, 'followup_webhook', 'The follow-up webhook URL is not valid.');
        }

        $old_by_id = [];
        foreach ($old['campaigns'] as $campaign) $old_by_id[$campaign['id']] = $campaign;
        foreach ((array)($raw['campaigns'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $name = sanitize_text_field($row['name'] ?? '');
            $type = sanitize_key($row['type'] ?? '');
            $url = esc_url_raw($row['webhook_url'] ?? '');
            if ($name === '' && $url === '') continue;
            $campaign = [
                'id' => sanitize_key($row['id'] ?? '') ?: 'c' . substr(md5(wp_generate_uuid4()), 0, 10),
                'name' => $name, 'type' => $type, 'webhook_url' => $url,
                'enabled' => !empty($row['enabled']) ? 'yes' : 'no',
                'days' => max(1, absint($row['days'] ?? 60)),
                'repeat_days' => absint($row['repeat_days'] ?? 30),
                'min_points' => absint($row['min_points'] ?? 0),
                'daily_limit' => min(1000, max(1, absint($row['daily_limit'] ?? 50))),
                'banner_url' => Wabizi_WC_Order_Events::public_url($row['banner_url'] ?? ($old_by_id[sanitize_key($row['id'] ?? '')]['banner_url'] ?? '')),
                'custom_text' => sanitize_text_field($row['custom_text'] ?? ''),
                'phones' => implode("\n", self::parse_phones($row['phones'] ?? '')),
                'starts_at' => self::local_datetime($row['starts_at'] ?? ''),
                'ends_at' => self::local_datetime($row['ends_at'] ?? ''),
            ];
            if (!empty($old_by_id[$campaign['id']]['legacy'])) $campaign['legacy'] = 1;
            $error = '';
            if ($name === '') $error = 'needs a name';
            elseif (!isset(self::TYPES[$type])) $error = 'needs a type';
            elseif ($url !== '' && !wp_http_validate_url($url)) $error = 'has an invalid webhook URL';
            elseif ($url === '' && !$value['followup_webhook']) $error = 'needs the follow-up webhook URL (top of the page)';
            elseif ($campaign['starts_at'] && $campaign['ends_at'] && $campaign['ends_at'] <= $campaign['starts_at']) $error = 'must end after it starts';
            elseif ($type === 'points' && $campaign['min_points'] < 1) $error = 'needs a minimum points value';
            elseif ($type === 'selected' && $campaign['phones'] === '') $error = 'needs at least one valid phone number';
            if ($error) {
                add_settings_error(self::OPT, 'campaign_' . md5($name . $url), 'Campaign "' . ($name ?: 'unnamed') . '" ' . $error . ' and was not saved.');
                continue;
            }
            $value['campaigns'][] = $campaign;
        }

        $active = array_filter($value['campaigns'], function ($c) { return $c['enabled'] === 'yes'; });
        if ($value['enabled'] === 'yes' && (!$active || !$value['consent_key'])) {
            add_settings_error(self::OPT, 'missing', 'Add at least one enabled campaign and the marketing opt-in meta key before enabling.');
            $value['enabled'] = 'no';
        }
        if ($entered_test_phone !== '' && !$value['test_phone']) {
            add_settings_error(self::OPT, 'test_phone', 'Test phone is not a valid mobile number. Follow-ups were disabled.');
            $value['enabled'] = 'no';
        }
        $window_changed = $old['timezone'] !== $value['timezone'] || (int)$old['window_start'] !== $start;
        if (($old['enabled'] === 'yes' && $value['enabled'] === 'no') || $window_changed) $this->unschedule();
        return $value;
    }

    /* ---------------------------------------------------------------- helpers */

    /** WhatsApp-ready number with country code, e.g. 919876543210. */
    private static function phone($raw, $country = '') {
        return Wabizi_WC_Phone::normalize($raw, $country);
    }

    /** One number per line (commas also work); returns unique WhatsApp-format numbers. */
    private static function parse_phones($text) {
        $list = [];
        foreach (preg_split('/[\r\n,;]+/', (string)$text) as $line) {
            $phone = self::phone($line);
            if ($phone) $list[$phone] = $phone;
        }
        return array_values($list);
    }

    private static function opted_out($order, $user) {
        if ($user && self::yes(get_user_meta($user->ID, 'wabizi_marketing_optout', true))) return true;
        return $order && self::yes($order->get_meta('wabizi_marketing_optout', true));
    }

    private static function user_phone($user_id) {
        return Wabizi_WC_Phone::from_user($user_id);
    }

    private static function tz() {
        $name = self::settings()['timezone'];
        try { return new DateTimeZone($name); } catch (Exception $e) { return new DateTimeZone('UTC'); }
    }
    /** "2026-10-20T10:00" (store time) or ''. */
    private static function local_datetime($value) {
        $value = trim((string)$value);
        return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value) ? $value : '';
    }

    /** True while the campaign's optional start/end (store time) allows sending. */
    public static function in_run_time($campaign) {
        $now = self::local_now()->format('Y-m-d\TH:i');
        if (!empty($campaign['starts_at']) && $now < $campaign['starts_at']) return false;
        if (!empty($campaign['ends_at']) && $now >= $campaign['ends_at']) return false;
        return true;
    }

    private static function webhook($campaign, $settings) {
        return !empty($campaign['webhook_url']) ? $campaign['webhook_url'] : (string)$settings['followup_webhook'];
    }

    private static function local_now() { return new DateTimeImmutable('now', self::tz()); }

    private static function in_window() {
        $s = self::settings();
        $hour = (int)self::local_now()->format('G');
        return $hour >= (int)$s['window_start'] && $hour < (int)$s['window_end'];
    }

    private static function next_window() {
        $now = self::local_now();
        $start = $now->setTime((int)self::settings()['window_start'], 0, 0);
        if ($now >= $start) $start = $start->modify('+1 day');
        return $start->getTimestamp();
    }

    /** Checks every hour; scan() itself only works inside the sending window. */
    public function ensure_schedule() {
        if (self::settings()['enabled'] !== 'yes') return;
        // 0.2.24 and earlier checked once a day at the window start; a late or missed run lost the whole day.
        if (get_option('wabizi_oe_followup_schedule') !== 'hourly') {
            $this->unschedule();
            update_option('wabizi_oe_followup_schedule', 'hourly', false);
        }
        if (function_exists('as_schedule_recurring_action')) {
            if (!as_next_scheduled_action(self::SCAN, [], self::GROUP)) {
                as_schedule_recurring_action(time() + MINUTE_IN_SECONDS, HOUR_IN_SECONDS, self::SCAN, [], self::GROUP, true);
            }
        } elseif (!wp_next_scheduled(self::SCAN)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'hourly', self::SCAN);
        }
    }

    /** Next automatic check as a timestamp, or 0. */
    public static function next_scan() {
        $next = function_exists('as_next_scheduled_action') ? as_next_scheduled_action(self::SCAN, [], self::GROUP) : false;
        if ($next === true) return time(); // Running right now.
        if (!$next) $next = wp_next_scheduled(self::SCAN);
        return (int)$next;
    }

    private function unschedule() {
        if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions(self::SCAN, [], self::GROUP);
        wp_clear_scheduled_hook(self::SCAN);
        // Existing individual sends check enabled again before posting.
    }

    private static function log($message, $level = 'info') {
        if (function_exists('wc_get_logger')) wc_get_logger()->log($level, $message, ['source' => self::GROUP]);
    }

    private static function yes($value) {
        return in_array(strtolower(trim((string)$value)), ['1', 'yes', 'true', 'on', 'opt_in', 'opted_in'], true);
    }

    private static function consent($key, $order = null, $user = null) {
        $user_id = $user ? (int)$user->ID : ($order ? (int)$order->get_customer_id() : 0);
        if ($user_id && self::yes(get_user_meta($user_id, 'wabizi_marketing_optout', true))) return false;
        if ($user_id && get_user_meta($user_id, 'wabizi_marketing_consent_source', true) === 'admin_profile') {
            return self::yes(get_user_meta($user_id, $key, true));
        }
        if ($order && self::yes($order->get_meta('wabizi_marketing_optout', true))) return false;
        $user_value = $user_id ? get_user_meta($user_id, $key, true) : '';
        $order_value = $order ? $order->get_meta($key, true) : '';
        return self::yes($user_value) || self::yes($order_value);
    }

    /** Marketing permission for an order and/or customer, with the configured opt-in key. */
    public static function has_consent($order = null, $user = null) {
        return self::consent(self::settings()['consent_key'], $order, $user);
    }

    private static function campaign($settings, $id) {
        foreach ($settings['campaigns'] as $campaign) {
            if ($campaign['id'] === $id) return $campaign;
        }
        return null;
    }

    /* ---------------------------------------------------------------- per-customer state */

    private static function state_key($phone) { return 'wabizi_oe_followup_' . hash('sha256', $phone); }
    private static function state($phone) {
        $state = get_option(self::state_key($phone), []);
        // 0.2.3 stored Indian numbers as 10 digits; keep their send history.
        if (!$state && strlen($phone) === 12 && strpos($phone, '91') === 0) {
            $state = get_option(self::state_key(substr($phone, 2)), []);
        }
        return is_array($state) ? $state : [];
    }

    private static function campaign_last_sent($state, $campaign) {
        if (isset($state['campaigns'][$campaign['id']])) return absint($state['campaigns'][$campaign['id']]);
        // Sends made before campaigns existed count for the migrated campaigns.
        return !empty($campaign['legacy']) ? absint($state['last_sent_at'] ?? 0) : 0;
    }

    /**
     * Win-back / never ordered: first message X days after the anchor (latest order or registration),
     * then every repeat_days (0 = once) until a new order resets the anchor.
     * Points: first message as soon as the balance qualifies, then every repeat_days (0 = once).
     */
    private static function skip($reason) {
        self::$skipped[$reason] = (self::$skipped[$reason] ?? 0) + 1;
        return false;
    }

    private static function skipped_text() {
        $parts = [];
        foreach (self::$skipped as $reason => $n) $parts[] = $n . ' ' . (self::SKIP_LABELS[$reason] ?? $reason);
        return implode(', ', $parts);
    }

    /** Consent check inside candidates(), counting who is left out. */
    private static function allowed($key, $order = null, $user = null) {
        return self::consent($key, $order, $user) ?: self::skip('no_permission');
    }

    private static function eligible($phone, $campaign, $anchor, $settings) {
        if (!$phone) return false;
        if ($settings['test_phone'] && $settings['test_phone'] !== $phone) return self::skip('test_phone');
        $state = self::state($phone);
        $last = self::campaign_last_sent($state, $campaign);
        $repeat = absint($campaign['repeat_days']) * DAY_IN_SECONDS;
        if (in_array($campaign['type'], self::UNANCHORED, true)) {
            $due = !$last ? 0 : ($repeat ? $last + $repeat : PHP_INT_MAX);
        } elseif ($last && $last >= $anchor) {
            $due = $repeat ? $last + $repeat : PHP_INT_MAX;
        } else {
            $due = $anchor + absint($campaign['days']) * DAY_IN_SECONDS;
        }
        if (time() < $due) return self::skip('not_due');
        // At most one marketing message per customer every min_gap_days, across all campaigns.
        $any = absint($state['last_sent_at'] ?? 0);
        if ($any && time() < $any + absint($settings['min_gap_days']) * DAY_IN_SECONDS) return self::skip('min_gap');
        // A pending reservation prevents the same customer from being queued twice.
        if (absint($state['pending_until'] ?? 0) > time()) return self::skip('already_queued');
        return true;
    }

    /* ---------------------------------------------------------------- reward points */

    public static function points_available() {
        return class_exists('WC_Points_Rewards_Manager');
    }

    public static function points_balance($user_id) {
        $points = (self::points_available() && $user_id) ? (int)WC_Points_Rewards_Manager::get_users_points($user_id) : 0;
        return (int)apply_filters('wabizi_oe_points_balance', $points, $user_id);
    }

    private static function points_value($points) {
        $value = '';
        if ($points > 0 && self::points_available() && method_exists('WC_Points_Rewards_Manager', 'calculate_points_value')) {
            $value = (string)WC_Points_Rewards_Manager::calculate_points_value($points);
        }
        return (string)apply_filters('wabizi_oe_points_value', $value, $points);
    }

    /** User IDs whose points balance is at least $min, highest first. */
    private static function points_users($min) {
        global $wpdb, $wc_points_rewards;
        $ids = [];
        if (self::points_available()) {
            $table = (is_object($wc_points_rewards) && !empty($wc_points_rewards->user_points_db_tablename))
                ? $wc_points_rewards->user_points_db_tablename : $wpdb->prefix . 'wc_points_rewards_user_points';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
                $ids = $wpdb->get_col($wpdb->prepare('SELECT user_id FROM %i GROUP BY user_id HAVING SUM(points_balance) >= %d ORDER BY SUM(points_balance) DESC LIMIT 5000', $table, $min));
            }
        }
        return array_map('absint', (array)apply_filters('wabizi_oe_points_users', $ids, $min));
    }

    /* ---------------------------------------------------------------- candidates */

    private static function qualified_statuses() {
        $existing = array_map(function ($s) { return preg_replace('/^wc-/', '', $s); }, array_keys(wc_get_order_statuses()));
        return array_values(array_intersect(self::QUALIFIED, $existing));
    }

    private static function latest_by_phone($phone, $qualified) {
        $found = null;
        foreach (Wabizi_WC_Phone::variants($phone) as $format) {
            $args = ['limit' => 1, 'billing_phone' => $format, 'orderby' => 'date', 'order' => 'DESC'];
            if ($qualified) $args['status'] = self::QUALIFIED;
            $matches = wc_get_orders($args);
            if (!$matches) continue;
            $found_date = $found ? $found->get_date_created() : null;
            if (!$found || ($matches[0]->get_date_created() && (!$found_date ||
                $matches[0]->get_date_created()->getTimestamp() > $found_date->getTimestamp()))) {
                $found = $matches[0];
            }
        }
        return $found;
    }

    private static function has_ordered($user_id, $phone) {
        return (bool)wc_get_orders(['limit' => 1, 'customer_id' => $user_id, 'return' => 'ids']) ||
            (bool)self::latest_by_phone($phone, false);
    }

    /**
     * Up to $limit queue items for one campaign. $taken holds phones already picked today,
     * so a customer gets at most one campaign per evening.
     */
    private static function candidates($settings, $campaign, $limit, &$taken) {
        $list = [];
        $item = function ($phone, $order_id, $anchor, $user_id) use ($campaign) {
            return ['campaign' => $campaign['id'], 'phone' => $phone, 'order_id' => (int)$order_id,
                'anchor' => (int)$anchor, 'user_id' => (int)$user_id];
        };

        if ($campaign['type'] === 'winback') {
            $statuses = self::qualified_statuses();
            $seen = [];
            for ($page = 1; $statuses && $page <= 250 && count($list) < $limit; $page++) {
                $orders = wc_get_orders(['type' => 'shop_order', 'status' => $statuses, 'limit' => 100,
                    'paged' => $page, 'orderby' => 'date', 'order' => 'DESC']);
                foreach ($orders as $order) {
                    $phone = Wabizi_WC_Phone::from_order($order);
                    if (!$phone || isset($seen[$phone])) continue;
                    $seen[$phone] = true; // Most recent qualifying order wins, even if it has no consent.
                    if (isset($taken[$phone])) continue;
                    $date = $order->get_date_created();
                    if (!$date || !self::allowed($settings['consent_key'], $order) ||
                        !self::eligible($phone, $campaign, $date->getTimestamp(), $settings)) continue;
                    $list[] = $item($phone, $order->get_id(), $date->getTimestamp(), $order->get_customer_id());
                    $taken[$phone] = true;
                    if (count($list) >= $limit) break;
                }
                if (count($orders) < 100) break;
            }
        } elseif ($campaign['type'] === 'points') {
            foreach (self::points_users((int)$campaign['min_points']) as $user_id) {
                $user = get_userdata($user_id);
                $phone = $user ? self::user_phone($user_id) : '';
                if (!$phone || isset($taken[$phone])) continue;
                if (self::points_balance($user_id) < (int)$campaign['min_points'] ||
                    !self::allowed($settings['consent_key'], null, $user) ||
                    !self::eligible($phone, $campaign, 0, $settings)) continue;
                $latest = self::latest_by_phone($phone, true);
                $list[] = $item($phone, $latest ? $latest->get_id() : 0, 0, $user_id);
                $taken[$phone] = true;
                if (count($list) >= $limit) break;
            }
        } elseif ($campaign['type'] === 'everyone') {
            // Every customer number in the store (accounts and guest orders); only explicit opt-outs are skipped.
            foreach (self::contact_rows() as $row) {
                $phone = (string)$row[2];
                if (isset($taken[$phone]) || !self::eligible($phone, $campaign, 0, $settings)) continue;
                $order = self::latest_by_phone($phone, false) ?: null;
                $user_id = $order ? (int)$order->get_customer_id() : (int)($row[6] ?? 0);
                $user = $user_id ? get_userdata($user_id) : null;
                if (self::opted_out($order, $user)) { self::skip('opted_out'); continue; }
                $list[] = $item($phone, $order ? $order->get_id() : 0, 0, $user_id);
                $taken[$phone] = true;
                if (count($list) >= $limit) break;
            }
        } elseif ($campaign['type'] === 'all_optin') {
            // Buyers (latest order decides consent), then registered customers who never ordered.
            $statuses = self::qualified_statuses();
            $seen = [];
            for ($page = 1; $statuses && $page <= 250 && count($list) < $limit; $page++) {
                $orders = wc_get_orders(['type' => 'shop_order', 'status' => $statuses, 'limit' => 100,
                    'paged' => $page, 'orderby' => 'date', 'order' => 'DESC']);
                foreach ($orders as $order) {
                    $phone = Wabizi_WC_Phone::from_order($order);
                    if (!$phone || isset($seen[$phone])) continue;
                    $seen[$phone] = true;
                    if (isset($taken[$phone]) || !self::allowed($settings['consent_key'], $order) ||
                        !self::eligible($phone, $campaign, 0, $settings)) continue;
                    $list[] = $item($phone, $order->get_id(), 0, $order->get_customer_id());
                    $taken[$phone] = true;
                    if (count($list) >= $limit) break;
                }
                if (count($orders) < 100) break;
            }
            for ($page = 1; $page <= 250 && count($list) < $limit; $page++) {
                $users = get_users(['role' => 'customer', 'number' => 100, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC']);
                foreach ($users as $user) {
                    $phone = self::user_phone($user->ID);
                    if (!$phone || isset($seen[$phone]) || isset($taken[$phone])) continue;
                    $seen[$phone] = true;
                    if (!self::allowed($settings['consent_key'], null, $user) ||
                        !self::eligible($phone, $campaign, 0, $settings)) continue;
                    $list[] = $item($phone, 0, 0, $user->ID);
                    $taken[$phone] = true;
                    if (count($list) >= $limit) break;
                }
                if (count($users) < 100) break;
            }
        } elseif ($campaign['type'] === 'selected') {
            // The store owner picked these people, so only an explicit opt-out excludes them.
            foreach (self::parse_phones($campaign['phones'] ?? '') as $phone) {
                if (isset($taken[$phone]) || !self::eligible($phone, $campaign, 0, $settings)) continue;
                $order = self::latest_by_phone($phone, false);
                $user = $order && $order->get_customer_id() ? get_userdata($order->get_customer_id()) : null;
                if (self::opted_out($order, $user)) { self::skip('opted_out'); continue; }
                $list[] = $item($phone, $order ? $order->get_id() : 0, 0, $user ? $user->ID : 0);
                $taken[$phone] = true;
                if (count($list) >= $limit) break;
            }
        } elseif ($campaign['type'] === 'never_ordered') {
            for ($page = 1; $page <= 250 && count($list) < $limit; $page++) {
                $users = get_users(['role' => 'customer', 'number' => 100, 'paged' => $page,
                    'orderby' => 'ID', 'order' => 'ASC']);
                foreach ($users as $user) {
                    $phone = self::user_phone($user->ID);
                    if (!$phone || isset($taken[$phone])) continue;
                    if (!self::allowed($settings['consent_key'], null, $user)) continue;
                    $registered = (new DateTimeImmutable($user->user_registered, new DateTimeZone('UTC')))->getTimestamp();
                    if (!self::eligible($phone, $campaign, $registered, $settings)) continue;
                    if (self::has_ordered($user->ID, $phone)) continue;
                    $list[] = $item($phone, 0, $registered, $user->ID);
                    $taken[$phone] = true;
                    if (count($list) >= $limit) break;
                }
                if (count($users) < 100) break;
            }
        }
        return $list;
    }

    /* ---------------------------------------------------------------- scan & send */

    public function scan() {
        $settings = self::settings();
        if ($settings['enabled'] !== 'yes') return;
        if (!self::in_window()) return; // Hourly check; nothing to do outside the window.
        $lock = 'wabizi_oe_followup_scan_lock';
        if (!add_option($lock, time(), '', false)) {
            if (time() - absint(get_option($lock)) < 3600) return;
            delete_option($lock);
            if (!add_option($lock, time(), '', false)) return;
        }
        try {
            $now = self::local_now();
            $date = $now->format('Y-m-d');
            // One scan per evening, plus a new one when campaigns or limits change or a sale starts.
            $live = [];
            foreach ($settings['campaigns'] as $campaign) {
                if ($campaign['enabled'] === 'yes' && self::in_run_time($campaign)) $live[] = $campaign;
            }
            $sig = md5(wp_json_encode([$live, $settings['daily_limit'], $settings['test_phone'], $settings['min_gap_days']]));
            $day = get_option('wabizi_oe_followup_day', []);
            if (!is_array($day) || ($day['date'] ?? '') !== $date) {
                $old_batch = get_transient('wabizi_oe_followup_batch_' . $date); // Marker from 0.2.24 and earlier.
                $day = ['date' => $date, 'queued' => is_numeric($old_batch) ? (int)$old_batch : 0, 'sig' => ''];
            }
            if ($day['sig'] === $sig) return;
            $total = max(0, (int)$settings['daily_limit'] - (int)$day['queued']);
            $list = []; $taken = []; $counts = []; self::$skipped = [];
            foreach ($live as $campaign) {
                if (count($list) >= $total) continue;
                $limit = min((int)$campaign['daily_limit'], $total - count($list));
                $found = self::candidates($settings, $campaign, $limit, $taken);
                $counts[] = $campaign['id'] . '=' . count($found);
                $list = array_merge($list, $found);
            }
            $end = $now->setTime(min(23, (int)$settings['window_end']), (int)$settings['window_end'] >= 24 ? 59 : 0)->getTimestamp();
            $remaining = max(60, $end - time() - 60);
            $count = count($list);
            // Save the day marker before scheduling to avoid duplicate scans.
            update_option('wabizi_oe_followup_day', ['date' => $date, 'queued' => (int)$day['queued'] + $count, 'sig' => $sig], false);
            foreach ($list as $index => $item) {
                $at = time() + 5 + (int)floor($index * $remaining / max(1, $count));
                $state = self::state($item['phone']);
                $state['pending_until'] = $at + 36 * HOUR_IN_SECONDS;
                update_option(self::state_key($item['phone']), $state, false);
                $args = [$item['campaign'], $item['phone'], $item['order_id'], $item['anchor'], $item['user_id']];
                if (function_exists('as_schedule_single_action')) {
                    as_schedule_single_action($at, self::SEND, $args, self::GROUP, true);
                } else wp_schedule_single_event($at, self::SEND, $args);
            }
            $why = self::skipped_text();
            self::log('QUEUED date=' . $date . ' count=' . $count . ' limit=' . $total . ' ' . implode(' ', $counts) . ($why ? ' | left out: ' . $why : ''));
            update_option('wabizi_oe_followup_last_scan', ['time' => time(), 'count' => $count, 'detail' => implode(' ', $counts),
                'full' => $total < 1, 'why' => $why], false);
        } catch (Throwable $error) {
            self::log('SCAN_FAILED ' . $error->getMessage(), 'error');
            update_option('wabizi_oe_followup_last_scan', ['time' => time(), 'error' => $error->getMessage()], false);
        }
        finally { delete_option($lock); }
    }

    /** Args: campaign_id, phone, order_id, anchor, user_id. Also accepts 0.2.4 args (phone, order_id, anchor, segment, user_id). */
    public function send($a1, $a2, $a3, $a4, $a5) {
        if (in_array($a4, ['past_customer', 'never_ordered'], true)) {
            $campaign_id = $a4 === 'past_customer' ? 'winback-legacy' : 'never-ordered-legacy';
            list($phone, $order_id, $anchor, $user_id) = [$a1, $a2, $a3, $a5];
            if (strlen((string)$phone) === 10) $phone = '91' . $phone; // 10-digit args queued by 0.2.3
        } else {
            list($campaign_id, $phone, $order_id, $anchor, $user_id) = [$a1, $a2, $a3, $a4, $a5];
        }
        $settings = self::settings();
        $campaign = self::campaign($settings, (string)$campaign_id);
        $phone = self::phone($phone);
        if ($settings['enabled'] !== 'yes' || !$campaign || $campaign['enabled'] !== 'yes' || !$phone ||
            ($settings['test_phone'] && $settings['test_phone'] !== $phone)) return;
        if (!self::in_window()) {
            $span = max(60, ((int)$settings['window_end'] - (int)$settings['window_start']) * HOUR_IN_SECONDS - 5 * MINUTE_IN_SECONDS);
            $next = self::next_window() + random_int(0, $span);
            $args = [$campaign['id'], $phone, (int)$order_id, (int)$anchor, (int)$user_id];
            // Not unique: this same action is still "running", so a unique reschedule would be refused.
            $scheduled = function_exists('as_schedule_single_action')
                ? as_schedule_single_action($next, self::SEND, $args, self::GROUP)
                : wp_schedule_single_event($next, self::SEND, $args);
            $state = self::state($phone);
            $state['pending_until'] = $next + 36 * HOUR_IN_SECONDS;
            update_option(self::state_key($phone), $state, false);
            self::log(($scheduled ? 'DEFERRED to next window' : 'DEFER_FAILED') . ' campaign=' . $campaign['id'] . ' phone_hash=' . substr(hash('sha256', $phone), 0, 10), $scheduled ? 'info' : 'error');
            return;
        }
        $lock = 'wabizi_oe_followup_lock_' . hash('sha256', $phone);
        if (!add_option($lock, time(), '', false)) {
            if (time() - absint(get_option($lock)) < 120) return;
            delete_option($lock);
            if (!add_option($lock, time(), '', false)) return;
        }
        try {
            $state = self::state($phone);
            unset($state['pending_until']);
            update_option(self::state_key($phone), $state, false);

            $order = null; $user = null; $points = 0;
            if ($campaign['type'] === 'winback') {
                $order = wc_get_order(absint($order_id));
                if (!$order || Wabizi_WC_Phone::from_order($order) !== $phone ||
                    !self::consent($settings['consent_key'], $order)) return;
                $latest = self::latest_by_phone($phone, true);
                if ($latest && (int)$latest->get_id() !== (int)$order_id) return; // A newer order resets the clock.
                $user = $order->get_customer_id() ? get_userdata($order->get_customer_id()) : null;
            } elseif ($campaign['type'] === 'everyone') {
                $order = self::latest_by_phone($phone, false) ?: null;
                $user = $order && $order->get_customer_id() ? get_userdata($order->get_customer_id()) : (absint($user_id) ? get_userdata(absint($user_id)) : null);
                if (self::opted_out($order, $user)) return;
            } elseif ($campaign['type'] === 'selected') {
                if (!in_array($phone, self::parse_phones($campaign['phones'] ?? ''), true)) return; // Removed from the list.
                $order = self::latest_by_phone($phone, false) ?: null;
                $user = $order && $order->get_customer_id() ? get_userdata($order->get_customer_id()) : null;
                if (self::opted_out($order, $user)) return;
            } elseif ($campaign['type'] === 'all_optin' && $order_id) {
                $order = wc_get_order(absint($order_id));
                if (!$order || Wabizi_WC_Phone::from_order($order) !== $phone ||
                    !self::consent($settings['consent_key'], $order)) return;
                $user = $order->get_customer_id() ? get_userdata($order->get_customer_id()) : null;
            } else {
                $user = get_userdata(absint($user_id));
                if (!$user || self::user_phone($user->ID) !== $phone ||
                    !self::consent($settings['consent_key'], null, $user)) return;
                if ($campaign['type'] === 'never_ordered' && self::has_ordered($user->ID, $phone)) return;
                if ($campaign['type'] === 'points') {
                    if (self::points_balance($user->ID) < (int)$campaign['min_points']) return;
                    $order = self::latest_by_phone($phone, true);
                }
            }
            if (!self::eligible($phone, $campaign, absint($anchor), $settings)) return;
            if (!empty($campaign['ends_at']) && !self::in_run_time($campaign)) return; // The sale is over.
            if ($user) $points = self::points_balance($user->ID);

            list($code, $event_id) = self::post_followup($campaign, $settings, $phone, $order, $user, $points);
            if ($code >= 200 && $code < 300) {
                $state['last_sent_at'] = time();
                $state['campaigns'][$campaign['id']] = time();
                $state['last_event_id'] = $event_id;
                update_option(self::state_key($phone), $state, false);
                self::log('ACCEPTED event_id=' . $event_id . ' campaign=' . $campaign['id'] . ' HTTP=' . $code . ' (WhatsApp delivery unknown)');
            } else self::log('FAILED event_id=' . $event_id . ' campaign=' . $campaign['id'] . ' HTTP=' . $code . ' phone_hash=' . substr(hash('sha256', $phone), 0, 10), 'error');
        } catch (Throwable $error) { self::log('SEND_FAILED ' . $error->getMessage(), 'error'); }
        finally { delete_option($lock); }
    }


    /** Builds the follow-up payload and posts it to the campaign webhook. Returns [HTTP code, event_id]. */
    private static function post_followup($campaign, $settings, $phone, $order, $user, $points, $test = false) {
        $first = $order ? Wabizi_WC_Phone::clean_name($order->get_billing_first_name()) : '';
        $name = $order ? Wabizi_WC_Phone::clean_name($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()) : '';
        if (!$name && $user) {
            $first = Wabizi_WC_Phone::clean_name(get_user_meta($user->ID, 'first_name', true));
            $name = Wabizi_WC_Phone::clean_name($first . ' ' . get_user_meta($user->ID, 'last_name', true))
                ?: Wabizi_WC_Phone::clean_name($user->display_name);
        }
        if (!$first && $name) $first = strtok($name, ' ');
        $product = '';
        if ($order) {
            foreach ($order->get_items('line_item') as $line) { $product = $line->get_name(); break; }
        }
        $order_time = ($order && $order->get_date_created()) ? $order->get_date_created()->getTimestamp() : 0;
        $event_id = wp_generate_uuid4();
        $payload = [
            'event' => 'customer_followup', 'event_id' => $event_id,
            'campaign_id' => $campaign['id'], 'campaign_name' => $campaign['name'], 'campaign_type' => $campaign['type'],
            'segment' => self::SEGMENTS[$campaign['type']],
            'phone' => Wabizi_WC_Phone::for_wabizi($phone, self::settings()['phone_format']), 'phone_international' => $phone, 'customer_name' => $name ?: 'Customer', 'first_name' => $first ?: ($name ?: 'Customer'),
            'last_order_id' => $order ? $order->get_id() : 0,
            'last_order_number' => $order ? (string)$order->get_order_number() : '',
            'last_order_total' => $order ? (string)$order->get_total() : '',
            'last_order_date' => $order_time ? wp_date('Y-m-d', $order_time) : '',
            'last_product_name' => $product,
            'days_since_last_order' => $order_time ? (int)floor((time() - $order_time) / DAY_IN_SECONDS) : null,
            'points_balance' => $points,
            'points_value' => self::points_value($points),
            'custom_text' => (string)($campaign['custom_text'] ?? ''),
            'banner_url' => $campaign['banner_url'] ?: $settings['banner_url'],
            'shop_url' => $settings['shop_url'] ?: home_url('/'), 'app_url' => $settings['app_url'],
            'test' => $test,
        ];
        $headers = ['Content-Type' => 'application/json', 'X-Wabizi-Event-ID' => $event_id];
        $main = get_option('wabizi_oe_settings', []);
        if (is_array($main) && !empty($main['secret'])) $headers['X-Wabizi-Secret'] = $main['secret'];
        $response = wp_safe_remote_post(self::webhook($campaign, $settings), [
            'timeout' => 20, 'redirection' => 0,
            'headers' => $headers,
            'body' => wp_json_encode(apply_filters('wabizi_oe_followup_payload', $payload, $campaign, $order, $user)),
            'data_format' => 'body',
        ]);
        $code = is_wp_error($response) ? 0 : (int)wp_remote_retrieve_response_code($response);
        return [$code, $event_id];
    }

    /** "Send test now": one message to the test phone right away, ignoring the window and rules. */
    public function send_test() {
        if (!current_user_can(Wabizi_WC_Order_Events::capability())) wp_die('Not allowed.');
        check_admin_referer('wabizi_followup_test');
        $settings = self::settings();
        $campaign = self::campaign($settings, sanitize_key(wp_unslash($_GET['campaign'] ?? '')));
        $phone = $settings['test_phone'];
        if (!$campaign) {
            $result = ['error', 'Campaign not found. Save the campaign first.'];
        } elseif (!$phone) {
            $result = ['error', 'Fill in "Test phone only" (your own number) and Save, then press Send test now.'];
        } else {
            $order = self::latest_by_phone($phone, false) ?: null;
            $user = $order && $order->get_customer_id() ? get_userdata($order->get_customer_id()) : null;
            $points = $user ? self::points_balance($user->ID) : 0;
            list($code, $event_id) = self::post_followup($campaign, $settings, $phone, $order, $user, $points, true);
            self::log('TEST campaign=' . $campaign['id'] . ' HTTP=' . $code . ' event_id=' . $event_id, $code >= 200 && $code < 300 ? 'info' : 'error');
            $result = ($code >= 200 && $code < 300)
                ? ['success', 'Test sent to ' . $phone . ' for "' . $campaign['name'] . '". Wabizi accepted it (HTTP ' . $code . '). Check WhatsApp in a minute; if nothing arrives, check the Wabizi flow and template.']
                : ['error', 'Wabizi did not accept the test (HTTP ' . $code . '). Check the campaign webhook URL.'];
        }
        set_transient('wabizi_followup_test_' . get_current_user_id(), $result, 120);
        wp_safe_redirect(admin_url('admin.php?page=wabizi-order-events&tab=followups'));
        exit;
    }

    /* ---------------------------------------------------------------- contacts export */

    /**
     * Every customer number once, for importing into Wabizi contacts: registered customers
     * (billing or Digits number) first, then guest orders. Yields [name, phone, phone_international, email, opted_in, orders].
     */
    public static function contact_rows() {
        $settings = self::settings();
        $seen = [];
        for ($page = 1; $page <= 1000; $page++) {
            $users = get_users(['role__in' => ['customer', 'subscriber'], 'number' => 200, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC']);
            foreach ($users as $user) {
                $phone = self::user_phone($user->ID);
                if (!$phone || isset($seen[$phone])) continue;
                $seen[$phone] = true;
                $name = Wabizi_WC_Phone::clean_name(get_user_meta($user->ID, 'first_name', true) . ' ' . get_user_meta($user->ID, 'last_name', true))
                    ?: Wabizi_WC_Phone::clean_name(get_user_meta($user->ID, 'billing_first_name', true) . ' ' . get_user_meta($user->ID, 'billing_last_name', true))
                    ?: Wabizi_WC_Phone::clean_name($user->display_name);
                $orders = count(wc_get_orders(['limit' => -1, 'customer_id' => $user->ID, 'return' => 'ids']));
                yield [$name ?: 'Customer', Wabizi_WC_Phone::for_wabizi($phone, 'national'), $phone, (string)($user->user_email ?? ''),
                    self::consent($settings['consent_key'], null, $user) ? 'yes' : 'no', $orders, (int)$user->ID];
            }
            if (count($users) < 200) break;
        }
        // Guest checkouts (and customers whose order phone differs from their account phone).
        $guests = [];
        for ($page = 1; $page <= 1000; $page++) {
            $orders = wc_get_orders(['limit' => 200, 'paged' => $page, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order']);
            foreach ($orders as $order) {
                if (in_array($order->get_status(), Wabizi_WC_Order_Events::DRAFT_STATUSES, true)) continue;
                $phone = Wabizi_WC_Phone::from_order($order);
                if (!$phone || isset($seen[$phone])) continue;
                if (!isset($guests[$phone])) {
                    $name = Wabizi_WC_Phone::clean_name($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
                    $guests[$phone] = [$name ?: 'Customer', Wabizi_WC_Phone::for_wabizi($phone, 'national'), $phone, (string)$order->get_billing_email(),
                        self::consent($settings['consent_key'], $order) ? 'yes' : 'no', 0];
                } else {
                    if ($guests[$phone][4] === 'no' && self::consent($settings['consent_key'], $order)) $guests[$phone][4] = 'yes';
                    if ($guests[$phone][0] === 'Customer') {
                        $guests[$phone][0] = Wabizi_WC_Phone::clean_name($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()) ?: 'Customer';
                    }
                }
                $guests[$phone][5]++;
            }
            if (count($orders) < 200) break;
        }
        foreach ($guests as $row) yield $row;
    }

    /** "Download customers (CSV)": a file to import into Wabizi > Contacts. */
    public function export_contacts() {
        if (!current_user_can(Wabizi_WC_Order_Events::capability())) wp_die('Not allowed.');
        check_admin_referer('wabizi_export_contacts');
        $only_optin = !empty($_GET['optin']);
        if (function_exists('wc_set_time_limit')) wc_set_time_limit(0);
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . (sanitize_title(get_bloginfo('name')) ?: 'store') . '-customers-' . gmdate('Y-m-d') . '.csv"');
        // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file download, not HTML.
        echo "\xEF\xBB\xBF" . self::csv_line(['name', 'phone', 'phone_with_country_code', 'email', 'whatsapp_offers', 'orders']);
        foreach (self::contact_rows() as $row) {
            if ($only_optin && $row[4] !== 'yes') continue;
            // Leading = + - @ would run as a formula in Excel.
            $row = array_map(function ($v) { $v = (string)$v; return preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v; }, array_slice($row, 0, 6));
            echo self::csv_line($row);
        }
        // phpcs:enable
        exit;
    }

    /** One CSV row: every value quoted, quotes doubled. */
    private static function csv_line($values) {
        return implode(',', array_map(function ($v) { return '"' . str_replace('"', '""', (string)$v) . '"'; }, $values)) . "\r\n";
    }

    /* ---------------------------------------------------------------- admin page */

    private static function campaign_fields($i, $c) {
        $p = self::OPT . '[campaigns][' . $i . ']';
        $c = wp_parse_args($c, ['id' => '', 'name' => '', 'type' => 'winback', 'enabled' => 'yes', 'webhook_url' => '',
            'days' => 60, 'repeat_days' => 30, 'min_points' => 500, 'daily_limit' => 50, 'banner_url' => '',
            'custom_text' => '', 'phones' => '', 'starts_at' => '', 'ends_at' => '']);
        ?>
        <div class="wabizi-campaign" style="margin:12px 0;padding:12px;border:1px solid #c3c4c7;max-width:820px;background:#fff">
            <input type="hidden" name="<?php echo esc_attr($p . '[id]'); ?>" value="<?php echo esc_attr($c['id']); ?>">
            <p><label><input type="checkbox" name="<?php echo esc_attr($p . '[enabled]'); ?>" value="1" <?php checked($c['enabled'], 'yes'); ?>> Active</label>
            &nbsp; <input type="text" name="<?php echo esc_attr($p . '[name]'); ?>" value="<?php echo esc_attr($c['name']); ?>" placeholder="Campaign name, e.g. Miss you 45 days" aria-label="Campaign name" style="width:280px">
            <select name="<?php echo esc_attr($p . '[type]'); ?>" aria-label="Who receives it">
                <?php foreach (self::TYPES as $key => $label) : if ($key === 'points' && $c['type'] !== 'points' && !self::points_available()) continue; ?>
                <option value="<?php echo esc_attr($key); ?>" <?php selected($c['type'], $key); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select></p>
            <p><span class="wabizi-f-days">X days: <input type="number" min="1" style="width:80px" name="<?php echo esc_attr($p . '[days]'); ?>" value="<?php echo esc_attr($c['days']); ?>"> &nbsp;</span>
            <span class="wabizi-f-points">Minimum points: <input type="number" min="0" style="width:90px" name="<?php echo esc_attr($p . '[min_points]'); ?>" value="<?php echo esc_attr($c['min_points']); ?>"> &nbsp;</span>
            Send again every <input type="number" min="0" style="width:70px" name="<?php echo esc_attr($p . '[repeat_days]'); ?>" value="<?php echo esc_attr($c['repeat_days']); ?>"> days (0 = once)
            &nbsp; Max per day: <input type="number" min="1" max="1000" style="width:80px" name="<?php echo esc_attr($p . '[daily_limit]'); ?>" value="<?php echo esc_attr($c['daily_limit']); ?>"></p>
            <p><input class="regular-text" type="url" name="<?php echo esc_attr($p . '[webhook_url]'); ?>" value="<?php echo esc_attr($c['webhook_url']); ?>" placeholder="Own webhook URL (optional; empty = follow-up webhook)" aria-label="Own webhook URL">
            <button type="button" class="button wabizi-campaign-remove">Remove</button></p>
            <p><input type="text" class="large-text" name="<?php echo esc_attr($p . '[custom_text]'); ?>" value="<?php echo esc_attr($c['custom_text']); ?>" placeholder="Your own text, e.g. Navratri Sale: flat 20% off till 12 Oct. Code NAV20" aria-label="Custom text"><br><span class="description">Sent as <code>{{{custom_text}}}</code>. Map it to a template variable to change the message without a new template.</span></p>
            <p>Run only from <input type="datetime-local" name="<?php echo esc_attr($p . '[starts_at]'); ?>" value="<?php echo esc_attr($c['starts_at']); ?>"> to <input type="datetime-local" name="<?php echo esc_attr($p . '[ends_at]'); ?>" value="<?php echo esc_attr($c['ends_at']); ?>"> <span class="description">(optional, store time; e.g. a 24-hour sale. Nothing is sent after the end.)</span></p>
            <p class="wabizi-f-phones"><textarea class="large-text" rows="4" name="<?php echo esc_attr($p . '[phones]'); ?>" placeholder="One phone number per line, e.g. 9140412084" aria-label="Phone numbers"><?php echo esc_textarea($c['phones']); ?></textarea><br><span class="description">Only these numbers get this campaign (customers who opted out are skipped).</span></p>
            <?php if ($c['id']) : ?><p class="description">Campaign ID: <code><?php echo esc_html($c['id']); ?></code>
            &nbsp; <a class="button button-secondary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=wabizi_followup_test&campaign=' . rawurlencode($c['id'])), 'wabizi_followup_test')); ?>">Send test now</a>
            <span class="description">Sends one message to the "Test phone only" number right away (any time, no rules). Save changes first.</span></p><?php endif; ?>
        </div>
        <?php
    }

    /** Why automatic messages are or are not going out, in plain words. */
    private static function render_status($s) {
        $fmt = function ($ts) { return wp_date('j M, H:i', $ts, self::tz()); };
        $problems = [];
        $active = array_filter($s['campaigns'], function ($c) { return $c['enabled'] === 'yes'; });
        if ($s['enabled'] !== 'yes') $problems[] = 'Automatic sending is OFF. Tick "Enable follow-ups" below and press Save.';
        if (!$active) $problems[] = 'No campaign is enabled. Tick "Enabled" on at least one campaign.';
        if (!$s['followup_webhook'] && !array_filter($active, function ($c) { return !empty($c['webhook_url']); })) {
            $problems[] = 'The follow-up webhook URL is empty.';
        }
        if ($s['test_phone']) $problems[] = 'Test phone is filled, so automatic messages go ONLY to ' . $s['test_phone'] . '. Clear "Test phone only" and Save to send to customers.';
        $next = self::next_scan();
        if ($s['enabled'] === 'yes' && $next && $next < time() - 30 * MINUTE_IN_SECONDS) {
            $problems[] = 'Scheduled tasks are not running on this site (the check due at ' . $fmt($next) . ' has not run). Ask your host to enable WP-Cron or set up a server cron job.';
        }
        if ($s['enabled'] === 'yes' && defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            $problems[] = 'WP-Cron is turned off in wp-config.php (DISABLE_WP_CRON). Follow-ups only run if your host calls wp-cron.php from a server cron job.';
        }
        $last = get_option('wabizi_oe_followup_last_scan', []);
        echo '<div style="margin:12px 0;padding:12px;border:1px solid #c3c4c7;border-left:4px solid ' . ($problems ? '#d63638' : '#00a32a') . ';max-width:820px;background:#fff"><strong>Automatic sending status</strong><ul style="margin:6px 0 0 18px;list-style:disc">';
        foreach ($problems as $p) echo '<li style="color:#b32d2e">' . esc_html($p) . '</li>';
        if (!$problems) echo '<li>Automatic sending is ON.</li>';
        echo '<li>Messages go out between ' . (int)$s['window_start'] . ':00 and ' . (int)$s['window_end'] . ':00 (' . esc_html($s['timezone']) . '). Customers are checked every hour in that time.</li>';
        if ($s['enabled'] === 'yes' && $next) echo '<li>Next check: ' . esc_html($fmt($next)) . '.</li>';
        if (!empty($last['time'])) {
            $text = !empty($last['error']) ? 'failed: ' . $last['error']
                : (!empty($last['full']) ? 'the daily limit was already used up'
                : ($last['count'] ? $last['count'] . ' message(s) queued (' . $last['detail'] . ')'
                : 'nobody was due' . (!empty($last['why']) ? ' (left out: ' . $last['why'] . ')' : '')));
            echo '<li>Last check: ' . esc_html($fmt($last['time']) . ', ' . $text) . '.</li>';
        }
        echo '<li>Full log: WooCommerce &gt; Status &gt; Logs, source <code>' . esc_html(self::GROUP) . '</code>.</li></ul></div>';
    }

    public static function render_page() {
        if (!current_user_can(Wabizi_WC_Order_Events::capability())) return;
        $s = self::settings();
        $url = admin_url('admin.php?page=wabizi-order-events&tab=followups');
        $o = esc_attr(self::OPT);
        ?>
        <div class="wrap"><h1>Wabizi – Marketing Follow-ups</h1>
        <?php Wabizi_WC_Order_Events::tabs('followups'); ?>
        <?php settings_errors(self::OPT);
        $test_result = get_transient('wabizi_followup_test_' . get_current_user_id());
        if (is_array($test_result)) {
            delete_transient('wabizi_followup_test_' . get_current_user_id());
            echo '<div class="notice notice-' . esc_attr($test_result[0]) . ' is-dismissible"><p>' . esc_html($test_result[1]) . '</p></div>';
        } ?>
        <p>Each campaign picks customers by its own rule and sends them to its own Wabizi webhook. Only customers with marketing permission are included. A customer gets at most one campaign per evening, and at most one message every "minimum gap" days across all campaigns. Campaigns are checked from top to bottom.</p>
        <div style="margin:12px 0;padding:12px;border:1px solid #c3c4c7;max-width:820px;background:#fff"><strong>Customers for Wabizi contacts</strong><br>
        <a class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=wabizi_export_contacts'), 'wabizi_export_contacts')); ?>">Download all customers (CSV)</a>
        <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=wabizi_export_contacts&optin=1'), 'wabizi_export_contacts')); ?>">Only customers who allowed offers</a>
        <p class="description">Name and phone of every customer, each number once (registered customers and guest orders). Import this file in Wabizi Contacts / Phonebook. <code>phone</code> is without the country code, <code>phone_with_country_code</code> has it.</p></div>
        <?php if (class_exists('Wabizi_WC_Contact_Sync')) Wabizi_WC_Contact_Sync::render_box(); ?>
        <?php self::render_status($s); ?>
        <?php if (!self::points_available()) : ?><p class="description">Reward-points campaigns appear when the WooCommerce Points and Rewards plugin is active.</p><?php endif; ?>
        <form method="post" action="options.php"><?php settings_fields('wabizi_oe_followups_group'); ?>
        <h2>Follow-up webhook</h2>
        <p><input class="large-text" type="url" name="<?php echo esc_attr($o); ?>[followup_webhook]" value="<?php echo esc_attr($s['followup_webhook']); ?>" placeholder="https://wabizi.com/api/webhook/webhook/..."></p>
        <p class="description"><strong>Important:</strong> the flow must start with <em>Webhook Automation</em>, connected to the next node, or Wabizi receives the data but sends nothing. One Wabizi flow for all campaigns: Initial Node phone <code>{{{phone}}}</code>, then a Condition Router on <code>{{{campaign_name}}}</code>, and one approved template per campaign name. A campaign with its own URL uses that instead.</p>
        <h2>Campaigns</h2>
        <p class="description"><strong>No order for X days:</strong> X days after the customer's latest order. <strong>Reward points:</strong> customers whose balance is at least the minimum points. <strong>Never ordered:</strong> X days after account registration. <strong>All opted-in customers:</strong> everyone with permission, spread over several evenings by the daily limit (good for a sale). <strong>All customers with a number:</strong> every number in the store, old and new, with or without the offers tick (only opted-out customers are skipped); good for the first message to old customers, spread over evenings by the daily limit. <strong>Selected customers:</strong> only the phone numbers you paste. A new order restarts the win-back clock. For a one-time sale, set "Send again every" to 0.</p>
        <div id="wabizi-campaigns" data-next="<?php echo (int)count($s['campaigns']); ?>"><?php foreach ($s['campaigns'] as $i => $c) self::campaign_fields($i, $c); ?></div>
        <button type="button" class="button" id="wabizi-campaign-add">Add campaign</button>
        <template id="wabizi-campaign-template"><?php self::campaign_fields('__INDEX__', []); ?></template>
        <h2>General</h2>
        <table class="form-table">
        <tr><th>Enable follow-ups</th><td><label><input type="checkbox" name="<?php echo esc_attr($o); ?>[enabled]" value="1" <?php checked($s['enabled'], 'yes'); ?>> Queue evening messages</label><p>Keep off until each Wabizi campaign webhook and approved template are tested.</p></td></tr>
        <tr><th>Sending window</th><td><input type="number" min="0" max="23" style="width:70px" name="<?php echo esc_attr($o); ?>[window_start]" value="<?php echo esc_attr($s['window_start']); ?>">:00 to <input type="number" min="1" max="24" style="width:70px" name="<?php echo esc_attr($o); ?>[window_end]" value="<?php echo esc_attr($s['window_end']); ?>">:00, time zone <input type="text" name="<?php echo esc_attr($o); ?>[timezone]" value="<?php echo esc_attr($s['timezone']); ?>" placeholder="Asia/Kolkata"></td></tr>
        <tr><th>Daily limit (all campaigns)</th><td><input type="number" min="1" max="1000" name="<?php echo esc_attr($o); ?>[daily_limit]" value="<?php echo esc_attr($s['daily_limit']); ?>"><p>Keep this within your WhatsApp number's messaging limit.</p></td></tr>
        <tr><th>Minimum gap per customer</th><td><input type="number" min="0" max="365" style="width:80px" name="<?php echo esc_attr($o); ?>[min_gap_days]" value="<?php echo esc_attr($s['min_gap_days']); ?>"> days between any two marketing messages to the same customer</td></tr>
        <tr><th>Checkout offers box<br><span class="description" style="font-weight:normal">Customer's permission for offer messages</span></th><td><select name="<?php echo esc_attr($o); ?>[optin_mode]">
            <option value="ticked" <?php selected($s['optin_mode'], 'ticked'); ?>>Show the box, already ticked</option>
            <option value="unticked" <?php selected($s['optin_mode'], 'unticked'); ?>>Show the box, not ticked</option>
            <option value="hidden" <?php selected($s['optin_mode'], 'hidden'); ?>>No box: every customer who orders gets offers</option>
        </select><p>With "No box", each new order is recorded as opted in, unless that customer opted out earlier. The Block Checkout cannot pre-tick, so "already ticked" shows unticked there. <strong>Risk:</strong> Meta's WhatsApp policy asks for the customer's own opt-in for marketing. A pre-ticked box can lead to blocks/reports and a lower number quality rating. Order updates (confirmed, shipped) do not need this box.</p></td></tr>
        <tr><th>Checkout offers text<br><span class="description" style="font-weight:normal">Words next to that box</span></th><td><input class="large-text" name="<?php echo esc_attr($o); ?>[consent_text]" value="<?php echo esc_attr($s['consent_text']); ?>" placeholder="<?php echo esc_attr(Wabizi_WC_Marketing_Consent::DEFAULT_TEXT); ?>"><p>Shown next to the checkout box. <code>{store}</code> becomes your store name. Leave empty for the default.</p></td></tr>
        <tr><th>Test phone only</th><td><input name="<?php echo esc_attr($o); ?>[test_phone]" value="<?php echo esc_attr($s['test_phone']); ?>" placeholder="e.g. 919876543210"><p>When set, only this opted-in customer can be queued. Clear after a successful live test.</p></td></tr>
        </table>
        <details style="max-width:820px"><summary style="cursor:pointer"><strong>Advanced</strong> (usually no change needed)</summary>
        <table class="form-table">
        <tr><th>Phone format</th><td><select name="<?php echo esc_attr($o); ?>[phone_format]">
            <option value="international" <?php selected($s['phone_format'], 'international'); ?>>With country code (e.g. 919876543210)</option>
            <option value="national" <?php selected($s['phone_format'], 'national'); ?>>Without country code</option>
        </select><p>How the number is sent as <code>{{{phone}}}</code> to follow-up and contact flows. Keep "With country code": Wabizi follow-up flows deliver only that way.</p></td></tr>
        </table></details>
        <?php submit_button(); ?></form>
        <h2>Preview (no messages sent)</h2>
        <?php
        if (isset($_GET['wabizi_preview']) && check_admin_referer('wabizi_followup_preview', 'wabizi_nonce')) {
            $taken = []; $room = (int)$s['daily_limit'];
            echo '<p>Same rules as the evening check, right now. Daily limit for all campaigns together: ' . (int)$s['daily_limit'] . '.</p>';
            foreach ($s['campaigns'] as $c) {
                if ($c['enabled'] !== 'yes') continue;
                self::$skipped = [];
                $limit = min((int)$c['daily_limit'], $room);
                $found = $limit > 0 && self::in_run_time($c) ? self::candidates($s, $c, $limit, $taken) : [];
                $room -= count($found);
                $why = self::skipped_text();
                echo '<p><strong>' . esc_html($c['name'] . ' (' . (self::TYPES[$c['type']] ?? $c['type']) . ')') . '</strong>: '
                    . esc_html(count($found) . ' customer(s) would get it tonight (campaign max ' . (int)$c['daily_limit'] . ', room left today ' . $limit . ').'
                    . ($why ? ' Left out: ' . $why . '.' : '') . (count($found) > 5 ? ' First 5:' : '')) . '</p><ul>';
                foreach (array_slice($found, 0, 5) as $item) {
                    $extra = $c['type'] === 'points' ? ' · points ' . self::points_balance($item['user_id']) : ($item['order_id'] ? ' · last order #' . $item['order_id'] : '');
                    echo '<li>' . esc_html(substr($item['phone'], 0, 4) . '******' . substr($item['phone'], -2) . $extra) . '</li>';
                }
                echo '</ul>';
            }
        }
        ?>
        <p><a class="button" href="<?php echo esc_url(wp_nonce_url(add_query_arg('wabizi_preview', '1', $url), 'wabizi_followup_preview', 'wabizi_nonce')); ?>">Preview eligible customers</a></p>
        <p><a href="<?php echo esc_url(admin_url('admin.php?page=wc-status&tab=logs')); ?>">WooCommerce Logs</a>: source <code>wabizi-followups</code>. <a href="<?php echo esc_url(admin_url('admin.php?page=wc-status&tab=action-scheduler')); ?>">Scheduled Actions</a>: group <code>wabizi-followups</code>. HTTP 2xx means Wabizi accepted the webhook, not that WhatsApp delivered the template.</p>
        <h2>Wabizi Flow Builder variables</h2>
        <p>Initial Node phone path: <code>{{{phone}}}</code>. Template variables: <code>{{{customer_name}}}</code> <code>{{{first_name}}}</code> <code>{{{campaign_name}}}</code> <code>{{{days_since_last_order}}}</code> <code>{{{last_product_name}}}</code> <code>{{{last_order_number}}}</code> <code>{{{last_order_total}}}</code> <code>{{{points_balance}}}</code> <code>{{{points_value}}}</code> <code>{{{custom_text}}}</code> <code>{{{shop_url}}}</code>. Set the banner image in the Wabizi template itself. <code>everyone</code> campaigns use segment <code>everyone</code>. <code>segment</code> is <code>past_customer</code>, <code>reward_points</code>, <code>never_ordered</code>, <code>all_customers</code> or <code>selected_customers</code>.</p></div>
        <?php
    }
}
