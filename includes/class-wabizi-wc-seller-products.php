<?php
/**
 * Seller Products: registered sellers add and edit products by chatting on WhatsApp.
 *
 * How it works: a small Wabizi flow forwards each WhatsApp message from the seller to
 * POST /wp-json/wabizi/v1/seller/chat and sends back the "reply" it gets. This class keeps
 * the conversation (which question comes next), checks the answers, uploads the photos and
 * creates the product as "Pending review" (or Draft) under the seller's account. The store
 * team checks it and publishes it.
 *
 * Sellers are Dokan vendors (matched by their phone number) and/or numbers listed in the settings.
 * The transfer price (what the seller gets) is saved in hidden product meta, never shown to buyers.
 */
if (!defined('ABSPATH')) exit;

final class Wabizi_WC_Seller_Products {
    const OPT = 'wabizi_oe_sellers';
    const META_TRANSFER = '_wabizi_transfer_price';
    const META_SOURCE = '_wabizi_created_via';
    const SESSION_TTL = 1800; // 30 minutes without a reply ends the chat.
    const MAX_GALLERY = 8;
    const MAX_IMAGE_BYTES = 10485760; // 10 MB

    public function __construct() {
        add_action('admin_init', [$this, 'register_settings']);
        add_action('rest_api_init', [$this, 'routes']);
        add_action('woocommerce_product_options_pricing', [$this, 'transfer_field']);
        add_action('woocommerce_admin_process_product_object', [$this, 'save_transfer_field']);
        add_action('admin_post_wabizi_sp_new_key', [$this, 'new_key']);
        add_filter('option_page_capability_wabizi_sp_group', function () { return Wabizi_WC_Order_Events::capability(); });
    }

    // ------------------------------------------------------------------ settings

    public static function settings() {
        $s = get_option(self::OPT, []);
        $s = is_array($s) ? $s : [];
        return array_merge([
            'enabled' => 'no',
            'api_key' => '',
            'language' => 'hinglish',
            'product_status' => 'pending',
            'review_after_edit' => 'yes',
            'use_dokan' => 'yes',
            'extra_sellers' => '',
            'image_hosts' => self::default_image_host(),
            'daily_limit' => 20,
        ], $s);
    }

    private static function default_image_host() {
        return 'wabizi.com';
    }

    public function register_settings() {
        register_setting('wabizi_sp_group', self::OPT, ['type' => 'array', 'sanitize_callback' => [$this, 'sanitize'], 'default' => []]);
    }

    public function sanitize($in) {
        $old = self::settings();
        $in = is_array($in) ? $in : [];
        $hosts = [];
        foreach (preg_split('/[\s,]+/', strtolower((string)($in['image_hosts'] ?? ''))) as $h) {
            $h = preg_replace('#^https?://#', '', trim($h));
            $h = trim(explode('/', $h)[0]);
            if ($h !== '' && preg_match('/^[a-z0-9.-]+(:\d+)?$/', $h)) $hosts[] = $h;
        }
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', (string)($in['extra_sellers'] ?? '')) as $line) {
            $line = sanitize_text_field($line);
            if ($line !== '') $lines[] = $line;
        }
        return [
            'enabled' => ($in['enabled'] ?? '') === 'yes' ? 'yes' : 'no',
            'api_key' => $old['api_key'] !== '' ? $old['api_key'] : self::make_key(),
            'language' => in_array($in['language'] ?? '', ['english', 'hinglish'], true) ? $in['language'] : 'hinglish',
            'product_status' => ($in['product_status'] ?? '') === 'draft' ? 'draft' : 'pending',
            'review_after_edit' => ($in['review_after_edit'] ?? '') === 'yes' ? 'yes' : 'no',
            'use_dokan' => ($in['use_dokan'] ?? '') === 'yes' ? 'yes' : 'no',
            'extra_sellers' => implode("\n", $lines),
            'image_hosts' => implode(', ', array_unique($hosts)),
            'daily_limit' => max(1, min(500, (int)($in['daily_limit'] ?? 20))),
        ];
    }

    private static function make_key() {
        return wp_generate_password(32, false, false);
    }

    /** The key, created on first use so the setup box always has one to show. */
    public static function api_key() {
        $s = self::settings();
        if ($s['api_key'] === '') {
            $s['api_key'] = self::make_key();
            update_option(self::OPT, $s);
        }
        return $s['api_key'];
    }

    public function new_key() {
        check_admin_referer('wabizi_sp_new_key');
        if (!current_user_can(Wabizi_WC_Order_Events::capability())) wp_die('Not allowed.');
        $s = self::settings();
        $s['api_key'] = self::make_key();
        update_option(self::OPT, $s);
        wp_safe_redirect(admin_url('admin.php?page=wabizi-order-events&tab=sellers&newkey=1'));
        exit;
    }

    public static function chat_url($with_key = true) {
        $url = rest_url('wabizi/v1/seller/chat');
        return $with_key ? add_query_arg('key', self::api_key(), $url) : $url;
    }

    // ------------------------------------------------------------------ texts

    private static function t($key, $vars = []) {
        $s = self::settings();
        $hi = [
            'not_seller' => "Ye number seller ke roop mein registered nahi hai. Seller banne ke liye team se baat kariye.",
            'disabled' => "Abhi WhatsApp se product daalna band hai.",
            'start' => "Namaste {name}! Kya karna hai?\n1. Naya product daalna\n2. Product edit karna\nNumber likhiye. (Kabhi bhi band karne ke liye CANCEL likhiye.)",
            'ask_title' => "Product ka *Title* (naam) likhiye.",
            'bad_title' => "Title kam se kam 3 akshar ka hona chahiye. Dobara likhiye.",
            'ask_desc' => "Product ka *Description* likhiye (kapda, rang, size, khaasiyat). Na dena ho to SKIP likhiye.",
            'ask_regular' => "*Regular price* likhiye (sirf number, jaise 999).",
            'ask_transfer' => "*Transfer price* likhiye: aapko kitna milega (sirf number, jaise 650). Ye customer ko nahi dikhega.",
            'bad_price' => "Sahi daam number mein likhiye, jaise 999.",
            'transfer_high' => "Transfer price, regular price ({regular}) se zyada nahi ho sakta. Dobara likhiye.",
            'ask_image' => "Ab product ki *main photo* bhejiye.",
            'need_image' => "Photo nahi mili. Product ki photo bhejiye.",
            'bad_image' => "Ye photo upload nahi ho payi ({why}). Doosri photo bhejiye.",
            'ask_gallery' => "Photo mil gayi. Aur photos bhejni hain (gallery ke liye) to bhejiye. Ho gaya ho to DONE likhiye.",
            'gallery_added' => "Photo {n} mil gayi. Aur bhejiye, ya DONE likhiye.",
            'gallery_full' => "Zyada se zyada {max} gallery photos ho sakti hain. DONE likhiye.",
            'confirm' => "Check kar lijiye:\n*{title}*\nRegular price: {regular}\nTransfer price: {transfer}\nPhotos: {photos}\n\nSahi hai to YES likhiye. Band karna ho to CANCEL.",
            'yes_or_cancel' => "YES likhiye product bhejne ke liye, ya CANCEL.",
            'created' => "Shukriya! Aapka product *#{id}* review mein chala gaya hai. Team jaldi use live karegi.\n\nAage edit karna ho to \"Edit product\" likhiye aur ye ID daaliye: {id}",
            'limit' => "Aaj ke liye product daalne ki limit ({limit}) poori ho gayi. Kal dobara try kariye.",
            'ask_id' => "Kaunsa product edit karna hai? Product ID likhiye (jaise 1234).",
            'bad_id' => "Is ID ({id}) ka koi product aapke account mein nahi mila. Sahi ID likhiye, ya CANCEL.",
            'edit_menu' => "Product *#{id}*: {title}\nRegular price: {regular} | Transfer price: {transfer}\n\nKya badalna hai?\n1. Title\n2. Description\n3. Regular price\n4. Transfer price\n5. Main photo\n6. Gallery mein photo jodna\n7. Saari gallery photos hatana\nNumber likhiye, ya DONE.",
            'pick_number' => "1 se 7 tak number likhiye, ya DONE.",
            'ask_new_title' => "Naya *Title* likhiye.",
            'ask_new_desc' => "Naya *Description* likhiye.",
            'ask_new_regular' => "Naya *Regular price* likhiye.",
            'ask_new_transfer' => "Naya *Transfer price* likhiye.",
            'ask_new_image' => "Nayi *main photo* bhejiye.",
            'ask_add_gallery' => "Gallery ke liye photo bhejiye.",
            'updated' => "Ho gaya, product *#{id}* update ho gaya.{review}",
            'updated_review' => " Ye dobara review mein gaya hai.",
            'gallery_cleared' => "Gallery ki saari photos hata di gayi.{review}",
            'more_edit' => "Aur kuch badalna hai? 1 se 7 tak number likhiye, ya DONE.",
            'bye' => "Theek hai. Jab chahein \"Add product\" ya \"Edit product\" likhiye.",
            'cancelled' => "Band kar diya. Kuch save nahi hua. Dobara shuru karne ke liye \"Add product\" likhiye.",
            'error' => "Kuch gadbad ho gayi. Thodi der baad dobara try kariye.",
        ];
        $en = [
            'not_seller' => "This number is not registered as a seller. Please contact the store team.",
            'disabled' => "Adding products on WhatsApp is switched off right now.",
            'start' => "Hello {name}! What would you like to do?\n1. Add a new product\n2. Edit a product\nReply with the number. (Send CANCEL any time to stop.)",
            'ask_title' => "Send the product *title*.",
            'bad_title' => "The title needs at least 3 characters. Please send it again.",
            'ask_desc' => "Send the product *description* (fabric, colour, size, features). Send SKIP to leave it empty.",
            'ask_regular' => "Send the *regular price* (numbers only, e.g. 999).",
            'ask_transfer' => "Send the *transfer price*: the amount you receive (numbers only, e.g. 650). Buyers will not see it.",
            'bad_price' => "Please send a valid price in numbers, e.g. 999.",
            'transfer_high' => "The transfer price cannot be more than the regular price ({regular}). Please send it again.",
            'ask_image' => "Now send the *main photo* of the product.",
            'need_image' => "No photo received. Please send a photo of the product.",
            'bad_image' => "This photo could not be uploaded ({why}). Please send another one.",
            'ask_gallery' => "Photo received. Send more photos for the gallery, or send DONE.",
            'gallery_added' => "Photo {n} received. Send more, or send DONE.",
            'gallery_full' => "The gallery can have at most {max} photos. Send DONE.",
            'confirm' => "Please check:\n*{title}*\nRegular price: {regular}\nTransfer price: {transfer}\nPhotos: {photos}\n\nSend YES to submit, or CANCEL.",
            'yes_or_cancel' => "Send YES to submit the product, or CANCEL.",
            'created' => "Thank you! Your product *#{id}* has gone for review. Our team will make it live soon.\n\nTo edit it later, send \"Edit product\" and this ID: {id}",
            'limit' => "You have reached today's limit of {limit} new products. Please try again tomorrow.",
            'ask_id' => "Which product do you want to edit? Send the product ID (e.g. 1234).",
            'bad_id' => "No product with ID {id} was found in your account. Send the right ID, or CANCEL.",
            'edit_menu' => "Product *#{id}*: {title}\nRegular price: {regular} | Transfer price: {transfer}\n\nWhat do you want to change?\n1. Title\n2. Description\n3. Regular price\n4. Transfer price\n5. Main photo\n6. Add a gallery photo\n7. Remove all gallery photos\nReply with a number, or DONE.",
            'pick_number' => "Reply with a number from 1 to 7, or DONE.",
            'ask_new_title' => "Send the new *title*.",
            'ask_new_desc' => "Send the new *description*.",
            'ask_new_regular' => "Send the new *regular price*.",
            'ask_new_transfer' => "Send the new *transfer price*.",
            'ask_new_image' => "Send the new *main photo*.",
            'ask_add_gallery' => "Send a photo for the gallery.",
            'updated' => "Done, product *#{id}* is updated.{review}",
            'updated_review' => " It has gone for review again.",
            'gallery_cleared' => "All gallery photos were removed.{review}",
            'more_edit' => "Anything else to change? Reply with a number from 1 to 7, or DONE.",
            'bye' => "Okay. Send \"Add product\" or \"Edit product\" any time.",
            'cancelled' => "Stopped. Nothing was saved. Send \"Add product\" to start again.",
            'error' => "Something went wrong. Please try again in a little while.",
        ];
        $texts = apply_filters('wabizi_sp_texts', $s['language'] === 'english' ? $en : $hi, $s['language']);
        $text = $texts[$key] ?? $key;
        foreach ($vars as $k => $v) $text = str_replace('{' . $k . '}', (string)$v, $text);
        return $text;
    }

    // ------------------------------------------------------------------ REST

    public function routes() {
        register_rest_route('wabizi/v1', '/seller/chat', [
            'methods' => 'POST',
            'callback' => [$this, 'chat'],
            'permission_callback' => [$this, 'check_key'],
        ]);
    }

    public function check_key($request) {
        $given = (string)($request->get_header('x-wabizi-key') ?: $request->get_param('key'));
        $key = self::settings()['api_key'];
        if ($key === '' || $given === '' || !hash_equals($key, $given)) {
            return new WP_Error('wabizi_bad_key', 'Invalid key', ['status' => 401]);
        }
        return true;
    }

    /** Wabizi leaves "{{{name}}}" (or "NA") in place when a flow variable is empty. */
    private static function clean($v) {
        if (is_array($v) || is_object($v)) return '';
        $v = trim((string)$v);
        if ($v === '' || $v === 'NA' || $v === 'undefined' || $v === 'null' || preg_match('/^\{\{\{.*\}\}\}$/', $v)) return '';
        return $v;
    }

    private static function out($reply, $done, $extra = []) {
        return rest_ensure_response(array_merge(['success' => true, 'reply' => $reply, 'done' => $done ? 'yes' : 'no'], $extra));
    }

    public function chat($request) {
        $s = self::settings();
        $raw_phone = self::clean($request->get_param('phone'));
        $text = self::clean($request->get_param('text'));
        $image = self::clean($request->get_param('image'));
        if ($text === '') $text = self::clean($request->get_param('caption'));

        if ($s['enabled'] !== 'yes') return self::out(self::t('disabled'), true);
        $phone = Wabizi_WC_Phone::normalize($raw_phone);
        if ($phone === '') return self::out(self::t('not_seller'), true);
        $seller = self::find_seller($phone);
        if (!$seller) {
            self::log('Not a seller: ' . $phone);
            return self::out(self::t('not_seller'), true);
        }

        $sess = self::session($phone);
        // The same photo can reach us twice when a Wabizi variable keeps its old value.
        if ($image !== '' && $image === ($sess['last_image'] ?? '')) $image = '';

        try {
            [$reply, $done] = $this->step($sess, $seller, $text, $image);
        } catch (Throwable $e) {
            self::log('Chat error: ' . $e->getMessage(), 'error');
            $sess = [];
            [$reply, $done] = [self::t('error'), true];
        }
        if ($done) {
            self::clear_session($phone);
        } else {
            self::save_session($phone, $sess);
        }
        return self::out($reply, $done, isset($sess['_product_id']) ? ['product_id' => (string)$sess['_product_id']] : []);
    }

    // ------------------------------------------------------------------ conversation

    private static function word($text) {
        return strtolower(trim(preg_replace('/[^a-z0-9 ]+/i', '', (string)$text)));
    }

    /** Returns [reply, done]. Changes $sess in place. */
    private function step(&$sess, $seller, $text, $image) {
        $w = self::word($text);
        if (in_array($w, ['cancel', 'stop', 'band', 'exit', 'quit'], true)) {
            self::delete_temp_images($sess);
            $sess = [];
            return [self::t('cancelled'), true];
        }
        $state = $sess['state'] ?? '';
        $uid = (int)$seller['user_id'];

        // A fresh chat: pick add or edit from the first message ("Add product", "Edit 1234", "1", "2").
        if ($state === '' || $state === 'menu') {
            if (preg_match('/\bedit\b/i', $text) || ($state === 'menu' && $w === '2')) {
                if (preg_match('/(\d{1,10})/', $text, $m) && $w !== '2') return $this->open_edit($sess, $uid, (int)$m[1]);
                $sess['state'] = 'edit_id';
                return [self::t('ask_id'), false];
            }
            if (preg_match('/\badd\b|\bnew\b|\bnaya\b/i', $text) || ($state === 'menu' && $w === '1')) {
                if ($this->over_limit($uid)) return [self::t('limit', ['limit' => self::settings()['daily_limit']]), true];
                $sess = ['state' => 'title', 'last_image' => $sess['last_image'] ?? ''];
                return [self::t('ask_title'), false];
            }
            $sess['state'] = 'menu';
            return [self::t('start', ['name' => $seller['name']]), false];
        }

        switch ($state) {
            case 'title':
                if (mb_strlen($text) < 3) return [self::t('bad_title'), false];
                $sess['title'] = mb_substr($text, 0, 200);
                $sess['state'] = 'desc';
                return [self::t('ask_desc'), false];
            case 'desc':
                if ($text === '') return [self::t('ask_desc'), false];
                $sess['desc'] = $w === 'skip' ? '' : mb_substr($text, 0, 5000);
                $sess['state'] = 'regular';
                return [self::t('ask_regular'), false];
            case 'regular':
                $p = self::price($text);
                if ($p === null) return [self::t('bad_price'), false];
                $sess['regular'] = $p;
                $sess['state'] = 'transfer';
                return [self::t('ask_transfer'), false];
            case 'transfer':
                $p = self::price($text);
                if ($p === null) return [self::t('bad_price'), false];
                if ($p > (float)$sess['regular']) return [self::t('transfer_high', ['regular' => self::money($sess['regular'])]), false];
                $sess['transfer'] = $p;
                $sess['state'] = 'image';
                return [self::t('ask_image'), false];
            case 'image':
                if ($image === '') return [self::t('need_image'), false];
                $id = self::upload_image($image, $uid, $why);
                if (!$id) return [self::t('bad_image', ['why' => $why]), false];
                $sess['image_id'] = $id;
                $sess['last_image'] = $image;
                $sess['gallery'] = [];
                $sess['state'] = 'gallery';
                return [self::t('ask_gallery'), false];
            case 'gallery':
                if ($image !== '') {
                    if (count($sess['gallery']) >= self::MAX_GALLERY) return [self::t('gallery_full', ['max' => self::MAX_GALLERY]), false];
                    $id = self::upload_image($image, $uid, $why);
                    if (!$id) return [self::t('bad_image', ['why' => $why]), false];
                    $sess['gallery'][] = $id;
                    $sess['last_image'] = $image;
                    return [self::t('gallery_added', ['n' => count($sess['gallery']) + 1]), false];
                }
                if (in_array($w, ['done', 'skip', 'no', 'ho gaya', 'bas'], true)) {
                    $sess['state'] = 'confirm';
                    return [self::summary($sess), false];
                }
                return [self::t('ask_gallery'), false];
            case 'confirm':
                if (!in_array($w, ['yes', 'y', 'haan', 'ha', 'ok', 'submit'], true)) return [self::t('yes_or_cancel'), false];
                if ($this->over_limit($uid)) return [self::t('limit', ['limit' => self::settings()['daily_limit']]), true];
                $pid = $this->create_product($sess, $uid);
                $sess = ['_product_id' => $pid];
                return [self::t('created', ['id' => $pid]), true];

            case 'edit_id':
                if (!preg_match('/(\d{1,10})/', $text, $m)) return [self::t('ask_id'), false];
                return $this->open_edit($sess, $uid, (int)$m[1]);
            case 'edit_menu':
                $map = ['1' => 'title', '2' => 'desc', '3' => 'regular', '4' => 'transfer', '5' => 'image', '6' => 'gallery_add', '7' => 'gallery_clear'];
                if (in_array($w, ['done', 'no', 'bas'], true)) { $sess = []; return [self::t('bye'), true]; }
                if (!isset($map[$w])) return [self::t('pick_number'), false];
                if ($map[$w] === 'gallery_clear') {
                    $product = $this->own_product($uid, (int)$sess['product_id']);
                    if (!$product) { $sess = []; return [self::t('bad_id', ['id' => (int)$sess['product_id']]), true]; }
                    $product->set_gallery_image_ids([]);
                    $review = $this->after_edit($product);
                    return [self::t('gallery_cleared', ['review' => $review]) . "\n\n" . self::t('more_edit'), false];
                }
                $sess['field'] = $map[$w];
                $sess['state'] = 'edit_value';
                $ask = ['title' => 'ask_new_title', 'desc' => 'ask_new_desc', 'regular' => 'ask_new_regular', 'transfer' => 'ask_new_transfer', 'image' => 'ask_new_image', 'gallery_add' => 'ask_add_gallery'];
                return [self::t($ask[$map[$w]]), false];
            case 'edit_value':
                return $this->apply_edit($sess, $uid, $text, $image);
        }
        $sess = [];
        return [self::t('start', ['name' => $seller['name']]), false];
    }

    private static function summary($sess) {
        return self::t('confirm', [
            'title' => $sess['title'],
            'regular' => self::money($sess['regular']),
            'transfer' => self::money($sess['transfer']),
            'photos' => 1 + count($sess['gallery'] ?? []),
        ]);
    }

    private function open_edit(&$sess, $uid, $id) {
        $product = $this->own_product($uid, $id);
        if (!$product) {
            $sess['state'] = 'edit_id';
            return [self::t('bad_id', ['id' => $id]), false];
        }
        $sess = ['state' => 'edit_menu', 'product_id' => $id, 'last_image' => $sess['last_image'] ?? ''];
        return [self::t('edit_menu', [
            'id' => $id,
            'title' => $product->get_name(),
            'regular' => self::money($product->get_regular_price()),
            'transfer' => self::money($product->get_meta(self::META_TRANSFER)),
        ]), false];
    }

    private function apply_edit(&$sess, $uid, $text, $image) {
        $id = (int)$sess['product_id'];
        $product = $this->own_product($uid, $id);
        if (!$product) { $sess = []; return [self::t('bad_id', ['id' => $id]), true]; }
        $field = $sess['field'];
        switch ($field) {
            case 'title':
                if (mb_strlen($text) < 3) return [self::t('bad_title'), false];
                $product->set_name(mb_substr($text, 0, 200));
                break;
            case 'desc':
                if ($text === '') return [self::t('ask_new_desc'), false];
                $product->set_description(wp_kses_post(mb_substr($text, 0, 5000)));
                break;
            case 'regular':
                $p = self::price($text);
                if ($p === null) return [self::t('bad_price'), false];
                $product->set_regular_price((string)$p);
                break;
            case 'transfer':
                $p = self::price($text);
                if ($p === null) return [self::t('bad_price'), false];
                $regular = (float)$product->get_regular_price();
                if ($regular > 0 && $p > $regular) return [self::t('transfer_high', ['regular' => self::money($regular)]), false];
                $product->update_meta_data(self::META_TRANSFER, (string)$p);
                break;
            case 'image':
            case 'gallery_add':
                if ($image === '') return [self::t('need_image'), false];
                $gallery = $product->get_gallery_image_ids();
                if ($field === 'gallery_add' && count($gallery) >= self::MAX_GALLERY) {
                    $sess['state'] = 'edit_menu';
                    return [self::t('gallery_full', ['max' => self::MAX_GALLERY]) . "\n\n" . self::t('more_edit'), false];
                }
                $att = self::upload_image($image, $uid, $why);
                if (!$att) return [self::t('bad_image', ['why' => $why]), false];
                $sess['last_image'] = $image;
                wp_update_post(['ID' => $att, 'post_parent' => $id]);
                if ($field === 'image') {
                    $product->set_image_id($att);
                } else {
                    $gallery[] = $att;
                    $product->set_gallery_image_ids($gallery);
                }
                break;
        }
        $review = $this->after_edit($product);
        $sess['state'] = 'edit_menu';
        unset($sess['field']);
        return [self::t('updated', ['id' => $id, 'review' => $review]) . "\n\n" . self::t('more_edit'), false];
    }

    /** Saves the product; a live product goes back to review when the setting says so. */
    private function after_edit($product) {
        $s = self::settings();
        $review = '';
        if ($s['review_after_edit'] === 'yes' && $product->get_status() === 'publish') {
            $product->set_status($s['product_status']);
            $review = self::t('updated_review');
        } elseif (in_array($product->get_status(), ['pending', 'draft'], true)) {
            $review = self::t('updated_review');
        }
        $product->save();
        self::log(sprintf('Seller edited product #%d', $product->get_id()));
        return $review;
    }

    private function own_product($uid, $id) {
        if ($id <= 0 || !function_exists('wc_get_product')) return null;
        $product = wc_get_product($id);
        if (!$product || in_array($product->get_status(), ['trash', 'auto-draft'], true)) return null;
        if ((int)get_post_field('post_author', $id) !== (int)$uid) return null;
        return $product;
    }

    private function create_product($sess, $uid) {
        $s = self::settings();
        $product = new WC_Product_Simple();
        $product->set_name($sess['title']);
        $product->set_description(wp_kses_post($sess['desc'] ?? ''));
        $product->set_regular_price((string)$sess['regular']);
        $product->set_status($s['product_status']);
        $product->set_image_id((int)$sess['image_id']);
        $product->set_gallery_image_ids(array_map('intval', $sess['gallery'] ?? []));
        $product->update_meta_data(self::META_TRANSFER, (string)$sess['transfer']);
        $product->update_meta_data(self::META_SOURCE, 'whatsapp');
        $pid = $product->save();
        // The seller owns the product (Dokan uses the author as the vendor).
        wp_update_post(['ID' => $pid, 'post_author' => $uid]);
        foreach (array_merge([(int)$sess['image_id']], array_map('intval', $sess['gallery'] ?? [])) as $att) {
            if ($att) wp_update_post(['ID' => $att, 'post_parent' => $pid]);
        }
        do_action('wabizi_sp_product_created', $pid, $uid);
        self::log(sprintf('Seller #%d added product #%d by WhatsApp', $uid, $pid));
        return $pid;
    }

    private function over_limit($uid) {
        $limit = (int)self::settings()['daily_limit'];
        $q = new WP_Query([
            'post_type' => 'product',
            'post_status' => 'any',
            'author' => $uid,
            'fields' => 'ids',
            'posts_per_page' => $limit,
            'no_found_rows' => true,
            'date_query' => [['after' => '24 hours ago']],
            'meta_query' => [['key' => self::META_SOURCE, 'value' => 'whatsapp']],
        ]);
        return count($q->posts) >= $limit;
    }

    private static function price($text) {
        $t = str_replace([',', '₹', 'rs', 'Rs', 'RS', 'inr', 'INR', '/-', ' '], '', (string)$text);
        if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $t)) return null;
        $p = (float)$t;
        return $p > 0 ? round($p, 2) : null;
    }

    private static function money($v) {
        $v = (float)$v;
        return function_exists('get_woocommerce_currency_symbol')
            ? html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8') . number_format($v, $v == floor($v) ? 0 : 2)
            : number_format($v, 2);
    }

    // ------------------------------------------------------------------ sessions

    private static function session_key($phone) {
        return 'wabizi_sp_' . md5($phone);
    }
    private static function session($phone) {
        $s = get_transient(self::session_key($phone));
        return is_array($s) ? $s : [];
    }
    private static function save_session($phone, $sess) {
        set_transient(self::session_key($phone), $sess, self::SESSION_TTL);
    }
    private static function clear_session($phone) {
        delete_transient(self::session_key($phone));
    }

    /** Photos uploaded during an add that was cancelled are removed again. */
    private static function delete_temp_images($sess) {
        if (($sess['state'] ?? '') === '' || isset($sess['product_id'])) return;
        foreach (array_merge([(int)($sess['image_id'] ?? 0)], array_map('intval', $sess['gallery'] ?? [])) as $att) {
            if ($att && !get_post_field('post_parent', $att)) wp_delete_attachment($att, true);
        }
    }

    // ------------------------------------------------------------------ sellers

    /**
     * ['user_id' => int, 'name' => string] for a WhatsApp number, or null.
     * Numbers in "Extra sellers" win; then Dokan vendors (billing phone, Dokan store phone, Digits number).
     */
    public static function find_seller($phone) {
        $s = self::settings();
        $tail = substr($phone, -10);
        foreach (preg_split('/\r\n|\r|\n/', (string)$s['extra_sellers']) as $line) {
            if (strpos($line, '=') === false) continue;
            [$num, $who] = array_map('trim', explode('=', $line, 2));
            $n = Wabizi_WC_Phone::normalize($num);
            if ($n === '' || substr($n, -10) !== $tail) continue;
            $user = ctype_digit($who) ? get_user_by('id', (int)$who) : (is_email($who) ? get_user_by('email', $who) : get_user_by('login', $who));
            if ($user) return ['user_id' => (int)$user->ID, 'name' => self::seller_name($user)];
        }
        if ($s['use_dokan'] !== 'yes' || !function_exists('dokan_is_user_seller')) return null;

        $map = get_transient('wabizi_sp_seller_map');
        if (!is_array($map)) {
            $map = [];
            $ids = get_users(['role__in' => ['seller', 'administrator'], 'fields' => 'ID', 'number' => 5000]);
            foreach ($ids as $id) {
                if (!dokan_is_user_seller((int)$id)) continue;
                foreach (self::user_phones((int)$id) as $n) $map[substr($n, -10)] = (int)$id;
            }
            set_transient('wabizi_sp_seller_map', $map, 10 * MINUTE_IN_SECONDS);
        }
        if (empty($map[$tail])) return null;
        $user = get_user_by('id', $map[$tail]);
        if (!$user || !dokan_is_user_seller($user->ID)) return null;
        if (function_exists('dokan_is_seller_enabled') && !dokan_is_seller_enabled($user->ID)) return null;
        return ['user_id' => (int)$user->ID, 'name' => self::seller_name($user)];
    }

    private static function user_phones($id) {
        $out = [];
        $n = Wabizi_WC_Phone::from_user($id);
        if ($n !== '') $out[] = $n;
        $profile = get_user_meta($id, 'dokan_profile_settings', true);
        if (is_array($profile) && !empty($profile['phone'])) {
            $n = Wabizi_WC_Phone::normalize($profile['phone']);
            if ($n !== '') $out[] = $n;
        }
        return array_unique($out);
    }

    private static function seller_name($user) {
        $profile = get_user_meta($user->ID, 'dokan_profile_settings', true);
        if (is_array($profile) && !empty($profile['store_name'])) return $profile['store_name'];
        return $user->display_name ?: $user->user_login;
    }

    // ------------------------------------------------------------------ images

    private static function host_allowed($url) {
        $parts = wp_parse_url($url);
        if (empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) return false;
        $host = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $bare = strtolower($parts['host']);
        foreach (preg_split('/[\s,]+/', strtolower(self::settings()['image_hosts'])) as $allowed) {
            if ($allowed === '') continue;
            if ($host === $allowed || $bare === $allowed || substr($bare, -strlen('.' . $allowed)) === '.' . $allowed) return true;
        }
        return false;
    }

    /** Downloads a WhatsApp photo link into the Media Library. Returns the attachment ID or 0 (with $why). */
    private static function upload_image($url, $uid, &$why = '') {
        // Only links from the Wabizi address(es) in the settings; download_url() also refuses private network addresses.
        if (!self::host_allowed($url)) { $why = 'domain'; self::log('Image host not allowed: ' . $url, 'warning'); return 0; }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $tmp = download_url($url, 30);
        if (is_wp_error($tmp)) { $why = 'download'; self::log('Image download failed: ' . $tmp->get_error_message(), 'warning'); return 0; }
        $size = @filesize($tmp);
        $type = wp_get_image_mime($tmp);
        if (!$type || !in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) { @unlink($tmp); $why = 'not a photo'; return 0; }
        if ($size > self::MAX_IMAGE_BYTES) { @unlink($tmp); $why = 'too big'; return 0; }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$type];
        $file = ['name' => 'whatsapp-product-' . wp_generate_password(8, false, false) . '.' . $ext, 'tmp_name' => $tmp];
        $id = media_handle_sideload($file, 0, null, ['post_author' => $uid]);
        if (is_wp_error($id)) { @unlink($tmp); $why = 'upload'; self::log('Image save failed: ' . $id->get_error_message(), 'warning'); return 0; }
        return (int)$id;
    }

    // ------------------------------------------------------------------ admin product field

    public function transfer_field() {
        woocommerce_wp_text_input([
            'id' => self::META_TRANSFER,
            'label' => 'Transfer price (' . get_woocommerce_currency_symbol() . ')',
            'description' => 'What the seller receives. Not shown to customers.',
            'desc_tip' => true,
            'data_type' => 'price',
        ]);
    }

    public function save_transfer_field($product) {
        if (!isset($_POST[self::META_TRANSFER])) return; // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce checks the product form nonce.
        $v = wc_format_decimal(sanitize_text_field(wp_unslash($_POST[self::META_TRANSFER]))); // phpcs:ignore WordPress.Security.NonceVerification
        $product->update_meta_data(self::META_TRANSFER, $v);
    }

    // ------------------------------------------------------------------ settings page

    private static function log($msg, $level = 'info') {
        if (function_exists('wc_get_logger')) wc_get_logger()->log($level, $msg, ['source' => 'wabizi-sellers']);
    }

    public static function render_page() {
        $s = self::settings();
        $key = self::api_key();
        $dokan = function_exists('dokan_is_user_seller');
        $o = self::OPT;
        ?>
        <div class="wrap">
            <h1>Seller Products on WhatsApp</h1>
            <?php Wabizi_WC_Order_Events::tabs('sellers'); ?>
            <?php if (isset($_GET['newkey'])) : // phpcs:ignore WordPress.Security.NonceVerification ?>
                <div class="notice notice-warning"><p>A new key was made. Update the link in your Wabizi flow, the old one no longer works.</p></div>
            <?php endif; ?>
            <p>Your sellers chat with your WhatsApp number to add or edit products. New products are saved as <strong>Pending review</strong> under the seller's account, and your team publishes them.</p>
            <form method="post" action="options.php">
                <?php settings_fields('wabizi_sp_group'); ?>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Enable</th><td><label><input type="checkbox" name="<?php echo esc_attr($o); ?>[enabled]" value="yes" <?php checked($s['enabled'], 'yes'); ?>> Let sellers add products on WhatsApp</label></td></tr>
                    <tr><th scope="row">Sellers</th><td>
                        <label><input type="checkbox" name="<?php echo esc_attr($o); ?>[use_dokan]" value="yes" <?php checked($s['use_dokan'], 'yes'); ?>> Dokan vendors (matched by their phone number)</label>
                        <?php if (!$dokan) : ?><p class="description">Dokan is not active, so only the numbers below can add products.</p><?php endif; ?>
                        <p><label for="wabizi-sp-extra">Extra sellers, one per line: <code>phone = username, email or user ID</code></label></p>
                        <textarea id="wabizi-sp-extra" class="large-text code" rows="4" name="<?php echo esc_attr($o); ?>[extra_sellers]" placeholder="9876543210 = shopowner"><?php echo esc_textarea($s['extra_sellers']); ?></textarea>
                    </td></tr>
                    <tr><th scope="row">New products are saved as</th><td><select name="<?php echo esc_attr($o); ?>[product_status]">
                        <option value="pending" <?php selected($s['product_status'], 'pending'); ?>>Pending review</option>
                        <option value="draft" <?php selected($s['product_status'], 'draft'); ?>>Draft</option></select></td></tr>
                    <tr><th scope="row">After an edit</th><td><label><input type="checkbox" name="<?php echo esc_attr($o); ?>[review_after_edit]" value="yes" <?php checked($s['review_after_edit'], 'yes'); ?>> Send a live product back for review when the seller edits it</label></td></tr>
                    <tr><th scope="row">Messages in</th><td><select name="<?php echo esc_attr($o); ?>[language]">
                        <option value="hinglish" <?php selected($s['language'], 'hinglish'); ?>>Hinglish</option>
                        <option value="english" <?php selected($s['language'], 'english'); ?>>English</option></select></td></tr>
                    <tr><th scope="row">New products per seller per day</th><td><input type="number" min="1" max="500" name="<?php echo esc_attr($o); ?>[daily_limit]" value="<?php echo esc_attr((string)$s['daily_limit']); ?>" class="small-text"></td></tr>
                    <tr><th scope="row">Photo links allowed from</th><td><input type="text" class="regular-text" name="<?php echo esc_attr($o); ?>[image_hosts]" value="<?php echo esc_attr($s['image_hosts']); ?>">
                        <p class="description">The web address of your Wabizi (photos sent on WhatsApp are saved there). Separate more than one with commas.</p></td></tr>
                </table>
                <?php submit_button(); ?>
            </form>

            <h2>Connect your Wabizi flow</h2>
            <div class="wabizi-card">
                <p>In your Wabizi flow, the <strong>Make Request</strong> step sends each seller message here (method <code>POST</code>, body JSON):</p>
                <p><input type="text" readonly class="large-text code" value="<?php echo esc_attr(self::chat_url()); ?>" onclick="this.select()"></p>
                <pre class="code">{"phone": "{{{phone}}}", "text": "{{{text}}}", "image": "{{{image}}}", "caption": "{{{caption}}}"}</pre>
                <p>Save the answer fields <code>reply</code> and <code>done</code> as flow variables, send <code>{{{reply}}}</code> as the message, and end the flow when <code>done</code> is <code>yes</code>.</p>
                <p>The link contains a secret key. Keep it private. <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=wabizi_sp_new_key'), 'wabizi_sp_new_key')); ?>" onclick="return confirm('Make a new key? The old link stops working.');">Make a new key</a></p>
            </div>
            <p>Activity is logged in WooCommerce &gt; Status &gt; Logs (source <code>wabizi-sellers</code>).</p>
        </div>
        <?php
    }
}
