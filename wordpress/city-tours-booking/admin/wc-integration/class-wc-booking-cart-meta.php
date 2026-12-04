<?php
/**
 * Manage booking cart data, custom cart price, and hidden order item meta.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityTours_WC_Booking_Cart_Meta {
    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct() {
        add_filter('woocommerce_add_cart_item_data', [$this, 'add_custom_price_to_cart'], 99, 2);
        add_filter('woocommerce_add_to_cart_quantity', [$this, 'force_quantity_one'], 99, 2);
        add_action('woocommerce_before_calculate_totals', [$this, 'apply_custom_price'], 99, 1);
        add_filter('woocommerce_cart_item_price', [$this, 'display_custom_price'], 99, 3);
        add_filter('woocommerce_cart_item_quantity', [$this, 'display_fixed_booking_quantity'], 20, 3);
        add_filter('woocommerce_get_item_data', [$this, 'display_booking_item_data'], 20, 2);
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'save_custom_price_to_order'], 99, 4);
        add_action('woocommerce_add_to_cart', [$this, 'replace_cart_on_new_booking'], 10, 6);
        add_action('wc_ajax_ctb_booking_cart', [$this, 'add_booking_to_cart']);
        add_action('woocommerce_check_cart_items', [$this, 'validate_checkout_cart']);
        add_action('woocommerce_store_api_cart_errors', [$this, 'validate_store_cart'], 10, 2);
        add_action('woocommerce_remove_cart_item', [$this, 'release_cart_item'], 10, 2);
        add_action('woocommerce_before_cart_emptied', [$this, 'release_cart'], 10, 1);
    }

    public function add_custom_price_to_cart($cart_item_data, $product_id) {
        if (($cart_item_data['mrhba_booking_type'] ?? '') === 'organized_trip') {
            return $cart_item_data;
        }

        $id = $cart_item_data['mrhba_reservation_id'] ?? ($_POST['reservation_id'] ?? 0);
        $token = $cart_item_data['mrhba_token'] ?? ($_POST['token'] ?? '');
        $service = new CityToursCityBookingTransaction();
        if ($id || isset($_REQUEST['custom_price']) || $service->requires_booking($product_id)) {
            foreach (WC()->cart->get_cart() as $existing) {
                if (($existing['mrhba_booking_type'] ?? '') === 'organized_trip') {
                    throw new RuntimeException('Please review your existing booking first.');
                }
            }
            $r = $service->validate_cart((int) $id, $token, (int) $product_id, CityToursCityBookingTransaction::session_id());
            $cart_item_data['mrhba_custom_price'] = (float) $r['total_price'];
            $cart_item_data['mrhba_reservation_id'] = (int) $r['reservation_id'];
            $cart_item_data['mrhba_token'] = $r['reservation_token'];
            $cart_item_data['unique_key'] = hash('sha256', $product_id . '|' . $r['reservation_token']);
        }

        return $cart_item_data;
    }

    public function force_quantity_one($quantity, $product_id) {
        if (isset($_REQUEST['custom_price'])) {
            return 1;
        }

        return $quantity;
    }

    public function apply_custom_price($cart) {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            if (($cart_item['mrhba_booking_type'] ?? '') === 'organized_trip') {
                continue;
            }

            if (isset($cart_item['mrhba_custom_price'])) {
                try {
                    $r = $this->validated_booking($cart_item);
                } catch (Throwable $e) {
                    // An expired/conflicting booking must not leave a payable fallback
                    // price or turn a normal cart refresh into an uncaught exception.
                    $cart->remove_cart_item($cart_item_key);
                    wc_add_notice(__('This tour booking is no longer available. Please review your selection.', 'city-tours-booking'), 'error');
                    continue;
                }
                $custom_price = (float) $r['total_price'];
                $cart->cart_contents[$cart_item_key]['mrhba_custom_price'] = $custom_price;
                $cart_item['data']->set_price($custom_price);
            }

            if (!empty($cart_item['mrhba_reservation_id']) && isset($cart_item['quantity']) && 1 !== (int) $cart_item['quantity']) {
                $cart->set_quantity($cart_item_key, 1, false);
            }
        }
    }

    private function validated_booking($item) {
        return (new CityToursCityBookingTransaction())->validate_cart(
            (int) ($item['mrhba_reservation_id'] ?? 0), $item['mrhba_token'] ?? '',
            (int) ($item['product_id'] ?? 0), CityToursCityBookingTransaction::session_id()
        );
    }

    public function add_booking_to_cart() {
        $ctb_stage = 'request_validation';
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                throw new RuntimeException('Invalid booking request');
            }
            $id = (int) ($_POST['reservation_id'] ?? 0);
            $token = $_POST['token'] ?? '';
            $product_id = (int) ($_POST['product_id'] ?? 0);
            $ctb_stage = 'reservation_validation';
            $r = $this->validated_booking(['mrhba_reservation_id' => $id, 'mrhba_token' => $token, 'product_id' => $product_id]);
            $ctb_stage = 'cart_session';
            foreach (WC()->cart->get_cart() as $key => $item) {
                if (($item['mrhba_booking_type'] ?? '') !== 'organized_trip' && (int) ($item['mrhba_reservation_id'] ?? 0) === $id
                    && hash_equals((string) ($item['mrhba_token'] ?? ''), $token)) {
                    WC()->cart->set_quantity($key, 1, false);
                    wp_send_json_success(['checkout_url' => wc_get_checkout_url()]);
                    return;
                }
            }
            $ctb_stage = 'woocommerce_add_to_cart';
            $key = WC()->cart->add_to_cart($product_id, 1, 0, [], [
                'mrhba_reservation_id' => $id, 'mrhba_token' => $token, 'mrhba_custom_price' => (float) $r['total_price'],
            ]);
            if (!$key) {
                $ctb_stage = 'woocommerce_cart_rejected';
                throw new RuntimeException('Cart unavailable');
            }
            $ctb_stage = 'checkout_response';
            wp_send_json_success(['checkout_url' => wc_get_checkout_url()]);
        } catch (Throwable $e) {
            $known_errors = [
                'Invalid booking' => 'INVALID_BOOKING',
                'Booking session unavailable' => 'SESSION_UNAVAILABLE',
                'Booking token conflict' => 'TOKEN_CONFLICT',
                'Insufficient availability' => 'CAPACITY_REJECTED',
                'Tour unavailable' => 'TOUR_UNAVAILABLE',
                'Booking query failed' => 'QUERY_FAILED',
                'Cart unavailable' => 'CART_UNAVAILABLE',
                'Invalid booking request' => 'INVALID_REQUEST',
            ];

            $reason = $known_errors[$e->getMessage()] ?? 'UNCLASSIFIED';

            error_log(sprintf(
                '[CTB FINAL02] stage=%s reason=%s exception=%s',
                $ctb_stage,
                $reason,
                get_class($e)
            ));

            wp_send_json_error(['message' => 'Unable to add this booking. Please review your tour selection.'], 409);
        }
    }

    public function validate_checkout_cart() {
        foreach (WC()->cart->get_cart() as $item) {
            if (($item['mrhba_booking_type'] ?? '') === 'organized_trip' || empty($item['mrhba_reservation_id'])) {
                continue;
            }
            try {
                $this->validated_booking($item);
            } catch (Throwable $e) {
                wc_add_notice(__('Please review your tour booking before checkout.', 'city-tours-booking'), 'error');
            }
        }
    }

    public function validate_store_cart($errors, $cart) {
        foreach ($cart->get_cart() as $item) {
            if (($item['mrhba_booking_type'] ?? '') === 'organized_trip' || empty($item['mrhba_reservation_id'])) {
                continue;
            }
            try {
                $this->validated_booking($item);
            } catch (Throwable $e) {
                $errors->add('ctb_booking_invalid', __('Please review your tour booking before checkout.', 'city-tours-booking'));
            }
        }
    }

    public function release_cart_item($key, $cart) {
        $item = $cart->get_cart()[$key] ?? null;
        if (!$item || ($item['mrhba_booking_type'] ?? '') === 'organized_trip' || empty($item['mrhba_reservation_id'])) {
            return;
        }
        try {
            (new CityToursCityBookingTransaction())->release_owned((int) $item['mrhba_reservation_id'], $item['mrhba_token'] ?? '', CityToursCityBookingTransaction::session_id());
        } catch (Throwable $e) {
            // A failed release retains the short hold; never claim successful cleanup.
            error_log('[CTB] Cart hold release failed');
        }
    }

    public function release_cart($clear_persistent_cart = true) {
        if (function_exists('WC') && WC()->cart) {
            foreach (WC()->cart->get_cart() as $key => $item) {
                $this->release_cart_item($key, WC()->cart);
            }
        }
    }

    public function display_custom_price($price, $cart_item, $cart_item_key) {
        if (($cart_item['mrhba_booking_type'] ?? '') === 'organized_trip') {
            return $price;
        }

        if (isset($cart_item['mrhba_custom_price'])) {
            return wc_price($cart_item['mrhba_custom_price']);
        }

        return $price;
    }

    public function display_fixed_booking_quantity($product_quantity, $cart_item_key, $cart_item) {
        if (empty($cart_item['mrhba_reservation_id'])) {
            return $product_quantity;
        }

        return '<span class="mrhba-cart-fixed-booking-quantity" aria-label="' . esc_attr__('Fixed booking quantity', 'city-tours-booking') . '">' . esc_html__('1 fixed booking', 'city-tours-booking') . '</span>';
    }

    public function display_booking_item_data($item_data, $cart_item) {
        if (($cart_item['mrhba_booking_type'] ?? '') === 'organized_trip') {
            return $item_data;
        }

        $reservation_id = intval($cart_item['mrhba_reservation_id'] ?? 0);
        if ($reservation_id <= 0) {
            return $item_data;
        }

        $booking = $this->get_booking_details($reservation_id);
        if (!$booking) {
            error_log("[CTB CART META] Booking details not found for reservation #{$reservation_id}");
            return $item_data;
        }

        $tour_date = $this->format_tour_date($booking['reservation_date'] ?? '');
        if ($tour_date) {
            $item_data[] = [
                'key' => __('Tour date', 'city-tours-booking'),
                'value' => $tour_date,
            ];
        }

        $time_slot = $this->format_time_slot($booking['start_time'] ?? '', $booking['end_time'] ?? '');
        if ($time_slot) {
            $item_data[] = [
                'key' => __('Time slot', 'city-tours-booking'),
                'value' => $time_slot,
            ];
        }

        $item_data[] = [
            'key' => __('Adults', 'city-tours-booking'),
            'value' => intval($booking['adults'] ?? 0),
        ];

        $item_data[] = [
            'key' => __('Children', 'city-tours-booking'),
            'value' => intval($booking['children'] ?? 0),
        ];

        return $item_data;
    }

    public function save_custom_price_to_order($item, $cart_item_key, $values, $order) {
        if (($values['mrhba_booking_type'] ?? '') === 'organized_trip') {
            return;
        }

        if (isset($values['mrhba_custom_price'])) {
            $booking = $this->validated_booking($values);
            $item->add_meta_data('_mrhba_custom_price', (float) $booking['total_price']);
            $item->add_meta_data('_mrhba_reservation_id', $values['mrhba_reservation_id'] ?? '');
            $item->add_meta_data('_mrhba_token', $values['mrhba_token'] ?? '');
        }
    }

    public function replace_cart_on_new_booking($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data) {
        if (($cart_item_data['mrhba_booking_type'] ?? '') === 'organized_trip') {
            return;
        }

        if (isset($cart_item_data['mrhba_reservation_id'])) {
            foreach (WC()->cart->get_cart() as $key => $item) {
                if ($key !== $cart_item_key) {
                    WC()->cart->remove_cart_item($key);
                }
            }
        }
    }

    private function get_booking_details($reservation_id) {
        if (!$this->load_external_db()) {
            return null;
        }

        return CityToursExternalDB::get_row("
            SELECT r.reservation_id, r.reservation_date, r.adults, r.children,
                   ts.start_time, ts.end_time
            FROM reservations r
            LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
            WHERE r.reservation_id = " . intval($reservation_id)
        );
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
            error_log('[CTB CART META] CityToursExternalDB class unavailable');
            return false;
        }

        return true;
    }
}

CityTours_WC_Booking_Cart_Meta::get_instance();
