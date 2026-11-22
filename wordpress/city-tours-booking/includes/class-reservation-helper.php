<?php
/**
 * Reservation Helper Class
 * 
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class MRHBA_Reservation_Helper {
    
    /**
     * Récupérer l'ID de réservation depuis une commande
     */
    public static function get_reservation_id_from_order($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        
        if (!$order) return null;
        
        foreach ($order->get_items() as $item) {
            $reservation_id = $item->get_meta('_mrhba_reservation_id');
            if ($reservation_id) return (int)$reservation_id;
        }
        
        return (int)$order->get_meta('_mrhba_reservation_id');
    }
    
    /**
     * Récupérer toutes les données d'une réservation
     */
    public static function get_booking_data($reservation_id, $order = null) {
        if (!class_exists('CityToursExternalDB')) {
            $db_path = MRHBA_BOOKING_PATH . 'admin/includes/class-external-db.php';
            if (file_exists($db_path)) require_once($db_path);
        }
        
        $external_db = new CityToursExternalDB();
        $reservation = $external_db->get_row("
            SELECT r.*, t.name as tour_name, ts.start_time
            FROM reservations r
            LEFT JOIN tours t ON r.tour_id = t.tour_id
            LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
            WHERE r.reservation_id = " . (int)$reservation_id
        );
        
        if ($order && is_numeric($order)) {
            $order = wc_get_order($order);
        }
        
        $adults = (int)($reservation['adults'] ?? 0);
        $children = (int)($reservation['children'] ?? 0);
        $participants = $adults + $children;
        
        $participants_text = '';
        if ($adults > 0) {
            $participants_text .= sprintf(_n('%d adult', '%d adults', $adults, 'mrhbazhni-booking'), $adults);
        }
        if ($children > 0) {
            if ($participants_text) $participants_text .= ' + ';
            $participants_text .= sprintf(_n('%d child', '%d children', $children, 'mrhbazhni-booking'), $children);
        }
        
        return [
            'reservation_id' => $reservation_id,
            'tour_name' => $reservation['tour_name'] ?? __('Medina Guided Walking Tour', 'mrhbazhni-booking'),
            'tour_date' => self::format_date($reservation['reservation_date'] ?? date('Y-m-d')),
            'tour_time' => $reservation['start_time'] ?? '09:00',
            'participants' => $participants,
            'participants_text' => $participants_text ?: (string)$participants,
            'total_price' => number_format((float)($reservation['total_price'] ?? 0), 2),
            'currency' => $reservation['currency'] ?? 'USD',
            'client_name' => $reservation['customer_name'] ?? ($order ? $order->get_billing_first_name() : __('Client', 'mrhbazhni-booking')),
            'client_email' => $reservation['customer_email'] ?? ($order ? $order->get_billing_email() : ''),
            'client_phone' => $reservation['customer_phone'] ?? ($order ? $order->get_billing_phone() : ''),
            'payment_method' => $order ? $order->get_payment_method_title() : __('Check payment', 'mrhbazhni-booking'),
            'meeting_point' => __('Jemaa el-Fnaa Square main entrance', 'mrhbazhni-booking'),
            'status' => $reservation['status'] ?? 'pending'
        ];
    }
    
    /**
     * Formater une date
     */
    public static function format_date($date) {
        if (!$date) return '';
        $timestamp = is_numeric($date) ? $date : strtotime($date);
        return date_i18n(get_option('date_format'), $timestamp);
    }
    
    /**
     * Mettre à jour une réservation
     */
    public static function update_reservation_status($reservation_id, $status, $additional_data = []) {
        if (!class_exists('CityToursExternalDB')) {
            $db_path = MRHBA_BOOKING_PATH . 'admin/includes/class-external-db.php';
            if (file_exists($db_path)) require_once($db_path);
        }
        
        $data = array_merge([
            'status' => $status,
            'updated_at' => current_time('mysql')
        ], $additional_data);
        
        return CityToursExternalDB::update('reservations', $data, ['reservation_id' => $reservation_id]);
    }
}