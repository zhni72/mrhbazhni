<?php
/**
 * Runtime hooks for organized trip cart metadata, pricing, and cleanup.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursWCOrganizedTripCartRuntime {
    /**
     * @var CityToursWCOrganizedTripCartMeta
     */
    private $metadata;

    /**
     * @var CityToursOrganizedTripCartService
     */
    private $cart_service;

    /**
     * @var bool
     */
    private $hooks_registered = false;

    /**
     * @var array<string, bool>
     */
    private $cleaned_token_fingerprints = [];

    public function __construct(
        CityToursWCOrganizedTripCartMeta $metadata,
        CityToursOrganizedTripCartService $cart_service
    ) {
        $this->metadata = $metadata;
        $this->cart_service = $cart_service;
    }

    public function register_hooks(): void {
        if ($this->hooks_registered) {
            return;
        }

        add_action('woocommerce_before_calculate_totals', [$this, 'apply_prices'], 110, 1);
        add_action('woocommerce_before_calculate_totals', [$this, 'enforce_quantity_one'], 120, 1);
        add_filter('woocommerce_get_item_data', [$this, 'get_item_data'], 30, 2);
        add_action('woocommerce_remove_cart_item', [$this, 'cleanup_removed_cart_item'], 10, 2);
        add_action('woocommerce_before_cart_emptied', [$this, 'cleanup_before_cart_emptied'], 10, 1);

        $this->hooks_registered = true;
    }

    public function apply_prices($cart): void {
        $this->metadata->apply_prices($cart);
    }

    public function get_item_data($item_data, $cart_item): array {
        return $this->metadata->get_item_data(
            (array) $item_data,
            (array) $cart_item
        );
    }

    public function enforce_quantity_one($cart): void {
        if (!is_object($cart) || !method_exists($cart, 'get_cart') || !method_exists($cart, 'set_quantity')) {
            return;
        }

        $items = $cart->get_cart();
        if (!is_array($items)) {
            return;
        }

        foreach ($items as $cart_item_key => $cart_item) {
            $cart_item = (array) $cart_item;
            if (!$this->metadata->is_organized_cart_item($cart_item)) {
                continue;
            }

            if ((int) ($cart_item['quantity'] ?? 0) !== 1) {
                $cart->set_quantity($cart_item_key, 1, false);
            }
        }
    }

    public function cleanup_removed_cart_item($cart_item_key, $cart): void {
        if (!is_object($cart) || !is_string($cart_item_key) || $cart_item_key === '') {
            return;
        }

        $cart_item = null;
        if (method_exists($cart, 'get_cart_item')) {
            $cart_item = $cart->get_cart_item($cart_item_key);
        }

        if (!is_array($cart_item) && method_exists($cart, 'get_cart')) {
            $items = $cart->get_cart();
            if (is_array($items)) {
                $cart_item = $items[$cart_item_key] ?? null;
            }
        }

        if (!is_array($cart_item) || !$this->metadata->is_organized_cart_item($cart_item)) {
            return;
        }

        if (!$this->reserve_cleanup_token($cart_item)) {
            return;
        }

        $result = $this->cart_service->cleanup_removed_item($cart_item);
        if (empty($result['success'])) {
            $this->log('Organized cart cleanup failure.');
        }
    }

    public function cleanup_before_cart_emptied($clear_persistent_cart = true): void {
        $cart = function_exists('WC') && WC()->cart ? WC()->cart : null;

        if (!is_object($cart) || !method_exists($cart, 'get_cart')) {
            return;
        }

        $items = $cart->get_cart();
        if (!is_array($items)) {
            return;
        }

        foreach ($items as $cart_item) {
            if (!is_array($cart_item) || !$this->metadata->is_organized_cart_item($cart_item)) {
                continue;
            }

            if (!$this->reserve_cleanup_token($cart_item)) {
                continue;
            }

            $result = $this->cart_service->cleanup_removed_item($cart_item);
            if (empty($result['success'])) {
                $this->log('Organized cart cleanup failure.');
            }
        }
    }

    private function reserve_cleanup_token(array $cart_item): bool {
        $token = (string) ($cart_item['mrhba_token'] ?? '');
        if (trim($token) === '') {
            return true;
        }

        $fingerprint = hash('sha256', $token);
        if (isset($this->cleaned_token_fingerprints[$fingerprint])) {
            return false;
        }

        $this->cleaned_token_fingerprints[$fingerprint] = true;
        return true;
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('[CTB ORGANIZED CART] ' . $message);
        }
    }
}
