<?php
if (!defined('ABSPATH')) exit;

// Récupérer les données
$today = date('Y-m-d');
$assignments = CityToursReservationSaver::get_todays_assignments();
$unassigned_reservations = CityToursReservationSaver::get_unassigned_reservations_today();
$available_guides = CityToursReservationSaver::get_all_guides_for_assign();
?>

<div class="wrap">
    <h1>👥 Assignation des Guides - <?php echo date('d/m/Y'); ?></h1>
    
    <!-- Statistiques du jour -->
    <div class="city-tours-stats-grid">
        <div class="stat-card">
            <div class="stat-icon">📅</div>
            <div class="stat-content">
                <h3>Réservations Aujourd'hui</h3>
                <span class="stat-number"><?php echo count($unassigned_reservations) + count($assignments); ?></span>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon">✅</div>
            <div class="stat-content">
                <h3>Assignées</h3>
                <span class="stat-number"><?php echo count($assignments); ?></span>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon">⏳</div>
            <div class="stat-content">
                <h3>Non Assignées</h3>
                <span class="stat-number"><?php echo count($unassigned_reservations); ?></span>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon">👤</div>
            <div class="stat-content">
                <h3>Guides Disponibles</h3>
                <span class="stat-number"><?php echo count($available_guides); ?></span>
            </div>
        </div>
    </div>

    <!-- Réservations Non Assignées -->
    <div class="city-tours-section">
        <h2>⏳ Réservations à Assigner</h2>
        
        <?php if (empty($unassigned_reservations)): ?>
            <div class="notice notice-success">
                <p>✅ Toutes les réservations d'aujourd'hui sont assignées !</p>
            </div>
        <?php else: ?>
            <div class="reservations-grid">
                <?php foreach ($unassigned_reservations as $reservation): ?>
                <div class="reservation-card unassigned">
                    <div class="reservation-header">
                        <h3>#<?php echo $reservation['reservation_id']; ?> - <?php echo $reservation['customer_name']; ?></h3>
                        <span class="reservation-time">🕐 <?php echo $reservation['start_time']; ?></span>
                    </div>
                    
                    <div class="reservation-details">
                        <p><strong>Tour:</strong> <?php echo $reservation['tour_name']; ?></p>
                        <p><strong>Participants:</strong> 🧑 <?php echo $reservation['adults']; ?> + 👶 <?php echo $reservation['children']; ?></p>
                        <p><strong>Contact:</strong> 📧 <?php echo $reservation['customer_email']; ?></p>
                        <?php if (!empty($reservation['customer_phone'])): ?>
                            <p><strong>Téléphone:</strong> 📞 <?php echo $reservation['customer_phone']; ?></p>
                        <?php endif; ?>
                    </div>

                    <!-- Formulaire d'assignation -->
                    <form method="post" class="assignment-form">
                        <?php wp_nonce_field('assign_guide_action', 'assign_guide_nonce'); ?>
                        <input type="hidden" name="reservation_id" value="<?php echo $reservation['reservation_id']; ?>">
                        
                        <div class="form-group">
                            <label for="guide_<?php echo $reservation['reservation_id']; ?>">👤 Assigner un guide:</label>
                            <select name="guide_id" id="guide_<?php echo $reservation['reservation_id']; ?>" required>
                                <option value="">Sélectionner un guide...</option>
                                <?php foreach ($available_guides as $guide): ?>
                                    <option value="<?php echo $guide['guide_id']; ?>">
                                        <?php echo $guide['first_name'] . ' ' . $guide['last_name']; ?> 
                                        - <?php echo $guide['ville']; ?>
                                        (<?php echo esc_html($guide['languages'] ?? 'N/A'); ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <button type="submit" name="assign_guide" class="button button-primary">
                            ✅ Assigner le Guide
                        </button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Assignations du Jour -->
    <div class="city-tours-section">
        <h2>✅ Assignations d'Aujourd'hui</h2>
        
        <?php if (empty($assignments)): ?>
            <div class="notice notice-info">
                <p>ℹ️ Aucune assignation pour aujourd'hui.</p>
            </div>
        <?php else: ?>
            <div class="assignments-grid">
                <?php foreach ($assignments as $assignment): ?>
                <div class="assignment-card">
                    <div class="assignment-header">
                        <h3>👤 <?php echo $assignment['first_name'] . ' ' . $assignment['last_name']; ?></h3>
                        <span class="assignment-status status-<?php echo $assignment['status']; ?>">
                            <?php echo $assignment['status']; ?>
                        </span>
                    </div>
                    
                    <div class="assignment-details">
                        <p><strong>Réservation:</strong> #<?php echo $assignment['reservation_id']; ?> - <?php echo $assignment['customer_name']; ?></p>
                        <p><strong>Tour:</strong> <?php echo $assignment['tour_name']; ?></p>
                        <p><strong>Horaire:</strong> 🕐 <?php echo $assignment['start_time']; ?> - <?php echo $assignment['end_time']; ?></p>
                        <p><strong>Contact Guide:</strong> 📧 <?php echo esc_html($assignment['email'] ?? 'N/A'); ?> 
                            <?php if (!empty($assignment['phone'])): ?>
                                - 📞 <?php echo $assignment['phone']; ?>
                            <?php endif; ?>
                        </p>
                    </div>

                    <!-- Actions -->
                    <div class="assignment-actions">
                        <form method="post" style="display: inline;">
                            <?php wp_nonce_field('reassign_guide_action', 'reassign_guide_nonce'); ?>
                            <input type="hidden" name="assignment_id" value="<?php echo $assignment['assignment_id']; ?>">
                            <input type="hidden" name="reservation_id" value="<?php echo $assignment['reservation_id']; ?>">
                            
                            <select name="new_guide_id" style="margin-right: 10px;">
                                <option value="">Changer de guide...</option>
                                <?php foreach ($available_guides as $guide): ?>
                                    <option value="<?php echo $guide['guide_id']; ?>">
                                        <?php echo $guide['first_name'] . ' ' . $guide['last_name']; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            
                            <button type="submit" name="reassign_guide" class="button button-small">
                                🔄 Réassigner
                            </button>
                        </form>
                        
                        <form method="post" style="display: inline; margin-left: 10px;">
                            <?php wp_nonce_field('remove_assignment_action', 'remove_assignment_nonce'); ?>
                            <input type="hidden" name="assignment_id" value="<?php echo $assignment['assignment_id']; ?>">
                            <button type="submit" name="remove_assignment" class="button button-small button-danger" 
                                    onclick="return confirm('Retirer l\\'assignation de <?php echo $assignment['first_name']; ?> ?')">
                                ❌ Retirer
                            </button>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Guides Disponibles -->
    <div class="city-tours-section">
        <h2>👤 Guides Disponibles</h2>
        
        <?php if (empty($available_guides)): ?>
            <div class="notice notice-warning">
                <p>⚠️ Aucun guide disponible aujourd'hui.</p>
            </div>
        <?php else: ?>
            <div class="guides-grid">
                <?php foreach ($available_guides as $guide): ?>
                <div class="guide-card">
                    <div class="guide-header">
                        <h3><?php echo $guide['first_name'] . ' ' . $guide['last_name']; ?></h3>
                        <span class="guide-rating">⭐ <?php echo $guide['avg_rating'] ?? 'N/A'; ?></span>
                    </div>
                    
                    <div class="guide-details">
                        <p><strong>Ville:</strong> 🏙️ <?php echo $guide['ville']; ?></p>
                        <p><strong>Langues:</strong> 🗣️ <?php echo esc_html($guide['languages'] ?? 'N/A'); ?></p>
                        <p><strong>Expérience:</strong> 📅 <?php echo $guide['experience_years'] ?? '0'; ?> ans</p>
                        <p><strong>Contact:</strong> 📧 <?php echo esc_html($guide['email'] ?? 'N/A'); ?></p>
                        <?php if (!empty($guide['phone'])): ?>
                            <p><strong>Téléphone:</strong> 📞 <?php echo $guide['phone']; ?></p>
                        <?php endif; ?>
                    </div>
                    
                    <div class="guide-stats">
                        <span class="stat">💯 <?php echo $guide['completion_rate'] ?? '0'; ?>%</span>
                        <span class="stat">📊 <?php echo esc_html($guide['max_daily_assignments'] ?? '0'); ?>/jour</span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Traitement des formulaires -->
<?php
// Assignation d'un guide
if (false && isset($_POST['assign_guide']) && wp_verify_nonce($_POST['assign_guide_nonce'], 'assign_guide_action')) {
    $result = CityToursReservationSaver::assign_guide_to_reservation([
        'reservation_id' => intval($_POST['reservation_id']),
        'guide_id' => intval($_POST['guide_id'])
    ]);
    
    if ($result) {
        echo '<div class="notice notice-success is-dismissible"><p>✅ Guide assigné avec succès!</p></div>';
        // Recharger les données
        $assignments = CityToursReservationSaver::get_todays_assignments();
        $unassigned_reservations = CityToursReservationSaver::get_unassigned_reservations_today();
    } else {
        echo '<div class="notice notice-error is-dismissible"><p>❌ Erreur lors de l\'assignation du guide</p></div>';
    }
}

// Réassignation
if (false && isset($_POST['reassign_guide']) && wp_verify_nonce($_POST['reassign_guide_nonce'], 'reassign_guide_action')) {
    $result = CityToursReservationSaver::assign_guide_to_reservation([
        'reservation_id' => intval($_POST['reservation_id']),
        'guide_id' => intval($_POST['new_guide_id'])
    ]);
    
    if ($result) {
        echo '<div class="notice notice-success is-dismissible"><p>✅ Guide réassigné avec succès!</p></div>';
        $assignments = CityToursReservationSaver::get_todays_assignments();
    } else {
        echo '<div class="notice notice-error is-dismissible"><p>❌ Erreur lors de la réassignation</p></div>';
    }
}

// Retirer assignation
if (false && isset($_POST['remove_assignment']) && wp_verify_nonce($_POST['remove_assignment_nonce'], 'remove_assignment_action')) {
    $result = CityToursReservationSaver::remove_assignment(intval($_POST['assignment_id']));
    
    if ($result) {
        echo '<div class="notice notice-success is-dismissible"><p>✅ Assignation retirée avec succès!</p></div>';
        $assignments = CityToursReservationSaver::get_todays_assignments();
        $unassigned_reservations = CityToursReservationSaver::get_unassigned_reservations_today();
    } else {
        echo '<div class="notice notice-error is-dismissible"><p>❌ Erreur lors du retrait de l\'assignation</p></div>';
    }
}
?>

<style>
.city-tours-stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 15px;
    margin: 20px 0;
}

.stat-card {
    background: white;
    padding: 20px;
    border-radius: 8px;
    box-shadow: 0 2px 5px rgba(0,0,0,0.1);
    display: flex;
    align-items: center;
    gap: 15px;
}

.stat-icon {
    font-size: 2em;
}

.stat-content h3 {
    margin: 0 0 5px 0;
    font-size: 0.9em;
    color: #666;
    text-transform: uppercase;
}

.stat-number {
    font-size: 1.8em;
    font-weight: bold;
    color: #2271b1;
    display: block;
}

.city-tours-section {
    background: white;
    padding: 25px;
    margin: 25px 0;
    border-radius: 8px;
    box-shadow: 0 2px 5px rgba(0,0,0,0.1);
}

.city-tours-section h2 {
    margin-top: 0;
    border-bottom: 2px solid #2271b1;
    padding-bottom: 10px;
}

/* Grid des réservations */
.reservations-grid,
.assignments-grid,
.guides-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(350px, 1fr));
    gap: 20px;
    margin-top: 20px;
}

/* Cartes */
.reservation-card,
.assignment-card,
.guide-card {
    border: 1px solid #e1e1e1;
    border-radius: 8px;
    padding: 20px;
    background: #fafafa;
}

.reservation-card.unassigned {
    border-left: 4px solid #ffc107;
    background: #fffbf0;
}

.assignment-card {
    border-left: 4px solid #28a745;
    background: #f0f9f0;
}

.guide-card {
    border-left: 4px solid #17a2b8;
    background: #f0f9ff;
}

/* En-têtes des cartes */
.reservation-header,
.assignment-header,
.guide-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 15px;
    border-bottom: 1px solid #e1e1e1;
    padding-bottom: 10px;
}

.reservation-header h3,
.assignment-header h3,
.guide-header h3 {
    margin: 0;
    font-size: 1.1em;
}

/* Statuts */
.assignment-status {
    padding: 4px 8px;
    border-radius: 12px;
    font-size: 0.8em;
    font-weight: bold;
    text-transform: uppercase;
}

.status-assigned { background: #d4edda; color: #155724; }
.status-completed { background: #d1ecf1; color: #0c5460; }
.status-cancelled { background: #f8d7da; color: #721c24; }

/* Détails */
.reservation-details p,
.assignment-details p,
.guide-details p {
    margin: 5px 0;
    font-size: 0.9em;
}

/* Formulaires */
.assignment-form {
    margin-top: 15px;
    padding-top: 15px;
    border-top: 1px solid #e1e1e1;
}

.form-group {
    margin-bottom: 10px;
}

.form-group label {
    display: block;
    margin-bottom: 5px;
    font-weight: 600;
}

.form-group select {
    width: 100%;
    padding: 8px;
    border: 1px solid #ddd;
    border-radius: 4px;
}

/* Actions */
.assignment-actions {
    margin-top: 15px;
    padding-top: 15px;
    border-top: 1px solid #e1e1e1;
}

.button-danger {
    background: #dc3545;
    color: white;
    border-color: #dc3545;
}

.button-danger:hover {
    background: #c82333;
    border-color: #bd2130;
}

/* Stats guides */
.guide-stats {
    display: flex;
    gap: 10px;
    margin-top: 10px;
}

.guide-stats .stat {
    background: white;
    padding: 4px 8px;
    border-radius: 12px;
    font-size: 0.8em;
    border: 1px solid #e1e1e1;
}

/* Responsive */
@media (max-width: 768px) {
    .reservations-grid,
    .assignments-grid,
    .guides-grid {
        grid-template-columns: 1fr;
    }
    
    .reservation-header,
    .assignment-header,
    .guide-header {
        flex-direction: column;
        align-items: flex-start;
        gap: 10px;
    }
}
</style>
