<?php
/**
 * Reservation Triggers Class - Déclencheurs de notifications
 * 
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class MRHBA_Reservation_Triggers {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // Désactiver les emails WooCommerce par défaut
        $this->disable_woocommerce_emails();
        
        // TRIGGER 1: Réservation confirmée (après checkout)
        add_action('woocommerce_checkout_order_processed', [$this, 'on_reservation_confirmed'], 20, 3);
        
        // TRIGGER 2: Paiement complété
        add_action('woocommerce_order_status_completed', [$this, 'on_payment_completed'], 20, 2);
        
        // TRIGGER 3: Paiement en attente (si nécessaire)
        add_action('woocommerce_order_status_on-hold', [$this, 'on_payment_pending'], 20, 2);
        
        // TRIGGER 4: Commande annulée
        add_action('woocommerce_order_status_cancelled', [$this, 'on_order_cancelled'], 20, 2);
        
        // TRIGGER 5: Guide assigné (hook personnalisé)
        add_action('mrhba_guide_assigned', [$this, 'on_guide_assigned'], 10, 2);
        
        // TRIGGER 6: Rappel avant tour (cron job)
        add_action('mrhba_daily_reminder', [$this, 'send_daily_reminders']);
        if (!wp_next_scheduled('mrhba_daily_reminder')) {
            wp_schedule_event(time(), 'daily', 'mrhba_daily_reminder');
        }
    }
    
    /**
     * Désactiver les emails WooCommerce
     */
    private function disable_woocommerce_emails() {
        add_filter('woocommerce_email_enabled_new_order', '__return_false', 999);
        add_filter('woocommerce_email_enabled_customer_processing_order', '__return_false', 999);
        add_filter('woocommerce_email_enabled_customer_completed_order', '__return_false', 999);
        add_filter('woocommerce_email_enabled_customer_on_hold_order', '__return_false', 999);
    }
    
    /**
     * TRIGGER 1: Réservation confirmée
     */
    public function on_reservation_confirmed($order_id, $posted_data, $order) {
        $this->log_trigger('reservation_confirmed', $order_id);
        
        $reservation_id = MRHBA_Reservation_Helper::get_reservation_id_from_order($order);
        if (!$reservation_id) {
            $this->log_error('Aucun ID réservation trouvé', $order_id);
            return;
        }
        
        // Récupérer les données
        $data = MRHBA_Reservation_Helper::get_booking_data($reservation_id, $order);
        
        // Template 1: Email confirmation client
        $this->send_client_confirmation($data);
        
        // Template 2: Email alerte admin
        $this->send_admin_alert($data);
        
        // Mettre à jour le statut
        MRHBA_Reservation_Helper::update_reservation_status($reservation_id, 'confirmed');
        
        $this->log_success('réservation confirmée', $reservation_id);
    }
    
    /**
     * TRIGGER 2: Paiement complété
     */
    public function on_payment_completed($order_id, $order) {
        $this->log_trigger('payment_completed', $order_id);
        
        $reservation_id = MRHBA_Reservation_Helper::get_reservation_id_from_order($order);
        if (!$reservation_id) return;
        
        $data = MRHBA_Reservation_Helper::get_booking_data($reservation_id, $order);
        
        // Template 3: Email confirmation paiement
        $this->send_payment_confirmation($data);
        
        // Mettre à jour le statut
        MRHBA_Reservation_Helper::update_reservation_status($reservation_id, 'paid');
        
        $this->log_success('paiement complété', $reservation_id);
    }
    
    /**
     * TRIGGER 3: Paiement en attente
     */
    public function on_payment_pending($order_id, $order) {
        $this->log_trigger('payment_pending', $order_id);
        
        $reservation_id = MRHBA_Reservation_Helper::get_reservation_id_from_order($order);
        if (!$reservation_id) return;
        
        MRHBA_Reservation_Helper::update_reservation_status($reservation_id, 'pending_payment');
    }
    
    /**
     * TRIGGER 4: Commande annulée
     */
    public function on_order_cancelled($order_id, $order) {
        $this->log_trigger('order_cancelled', $order_id);
        
        $reservation_id = MRHBA_Reservation_Helper::get_reservation_id_from_order($order);
        if (!$reservation_id) return;
        
        MRHBA_Reservation_Helper::update_reservation_status($reservation_id, 'cancelled');
    }
    
    /**
     * TRIGGER 5: Guide assigné
     */
    public function on_guide_assigned($reservation_id, $guide_data) {
        $this->log_trigger('guide_assigned', $reservation_id);
        
        $data = MRHBA_Reservation_Helper::get_booking_data($reservation_id);
        $data['guide_name'] = $guide_data['guide_name'];
        $data['guide_email'] = $guide_data['guide_email'];
        
        // Template 4: Email guide
        $this->send_guide_assignment($data);
        
        $this->log_success('guide assigné', $reservation_id, $guide_data['guide_email']);
    }
    
    /**
     * TRIGGER 6: Rappel quotidien
     */
    public function send_daily_reminders() {
        $this->log_trigger('daily_reminder');
        
        if (!class_exists('CityToursExternalDB')) {
            $db_path = MRHBA_BOOKING_PATH . 'admin/includes/class-external-db.php';
            if (file_exists($db_path)) require_once($db_path);
        }
        
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $external_db = new CityToursExternalDB();
        
        $reservations = $external_db->get_results("
            SELECT reservation_id FROM reservations 
            WHERE reservation_date = '{$tomorrow}'
            AND status = 'confirmed'
        ");
        
        foreach ($reservations as $res) {
            $data = MRHBA_Reservation_Helper::get_booking_data($res['reservation_id']);
            $this->send_reminder($data);
        }
    }
    
    // ==============================================
    // ENVOI DES EMAILS
    // ==============================================
    
    private function send_client_confirmation($data) {
        $template = MRHBA_BOOKING_PATH . 'admin/notifications/views/templates/client-confirmation.php';
        if (!file_exists($template)) {
            $this->log_error('Template client-confirmation.php non trouvé');
            return false;
        }
        
        $subject = sprintf(
            __('✨ Booking Confirmed #%d - MRHBA ZHNI', 'mrhbazhni-booking'),
            $data['reservation_id']
        );
        
        return $this->send_email($data['client_email'], $subject, 'client-confirmation', $data);
    }
    
    private function send_admin_alert($data) {
        $subject = sprintf(
            __('🔔 New Booking #%d - Action Required', 'mrhbazhni-booking'),
            $data['reservation_id']
        );
        
        $data['alert_message'] = __('A new booking requires your attention.', 'mrhbazhni-booking');
        $data['alert_type'] = 'info';
        
        return $this->send_email(get_option('admin_email'), $subject, 'admin-alert', $data);
    }
    
    private function send_payment_confirmation($data) {
        $subject = sprintf(
            __('💰 Payment Confirmed #%d - MRHBA ZHNI', 'mrhbazhni-booking'),
            $data['reservation_id']
        );
        
        return $this->send_email($data['client_email'], $subject, 'payment-confirmation', $data);
    }
    
    private function send_guide_assignment($data) {
        if (empty($data['guide_email'])) return false;
        
        $subject = sprintf(
            __('🗺️ New Tour Assignment - #%d', 'mrhbazhni-booking'),
            $data['reservation_id']
        );
        
        return $this->send_email($data['guide_email'], $subject, 'guide-new-assignment', $data);
    }
    
    private function send_reminder($data) {
        $subject = sprintf(
            __('⏰ Reminder: Your Tour is Tomorrow #%d', 'mrhbazhni-booking'),
            $data['reservation_id']
        );
        
        return $this->send_email($data['client_email'], $subject, 'reminder', $data);
    }
    
    // ==============================================
    // FONCTIONS UTILITAIRES
    // ==============================================
    
    private function send_email($to, $subject, $template_name, $data) {
        if (!is_email($to)) {
            $this->log_error("Email invalide: {$to}");
            return false;
        }
        
        $template_dir = MRHBA_BOOKING_PATH . 'admin/notifications/views/templates/';
        $content_template = $template_dir . "{$template_name}.php";
        $base_template = $template_dir . "email-template-base.php";
        
        if (!file_exists($content_template)) {
            $this->log_error("Template non trouvé: {$content_template}");
            return false;
        }
        
        extract($data, EXTR_SKIP);
        
        ob_start();
        include $content_template;
        $content = ob_get_clean();
        
        if (file_exists($base_template)) {
            ob_start();
            $subject_title = $subject;
            include $base_template;
            $html = ob_get_clean();
        } else {
            $html = $content;
        }
        
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: MRHBA ZHNI <' . get_option('admin_email') . '>',
            'X-Mailer: MRHBA Booking System v' . MRHBA_BOOKING_VERSION
        ];
        
        $sent = wp_mail($to, $subject, $html, $headers);
        
        $this->log_email($to, $template_name, $sent ? 'sent' : 'failed');
        
        return $sent;
    }
    
    // ==============================================
    // GESTION DES LOGS
    // ==============================================
    
    private function log_trigger($trigger, $reference = null) {
        $msg = "📧 [TRIGGER] {$trigger}";
        if ($reference) $msg .= " - Réf: {$reference}";
        error_log($msg);
    }
    
    private function log_success($action, $reservation_id, $extra = null) {
        $msg = "✅ [SUCCESS] {$action} - Réservation #{$reservation_id}";
        if ($extra) $msg .= " - {$extra}";
        error_log($msg);
    }
    
    private function log_error($error, $reference = null) {
        $msg = "❌ [ERROR] {$error}";
        if ($reference) $msg .= " - Réf: {$reference}";
        error_log($msg);
    }
    
    private function log_email($to, $type, $status) {
        global $wpdb;
        
        $table = $wpdb->prefix . 'mrhba_email_logs';
        $wpdb->insert($table, [
            'recipient_email' => $to,
            'email_type' => $type,
            'status' => $status,
            'sent_at' => current_time('mysql')
        ]);
    }
}