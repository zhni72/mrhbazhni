<?php
/**
 * Customer tour reminder email.
 *
 * @package MRHBAZHNI_BOOKING
 *
 * @var int    $reservation_id
 * @var int    $woocommerce_order_id
 * @var string $client_name
 * @var string $tour_name
 * @var string $tour_date
 * @var string $tour_time
 * @var int    $adults
 * @var int    $children
 * @var string $meeting_point
 * @var string $guide_name
 * @var string $support_email
 * @var string $support_phone
 */

$support_email = isset($support_email) && $support_email ? $support_email : 'contact@mrhbazhni.com';
$support_phone = isset($support_phone) && $support_phone ? $support_phone : '+212 664 906 790';
$meeting_point = isset($meeting_point) && $meeting_point ? $meeting_point : __('Confirmed meeting point will be shared by our local team.', 'mrhbazhni-booking');
$guide_name = isset($guide_name) ? trim((string) $guide_name) : '';
?>

<p class="email-kicker"><?php esc_html_e('Tour reminder', 'mrhbazhni-booking'); ?></p>
<h2><?php printf(esc_html__('Hello %s,', 'mrhbazhni-booking'), esc_html($client_name)); ?></h2>

<p><?php esc_html_e('Your booking is confirmed and your Mrhbazhni private tour is coming soon. Please keep this reminder available on your phone on the tour day.', 'mrhbazhni-booking'); ?></p>

<div class="tour-details">
    <h3><?php esc_html_e('Tomorrow\'s tour details', 'mrhbazhni-booking'); ?></h3>
    <table class="meta-table" role="presentation" cellspacing="0" cellpadding="0">
        <tr>
            <td class="meta-label"><?php esc_html_e('Reservation ID', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value">#<?php echo esc_html($reservation_id); ?></td>
        </tr>
        <?php if (!empty($woocommerce_order_id)) : ?>
            <tr>
                <td class="meta-label"><?php esc_html_e('Woo order', 'mrhbazhni-booking'); ?></td>
                <td class="meta-value">#<?php echo esc_html($woocommerce_order_id); ?></td>
            </tr>
        <?php endif; ?>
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
            <td class="meta-label"><?php esc_html_e('Adults', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($adults); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Children', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($children); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Meeting point', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($meeting_point); ?></td>
        </tr>
        <?php if ($guide_name !== '') : ?>
            <tr>
                <td class="meta-label"><?php esc_html_e('Guide', 'mrhbazhni-booking'); ?></td>
                <td class="meta-value"><?php echo esc_html($guide_name); ?></td>
            </tr>
        <?php endif; ?>
    </table>
</div>

<div class="info-box">
    <h4><?php esc_html_e('Arrival note', 'mrhbazhni-booking'); ?></h4>
    <p><?php esc_html_e('Please arrive 10-15 minutes before the scheduled start time so your guide can welcome you comfortably.', 'mrhbazhni-booking'); ?></p>
</div>

<div class="success">
    <h4><?php esc_html_e('Need help before the tour?', 'mrhbazhni-booking'); ?></h4>
    <p><?php esc_html_e('Our local support team is available if you need to confirm meeting details or update your arrival plan.', 'mrhbazhni-booking'); ?></p>
    <p>
        <?php esc_html_e('Email:', 'mrhbazhni-booking'); ?>
        <a href="mailto:<?php echo esc_attr($support_email); ?>"><?php echo esc_html($support_email); ?></a><br>
        <?php esc_html_e('Phone:', 'mrhbazhni-booking'); ?>
        <?php echo esc_html($support_phone); ?>
    </p>
</div>

<p><?php esc_html_e('We look forward to welcoming you in Morocco.', 'mrhbazhni-booking'); ?></p>

<p>
    <?php esc_html_e('Warm regards,', 'mrhbazhni-booking'); ?><br>
    <strong><?php esc_html_e('The Mrhbazhni Team', 'mrhbazhni-booking'); ?></strong>
</p>
