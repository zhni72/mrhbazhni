<?php
/**
 * Customer booking confirmation email for Organized Trips.
 *
 * @package MRHBAZHNI_BOOKING
 */

$payment_status = isset($payment_status) ? $payment_status : __('Pending payment verification', 'mrhbazhni-booking');
$children_display = isset($children) ? intval($children) : 0;
?>

<p class="email-kicker"><?php esc_html_e('Booking confirmation', 'mrhbazhni-booking'); ?></p>
<h2><?php printf(esc_html__('Hello %s,', 'mrhbazhni-booking'), esc_html($client_name)); ?></h2>

<p><?php esc_html_e('Thank you for choosing Mrhbazhni. We have received your organized experience booking and our local team will follow up if any detail needs confirmation.', 'mrhbazhni-booking'); ?></p>

<div class="tour-details">
    <h3><?php esc_html_e('Your Morocco experience', 'mrhbazhni-booking'); ?></h3>
    <table class="meta-table" role="presentation" cellspacing="0" cellpadding="0">
        <tr>
            <td class="meta-label"><?php esc_html_e('Reservation ID', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value">#<?php echo esc_html($reservation_id); ?></td>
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
            <td class="meta-label"><?php esc_html_e('Adults', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($adults); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Children', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($children_display); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Total', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($total_price) . ' ' . esc_html($currency); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Next step', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($payment_status); ?></td>
        </tr>
    </table>
</div>

<div class="info-box">
    <h4><?php esc_html_e('Local support', 'mrhbazhni-booking'); ?></h4>
    <p><?php esc_html_e('Please keep this confirmation available on your phone. If a local detail needs adjustment, our support team will contact you before departure.', 'mrhbazhni-booking'); ?></p>
</div>

<p><?php esc_html_e('We look forward to welcoming you in Morocco.', 'mrhbazhni-booking'); ?></p>

<p>
    <?php esc_html_e('Warm regards,', 'mrhbazhni-booking'); ?><br>
    <strong><?php esc_html_e('The Mrhbazhni Team', 'mrhbazhni-booking'); ?></strong>
</p>

<div style="text-align: center; margin: 24px 0 0;">
    <a href="<?php echo esc_url(home_url('/contact')); ?>" class="button">
        <?php esc_html_e('Contact local support', 'mrhbazhni-booking'); ?>
    </a>
</div>
