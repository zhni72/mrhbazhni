<?php
/**
 * Guide assignment email.
 *
 * @package MRHBAZHNI_BOOKING
 *
 * @var string $guide_name
 * @var string $tour_name
 * @var string $tour_date
 * @var string $tour_time
 * @var string $client_name
 * @var string $client_email
 * @var string $client_phone
 * @var string $participants
 * @var int    $reservation_id
 * @var string $meeting_point
 * @var string $guide_instructions
 */

$guide_name = isset($guide_name) && $guide_name ? $guide_name : __('Guide', 'mrhbazhni-booking');
$meeting_point = isset($meeting_point) && $meeting_point ? $meeting_point : __('Meeting point to be confirmed by the operations team.', 'mrhbazhni-booking');
$guide_instructions = isset($guide_instructions) && $guide_instructions ? $guide_instructions : __('Please arrive 15 minutes before the scheduled start time.', 'mrhbazhni-booking');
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
?>

<p class="email-kicker"><?php esc_html_e('Guide assignment', 'mrhbazhni-booking'); ?></p>
<h2><?php printf(esc_html__('Hello %s,', 'mrhbazhni-booking'), esc_html($guide_name)); ?></h2>

<p><?php esc_html_e('You have been assigned to a Mrhbazhni private tour. Please review the booking details and confirm your availability with the operations team.', 'mrhbazhni-booking'); ?></p>

<div class="tour-details">
    <h3><?php esc_html_e('Tour assignment details', 'mrhbazhni-booking'); ?></h3>
    <table class="meta-table" role="presentation" cellspacing="0" cellpadding="0">
        <tr>
            <td class="meta-label"><?php esc_html_e('Reservation ID', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value">#<?php echo esc_html($reservation_id); ?></td>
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
            <td class="meta-label"><?php esc_html_e('Adults', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($adults_display); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Children', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($children_display); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Customer name', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($client_name); ?></td>
        </tr>
        <?php if (!empty($client_phone)): ?>
            <tr>
                <td class="meta-label"><?php esc_html_e('Customer phone', 'mrhbazhni-booking'); ?></td>
                <td class="meta-value"><?php echo esc_html($client_phone); ?></td>
            </tr>
        <?php endif; ?>
        <?php if (!empty($client_email)): ?>
            <tr>
                <td class="meta-label"><?php esc_html_e('Customer email', 'mrhbazhni-booking'); ?></td>
                <td class="meta-value"><?php echo esc_html($client_email); ?></td>
            </tr>
        <?php endif; ?>
    </table>
</div>

<div class="info-box">
    <h4><?php esc_html_e('Meeting point and instructions', 'mrhbazhni-booking'); ?></h4>
    <p><strong><?php esc_html_e('Meeting point:', 'mrhbazhni-booking'); ?></strong> <?php echo esc_html($meeting_point); ?></p>
    <p><strong><?php esc_html_e('Instructions:', 'mrhbazhni-booking'); ?></strong> <?php echo esc_html($guide_instructions); ?></p>
</div>

<div class="warning">
    <h4><?php esc_html_e('Please confirm availability', 'mrhbazhni-booking'); ?></h4>
    <p><?php esc_html_e('If there is any timing, language, route, or capacity issue, contact operations immediately so the customer can be supported early.', 'mrhbazhni-booking'); ?></p>
</div>

<p><?php esc_html_e('Best regards,', 'mrhbazhni-booking'); ?><br>
<strong><?php esc_html_e('The Mrhbazhni Team', 'mrhbazhni-booking'); ?></strong></p>

<div style="text-align: center; margin: 24px 0 0;">
    <?php if (!empty($guide_confirmation_url)): ?>
        <a href="<?php echo esc_url($guide_confirmation_url); ?>" class="button">
            <?php esc_html_e('Confirm availability', 'mrhbazhni-booking'); ?>
        </a>
    <?php else: ?>
        <a href="mailto:<?php echo esc_attr(apply_filters('mrhba_contact_email', 'contact@mrhbazhni.com')); ?>" class="button">
            <?php esc_html_e('Contact operations', 'mrhbazhni-booking'); ?>
        </a>
    <?php endif; ?>
</div>
