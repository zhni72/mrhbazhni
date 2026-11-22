<?php
/**
 * Add customer-visible booking details to WooCommerce order line items.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityTours_WC_Booking_Order_Item_Meta {
    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct() {
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'add_booking_meta'], 30, 4);
    }

    public function add_booking_meta($item, $cart_item_key, $values, $order) {
        if (($values['mrhba_booking_type'] ?? '') === 'organized_trip') {
            return;
        }

        $reservation_id = intval($values['mrhba_reservation_id'] ?? 0);
        if ($reservation_id <= 0) {
            return;
        }

        $booking = $this->get_booking_details($reservation_id);
        if (!$booking) {
            error_log("[CTB ORDER META] Booking details not found for reservation #{$reservation_id}");
            return;
        }

        $item->add_meta_data('Reservation ID', '#' . $reservation_id);
        $item->add_meta_data('Tour date', $this->format_tour_date($booking['reservation_date'] ?? ''));
        $item->add_meta_data('Time slot', $this->format_time_slot($booking['start_time'] ?? '', $booking['end_time'] ?? ''));
        $item->add_meta_data('Adults', intval($booking['adults'] ?? 0));
        $item->add_meta_data('Children', intval($booking['children'] ?? 0));
    }

    private function get_booking_details($reservation_id) {
        if (!$this->load_external_db()) {
            return null;
        }

        return CityToursExternalDB::get_row("
            SELECT r.reservation_id, r.reservation_date, r.adults, r.children, r.total_price,
                   ts.start_time, ts.end_time
            FROM reservations r
            LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
            WHERE r.reservation_id = {$reservation_id}
        ");
    }

    private function format_tour_date($date) {
        if (empty($date)) {
            return '';
        }

        $timestamp = strtotime($date);
        if (!$timestamp) {
            return $date;
        }

        return date_i18n('d/m/Y', $timestamp);
    }

    private function format_time_slot($start_time, $end_time) {
        $start_time = $this->format_time($start_time);
        $end_time = $this->format_time($end_time);

        if ($start_time && $end_time) {
            return $start_time . ' - ' . $end_time;
        }

        return $start_time ?: $end_time;
    }

    private function format_time($time) {
        if (empty($time)) {
            return '';
        }

        $timestamp = strtotime($time);
        if (!$timestamp) {
            return $time;
        }

        return date_i18n('H:i', $timestamp);
    }

    private function load_external_db() {
        if (class_exists('CityToursExternalDB')) {
            return true;
        }

        $db_path = defined('CTB_PLUGIN_PATH')
            ? CTB_PLUGIN_PATH . 'admin/includes/class-external-db.php'
            : dirname(__DIR__) . '/includes/class-external-db.php';

        if (file_exists($db_path)) {
            require_once $db_path;
        }

        if (!class_exists('CityToursExternalDB')) {
            error_log('[CTB ORDER META] CityToursExternalDB class unavailable');
            return false;
        }

        return true;
    }
}

CityTours_WC_Booking_Order_Item_Meta::get_instance();
