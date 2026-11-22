<?php
if (!defined('ABSPATH')) exit;

/**
 * Fonctions de base pour la tarification saisonnière
 */

// Fonction de fallback sécurisée
function ctb_seasonal_fallback_pricing($tour_id) {
    return (object) [
        'adult_price' => 50,
        'child_price' => 25,
        'season_name' => 'Standard'
    ];
}

// Récupérer l'ID du tour sécurisé
function ctb_get_tour_id() {
    global $post;
    
    // Méthode 1: Depuis la variable globale $post
    if ($post && isset($post->ID)) {
        return $post->ID;
    }
    
    // Méthode 2: Depuis get_the_ID()
    $post_id = get_the_ID();
    if ($post_id) {
        return $post_id;
    }
    
    // Méthode 3: Depuis les query vars
    $queried_object = get_queried_object();
    if ($queried_object && isset($queried_object->ID)) {
        return $queried_object->ID;
    }
    
    // Méthode 4: Depuis l'URL
    if (isset($_GET['tour_id'])) {
        return intval($_GET['tour_id']);
    }
    
    return 0;
}