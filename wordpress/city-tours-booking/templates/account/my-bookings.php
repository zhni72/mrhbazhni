<?php
if (!function_exists('ctb_post_booking_is_organized_reservation')) {
    function ctb_post_booking_is_organized_reservation($reservation) {
        return !empty($reservation['departure_id'])
            && (int) $reservation['departure_id'] > 0
            && !empty($reservation['pickup_id'])
            && (int) $reservation['pickup_id'] > 0;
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

if (!function_exists('ctb_post_booking_format_customer_departure')) {
    function ctb_post_booking_format_customer_departure($date) {
        if (empty($date)) {
            return 'N/A';
        }

        $timestamp = strtotime((string) $date);
        return $timestamp ? date('F j, Y', $timestamp) : 'N/A';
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

if (!function_exists('ctb_post_booking_order_reference')) {
    function ctb_post_booking_order_reference($reservation) {
        $order_id = (int) ($reservation['woocommerce_order_id'] ?? 0);
        return $order_id > 0 ? '#' . $order_id : 'N/A';
    }
}
?>

<div class="mrhba-bookings-container">
    <h2>📋 My Reservations</h2>
    
    <?php if (empty($reservations)): ?>
        <p>You have no reservations yet.</p>
        <a href="<?php echo home_url('/shop/'); ?>" class="button">🛒 Book a tour</a>
    <?php else: ?>
        <div style="overflow-x: auto;">
            <table class="mrhba-bookings-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Tour</th>
                        <th>Date</th>
                        <th>Participants</th>
                        <th>Total</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($reservations as $r): ?>
                    <?php $is_organized = ctb_post_booking_is_organized_reservation($r); ?>
                    <tr>
                        <td data-label="🆔 ID">#<?php echo esc_html($r['reservation_id']); ?></td>
                        <td data-label="🏛️ Tour">
                            <?php echo esc_html($r['tour_name']); ?>
                            <?php if ($is_organized): ?>
                                <div class="mrhba-booking-organized-details">
                                    <small><strong>Departure:</strong> <?php echo esc_html(ctb_post_booking_format_customer_departure($r['reservation_date'] ?? '')); ?></small><br>
                                    <small><strong>Pickup:</strong> <?php echo esc_html($r['pickup_label'] ?? 'N/A'); ?></small><br>
                                    <small><strong>Pickup time:</strong> <?php echo esc_html(ctb_post_booking_format_pickup_time($r['pickup_time'] ?? '')); ?></small><br>
                                    <small><strong>Travellers:</strong> <?php echo esc_html(ctb_post_booking_format_travellers($r)); ?></small><br>
                                    <small><strong>Order:</strong> <?php echo esc_html(ctb_post_booking_order_reference($r)); ?></small>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td data-label="📅 Date">
                            <?php if ($is_organized): ?>
                                <?php echo esc_html(ctb_post_booking_format_customer_departure($r['reservation_date'] ?? '')); ?>
                            <?php else: ?>
                                <?php echo date_i18n(get_option('date_format'), strtotime($r['reservation_date'])); ?>
                            <?php endif; ?>
                        </td>
                        <td data-label="👥 Participants">
                            <?php echo $is_organized ? esc_html(ctb_post_booking_format_travellers($r)) : esc_html(intval($r['adults']) + intval($r['children'])); ?>
                        </td>
                        <td data-label="💰 Total"><?php echo number_format($r['total_price'], 2); ?> <?php echo esc_html($r['currency']); ?></td>
                        <td data-label="📊 Status">
                            <span class="status-<?php echo esc_attr($r['status']); ?>">
                                <?php echo ucfirst(esc_html($r['status'])); ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
