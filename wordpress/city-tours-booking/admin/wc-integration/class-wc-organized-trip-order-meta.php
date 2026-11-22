<?php
/**
 * Persist organized trip WooCommerce order item metadata.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursWCOrganizedTripOrderMeta {
    /**
     * @var bool
     */
    private $hooks_registered = false;

    public function register_hooks(): void {
        if ($this->hooks_registered) {
            return;
        }

        add_action('woocommerce_checkout_create_order_line_item', [$this, 'add_order_item_meta'], 40, 4);

        $this->hooks_registered = true;
    }

    public function add_order_item_meta($item, $cart_item_key, $values, $order): void {
        $values = (array) $values;
        if (($values['mrhba_booking_type'] ?? '') !== 'organized_trip') {
            return;
        }

        $data = $this->normalize_values($values);
        if (!$data['valid']) {
            $this->log('Organized order item metadata skipped.');
            return;
        }

        $booking = $data['booking'];

        $this->add_meta($item, '_mrhba_booking_type', 'organized_trip');
        $this->add_meta($item, '_mrhba_organized_reservation_id', $booking['reservation_id']);
        $this->add_meta($item, '_mrhba_departure_id', $booking['departure_id']);
        $this->add_meta($item, '_mrhba_departure_date', $booking['departure_date']);
        $this->add_meta($item, '_mrhba_pickup_id', $booking['pickup_id']);
        $this->add_meta($item, '_mrhba_pickup_label', $booking['pickup_label']);
        $this->add_meta($item, '_mrhba_pickup_time', $booking['pickup_time']);
        $this->add_meta($item, '_mrhba_adults', $booking['adults']);
        $this->add_meta($item, '_mrhba_children', $booking['children']);
        $this->add_meta($item, '_mrhba_total_participants', $booking['total_participants']);

        $this->add_meta($item, 'Departure', $this->format_date($booking['departure_date']));
        $this->add_meta($item, 'Pickup', $booking['pickup_label']);
        $this->add_meta($item, 'Pickup time', $this->format_time($booking['pickup_time']));
        $this->add_meta($item, 'Travellers', $this->format_travellers(
            $booking['adults'],
            $booking['children'],
            $booking['total_participants']
        ));
    }

    private function normalize_values(array $values): array {
        $adults = (int) ($values['mrhba_adults'] ?? 0);
        $children = (int) ($values['mrhba_children'] ?? -1);
        $total_participants = (int) ($values['mrhba_total_participants'] ?? 0);

        $booking = [
            'reservation_id' => (int) ($values['mrhba_reservation_id'] ?? 0),
            'departure_id' => (int) ($values['mrhba_departure_id'] ?? 0),
            'departure_date' => $this->sanitize((string) ($values['mrhba_departure_date'] ?? '')),
            'pickup_id' => (int) ($values['mrhba_pickup_id'] ?? 0),
            'pickup_label' => $this->sanitize((string) ($values['mrhba_pickup_label'] ?? '')),
            'pickup_time' => $this->sanitize((string) ($values['mrhba_pickup_time'] ?? '')),
            'adults' => $adults,
            'children' => $children,
            'total_participants' => $total_participants,
        ];

        if (
            $booking['reservation_id'] <= 0
            || $booking['departure_id'] <= 0
            || $booking['departure_date'] === ''
            || $booking['pickup_id'] <= 0
            || $adults < 1
            || $children < 0
            || $total_participants <= 0
            || $adults + $children !== $total_participants
        ) {
            return ['valid' => false, 'booking' => null];
        }

        return ['valid' => true, 'booking' => $booking];
    }

    private function add_meta($item, string $key, $value): void {
        if (!is_object($item) || !method_exists($item, 'add_meta_data')) {
            return;
        }

        if (is_string($value) && $value === '') {
            return;
        }

        $item->add_meta_data($key, $value);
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

    private function sanitize(string $value): string {
        if (function_exists('sanitize_text_field')) {
            return sanitize_text_field($value);
        }

        return trim(strip_tags($value));
    }

    private function escape(string $value): string {
        if (function_exists('esc_html')) {
            return esc_html($value);
        }

        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('[CTB ORGANIZED ORDER META] ' . $message);
        }
    }
}
