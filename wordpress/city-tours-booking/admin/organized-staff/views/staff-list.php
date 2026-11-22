<?php
/**
 * Operational staff list view.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

$language_labels = static function ($stored_languages) use ($languages): string {
    $decoded = json_decode((string) $stored_languages, true);
    if (!is_array($decoded)) {
        return '';
    }

    $labels = [];
    foreach ($decoded as $code) {
        if (isset($languages[$code])) {
            $labels[] = $languages[$code];
        }
    }

    return implode(', ', $labels);
};
?>
<div class="wrap">
    <h1 class="wp-heading-inline"><?php echo esc_html__('Operational Staff', 'mrhbazhni-booking'); ?></h1>
    <a href="<?php echo esc_url(admin_url('admin.php?page=ctb-operational-staff&action=add')); ?>" class="page-title-action">
        <?php echo esc_html__('Add Staff Member', 'mrhbazhni-booking'); ?>
    </a>

    <?php if (isset($_GET['created']) && $_GET['created'] === '1') : ?>
        <div class="notice notice-success is-dismissible">
            <p><?php echo esc_html__('Staff member created successfully.', 'mrhbazhni-booking'); ?></p>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['updated']) && $_GET['updated'] === '1') : ?>
        <div class="notice notice-success is-dismissible">
            <p><?php echo esc_html__('Staff member updated successfully.', 'mrhbazhni-booking'); ?></p>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['status_changed']) && $_GET['status_changed'] === '1') : ?>
        <div class="notice notice-success is-dismissible">
            <p><?php echo esc_html__('Staff status updated successfully.', 'mrhbazhni-booking'); ?></p>
        </div>
    <?php endif; ?>

    <?php if (empty($staff_members)) : ?>
        <p><?php echo esc_html__('No operational staff members have been added yet.', 'mrhbazhni-booking'); ?></p>
    <?php else : ?>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php echo esc_html__('Name', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Email', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Phone', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Languages', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Status', 'mrhbazhni-booking'); ?></th>
                    <th><?php echo esc_html__('Actions', 'mrhbazhni-booking'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($staff_members as $staff_member) : ?>
                    <?php
                    $staff_id = (int) ($staff_member['staff_id'] ?? 0);
                    $status = (string) ($staff_member['status'] ?? 'inactive');
                    $target_status = $status === 'active' ? 'inactive' : 'active';
                    $status_label = $status === 'active'
                        ? __('Active', 'mrhbazhni-booking')
                        : __('Inactive', 'mrhbazhni-booking');
                    $status_action_label = $status === 'active'
                        ? __('Deactivate', 'mrhbazhni-booking')
                        : __('Reactivate', 'mrhbazhni-booking');
                    $full_name = trim((string) ($staff_member['first_name'] ?? '') . ' ' . (string) ($staff_member['last_name'] ?? ''));
                    ?>
                    <tr>
                        <td><?php echo esc_html($full_name); ?></td>
                        <td><?php echo esc_html((string) ($staff_member['email'] ?? '')); ?></td>
                        <td><?php echo esc_html((string) ($staff_member['phone'] ?? '')); ?></td>
                        <td><?php echo esc_html($language_labels($staff_member['languages'] ?? '[]')); ?></td>
                        <td><?php echo esc_html($status_label); ?></td>
                        <td>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=ctb-operational-staff&action=edit&staff_id=' . $staff_id)); ?>">
                                <?php echo esc_html__('Edit', 'mrhbazhni-booking'); ?>
                            </a>
                            <form method="post" style="display:inline;">
                                <input type="hidden" name="ctb_staff_action" value="change_staff_status">
                                <input type="hidden" name="staff_id" value="<?php echo esc_attr((string) $staff_id); ?>">
                                <input type="hidden" name="target_status" value="<?php echo esc_attr($target_status); ?>">
                                <?php wp_nonce_field('ctb_operational_staff_status_' . $staff_id); ?>
                                <button type="submit" class="button-link">
                                    <?php echo esc_html($status_action_label); ?>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
