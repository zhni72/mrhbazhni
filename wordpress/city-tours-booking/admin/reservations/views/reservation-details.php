<?php
if (!defined('ABSPATH')) exit;

if (!function_exists('ctb_post_booking_is_organized_reservation')) {
    function ctb_post_booking_is_organized_reservation($reservation) {
        return !empty($reservation['departure_id'])
            && (int) $reservation['departure_id'] > 0
            && !empty($reservation['pickup_id'])
            && (int) $reservation['pickup_id'] > 0;
    }
}

if (!function_exists('ctb_post_booking_format_admin_departure')) {
    function ctb_post_booking_format_admin_departure($date) {
        if (empty($date)) {
            return 'N/A';
        }

        $timestamp = strtotime((string) $date);
        return $timestamp ? date('d/m/Y', $timestamp) : 'N/A';
    }
}

if (!function_exists('ctb_post_booking_format_pickup_time')) {
    function ctb_post_booking_format_pickup_time($time) {
        $time = trim((string) $time);
        if ($time === '') {
            return 'N/A';
        }

        if (preg_match('/^(\d{2}):(\d{2})(?::\d{2})?$/', $time, $matches)) {
            return $matches[1] . ':' . $matches[2];
        }

        return $time;
    }
}

if (!function_exists('ctb_post_booking_format_travellers')) {
    function ctb_post_booking_format_travellers($reservation) {
        $adults = max(0, (int) ($reservation['adults'] ?? 0));
        $children = max(0, (int) ($reservation['children'] ?? 0));
        $parts = [];

        if ($adults > 0) {
            $parts[] = $adults . ' ' . ($adults === 1 ? 'adult' : 'adults');
        }

        if ($children > 0) {
            $parts[] = $children . ' ' . ($children === 1 ? 'child' : 'children');
        }

        if (empty($parts)) {
            $total = max(0, (int) ($reservation['total_participants'] ?? 0));
            return $total > 0 ? $total . ' travellers' : 'N/A';
        }

        return implode(' · ', $parts);
    }
}

if (!function_exists('ctb_post_booking_payment_summary')) {
    function ctb_post_booking_payment_summary($reservation) {
        $order_id = (int) ($reservation['woocommerce_order_id'] ?? 0);
        if ($order_id <= 0 || !function_exists('wc_get_order')) {
            return 'N/A';
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return 'N/A';
        }

        $method = trim((string) $order->get_payment_method());
        $method_title = trim((string) $order->get_payment_method_title());
        $status = trim((string) $order->get_status());

        if ($method === 'bacs') {
            $method_title = 'Bank transfer';
        }

        if ($method_title === '') {
            $method_title = $method !== '' ? ucfirst(str_replace(['_', '-'], ' ', $method)) : 'Payment';
        }

        if ($method === 'bacs' && $status === 'on-hold') {
            return $method_title . ' — Pending verification';
        }

        if ($order->is_paid()) {
            return $method_title . ' — Paid';
        }

        if ($status !== '') {
            return $method_title . ' — ' . ucfirst(str_replace('-', ' ', $status));
        }

        return $method_title;
    }
}

$is_organized = ctb_post_booking_is_organized_reservation($reservation);
$organized_payment_summary = $is_organized ? ctb_post_booking_payment_summary($reservation) : '';
?>

<div class="wrap city-tours-reservation-details">
    <h1>
        👁️ Détails de la Réservation 
        <small>#<?php echo $reservation['reservation_id']; ?></small>
    </h1>

    <div class="city-tours-details-grid">
        <!-- INFORMATIONS CLIENT -->
        <div class="details-section">
            <h3>👤 Informations Client</h3>
            <div class="details-content">
                <p><strong>Nom:</strong> <?php echo esc_html($reservation['customer_name']); ?></p>
                <p><strong>Email:</strong> <?php echo esc_html($reservation['customer_email']); ?></p>
                <p><strong>Téléphone:</strong> <?php echo esc_html($reservation['customer_phone'] ?? 'N/A'); ?></p>
                <p><strong>Notes:</strong> <?php echo esc_html($reservation['customer_notes'] ?? 'Aucune'); ?></p>
                <?php if ($reservation['is_vip']): ?>
                    <p><strong>🌟 VIP:</strong> Oui</p>
                    <p><strong>Notes VIP:</strong> <?php echo esc_html($reservation['vip_notes'] ?? ''); ?></p>
                <?php endif; ?>
            </div>
        </div>

        <!-- INFORMATIONS TOUR -->
        <div class="details-section">
            <h3>🏛️ Informations Tour</h3>
            <div class="details-content">
                <p><strong>Tour:</strong> <?php echo esc_html($reservation['tour_name'] ?? 'N/A'); ?></p>
                <p><strong>Date:</strong> <?php echo date('d/m/Y', strtotime($reservation['reservation_date'])); ?></p>
                <?php if (!$is_organized): ?>
                    <p><strong>Créneau:</strong> <?php echo esc_html($reservation['time_display'] ?? 'Non spécifié'); ?></p>
                <?php endif; ?>
                <p><strong>Participants:</strong> 🧑 <?php echo $reservation['adults']; ?> + 👶 <?php echo $reservation['children']; ?></p>
                <p><strong>Total:</strong> <?php echo $reservation['total_participants']; ?> personnes</p>
            </div>
        </div>

        <?php if ($is_organized): ?>
        <!-- ORGANIZED TRIP DETAILS -->
        <div class="details-section">
            <h3>Organized Trip Details</h3>
            <div class="details-content">
                <p><strong>Departure:</strong> <?php echo esc_html(ctb_post_booking_format_admin_departure($reservation['reservation_date'] ?? '')); ?></p>
                <p><strong>Pickup:</strong> <?php echo esc_html($reservation['pickup_label'] ?? 'N/A'); ?></p>
                <p><strong>Pickup time:</strong> <?php echo esc_html(ctb_post_booking_format_pickup_time($reservation['pickup_time'] ?? '')); ?></p>
                <p><strong>Travellers:</strong> <?php echo esc_html(ctb_post_booking_format_travellers($reservation)); ?></p>
                <p><strong>Woo Order:</strong> <?php echo !empty($reservation['woocommerce_order_id']) ? '#' . esc_html($reservation['woocommerce_order_id']) : 'N/A'; ?></p>
                <p><strong>Payment:</strong> <?php echo esc_html($organized_payment_summary !== '' ? $organized_payment_summary : 'N/A'); ?></p>
            </div>
        </div>
        <?php endif; ?>

        <!-- INFORMATIONS PRIX -->
        <div class="details-section">
            <h3>💰 Informations Prix</h3>
            <div class="details-content">
                <p><strong>Prix Adulte:</strong> <?php echo $reservation['base_price_adult'] ?? 'N/A'; ?> <?php echo $reservation['currency']; ?></p>
                <p><strong>Prix Enfant:</strong> <?php echo $reservation['base_price_child'] ?? 'N/A'; ?> <?php echo $reservation['currency']; ?></p>
                <p><strong>Prix Total:</strong> <strong><?php echo $reservation['total_price']; ?> <?php echo $reservation['currency']; ?></strong></p>
                <p><strong>WooCommerce Order ID:</strong> 
                    <?php if (!empty($reservation['woocommerce_order_id'])): ?>
                        #<?php echo $reservation['woocommerce_order_id']; ?>
                    <?php else: ?>
                        N/A
                    <?php endif; ?>
                </p>
            </div>
        </div>

        <!-- ASSIGNATION GUIDE -->
        <div class="details-section">
            <h3>👥 Assignation Guide</h3>
            <div class="details-content">
                <span id="guide-assignment"></span>
                <h4>Assign guide to reservation #<?php echo esc_html($reservation['reservation_id']); ?></h4>
                <div class="assignment-reservation-summary" style="background: #fff; border: 1px solid #dcdcde; padding: 12px; margin-bottom: 15px;">
                    <p><strong>Reservation ID:</strong> #<?php echo esc_html($reservation['reservation_id']); ?></p>
                    <p><strong>WooCommerce Order ID:</strong> <?php echo !empty($reservation['woocommerce_order_id']) ? '#' . esc_html($reservation['woocommerce_order_id']) : 'N/A'; ?></p>
                    <p><strong>Customer:</strong> <?php echo esc_html($reservation['customer_name']); ?></p>
                    <p><strong>Email:</strong> <?php echo esc_html($reservation['customer_email']); ?></p>
                    <p><strong>Phone:</strong> <?php echo esc_html($reservation['customer_phone'] ?? 'N/A'); ?></p>
                    <p><strong>Tour:</strong> <?php echo esc_html($reservation['tour_name'] ?? 'N/A'); ?></p>
                    <p><strong>Date:</strong> <?php echo !empty($reservation['reservation_date']) ? esc_html(date('d/m/Y', strtotime($reservation['reservation_date']))) : 'N/A'; ?></p>
                    <?php if ($is_organized): ?>
                        <p><strong>Departure:</strong> <?php echo esc_html(ctb_post_booking_format_admin_departure($reservation['reservation_date'] ?? '')); ?></p>
                        <p><strong>Pickup:</strong> <?php echo esc_html($reservation['pickup_label'] ?? 'N/A'); ?></p>
                        <p><strong>Pickup time:</strong> <?php echo esc_html(ctb_post_booking_format_pickup_time($reservation['pickup_time'] ?? '')); ?></p>
                    <?php else: ?>
                        <p><strong>Time slot:</strong> <?php echo esc_html($reservation['time_display'] ?? 'N/A'); ?></p>
                    <?php endif; ?>
                    <p><strong>Adults / Children:</strong> <?php echo esc_html($reservation['adults']); ?> / <?php echo esc_html($reservation['children']); ?></p>
                    <p><strong>Total:</strong> <?php echo esc_html($reservation['total_price']); ?> <?php echo esc_html($reservation['currency']); ?></p>
                    <p><strong>Status:</strong> <?php echo esc_html($reservation['status']); ?></p>
                    <p><strong>Payment:</strong> <?php echo esc_html($is_organized && $organized_payment_summary !== '' ? $organized_payment_summary : ($reservation['payment_status'] ?? $reservation['payment_method'] ?? 'N/A')); ?></p>
                    <p><strong>Current guide:</strong>
                        <?php if ($assignment): ?>
                            <?php echo esc_html($assignment['first_name'] . ' ' . $assignment['last_name']); ?>
                        <?php else: ?>
                            Unassigned
                        <?php endif; ?>
                    </p>
                </div>
                <?php if ($assignment): ?>
                    <p><strong>Guide:</strong> <?php echo esc_html($assignment['first_name'] . ' ' . $assignment['last_name']); ?></p>
                    <p><strong>Email:</strong> <?php echo esc_html($assignment['email'] ?? 'N/A'); ?></p>
                    <p><strong>Téléphone:</strong> <?php echo esc_html($assignment['phone'] ?? 'N/A'); ?></p>
                    <p><strong>Statut:</strong> <span class="status-badge status-<?php echo $assignment['status']; ?>">
                        <?php echo strtolower((string)$assignment['status']) === 'confirmed' ? 'Confirmed by guide' : esc_html($assignment['status']); ?>
                    </span></p>
                <?php else: ?>
                    <p>Aucun guide assigné</p>
                <?php endif; ?>

                <!-- FORMULAIRE ASSIGNATION GUIDE -->
                <form method="post" action="" style="margin-top: 15px;">
                    <?php wp_nonce_field('assign_guide_action', 'assign_guide_nonce'); ?>
                    <input type="hidden" name="reservation_id" value="<?php echo $reservation['reservation_id']; ?>">
                    
                    <select name="guide_id" required style="width: 100%; margin-bottom: 10px;">
                        <option value="">Sélectionner un guide</option>
                        <?php foreach ($guides as $guide): ?>
                            <option value="<?php echo $guide['guide_id']; ?>" 
                                <?php selected($assignment['guide_id'] ?? '', $guide['guide_id']); ?>>
                                <?php echo esc_html($guide['first_name'] . ' ' . $guide['last_name'] . ' - ' . ($guide['ville'] ?? 'Non renseignée')); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    
                    <button type="submit" name="assign_guide" class="button button-primary">
                        <?php echo $assignment ? 'Réassigner' : 'Assigner'; ?> le Guide
                    </button>
                </form>

                <?php
                // Traitement de l'assignation du guide
                if (false && isset($_POST['assign_guide']) && wp_verify_nonce($_POST['assign_guide_nonce'], 'assign_guide_action')) {
                    $guide_id = intval($_POST['guide_id']);
                    $result = CityToursReservationSaver::assign_guide_to_reservation([
                        'reservation_id' => $reservation['reservation_id'],
                        'guide_id' => $guide_id
                    ]);
                    
                    if ($result) {
                        echo '<div class="notice notice-success"><p>✅ Guide assigné avec succès!</p></div>';
                        // Recharger les données
                        $assignment = CityToursReservationSaver::get_assignment_by_reservation($reservation['reservation_id']);
                    } else {
                        echo '<div class="notice notice-error"><p>❌ Erreur lors de l\'assignation du guide</p></div>';
                    }
                }
                ?>
            </div>
        </div>

        <!-- ACTIONS RAPIDES -->
        <div class="details-section">
            <h3>⚡ Actions Rapides</h3>
            <div class="details-content">
                <div class="action-buttons">
                    <button type="button" class="button button-primary" 
                            onclick="updateStatus('confirmed')">
                        ✅ Confirmer
                    </button>
                    <button type="button" class="button button-secondary" 
                            onclick="updateStatus('pending')">
                        ⏳ En attente
                    </button>
                    <button type="button" class="button" 
                            onclick="updateStatus('cancelled')" 
                            style="background: #dc3232; color: white;">
                        ❌ Annuler
                    </button>
                    <button type="button" class="button button-primary" 
                            onclick="updateStatus('completed')">
                        🏁 Terminer
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- INFORMATIONS TECHNIQUES -->
    <div class="details-section full-width">
        <h3>🔧 Informations Techniques</h3>
        <div class="details-content">
            <p><strong>Réservation ID:</strong> <?php echo $reservation['reservation_id']; ?></p>
            <p><strong>Token:</strong> <?php echo $is_organized ? 'Hidden for Organized Trip' : esc_html($reservation['reservation_token'] ?? 'N/A'); ?></p>
            <p><strong>Créée le:</strong> <?php echo date('d/m/Y H:i', strtotime($reservation['created_at'])); ?></p>
            <p><strong>Modifiée le:</strong> <?php echo date('d/m/Y H:i', strtotime($reservation['updated_at'])); ?></p>
            <p><strong>Statut:</strong> <span class="status-badge status-<?php echo $reservation['status']; ?>">
                <?php echo $reservation['status']; ?>
            </span></p>
        </div>
    </div>

    <!-- BOUTON RETOUR -->
    <div style="margin-top: 30px;">
        <a href="?page=city-tours-reservations" class="button">
            ← Retour à la liste
        </a>
    </div>
</div>

<script>
function updateStatus(newStatus) {
    if (confirm(`Changer le statut en "${newStatus}"?`)) {
        jQuery.post(ajaxurl, {
            action: 'update_reservation_status',
            reservation_id: <?php echo $reservation['reservation_id']; ?>,
            status: newStatus,
            nonce: '<?php echo wp_create_nonce('city_tours_nonce'); ?>'
        }, function(response) {
            if (response.success) {
                alert('✅ Statut mis à jour!');
                location.reload();
            } else {
                alert('❌ Erreur: ' + response.data.message);
            }
        });
    }
}
</script>

<style>
.city-tours-details-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 20px;
    margin: 20px 0;
}

.details-section {
    background: white;
    padding: 20px;
    border-radius: 8px;
    box-shadow: 0 2px 5px rgba(0,0,0,0.1);
}

.details-section.full-width {
    grid-column: 1 / -1;
}

.details-section h3 {
    margin-top: 0;
    border-bottom: 2px solid #2271b1;
    padding-bottom: 10px;
}

.details-content p {
    margin: 8px 0;
}

.action-buttons {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}

.status-badge {
    padding: 4px 8px;
    border-radius: 12px;
    font-size: 0.8em;
    font-weight: bold;
    text-transform: uppercase;
}

.status-pending { background: #fff3cd; color: #856404; }
.status-confirmed { background: #d1ecf1; color: #0c5460; }
.status-cancelled { background: #f8d7da; color: #721c24; }
.status-completed { background: #d4edda; color: #155724; }
</style>
