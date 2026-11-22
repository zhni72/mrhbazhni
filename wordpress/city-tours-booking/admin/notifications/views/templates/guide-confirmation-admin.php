<?php
/**
 * Admin email sent when a guide confirms availability.
 *
 * @package MRHBAZHNI_BOOKING
 *
 * @var int    $reservation_id
 * @var string $woocommerce_order_id
 * @var string $tour_name
 * @var string $tour_date
 * @var string $tour_time
 * @var string $client_name
 * @var string $client_email
 * @var string $client_phone
 * @var int    $adults
 * @var int    $children
 * @var string $booking_status
 * @var string $guide_name
 * @var string $guide_email
 * @var string $guide_phone
 */

$admin_reservation_url = admin_url('admin.php?page=city-tours-reservation-details&reservation_id=' . intval($reservation_id));
$woocommerce_order_display = !empty($woocommerce_order_id) ? '#' . $woocommerce_order_id : __('N/A', 'mrhbazhni-booking');
$booking_status_display = !empty($booking_status) ? ucfirst(str_replace('_', ' ', $booking_status)) : __('N/A', 'mrhbazhni-booking');
?>

<p class="email-kicker"><?php esc_html_e('Guide confirmation', 'mrhbazhni-booking'); ?></p>
<h2><?php esc_html_e('Guide availability confirmed', 'mrhbazhni-booking'); ?></h2>

<div class="success">
    <p style="margin: 0;"><?php esc_html_e('The assigned guide has confirmed availability for this private tour booking.', 'mrhbazhni-booking'); ?></p>
</div>

<div class="tour-details">
    <h3><?php esc_html_e('Reservation details', 'mrhbazhni-booking'); ?></h3>
    <table class="meta-table" role="presentation" cellspacing="0" cellpadding="0">
        <tr>
            <td class="meta-label"><?php esc_html_e('Reservation ID', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value">#<?php echo esc_html($reservation_id); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Woo Order', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($woocommerce_order_display); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Guide name', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($guide_name ?: __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Guide email', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($guide_email ?: __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Guide phone', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($guide_phone ?: __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Customer name', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($client_name ?: __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Tour name', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($tour_name ?: __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Tour date', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($tour_date ?: __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Time slot', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($tour_time ?: __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Adults', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html(isset($adults) ? intval($adults) : 0); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Children', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html(isset($children) ? intval($children) : 0); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Booking status', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($booking_status_display); ?></td>
        </tr>
    </table>
</div>

<div style="text-align: center; margin: 24px 0 0;">
    <a href="<?php echo esc_url($admin_reservation_url); ?>" class="button">
        <?php esc_html_e('View reservation', 'mrhbazhni-booking'); ?>
    </a>
</div>
