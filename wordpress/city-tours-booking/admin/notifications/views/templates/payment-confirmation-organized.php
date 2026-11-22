<?php
/**
 * Payment verification email for Organized Trips.
 *
 * @package MRHBAZHNI_BOOKING
 */

$payment_method = isset($payment_method) && $payment_method ? $payment_method : __('Bank transfer', 'mrhbazhni-booking');
$confirmation_status = isset($confirmation_status) ? $confirmation_status : __('Payment verification complete', 'mrhbazhni-booking');
?>

<p class="email-kicker"><?php esc_html_e('Payment verification', 'mrhbazhni-booking'); ?></p>
<h2><?php printf(esc_html__('Hello %s,', 'mrhbazhni-booking'), esc_html($client_name)); ?></h2>

<p><?php esc_html_e('Your payment verification is complete and your Mrhbazhni booking is confirmed. Our team will contact you if any final local detail is needed before departure.', 'mrhbazhni-booking'); ?></p>

<div class="tour-details">
    <h3><?php esc_html_e('Booking payment summary', 'mrhbazhni-booking'); ?></h3>
    <table class="meta-table" role="presentation" cellspacing="0" cellpadding="0">
        <tr>
            <td class="meta-label"><?php esc_html_e('Reservation ID', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value">#<?php echo esc_html($reservation_id); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Amount', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($total_price) . ' ' . esc_html($currency); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Payment method', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($payment_method); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Experience name', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($tour_name); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Departure date', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($departure_date); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Pickup point', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($pickup_label); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Pickup time', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($pickup_time); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Confirmation status', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($confirmation_status); ?></td>
        </tr>
    </table>
</div>

<div class="success">
    <h4><?php esc_html_e('Your booking is confirmed', 'mrhbazhni-booking'); ?></h4>
    <p><?php esc_html_e('The reservation is ready for local coordination. Please keep this email available for reference.', 'mrhbazhni-booking'); ?></p>
</div>

<div class="info-box">
    <h4><?php esc_html_e('Need assistance?', 'mrhbazhni-booking'); ?></h4>
    <p><?php esc_html_e('If you have any questions about your booking or payment verification, our local support team is here to help.', 'mrhbazhni-booking'); ?></p>
    <p>
        <?php esc_html_e('Email:', 'mrhbazhni-booking'); ?>
        <a href="mailto:contact@mrhbazhni.com">contact@mrhbazhni.com</a><br>
        <?php esc_html_e('Phone:', 'mrhbazhni-booking'); ?>
        <?php echo esc_html(apply_filters('mrhba_contact_phone', '+212 664 906 790')); ?>
    </p>
</div>

<p><?php esc_html_e('Thank you for trusting Mrhbazhni with your Morocco experience.', 'mrhbazhni-booking'); ?></p>

<p>
    <?php esc_html_e('Best regards,', 'mrhbazhni-booking'); ?><br>
    <strong><?php esc_html_e('The Mrhbazhni Team', 'mrhbazhni-booking'); ?></strong>
</p>
