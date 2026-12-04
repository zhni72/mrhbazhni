<?php
/**
 * WooCommerce Product Tour Class
 * 
 * Définit le type de produit personnalisé pour les tours guidés
 *
 * @package CTB
 */

if (!defined('ABSPATH')) {
    exit;
}

// Vérifier que WooCommerce existe
if (!class_exists('WC_Product_Simple')) {
    return;
}

class WC_Product_Tour extends WC_Product_Simple {
    
    /**
     * Type de produit
     */
    public function get_type() {
        return 'tour';
    }
    
    /**
     * Vérifie si le produit est achetable
     * Uniquement via le widget City Tours
     */
    public function is_purchasable() {
        // Booking ownership is enforced by cart validation; checkout has no POST price.
        return parent::is_purchasable();
    }
    
    /**
     * Produit virtuel (pas de livraison)
     */
    public function is_virtual() {
        return true;
    }
    
    /**
     * Texte du bouton
     */
    public function add_to_cart_text() {
        return __('Book Now', 'woocommerce');
    }
    
    /**
     * Toujours en stock (géré par système externe)
     */
    public function is_in_stock() {
        return true;
    }
}
