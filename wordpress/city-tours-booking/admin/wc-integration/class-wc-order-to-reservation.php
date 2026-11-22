<?php
/**
 * Synchronisation Commande WooCommerce → API Réservation
 */

if (!defined('ABSPATH')) exit;

class WC_Order_To_Reservation {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('woocommerce_payment_complete', [$this, 'create_reservation_from_order'], 10, 1);
        add_action('woocommerce_order_status_completed', [$this, 'create_reservation_from_order'], 10, 1);
    }
    
    public function create_reservation_from_order($order_id) {
        error_log("🎯 WC_Order_To_Reservation: Début traitement commande #{$order_id}");
        
        $order = wc_get_order($order_id);
        if (!$order) {
            error_log("❌ Commande non trouvée: #{$order_id}");
            return;
        }
        
        // Vérifier si déjà traité
        if ($order->get_meta('_mrhba_reservation_id')) {
            error_log("ℹ️ Commande déjà synchronisée - Réservation ID: " . $order->get_meta('_mrhba_reservation_id'));
            return;
        }
        
        // ✅ Récupération des données de réservation (UNE SEULE FOIS)
        $tour_id = intval($order->get_meta('_tour_id'));
        if (!$tour_id) {
            $tour_id = $this->get_tour_id_from_order($order);
        }
        
        $booking_date = $order->get_meta('_booking_date');
        if (!$booking_date) {
            foreach ($order->get_items() as $item) {
                $booking_date = $item->get_meta('_booking_date');
                if ($booking_date) break;
            }
        }
        
        $adults = intval($order->get_meta('_adults') ?: 1);
        $children = intval($order->get_meta('_children') ?: 0);
        
        if (!$tour_id) {
            error_log("❌ Aucun tour_id trouvé pour commande #{$order_id}");
            return;
        }
        
        // ✅ PRIX DYNAMIQUE - Calculé depuis votre système
        $pricing = ctb_get_seasonal_pricing($tour_id, $booking_date);
        
        if ($pricing && isset($pricing->adult_price)) {
            $total_price = ($adults * floatval($pricing->adult_price)) + ($children * floatval($pricing->child_price));
            error_log("💰 PRIX DYNAMIQUE CALCULÉ: {$adults}×{$pricing->adult_price} + {$children}×{$pricing->child_price} = {$total_price}");
        } else {
            // Fallback si le pricing n'est pas disponible
            $total_price = $order->get_total();
            error_log("⚠️ FALLBACK: Utilisation du prix WooCommerce: {$total_price}");
        }

        error_log("📊 Données réservation: tour_id={$tour_id}, date={$booking_date}, adults={$adults}, children={$children}, price={$total_price}");

        // Appeler l'API init-booking.php
        $apiUrl = "https://staging.mrhbazhni.com/city-tours-booking/api/endpoints/init-booking.php";

        $payload = [
            'tour_id' => $tour_id,
            'date' => $booking_date,
            'adults' => $adults,
            'children' => $children,
            'total_price' => (float)$total_price,
            'currency' => $order->get_currency(),
            'customer_name' => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
            'customer_email' => $order->get_billing_email(),
            'customer_phone' => $order->get_billing_phone(),
            'woocommerce_order_id' => $order_id
        ];

        error_log("📡 Appel API init-booking.php avec payload: " . json_encode($payload));

        $response = wp_remote_post($apiUrl, [
            'method' => 'POST',
            'timeout' => 30,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => json_encode($payload)
        ]);

        if (is_wp_error($response)) {
            error_log("❌ Erreur API: " . $response->get_error_message());
            return;
        }
        
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);
        
        error_log("📡 Réponse API: " . $body);
        
        if ($data && $data['success']) {
            $reservation_id = $data['data']['reservation_id'];
            $order->update_meta_data('_mrhba_reservation_id', $reservation_id);
            $order->save();
            
            error_log("✅ Réservation créée: #{$reservation_id} pour commande #{$order_id}");
            
            // Mettre à jour la réservation avec les vraies infos client
            $this->update_reservation_with_customer_data($reservation_id, $order);
        } else {
            error_log("❌ Échec création réservation: " . ($data['error'] ?? 'Erreur inconnue'));
        }
    }
    
    private function get_tour_id_from_order($order) {
        // Essayer depuis les métadonnées de la commande
        $tour_id = $order->get_meta('_tour_id');
        if ($tour_id) return $tour_id;
        
        // Sinon, depuis les line items
        foreach ($order->get_items() as $item) {
            $product_id = $item->get_product_id();
            // Mapping produit WC → tour_id (à adapter)
            $mapping = [273 => 1]; // Produit ID 273 → tour_id 1
            if (isset($mapping[$product_id])) {
                return $mapping[$product_id];
            }
        }
        
        return null;
    }
    
    private function update_reservation_with_customer_data($reservation_id, $order) {
        // Mettre à jour la réservation temporaire avec les vraies infos client
        $db_path = WP_PLUGIN_DIR . '/city-tours-booking/admin/includes/class-external-db.php';
        if (!file_exists($db_path)) {
            error_log("❌ Fichier class-external-db.php non trouvé");
            return;
        }
        
        require_once $db_path;
        
        if (!class_exists('CityToursExternalDB')) {
            error_log("❌ Classe CityToursExternalDB non disponible");
            return;
        }
        
        $updateData = [
            'customer_name' => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
            'customer_email' => $order->get_billing_email(),
            'customer_phone' => $order->get_billing_phone(),
            'status' => 'confirmed',
            'updated_at' => current_time('mysql')
        ];
        
        $result = CityToursExternalDB::update('reservations', $updateData, ['reservation_id' => $reservation_id]);
        
        if ($result) {
            error_log("✅ Réservation #{$reservation_id} mise à jour avec infos client");
            
            // Déclencher le hook MRHBA
            do_action('ctb_reservation_confirmed', $reservation_id);
        } else {
            error_log("❌ Échec mise à jour réservation #{$reservation_id}");
        }
    }
}

// Initialisation
add_action('init', function() {
    WC_Order_To_Reservation::get_instance();
});