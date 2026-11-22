<?php
/**
 * Add the booking reservations area to WooCommerce My Account.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityTours_WC_Account_Reservations {
    private static $instance = null;
    private $endpoint = 'my-reservations';

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct() {
        add_filter('woocommerce_account_menu_items', [$this, 'custom_account_menu_items'], 20);
        add_filter('woocommerce_account_menu_items', [$this, 'add_reservations_menu'], 30);
        add_action('init', [$this, 'add_reservations_endpoint']);
        add_action('init', [$this, 'maybe_flush_rewrite_rules'], 20);
        add_action('woocommerce_account_my-reservations_endpoint', [$this, 'render_reservations_content']);
    }

    public function custom_account_menu_items($items) {
        if (!is_array($items)) {
            return $items;
        }

        return [
            'dashboard'       => __('Dashboard', 'woocommerce'),
            'orders'          => __('Orders', 'woocommerce'),
            'edit-address'    => __('Addresses', 'woocommerce'),
            'edit-account'    => __('Account Details', 'woocommerce'),
            'customer-logout' => __('Logout', 'woocommerce'),
        ];
    }

    public function add_reservations_menu($items) {
        if (!is_array($items)) {
            return $items;
        }

        $new_items = [];
        foreach ($items as $key => $value) {
            $new_items[$key] = $value;
            if ($key === 'dashboard') {
                $new_items[$this->endpoint] = __('My Reservations', 'mrhbazhni-booking');
            }
        }

        return $new_items;
    }

    public function add_reservations_endpoint() {
        if (function_exists('add_rewrite_endpoint')) {
            add_rewrite_endpoint($this->endpoint, EP_ROOT | EP_PAGES);
        }
    }

    public function render_reservations_content() {
        if (shortcode_exists('mrhba_my_reservations')) {
            echo do_shortcode('[mrhba_my_reservations]');
        } else {
            echo '<div class="woocommerce-info">' . esc_html__('Reservations feature is currently unavailable.', 'mrhbazhni-booking') . '</div>';
        }
    }

    public function maybe_flush_rewrite_rules() {
        if (get_option('ctb_account_reservations_rewrites_flushed') === 'yes') {
            return;
        }

        if (function_exists('flush_rewrite_rules')) {
            flush_rewrite_rules();
        }

        update_option('ctb_account_reservations_rewrites_flushed', 'yes');
    }
}

CityTours_WC_Account_Reservations::get_instance();
