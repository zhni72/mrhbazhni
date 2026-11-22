<?php
if (!defined('ABSPATH')) exit;

$status_filter = $_GET['status'] ?? 'all';
$date_filter = $_GET['date'] ?? '';
$search_filter = $_GET['search'] ?? '';
$allowed_per_page = [25, 50, 100];
$reservations_per_page = isset($_GET['reservations_per_page']) ? intval($_GET['reservations_per_page']) : 25;
if (!in_array($reservations_per_page, $allowed_per_page, true)) {
    $reservations_per_page = 25;
}
$reservations_page = isset($_GET['reservations_page']) ? max(1, intval($_GET['reservations_page'])) : 1;
$reservations_offset = ($reservations_page - 1) * $reservations_per_page;

$filters = ['status' => $status_filter, 'date' => $date_filter, 'search' => $search_filter];
$reservations_total = CityToursReservationSaver::get_all_reservations_count($filters);
$reservations_total_pages = max(1, (int)ceil($reservations_total / $reservations_per_page));
if ($reservations_page > $reservations_total_pages) {
    $reservations_page = $reservations_total_pages;
    $reservations_offset = ($reservations_page - 1) * $reservations_per_page;
}
$reservations = CityToursReservationSaver::get_all_reservations($filters, $reservations_per_page, $reservations_offset);
$stats = CityToursReservationSaver::get_reservation_stats();

if (!function_exists('ctb_reservations_admin_payment_label')) {
    function ctb_reservations_admin_payment_label($reservation) {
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

if (!function_exists('ctb_reservations_admin_source_badge')) {
    function ctb_reservations_admin_source_badge($reservation) {
        $name = trim((string)($reservation['customer_name'] ?? ''));
        $email = trim((string)($reservation['customer_email'] ?? ''));

        if ($name === '' || stripos($name, 'checkout') !== false || $email === 'temp@example.com') {
            return '<br><small>Temporary checkout</small>';
        }

        if (empty($reservation['woocommerce_order_id'])) {
            return '<br><small>Legacy/manual</small>';
        }

        return '';
    }
}

if (!function_exists('ctb_reservations_admin_guide_display')) {
    function ctb_reservations_admin_guide_display($guide_name, $assignment_status = '') {
        if ($guide_name === '') {
            return '<span class="ctb-guide-badge ctb-guide-unassigned">Unassigned</span>';
        }

        $assignment_status = strtolower(trim((string)$assignment_status));
        if ($assignment_status === 'confirmed') {
            return '<span class="ctb-guide-badge ctb-guide-confirmed">' . esc_html($guide_name) . '<br><small>Confirmed by guide</small></span>';
        }

        return '<span class="ctb-guide-badge ctb-guide-assigned">' . esc_html($guide_name) . '<br><small>Assigned</small></span>';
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

if (!function_exists('ctb_reservations_admin_page_url')) {
    function ctb_reservations_admin_page_url($page_number, $per_page, $status_filter, $date_filter, $search_filter) {
        return add_query_arg([
            'page' => 'city-tours-reservations',
            'status' => $status_filter,
            'date' => $date_filter,
            'search' => $search_filter,
            'reservations_per_page' => $per_page,
            'reservations_page' => $page_number,
        ], admin_url('admin.php'));
    }
}

if (!function_exists('ctb_reservations_admin_render_pagination')) {
    function ctb_reservations_admin_render_pagination($current_page, $total_pages, $total_rows, $per_page, $status_filter, $date_filter, $search_filter) {
        if ($total_rows <= 0) {
            return;
        }
        ?>
        <div class="ctb-admin-pagination" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin:12px 0;">
            <span><?php echo esc_html($total_rows); ?> reservations</span>
            <span>Page <?php echo esc_html($current_page); ?> of <?php echo esc_html($total_pages); ?></span>
            <?php if ($current_page > 1): ?>
                <a class="button button-small" href="<?php echo esc_url(ctb_reservations_admin_page_url($current_page - 1, $per_page, $status_filter, $date_filter, $search_filter)); ?>">Previous</a>
            <?php endif; ?>
            <?php if ($current_page < $total_pages): ?>
                <a class="button button-small" href="<?php echo esc_url(ctb_reservations_admin_page_url($current_page + 1, $per_page, $status_filter, $date_filter, $search_filter)); ?>">Next</a>
            <?php endif; ?>
        </div>
        <?php
    }
}
?>

<div class="wrap ctb-reservations-admin">
    <h1>Reservations</h1>

    <div class="ctb-reservations-stats" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin: 20px 0;">
        <div style="background: white; padding: 15px; border-radius: 5px; text-align: center;">
            <div style="font-size: 12px; color: #666;">Total</div>
            <div style="font-size: 20px; font-weight: bold;"><?php echo esc_html($stats['total'] ?? 0); ?></div>
        </div>
        <div style="background: white; padding: 15px; border-radius: 5px; text-align: center;">
            <div style="font-size: 12px; color: #666;">Confirmed</div>
            <div style="font-size: 20px; font-weight: bold;"><?php echo esc_html($stats['confirmed'] ?? 0); ?></div>
        </div>
        <div style="background: white; padding: 15px; border-radius: 5px; text-align: center;">
            <div style="font-size: 12px; color: #666;">Pending</div>
            <div style="font-size: 20px; font-weight: bold;"><?php echo esc_html($stats['pending'] ?? 0); ?></div>
        </div>
        <div style="background: white; padding: 15px; border-radius: 5px; text-align: center;">
            <div style="font-size: 12px; color: #666;">Cancelled</div>
            <div style="font-size: 20px; font-weight: bold;"><?php echo esc_html($stats['cancelled'] ?? 0); ?></div>
        </div>
    </div>

    <div class="ctb-reservations-filter-card" style="background: white; padding: 20px; margin: 20px 0; border-radius: 5px;">
        <form method="get" class="ctb-reservations-filter-form" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px;">
            <input type="hidden" name="page" value="city-tours-reservations">
            <input type="hidden" name="reservations_page" value="1">

            <div>
                <label>Status</label>
                <select name="status" style="width: 100%;">
                    <option value="all">All</option>
                    <option value="pending" <?php selected($status_filter, 'pending'); ?>>Pending</option>
                    <option value="confirmed" <?php selected($status_filter, 'confirmed'); ?>>Confirmed</option>
                    <option value="cancelled" <?php selected($status_filter, 'cancelled'); ?>>Cancelled</option>
                </select>
            </div>

            <div>
                <label>Date</label>
                <input type="date" name="date" value="<?php echo esc_attr($date_filter); ?>" style="width: 100%;">
            </div>

            <div>
                <label>Search</label>
                <input type="text" name="search" value="<?php echo esc_attr($search_filter); ?>" placeholder="Name, email..." style="width: 100%;">
            </div>

            <div>
                <label>Rows</label>
                <select name="reservations_per_page" style="width: 100%;">
                    <?php foreach ($allowed_per_page as $option): ?>
                        <option value="<?php echo esc_attr($option); ?>" <?php selected($reservations_per_page, $option); ?>><?php echo esc_html($option); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="display: flex; align-items: end; gap: 5px;">
                <button type="submit" class="button button-primary">Filter</button>
                <a href="?page=city-tours-reservations" class="button">Reset</a>
            </div>
        </form>
    </div>

    <div class="ctb-reservations-table-card" style="background: white; padding: 20px; border-radius: 5px;">
        <?php if (empty($reservations)): ?>
            <p>No reservations found.</p>
        <?php else: ?>
            <?php ctb_reservations_admin_render_pagination($reservations_page, $reservations_total_pages, $reservations_total, $reservations_per_page, $status_filter, $date_filter, $search_filter); ?>
            <div class="ctb-reservations-table-wrap">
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
                    <?php foreach ($reservations as $res): ?>
                        <?php
                        $reservation_id = intval($res['reservation_id'] ?? 0);
                        $guide_name = '';
                        if (!empty($res['guide_first_name'])) {
                            $guide_name = trim($res['guide_first_name'] . ' ' . ($res['guide_last_name'] ?? ''));
                        }
                        $details_url = admin_url('admin.php?page=city-tours-reservation-details&reservation_id=' . $reservation_id);
                        $assign_url = $details_url . '#guide-assignment';
                        $is_organized = ctb_post_booking_is_organized_reservation($res);
                        $current_status = strtolower(trim((string) ($res['status'] ?? 'pending')));
                        if (!in_array($current_status, ['pending', 'confirmed', 'cancelled', 'completed'], true)) {
                            $current_status = 'pending';
                        }
                        ?>
                        <tr>
                            <td><strong>#<?php echo esc_html($reservation_id); ?></strong></td>
                            <td><?php echo !empty($res['woocommerce_order_id']) ? '#' . esc_html($res['woocommerce_order_id']) : 'N/A'; ?></td>
                            <td><strong><?php echo esc_html($res['customer_name'] ?? 'N/A'); ?></strong><?php echo ctb_reservations_admin_source_badge($res); ?></td>
                            <td>
                                <?php echo esc_html($res['customer_email'] ?? 'N/A'); ?><br>
                                <small><?php echo esc_html($res['customer_phone'] ?? 'N/A'); ?></small>
                            </td>
                            <td>
                                <?php echo esc_html($res['tour_name'] ?? 'N/A'); ?>
                                <?php if ($is_organized): ?>
                                    <br><small>Organized Trip</small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($is_organized): ?>
                                    <strong>Departure:</strong> <?php echo esc_html(ctb_post_booking_format_admin_departure($res['reservation_date'] ?? '')); ?><br>
                                    <small>Pickup: <?php echo esc_html($res['pickup_label'] ?? 'N/A'); ?></small><br>
                                    <small>Pickup time: <?php echo esc_html(ctb_post_booking_format_pickup_time($res['pickup_time'] ?? '')); ?></small>
                                <?php else: ?>
                                    <?php echo !empty($res['reservation_date']) ? esc_html(date('d/m/Y', strtotime($res['reservation_date']))) : 'N/A'; ?><br>
                                    <small><?php echo esc_html(trim(($res['start_time'] ?? 'N/A') . ' - ' . ($res['end_time'] ?? ''))); ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                Adults: <?php echo esc_html($res['adults'] ?? '0'); ?><br>
                                <small>Children: <?php echo esc_html($res['children'] ?? '0'); ?></small>
                                <?php if ($is_organized): ?>
                                    <br><small>Total: <?php echo esc_html($res['total_participants'] ?? ((int) ($res['adults'] ?? 0) + (int) ($res['children'] ?? 0))); ?></small>
                                <?php endif; ?>
                            </td>
                            <td><strong><?php echo esc_html($res['total_price'] ?? '0.00'); ?> <?php echo esc_html($res['currency'] ?? ''); ?></strong></td>
                            <td>
                                <span class="status-badge status-<?php echo esc_attr($res['status'] ?? ''); ?>">
                                    <?php echo esc_html($res['status'] ?? 'N/A'); ?>
                                </span>
                            </td>
                            <td><?php echo esc_html(ctb_reservations_admin_payment_label($res)); ?></td>
                            <td><?php echo ctb_reservations_admin_guide_display($guide_name, $res['guide_assignment_status'] ?? ''); ?></td>
                            <td class="ctb-reservation-actions">
                                <div class="ctb-action-group ctb-action-details">
                                    <span class="ctb-action-label">Details</span>
                                    <a href="<?php echo esc_url($details_url); ?>" class="button button-small">View</a>
                                </div>
                                <div class="ctb-action-group ctb-action-guide">
                                    <span class="ctb-action-label">Guide</span>
                                    <a href="<?php echo esc_url($assign_url); ?>" class="button button-small button-primary">
                                        <?php echo !empty($res['assignment_id']) ? 'Reassign' : 'Assign'; ?>
                                    </a>
                                </div>
                                <form method="post" class="ctb-status-form" style="margin: 6px 0 0;">
                                    <span class="ctb-action-label">Status</span>
                                    <input type="hidden" name="reservation_id" value="<?php echo esc_attr($reservation_id); ?>">
                                    <select name="new_status" style="margin-bottom: 5px; width: 100%;">
                                        <option value="pending" <?php selected($current_status, 'pending'); ?>>Pending</option>
                                        <option value="confirmed" <?php selected($current_status, 'confirmed'); ?>>Confirmed</option>
                                        <option value="cancelled" <?php selected($current_status, 'cancelled'); ?>>Cancelled</option>
                                        <option value="completed" <?php selected($current_status, 'completed'); ?>>Completed</option>
                                    </select>
                                    <button type="submit" name="update_reservation_status" class="button button-small" style="width: 100%;" onclick="return confirm('Change status for reservation #<?php echo esc_js($reservation_id); ?>?')">
                                        Save status
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php ctb_reservations_admin_render_pagination($reservations_page, $reservations_total_pages, $reservations_total, $reservations_per_page, $status_filter, $date_filter, $search_filter); ?>
        <?php endif; ?>
    </div>
</div>

<style>
.status-badge {
    padding: 4px 8px;
    border-radius: 12px;
    font-size: 0.8em;
    font-weight: bold;
    text-transform: uppercase;
    display: inline-block;
    min-width: 80px;
    text-align: center;
}

.status-pending { background: #fff3cd; color: #856404; }
.status-confirmed { background: #d4edda; color: #155724; }
.status-cancelled { background: #f8d7da; color: #721c24; }
.status-completed { background: #d1ecf1; color: #0c5460; }

.ctb-reservation-actions .button {
    margin: 2px 3px 2px 0;
}

.ctb-reservation-actions .ctb-action-group {
    margin-bottom: 6px;
}

.ctb-reservation-actions .ctb-action-label {
    display: block;
    margin: 0 0 3px;
    color: #646970;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.02em;
    text-transform: uppercase;
}

.ctb-reservation-actions .ctb-action-guide {
    border-top: 1px solid #dcdcde;
    padding-top: 8px;
}

.ctb-reservation-actions .ctb-status-form {
    border-top: 1px solid #dcdcde;
    margin-top: 8px !important;
    padding-top: 8px;
}

.ctb-reservation-actions .ctb-status-form button {
    background: #fff;
    border-color: #8c8f94;
    color: #1d2327;
}

/* City Tours Admin Premium Polish V1 - Reservations master list */
.ctb-reservations-admin {
    --ctb-admin-ivory: #f7f4ee;
    --ctb-admin-surface: #fffdf8;
    --ctb-admin-card: #ffffff;
    --ctb-admin-navy: #17324d;
    --ctb-admin-text: #24364d;
    --ctb-admin-muted: #657286;
    --ctb-admin-gold: #b78a3d;
    --ctb-admin-blue: #2271b1;
    --ctb-admin-border: rgba(23, 50, 77, 0.13);
    --ctb-admin-gold-border: rgba(183, 138, 61, 0.28);
    background: var(--ctb-admin-ivory);
    color: var(--ctb-admin-text);
    padding: 22px;
    border-radius: 18px;
}

.ctb-reservations-admin h1 {
    color: var(--ctb-admin-navy);
    font-size: 28px;
    font-weight: 700;
    letter-spacing: -0.01em;
    margin-bottom: 18px;
}

.ctb-reservations-admin .ctb-reservations-stats > div,
.ctb-reservations-admin .ctb-reservations-filter-card,
.ctb-reservations-admin .ctb-reservations-table-card {
    background: var(--ctb-admin-surface) !important;
    border: 1px solid var(--ctb-admin-gold-border);
    border-radius: 16px !important;
    box-shadow: 0 12px 28px rgba(17, 31, 51, 0.08);
}

.ctb-reservations-admin .ctb-reservations-stats > div {
    min-height: 82px;
    padding: 18px 16px !important;
    border-left: 4px solid var(--ctb-admin-gold);
}

.ctb-reservations-admin .ctb-reservations-stats > div > div:first-child {
    color: var(--ctb-admin-muted) !important;
    font-size: 11px !important;
    font-weight: 800;
    letter-spacing: 0.04em;
    text-transform: uppercase;
}

.ctb-reservations-admin .ctb-reservations-stats > div > div:last-child {
    color: var(--ctb-admin-navy);
    font-size: 26px !important;
    line-height: 1.15;
}

.ctb-reservations-admin .ctb-reservations-filter-card,
.ctb-reservations-admin .ctb-reservations-table-card {
    padding: 22px !important;
}

.ctb-reservations-admin .ctb-reservations-filter-form label {
    display: block;
    color: var(--ctb-admin-navy);
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 0.03em;
    margin-bottom: 6px;
    text-transform: uppercase;
}

.ctb-reservations-admin input[type="text"],
.ctb-reservations-admin input[type="date"],
.ctb-reservations-admin select {
    border: 1px solid rgba(23, 50, 77, 0.18);
    border-radius: 10px;
    color: var(--ctb-admin-text);
    min-height: 38px;
}

.ctb-reservations-admin input[type="text"]:focus,
.ctb-reservations-admin input[type="date"]:focus,
.ctb-reservations-admin select:focus {
    border-color: var(--ctb-admin-gold);
    box-shadow: 0 0 0 1px var(--ctb-admin-gold);
}

.ctb-reservations-admin .button,
.ctb-reservations-admin .button-small {
    border-radius: 8px;
    font-weight: 700;
}

.ctb-reservations-admin .button-primary,
.ctb-reservations-admin .ctb-action-guide .button-primary {
    background: var(--ctb-admin-navy) !important;
    border-color: var(--ctb-admin-navy) !important;
    color: #fff !important;
}

.ctb-reservations-admin .ctb-reservations-table-wrap {
    width: 100%;
    overflow-x: auto;
    border: 1px solid var(--ctb-admin-border);
    border-radius: 15px;
    background: var(--ctb-admin-card);
}

.ctb-reservations-admin .ctb-admin-booking-table {
    border: 0;
    margin-top: 0;
    min-width: 1220px;
}

.ctb-reservations-admin .ctb-admin-booking-table th {
    background: #f3efe6;
    border-bottom: 1px solid rgba(23, 50, 77, 0.12);
    color: var(--ctb-admin-navy);
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.035em;
    line-height: 1.25;
    padding: 14px 12px;
    text-transform: uppercase;
}

.ctb-reservations-admin .ctb-admin-booking-table td {
    border-bottom: 1px solid rgba(23, 50, 77, 0.08);
    color: var(--ctb-admin-text);
    font-size: 13px;
    line-height: 1.45;
    padding: 14px 12px;
    vertical-align: top;
}

.ctb-reservations-admin .ctb-admin-booking-table tbody tr:nth-child(even) td {
    background: rgba(247, 244, 238, 0.38);
}

.ctb-reservations-admin .ctb-admin-booking-table small {
    color: var(--ctb-admin-muted);
    font-size: 12px;
}

.ctb-reservations-admin .status-badge {
    border-radius: 999px;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.02em;
    line-height: 1.2;
    min-width: 92px;
    padding: 6px 10px;
}

.ctb-reservations-admin .status-pending {
    background: #fff3cd;
    color: #856404;
}

.ctb-reservations-admin .status-confirmed {
    background: #d9f0df;
    color: #155724;
}

.ctb-reservations-admin .status-cancelled {
    background: #f5d8dc;
    color: #721c24;
}

.ctb-reservations-admin .status-completed {
    background: #d9eef2;
    color: #0c5460;
}

.ctb-reservations-admin .ctb-guide-badge {
    border-radius: 12px;
    display: inline-block;
    font-size: 12px;
    font-weight: 800;
    line-height: 1.25;
    padding: 7px 9px;
}

.ctb-reservations-admin .ctb-guide-badge small {
    color: inherit;
    display: inline-block;
    font-size: 10px;
    font-weight: 700;
    margin-top: 3px;
    opacity: 0.82;
    text-transform: uppercase;
}

.ctb-reservations-admin .ctb-guide-assigned,
.ctb-reservations-admin .ctb-guide-confirmed {
    background: #d9f0df;
    color: #155724;
}

.ctb-reservations-admin .ctb-guide-confirmed {
    border: 1px solid rgba(21, 87, 36, 0.22);
}

.ctb-reservations-admin .ctb-guide-unassigned {
    background: #fff3cd;
    color: #856404;
}

.ctb-reservations-admin .ctb-reservation-actions {
    min-width: 178px;
}

.ctb-reservations-admin .ctb-action-group,
.ctb-reservations-admin .ctb-status-form {
    background: rgba(247, 244, 238, 0.58);
    border: 1px solid rgba(23, 50, 77, 0.09);
    border-radius: 10px;
    margin: 0 0 8px !important;
    padding: 9px;
}

.ctb-reservations-admin .ctb-reservation-actions .ctb-action-guide,
.ctb-reservations-admin .ctb-reservation-actions .ctb-status-form {
    border-top: 0;
    padding-top: 9px;
}

.ctb-reservations-admin .ctb-action-label {
    color: var(--ctb-admin-muted);
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.055em;
}

.ctb-reservations-admin .ctb-status-form select {
    margin: 0 0 7px !important;
    width: 100% !important;
}

.ctb-reservations-admin .ctb-status-form button {
    border-color: rgba(23, 50, 77, 0.28);
    color: var(--ctb-admin-navy);
}

.ctb-reservations-admin .ctb-admin-pagination {
    align-items: center;
    background: rgba(247, 244, 238, 0.72);
    border: 1px solid rgba(23, 50, 77, 0.09);
    border-radius: 12px;
    color: var(--ctb-admin-text);
    display: flex;
    gap: 10px;
    justify-content: flex-start;
    margin: 12px 0 !important;
    padding: 10px 12px;
}

@media (max-width: 782px) {
    .ctb-reservations-admin {
        padding: 14px;
    }

    .ctb-reservations-admin .ctb-reservations-filter-form {
        grid-template-columns: 1fr !important;
    }

    .ctb-reservations-admin .ctb-admin-booking-table {
        min-width: 1120px;
    }

    .ctb-reservations-admin .ctb-reservations-table-card,
    .ctb-reservations-admin .ctb-reservations-filter-card {
        padding: 14px !important;
    }
}
</style>
