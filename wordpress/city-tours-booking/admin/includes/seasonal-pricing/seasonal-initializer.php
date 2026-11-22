<?php
if (!defined('ABSPATH')) exit;

/**
 * Initialisateur automatique des saisons
 */

// Hook d'activation pour générer les saisons de l'année courante + suivante
add_action('plugins_loaded', 'ctb_initialize_seasons_on_activation');

function ctb_initialize_seasons_on_activation() {
    $current_year = date('Y');
    
    // Vérifier si les saisons de l'année courante existent
    if (!ctb_seasons_exist_for_year($current_year)) {
        error_log("🔄 Initialisation des saisons $current_year...");
        ctb_generate_seasons_for_year($current_year);
    }
    
    // Vérifier si les saisons de l'année suivante existent
    $next_year = $current_year + 1;
    if (!ctb_seasons_exist_for_year($next_year)) {
        error_log("🔄 Initialisation des saisons $next_year...");
        ctb_generate_seasons_for_year($next_year);
    }
}

function ctb_seasons_exist_for_year($year) {
    if (!class_exists('CityToursExternalDB')) {
        return false;
    }
    
    $sql = "
        SELECT COUNT(*) as count
        FROM tour_seasonal_pricing tsp
        INNER JOIN tours t ON t.tour_id = tsp.tour_id
        WHERE YEAR(tsp.start_date) = $year
        AND NOT EXISTS (
            SELECT 1
            FROM tour_departures td
            WHERE td.tour_id = t.tour_id
        )
    ";
    $result = CityToursExternalDB::get_row($sql);
    
    return $result && $result['count'] > 0;
}

function ctb_generate_seasons_for_year($year) {
    if (!class_exists('CityToursExternalDB')) {
        error_log("❌ Impossible de générer les saisons: DB non disponible");
        return false;
    }
    
    // Vérifier si des saisons existent déjà pour cette année
    if (ctb_seasons_exist_for_year($year)) {
        error_log("✅ Saisons $year déjà existantes");
        return true;
    }
    
    error_log("🎯 Génération des saisons pour $year...");
    
    $sql = "
        INSERT INTO tour_seasonal_pricing 
        (tour_id, season_name, season_type, start_date, end_date, adult_price, child_price, multiplier, status)
        SELECT 
            t.tour_id,
            p.period_name,
            p.season_type,
            CONCAT($year, '-', LPAD(p.start_month, 2, '0'), '-', LPAD(p.start_day, 2, '0')),
            CONCAT($year, '-', LPAD(p.end_month, 2, '0'), '-', LPAD(p.end_day, 2, '0')),
            ROUND(t.base_price_adult * p.multiplier, 2),
            ROUND(t.base_price_child * p.multiplier, 2),
            p.multiplier,
            'active'
        FROM tours t
        CROSS JOIN seasonal_periods p
        WHERE t.status = 'active'
        AND NOT EXISTS (
            SELECT 1
            FROM tour_departures td
            WHERE td.tour_id = t.tour_id
        )
    ";
    
    $result = CityToursExternalDB::query($sql);
    
    if ($result) {
        error_log("✅ Saisons $year générées avec succès");
        return true;
    } else {
        error_log("❌ Erreur lors de la génération des saisons $year");
        return false;
    }
}

// Fonction pour forcer la régénération (à utiliser dans l'admin)
function ctb_force_regenerate_seasons($year = null) {
    if (!$year) {
        $year = date('Y');
    }
    
    // Supprimer uniquement les saisons legacy City, sans toucher aux tours à départs datés.
    $delete_sql = "
        DELETE FROM tour_seasonal_pricing
        WHERE YEAR(start_date) = $year
        AND tour_id IN (
            SELECT t.tour_id
            FROM tours t
            WHERE NOT EXISTS (
                SELECT 1
                FROM tour_departures td
                WHERE td.tour_id = t.tour_id
            )
        )
    ";
    CityToursExternalDB::query($delete_sql);
    
    // Régénérer
    return ctb_generate_seasons_for_year($year);
}
