<?php
/**
 * Organized Trip booking shortcode template.
 *
 * @package MRHBAZHNI_BOOKING
 *
 * @var array $view
 */

if (!defined('ABSPATH')) {
    exit;
}

$product_id = (int) ($view['product_id'] ?? 0);
$departures = (array) ($view['departures'] ?? []);
$pickups = (array) ($view['pickups'] ?? []);
$adults = (int) ($view['adults'] ?? 1);
$children = (int) ($view['children'] ?? 0);
$session_id = (string) ($view['session_id'] ?? '');
$transaction_token = (string) ($view['transaction_token'] ?? '');
?>

<section class="mrhba-organized-booking" data-product-id="<?php echo esc_attr($product_id); ?>">
    <form class="mrhba-organized-booking__form" novalidate>
        <input type="hidden" name="product_id" value="<?php echo esc_attr($product_id); ?>">
        <input type="hidden" name="session_id" value="<?php echo esc_attr($session_id); ?>">
        <input type="hidden" name="transaction_token" value="<?php echo esc_attr($transaction_token); ?>">

        <div class="mrhba-organized-booking__header">
            <p class="mrhba-organized-booking__eyebrow"><?php esc_html_e('Plan your trip', 'mrhbazhni-booking'); ?></p>
            <h3><?php esc_html_e('Choose your departure', 'mrhbazhni-booking'); ?></h3>
        </div>

        <div class="mrhba-organized-booking__field">
            <label for="mrhba-organized-departure-<?php echo esc_attr($product_id); ?>"><?php esc_html_e('Departure', 'mrhbazhni-booking'); ?></label>
            <select id="mrhba-organized-departure-<?php echo esc_attr($product_id); ?>" name="departure_id" required>
                <option value=""><?php esc_html_e('Choose a departure', 'mrhbazhni-booking'); ?></option>
                <?php foreach ($departures as $departure): ?>
                    <option value="<?php echo esc_attr((int) $departure['departure_id']); ?>">
                        <?php echo esc_html($departure['label'] . ' - ' . $departure['state_label']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="mrhba-organized-booking__field">
            <label for="mrhba-organized-pickup-<?php echo esc_attr($product_id); ?>"><?php esc_html_e('Pickup point', 'mrhbazhni-booking'); ?></label>
            <select id="mrhba-organized-pickup-<?php echo esc_attr($product_id); ?>" name="pickup_id" required>
                <option value=""><?php esc_html_e('Choose a pickup point', 'mrhbazhni-booking'); ?></option>
                <?php foreach ($pickups as $pickup): ?>
                    <?php
                    $arrival = (int) ($pickup['arrival_before_minutes'] ?? 0);
                    $detail_parts = [];
                    if (!empty($pickup['time'])) {
                        $detail_parts[] = $pickup['time'];
                    }
                    if ($arrival > 0) {
                        $detail_parts[] = sprintf(__('Please arrive %d min early', 'mrhbazhni-booking'), $arrival);
                    }
                    ?>
                    <option value="<?php echo esc_attr((int) $pickup['pickup_id']); ?>">
                        <?php echo esc_html($pickup['label'] . ($detail_parts ? ' | ' . implode(' - ', $detail_parts) : '')); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="mrhba-organized-booking__travellers" aria-label="<?php esc_attr_e('Travellers', 'mrhbazhni-booking'); ?>">
            <div class="mrhba-organized-booking__traveller-row">
                <label for="mrhba-organized-adults-<?php echo esc_attr($product_id); ?>"><?php esc_html_e('Adults', 'mrhbazhni-booking'); ?></label>
                <div class="mrhba-organized-booking__stepper">
                    <button type="button" data-step="-1" data-target="adults" aria-label="<?php esc_attr_e('Decrease adults', 'mrhbazhni-booking'); ?>">-</button>
                    <input id="mrhba-organized-adults-<?php echo esc_attr($product_id); ?>" type="number" name="adults" min="1" step="1" value="<?php echo esc_attr($adults); ?>">
                    <button type="button" data-step="1" data-target="adults" aria-label="<?php esc_attr_e('Increase adults', 'mrhbazhni-booking'); ?>">+</button>
                </div>
            </div>

            <div class="mrhba-organized-booking__traveller-row">
                <label for="mrhba-organized-children-<?php echo esc_attr($product_id); ?>"><?php esc_html_e('Children', 'mrhbazhni-booking'); ?></label>
                <div class="mrhba-organized-booking__stepper">
                    <button type="button" data-step="-1" data-target="children" aria-label="<?php esc_attr_e('Decrease children', 'mrhbazhni-booking'); ?>">-</button>
                    <input id="mrhba-organized-children-<?php echo esc_attr($product_id); ?>" type="number" name="children" min="0" step="1" value="<?php echo esc_attr($children); ?>">
                    <button type="button" data-step="1" data-target="children" aria-label="<?php esc_attr_e('Increase children', 'mrhbazhni-booking'); ?>">+</button>
                </div>
            </div>
        </div>

        <div class="mrhba-organized-booking__summary" aria-live="polite">
            <h4><?php esc_html_e('Booking summary', 'mrhbazhni-booking'); ?></h4>
            <dl>
                <div>
                    <dt><?php esc_html_e('Departure', 'mrhbazhni-booking'); ?></dt>
                    <dd data-summary="departure">-</dd>
                </div>
                <div>
                    <dt><?php esc_html_e('Pickup', 'mrhbazhni-booking'); ?></dt>
                    <dd data-summary="pickup">-</dd>
                </div>
                <div>
                    <dt><?php esc_html_e('Pickup time', 'mrhbazhni-booking'); ?></dt>
                    <dd data-summary="pickup_time">-</dd>
                </div>
                <div>
                    <dt><?php esc_html_e('Travellers', 'mrhbazhni-booking'); ?></dt>
                    <dd data-summary="travellers"><?php echo esc_html(sprintf(_n('%d traveller', '%d travellers', $adults + $children, 'mrhbazhni-booking'), $adults + $children)); ?></dd>
                </div>
                <div class="mrhba-organized-booking__summary-total">
                    <dt><?php esc_html_e('Total', 'mrhbazhni-booking'); ?></dt>
                    <dd data-summary="total">-</dd>
                </div>
            </dl>
        </div>

        <div class="mrhba-organized-booking__message" role="status" aria-live="polite"></div>

        <button type="submit" class="mrhba-organized-booking__submit" disabled>
            <?php esc_html_e('Continue to checkout', 'mrhbazhni-booking'); ?>
        </button>

        <p class="mrhba-organized-booking__trust"><?php esc_html_e('Secure booking - Local support', 'mrhbazhni-booking'); ?></p>
    </form>
</section>
