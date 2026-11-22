<?php
/**
 * WooCommerce checkout validation runtime for organized trip holds.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursWCOrganizedTripCheckoutRuntime {
    private const CUSTOMER_MESSAGE = 'Your booking could not be secured for checkout. Please return to your cart and try again.';

    /**
     * @var CityToursOrganizedTripCheckoutHoldService
     */
    private $checkout_hold_service;

    /**
     * @var bool
     */
    private $hooks_registered = false;

    public function __construct(CityToursOrganizedTripCheckoutHoldService $checkout_hold_service) {
        $this->checkout_hold_service = $checkout_hold_service;
    }

    public function register_hooks(): void {
        if ($this->hooks_registered) {
            return;
        }

        add_action('woocommerce_store_api_validate_cart_item', [$this, 'validate_store_api_cart_item'], 10, 2);
        add_action('woocommerce_checkout_validate_order_before_payment', [$this, 'validate_order_before_payment'], 10, 2);

        $this->hooks_registered = true;
    }

    public function validate_store_api_cart_item($product, $cart_item): void {
        $cart_item = (array) $cart_item;
        if (!$this->is_organized_cart_item($cart_item)) {
            return;
        }

        $result = $this->checkout_hold_service->validate_cart_item($cart_item);
        if (!empty($result['success'])) {
            return;
        }

        $this->log_failure('Store API cart validation failed.', $result);
        throw new Exception(self::CUSTOMER_MESSAGE);
    }

    public function validate_order_before_payment($order, $validation_errors): void {
        $cart = $this->get_cart();
        if (!is_object($cart) || !method_exists($cart, 'get_cart')) {
            return;
        }

        $items = $cart->get_cart();
        if (!is_array($items)) {
            return;
        }

        foreach ($items as $cart_item) {
            $cart_item = (array) $cart_item;
            if (!$this->is_organized_cart_item($cart_item)) {
                continue;
            }

            $result = $this->checkout_hold_service->guarantee_hold(
                $cart_item,
                $this->get_session_identifier()
            );

            if (!empty($result['success'])) {
                continue;
            }

            $this->log_failure('Checkout hold guarantee failed.', $result);
            if (is_object($validation_errors) && method_exists($validation_errors, 'add')) {
                $validation_errors->add('mrhba_organized_checkout_hold', self::CUSTOMER_MESSAGE);
            }
        }
    }

    private function is_organized_cart_item(array $cart_item): bool {
        return ($cart_item['mrhba_booking_type'] ?? '') === 'organized_trip';
    }

    private function get_cart() {
        if (!function_exists('WC')) {
            return null;
        }

        $woocommerce = WC();
        if (!is_object($woocommerce) || empty($woocommerce->cart)) {
            return null;
        }

        return $woocommerce->cart;
    }

    private function get_session_identifier(): string {
        if (!function_exists('WC')) {
            return '';
        }

        $woocommerce = WC();
        if (!is_object($woocommerce) || empty($woocommerce->session) || !is_object($woocommerce->session)) {
            return '';
        }

        if (method_exists($woocommerce->session, 'get_customer_id')) {
            return (string) $woocommerce->session->get_customer_id();
        }

        if (method_exists($woocommerce->session, 'get')) {
            return (string) $woocommerce->session->get('customer_id', '');
        }

        return '';
    }

    private function log_failure(string $message, array $result): void {
        if (!function_exists('error_log')) {
            return;
        }

        $code = (string) ($result['code'] ?? 'unknown');
        error_log('[CTB ORGANIZED CHECKOUT] ' . $message . ' Code: ' . $code);
    }
}
