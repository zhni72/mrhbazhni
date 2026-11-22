<?php
// admin/class-admin-manager.php
if (!defined('ABSPATH')) exit;

class CityToursAdminManager {
    
    public function __construct() {
        require_once plugin_dir_path(__FILE__) . 'class-menu-manager.php';
		require_once plugin_dir_path(__FILE__) . 'notifications/mrhba-init.php';
        require_once plugin_dir_path(__FILE__) . 'reservations/class-guide-availability-confirmation.php';
        new CityToursMenuManager();
        
        // 🆕 AJOUTER L'ACTION AJAX DANS LE CONSTRUCTEUR
        add_action('wp_ajax_test_notification', array($this, 'handle_test_notification'));
    }
    
    public function init() {
        // Test : Vérifier que la classe est chargée
    }
    
    /**
     * Récupère les réservations à venir (aujourd'hui + X jours)
     */
    public function get_upcoming_reservations($days_ahead = 7) {
        if (!class_exists('CityToursExternalDB')) {
            error_log("❌ DB externe non disponible");
            return [];
        }
        
        $sql = "SELECT r.*, t.name as tour_name, ts.start_time, ts.end_time,
                       g.first_name as guide_first_name, g.last_name as guide_last_name
                FROM reservations r 
                LEFT JOIN tours t ON r.tour_id = t.tour_id 
                LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id 
                LEFT JOIN guide_assignments ga ON r.reservation_id = ga.reservation_id 
                LEFT JOIN guides g ON ga.guide_id = g.guide_id 
                WHERE r.reservation_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL $days_ahead DAY)
                AND r.customer_name != 'À compléter au checkout'
                ORDER BY r.reservation_date ASC, ts.start_time ASC 
                LIMIT 20";
        
        $results = CityToursExternalDB::get_results($sql);
        
        return $results;
    }

    /**
     * Récupère les stats des réservations à venir
     */
    public function get_upcoming_stats($days_ahead = 7) {
        if (!class_exists('CityToursExternalDB')) {
            return [];
        }
        
        $sql = "SELECT 
                    COUNT(*) as total,
                    SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) as confirmed,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
                    SUM(total_price) as revenue
                FROM reservations 
                WHERE reservation_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL $days_ahead DAY)
                AND customer_name != 'À compléter au checkout'
                AND status IN ('confirmed', 'pending')";
        
        $stats = CityToursExternalDB::get_row($sql);
        
        return $stats ?: [
            'total' => 0,
            'confirmed' => 0,
            'pending' => 0,
            'revenue' => 0
        ];
    }
    
    // 🆕 DÉPLACER LA FONCTION DANS LA CLASSE
    public function handle_test_notification() {
        // Vérifier nonce et permissions
        if (!wp_verify_nonce($_POST['nonce'], 'test_notification') || !current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        $type = $_POST['notification_type'];
        $test_data = $_POST['test_data'];
        
        error_log("🧪 TEST NOTIFICATION: {$type} with data: " . print_r($test_data, true));
        
        // Charger le manager
        require_once plugin_dir_path(__FILE__) . 'notifications/class-notifications-manager.php';
        $manager = new CityToursNotificationsManager();
        
        $result = false;
        
        switch ($type) {
            case 'reservation_confirmed':
                $result = $manager->test_reservation_confirmation($test_data['reservation_id']);
                break;
            case 'guide_assigned':
                $result = $manager->test_guide_assignment($test_data['guide_id'], $test_data['reservation_id']);
                break;
            case 'payment_received':
                $result = $manager->test_payment_notification($test_data['reservation_id']);
                break;
        }
        
        if ($result) {
            wp_send_json_success('Test notification sent successfully');
        } else {
            wp_send_json_error('Test notification failed - check logs for details');
        }
    }
}
// ❌ NE RIEN METTRE ICI - PAS DE CODE EN DEHORS DE LA CLASSE
?>
