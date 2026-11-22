<?php
/**
 * Formulaire booking sur la page produit WooCommerce
 */

if (!defined('ABSPATH')) exit;

class WC_Booking_Fields {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('woocommerce_before_add_to_cart_button', [$this, 'display_booking_fields']);
        add_filter('woocommerce_add_cart_item_data', [$this, 'add_cart_item_data'], 10, 2);
        add_filter('woocommerce_get_item_data', [$this, 'display_cart_item_data'], 10, 2);
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'save_order_item_meta'], 10, 4);
    }
    
    public function display_booking_fields() {
        global $product;
        
        // Vérifier si c'est un produit "tour" (ID à configurer)
        $tour_product_ids = [273]; // À adapter selon tes tours
        if (!in_array($product->get_id(), $tour_product_ids)) {
            return;
        }
        ?>
        <div class="booking-fields" style="margin: 20px 0; padding: 15px; background: #f9f9f9; border-radius: 5px;">
            <h3>📅 Détails de la réservation</h3>
            
            <p class="form-row">
                <label for="booking_date">Date de la visite *</label>
                <input type="date" name="booking_date" id="booking_date" 
                       min="<?php echo date('Y-m-d', strtotime('+1 day')); ?>" 
                       required>
            </p>
            
            <p class="form-row">
                <label for="adults">Adultes *</label>
                <input type="number" name="adults" id="adults" min="1" value="1" required>
            </p>
            
            <p class="form-row">
                <label for="children">Enfants</label>
                <input type="number" name="children" id="children" min="0" value="0">
            </p>
            
            <div id="booking-price-preview" style="margin-top: 10px; font-weight: bold; color: #8B4513;">
                <!-- Prix calculé dynamiquement -->
            </div>
        </div>
        
        <script>
        jQuery(document).ready(function($) {
            function calculatePrice() {
                var tour_id = <?php echo $product->get_id(); ?>;
                var date = $('#booking_date').val();
                var adults = $('#adults').val();
                var children = $('#children').val();
                
                if (!date || !adults) return;
                
                $.ajax({
                    url: 'https://staging.mrhbazhni.com/city-tours-booking/api/endpoints/availability.php',
                    method: 'POST',
                    data: JSON.stringify({
                        tour_id: tour_id,
                        date: date,
                        adults: adults,
                        children: children
                    }),
                    contentType: 'application/json',
                    success: function(response) {
                        if (response.success && response.data.total_price) {
                            $('#booking-price-preview').html('💰 Prix estimé : ' + response.data.total_price + ' MAD');
                        }
                    }
                });
            }
            
            $('#booking_date, #adults, #children').on('change keyup', calculatePrice);
        });
        </script>
        <?php
    }
    
    public function add_cart_item_data($cart_item_data, $product_id) {
        if (isset($_POST['booking_date'])) {
            $cart_item_data['booking_date'] = sanitize_text_field($_POST['booking_date']);
            $cart_item_data['adults'] = intval($_POST['adults']);
            $cart_item_data['children'] = intval($_POST['children']);
        }
        return $cart_item_data;
    }
    
    public function display_cart_item_data($item_data, $cart_item) {
        if (isset($cart_item['booking_date'])) {
            $item_data[] = [
                'name' => 'Date',
                'value' => $cart_item['booking_date']
            ];
            $item_data[] = [
                'name' => 'Adultes',
                'value' => $cart_item['adults']
            ];
            $item_data[] = [
                'name' => 'Enfants',
                'value' => $cart_item['children']
            ];
        }
        return $item_data;
    }
    
    public function save_order_item_meta($item, $cart_item_key, $values, $order) {
        if (isset($values['booking_date'])) {
            $item->add_meta_data('_booking_date', $values['booking_date']);
            $item->add_meta_data('_adults', $values['adults']);
            $item->add_meta_data('_children', $values['children']);
        }
    }
}

// Initialisation
add_action('init', function() {
    WC_Booking_Fields::get_instance();
});