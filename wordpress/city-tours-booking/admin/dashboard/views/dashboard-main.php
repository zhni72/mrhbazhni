<?php
if (!defined('ABSPATH')) exit;


// Inclure les classes avec les bons chemins
require_once plugin_dir_path(__FILE__) . '../class-dashboard-stats.php';
require_once plugin_dir_path(__FILE__) . '../../class-admin-manager.php';

// Instancier la classe pour que le constructeur soit appelé
$dashboard_stats = new CityToursDashboardStats();

// Récupérer les données (méthodes statiques - fonctionnement inchangé)
$today_reservations = CityToursDashboardStats::get_today_reservations();
$today_stats = CityToursDashboardStats::get_today_stats();
$today_assignments = CityToursDashboardStats::get_guide_assignments_today();
$active_guides_count = CityToursDashboardStats::get_active_guides_count();
$pending_payment_count = CityToursDashboardStats::get_pending_payment_verification_count();
$assignment_scope = isset($_GET['assignment_scope']) ? sanitize_key($_GET['assignment_scope']) : 'today';
$allowed_assignment_scopes = ['today', 'next_7_days', 'all', 'all_reservations', 'incomplete'];
if (!in_array($assignment_scope, $allowed_assignment_scopes, true)) {
    $assignment_scope = 'today';
}
$allowed_per_page = [25, 50, 100];
$booking_per_page = isset($_GET['booking_per_page']) ? intval($_GET['booking_per_page']) : 25;
if (!in_array($booking_per_page, $allowed_per_page, true)) {
    $booking_per_page = 25;
}
$booking_page = isset($_GET['booking_page']) ? max(1, intval($_GET['booking_page'])) : 1;
$booking_offset = ($booking_page - 1) * $booking_per_page;
$assignment_scope_labels = [
    'today' => "Unassigned today",
    'next_7_days' => 'Unassigned next 7 days',
    'all' => 'All unassigned',
    'all_reservations' => 'All reservations',
    'incomplete' => 'Incomplete checkout',
];
$booking_total_rows = CityToursDashboardStats::get_admin_booking_count($assignment_scope);
$booking_total_pages = max(1, (int)ceil($booking_total_rows / $booking_per_page));
if ($booking_page > $booking_total_pages) {
    $booking_page = $booking_total_pages;
    $booking_offset = ($booking_page - 1) * $booking_per_page;
}
$booking_table_rows = CityToursDashboardStats::get_admin_booking_rows($assignment_scope, $booking_per_page, $booking_offset);
$today_unassigned_count = count(CityToursDashboardStats::get_unassigned_reservations_today());
$next_7_days_count = CityToursDashboardStats::get_admin_booking_count('next_7_days');

if (!function_exists('ctb_admin_clean_customer_name')) {
    function ctb_admin_clean_customer_name($reservation) {
        $name = trim((string)($reservation['customer_name'] ?? ''));
        $email = trim((string)($reservation['customer_email'] ?? ''));

        if ($name === '' || stripos($name, 'checkout') !== false || $email === 'temp@example.com') {
            return 'Incomplete checkout';
        }

        return $name;
    }
}

if (!function_exists('ctb_admin_format_amount')) {
    function ctb_admin_format_amount($reservation) {
        $amount = isset($reservation['total_price']) && is_numeric($reservation['total_price'])
            ? number_format((float)$reservation['total_price'], 2, '.', ',')
            : '0.00';
        $currency = trim((string)($reservation['currency'] ?? ''));

        return trim($amount . ' ' . $currency);
    }
}

if (!function_exists('ctb_admin_status_badge')) {
    function ctb_admin_status_badge($status) {
        $status = strtolower(trim((string)$status));
        $label = $status !== '' ? ucfirst(str_replace('_', ' ', $status)) : 'N/A';
        $class = $status !== '' ? sanitize_html_class($status) : 'unknown';

        return '<span class="ctb-admin-badge ctb-admin-status-' . esc_attr($class) . '">' . esc_html($label) . '</span>';
    }
}

if (!function_exists('ctb_admin_guide_badge')) {
    function ctb_admin_guide_badge($guide_name, $assignment_status = '') {
        if ($guide_name !== '') {
            $assignment_status = strtolower(trim((string)$assignment_status));
            $status_class = $assignment_status === 'confirmed' ? 'ctb-admin-guide-confirmed' : 'ctb-admin-guide-assigned';
            $label = $assignment_status === 'confirmed'
                ? sprintf(__('%s - Confirmed by guide', 'mrhbazhni-booking'), $guide_name)
                : sprintf(__('%s - Assigned', 'mrhbazhni-booking'), $guide_name);

            return '<span class="ctb-admin-badge ' . esc_attr($status_class) . '">' . esc_html($label) . '</span>';
        }

        return '<span class="ctb-admin-badge ctb-admin-guide-unassigned">Unassigned</span>';
    }
}

if (!function_exists('ctb_admin_payment_label')) {
    function ctb_admin_payment_label($reservation) {
        $payment_status = strtolower(trim((string)($reservation['payment_status'] ?? '')));
        $payment_method = strtolower(trim((string)($reservation['payment_method'] ?? '')));

        if (in_array($payment_status, ['paid', 'completed', 'confirmed'], true)) {
            return 'Paid';
        }

        if (in_array($payment_method, ['bacs', 'bank transfer', 'bank_transfer'], true)) {
            return 'Bank transfer';
        }

        if (!empty($reservation['woocommerce_order_id'])) {
            return 'Pending verification';
        }

        if ($payment_status !== '' && $payment_status !== 'n/a') {
            return ucfirst(str_replace('_', ' ', $payment_status));
        }

        return 'N/A';
    }
}

if (!function_exists('ctb_admin_booking_source_badge')) {
    function ctb_admin_booking_source_badge($reservation) {
        $name = trim((string)($reservation['customer_name'] ?? ''));
        $email = trim((string)($reservation['customer_email'] ?? ''));

        if ($name === '' || stripos($name, 'checkout') !== false || $email === 'temp@example.com') {
            return '<br><small class="ctb-admin-muted">Temporary checkout</small>';
        }

        if (empty($reservation['woocommerce_order_id'])) {
            return '<br><small class="ctb-admin-muted">Legacy/manual</small>';
        }

        return '';
    }
}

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

if (!function_exists('ctb_admin_render_pagination')) {
    function ctb_admin_render_pagination($current_page, $total_pages, $total_rows, $per_page, $scope) {
        if ($total_rows <= 0) {
            return;
        }

        $base_args = [
            'page' => 'city-tours-dashboard',
            'assignment_scope' => $scope,
            'booking_per_page' => $per_page,
        ];
        ?>
        <div class="ctb-admin-pagination">
            <span><?php echo esc_html($total_rows); ?> reservations</span>
            <span>Page <?php echo esc_html($current_page); ?> of <?php echo esc_html($total_pages); ?></span>
            <?php if ($current_page > 1): ?>
                <a class="button button-small" href="<?php echo esc_url(add_query_arg($base_args + ['booking_page' => $current_page - 1], admin_url('admin.php'))); ?>">Previous</a>
            <?php endif; ?>
            <?php if ($current_page < $total_pages): ?>
                <a class="button button-small" href="<?php echo esc_url(add_query_arg($base_args + ['booking_page' => $current_page + 1], admin_url('admin.php'))); ?>">Next</a>
            <?php endif; ?>
        </div>
        <?php
    }
}

if (!function_exists('ctb_render_admin_booking_table')) {
    function ctb_render_admin_booking_table($reservations, $empty_message = 'No reservations found.') {
        if (empty($reservations)) {
            echo '<div class="notice notice-info"><p>' . esc_html($empty_message) . '</p></div>';
            return;
        }
        ?>
        <div class="ctb-admin-table-wrap">
        <table class="wp-list-table widefat fixed striped ctb-admin-booking-table">
            <thead>
                <tr>
                    <th>Reservation ID</th>
                    <th>Woo Order</th>
                    <th>Customer</th>
                    <th>Contact</th>
                    <th>Tour</th>
                    <th>Date & Time</th>
                    <th>Participants</th>
                    <th>Amount</th>
                    <th>Booking Status</th>
                    <th>Payment</th>
                    <th>Guide</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($reservations as $reservation): ?>
                    <?php
                    $reservation_id = intval($reservation['reservation_id'] ?? 0);
                    $guide_name = '';
                    if (!empty($reservation['guide_first_name'])) {
                        $guide_name = trim($reservation['guide_first_name'] . ' ' . ($reservation['guide_last_name'] ?? ''));
                    }
                    $customer_name = ctb_admin_clean_customer_name($reservation);
                    $details_url = admin_url('admin.php?page=city-tours-reservation-details&reservation_id=' . $reservation_id);
                    $assign_url = $details_url . '#guide-assignment';
                    $is_organized = ctb_post_booking_is_organized_reservation($reservation);
                    ?>
                    <tr>
                        <td><strong>#<?php echo esc_html($reservation_id); ?></strong></td>
                        <td><?php echo !empty($reservation['woocommerce_order_id']) ? '#' . esc_html($reservation['woocommerce_order_id']) : '—'; ?></td>
                        <td><?php echo esc_html($customer_name); ?><?php echo ctb_admin_booking_source_badge($reservation); ?></td>
                        <td>
                            <?php echo esc_html($reservation['customer_email'] ?? 'N/A'); ?><br>
                            <small><?php echo esc_html($reservation['customer_phone'] ?? 'N/A'); ?></small>
                        </td>
                        <td>
                            <?php echo esc_html($reservation['tour_name'] ?? 'N/A'); ?>
                            <?php if ($is_organized): ?>
                                <br><small class="ctb-admin-muted">Organized Trip</small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($is_organized): ?>
                                <strong>Departure:</strong> <?php echo esc_html(ctb_post_booking_format_admin_departure($reservation['reservation_date'] ?? '')); ?><br>
                                <small>Pickup: <?php echo esc_html($reservation['pickup_label'] ?? 'N/A'); ?></small><br>
                                <small>Pickup time: <?php echo esc_html(ctb_post_booking_format_pickup_time($reservation['pickup_time'] ?? '')); ?></small>
                            <?php else: ?>
                                <?php echo !empty($reservation['reservation_date']) ? esc_html(date('d/m/Y', strtotime($reservation['reservation_date']))) : 'N/A'; ?><br>
                                <small><?php echo esc_html(trim(($reservation['start_time'] ?? 'N/A') . ' - ' . ($reservation['end_time'] ?? ''))); ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            Adults: <?php echo esc_html($reservation['adults'] ?? '0'); ?><br>
                            <small>Children: <?php echo esc_html($reservation['children'] ?? '0'); ?></small>
                            <?php if ($is_organized): ?>
                                <br><small>Total: <?php echo esc_html($reservation['total_participants'] ?? ((int) ($reservation['adults'] ?? 0) + (int) ($reservation['children'] ?? 0))); ?></small>
                            <?php endif; ?>
                        </td>
                        <td><strong><?php echo esc_html(ctb_admin_format_amount($reservation)); ?></strong></td>
                        <td><?php echo ctb_admin_status_badge($reservation['status'] ?? ''); ?></td>
                        <td><?php echo esc_html(ctb_admin_payment_label($reservation)); ?></td>
                        <td><?php echo ctb_admin_guide_badge($guide_name, $reservation['guide_assignment_status'] ?? ''); ?></td>
                        <td class="ctb-admin-actions">
                            <a href="<?php echo esc_url($details_url); ?>" class="button button-small ctb-button-secondary">View</a>
                            <a href="<?php echo esc_url($assign_url); ?>" class="button button-small button-primary ctb-button-primary">
                                <?php echo $guide_name !== '' ? 'Reassign' : 'Assign'; ?>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php
    }
}
?>

<div class="wrap city-tours-dashboard">
    <h1>City Tours Booking Operations</h1>

    <!-- STATISTIQUES RAPIDES -->
    <div class="city-tours-stats-grid">
        <div class="stat-card">
            <div class="stat-icon"></div>
            <div class="stat-content">
                <h3>Reservations today</h3>
                <span class="stat-number"><?php echo $today_stats['today_total']; ?></span>
                <div class="stat-details">
                    <span class="stat-confirmed"><?php echo $today_stats['today_confirmed']; ?></span>
                    <span class="stat-pending"><?php echo $today_stats['today_pending']; ?></span>
                </div>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon"></div>
            <div class="stat-content">
                <h3>Revenue today</h3>
                <span class="stat-number"><?php echo number_format($today_stats['today_revenue'], 2); ?> <?php echo isset($today_reservations[0]['currency']) ? $today_reservations[0]['currency'] : 'MAD'; ?></span>
                <div class="stat-details">Today</div>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon"></div>
            <div class="stat-content">
                <h3>Active guides</h3>
                <span class="stat-number"><?php echo esc_html($active_guides_count); ?></span>
                <div class="stat-details">Available guide pool</div>
            </div>
        </div>
        
        <div class="stat-card">
            <div class="stat-icon"></div>
            <div class="stat-content">
                <h3>Unassigned</h3>
                <span class="stat-number"><?php echo $today_unassigned_count; ?></span>
                <div class="stat-details">Today without guide</div>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon"></div>
            <div class="stat-content">
                <h3>Next 7 days</h3>
                <span class="stat-number"><?php echo esc_html($next_7_days_count); ?></span>
                <div class="stat-details">Unassigned reservations</div>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon"></div>
            <div class="stat-content">
                <h3>Pending payment</h3>
                <span class="stat-number"><?php echo esc_html($pending_payment_count); ?></span>
                <div class="stat-details">Needs verification</div>
            </div>
        </div>
    </div>

    <div class="dashboard-section ctb-booking-operations">
        <h2>Booking operations - <?php echo esc_html($assignment_scope_labels[$assignment_scope]); ?> (<?php echo esc_html($booking_total_rows); ?>)</h2>
        <div class="ctb-admin-filterbar">
            <p>
                <a class="button <?php echo $assignment_scope === 'today' ? 'button-primary' : ''; ?>" href="<?php echo esc_url(add_query_arg(['page' => 'city-tours-dashboard', 'assignment_scope' => 'today', 'booking_per_page' => $booking_per_page, 'booking_page' => 1], admin_url('admin.php'))); ?>">Today</a>
                <a class="button <?php echo $assignment_scope === 'next_7_days' ? 'button-primary' : ''; ?>" href="<?php echo esc_url(add_query_arg(['page' => 'city-tours-dashboard', 'assignment_scope' => 'next_7_days', 'booking_per_page' => $booking_per_page, 'booking_page' => 1], admin_url('admin.php'))); ?>">Next 7 days</a>
                <a class="button <?php echo $assignment_scope === 'all' ? 'button-primary' : ''; ?>" href="<?php echo esc_url(add_query_arg(['page' => 'city-tours-dashboard', 'assignment_scope' => 'all', 'booking_per_page' => $booking_per_page, 'booking_page' => 1], admin_url('admin.php'))); ?>">All unassigned</a>
                <a class="button <?php echo $assignment_scope === 'all_reservations' ? 'button-primary' : ''; ?>" href="<?php echo esc_url(add_query_arg(['page' => 'city-tours-dashboard', 'assignment_scope' => 'all_reservations', 'booking_per_page' => $booking_per_page, 'booking_page' => 1], admin_url('admin.php'))); ?>">All reservations</a>
                <a class="button <?php echo $assignment_scope === 'incomplete' ? 'button-primary' : ''; ?>" href="<?php echo esc_url(add_query_arg(['page' => 'city-tours-dashboard', 'assignment_scope' => 'incomplete', 'booking_per_page' => $booking_per_page, 'booking_page' => 1], admin_url('admin.php'))); ?>">Incomplete checkout</a>
            </p>
            <form method="get">
                <input type="hidden" name="page" value="city-tours-dashboard">
                <input type="hidden" name="assignment_scope" value="<?php echo esc_attr($assignment_scope); ?>">
                <input type="hidden" name="booking_page" value="1">
                <label for="booking_per_page">Rows</label>
                <select id="booking_per_page" name="booking_per_page" onchange="this.form.submit()">
                    <?php foreach ($allowed_per_page as $option): ?>
                        <option value="<?php echo esc_attr($option); ?>" <?php selected($booking_per_page, $option); ?>><?php echo esc_html($option); ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
        <?php ctb_admin_render_pagination($booking_page, $booking_total_pages, $booking_total_rows, $booking_per_page, $assignment_scope); ?>
        <?php ctb_render_admin_booking_table($booking_table_rows, 'No reservations found for this filter.'); ?>
        <?php ctb_admin_render_pagination($booking_page, $booking_total_pages, $booking_total_rows, $booking_per_page, $assignment_scope); ?>
    </div>


    <div class="dashboard-section">
        <h2>Today guide assignments (<?php echo count($today_assignments); ?>)</h2>
        
        <?php if (empty($today_assignments)): ?>
            <div class="notice notice-info">
                <p>No guide assignments scheduled for today.</p>
            </div>
        <?php else: ?>
            <div class="guides-assignments-grid">
                <?php foreach ($today_assignments as $assignment): ?>
                    <div class="assignment-card">
                        <div class="guide-info">
                            <h4><?php echo esc_html($assignment['first_name'] . ' ' . $assignment['last_name']); ?></h4>
                            <p><?php echo esc_html($assignment['phone'] ?? 'N/A'); ?></p>
                        </div>
                        <div class="assignment-details">
                            <p><strong>Tour:</strong> <?php echo esc_html($assignment['tour_name']); ?></p>
                            <p><strong>Customer:</strong> <?php echo esc_html(ctb_admin_clean_customer_name($assignment)); ?></p>
                            <p><strong>Time:</strong> <?php echo esc_html($assignment['start_time'] . ' - ' . $assignment['end_time']); ?></p>
                            <p><strong>Status:</strong> 
                                <?php echo ctb_admin_status_badge($assignment['status'] ?? ''); ?>
                            </p>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
function quickAssignGuide(reservationId) {
    if (confirm('Assigner un guide à cette réservation ?')) {
        window.location.href = `?page=city-tours-reservation-details&reservation_id=${reservationId}#guide-assignment`;
    }
}
</script>
