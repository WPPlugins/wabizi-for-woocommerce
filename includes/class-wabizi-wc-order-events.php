<?php
// Main plugin class: settings page, order events and loading the other parts.
if (!defined('ABSPATH')) exit;

final class Wabizi_WC_Order_Events {
    const OPT = 'wabizi_oe_settings';
    const ACTION = 'wabizi_oe_deliver';
    const GROUP = 'wabizi-order-events';

    const DRAFT_STATUSES = ['checkout-draft', 'auto-draft', 'draft', 'trash'];
    const CREATED_FLAG = '_wabizi_oe_created_queued';

    public function __construct() {
        add_action('plugins_loaded', [$this, 'boot']);
        add_action('before_woocommerce_init', function () {
            if (class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', WABIZI_OE_FILE, true);
            }
        });
    }

    /** Capability for both settings tabs: Shop Managers too, unless an admin switched that off. */
    public static function capability() {
        $settings = get_option(self::OPT, []);
        $allow = !is_array($settings) || ($settings['shop_manager_access'] ?? 'yes') === 'yes';
        return $allow ? 'manage_woocommerce' : 'manage_options';
    }

    public function boot() {
        if (!class_exists('WooCommerce')) return;
        require_once __DIR__ . '/class-wabizi-wc-phone.php';
        require_once __DIR__ . '/class-wabizi-wc-followups.php';
        new Wabizi_WC_Followups();
        require_once __DIR__ . '/class-wabizi-wc-contact-sync.php';
        new Wabizi_WC_Contact_Sync();
        require_once __DIR__ . '/class-wabizi-wc-marketing-consent.php';
        new Wabizi_WC_Marketing_Consent();
        require_once __DIR__ . '/class-wabizi-wc-checkout-blocked.php';
        new Wabizi_WC_Checkout_Blocked();
        require_once __DIR__ . '/class-wabizi-wc-chat-order.php';
        new Wabizi_WC_Chat_Order();
        require_once __DIR__ . '/class-wabizi-wc-welcome.php';
        new Wabizi_WC_Welcome();
        require_once __DIR__ . '/class-wabizi-wc-seller-products.php';
        new Wabizi_WC_Seller_Products();
        if (class_exists('Wabizi_WC_Abandoned_Cart')) {
            // The old separate Abandoned Cart plugin is still active; running both would send every cart twice.
            add_action('admin_notices', function () {
                if (!current_user_can('activate_plugins')) return;
                echo '<div class="notice notice-warning"><p><strong>Wabizi:</strong> Abandoned Cart is now part of Wabizi for WooCommerce. Please deactivate and delete the old "Wabizi - WooCommerce Abandoned Cart" plugin; your settings and carts are kept.</p></div>';
            });
        } else {
            require_once __DIR__ . '/class-wabizi-wc-cart-recovery.php';
            new Wabizi_WC_Cart_Recovery();
            add_filter('option_page_capability_wabizi_ac_group', function () { return self::capability(); });
        }
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_enqueue_scripts', [$this, 'admin_assets']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('woocommerce_new_order', [$this, 'created'], 20, 2);
        // Block Checkout creates a draft first; the real order is placed here.
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'created_from_order'], 20);
        add_action('woocommerce_checkout_order_processed', [$this, 'created'], 20, 3);
        $cap = function () { return self::capability(); };
        add_filter('option_page_capability_wabizi_oe_group', $cap);
        add_filter('option_page_capability_wabizi_oe_followups_group', $cap);
        add_action('woocommerce_order_status_changed', [$this, 'status_changed'], 20, 4);
        add_action(self::ACTION, [$this, 'deliver'], 10, 7);
    }

    private function settings() {
        return wp_parse_args(get_option(self::OPT, []), [
            'enabled' => 'no',
            'created_url' => '',
            'status_url' => '',
            'status_urls' => [],
            'rules' => [],
            'secret' => '',
            'meta_keys' => '',
            'shop_manager_access' => 'yes',
            'phone_format' => 'national',
            'delete_data' => 'no',
        ]);
    }

    public function admin_menu() {
        add_submenu_page('woocommerce', 'Wabizi', 'Wabizi',
            self::capability(), 'wabizi-order-events', [$this, 'settings_page']);
    }

    /** Styles and scripts for the Wabizi settings pages only. */
    public function admin_assets() {
        if (!isset($_GET['page']) || sanitize_key(wp_unslash($_GET['page'])) !== 'wabizi-order-events') return;
        wp_enqueue_style('wabizi-admin', plugins_url('assets/admin.css', WABIZI_OE_FILE), [], WABIZI_OE_VERSION);
        wp_enqueue_script('wabizi-admin', plugins_url('assets/admin.js', WABIZI_OE_FILE), [], WABIZI_OE_VERSION, true);
    }

    public function register_settings() {
        register_setting('wabizi_oe_group', self::OPT, ['type' => 'array', 'sanitize_callback' => [$this, 'sanitize_settings'], 'default' => []]);
    }

    public function sanitize_settings($input) {
        $input = is_array($input) ? $input : [];
        $status_urls = [];
        $invalid = false;
        $submitted = is_array($input['status_urls'] ?? null) ? $input['status_urls'] : [];
        foreach (array_keys(wc_get_order_statuses()) as $status) {
            $slug = sanitize_key(preg_replace('/^wc-/', '', $status));
            $status_urls[$slug] = self::public_url($submitted[$slug] ?? '', $invalid);
        }
        $rules = [];
        $allowed = ['order_created' => true];
        foreach (array_keys(wc_get_order_statuses()) as $status) {
            $allowed[sanitize_key(preg_replace('/^wc-/', '', $status))] = true;
        }
        $created_url = self::public_url($input['created_url'] ?? '', $invalid);
        $status_url = self::public_url($input['status_url'] ?? '', $invalid);
        if ($invalid) {
            add_settings_error(self::OPT, 'invalid_url', 'A webhook URL was not a valid public URL and was not saved. Please check it.');
        }
        foreach ((array)($input['rules'] ?? []) as $row) {
            if (!is_array($row)) continue;
            $name = sanitize_text_field($row['name'] ?? '');
            $status = sanitize_key($row['status'] ?? '');
            $url = esc_url_raw($row['url'] ?? '');
            if ($name === '' && $status === '' && $url === '') continue;
            if ($name === '' || !isset($allowed[$status]) || !wp_http_validate_url($url)) {
                add_settings_error(self::OPT, 'invalid_rule', 'A webhook rule needs a name, a valid WooCommerce status and a valid public URL. Invalid rows were not saved.');
                continue;
            }
            $rules[] = ['name' => $name, 'status' => $status, 'url' => $url];
        }
        return [
            'enabled' => !empty($input['enabled']) ? 'yes' : 'no',
            'created_url' => $created_url,
            'status_url' => $status_url,
            'status_urls' => $status_urls,
            'rules' => $rules,
            'secret' => sanitize_text_field(wp_unslash((string)($input['secret'] ?? ''))),
            'meta_keys' => self::clean_meta_keys($input['meta_keys'] ?? ''),
            // Only an administrator can change who may manage these settings.
            'phone_format' => ($input['phone_format'] ?? '') === 'international' ? 'international' : 'national',
            'shop_manager_access' => current_user_can('manage_options')
                ? (!empty($input['shop_manager_access']) ? 'yes' : 'no')
                : $this->settings()['shop_manager_access'],
            'delete_data' => current_user_can('manage_options')
                ? (!empty($input['delete_data']) ? 'yes' : 'no')
                : $this->settings()['delete_data'],
        ];
    }

    /** A webhook URL that passes wp_http_validate_url(), or '' (and $invalid = true) when it does not. */
    public static function public_url($value, &$invalid = false) {
        $url = esc_url_raw(trim((string)$value));
        if ($url === '') return '';
        if (!wp_http_validate_url($url)) {
            $invalid = true;
            return '';
        }
        return $url;
    }

    /** The tab row shared by every Wabizi settings page. */
    public static function tabs($active) {
        $tabs = ['welcome' => 'Get Started', 'events' => 'Order Events', 'followups' => 'Marketing Follow-ups'];
        if (class_exists('Wabizi_WC_Cart_Recovery')) $tabs['cart'] = 'Abandoned Cart';
        $tabs['blocked'] = 'Blocked Checkout';
        $tabs['chatorder'] = 'WhatsApp Orders';
        $tabs['sellers'] = 'Seller Products';
        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $key => $label) {
            $url = admin_url('admin.php?page=wabizi-order-events&tab=' . $key);
            echo '<a class="nav-tab' . ($key === $active ? ' nav-tab-active' : '') . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    /** Comma or new-line separated order meta keys, at most 20. */
    private static function clean_meta_keys($raw) {
        $keys = [];
        foreach (preg_split('/[\s,]+/', (string)wp_unslash($raw)) as $key) {
            $key = preg_replace('/[^A-Za-z0-9_\-]/', '', $key);
            if ($key !== '' && !in_array($key, $keys, true)) $keys[] = $key;
        }
        return implode(', ', array_slice($keys, 0, 20));
    }

    /** Values of the order meta keys chosen in settings, keyed by meta key. */
    private function extra_meta($order, $settings) {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', (string)$settings['meta_keys']))) as $key) {
            $value = $order->get_meta($key, true);
            $out[$key] = is_scalar($value) ? (string)$value : (is_array($value) ? $value : '');
        }
        return $out;
    }

    public function settings_page() {
        if (!current_user_can(self::capability())) return;
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'events';
        if (!isset($_GET['tab']) && !Wabizi_WC_Welcome::is_set_up()) $tab = 'welcome';
        if ($tab === 'welcome') {
            Wabizi_WC_Welcome::render_page();
            return;
        }
        if ($tab === 'followups') {
            Wabizi_WC_Followups::render_page();
            return;
        }
        if ($tab === 'cart' && class_exists('Wabizi_WC_Cart_Recovery')) {
            Wabizi_WC_Cart_Recovery::render_page();
            return;
        }
        if ($tab === 'sellers') {
            Wabizi_WC_Seller_Products::render_page();
            return;
        }
        if ($tab === 'chatorder') {
            Wabizi_WC_Chat_Order::render_page();
            return;
        }
        if ($tab === 'blocked') {
            Wabizi_WC_Checkout_Blocked::render_page();
            return;
        }
        $s = $this->settings();
        ?>
        <div class="wrap">
            <h1>Wabizi – Order Events</h1>
            <?php self::tabs('events'); ?>
            <?php settings_errors(self::OPT); ?>
            <p>Order created and status changed can use separate Wabizi webhook automation URLs. A URL beside a status takes priority over the common status URL.</p>
            <form method="post" action="options.php">
                <?php settings_fields('wabizi_oe_group'); ?>
                <table class="form-table">
                    <tr><th>Enable</th><td><label><input type="checkbox" name="<?php echo esc_attr(self::OPT); ?>[enabled]" value="1" <?php checked($s['enabled'], 'yes'); ?>> Send order events</label></td></tr>
                    <tr><th>Order created URL</th><td><input class="regular-text" type="url" name="<?php echo esc_attr(self::OPT); ?>[created_url]" value="<?php echo esc_attr($s['created_url']); ?>" placeholder="https://wabizi.com/api/webhook/webhook/..."></td></tr>
                    <tr><th>Common status URL (optional)</th><td><input class="regular-text" type="url" name="<?php echo esc_attr(self::OPT); ?>[status_url]" value="<?php echo esc_attr($s['status_url']); ?>" placeholder="https://wabizi.com/api/webhook/webhook/..."><p class="description">Receives changes to every status that has no individual URL below.</p></td></tr>
                    <?php foreach (wc_get_order_statuses() as $status => $label) :
                        $slug = sanitize_key(preg_replace('/^wc-/', '', $status)); ?>
                    <tr><th><?php echo esc_html($label); ?> <code><?php echo esc_html($slug); ?></code></th><td><input class="regular-text" type="url" name="<?php echo esc_attr(self::OPT); ?>[status_urls][<?php echo esc_attr($slug); ?>]" value="<?php echo esc_attr($s['status_urls'][$slug] ?? ''); ?>" placeholder="Wabizi webhook URL (optional)"></td></tr>
                    <?php endforeach; ?>
                    <tr><th>Additional webhook rules</th><td>
                        <p class="description">Choose the actual WooCommerce status; the name is only a label. Each matching rule sends one request to its own URL. Leave the common URL blank if you only want these specific rules.</p>
                        <div id="wabizi-oe-rules" data-next="<?php echo (int)count((array)$s['rules']); ?>">
                            <?php foreach ((array)$s['rules'] as $i => $rule) $this->rule_fields($i, $rule); ?>
                        </div>
                        <button type="button" class="button" id="wabizi-oe-add">Add webhook</button>
                        <template id="wabizi-oe-template"><?php $this->rule_fields('__INDEX__', []); ?></template>
                    </td></tr>
                    <tr><th>Webhook secret (optional)</th><td><input class="regular-text" type="password" autocomplete="new-password" name="<?php echo esc_attr(self::OPT); ?>[secret]" value="<?php echo esc_attr($s['secret']); ?>"><p class="description">Sent as X-Wabizi-Secret on order events and marketing follow-ups if set.</p></td></tr>
                    <tr><th>Extra order fields (optional)</th><td><textarea class="large-text" rows="2" name="<?php echo esc_attr(self::OPT); ?>[meta_keys]" placeholder="_my_field, another_field"><?php echo esc_textarea($s['meta_keys']); ?></textarea><p class="description">Order custom field (meta) names to add to every order webhook, separated by commas. In Wabizi use <code>{{{meta.field_name}}}</code>. The order key (<code>{{{order_key}}}</code>), <code>{{{order_received_url}}}</code> and <code>{{{payment_url}}}</code> are always sent.</p></td></tr>
                    <tr><th>Phone format</th><td><select name="<?php echo esc_attr(self::OPT); ?>[phone_format]">
                        <option value="national" <?php selected($s['phone_format'], 'national'); ?>>Without country code for <?php echo esc_html(WC()->countries->get_base_country()); ?> numbers (e.g. 9140412084)</option>
                        <option value="international" <?php selected($s['phone_format'], 'international'); ?>>With country code (e.g. 919140412084)</option>
                    </select><p class="description">Use "without country code" when Wabizi adds the country code itself. Numbers from other countries always keep their country code. <code>phone_international</code> always has the full number.</p></td></tr>
                    <?php if (current_user_can('manage_options')) : ?>
                    <tr><th>Shop Manager access</th><td><label><input type="checkbox" name="<?php echo esc_attr(self::OPT); ?>[shop_manager_access]" value="1" <?php checked($s['shop_manager_access'], 'yes'); ?>> Shop Managers can view and save these settings</label><p class="description">Only administrators can change this option.</p></td></tr>
                    <tr><th>When the plugin is deleted</th><td><label><input type="checkbox" name="<?php echo esc_attr(self::OPT); ?>[delete_data]" value="1" <?php checked($s['delete_data'], 'yes'); ?>> Also delete all Wabizi settings and history</label><p class="description">Leave this off to keep your webhook links and settings when you delete and re-install the plugin (for example to update it).</p></td></tr>
                    <?php else : ?>
                    <input type="hidden" name="<?php echo esc_attr(self::OPT); ?>[shop_manager_access]" value="1">
                    <?php endif; ?>
                </table>
                <?php submit_button(); ?>
            </form>
            <h2>Delivery diagnostics</h2>
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=wc-status&tab=logs')); ?>">Open WooCommerce Logs</a> and select source <code>wabizi-order-events</code>. Search by order number or event ID. <a href="<?php echo esc_url(admin_url('admin.php?page=wc-status&tab=action-scheduler')); ?>">Open Scheduled Actions</a> and filter group <code>wabizi-order-events</code>.</p>
            <p><strong>Queued</strong> means WooCommerce scheduled a webhook. <strong>Accepted (HTTP 2xx)</strong> means Wabizi received it. WhatsApp <strong>delivered/failed</strong> is reported later by Meta to Wabizi, so check that message's Wabizi/Meta status for the final reason.</p>
            <h2>Wabizi Flow Builder variables</h2>
            <p><strong>Important:</strong> the flow must start with <em>Webhook Automation</em>, connected to the next node, or Wabizi receives the data but sends nothing. Initial Node phone path: <code>{{{phone}}}</code>. Paste these values into template fields:</p>
            <ul>
                <li>Order: <code>{{{number}}}</code> <code>{{{status}}}</code> <code>{{{total}}}</code> <code>{{{currency}}}</code> <code>{{{payment_method}}}</code> <code>{{{payment_method_title}}}</code></li>
                <li>Customer: <code>{{{customer_name}}}</code> <code>{{{billing.first_name}}}</code> <code>{{{phone}}}</code></li>
                <li>Products: <code>{{{product_name}}}</code> <code>{{{product_names}}}</code> <code>{{{product_list}}}</code> <code>{{{product_image}}}</code> <code>{{{total_products}}}</code> <code>{{{total_quantity}}}</code></li>
                <li>First item: <code>{{{line_items.0.name}}}</code> <code>{{{line_items.0.quantity}}}</code> <code>{{{line_items.0.image.src}}}</code></li>
                <li>Shipping: <code>{{{tracking_number}}}</code> <code>{{{tracking_url}}}</code> <code>{{{tracking.carrier}}}</code></li>
                <li>Rewards: <code>{{{reward_points_earned}}}</code> <code>{{{rewards.redeemed}}}</code></li>
            </ul>
            <p><code>product_list</code> format: Product Name x Quantity, separated by commas. Tracking and rewards may be empty until those plugins save data to the order.</p>
        </div>
        <?php
    }

    private function rule_fields($i, $rule) {
        $prefix = self::OPT . '[rules][' . $i . ']';
        ?>
        <div class="wabizi-oe-rule" style="margin:12px 0;padding:12px;border:1px solid #c3c4c7;max-width:750px">
            <input type="text" name="<?php echo esc_attr($prefix . '[name]'); ?>" value="<?php echo esc_attr($rule['name'] ?? ''); ?>" placeholder="Name, e.g. Delivered" aria-label="Webhook name">
            <select name="<?php echo esc_attr($prefix . '[status]'); ?>" aria-label="Trigger status">
                <option value="">Select event or status</option>
                <option value="order_created" <?php selected($rule['status'] ?? '', 'order_created'); ?>>Order created</option>
                <?php foreach (wc_get_order_statuses() as $key => $label) : $slug = sanitize_key(preg_replace('/^wc-/', '', $key)); ?>
                <option value="<?php echo esc_attr($slug); ?>" <?php selected($rule['status'] ?? '', $slug); ?>><?php echo esc_html($label . ' (' . $slug . ')'); ?></option>
                <?php endforeach; ?>
            </select><br>
            <input class="regular-text" style="margin-top:8px" type="url" name="<?php echo esc_attr($prefix . '[url]'); ?>" value="<?php echo esc_attr($rule['url'] ?? ''); ?>" placeholder="https://wabizi.com/api/webhook/webhook/..." aria-label="Wabizi webhook URL">
            <button type="button" class="button wabizi-oe-remove">Remove</button>
        </div>
        <?php
    }

    public function created($order_id, $order = null) {
        $order = $order instanceof WC_Order ? $order : wc_get_order(absint($order_id));
        if ($order) $this->created_from_order($order);
    }

    /** Queues order_created once per order, and never for drafts (Block Checkout, admin "Add order"). */
    public function created_from_order($order) {
        if (!$order instanceof WC_Order || in_array($order->get_status(), self::DRAFT_STATUSES, true)) return;
        if ($order->get_meta(self::CREATED_FLAG, true)) return;
        if (!$this->queue($order->get_id(), 'order_created', '', '', 30)) return;
        $order->update_meta_data(self::CREATED_FLAG, time());
        $order->save_meta_data();
    }

    public function status_changed($order_id, $old_status, $new_status, $order = null) {
        if ($old_status === $new_status || in_array((string)$new_status, self::DRAFT_STATUSES, true)) return;
        // Leaving a draft means the order was just placed (Block Checkout, admin-created orders).
        if (in_array((string)$old_status, self::DRAFT_STATUSES, true)) {
            $this->created_from_order($order instanceof WC_Order ? $order : wc_get_order(absint($order_id)));
        }
        $this->queue($order_id, 'order_status_changed', $old_status, $new_status, 15);
    }

    private function queue($order_id, $event, $old_status, $new_status, $delay) {
        $settings = $this->settings();
        if ($settings['enabled'] !== 'yes' || !$this->destinations($settings, $event, $new_status) || !absint($order_id)) return false;

        $args = [wp_generate_uuid4(), absint($order_id), $event, (string)$old_status, (string)$new_status, 1];
        $this->schedule(time() + $delay, $args);
        $this->log('QUEUED event=' . $event . ' order=#' . absint($order_id) . ' status=' . sanitize_key($new_status) . ' event_id=' . $args[0] . ' due_in=' . (int)$delay . 's');
        return true;
    }

    private function destination($settings, $event, $new_status) {
        if ($event === 'order_created') return $settings['created_url'];
        $slug = sanitize_key(preg_replace('/^wc-/', '', (string)$new_status));
        $specific = $settings['status_urls'][$slug] ?? '';
        return $specific !== '' ? $specific : $settings['status_url'];
    }

    private function destinations($settings, $event, $new_status) {
        $urls = [];
        $legacy = $this->destination($settings, $event, $new_status);
        if ($legacy) $urls[] = $legacy;
        $slug = sanitize_key(preg_replace('/^wc-/', '', (string)$new_status));
        foreach ((array)$settings['rules'] as $rule) {
            if (($rule['status'] ?? '') === ($event === 'order_created' ? 'order_created' : $slug) && !empty($rule['url'])) {
                $urls[] = $rule['url'];
            }
        }
        return array_values(array_unique($urls));
    }

    private function schedule($timestamp, $args) {
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action($timestamp, self::ACTION, $args, self::GROUP);
        } else {
            wp_schedule_single_event($timestamp, self::ACTION, $args);
        }
    }

    private function log($message, $level = 'info') {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->log($level, $message, ['source' => self::GROUP]);
        }
    }

    private function first_order_meta($order, $keys) {
        foreach ($keys as $key) {
            $value = $order->get_meta($key, true);
            if (is_scalar($value) && trim((string)$value) !== '') return (string)$value;
        }
        return '';
    }

    private function tracking($order) {
        $number = $this->first_order_meta($order, [
            '_tracking_number', 'tracking_number', '_delhivery_waybill',
            'delhivery_waybill', '_waybill', 'waybill', '_awb_number', 'awb_number',
        ]);
        $carrier = $this->first_order_meta($order, [
            '_tracking_provider', 'tracking_provider', '_shipping_provider', 'shipping_provider',
        ]);
        $url = $this->first_order_meta($order, [
            '_tracking_url', 'tracking_url', '_tracking_link', 'tracking_link',
        ]);
        $records = $order->get_meta('_wc_shipment_tracking_items', true);
        if (is_array($records) && !empty($records[0]) && is_array($records[0])) {
            $record = $records[0];
            if (!$number) $number = (string)($record['tracking_number'] ?? '');
            if (!$carrier) $carrier = (string)($record['tracking_provider'] ?? $record['custom_tracking_provider'] ?? '');
            if (!$url) $url = (string)($record['custom_tracking_link'] ?? '');
        }
        $aftership = $order->get_meta('_aftership_tracking_items', true);
        if (is_array($aftership) && !empty($aftership[0]) && is_array($aftership[0])) {
            $record = $aftership[0];
            if (!$number) $number = (string)($record['tracking_number'] ?? '');
            if (!$carrier) $carrier = (string)($record['slug'] ?? '');
        }
        if (!$number) $number = $this->first_order_meta($order, ['_aftership_tracking_number']);
        if (!$carrier) $carrier = $this->first_order_meta($order, ['_aftership_tracking_provider_name']);
        if (filter_var($number, FILTER_VALIDATE_URL)) {
            if (!$url) $url = $number;
            $path = trim((string)wp_parse_url($number, PHP_URL_PATH), '/');
            $number = $path !== '' ? basename($path) : '';
        }
        return apply_filters('wabizi_oe_tracking', [
            'number' => $number, 'carrier' => $carrier, 'url' => $url,
        ], $order);
    }

    private function rewards($order) {
        $earned = $this->first_order_meta($order, [
            '_points_earned', 'points_earned', '_ywpar_points_earned',
            '_wps_wpr_earned_points', 'wps_wpr_earned_points', '_wc_points_earned',
        ]);
        $redeemed = $this->first_order_meta($order, [
            '_points_redeemed', 'points_redeemed', '_ywpar_points_redeemed',
            '_wps_wpr_redeemed_points',
        ]);
        $redemption = $order->get_meta('_wc_points_logged_redemption', true);
        if ($redeemed === '' && is_array($redemption) && isset($redemption['points'])) {
            $redeemed = (string)$redemption['points'];
        }
        return apply_filters('wabizi_oe_rewards', [
            'earned' => is_numeric($earned) ? (float)$earned : null,
            'redeemed' => is_numeric($redeemed) ? (float)$redeemed : null,
        ], $order);
    }

    public function deliver($event_id, $order_id, $event, $old_status, $new_status, $attempt, $retry_url = '') {
        $settings = $this->settings();
        $urls = $this->destinations($settings, $event, $new_status);
        if ($retry_url !== '') $urls = array_values(array_filter($urls, function ($url) use ($retry_url) { return $url === $retry_url; }));
        if ($settings['enabled'] !== 'yes' || !$urls) {
            $this->log('SKIPPED event=' . $event . ' order=#' . absint($order_id) . ' event_id=' . $event_id . ' reason=' . ($settings['enabled'] !== 'yes' ? 'disabled' : 'no destination URL'), 'warning');
            return;
        }

        $order = wc_get_order(absint($order_id));
        if (!$order || !is_a($order, 'WC_Order')) {
            $this->log('Order #' . absint($order_id) . ' is unavailable for event ' . $event_id, 'warning');
            return;
        }
        // A queued status event may run after a later transition. Never send an
        // obsolete status template (including an Action Scheduler retry).
        if ($event === 'order_status_changed' && $order->get_status() !== (string)$new_status) {
            $this->log('SKIPPED event=' . $event . ' order=#' . $order->get_id() . ' queued_status=' . sanitize_key($new_status) . ' current_status=' . sanitize_key($order->get_status()) . ' event_id=' . $event_id . ' reason=status changed before delivery', 'warning');
            return;
        }

        if (in_array($order->get_status(), self::DRAFT_STATUSES, true)) {
            $this->log('SKIPPED event=' . $event . ' order=#' . $order->get_id() . ' event_id=' . $event_id . ' reason=draft order', 'warning');
            return;
        }
        $phone = Wabizi_WC_Phone::from_order($order);
        if ($phone === '') {
            $this->log('SKIPPED event=' . $event . ' order=#' . $order->get_id() . ' event_id=' . $event_id . ' reason=no valid phone number', 'warning');
            return;
        }

        $items = [];
        $names = [];
        $product_list = [];
        $total_quantity = 0;
        foreach ($order->get_items('line_item') as $line) {
            $product = $line->get_product();
            $image_id = $product ? $product->get_image_id() : 0;
            $image = $image_id ? wp_get_attachment_image_url($image_id, 'full') : '';
            $items[] = [
                'product_id' => $line->get_product_id(),
                'variation_id' => $line->get_variation_id(),
                'name' => $line->get_name(),
                'quantity' => (int)$line->get_quantity(),
                'price' => (string)$order->get_item_total($line, false, false),
                'image' => ['src' => $image ?: ''],
            ];
            $names[] = $line->get_name();
            $product_list[] = $line->get_name() . ' x ' . (int)$line->get_quantity();
            $total_quantity += (int)$line->get_quantity();
        }

        $status = $event === 'order_status_changed' ? (string)$new_status : $order->get_status();
        $tracking = ['number' => '', 'carrier' => '', 'url' => ''];
        $rewards = ['earned' => null, 'redeemed' => null];
        try {
            $tracking = $this->tracking($order);
            $rewards = $this->rewards($order);
        } catch (Throwable $error) {
            $this->log('Optional order metadata unavailable for #' . $order->get_id() . ': ' . $error->getMessage(), 'warning');
        }
        $payload = [
            'event' => $event,
            'event_id' => (string)$event_id,
            'order_id' => $order->get_id(),
            'id' => $order->get_id(),
            'number' => $order->get_order_number(),
            'order_key' => $order->get_order_key(),
            'order_received_url' => $order->get_checkout_order_received_url(),
            'payment_url' => $order->get_checkout_payment_url(),
            'status' => $status,
            'old_status' => (string)$old_status,
            'new_status' => (string)$new_status,
            'current_status' => $order->get_status(),
            'phone' => Wabizi_WC_Phone::for_wabizi($phone),
            'phone_international' => $phone,
            'phone_raw' => (string)$order->get_billing_phone(),
            'customer_name' => Wabizi_WC_Phone::clean_name($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()) ?: 'Customer',
            'first_name' => Wabizi_WC_Phone::clean_name($order->get_billing_first_name()) ?: 'Customer',
            'billing' => [
                'first_name' => $order->get_billing_first_name(),
                'last_name' => $order->get_billing_last_name(),
                'phone' => $order->get_billing_phone(),
                'email' => $order->get_billing_email(),
            ],
            'total' => (string)$order->get_total(),
            'currency' => $order->get_currency(),
            'payment_method' => $order->get_payment_method(),
            'payment_method_title' => $order->get_payment_method_title(),
            'product_name' => $names[0] ?? '',
            'product_names' => implode(', ', $names),
            'product_list' => implode(', ', $product_list),
            'product_image' => $items[0]['image']['src'] ?? '',
            'total_products' => count($items),
            'total_quantity' => $total_quantity,
            'tracking_number' => $tracking['number'] ?? '',
            'tracking_url' => $tracking['url'] ?? '',
            'tracking' => $tracking,
            'reward_points_earned' => $rewards['earned'] ?? null,
            'rewards' => $rewards,
            'line_items' => $items,
            'meta' => (object)$this->extra_meta($order, $settings),
        ];
        $payload = apply_filters('wabizi_oe_payload', $payload, $order, $event);

        $headers = ['Content-Type' => 'application/json', 'X-Wabizi-Event-ID' => (string)$event_id];
        if ($settings['secret'] !== '') $headers['X-Wabizi-Secret'] = $settings['secret'];
        foreach ($urls as $url) {
            $target_host = (string)wp_parse_url($url, PHP_URL_HOST);
            $this->log('POST event=' . $event . ' order=#' . $order->get_id() . ' status=' . $status . ' event_id=' . $event_id . ' attempt=' . absint($attempt) . ' host=' . $target_host);
            $response = wp_safe_remote_post($url, [
                'timeout' => 20,
                'redirection' => 0,
                'headers' => $headers,
                'body' => wp_json_encode($payload),
                'data_format' => 'body',
            ]);

            $code = is_wp_error($response) ? 0 : (int)wp_remote_retrieve_response_code($response);
            if ($code >= 200 && $code < 300) {
                $this->log('ACCEPTED event=' . $event . ' order=#' . $order->get_id() . ' status=' . $status . ' HTTP=' . $code . ' event_id=' . $event_id . ' host=' . $target_host . ' (WhatsApp delivery unknown)');
                continue;
            }

            $reason = is_wp_error($response)
                ? $response->get_error_message()
                : wp_remote_retrieve_response_message($response) . ' ' . wp_remote_retrieve_body($response);
            $reason = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', (string)$reason);
            $reason = preg_replace('/\+?\d[\d\s()-]{8,}\d/', '[phone]', $reason);
            $reason = substr(preg_replace('/\s+/', ' ', wp_strip_all_tags($reason)), 0, 500);
            $this->log('FAILED event=' . $event . ' order=#' . $order->get_id() . ' status=' . $status . ' HTTP=' . $code . ' event_id=' . $event_id . ' attempt=' . absint($attempt) . ' host=' . $target_host . ' reason=' . $reason, 'error');
            $retryable = is_wp_error($response) || $code === 408 || $code === 429 || $code >= 500;
            $delays = [1 => 60, 2 => 300, 3 => 900];
            if ($retryable && isset($delays[(int)$attempt])) {
                $this->schedule(time() + $delays[(int)$attempt], [
                    (string)$event_id, $order->get_id(), $event, $old_status, $new_status, (int)$attempt + 1, $url,
                ]);
                $this->log('RETRY_SCHEDULED event_id=' . $event_id . ' order=#' . $order->get_id() . ' attempt=' . ((int)$attempt + 1) . ' due_in=' . $delays[(int)$attempt] . 's', 'warning');
            }
        }
    }
}
