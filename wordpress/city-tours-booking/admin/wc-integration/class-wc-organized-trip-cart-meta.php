<?php
/**
 * Organized trip cart metadata display helper.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursWCOrganizedTripCartMeta {
    /**
     * Check whether a cart item belongs to the organized trip flow.
     */
    public function is_organized_cart_item(array $cart_item): bool {
        return ($cart_item['mrhba_booking_type'] ?? '') === 'organized_trip';
    }

    /**
     * Apply the authoritative organized trip cart price.
     */
    public function apply_prices($cart): void {
        if (!is_object($cart) || !method_exists($cart, 'get_cart')) {
            return;
        }

        $items = $cart->get_cart();
        if (!is_array($items)) {
            return;
        }

        foreach ($items as $cart_item) {
            if (!$this->is_organized_cart_item((array) $cart_item)) {
                continue;
            }

            $price = $cart_item['mrhba_custom_price'] ?? null;
            if (!is_numeric($price) || (float) $price <= 0) {
                continue;
            }

            if (isset($cart_item['data']) && is_object($cart_item['data']) && method_exists($cart_item['data'], 'set_price')) {
                $cart_item['data']->set_price((float) $price);
            }
        }
    }

    /**
     * Return customer-visible organized trip cart details.
     */
    public function get_item_data(array $item_data, array $cart_item): array {
        if (!$this->is_organized_cart_item($cart_item)) {
            return $item_data;
        }

        $departure = $this->format_date((string) ($cart_item['mrhba_departure_date'] ?? ''));
        if ($departure !== '') {
            $item_data[] = [
                'key' => __('Departure', 'city-tours-booking'),
                'value' => $departure,
            ];
        }

        $pickup = trim((string) ($cart_item['mrhba_pickup_label'] ?? ''));
        if ($pickup !== '') {
            $item_data[] = [
                'key' => __('Pickup', 'city-tours-booking'),
                'value' => $this->escape($pickup),
            ];
        }

        $pickup_time = $this->format_time((string) ($cart_item['mrhba_pickup_time'] ?? ''));
        if ($pickup_time !== '') {
            $item_data[] = [
                'key' => __('Pickup time', 'city-tours-booking'),
                'value' => $pickup_time,
            ];
        }

        $travellers = $this->format_travellers(
            (int) ($cart_item['mrhba_adults'] ?? 0),
            (int) ($cart_item['mrhba_children'] ?? 0),
            (int) ($cart_item['mrhba_total_participants'] ?? 0)
        );

        if ($travellers !== '') {
            $item_data[] = [
                'key' => __('Travellers', 'city-tours-booking'),
                'value' => $travellers,
            ];
        }

        return $item_data;
    }

    private function format_travellers(int $adults, int $children, int $total): string {
        if ($total <= 0) {
            $total = $adults + $children;
        }

        if ($total <= 0) {
            return '';
        }

        $parts = [];
        if ($adults > 0) {
            $parts[] = sprintf($adults === 1 ? '%d adult' : '%d adults', $adults);
        }

        if ($children > 0) {
            $parts[] = sprintf($children === 1 ? '%d child' : '%d children', $children);
        }

        return implode(', ', $parts);
    }

    private function format_date(string $date): string {
        if ($date === '') {
            return '';
        }

        $timestamp = strtotime($date);
        if (!$timestamp) {
            return $this->escape($date);
        }

        if (function_exists('date_i18n')) {
            return date_i18n('d/m/Y', $timestamp);
        }

        return date('d/m/Y', $timestamp);
    }

    private function format_time(string $time): string {
        if ($time === '') {
            return '';
        }

        $timestamp = strtotime($time);
        if (!$timestamp) {
            return $this->escape($time);
        }

        if (function_exists('date_i18n')) {
            return date_i18n('H:i', $timestamp);
        }

        return date('H:i', $timestamp);
    }

    private function escape(string $value): string {
        if (function_exists('esc_html')) {
            return esc_html($value);
        }

        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
