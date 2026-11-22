<?php
/**
 * Payment verification email.
 *
 * @package MRHBAZHNI_BOOKING
 *
 * @var string $client_name
 * @var string $tour_name
 * @var string $tour_date
 * @var string $tour_time
 * @var float  $total_price
 * @var string $currency
 * @var int    $reservation_id
 * @var string $payment_method
 */

$payment_method = isset($payment_method) && $payment_method ? $payment_method : __('Bank transfer', 'mrhbazhni-booking');
$confirmation_status = isset($confirmation_status) ? $confirmation_status : __('Payment verification complete', 'mrhbazhni-booking');
?>

<p class="email-kicker"><?php esc_html_e('Payment verification', 'mrhbazhni-booking'); ?></p>
<h2><?php printf(esc_html__('Hello %s,', 'mrhbazhni-booking'), esc_html($client_name)); ?></h2>

<p><?php esc_html_e('Your payment verification is complete and your Mrhbazhni private tour booking is confirmed. Our team will contact you if any final local details are needed before the tour.', 'mrhbazhni-booking'); ?></p>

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
            <td class="meta-label"><?php esc_html_e('Tour name', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($tour_name); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Tour date', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($tour_date); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Time slot', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($tour_time); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Confirmation status', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($confirmation_status); ?></td>
        </tr>
    </table>
</div>

<div class="success">
    <h4><?php esc_html_e('Your booking is confirmed', 'mrhbazhni-booking'); ?></h4>
    <p><?php esc_html_e('The reservation is now ready for local coordination. Please keep this email available for reference.', 'mrhbazhni-booking'); ?></p>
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

<div style="text-align: center; margin: 24px 0 0;">
    <a href="<?php echo esc_url(home_url('/my-account/my-reservations/')); ?>" class="button">
        <?php esc_html_e('View my bookings', 'mrhbazhni-booking'); ?>
    </a>
</div>
