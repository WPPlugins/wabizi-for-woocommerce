<?php
if (!defined('ABSPATH')) exit;

/**
 * Sends store customers to a Wabizi webhook flow that saves them as contacts (Phonebook Manager
 * node), for Wabizi accounts without a contacts import. No WhatsApp message is sent by this class;
 * the Wabizi flow decides what to do with each contact.
 */
final class Wabizi_WC_Contact_Sync {
    const OPT = 'wabizi_oe_contact_sync';
    const QUEUE = 'wabizi_oe_contact_sync_queue';
    const BATCH = 'wabizi_oe_contact_sync_batch';
    const ONE = 'wabizi_oe_contact_sync_one';
    const GROUP = 'wabizi-contact-sync';
    const FLAG = '_wabizi_oe_contact_synced';
    const PER_BATCH = 25;

    public function __construct() {
        add_action('admin_post_wabizi_contact_sync_save', [$this, 'save']);
        add_action('admin_post_wabizi_contact_sync_start', [$this, 'start']);
        add_action('admin_post_wabizi_contact_sync_stop', [$this, 'stop']);
        add_action(self::BATCH, [$this, 'batch']);
        add_action(self::ONE, [$this, 'one'], 10, 1);
        add_action('woocommerce_order_status_changed', [$this, 'order_paid'], 20, 4);
    }

    public static function settings() {
        $s = get_option(self::OPT, []);
        return wp_parse_args(is_array($s) ? $s : [], [
            'webhook_url' => '', 'auto' => 'no', 'only_optin' => 'no',
            'total' => 0, 'done' => 0, 'failed' => 0, 'running' => 'no', 'started_at' => 0, 'finished_at' => 0,
        ]);
    }

    private static function update($changes) {
        update_option(self::OPT, array_merge(self::settings(), $changes), false);
    }

    private static function back() {
        wp_safe_redirect(admin_url('admin.php?page=wabizi-order-events&tab=followups#wabizi-contact-sync'));
        exit;
    }

    private static function guard($action) {
        if (!current_user_can(Wabizi_WC_Order_Events::capability())) wp_die('Not allowed.');
        check_admin_referer($action);
    }

    public function save() {
        self::guard('wabizi_contact_sync_save');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in self::guard().
        $url = esc_url_raw(wp_unslash($_POST['webhook_url'] ?? ''));
        self::update([
            'webhook_url' => wp_http_validate_url($url) ? $url : '',
            'auto' => !empty($_POST['auto']) ? 'yes' : 'no',
            'only_optin' => !empty($_POST['only_optin']) ? 'yes' : 'no',
        ]);
        // phpcs:enable
        self::back();
    }

    /** "Sync all customers now": snapshot the customer list, then send it in small batches. */
    public function start() {
        self::guard('wabizi_contact_sync_start');
        $s = self::settings();
        if ($s['webhook_url'] && $s['running'] !== 'yes') {
            if (function_exists('set_time_limit')) @set_time_limit(0);
            $rows = [];
            foreach (Wabizi_WC_Followups::contact_rows() as $row) {
                if ($s['only_optin'] === 'yes' && $row[4] !== 'yes') continue;
                $rows[] = $row;
            }
            update_option(self::QUEUE, $rows, false);
            self::update(['total' => count($rows), 'done' => 0, 'failed' => 0, 'running' => 'yes',
                'started_at' => time(), 'finished_at' => 0]);
            as_schedule_single_action(time() + 5, self::BATCH, [], self::GROUP);
        }
        self::back();
    }

    public function stop() {
        self::guard('wabizi_contact_sync_stop');
        as_unschedule_all_actions(self::BATCH, [], self::GROUP);
        delete_option(self::QUEUE);
        self::update(['running' => 'no', 'finished_at' => time()]);
        self::back();
    }

    public function batch() {
        $s = self::settings();
        if ($s['running'] !== 'yes' || !$s['webhook_url']) return;
        $rows = get_option(self::QUEUE, []);
        $rows = is_array($rows) ? $rows : [];
        $start = (int)$s['done'] + (int)$s['failed'];
        $done = (int)$s['done']; $failed = (int)$s['failed'];
        foreach (array_slice($rows, $start, self::PER_BATCH) as $row) {
            $code = self::post($s['webhook_url'], $row, 'bulk');
            if ($code >= 200 && $code < 300) $done++; else $failed++;
        }
        if ($done + $failed >= count($rows)) {
            delete_option(self::QUEUE);
            self::update(['done' => $done, 'failed' => $failed, 'running' => 'no', 'finished_at' => time()]);
            return;
        }
        self::update(['done' => $done, 'failed' => $failed]);
        as_schedule_single_action(time() + 30, self::BATCH, [], self::GROUP);
    }

    /** New customers: each paid order sends its customer once (the Phonebook node ignores repeats). */
    public function order_paid($order_id, $old_status, $new_status, $order = null) {
        $s = self::settings();
        if ($s['auto'] !== 'yes' || !$s['webhook_url'] || !in_array($new_status, ['processing', 'completed'], true)) return;
        $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);
        if (!$order || $order->get_meta(self::FLAG, true)) return;
        $order->update_meta_data(self::FLAG, time());
        $order->save_meta_data();
        as_schedule_single_action(time() + 60, self::ONE, [(int)$order->get_id()], self::GROUP);
    }

    public function one($order_id) {
        $s = self::settings();
        $order = wc_get_order($order_id);
        if (!$order || !$s['webhook_url']) return;
        $phone = Wabizi_WC_Phone::from_order($order);
        if (!$phone) return;
        $user = $order->get_customer_id() ? get_userdata($order->get_customer_id()) : null;
        $name = Wabizi_WC_Phone::clean_name($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        $optin = Wabizi_WC_Followups::has_consent($order, $user);
        if ($s['only_optin'] === 'yes' && !$optin) return;
        self::post($s['webhook_url'], [$name ?: 'Customer', Wabizi_WC_Phone::for_wabizi($phone, Wabizi_WC_Followups::settings()['phone_format']), $phone,
            (string)$order->get_billing_email(), $optin ? 'yes' : 'no', 0], 'new_order');
    }

    private static function post($url, $row, $source) {
        $name = (string)$row[0];
        $payload = [
            'event' => 'contact_sync', 'source' => $source,
            'phone' => Wabizi_WC_Phone::for_wabizi((string)$row[2], Wabizi_WC_Followups::settings()['phone_format']),
            'phone_international' => (string)$row[2],
            'customer_name' => $name, 'first_name' => strtok($name, ' ') ?: $name,
            'email' => (string)$row[3], 'whatsapp_offers' => (string)$row[4], 'orders' => (int)$row[5],
        ];
        $headers = ['Content-Type' => 'application/json'];
        $main = get_option('wabizi_oe_settings', []);
        if (is_array($main) && !empty($main['secret'])) $headers['X-Wabizi-Secret'] = $main['secret'];
        $response = wp_safe_remote_post($url, ['timeout' => 15, 'redirection' => 0, 'headers' => $headers,
            'body' => wp_json_encode(apply_filters('wabizi_oe_contact_sync_payload', $payload, $row)), 'data_format' => 'body']);
        return is_wp_error($response) ? 0 : (int)wp_remote_retrieve_response_code($response);
    }

    public static function render_box() {
        $s = self::settings();
        $nonce = function ($a) { wp_nonce_field($a); };
        ?>
        <div id="wabizi-contact-sync" style="margin:12px 0;padding:12px;border:1px solid #c3c4c7;max-width:820px;background:#fff">
        <strong>Sync customers to Wabizi contacts</strong>
        <p class="description">In Wabizi, make a new flow: Initial Node = Webhook Automation, phone <code>{{{phone}}}</code>, then a <em>Phonebook Manager</em> node (Add contact) with name <code>{{{customer_name}}}</code>. Do not add a Send WA Template node to this flow. Paste that flow's webhook URL here.</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="wabizi_contact_sync_save"><?php $nonce('wabizi_contact_sync_save'); ?>
            <p><input class="regular-text" type="url" name="webhook_url" value="<?php echo esc_attr($s['webhook_url']); ?>" placeholder="Wabizi webhook URL of the contacts flow" aria-label="Contacts flow webhook URL"></p>
            <p><label><input type="checkbox" name="auto" value="1" <?php checked($s['auto'], 'yes'); ?>> Also add every new customer automatically (after a paid order)</label><br>
            <label><input type="checkbox" name="only_optin" value="1" <?php checked($s['only_optin'], 'yes'); ?>> Only customers who allowed WhatsApp offers</label></p>
            <p><button class="button">Save</button></p>
        </form>
        <?php if ($s['webhook_url']) : ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
            <?php if ($s['running'] === 'yes') : ?>
                <input type="hidden" name="action" value="wabizi_contact_sync_stop"><?php $nonce('wabizi_contact_sync_stop'); ?>
                <p>Syncing: <?php echo (int)$s['done']; ?> of <?php echo (int)$s['total']; ?> sent<?php echo $s['failed'] ? ', ' . (int)$s['failed'] . ' failed' : ''; ?>. About <?php echo (int)(self::PER_BATCH * 2); ?> per minute; reload to see progress. <button class="button">Stop</button></p>
            <?php else : ?>
                <input type="hidden" name="action" value="wabizi_contact_sync_start"><?php $nonce('wabizi_contact_sync_start'); ?>
                <p><button class="button button-primary">Sync all customers now</button>
                <?php if ($s['finished_at']) : ?><span class="description">Last sync: <?php echo (int)$s['done']; ?> of <?php echo (int)$s['total']; ?> sent<?php echo $s['failed'] ? ', ' . (int)$s['failed'] . ' failed' : ''; ?>.</span><?php endif; ?></p>
            <?php endif; ?>
        </form>
        <?php endif; ?>
        </div>
        <?php
    }
}
