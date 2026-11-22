<?php
/**
 * Organized departure teams list view.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}
?>
<div class="wrap">
    <h1><?php echo esc_html__('Departure Teams', 'mrhbazhni-booking'); ?></h1>

    <?php if (empty($departures)) : ?>
        <p><?php echo esc_html__('No organized departures are available yet.', 'mrhbazhni-booking'); ?></p>
    <?php else : ?>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php echo esc_html__('Trip', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Departure', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Trip Dates', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Departure Status', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Tour Status', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Capacity', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Team', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Actions', 'mrhbazhni-booking'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($departures as $departure) : ?>
                    <?php
                    $departure_id = (int) ($departure['departure_id'] ?? 0);
                    $manage_url = add_query_arg(
                        [
                            'page' => 'ctb-departure-teams',
                            'departure_id' => $departure_id,
                        ],
                        admin_url('admin.php')
                    );
                    ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html((string) ($departure['trip_title'] ?? '')); ?></strong>
                            <br>
                            <small>
                                <?php
                                printf(
                                    /* translators: 1: tour ID, 2: departure ID, 3: WooCommerce product ID. */
                                    esc_html__('Tour #%1$d · Departure #%2$d · Product #%3$d', 'mrhbazhni-booking'),
                                    (int) ($departure['tour_id'] ?? 0),
                                    (int) ($departure['departure_id'] ?? 0),
                                    (int) ($departure['wc_product_id'] ?? 0)
                                );
                                ?>
                            </small>
                        </td>
                        <td><?php echo esc_html((string) ($departure['departure_date'] ?? '')); ?></td>
                        <td><?php echo esc_html((string) ($departure['trip_dates'] ?? '')); ?></td>
                        <td><?php echo esc_html(ucfirst((string) ($departure['departure_status'] ?? ''))); ?></td>
                        <td><?php echo esc_html(ucfirst((string) ($departure['tour_status'] ?? ''))); ?></td>
                        <td><?php echo esc_html((string) ((int) ($departure['capacity_total'] ?? 0))); ?></td>
                        <td>
                            <?php
                            printf(
                                /* translators: %d: current team assignment count. */
                                esc_html__('%d current', 'mrhbazhni-booking'),
                                (int) ($departure['team_count'] ?? 0)
                            );
                            ?>
                        </td>
                        <td>
                            <a class="button" href="<?php echo esc_url($manage_url); ?>">
                                <?php echo esc_html__('Manage Team', 'mrhbazhni-booking'); ?>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
