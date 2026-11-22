<?php
/**
 * MRHBA ZHNI Notifications - Manager with Config
 * 
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class MRHBA_Notifications_Manager {
    
    private static $instance = null;
    private $events_config = [];
    private $queue = [];
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // Charger la configuration des événements
        $this->load_events_config();
        
        // Hooks WordPress
        add_action('mrhba_guide_assigned', [$this, 'trigger_guide_assigned'], 10, 2);
    }
    
    /**
     * Charger la configuration des événements
     */
    private function load_events_config() {
        $config_file = plugin_dir_path(__FILE__) . 'config/notification-events.php';
        
        if (file_exists($config_file)) {
            $this->events_config = include $config_file;
        } else {
            // Configuration par défaut
            $this->events_config = [
                'guide_assigned' => [
                    'template' => 'guide-new-assignment',
                    'recipients' => ['guide', 'admin'],
                    'description' => 'When a guide is assigned to a tour'
                ],
                'reservation_confirmed' => [
                    'template' => 'client-confirmation',
                    'recipients' => ['client', 'admin'],
                    'description' => 'When a reservation is confirmed'
                ],
                'payment_received' => [
                    'template' => 'payment-confirmation',
                    'recipients' => ['client', 'admin'],
                    'description' => 'When payment is successfully processed'
                ],
                'admin_alert' => [
                    'template' => 'admin-alert',
                    'recipients' => ['admin'],
                    'description' => 'Critical alerts requiring admin attention'
                ]
            ];
        }
    }
    
    /**
     * Déclencher un événement
     */
    public function trigger($event_name, $data) {
        if (!isset($this->events_config[$event_name])) {
            error_log("⚠️ Événement non configuré: {$event_name}");
            return false;
        }
        
        $config = $this->events_config[$event_name];
        
        // Ajouter à la file d'attente pour chaque destinataire
        foreach ($config['recipients'] as $recipient_type) {
            $this->queue[] = [
                'event' => $event_name,
                'template' => $config['template'],
                'recipient_type' => $recipient_type,
                'data' => $data
            ];
        }
        
        return true;
    }
    
    /**
     * Traiter la file d'attente
     */
    public function process_queue() {
        if (empty($this->queue)) {
            return;
        }
        
        $sender = MRHBA_Email_Sender::get_instance();
        
        foreach ($this->queue as $notification) {
            $this->send_notification($notification, $sender);
        }
        
        $this->queue = [];
    }
    
    /**
     * Envoyer une notification
     */
    private function send_notification($notification, $sender) {
        $data = $notification['data'];
        $recipient_type = $notification['recipient_type'];
        
        switch ($recipient_type) {
            case 'client':
                if (!empty($data['client_email'])) {
                    return $sender->send_client_email($data);
                }
                break;
                
            case 'guide':
                if (!empty($data['guide_email'])) {
                    return $sender->send_guide_email($data);
                }
                break;
                
            case 'admin':
                return $sender->send_admin_email($data);
                break;
        }
        
        return false;
    }
    
    /**
     * Événement: Guide assigné
     */
    public function trigger_guide_assigned($reservation_id, $guide_data) {
        $booking_data = $this->get_booking_data($reservation_id);
        $booking_data['guide_name'] = $guide_data['guide_name'];
        $booking_data['guide_email'] = $guide_data['guide_email'];
        
        $this->trigger('guide_assigned', $booking_data);
    }
    
    /**
     * Événement: Réservation confirmée
     */
    public function trigger_reservation_confirmed($order_id, $posted_data, $order) {
        $reservation_id = $this->get_reservation_id($order);
        if (!$reservation_id) return;
        
        $booking_data = $this->get_booking_data($reservation_id, $order);
        $this->trigger('reservation_confirmed', $booking_data);
    }
    
    /**
     * Événement: Paiement reçu
     */
    public function trigger_payment_received($order_id, $order) {
        $reservation_id = $this->get_reservation_id($order);
        if (!$reservation_id) return;
        
        $booking_data = $this->get_booking_data($reservation_id, $order);
        $this->trigger('payment_received', $booking_data);
    }
    
    /**
     * Récupérer l'ID de réservation
     */
    private function get_reservation_id($order) {
        if (is_numeric($order)) {
            $order = wc_get_order($order);
        }
        
        if (!$order) return null;
        
        foreach ($order->get_items() as $item) {
            $reservation_id = $item->get_meta('_mrhba_reservation_id');
            if ($reservation_id) return $reservation_id;
        }
        
        return $order->get_meta('_mrhba_reservation_id');
    }
    
    /**
     * Récupérer les données de réservation
     */
    private function get_booking_data($reservation_id, $order = null) {
        if (!class_exists('CityToursExternalDB')) {
            $db_path = WP_PLUGIN_DIR . '/city-tours-booking/admin/includes/class-external-db.php';
            if (file_exists($db_path)) require_once($db_path);
        }
        
        $external_db = new CityToursExternalDB();
        $reservation = $external_db->get_row("
            SELECT r.*, t.name as tour_name, ts.start_time, ts.end_time
            FROM reservations r
            LEFT JOIN tours t ON r.tour_id = t.tour_id
            LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
            WHERE r.reservation_id = {$reservation_id}
        ");
        
        if (!$order && $reservation && isset($reservation['woocommerce_order_id'])) {
            $order = wc_get_order($reservation['woocommerce_order_id']);
        }
        
        $adults = intval($reservation['adults'] ?? 0);
        $children = intval($reservation['children'] ?? 0);
        $participants_text = '';
        if ($adults > 0) $participants_text .= sprintf(_n('%d adult', '%d adults', $adults, 'mrhbazhni-booking'), $adults);
        if ($children > 0) $participants_text .= ($participants_text ? ' + ' : '') . sprintf(_n('%d child', '%d children', $children, 'mrhbazhni-booking'), $children);
        
        return [
            'reservation_id' => $reservation_id,
            'tour_name' => $reservation['tour_name'] ?? __('Tour', 'mrhbazhni-booking'),
            'tour_date' => $this->format_date($reservation['reservation_date'] ?? date('Y-m-d')),
            'tour_time' => $reservation['start_time'] ?? '09:00',
            'participants' => $participants_text ?: ($adults + $children),
            'total_price' => number_format($reservation['total_price'] ?? 0, 2),
            'currency' => $reservation['currency'] ?? 'EUR',
            'client_name' => $reservation['customer_name'] ?? ($order ? $order->get_billing_first_name() : __('Client', 'mrhbazhni-booking')),
            'client_email' => $reservation['customer_email'] ?? ($order ? $order->get_billing_email() : ''),
            'client_phone' => $reservation['customer_phone'] ?? ($order ? $order->get_billing_phone() : ''),
            'meeting_point' => __('Jemaa el-Fnaa Square main entrance', 'mrhbazhni-booking'),
            'payment_method' => $order ? $order->get_payment_method_title() : __('Bank transfer', 'mrhbazhni-booking'),
        ];
    }
    
    /**
     * Formater la date
     */
    private function format_date($date) {
        $timestamp = strtotime($date);
        return date_i18n(get_option('date_format'), $timestamp);
    }
    
    /**
     * Obtenir la configuration des événements
     */
    public function get_events_config() {
        return $this->events_config;
    }
}

// Initialiser
MRHBA_Notifications_Manager::get_instance();
