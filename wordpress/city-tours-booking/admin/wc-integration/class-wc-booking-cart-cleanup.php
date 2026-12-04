<?php
/**
 * Manage booking cart cleanup endpoints.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityTours_WC_Booking_Cart_Cleanup {
    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct() {
        add_action('wp_loaded', [$this, 'clear_cart_via_url']);
        add_action('wp_ajax_nopriv_mrhba_clear_cart', [$this, 'ajax_clear_cart']);
        add_action('wp_ajax_mrhba_clear_cart', [$this, 'ajax_clear_cart']);
    }

    public function clear_cart_via_url() {
        if (isset($_GET['clear_cart']) && $_GET['clear_cart'] === '1') {
            // GET requests must never mutate a customer's cart.
            return;
        }
    }

    public function ajax_clear_cart() {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !check_ajax_referer('ctb_clear_cart', 'nonce', false)) {
            wp_send_json_error(['message' => 'Invalid cart request'], 403);
            return;
        }
        if (WC()->cart) {
            WC()->cart->empty_cart();
            wp_send_json_success(['message' => 'Cart cleared']);
        } else {
            wp_send_json_error(['message' => 'Cart not available']);
        }
    }
}

CityTours_WC_Booking_Cart_Cleanup::get_instance();
