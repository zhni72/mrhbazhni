<?php
if (!defined('ABSPATH')) exit;

// Récupérer l'ID du tour depuis les attributs du shortcode ou globalement
$tour_id = !empty($atts['tour_id']) ? intval($atts['tour_id']) : ctb_get_tour_id();
$unique_id = uniqid();

if ($tour_id === 0) {
    echo '<div class="ctb-booking-widget">';
    echo '<p style="color: #d63638;">⚠️ ID du tour non spécifié</p>';
    echo '</div>';
    return;
}

// ✅ Récupération dynamique des prix depuis base externe
require_once dirname(__DIR__) . '/admin/includes/class-external-db.php';

$today = date('Y-m-d');
$pricing_data = CityToursExternalDB::get_row($GLOBALS['wpdb']->prepare("
    SELECT adult_price, child_price, season_name
    FROM tour_seasonal_pricing
    WHERE tour_id = %d
    AND start_date <= %s
    AND end_date >= %s
    AND status = 'active'
    ORDER BY start_date DESC
    LIMIT 1
", $tour_id, $today, $today));

if ($pricing_data && !empty($pricing_data['adult_price'])) {
    $adult_price = floatval($pricing_data['adult_price']);
    $child_price = floatval($pricing_data['child_price']);
    $current_season = sanitize_text_field($pricing_data['season_name']);
} else {
    $base = ctb_get_base_pricing($tour_id);
    if (!$base) {
        echo '<p class="ctb-slot-unavailable">Booking prices are currently unavailable. Please contact our team.</p>';
        return;
    }
    $adult_price = (float) $base->adult_price;
    $child_price = (float) $base->child_price;
    $current_season = 'Standard (prix par défaut)';
}

$time_slots = CityToursExternalDB::get_results($GLOBALS['wpdb']->prepare("
    SELECT slot_id, start_time, end_time, week_days
    FROM time_slots
    WHERE tour_id = %d
      AND status = 'active'
    ORDER BY start_time ASC, slot_id ASC
", $tour_id));

if (!is_array($time_slots)) {
    $time_slots = [];
}

$min_capacity = 1;
$max_capacity = 12;
$capacity_data = CityToursExternalDB::get_row($GLOBALS['wpdb']->prepare("
    SELECT min_capacity, max_capacity
    FROM tours
    WHERE tour_id = %d
      AND status = 'active'
    LIMIT 1
", $tour_id));

if ($capacity_data) {
    $db_min_capacity = intval($capacity_data['min_capacity'] ?? 0);
    $db_max_capacity = intval($capacity_data['max_capacity'] ?? 0);

    if ($db_min_capacity >= 1) {
        $min_capacity = $db_min_capacity;
    }

    if ($db_max_capacity >= $min_capacity) {
        $max_capacity = $db_max_capacity;
    }
}

if (!function_exists('ctb_booking_widget_format_time')) {
    function ctb_booking_widget_format_time($time) {
        if (empty($time)) {
            return '';
        }

        $timestamp = strtotime($time);
        return $timestamp ? date('H:i', $timestamp) : $time;
    }
}

// Display-only translations keep external seasonal pricing data unchanged.
$season_display = str_replace(
    array('Haute Saison Été', 'Moyenne Saison Automne', 'Basse Saison Fin', 'Basse Saison Hiver', 'Moyenne Saison Printemps', 'Standard (prix par défaut)'),
    array('Summer High Season', 'Autumn Mid Season', 'Year-End Low Season', 'Winter Low Season', 'Spring Mid Season', 'Standard'),
    $current_season
);
?>

<div class="ctb-booking-widget" 
     data-tour-id="<?php echo esc_attr($tour_id); ?>"
     data-adult-price="<?php echo esc_attr($adult_price); ?>"
     data-child-price="<?php echo esc_attr($child_price); ?>"
     data-min-capacity="<?php echo esc_attr($min_capacity); ?>"
     data-max-capacity="<?php echo esc_attr($max_capacity); ?>"
     id="ctb-widget-<?php echo esc_attr($unique_id); ?>">
    <div class="ctb-booking-panel-header">
        <p class="ctb-booking-panel-eyebrow">Booking</p>
        <h2 class="ctb-booking-panel-title">Reserve your private tour</h2>
        <p class="ctb-booking-panel-trust">Secure booking &middot; Fast response</p>
        <div class="ctb-booking-panel-badges">
            <span>Private tour</span>
            <span>Local guide</span>
            <span>Authentic guided experience</span>
        </div>
    </div>

    <div class="ctb-season-indicator">
        <span class="ctb-season-label">Season</span>: <strong><?php echo esc_html($season_display); ?></strong>
    </div>
    
    <form class="ctb-booking-form">
        <div class="ctb-form-group">
            <label for="ctb-date-<?php echo esc_attr($unique_id); ?>">Visit date</label>
            <input type="date" id="ctb-date-<?php echo esc_attr($unique_id); ?>" class="ctb-date-input" required 
                   min="<?php echo esc_attr(date('Y-m-d')); ?>">
            <small class="ctb-date-hint">Choose a date using your device calendar. Prices may vary by season.</small>
        </div>

        <div class="ctb-travellers-row">
            <div class="ctb-form-group ctb-traveller-field">
                <label for="ctb-adults-<?php echo esc_attr($unique_id); ?>">
                    Adults
                    <span class="ctb-price-display" data-type="adult" data-base-price="<?php echo esc_attr($adult_price); ?>">
                        <?php echo number_format($adult_price, 2); ?>€
                    </span>
                </label>
                <select id="ctb-adults-<?php echo esc_attr($unique_id); ?>" class="ctb-select ctb-adults-select">
                    <?php for ($i = 1; $i <= 12; $i++): ?>
                    <option value="<?php echo $i; ?>" <?php selected($i, 1); ?>><?php echo $i; ?></option>
                    <?php endfor; ?>
                </select>
            </div>

            <div class="ctb-form-group ctb-traveller-field">
                <label for="ctb-children-<?php echo esc_attr($unique_id); ?>">
                    Children (4&ndash;12 years)
                    <span class="ctb-price-display" data-type="child" data-base-price="<?php echo esc_attr($child_price); ?>">
                        <?php echo number_format($child_price, 2); ?>€
                    </span>
                </label>
                <select id="ctb-children-<?php echo esc_attr($unique_id); ?>" class="ctb-select ctb-children-select">
                    <?php for ($i = 0; $i <= 12; $i++): ?>
                    <option value="<?php echo $i; ?>" <?php selected($i, 0); ?>><?php echo $i; ?></option>
                    <?php endfor; ?>
                </select>
            </div>
        </div>

        <div class="ctb-form-group ctb-time-slot-group">
            <label for="ctb-slot-<?php echo esc_attr($unique_id); ?>">Time slot</label>
            <?php if (!empty($time_slots)): ?>
                <select id="ctb-slot-<?php echo esc_attr($unique_id); ?>" class="ctb-select ctb-slot-select" required>
                    <?php if (count($time_slots) > 1): ?>
                        <option value="">Choose a time slot</option>
                    <?php endif; ?>
                    <?php foreach ($time_slots as $slot): ?>
                        <?php $slot_label = trim(ctb_booking_widget_format_time($slot['start_time'] ?? '') . ' - ' . ctb_booking_widget_format_time($slot['end_time'] ?? ''), ' -'); ?>
                        <option
                            value="<?php echo esc_attr($slot['slot_id']); ?>"
                            data-week-days="<?php echo esc_attr($slot['week_days'] ?? ''); ?>"
                            <?php selected(count($time_slots), 1); ?>
                        >
                            <?php echo esc_html($slot_label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <small class="ctb-date-hint">Choose the start time for your private tour.</small>
            <?php else: ?>
                <div class="ctb-slot-unavailable">No time slot is currently available for this tour.</div>
            <?php endif; ?>
        </div>

        <div class="ctb-booking-summary" aria-live="polite">
            <h3>Booking summary</h3>

            <dl>
                <div>
                    <dt>Visit date</dt>
                    <dd data-city-summary="date">-</dd>
                </div>

                <div>
                    <dt>Time slot</dt>
                    <dd data-city-summary="slot">-</dd>
                </div>

                <div>
                    <dt>Travellers</dt>
                    <dd data-city-summary="travellers">1 adult</dd>
                </div>

                <div class="ctb-total-section ctb-booking-summary-total">
                    <dt>Total</dt>
                    <dd class="ctb-total-amount" data-city-summary="total">0.00 EUR</dd>
                </div>
            </dl>
        </div>
        
        <button type="submit" class="ctb-book-button" <?php disabled(empty($time_slots)); ?>>Reserve now</button>
        <p class="ctb-widget-trust-footer">Secure booking &middot; Local support</p>
    </form>
</div>
