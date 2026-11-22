<?php
/**
 * MRHBA ZHNI Notifications - Core Logic
 * 
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class MRHBA_Notifications_Core {
    
    /**
     * Récupérer les données d'une réservation
     */
    public static function get_booking_data($reservation_id) {
        if (!class_exists('CityToursExternalDB')) {
            $db_path = WP_PLUGIN_DIR . '/city-tours-booking/admin/includes/class-external-db.php';
            if (file_exists($db_path)) require_once($db_path);
        }
        
        $external_db = new CityToursExternalDB();
        return $external_db->get_row("
            SELECT r.*, t.name as tour_name, ts.start_time, ts.end_time
            FROM reservations r
            LEFT JOIN tours t ON r.tour_id = t.tour_id
            LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
            WHERE r.reservation_id = {$reservation_id}
        ");
    }
    
    /**
     * Formater la date
     */
    public static function format_date($date) {
        $timestamp = strtotime($date);
        return date_i18n(get_option('date_format'), $timestamp);
    }
    
    /**
     * Formater le prix
     */
    public static function format_price($price, $currency = 'EUR') {
        return number_format($price, 2) . ' ' . $currency;
    }
    
    /**
     * Loguer l'envoi d'email
     */
    public static function log_email($to, $type, $status, $error = null) {
        global $wpdb;
        
        $table = $wpdb->prefix . 'mrhba_email_logs';
        
        $wpdb->insert($table, [
            'recipient_email' => $to,
            'email_type' => $type,
            'status' => $status,
            'error_message' => $error,
            'sent_at' => current_time('mysql')
        ]);
    }
    
    /**
     * Vérifier si les templates existent
     */
    public static function templates_exist() {
        $template_dir = plugin_dir_path(__FILE__) . 'views/templates/';
        $required = [
            'admin-alert.php',
            'client-confirmation.php',
            'email-template-base.php',
            'guide-new-assignment.php',
            'payment-confirmation.php'
        ];
        
        foreach ($required as $template) {
            if (!file_exists($template_dir . $template)) {
                error_log("Template manquant: {$template}");
                return false;
            }
        }
        return true;
    }
}
