<?php
/**
 * Operational staff form view.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

$staff_id = (int) ($staff['staff_id'] ?? 0);
$heading = $is_edit
    ? __('Edit Staff Member', 'mrhbazhni-booking')
    : __('Add Staff Member', 'mrhbazhni-booking');
?>
<div class="wrap">
    <h1><?php echo esc_html($heading); ?></h1>

    <?php if (!empty($errors)) : ?>
        <div class="notice notice-error">
            <?php foreach ($errors as $error) : ?>
                <p><?php echo esc_html($error); ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <form method="post">
        <input type="hidden" name="ctb_staff_action" value="<?php echo esc_attr($form_action); ?>">
        <?php if ($is_edit) : ?>
            <input type="hidden" name="staff_id" value="<?php echo esc_attr((string) $staff_id); ?>">
        <?php endif; ?>

        <?php wp_nonce_field($nonce_action); ?>

        <table class="form-table" role="presentation">
            <tbody>
                <tr>
                    <th scope="row">
                        <label for="ctb_first_name"><?php echo esc_html__('First Name *', 'mrhbazhni-booking'); ?></label>
                    </th>
                    <td>
                        <input
                            type="text"
                            id="ctb_first_name"
                            name="first_name"
                            class="regular-text"
                            value="<?php echo esc_attr((string) ($staff['first_name'] ?? '')); ?>"
                            required
                        >
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="ctb_last_name"><?php echo esc_html__('Last Name *', 'mrhbazhni-booking'); ?></label>
                    </th>
                    <td>
                        <input
                            type="text"
                            id="ctb_last_name"
                            name="last_name"
                            class="regular-text"
                            value="<?php echo esc_attr((string) ($staff['last_name'] ?? '')); ?>"
                            required
                        >
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="ctb_email"><?php echo esc_html__('Email', 'mrhbazhni-booking'); ?></label>
                    </th>
                    <td>
                        <input
                            type="email"
                            id="ctb_email"
                            name="email"
                            class="regular-text"
                            value="<?php echo esc_attr((string) ($staff['email'] ?? '')); ?>"
                        >
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="ctb_phone"><?php echo esc_html__('Phone', 'mrhbazhni-booking'); ?></label>
                    </th>
                    <td>
                        <input
                            type="text"
                            id="ctb_phone"
                            name="phone"
                            class="regular-text"
                            value="<?php echo esc_attr((string) ($staff['phone'] ?? '')); ?>"
                        >
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="ctb_languages"><?php echo esc_html__('Languages', 'mrhbazhni-booking'); ?></label>
                    </th>
                    <td>
                        <select id="ctb_languages" name="languages[]" multiple size="6">
                            <?php foreach ($languages as $code => $label) : ?>
                                <option value="<?php echo esc_attr($code); ?>" <?php selected(in_array($code, $selected_languages, true)); ?>>
                                    <?php echo esc_html($label); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="ctb_status"><?php echo esc_html__('Status', 'mrhbazhni-booking'); ?></label>
                    </th>
                    <td>
                        <select id="ctb_status" name="status">
                            <option value="active" <?php selected((string) ($staff['status'] ?? 'active'), 'active'); ?>>
                                <?php echo esc_html__('Active', 'mrhbazhni-booking'); ?>
                            </option>
                            <option value="inactive" <?php selected((string) ($staff['status'] ?? 'active'), 'inactive'); ?>>
                                <?php echo esc_html__('Inactive', 'mrhbazhni-booking'); ?>
                            </option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="ctb_notes"><?php echo esc_html__('Internal Notes', 'mrhbazhni-booking'); ?></label>
                    </th>
                    <td>
                        <textarea
                            id="ctb_notes"
                            name="notes"
                            class="large-text"
                            rows="5"
                        ><?php echo esc_textarea((string) ($staff['notes'] ?? '')); ?></textarea>
                    </td>
                </tr>
            </tbody>
        </table>

        <p class="submit">
            <button type="submit" class="button button-primary">
                <?php echo esc_html__('Save Staff Member', 'mrhbazhni-booking'); ?>
            </button>
            <a href="<?php echo esc_url($cancel_url); ?>" class="button">
                <?php echo esc_html__('Cancel', 'mrhbazhni-booking'); ?>
            </a>
        </p>
    </form>
</div>
