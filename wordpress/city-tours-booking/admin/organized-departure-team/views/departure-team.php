<?php
/**
 * Organized departure team management view.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

$role_labels = [
    'trip_leader' => __('Trip Leader', 'mrhbazhni-booking'),
    'certified_guide' => __('Certified Guide', 'mrhbazhni-booking'),
    'driver' => __('Driver', 'mrhbazhni-booking'),
    'driver_guide' => __('Driver-Guide', 'mrhbazhni-booking'),
];

$status_labels = [
    'assigned' => __('Assigned', 'mrhbazhni-booking'),
    'confirmed' => __('Confirmed', 'mrhbazhni-booking'),
    'completed' => __('Completed', 'mrhbazhni-booking'),
    'cancelled' => __('Cancelled', 'mrhbazhni-booking'),
];
?>
<div class="wrap">
    <h1><?php echo esc_html__('Manage Departure Team', 'mrhbazhni-booking'); ?></h1>

    <?php if (!empty($notice_message)) : ?>
        <div class="notice notice-<?php echo esc_attr($notice_type); ?> is-dismissible">
            <p><?php echo esc_html($notice_message); ?></p>
        </div>
    <?php endif; ?>

    <?php if ($notice_type === 'success' && !empty($warning_notice)) : ?>
        <div class="notice notice-<?php echo esc_attr($warning_notice['type']); ?> is-dismissible">
            <p><?php echo esc_html($warning_notice['message']); ?></p>
        </div>
    <?php endif; ?>

    <?php if (empty($departure)) : ?>
        <div class="notice notice-error">
            <p><?php echo esc_html__('Departure not found.', 'mrhbazhni-booking'); ?></p>
        </div>
        <p>
            <a class="button" href="<?php echo esc_url($list_url); ?>">
                <?php echo esc_html__('Back to Departure Teams', 'mrhbazhni-booking'); ?>
            </a>
        </p>
    <?php else : ?>
        <div class="postbox" style="padding: 16px; margin-top: 16px;">
            <h2><?php echo esc_html__('Departure Context', 'mrhbazhni-booking'); ?></h2>
            <table class="widefat striped">
                <tbody>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Trip', 'mrhbazhni-booking'); ?></th>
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
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Departure', 'mrhbazhni-booking'); ?></th>
                        <td><?php echo esc_html((string) ($departure['departure_date'] ?? '')); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Trip Dates', 'mrhbazhni-booking'); ?></th>
                        <td><?php echo esc_html((string) ($departure['trip_dates'] ?? '')); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Departure Status', 'mrhbazhni-booking'); ?></th>
                        <td><?php echo esc_html(ucfirst((string) ($departure['departure_status'] ?? ''))); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Tour Status', 'mrhbazhni-booking'); ?></th>
                        <td><?php echo esc_html(ucfirst((string) ($departure['tour_status'] ?? ''))); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Capacity', 'mrhbazhni-booking'); ?></th>
                        <td><?php echo esc_html((string) ((int) ($departure['capacity_total'] ?? 0))); ?></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <h2><?php echo esc_html__('Current Team', 'mrhbazhni-booking'); ?></h2>
        <?php if (empty($assignments)) : ?>
            <p><?php echo esc_html__('No team members assigned yet.', 'mrhbazhni-booking'); ?></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php echo esc_html__('Team Member', 'mrhbazhni-booking'); ?></th>
                        <th><?php echo esc_html__('Role', 'mrhbazhni-booking'); ?></th>
                        <th><?php echo esc_html__('Service Dates', 'mrhbazhni-booking'); ?></th>
                        <th><?php echo esc_html__('Service Time', 'mrhbazhni-booking'); ?></th>
                        <th><?php echo esc_html__('Status', 'mrhbazhni-booking'); ?></th>
                        <th><?php echo esc_html__('Notes', 'mrhbazhni-booking'); ?></th>
                        <th><?php echo esc_html__('Actions', 'mrhbazhni-booking'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($assignments as $assignment) : ?>
                        <?php
                        $assignment_id = (int) ($assignment['assignment_id'] ?? 0);
                        $role = (string) ($assignment['assignment_role'] ?? '');
                        $status = (string) ($assignment['status'] ?? '');
                        $actor_type = (string) ($assignment['actor_type'] ?? '');
                        $actor_id = (int) ($assignment['actor_id'] ?? 0);
                        $actor_status = (string) ($assignment['actor_status'] ?? '');
                        $actor_name = trim(
                            (string) ($assignment['actor_first_name'] ?? '')
                            . ' '
                            . (string) ($assignment['actor_last_name'] ?? '')
                        );
                        $actor_type_label = $actor_type === 'guide'
                            ? __('Guide', 'mrhbazhni-booking')
                            : __('Staff', 'mrhbazhni-booking');
                        ?>
                        <tr>
                            <td>
                                <strong><?php echo esc_html($actor_name); ?></strong>
                                <br>
                                <small>
                                    <?php
                                    printf(
                                        esc_html__('%1$s #%2$d · %3$s', 'mrhbazhni-booking'),
                                        esc_html($actor_type_label),
                                        $actor_id,
                                        esc_html(ucfirst($actor_status))
                                    );
                                    ?>
                                </small>
                                <?php if (!empty($assignment['actor_email'])) : ?>
                                    <br><small><?php echo esc_html((string) $assignment['actor_email']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td><?php echo esc_html($role_labels[$role] ?? ucfirst(str_replace('_', ' ', $role))); ?></td>
                            <td><?php echo esc_html((string) ($assignment['service_dates_display'] ?? '')); ?></td>
                            <td><?php echo esc_html((string) ($assignment['service_time_display'] ?? '')); ?></td>
                            <td><?php echo esc_html($status_labels[$status] ?? ucfirst($status)); ?></td>
                            <td><?php echo esc_html((string) ($assignment['notes'] ?? '')); ?></td>
                            <td>
                                <?php if ($status === 'assigned') : ?>
                                    <form method="post" action="<?php echo esc_url($form_url); ?>" style="display:inline-block; margin-right: 6px;">
                                        <input type="hidden" name="ctb_departure_team_action" value="confirm">
                                        <input type="hidden" name="departure_id" value="<?php echo esc_attr((string) (int) ($departure['departure_id'] ?? 0)); ?>">
                                        <input type="hidden" name="assignment_id" value="<?php echo esc_attr((string) $assignment_id); ?>">
                                        <?php wp_nonce_field('ctb_departure_team_confirm_' . $assignment_id); ?>
                                        <button type="submit" class="button button-small">
                                            <?php echo esc_html__('Confirm', 'mrhbazhni-booking'); ?>
                                        </button>
                                    </form>
                                    <form method="post" action="<?php echo esc_url($form_url); ?>" style="display:inline-block;">
                                        <input type="hidden" name="ctb_departure_team_action" value="cancel">
                                        <input type="hidden" name="departure_id" value="<?php echo esc_attr((string) (int) ($departure['departure_id'] ?? 0)); ?>">
                                        <input type="hidden" name="assignment_id" value="<?php echo esc_attr((string) $assignment_id); ?>">
                                        <?php wp_nonce_field('ctb_departure_team_cancel_' . $assignment_id); ?>
                                        <button type="submit" class="button button-small" onclick="return confirm('<?php echo esc_js(__('Cancel this assignment?', 'mrhbazhni-booking')); ?>');">
                                            <?php echo esc_html__('Cancel', 'mrhbazhni-booking'); ?>
                                        </button>
                                    </form>
                                <?php elseif ($status === 'confirmed') : ?>
                                    <form method="post" action="<?php echo esc_url($form_url); ?>" style="display:inline-block; margin-right: 6px;">
                                        <input type="hidden" name="ctb_departure_team_action" value="complete">
                                        <input type="hidden" name="departure_id" value="<?php echo esc_attr((string) (int) ($departure['departure_id'] ?? 0)); ?>">
                                        <input type="hidden" name="assignment_id" value="<?php echo esc_attr((string) $assignment_id); ?>">
                                        <?php wp_nonce_field('ctb_departure_team_complete_' . $assignment_id); ?>
                                        <button type="submit" class="button button-small">
                                            <?php echo esc_html__('Complete', 'mrhbazhni-booking'); ?>
                                        </button>
                                    </form>
                                    <form method="post" action="<?php echo esc_url($form_url); ?>" style="display:inline-block;">
                                        <input type="hidden" name="ctb_departure_team_action" value="cancel">
                                        <input type="hidden" name="departure_id" value="<?php echo esc_attr((string) (int) ($departure['departure_id'] ?? 0)); ?>">
                                        <input type="hidden" name="assignment_id" value="<?php echo esc_attr((string) $assignment_id); ?>">
                                        <?php wp_nonce_field('ctb_departure_team_cancel_' . $assignment_id); ?>
                                        <button type="submit" class="button button-small" onclick="return confirm('<?php echo esc_js(__('Cancel this assignment?', 'mrhbazhni-booking')); ?>');">
                                            <?php echo esc_html__('Cancel', 'mrhbazhni-booking'); ?>
                                        </button>
                                    </form>
                                <?php else : ?>
                                    <?php echo esc_html($status_labels[$status] ?? __('-', 'mrhbazhni-booking')); ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <h2><?php echo esc_html__('Assign Team Member', 'mrhbazhni-booking'); ?></h2>

        <?php if (empty($active_staff) && empty($active_guides)) : ?>
            <p><?php echo esc_html__('No active staff members or guides are available.', 'mrhbazhni-booking'); ?></p>
        <?php else : ?>
            <form method="post" action="<?php echo esc_url($form_url); ?>">
                <input type="hidden" name="ctb_departure_team_action" value="assign">
                <input type="hidden" name="departure_id" value="<?php echo esc_attr((string) (int) ($departure['departure_id'] ?? 0)); ?>">
                <?php wp_nonce_field($nonce_action); ?>

                <table class="form-table" role="presentation">
                    <tbody>
                        <tr>
                            <th scope="row">
                                <label for="ctb_actor_type"><?php echo esc_html__('Member Type', 'mrhbazhni-booking'); ?></label>
                            </th>
                            <td>
                                <select id="ctb_actor_type" name="actor_type" required>
                                    <option
                                        value="staff"
                                        <?php selected(!empty($active_staff)); ?>
                                        <?php disabled(empty($active_staff)); ?>
                                    >
                                        <?php echo esc_html__('Staff', 'mrhbazhni-booking'); ?>
                                    </option>
                                    <option
                                        value="guide"
                                        <?php selected(empty($active_staff) && !empty($active_guides)); ?>
                                        <?php disabled(empty($active_guides)); ?>
                                    >
                                        <?php echo esc_html__('Guide', 'mrhbazhni-booking'); ?>
                                    </option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="ctb_actor_id"><?php echo esc_html__('Team Member', 'mrhbazhni-booking'); ?></label>
                            </th>
                            <td>
                                <select id="ctb_actor_id" name="actor_id" required>
                                    <option value=""><?php echo esc_html__('Select a team member', 'mrhbazhni-booking'); ?></option>

                                    <?php foreach ($active_staff as $staff_member) : ?>
                                        <option
                                            value="<?php echo esc_attr((string) (int) ($staff_member['staff_id'] ?? 0)); ?>"
                                            data-actor-type="staff"
                                        >
                                            <?php echo esc_html((string) ($staff_member['display_name'] ?? '')); ?>
                                        </option>
                                    <?php endforeach; ?>

                                    <?php foreach ($active_guides as $guide) : ?>
                                        <option
                                            value="<?php echo esc_attr((string) (int) ($guide['guide_id'] ?? 0)); ?>"
                                            data-actor-type="guide"
                                        >
                                            <?php echo esc_html((string) ($guide['display_name'] ?? '')); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="ctb_assignment_role"><?php echo esc_html__('Role', 'mrhbazhni-booking'); ?></label>
                            </th>
                            <td>
                                <select id="ctb_assignment_role" name="assignment_role" required>
                                    <option value="driver" data-actors="staff">
                                        <?php echo esc_html($role_labels['driver']); ?>
                                    </option>
                                    <option value="certified_guide" data-actors="guide">
                                        <?php echo esc_html($role_labels['certified_guide']); ?>
                                    </option>
                                    <option value="trip_leader" data-actors="staff guide">
                                        <?php echo esc_html($role_labels['trip_leader']); ?>
                                    </option>
                                    <option value="driver_guide" data-actors="guide">
                                        <?php echo esc_html($role_labels['driver_guide']); ?>
                                    </option>
                                </select>
                                <p class="description">
                                    <?php echo esc_html__('Available roles depend on the selected member type. Guide certification eligibility is validated when the assignment is submitted.', 'mrhbazhni-booking'); ?>
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="ctb_service_start_date"><?php echo esc_html__('Service Start Date', 'mrhbazhni-booking'); ?></label>
                            </th>
                            <td><input type="date" id="ctb_service_start_date" name="service_start_date"></td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="ctb_service_end_date"><?php echo esc_html__('Service End Date', 'mrhbazhni-booking'); ?></label>
                            </th>
                            <td><input type="date" id="ctb_service_end_date" name="service_end_date"></td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="ctb_service_start_time"><?php echo esc_html__('Start Time', 'mrhbazhni-booking'); ?></label>
                            </th>
                            <td><input type="time" id="ctb_service_start_time" name="service_start_time"></td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="ctb_service_end_time"><?php echo esc_html__('End Time', 'mrhbazhni-booking'); ?></label>
                            </th>
                            <td><input type="time" id="ctb_service_end_time" name="service_end_time"></td>
                        </tr>
                        <tr>
                            <th scope="row">
                                <label for="ctb_notes"><?php echo esc_html__('Internal Notes', 'mrhbazhni-booking'); ?></label>
                            </th>
                            <td><textarea id="ctb_notes" name="notes" class="large-text" rows="4"></textarea></td>
                        </tr>
                    </tbody>
                </table>

                <p class="submit">
                    <button type="submit" class="button button-primary">
                        <?php echo esc_html__('Assign Team Member', 'mrhbazhni-booking'); ?>
                    </button>
                    <a class="button" href="<?php echo esc_url($list_url); ?>">
                        <?php echo esc_html__('Back to Departure Teams', 'mrhbazhni-booking'); ?>
                    </a>
                </p>
            </form>

            <script>
            (function () {
                var actorType = document.getElementById('ctb_actor_type');
                var actorSelect = document.getElementById('ctb_actor_id');
                var roleSelect = document.getElementById('ctb_assignment_role');

                if (!actorType || !actorSelect || !roleSelect) {
                    return;
                }

                function syncActorUi(resetActor) {
                    var selectedType = actorType.value;

                    Array.prototype.forEach.call(actorSelect.options, function (option) {
                        var optionType = option.getAttribute('data-actor-type');

                        if (!optionType) {
                            return;
                        }

                        var visible = optionType === selectedType;
                        option.disabled = !visible;
                        option.hidden = !visible;
                    });

                    if (resetActor) {
                        actorSelect.value = '';
                    }

                    var firstAllowedRole = '';

                    Array.prototype.forEach.call(roleSelect.options, function (option) {
                        var actors = (option.getAttribute('data-actors') || '').split(' ');
                        var visible = actors.indexOf(selectedType) !== -1;

                        option.disabled = !visible;
                        option.hidden = !visible;

                        if (visible && firstAllowedRole === '') {
                            firstAllowedRole = option.value;
                        }
                    });

                    var selectedRole = roleSelect.options[roleSelect.selectedIndex];

                    if (!selectedRole || selectedRole.disabled) {
                        roleSelect.value = firstAllowedRole;
                    }
                }

                actorType.addEventListener('change', function () {
                    syncActorUi(true);
                });

                syncActorUi(false);
            }());
            </script>
        <?php endif; ?>
    <?php endif; ?>
</div>
