<?php
/**
 * Synchronize WooCommerce order status to external reservation status.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CTB_WC_Reservation_Status_Sync {
    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct() {
        add_action('woocommerce_checkout_order_processed', [$this, 'sync_reservation'], 10, 3);
        add_action('woocommerce_new_order', [$this, 'sync_reservation'], 5, 2);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'sync_store_order'], 10, 1);
        add_action('woocommerce_thankyou', [$this, 'sync_reservation'], 10, 1);
        add_action('woocommerce_order_status_completed', [$this, 'sync_reservation'], 10, 2);
        add_action('woocommerce_order_status_processing', [$this, 'sync_reservation'], 10, 2);
        add_action('woocommerce_order_status_on-hold', [$this, 'sync_reservation'], 10, 2);
        add_action('woocommerce_order_status_pending', [$this, 'sync_reservation'], 10, 2);
        add_action('woocommerce_order_status_failed', [$this, 'sync_reservation'], 10, 2);
        add_action('woocommerce_order_status_cancelled', [$this, 'sync_reservation'], 10, 2);
        add_action('woocommerce_order_status_refunded', [$this, 'sync_reservation'], 10, 2);
        add_action('woocommerce_payment_complete', [$this, 'sync_payment_complete'], 10, 1);
    }

    public function sync_payment_complete($order_id) {
        $this->sync_reservation($order_id);
    }

    public function sync_store_order($order) {
        $this->sync_reservation($order->get_id(), null, $order);
    }

    public function sync_reservation($order_id, $data = null, $order = null) {
        if (!$order && $data instanceof WC_Order) {
            $order = $data;
        }
        if (!$order && function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);
        }

        if (!$order) {
            error_log("[CTB SYNC] Order #{$order_id} not found");
            return;
        }
        if ($order->has_status('checkout-draft')) {
            return;
        }

        $reservation_status = $this->map_wc_status_to_reservation_status($order, current_filter());

        $full_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        if (empty($full_name)) {
            $full_name = $order->get_billing_first_name();
        }
        if (empty($full_name)) {
            $full_name = 'Client';
        }

        if (!$this->load_external_db()) {
            return;
        }

        $items = $order->get_items();
        $found = false;
        foreach ($items as $item) {
            if ($item->get_meta('_mrhba_booking_type') === 'organized_trip') {
                continue;
            }
            $reservation_id = (int) $item->get_meta('_mrhba_reservation_id');
            if (!$reservation_id) {
                continue;
            }
            $found = true;
            try {
                $changed = (new CityToursCityBookingTransaction())->sync_order(
                    $reservation_id, (string) $item->get_meta('_mrhba_token'), (int) $order_id,
                    (int) $item->get_product_id(), $order->get_currency(), $item->get_subtotal(), [
                        'customer_name' => $full_name,
                        'customer_email' => $order->get_billing_email(),
                        'customer_phone' => $order->get_billing_phone(),
                    ], $reservation_status
                );
                if ($changed) {
                    $order->add_order_note("Reservation City Tours #{$reservation_id} synced for {$full_name} (status: {$reservation_status})");
                    // Retain legacy metadata for historical notification consumers and HPOS.
                    $order->update_meta_data('_mrhba_reservation_id', $reservation_id);
                    $order->update_meta_data('_mrhba_synced', 'yes');
                    $order->update_meta_data('_mrhba_sync_date', current_time('mysql'));
                    $order->save_meta_data();
                    update_post_meta($order_id, '_mrhba_reservation_id', $reservation_id);
                    update_post_meta($order_id, '_mrhba_synced', 'yes');
                    update_post_meta($order_id, '_mrhba_sync_date', current_time('mysql'));
                }
            } catch (Throwable $e) {
                error_log('[CTB SYNC] Booking order association rejected');
                if (in_array(current_filter(), ['woocommerce_new_order', 'woocommerce_checkout_order_processed', 'woocommerce_store_api_checkout_order_processed'], true)) {
                    throw new RuntimeException('Unable to validate this tour booking. Please contact our team.');
                }
            }
        }
        if (!$found && $order->get_meta('_mrhba_reservation_id') && $order->get_meta('_mrhba_booking_type') !== 'organized_trip') {
            // Historical order-level links are accepted only if already owned.
            try {
                (new CityToursCityBookingTransaction())->sync_order(
                    (int) $order->get_meta('_mrhba_reservation_id'), '', (int) $order_id, 0, $order->get_currency(), 0,
                    ['customer_name' => $full_name, 'customer_email' => $order->get_billing_email(), 'customer_phone' => $order->get_billing_phone()], $reservation_status
                );
            } catch (Throwable $e) {
                error_log('[CTB SYNC] Historical ownership check rejected');
            }
        }
    }

    private function map_wc_status_to_reservation_status($order, $trigger = '') {
        if ($trigger === 'woocommerce_checkout_order_processed') {
            return 'pending';
        }

        if ($trigger === 'woocommerce_payment_complete') {
            return 'confirmed';
        }

        $wc_status = $order ? $order->get_status() : '';

        if (in_array($wc_status, ['pending', 'on-hold'], true)) {
            return 'pending';
        }

        if ($wc_status === 'processing') {
            return 'confirmed';
        }

        if ($wc_status === 'completed') {
            return 'completed';
        }

        if (in_array($wc_status, ['cancelled', 'failed', 'refunded'], true)) {
            return 'cancelled';
        }

        return 'pending';
    }

    private function get_reservation_id_from_order($order) {
        foreach ($order->get_items() as $item) {
            $reservation_id = $item->get_meta('_mrhba_reservation_id');
            if ($reservation_id) {
                return intval($reservation_id);
            }
        }

        return intval($order->get_meta('_mrhba_reservation_id'));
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
            error_log('[CTB SYNC] CityToursExternalDB class unavailable');
            return false;
        }

        return true;
    }
}

CTB_WC_Reservation_Status_Sync::get_instance();
