<?php
if (!defined('ABSPATH')) exit;

// Handler AJAX pour les prix saisonniers
add_action('wp_ajax_ctb_get_seasonal_pricing', 'ctb_handle_seasonal_pricing');
add_action('wp_ajax_nopriv_ctb_get_seasonal_pricing', 'ctb_handle_seasonal_pricing');

function ctb_handle_seasonal_pricing() {
    // Vérifier les paramètres
    if (!isset($_POST['tour_id']) || !isset($_POST['date'])) {
        error_log('❌ Paramètres manquants');
        wp_send_json_error('Paramètres manquants');
        return;
    }
    
    $tour_id = intval($_POST['tour_id']);
    $date = sanitize_text_field($_POST['date']);
    
    // Vérifier la fonction
    if (!function_exists('ctb_get_seasonal_pricing')) {
        error_log('❌ Fonction ctb_get_seasonal_pricing non disponible');
        wp_send_json_error('Système de pricing non disponible');
        return;
    }
    
    $pricing = ctb_get_seasonal_pricing($tour_id, $date);
    
    if ($pricing) {
        wp_send_json_success([
            'adult_price' => number_format(floatval($pricing->adult_price), 2, '.', ''),
            'child_price' => number_format(floatval($pricing->child_price), 2, '.', ''),
            'season_name' => sanitize_text_field($pricing->season_name)
        ]);
    } else {
        error_log('❌ Aucun prix trouvé');
        wp_send_json_error('Aucun prix trouvé');
    }
}

// Enqueue les scripts
add_action('wp_enqueue_scripts', 'ctb_seasonal_scripts');
function ctb_seasonal_scripts() {
    wp_enqueue_script('jquery');
}
