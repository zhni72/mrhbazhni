<?php
if (!defined('ABSPATH')) exit;

class CityToursDashboardStats {
    
    public function __construct() {
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
    }
    
    public function enqueue_assets($hook) {
        if (strpos($hook, 'city-tours-dashboard') === false) {
            return;
        }
        
        $css_path = plugin_dir_path(__FILE__) . 'assets/dashboard.css';
        $css_url = plugin_dir_url(__FILE__) . 'assets/dashboard.css';
        
        if (file_exists($css_path)) {
            wp_enqueue_style(
                'ctb-dashboard-css',
                $css_url,
                [],
                filemtime($css_path)
            );
        } else {
            error_log('CTB dashboard CSS file not found: ' . $css_path);
        }
    }
    
    private static function ensure_external_db() {
        if (!class_exists('CityToursExternalDB')) {
            require_once plugin_dir_path(__FILE__) . '../includes/class-external-db.php';
        }
    }
    
    public static function get_today_reservations() {
        try {
            self::ensure_external_db();
            
            $sql = "SELECT r.*, t.name as tour_name, ts.start_time, ts.end_time,
                           g.first_name as guide_first_name, g.last_name as guide_last_name
                    FROM reservations r
                    LEFT JOIN tours t ON r.tour_id = t.tour_id
                    LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
                    LEFT JOIN guide_assignments ga ON r.reservation_id = ga.reservation_id
                    LEFT JOIN guides g ON ga.guide_id = g.guide_id
                    WHERE DATE(r.reservation_date) = CURDATE()
                    AND r.customer_name NOT LIKE '%checkout%'
                    AND (r.customer_email IS NULL OR r.customer_email != 'temp@example.com')
                    ORDER BY ts.start_time ASC
                    LIMIT 10";
            
            return CityToursExternalDB::get_results($sql);
        } catch (Exception $e) {
            error_log('CTB get_today_reservations error: ' . $e->getMessage());
            return [];
        }
    }
    
    public static function get_today_stats() {
        try {
            self::ensure_external_db();
            
            $stats = [];
            
            $today_total = CityToursExternalDB::get_results(
                "SELECT COUNT(*) as count FROM reservations WHERE DATE(reservation_date) = CURDATE() AND customer_name NOT LIKE '%checkout%' AND (customer_email IS NULL OR customer_email != 'temp@example.com')"
            );
            $stats['today_total'] = $today_total[0]['count'] ?? 0;
            
            $today_confirmed = CityToursExternalDB::get_results(
                "SELECT COUNT(*) as count FROM reservations WHERE DATE(reservation_date) = CURDATE() AND status = 'confirmed' AND customer_name NOT LIKE '%checkout%' AND (customer_email IS NULL OR customer_email != 'temp@example.com')"
            );
            $stats['today_confirmed'] = $today_confirmed[0]['count'] ?? 0;
            
            $today_pending = CityToursExternalDB::get_results(
                "SELECT COUNT(*) as count FROM reservations WHERE DATE(reservation_date) = CURDATE() AND status = 'pending' AND customer_name NOT LIKE '%checkout%' AND (customer_email IS NULL OR customer_email != 'temp@example.com')"
            );
            $stats['today_pending'] = $today_pending[0]['count'] ?? 0;
            
            $today_revenue = CityToursExternalDB::get_results(
                "SELECT SUM(total_price) as revenue FROM reservations WHERE DATE(reservation_date) = CURDATE() AND status IN ('confirmed', 'completed') AND customer_name NOT LIKE '%checkout%' AND (customer_email IS NULL OR customer_email != 'temp@example.com')"
            );
            $stats['today_revenue'] = $today_revenue[0]['revenue'] ?? 0;

            return $stats;
        } catch (Exception $e) {
            error_log('CTB get_today_stats error: ' . $e->getMessage());
            return [
                'today_total' => 0,
                'today_confirmed' => 0,
                'today_pending' => 0,
                'today_revenue' => 0
            ];
        }
    }
    
    public static function get_guide_assignments_today() {
        try {
            self::ensure_external_db();
            
            $sql = "SELECT ga.*, g.first_name, g.last_name, g.email, g.phone,
                           r.customer_name, r.customer_email, t.name as tour_name,
                           ts.start_time, ts.end_time
                    FROM guide_assignments ga
                    LEFT JOIN guides g ON ga.guide_id = g.guide_id
                    LEFT JOIN reservations r ON ga.reservation_id = r.reservation_id
                    LEFT JOIN tours t ON ga.tour_id = t.tour_id
                    LEFT JOIN time_slots ts ON ga.time_slot_id = ts.slot_id
                    WHERE DATE(ga.assignment_date) = CURDATE()
                    AND ga.status IN ('assigned', 'confirmed')
                    AND r.customer_name NOT LIKE '%checkout%'
                    AND (r.customer_email IS NULL OR r.customer_email != 'temp@example.com')
                    ORDER BY ts.start_time ASC";
            
            return CityToursExternalDB::get_results($sql);
        } catch (Exception $e) {
            error_log('CTB get_guide_assignments_today error: ' . $e->getMessage());
            return [];
        }
    }

    public static function get_active_guides_count() {
        try {
            self::ensure_external_db();

            $rows = CityToursExternalDB::get_results("SELECT COUNT(*) as count FROM guides WHERE status = 'active'");
            return intval($rows[0]['count'] ?? 0);
        } catch (Exception $e) {
            error_log('CTB get_active_guides_count error: ' . $e->getMessage());
            return 0;
        }
    }

    public static function get_pending_payment_verification_count() {
        try {
            self::ensure_external_db();

            $sql = "SELECT COUNT(*) as count
                    FROM reservations r
                    WHERE r.customer_name NOT LIKE '%checkout%'
                    AND (r.customer_email IS NULL OR r.customer_email != 'temp@example.com')
                    AND r.status IN ('confirmed', 'pending')
                    AND r.woocommerce_order_id IS NOT NULL";

            $rows = CityToursExternalDB::get_results($sql);
            return intval($rows[0]['count'] ?? 0);
        } catch (Exception $e) {
            error_log('CTB get_pending_payment_verification_count error: ' . $e->getMessage());
            return 0;
        }
    }
    
    public static function get_admin_booking_rows($scope = 'today', $limit = 25, $offset = 0) {
        try {
            self::ensure_external_db();
            
            $scope = in_array($scope, ['today', 'next_7_days', 'all', 'all_reservations', 'incomplete'], true) ? $scope : 'today';
            $date_condition = "DATE(r.reservation_date) = CURDATE()";
            $assignment_condition = "AND ga.assignment_id IS NULL";
            $status_condition = "AND r.status IN ('confirmed', 'pending')";
            $customer_condition = "AND r.customer_name NOT LIKE '%checkout%' AND (r.customer_email IS NULL OR r.customer_email != 'temp@example.com')";
            
            if ($scope === 'next_7_days') {
                $date_condition = "DATE(r.reservation_date) BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)";
            } elseif ($scope === 'all') {
                $date_condition = "1=1";
            } elseif ($scope === 'all_reservations') {
                $date_condition = "1=1";
                $assignment_condition = "";
                $status_condition = "";
            } elseif ($scope === 'incomplete') {
                $date_condition = "1=1";
                $assignment_condition = "";
                $status_condition = "";
                $customer_condition = "AND (r.customer_name LIKE '%checkout%' OR r.customer_email = 'temp@example.com')";
            }

            $limit = intval($limit);
            $offset = max(0, intval($offset));
            $pagination = $limit > 0 ? " LIMIT {$limit} OFFSET {$offset}" : "";
            
            $sql = "SELECT r.*, t.name as tour_name, ts.start_time, ts.end_time,
                           ga.assignment_id, ga.guide_id, ga.status as guide_assignment_status,
                           g.first_name as guide_first_name, g.last_name as guide_last_name
                    FROM reservations r
                    LEFT JOIN tours t ON r.tour_id = t.tour_id
                    LEFT JOIN time_slots ts ON r.slot_id = ts.slot_id
                    LEFT JOIN guide_assignments ga ON r.reservation_id = ga.reservation_id
                    LEFT JOIN guides g ON ga.guide_id = g.guide_id
                    WHERE {$date_condition}
                    {$customer_condition}
                    {$assignment_condition}
                    {$status_condition}
                    ORDER BY r.reservation_date ASC, ts.start_time ASC, r.reservation_id DESC
                    {$pagination}";
            
            return CityToursExternalDB::get_results($sql);
        } catch (Exception $e) {
            error_log('CTB get_unassigned_reservations error: ' . $e->getMessage());
            return [];
        }
    }

    public static function get_admin_booking_count($scope = 'today') {
        try {
            self::ensure_external_db();

            $scope = in_array($scope, ['today', 'next_7_days', 'all', 'all_reservations', 'incomplete'], true) ? $scope : 'today';
            $date_condition = "DATE(r.reservation_date) = CURDATE()";
            $assignment_condition = "AND ga.assignment_id IS NULL";
            $status_condition = "AND r.status IN ('confirmed', 'pending')";
            $customer_condition = "AND r.customer_name NOT LIKE '%checkout%' AND (r.customer_email IS NULL OR r.customer_email != 'temp@example.com')";

            if ($scope === 'next_7_days') {
                $date_condition = "DATE(r.reservation_date) BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)";
            } elseif ($scope === 'all') {
                $date_condition = "1=1";
            } elseif ($scope === 'all_reservations') {
                $date_condition = "1=1";
                $assignment_condition = "";
                $status_condition = "";
            } elseif ($scope === 'incomplete') {
                $date_condition = "1=1";
                $assignment_condition = "";
                $status_condition = "";
                $customer_condition = "AND (r.customer_name LIKE '%checkout%' OR r.customer_email = 'temp@example.com')";
            }

            $sql = "SELECT COUNT(*) as count
                    FROM reservations r
                    LEFT JOIN guide_assignments ga ON r.reservation_id = ga.reservation_id
                    WHERE {$date_condition}
                    {$customer_condition}
                    {$assignment_condition}
                    {$status_condition}";

            $rows = CityToursExternalDB::get_results($sql);
            return intval($rows[0]['count'] ?? 0);
        } catch (Exception $e) {
            error_log('CTB get_admin_booking_count error: ' . $e->getMessage());
            return 0;
        }
    }

    public static function get_unassigned_reservations($scope = 'today') {
        return self::get_admin_booking_rows($scope, 0, 0);
    }
    
    public static function get_unassigned_reservations_today() {
        return self::get_unassigned_reservations('today');
    }
    
    public static function debug_test_all_methods() {
        return [
            'reservations' => self::get_today_reservations(),
            'stats' => self::get_today_stats(),
            'assignments' => self::get_guide_assignments_today(),
            'unassigned' => self::get_unassigned_reservations_today(),
        ];
    }
}
