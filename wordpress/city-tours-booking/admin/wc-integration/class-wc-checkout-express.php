<?php
/**
 * Lightweight checkout adjustments for the private tour booking flow.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityTours_WC_Checkout_Express {
    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct() {
        add_filter('woocommerce_enable_order_notes_field', [$this, 'disable_order_notes']);
        add_filter('option_woocommerce_bacs_settings', [$this, 'filter_bacs_settings'], 20);
        add_filter('option_woocommerce_cheque_settings', [$this, 'filter_cheque_settings'], 20);
        add_filter('option_woocommerce_checkout_phone_field', [$this, 'require_phone_option'], 20);
        add_filter('default_option_woocommerce_checkout_phone_field', [$this, 'require_phone_option'], 20);
        add_filter('woocommerce_billing_fields', [$this, 'require_billing_phone'], 20);
        add_filter('woocommerce_checkout_fields', [$this, 'require_checkout_phone'], 20);
        add_filter('woocommerce_default_address_fields', [$this, 'relax_booking_address_fields'], 20);
        add_filter('woocommerce_get_country_locale', [$this, 'relax_booking_country_locale_fields'], 20);
        add_filter('woocommerce_billing_fields', [$this, 'reduce_booking_billing_fields'], 40);
        add_filter('woocommerce_checkout_fields', [$this, 'reduce_booking_checkout_fields'], 40);
        add_filter('woocommerce_gateway_title', [$this, 'filter_gateway_title'], 20, 2);
        add_filter('woocommerce_gateway_description', [$this, 'filter_gateway_description'], 20, 2);
        add_filter('woocommerce_available_payment_gateways', [$this, 'filter_available_payment_gateways'], 20);
        add_filter('render_block', [$this, 'filter_checkout_blocks'], 20, 2);
        add_action('woocommerce_blocks_checkout_enqueue_data', [$this, 'filter_checkout_block_asset_data'], 20);
    }

    public function disable_order_notes($enabled) {
        if ($this->is_booking_checkout_context()) {
            return false;
        }

        return $enabled;
    }

    public function filter_bacs_settings($settings) {
        if (!is_array($settings)) {
            return $settings;
        }

        $settings['title'] = __('Bank transfer', 'city-tours-booking');
        $settings['description'] = __('Your booking will be confirmed after payment verification. Our team will contact you with the final details.', 'city-tours-booking');

        return $settings;
    }

    public function filter_cheque_settings($settings) {
        if (!is_array($settings)) {
            return $settings;
        }

        $settings['enabled'] = 'no';

        return $settings;
    }

    public function require_phone_option($value) {
        return 'required';
    }

    public function require_billing_phone($fields) {
        if (isset($fields['billing_phone'])) {
            $fields['billing_phone']['required'] = true;
        }

        return $fields;
    }

    public function require_checkout_phone($fields) {
        if (isset($fields['billing']['billing_phone'])) {
            $fields['billing']['billing_phone']['required'] = true;
        }

        return $fields;
    }

    public function relax_booking_address_fields($fields) {
        if (!$this->is_booking_checkout_context()) {
            return $fields;
        }

        foreach ($this->get_reduced_billing_field_keys(false) as $field_key) {
            if (isset($fields[$field_key])) {
                $fields[$field_key]['required'] = false;
            }
        }

        return $fields;
    }

    public function relax_booking_country_locale_fields($locale) {
        if (!$this->is_booking_checkout_context()) {
            return $locale;
        }

        foreach ($locale as $country_code => $country_locale) {
            foreach ($this->get_reduced_billing_field_keys(false) as $field_key) {
                if (isset($locale[$country_code][$field_key])) {
                    $locale[$country_code][$field_key]['required'] = false;
                    $locale[$country_code][$field_key]['hidden'] = true;
                }
            }
        }

        return $locale;
    }

    public function reduce_booking_billing_fields($fields) {
        if (!$this->is_booking_checkout_context()) {
            return $fields;
        }

        foreach ($this->get_reduced_billing_field_keys(true) as $field_key) {
            if (isset($fields[$field_key])) {
                unset($fields[$field_key]);
            }
        }

        return $fields;
    }

    public function reduce_booking_checkout_fields($fields) {
        if (!$this->is_booking_checkout_context()) {
            return $fields;
        }

        foreach ($this->get_reduced_billing_field_keys(true) as $field_key) {
            if (isset($fields['billing'][$field_key])) {
                unset($fields['billing'][$field_key]);
            }
        }

        return $fields;
    }

    public function filter_gateway_title($title, $gateway_id) {
        if ('bacs' === $gateway_id) {
            return __('Bank transfer', 'city-tours-booking');
        }

        return $title;
    }

    public function filter_gateway_description($description, $gateway_id) {
        if ('bacs' === $gateway_id) {
            return __('Your booking will be confirmed after payment verification. Our team will contact you with the final details.', 'city-tours-booking');
        }

        return $description;
    }

    public function filter_available_payment_gateways($gateways) {
        if (isset($gateways['bacs'])) {
            $gateways['bacs']->title = __('Bank transfer', 'city-tours-booking');
            $gateways['bacs']->description = __('Your booking will be confirmed after payment verification. Our team will contact you with the final details.', 'city-tours-booking');
        }

        if (isset($gateways['cheque'])) {
            unset($gateways['cheque']);
        }

        return $gateways;
    }

    public function filter_checkout_blocks($block_content, $block) {
        if (!$this->is_booking_checkout_context()) {
            return $block_content;
        }

        $block_name = $block['blockName'] ?? '';
        $hidden_blocks = [
            'woocommerce/checkout-order-note-block',
            'woocommerce/checkout-order-summary-coupon-form-block',
            'woocommerce/cart-order-summary-coupon-form-block',
        ];

        if (in_array($block_name, $hidden_blocks, true)) {
            return '';
        }

        return $block_content;
    }

    public function filter_checkout_block_asset_data() {
        if (!$this->is_booking_checkout_context()) {
            return;
        }

        if (
            !class_exists('\Automattic\WooCommerce\Blocks\Package')
            || !class_exists('\Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry')
        ) {
            return;
        }

        try {
            $registry = \Automattic\WooCommerce\Blocks\Package::container()->get(
                \Automattic\WooCommerce\Blocks\Assets\AssetDataRegistry::class
            );

            $reflection = new \ReflectionClass($registry);

            if (!$reflection->hasProperty('data')) {
                return;
            }

            $property = $reflection->getProperty('data');
            $property->setAccessible(true);

            $data = $property->getValue($registry);

            if (!is_array($data)) {
                return;
            }

            foreach ($this->get_reduced_billing_field_keys(false) as $field_key) {
                if (isset($data['defaultFields'][$field_key]) && is_array($data['defaultFields'][$field_key])) {
                    $data['defaultFields'][$field_key]['required'] = false;
                    $data['defaultFields'][$field_key]['hidden'] = true;
                }
            }

            if (isset($data['countryData']) && is_array($data['countryData'])) {
                foreach ($data['countryData'] as $country_code => $country_data) {
                    foreach ($this->get_reduced_billing_field_keys(false) as $field_key) {
                        if (isset($data['countryData'][$country_code][$field_key]) && is_array($data['countryData'][$country_code][$field_key])) {
                            $data['countryData'][$country_code][$field_key]['required'] = false;
                            $data['countryData'][$country_code][$field_key]['hidden'] = true;
                        }
                    }
                }
            }

            $property->setValue($registry, $data);
        } catch (\Throwable $e) {
            return;
        }
    }

    private function is_booking_checkout_context() {
        if (is_admin() && !wp_doing_ajax()) {
            return false;
        }

        if (!function_exists('WC') || !WC()->cart) {
            return false;
        }

        foreach (WC()->cart->get_cart() as $cart_item) {
            if (!empty($cart_item['mrhba_reservation_id'])) {
                return true;
            }
        }

        return false;
    }

    private function get_reduced_billing_field_keys($prefixed = true) {
        $fields = [
            'address_1',
            'address_2',
            'city',
            'state',
            'postcode',
        ];

        if (!$prefixed) {
            return $fields;
        }

        return array_map(
            static function($field) {
                return 'billing_' . $field;
            },
            $fields
        );
    }
}

CityTours_WC_Checkout_Express::get_instance();
