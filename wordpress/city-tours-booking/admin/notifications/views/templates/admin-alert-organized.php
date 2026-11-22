<?php
/**
 * Admin booking alert email for Organized Trips.
 *
 * @package MRHBAZHNI_BOOKING
 */

$payment_method = isset($payment_method) && $payment_method ? $payment_method : __('Payment verification pending', 'mrhbazhni-booking');
$children_display = isset($children) ? intval($children) : 0;
$order_id = isset($woocommerce_order_id) ? intval($woocommerce_order_id) : 0;
$order_url = !empty($order_edit_url) ? $order_edit_url : ($order_id > 0 ? admin_url('admin.php?page=wc-orders&action=edit&id=' . $order_id) : '');
?>

<p class="email-kicker"><?php esc_html_e('Admin alert', 'mrhbazhni-booking'); ?></p>
<h2><?php esc_html_e('New organized trip booking', 'mrhbazhni-booking'); ?></h2>

<div class="info-box">
    <p style="margin: 0;"><?php esc_html_e('A new organized booking has been placed and requires operational review.', 'mrhbazhni-booking'); ?></p>
</div>

<div class="tour-details">
    <h3><?php esc_html_e('Booking details', 'mrhbazhni-booking'); ?></h3>
    <table class="meta-table" role="presentation" cellspacing="0" cellpadding="0">
        <tr>
            <td class="meta-label"><?php esc_html_e('Reservation ID', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value">#<?php echo esc_html($reservation_id); ?></td>
        </tr>
        <?php if ($order_id > 0): ?>
            <tr>
                <td class="meta-label"><?php esc_html_e('Woo order ID', 'mrhbazhni-booking'); ?></td>
                <td class="meta-value">#<?php echo esc_html($order_id); ?></td>
            </tr>
        <?php endif; ?>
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
            <td class="meta-label"><?php esc_html_e('Experience name', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($tour_name ?? __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Departure date', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($departure_date ?? __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Pickup point', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($pickup_label ?? __('N/A', 'mrhbazhni-booking')); ?></td>
        </tr>
        <tr>
            <td class="meta-label"><?php esc_html_e('Pickup time', 'mrhbazhni-booking'); ?></td>
            <td class="meta-value"><?php echo esc_html($pickup_time ?? __('N/A', 'mrhbazhni-booking')); ?></td>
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
    <p><?php esc_html_e('Review the Woo order, payment status and local coordination details before departure.', 'mrhbazhni-booking'); ?></p>
</div>

<?php if ($order_url): ?>
    <div style="text-align: center; margin: 24px 0 0;">
        <a href="<?php echo esc_url($order_url); ?>" class="button">
            <?php esc_html_e('View Woo order', 'mrhbazhni-booking'); ?>
        </a>
    </div>
<?php endif; ?>

<p style="color: #647086; font-size: 12px; margin-top: 24px;">
    <strong><?php esc_html_e('Timestamp:', 'mrhbazhni-booking'); ?></strong> <?php echo esc_html(current_time('Y-m-d H:i:s')); ?><br>
    <strong><?php esc_html_e('System:', 'mrhbazhni-booking'); ?></strong> <?php esc_html_e('Mrhbazhni booking platform', 'mrhbazhni-booking'); ?>
</p>
