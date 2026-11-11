<?php
if (!defined('ABSPATH')) exit;

/** Converts customer phone input into WhatsApp-ready international digits (E.164 without "+"). */
final class Wabizi_WC_Phone {
    /** Calling code digits for a country, e.g. IN => 91. Falls back to the store's base country. */
    public static function calling_code($country = '') {
        $country = strtoupper((string)$country);
        if ($country === '' && function_exists('WC') && WC()->countries) $country = WC()->countries->get_base_country();
        $code = '';
        if ($country !== '' && function_exists('WC') && WC()->countries) {
            $code = WC()->countries->get_country_calling_code($country);
            if (is_array($code)) $code = (string)reset($code);
        }
        $code = preg_replace('/\D+/', '', (string)$code);
        return (string)apply_filters('wabizi_oe_calling_code', $code !== '' ? $code : '91', $country);
    }

    /**
     * 98765 43210 / 09876543210 / +91 98765-43210 / 919876543210 => 919876543210.
     * Returns '' when nothing usable is left.
     */
    public static function normalize($raw, $country = '') {
        $raw = trim((string)$raw);
        $digits = preg_replace('/\D+/', '', $raw);
        if ($digits === '') return '';
        if (strpos($raw, '+') === 0) {
            $result = $digits;
        } elseif (strpos($digits, '00') === 0) {
            $result = substr($digits, 2);
        } else {
            $code = self::calling_code($country);
            $national = ltrim($digits, '0');
            // Already carries the country code: code + a full national number (at least 11 digits overall).
            if (strpos($national, $code) === 0 && strlen($national) >= 11 && strlen($national) - strlen($code) >= 8) {
                $result = $national;
            } else {
                $result = $code . $national;
            }
        }
        $result = (strlen($result) >= 8 && strlen($result) <= 15) ? $result : '';
        return (string)apply_filters('wabizi_oe_normalize_phone', $result, $raw, $country);
    }

    /**
     * The number as sent to Wabizi. Setting "Phone format": 'national' (default) drops the store
     * country's code, so 919140412084 => 9140412084 (only one 91 is removed; numbers are first
     * normalised, so 9191... customer numbers stay intact). Foreign numbers keep their country code.
     */
    public static function for_wabizi($normalized, $format = null) {
        $normalized = (string)$normalized;
        if ($format === null) {
            // Order Events setting; follow-ups and abandoned carts pass their own.
            $settings = get_option('wabizi_oe_settings', []);
            $format = is_array($settings) && !empty($settings['phone_format']) ? $settings['phone_format'] : 'national';
        }
        $code = self::calling_code();
        if ($format === 'national' && $code !== '' && strpos($normalized, $code) === 0 && strlen($normalized) - strlen($code) >= 8) {
            $normalized = substr($normalized, strlen($code));
        }
        return (string)apply_filters('wabizi_oe_phone_for_wabizi', $normalized, $format);
    }

    /** The order's billing phone in WhatsApp format; falls back to the customer's account (Digits login) number. */
    public static function from_order($order) {
        $country = $order->get_billing_country() ?: $order->get_shipping_country();
        $phone = self::normalize($order->get_billing_phone(), $country);
        if ($phone === '' && $order->get_customer_id()) $phone = self::from_user($order->get_customer_id());
        return $phone;
    }

    /**
     * A registered customer's number: WooCommerce billing phone first, then the Digits login
     * plugin's number (digits_phone = +917999779433, or digt_countrycode + digits_phone_no).
     */
    public static function from_user($user_id) {
        $country = (string)get_user_meta($user_id, 'billing_country', true);
        $candidates = [
            [get_user_meta($user_id, 'billing_phone', true), $country],
            [get_user_meta($user_id, 'digits_phone', true), $country],
            [(string)get_user_meta($user_id, 'digt_countrycode', true) . (string)get_user_meta($user_id, 'digits_phone_no', true), $country],
        ];
        foreach ((array)apply_filters('wabizi_oe_user_phone_candidates', $candidates, $user_id) as $candidate) {
            $phone = self::normalize($candidate[0] ?? '', $candidate[1] ?? '');
            if ($phone !== '') return $phone;
        }
        return '';
    }

    /** A real name or ''. Usernames that are just a phone number (common with Digits) are dropped. */
    public static function clean_name($name) {
        // Drop words that look like a phone number (e.g. "9876500001 K" => "K").
        $name = preg_replace('/(^|\s)\+?\d[\d\-]{4,}(?=\s|$)/', ' ', (string)$name);
        $name = trim(preg_replace('/\s+/', ' ', $name));
        return preg_match('/\p{L}/u', $name) ? $name : '';
    }

    /** Common spellings of one number, for matching phones saved before normalisation. */
    public static function variants($normalized, $country = '') {
        $code = self::calling_code($country);
        $list = [$normalized, '+' . $normalized];
        if (strpos($normalized, $code) === 0) {
            $national = substr($normalized, strlen($code));
            array_push($list, $national, '0' . $national, '+' . $code . ' ' . $national, $code . ' ' . $national,
                '+' . $code . '-' . $national, substr($national, 0, 5) . ' ' . substr($national, 5));
        }
        return array_values(array_unique($list));
    }
}
