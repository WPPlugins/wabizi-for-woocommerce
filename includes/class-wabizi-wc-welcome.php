<?php
/**
 * Get Started tab: Wabizi sign-up steps, setup checklist, features and the "More from our team" box.
 * Opens by default until order events are set up; the promo box only appears on this tab and can be dismissed.
 */
if (!defined('ABSPATH')) exit;

final class Wabizi_WC_Welcome {
    const DISMISS_META = 'wabizi_oe_hide_more_from_team';

    public function __construct() {
        add_action('admin_post_wabizi_oe_hide_team', [$this, 'hide_team_box']);
    }

    /** Links used on the page. Override with the wabizi_oe_links filter. */
    public static function links() {
        return apply_filters('wabizi_oe_links', [
            'signup' => 'https://wabizi.com/',
            'pricing' => 'https://wabizi.com/',
            'help' => 'https://wabizi.com/',
        ]);
    }

    /** Other businesses for the "More from our team" box. Override with the wabizi_oe_partners filter. */
    public static function partners() {
        return apply_filters('wabizi_oe_partners', [
            'bazolko' => [
                'name' => 'Sell on Bazolko',
                'text' => 'List your products on the Bazolko marketplace and reach more buyers.',
                'url' => '',
                'button' => 'Start selling',
            ],
            'bharat-logistix' => [
                'name' => 'Bharat Logistix',
                'text' => 'Complete e-commerce support: shipping, delivery and fulfilment for online stores.',
                'url' => '',
                'button' => 'Explore',
            ],
            'galiboy' => [
                'name' => 'Galiboy',
                'text' => 'Ride app like Ola and Uber. Join as a driver and start earning.',
                'url' => '',
                'button' => 'Become a driver',
            ],
        ]);
    }

    /** True once an order events webhook is saved and enabled. */
    public static function is_set_up() {
        $row = self::status()['events'];
        return (bool)$row[1];
    }

    public function hide_team_box() {
        check_admin_referer('wabizi_oe_hide_team');
        if (!current_user_can(Wabizi_WC_Order_Events::capability())) wp_die('Not allowed.');
        update_user_meta(get_current_user_id(), self::DISMISS_META, 1);
        wp_safe_redirect(admin_url('admin.php?page=wabizi-order-events&tab=welcome'));
        exit;
    }

    private static function logo($slug, $name) {
        foreach (['svg', 'png', 'jpg'] as $ext) {
            $file = 'assets/images/' . $slug . '.' . $ext;
            if (file_exists(dirname(__DIR__) . '/' . $file)) {
                return '<img src="' . esc_url(plugins_url($file, WABIZI_OE_FILE)) . '" alt="' . esc_attr($name) . '">';
            }
        }
        return '<span class="wabizi-initial">' . esc_html(strtoupper(substr($name, 0, 1))) . '</span>';
    }

    /** Which connections are filled in, for the setup checklist. */
    private static function status() {
        $oe = get_option('wabizi_oe_settings', []);
        $fu = get_option('wabizi_oe_followups', []);
        $ac = get_option('wabizi_ac_settings', []);
        $oe = is_array($oe) ? $oe : [];
        $has_order_url = !empty($oe['created_url']) || !empty($oe['status_url']) || !empty($oe['rules'])
            || (is_array($oe['status_urls'] ?? null) && array_filter($oe['status_urls']));
        return [
            'events' => ['Order updates', $has_order_url && ($oe['enabled'] ?? 'no') === 'yes', ''],
            'followups' => ['Marketing follow-ups', is_array($fu) && !empty($fu['followup_webhook']), 'followups'],
            'cart' => ['Abandoned cart reminders', is_array($ac) && !empty($ac['webhook_url']), 'cart'],
        ];
    }

    public static function render_page() {
        $links = self::links();
        $base = admin_url('admin.php?page=wabizi-order-events');
        $page = $base . '&tab=events';
        ?>
        <div class="wrap wabizi-welcome">
            <h1>Welcome to Wabizi for WooCommerce</h1>
            <?php Wabizi_WC_Order_Events::tabs('welcome'); ?>

            <div class="wabizi-hero">
                <img class="wabizi-logo" src="<?php echo esc_url(plugins_url('assets/images/wabizi-logo.png', WABIZI_OE_FILE)); ?>" alt="Wabizi" width="148" height="120">
                <h2 style="margin-top:0">Send WhatsApp messages to your customers automatically</h2>
                <p>This plugin connects your store to <strong>Wabizi</strong>, a WhatsApp CRM. You need a Wabizi account to send messages. Already have one? Go straight to <a href="<?php echo esc_url($page); ?>">Order Events</a>.</p>
                <p>
                    <a class="button button-primary" href="<?php echo esc_url($links['signup']); ?>" target="_blank" rel="noopener noreferrer">Create your Wabizi account</a>
                    <a class="button" href="<?php echo esc_url($links['pricing']); ?>" target="_blank" rel="noopener noreferrer">See plans</a>
                </p>
            </div>

            <h2>Get started in 4 steps</h2>
            <div class="wabizi-grid">
                <div class="wabizi-card"><h3><span class="wabizi-step">1</span>Create your account</h3><p>Sign up on Wabizi and connect your WhatsApp Business number.</p><a href="<?php echo esc_url($links['signup']); ?>" target="_blank" rel="noopener noreferrer">Sign up on Wabizi</a></div>
                <div class="wabizi-card"><h3><span class="wabizi-step">2</span>Choose a plan</h3><p>Pick the plan that fits how many messages your store sends.</p><a href="<?php echo esc_url($links['pricing']); ?>" target="_blank" rel="noopener noreferrer">View plans</a></div>
                <div class="wabizi-card"><h3><span class="wabizi-step">3</span>Make a flow</h3><p>In Wabizi, create a flow that starts with <strong>Webhook Automation</strong>, connect it to your message node and copy its webhook link.</p></div>
                <div class="wabizi-card"><h3><span class="wabizi-step">4</span>Paste the link here</h3><p>Paste the webhook link in Order Events, Follow-ups or Abandoned Cart, tick Enable and save.</p><a href="<?php echo esc_url($page); ?>">Open Order Events</a></div>
            </div>

            <h2>Your setup</h2>
            <div class="wabizi-card">
                <ul class="wabizi-check">
                <?php foreach (self::status() as $key => $row) :
                    if ($key === 'cart' && !class_exists('Wabizi_WC_Cart_Recovery')) continue;
                    $url = $row[2] ? $base . '&tab=' . $row[2] : $page; ?>
                    <li><?php echo $row[1] ? '<span class="wabizi-ok">&#10003; Connected</span>' : '<span class="wabizi-no">&#9675; Not set up</span>'; ?>
                        &nbsp;<?php echo esc_html($row[0]); ?> &middot; <a href="<?php echo esc_url($url); ?>"><?php echo $row[1] ? 'Settings' : 'Set up'; ?></a></li>
                <?php endforeach; ?>
                </ul>
            </div>

            <h2>What you can do with Wabizi</h2>
            <div class="wabizi-grid">
                <div class="wabizi-card"><h3>Order updates on WhatsApp</h3><p>Order placed, confirmed, shipped with tracking link, delivered or cancelled: each status can send its own message.</p></div>
                <div class="wabizi-card"><h3>Abandoned cart reminders</h3><p>Remind shoppers who left items in their cart and bring them back to checkout.</p></div>
                <div class="wabizi-card"><h3>Follow-up campaigns</h3><p>Win back old customers, announce a sale, remind about reward points, or message selected customers.</p></div>
                <div class="wabizi-card"><h3>WhatsApp opt-in at checkout</h3><p>Customers agree to receive offers on WhatsApp, and opt-outs are respected.</p></div>
                <div class="wabizi-card"><h3>Customer contacts sync</h3><p>Send your store's customers to your Wabizi phonebook in one click.</p></div>
                <div class="wabizi-card"><h3>Reliable sending</h3><p>Messages are queued and retried if Wabizi is busy, with a full log in WooCommerce.</p></div>
            </div>
            <p><a href="<?php echo esc_url($links['help']); ?>" target="_blank" rel="noopener noreferrer">Need help? Visit Wabizi</a></p>

            <?php if (!get_user_meta(get_current_user_id(), self::DISMISS_META, true)) : ?>
            <div class="wabizi-team">
                <h2>More from our team
                    <a class="button-link" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=wabizi_oe_hide_team'), 'wabizi_oe_hide_team')); ?>">Hide</a>
                </h2>
                <div class="wabizi-grid">
                <?php foreach (self::partners() as $slug => $p) : ?>
                    <div class="wabizi-card">
                        <?php echo wp_kses_post(self::logo(sanitize_key($slug), $p['name'])); ?>
                        <div><h3><?php echo esc_html($p['name']); ?></h3><p><?php echo esc_html($p['text']); ?></p>
                        <?php if (!empty($p['url'])) : ?><a href="<?php echo esc_url($p['url']); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($p['button']); ?></a><?php endif; ?></div>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
