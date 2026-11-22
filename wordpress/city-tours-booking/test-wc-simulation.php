<?php
/**
 * TEST DE SIMULATION COMMANDE WOOCOMMERCE
 * À exécuter depuis l'admin WordPress
 */

if (!defined('ABSPATH')) {
    header('Location: /wp-admin/admin.php?page=mrhba-test-wc');
    exit;
}

// Ajouter une page dans l'admin
add_action('admin_menu', function() {
    add_submenu_page(
        'city-tours-dashboard',
        'Test WC Simulation',
        '🧪 Test WC',
        'manage_options',
        'mrhba-test-wc',
        'mrhba_test_wc_page'
    );
});

function mrhba_test_wc_page() {
    ?>
    <div class="wrap">
        <h1>🧪 Simulation commande WooCommerce → API</h1>
        
        <?php
        if (isset($_POST['run_test'])) {
            mrhba_run_wc_simulation();
        }
        ?>
        
        <form method="post">
            <table class="form-table">
                <tr>
                    <th>Produit ID</th>
                    <td><input type="number" name="product_id" value="273" required></td>
                </tr>
                <tr>
                    <th>Date réservation</th>
                    <td><input type="date" name="booking_date" value="<?php echo date('Y-m-d', strtotime('+2 days')); ?>" required></td>
                </tr>
                <tr>
                    <th>Adultes</th>
                    <td><input type="number" name="adults" value="2" min="1" required></td>
                </tr>
                <tr>
                    <th>Enfants</th>
                    <td><input type="number" name="children" value="1" min="0" required></td>
                </tr>
                <tr>
                    <th>Email client test</th>
                    <td><input type="email" name="customer_email" value="test+wc@mrhbazhni.com" required></td>
                </tr>
            </table>
            <p class="submit">
                <button type="submit" name="run_test" class="button-primary">🚀 Lancer le test</button>
            </p>
        </form>
        
        <div style="margin-top: 30px; padding: 15px; background: #f0f0f0;">
            <h3>📋 Ce que ce test fait :</h3>
            <ul>
                <li>✅ Crée une commande WooCommerce (statut processing)</li>
                <li>✅ Simule un paiement validé</li>
                <li>✅ Déclenche <code>woocommerce_payment_complete</code></li>
                <li>✅ Appelle ton API <code>init-booking.php</code></li>
                <li>✅ Devrait déclencher les emails MRHBA</li>
            </ul>
            <p><strong>⚠️ Aucune vraie transaction financière n'est effectuée.</strong></p>
        </div>
    </div>
    <?php
}

function mrhba_run_wc_simulation() {
    echo '<div class="notice notice-info"><p><strong>🧪 Début du test...</strong></p></div>';
    
    $product_id = intval($_POST['product_id']);
    $booking_date = sanitize_text_field($_POST['booking_date']);
    $adults = intval($_POST['adults']);
    $children = intval($_POST['children']);
    $customer_email = sanitize_email($_POST['customer_email']);
    
    // 1. Créer un client factice si nécessaire
    $customer_id = email_exists($customer_email);
    if (!$customer_id) {
        $customer_id = wc_create_new_customer($customer_email, 'test_' . uniqid(), $customer_email);
        echo "<p>✅ Client créé : ID {$customer_id}</p>";
    }
    
    // 2. Créer le panier
    WC()->cart->empty_cart();
    WC()->cart->add_to_cart($product_id, 1);
    
    // Ajouter les métadonnées de réservation
    $cart_item_key = WC()->cart->get_cart() ? key(WC()->cart->get_cart()) : null;
    if ($cart_item_key) {
        WC()->cart->cart_contents[$cart_item_key]['booking_data'] = [
            'date' => $booking_date,
            'adults' => $adults,
            'children' => $children
        ];
    }
    
    // 3. Créer la commande
    $order = wc_create_order([
        'customer_id' => $customer_id,
        'status' => 'processing'
    ]);
    
    foreach (WC()->cart->get_cart() as $cart_item) {
        $order->add_product($cart_item['data'], $cart_item['quantity'], [
            'subtotal' => $cart_item['line_subtotal'],
            'total' => $cart_item['line_total']
        ]);
    }
    
    // Ajouter les métadonnées à la commande
    $order->update_meta_data('_booking_date', $booking_date);
    $order->update_meta_data('_adults', $adults);
    $order->update_meta_data('_children', $children);
    $order->update_meta_data('_tour_id', $product_id);
    $order->save();
    
    $order->calculate_totals();
    $order->save();
    
    echo "<p>✅ Commande créée : #{$order->get_id()}</p>";
    
    // 4. Simuler le paiement
    $order->payment_complete();
    $order->update_status('completed');
    
    echo "<p>✅ Paiement simulé - Statut: completed</p>";
    
    // 5. Forcer le déclenchement du hook
    do_action('woocommerce_payment_complete', $order->get_id());
    
    echo "<div class='notice notice-success'><p><strong>✅ Test terminé !</strong></p>";
    echo "<p>📧 Vérifie les emails MRHBA (client, admin, guide)</p>";
    echo "<p>🔍 Vérifie les logs pour '🎯 MRHBA EVENT'</p>";
    echo "<p>🛒 Commande ID : {$order->get_id()}</p></div>";
}