<?php
if (!defined('ABSPATH')) exit;
require_once dirname(__DIR__, 3) . '/includes/class-city-tour-schema-compatibility.php';

// ✅ Nouvelle version - Requête préparée et sécurisée
function ctb_get_seasonal_pricing($tour_id, $date = null) {
    if (!class_exists('CityToursExternalDB')) {
        error_log("❌ Classe CityToursExternalDB non trouvée");
        return ctb_get_base_pricing($tour_id);
    }
    
    if (!$date) {
        $date = date('Y-m-d');
    }
    
    // ✅ Requête préparée avec valeurs échappées
    $sql = $GLOBALS['wpdb']->prepare("
        SELECT adult_price, child_price, season_name 
        FROM tour_seasonal_pricing 
        WHERE tour_id = %d 
        AND %s BETWEEN start_date AND end_date 
        AND status = 'active'
        LIMIT 1
    ", $tour_id, $date);
    
    $seasonal_price = CityToursExternalDB::get_row($sql);
    
    if ($seasonal_price && !empty($seasonal_price['adult_price'])) {
        return (object) $seasonal_price;
    }
    
    error_log("❌ AUCUNE SAISON TROUVÉE pour $date - Fallback aux prix de base");
    
    // Fallback aux prix de base
    return ctb_get_base_pricing($tour_id);
}

function ctb_get_base_pricing($tour_id) {
    $sql = $GLOBALS['wpdb']->prepare("SELECT base_price_adult as adult_price,
                   base_price_child as child_price,
                   'Standard' as season_name
            FROM tours 
            WHERE tour_id = %d AND status = 'active'
            LIMIT 1", intval($tour_id));
    
    $base_price = CityToursExternalDB::get_row($sql);
    
    if ($base_price && !empty($base_price['adult_price'])) {
        return (object) $base_price;
    }
    
    error_log("⚠️ Fallback aux prix fixes");
    return null;
}

// Fonction pour initialiser automatiquement les années futures
function ctb_initialize_future_seasons($years_ahead = 2) {
    if (!class_exists('CityToursExternalDB')) {
        return false;
    }
    
    $current_year = date('Y');
    $created_count = 0;

    $db = CityToursExternalDB::get_connection();
    if (!$db instanceof mysqli) return false;
    $schema = new CityToursCityTourSchemaCompatibility($db);
    $schema->table_present('seasonal_periods', true);
    $has_departures = $schema->table_present('tour_departures');
    $classic_ids = [];
    foreach ($schema->rows("SELECT * FROM tours WHERE status = 'active'") as $tour) {
        if ($schema->is_classic_tour($tour, $has_departures)) $classic_ids[] = (int) $tour['tour_id'];
    }
    if (!$classic_ids) return 0;
    $placeholders = implode(',', array_fill(0, count($classic_ids), '?'));
    
    for ($i = 1; $i <= $years_ahead; $i++) {
        $target_year = $current_year + $i;
        
        // Vérifier si l'année existe déjà
        $check_sql = "
            SELECT COUNT(*) as count
            FROM tour_seasonal_pricing tsp
            INNER JOIN tours t ON t.tour_id = tsp.tour_id
            WHERE YEAR(tsp.start_date) = ?
            AND t.tour_id IN ($placeholders)
        ";
        $result = $schema->rows($check_sql, array_merge([$target_year], $classic_ids))[0] ?? null;
        
        if ($result && $result['count'] == 0) {
            // Créer les saisons pour cette année
            $insert_sql = "INSERT INTO tour_seasonal_pricing 
                          (tour_id, season_name, season_type, start_date, end_date, adult_price, child_price, multiplier, status)
                          SELECT 
                              t.tour_id,
                              p.period_name,
                              p.season_type,
                              CONCAT(?, '-', LPAD(p.start_month, 2, '0'), '-', LPAD(p.start_day, 2, '0')),
                              CONCAT(?, '-', LPAD(p.end_month, 2, '0'), '-', LPAD(p.end_day, 2, '0')),
                              ROUND(t.base_price_adult * p.multiplier, 2),
                              ROUND(t.base_price_child * p.multiplier, 2),
                              p.multiplier,
                              'active'
                          FROM tours t
                          CROSS JOIN seasonal_periods p
                          WHERE t.status = 'active'
                          AND t.tour_id IN ($placeholders)";
            
            $stmt = $schema->statement($insert_sql, array_merge([$target_year, $target_year], $classic_ids));
            $result = $stmt->affected_rows > 0;
            $stmt->close();
            
            if ($result) {
                error_log("✅ Saisons $target_year créées automatiquement");
                $created_count++;
            }
        }
    }
    
    return $created_count;
}

// Initialiser automatiquement les années futures
add_action('init', function() {
    if (isset($_GET['init_future']) && current_user_can('manage_options')) {
        ctb_initialize_future_seasons(3);
    }
});
