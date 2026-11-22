<?php
/**
 * Admin booking alert email.
 *
 * @package MRHBAZHNI_BOOKING
 *
 * @var int    $reservation_id
 * @var string $tour_name
 * @var string $tour_date
 * @var string $tour_time
 * @var string $client_name
 * @var string $client_email
 * @var string $client_phone
 * @var string $participants
 * @var float  $total_price
 * @var string $currency
 * @var string $payment_method
 * @var string $alert_message
 * @var string $alert_type
 */

$alert_type = isset($alert_type) ? $alert_type : 'info';
$alert_message = isset($alert_message) ? $alert_message : __('A new private tour booking requires review.', 'mrhbazhni-booking');
$participants_text = isset($participants) ? (string) $participants : '';
$adults_count = isset($adults) ? intval($adults) : null;
$children_count = isset($children) ? intval($children) : null;

if (null === $adults_count && preg_match('/(\d+)\s+adult/i', $participants_text, $adult_match)) {
    $adults_count = intval($adult_match[1]);
}

if (null === $children_count && preg_match('/(\d+)\s+child/i', $participants_text, $child_match)) {
    $children_count = intval($child_match[1]);
}

$adults_display = null === $adults_count ? $participants_text : $adults_count;
$children_display = null === $children_count ? 0 : $children_count;
$payment_method = isset($payment_method) && $payment_method ? $payment_method : __('Payment verification pending', 'mrhbazhni-booking');
?>

<p class="email-kicker"><?php esc_html_e('Admin alert', 'mrhbazhni-booking'); ?></p>
<h2><?php esc_html_e('New private tour booking', 'mrhbazhni-booking'); ?></h2>

<div class="<?php echo 'critical' === $alert_type ? 'alert' : 'info-box'; ?>">
    <p style="margin: 0;"><?php echo esc_html($alert_message); ?></p>
</div>

<div class="tour-details">
    <h3><?php esc_html_e('Booking details', 'mrhbazhni-booking'); ?></h3>
    <table class="meta-table" role="presentation" cellspacing="0" cellpadding="0">
        <tr>
            <td class="meta-label"><?php esc_html_e('Reservation ID', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value">#<?php echo esc_html($reservation_id); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Customer name', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($client_name ?? __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Customer email', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($client_email ?? __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <?php if (!empty($client_phone)): ?>
            <tr>
                <td class="meta-label"><?php esc_html_e('Customer phone', 'mrhbazhni-booking'); ?></td>
                <td class="meta-value"><?php echo esc_html($client_phone); ?></td>
            </tr>
        <?php endif; ?>
        <tr>
            <td class="meta-label"><?php esc_html_e('Tour name', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($tour_name ?? __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Tour date', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($tour_date ?? __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Time slot', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($tour_time ?? __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Adults', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($adults_display); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Children', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($children_display); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Total', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($total_price ?? '0.00') . ' ' . esc_html($currency ?? 'EUR'); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Payment method/status', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($payment_method); ?></td>
        </tr>
    </table>
</div>

<div class="warning">
    <h4><?php esc_html_e('Recommended action', 'mrhbazhni-booking'); ?></h4>
    <p><?php esc_html_e('Review the booking, confirm payment status, and contact the customer if local support or meeting details need clarification.', 'mrhbazhni-booking'); ?></p>
</div>

<div style="text-align: center; margin: 24px 0 0;">
    <a href="<?php echo esc_url(admin_url('admin.php?page=city-tours-reservation-details&reservation_id=' . $reservation_id)); ?>" class="button">
        <?php esc_html_e('View reservation', 'mrhbazhni-booking'); ?>
    </a>
    <a href="<?php echo esc_url(admin_url('admin.php?page=city-tours-dashboard')); ?>" class="button button-secondary">
        <?php esc_html_e('Open dashboard', 'mrhbazhni-booking'); ?>
    </a>
</div>

<p style="color: #647086; font-size: 12px; margin-top: 24px;">
    <strong><?php esc_html_e('Timestamp:', 'mrhbazhni-booking'); ?></strong> <?php echo esc_html(current_time('Y-m-d H:i:s')); ?><br>
    <strong><?php esc_html_e('System:', 'mrhbazhni-booking'); ?></strong> <?php esc_html_e('Mrhbazhni booking platform', 'mrhbazhni-booking'); ?>
</p>
