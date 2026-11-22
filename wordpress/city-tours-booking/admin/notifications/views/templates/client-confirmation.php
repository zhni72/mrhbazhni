<?php
/**
 * Customer booking confirmation email.
 *
 * @package MRHBAZHNI_BOOKING
 *
 * @var string $client_name
 * @var string $tour_name
 * @var string $tour_date
 * @var string $tour_time
 * @var string $participants
 * @var int    $reservation_id
 * @var float  $total_price
 * @var string $currency
 * @var string $meeting_point
 * @var string $payment_method
 */

$meeting_point = isset($meeting_point) ? $meeting_point : __('Confirmed meeting point will be shared by our local team.', 'mrhbazhni-booking');
$cancellation_policy = isset($cancellation_policy) ? $cancellation_policy : __('Free cancellation is available up to 24 hours before the tour.', 'mrhbazhni-booking');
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
$payment_status = isset($payment_status) ? $payment_status : __('Pending payment verification', 'mrhbazhni-booking');
?>

<p class="email-kicker"><?php esc_html_e('Booking confirmation', 'mrhbazhni-booking'); ?></p>
<h2><?php printf(esc_html__('Hello %s,', 'mrhbazhni-booking'), esc_html($client_name)); ?></h2>

<p><?php esc_html_e('Thank you for choosing Mrhbazhni. We have received your private tour booking and our local team will review the details and follow up if anything needs confirmation.', 'mrhbazhni-booking'); ?></p>

<div class="tour-details">
    <h3><?php esc_html_e('Your Morocco experience', 'mrhbazhni-booking'); ?></h3>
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
    <p><?php printf(esc_html__('Your guide or our support team will meet you at %s, unless we confirm a more precise meeting point before the tour.', 'mrhbazhni-booking'), esc_html($meeting_point)); ?></p>
    <p><?php esc_html_e('Please keep this confirmation available on your phone on the tour day.', 'mrhbazhni-booking'); ?></p>
</div>

<div class="warning">
    <h4><?php esc_html_e('Good to know', 'mrhbazhni-booking'); ?></h4>
    <p><?php echo esc_html($cancellation_policy); ?></p>
    <p><?php esc_html_e('If the weather or local conditions require a change, our team will contact you with the best option.', 'mrhbazhni-booking'); ?></p>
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
