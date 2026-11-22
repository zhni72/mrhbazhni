<?php
/**
 * WooCommerce order lifecycle runtime for organized trip reservations.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursWCOrganizedTripOrderLifecycleRuntime {
    private const CUSTOMER_MESSAGE = 'Your booking could not be finalized. Please try again or contact us.';

    /**
     * @var CityToursOrganizedTripOrderLifecycleService
     */
    private $lifecycle_service;

    /**
     * @var bool
     */
    private $hooks_registered = false;

    public function __construct(CityToursOrganizedTripOrderLifecycleService $lifecycle_service) {
        $this->lifecycle_service = $lifecycle_service;
    }

    public function register_hooks(): void {
        if ($this->hooks_registered) {
            return;
        }

        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'link_before_payment'], 10, 1);
        add_action('woocommerce_payment_complete', [$this, 'confirm_payment_complete'], 10, 1);
        add_action('woocommerce_order_status_on-hold', [$this, 'confirm_bacs_on_hold'], 10, 2);
        add_action('woocommerce_order_status_processing', [$this, 'confirm_status_processing'], 10, 2);
        add_action('woocommerce_order_status_completed', [$this, 'confirm_status_completed'], 10, 2);
        add_action('woocommerce_order_status_cancelled', [$this, 'cancel_status_changed'], 10, 2);
        add_action('woocommerce_order_status_failed', [$this, 'cancel_status_changed'], 10, 2);
        add_action('woocommerce_order_status_refunded', [$this, 'cancel_status_changed'], 10, 2);

        $this->hooks_registered = true;
    }

    public function link_before_payment($order): void {
        $order = $this->resolve_order($order);
        if (!$order) {
            return;
        }

        $items = $this->get_organized_items($order);
        if (!$items) {
            return;
        }

        foreach ($items as $item_data) {
            $result = $this->lifecycle_service->link_reservation_to_order($this->build_link_payload($order, $item_data));
            if (empty($result['success'])) {
                $this->log_failure('Organized pre-payment link failed.', $result);
                throw new Exception(self::CUSTOMER_MESSAGE);
            }
        }

        if ($this->is_bacs_positive_total_order($order)) {
            foreach ($items as $item_data) {
                $result = $this->lifecycle_service->confirm_reservation_for_order(
                    $item_data['reservation_id'],
                    $this->get_order_id($order)
                );

                if (empty($result['success'])) {
                    $this->log_failure('Organized BACS confirmation failed.', $result);
                    throw new Exception(self::CUSTOMER_MESSAGE);
                }
            }
        }
    }

    public function confirm_payment_complete($order_id): void {
        $this->confirm_order($order_id, 'Organized payment-complete confirmation failed.');
    }

    public function confirm_bacs_on_hold($order_id, $order = null): void {
        $order = $this->resolve_order($order ?: $order_id);
        if (!$order || $this->get_payment_method($order) !== 'bacs') {
            return;
        }

        $this->confirm_order($order, 'Organized BACS fallback confirmation failed.');
    }

    public function confirm_status_processing($order_id, $order = null): void {
        $this->confirm_order($order ?: $order_id, 'Organized processing confirmation failed.');
    }

    public function confirm_status_completed($order_id, $order = null): void {
        $order = $this->resolve_order($order ?: $order_id);
        if (!$order) {
            return;
        }

        $order_id = $this->get_order_id($order);
        if ($order_id <= 0) {
            return;
        }

        foreach ($this->get_organized_items($order) as $item_data) {
            $result = $this->lifecycle_service->complete_reservation_for_order($item_data['reservation_id'], $order_id);
            if (empty($result['success'])) {
                $this->log_failure('Organized completed reservation sync failed.', $result);
            }
        }
    }

    public function cancel_status_changed($order_id, $order = null): void {
        $order = $this->resolve_order($order ?: $order_id);
        if (!$order) {
            return;
        }

        $order_id = $this->get_order_id($order);
        if ($order_id <= 0) {
            return;
        }

        foreach ($this->get_organized_items($order) as $item_data) {
            $result = $this->lifecycle_service->cancel_reservation_for_order($item_data['reservation_id'], $order_id);
            if (empty($result['success'])) {
                $this->log_failure('Organized cancellation sync failed.', $result);
            }
        }
    }

    private function confirm_order($order, string $failure_message): void {
        $order = $this->resolve_order($order);
        if (!$order) {
            return;
        }

        $order_id = $this->get_order_id($order);
        if ($order_id <= 0) {
            return;
        }

        foreach ($this->get_organized_items($order) as $item_data) {
            $result = $this->lifecycle_service->confirm_reservation_for_order($item_data['reservation_id'], $order_id);
            if (empty($result['success'])) {
                $this->log_failure($failure_message, $result);
            }
        }
    }

    private function get_organized_items($order): array {
        if (!is_object($order) || !method_exists($order, 'get_items')) {
            return [];
        }

        $items = [];
        foreach ($order->get_items('line_item') as $item) {
            if (!is_object($item) || !method_exists($item, 'get_meta')) {
                continue;
            }

            if ((string) $item->get_meta('_mrhba_booking_type') !== 'organized_trip') {
                continue;
            }

            $reservation_id = (int) $item->get_meta('_mrhba_organized_reservation_id');
            if ($reservation_id <= 0) {
                continue;
            }

            $items[] = [
                'reservation_id' => $reservation_id,
                'product_id' => method_exists($item, 'get_product_id') ? (int) $item->get_product_id() : 0,
                'departure_id' => (int) $item->get_meta('_mrhba_departure_id'),
                'pickup_id' => (int) $item->get_meta('_mrhba_pickup_id'),
                'adults' => (int) $item->get_meta('_mrhba_adults'),
                'children' => (int) $item->get_meta('_mrhba_children'),
                'total_participants' => (int) $item->get_meta('_mrhba_total_participants'),
            ];
        }

        return $items;
    }

    private function build_link_payload($order, array $item_data): array {
        return [
            'reservation_id' => $item_data['reservation_id'],
            'order_id' => $this->get_order_id($order),
            'product_id' => $item_data['product_id'],
            'departure_id' => $item_data['departure_id'],
            'pickup_id' => $item_data['pickup_id'],
            'adults' => $item_data['adults'],
            'children' => $item_data['children'],
            'total_participants' => $item_data['total_participants'],
            'customer_name' => $this->get_customer_name($order),
            'customer_email' => method_exists($order, 'get_billing_email') ? (string) $order->get_billing_email() : '',
            'customer_phone' => method_exists($order, 'get_billing_phone') ? (string) $order->get_billing_phone() : '',
        ];
    }

    private function resolve_order($order) {
        if (is_object($order) && method_exists($order, 'get_items')) {
            return $order;
        }

        if (is_numeric($order) && function_exists('wc_get_order')) {
            $resolved = wc_get_order((int) $order);
            return $resolved ?: null;
        }

        return null;
    }

    private function get_order_id($order): int {
        if (is_object($order) && method_exists($order, 'get_id')) {
            return (int) $order->get_id();
        }

        return 0;
    }

    private function get_customer_name($order): string {
        $first_name = method_exists($order, 'get_billing_first_name') ? (string) $order->get_billing_first_name() : '';
        $last_name = method_exists($order, 'get_billing_last_name') ? (string) $order->get_billing_last_name() : '';
        $full_name = trim($first_name . ' ' . $last_name);

        return $full_name !== '' ? $full_name : 'Client';
    }

    private function is_bacs_positive_total_order($order): bool {
        return $this->get_payment_method($order) === 'bacs'
            && method_exists($order, 'get_total')
            && (float) $order->get_total() > 0;
    }

    private function get_payment_method($order): string {
        if (!is_object($order) || !method_exists($order, 'get_payment_method')) {
            return '';
        }

        return (string) $order->get_payment_method();
    }

    private function log_failure(string $message, array $result): void {
        if (!function_exists('error_log')) {
            return;
        }

        $code = (string) ($result['code'] ?? 'unknown');
        error_log('[CTB ORGANIZED ORDER LIFECYCLE] ' . $message . ' Code: ' . $code);
    }
}
