<?php
/**
 * Admin controller for Organized Trips operational staff people.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOperationalStaffAdminController {
    /**
     * @var CityToursOperationalStaffAdminRepository
     */
    private $repository;

    /**
     * @var array<string,string>
     */
    private $languages = [
        'ar' => 'Arabic',
        'en' => 'English',
        'fr' => 'French',
        'es' => 'Spanish',
        'de' => 'German',
        'it' => 'Italian',
    ];

    /**
     * @var array<int,string>
     */
    private $form_errors = [];

    /**
     * @var array<string,mixed>
     */
    private $form_data = [];

    public function __construct(CityToursOperationalStaffAdminRepository $repository) {
        $this->repository = $repository;
    }

    public function display_page(): void {
        $this->require_permission();

        if ($this->is_post_request()) {
            $post_action = isset($_POST['ctb_staff_action'])
                ? sanitize_text_field(wp_unslash($_POST['ctb_staff_action']))
                : '';

            switch ($post_action) {
                case 'create_staff':
                    $this->handle_create();
                    return;

                case 'update_staff':
                    $this->handle_update();
                    return;

                case 'change_staff_status':
                    $this->handle_status_change();
                    return;
            }
        }

        $action = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : 'list';

        if ($action === 'add' || $action === 'edit') {
            $this->display_form();
            return;
        }

        $this->display_list();
    }

    public function display_list(): void {
        $this->require_permission();

        $staff_members = $this->repository->list_staff();
        $languages = $this->languages;

        include plugin_dir_path(__FILE__) . 'views/staff-list.php';
    }

    public function display_form(): void {
        $this->require_permission();

        $action = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : 'add';
        $staff_id = isset($_GET['staff_id']) ? absint($_GET['staff_id']) : 0;
        $is_edit = ($action === 'edit');

        $staff = $this->default_staff_data();
        if ($is_edit) {
            $existing_staff = $this->repository->get_staff($staff_id);
            if (!$existing_staff) {
                wp_die(esc_html__('Staff member not found.', 'mrhbazhni-booking'));
            }

            $staff = array_merge($staff, $existing_staff);
        }

        if (!empty($this->form_data)) {
            $staff = array_merge($staff, $this->form_data);
        }

        $errors = $this->form_errors;
        $languages = $this->languages;
        $selected_languages = $this->decode_languages($staff['languages'] ?? '[]');
        $cancel_url = admin_url('admin.php?page=ctb-operational-staff');
        $form_action = $is_edit ? 'update_staff' : 'create_staff';
        $nonce_action = $is_edit
            ? 'ctb_operational_staff_update_' . $staff_id
            : 'ctb_operational_staff_create';

        include plugin_dir_path(__FILE__) . 'views/staff-form.php';
    }

    public function handle_create(): void {
        $this->require_permission();
        check_admin_referer('ctb_operational_staff_create');

        $validated = $this->validate_staff_input($_POST);
        if (!$validated['success']) {
            $this->form_errors = $validated['errors'];
            $this->form_data = $validated['data'];
            $_GET['action'] = 'add';
            $this->display_form();
            return;
        }

        $created = $this->repository->create_staff($validated['data']);
        if (empty($created['success'])) {
            $this->form_errors = [__('Unable to save the staff member. Please try again.', 'mrhbazhni-booking')];
            $this->form_data = $validated['data'];
            $_GET['action'] = 'add';
            $this->display_form();
            return;
        }

        wp_safe_redirect(admin_url('admin.php?page=ctb-operational-staff&created=1'));
        exit;
    }

    public function handle_update(): void {
        $this->require_permission();

        $staff_id = isset($_POST['staff_id']) ? absint($_POST['staff_id']) : 0;
        check_admin_referer('ctb_operational_staff_update_' . $staff_id);

        $existing_staff = $this->repository->get_staff($staff_id);
        if (!$existing_staff) {
            wp_die(esc_html__('Staff member not found.', 'mrhbazhni-booking'));
        }

        $validated = $this->validate_staff_input($_POST, $staff_id);
        if (!$validated['success']) {
            $this->form_errors = $validated['errors'];
            $this->form_data = array_merge($validated['data'], ['staff_id' => $staff_id]);
            $_GET['action'] = 'edit';
            $_GET['staff_id'] = (string) $staff_id;
            $this->display_form();
            return;
        }

        if (!$this->repository->update_staff($staff_id, $validated['data'])) {
            $this->form_errors = [__('Unable to update the staff member. Please try again.', 'mrhbazhni-booking')];
            $this->form_data = array_merge($validated['data'], ['staff_id' => $staff_id]);
            $_GET['action'] = 'edit';
            $_GET['staff_id'] = (string) $staff_id;
            $this->display_form();
            return;
        }

        wp_safe_redirect(admin_url('admin.php?page=ctb-operational-staff&updated=1'));
        exit;
    }

    public function handle_status_change(): void {
        $this->require_permission();

        $staff_id = isset($_POST['staff_id']) ? absint($_POST['staff_id']) : 0;
        check_admin_referer('ctb_operational_staff_status_' . $staff_id);

        $status = isset($_POST['target_status'])
            ? sanitize_text_field(wp_unslash($_POST['target_status']))
            : '';

        if (!in_array($status, ['active', 'inactive'], true)) {
            wp_die(esc_html__('Invalid staff status.', 'mrhbazhni-booking'));
        }

        if (!$this->repository->get_staff($staff_id)) {
            wp_die(esc_html__('Staff member not found.', 'mrhbazhni-booking'));
        }

        if (!$this->repository->set_staff_status($staff_id, $status)) {
            wp_die(esc_html__('Unable to update staff status.', 'mrhbazhni-booking'));
        }

        wp_safe_redirect(admin_url('admin.php?page=ctb-operational-staff&status_changed=1'));
        exit;
    }

    private function validate_staff_input(array $input, ?int $exclude_staff_id = null): array {
        $errors = [];

        $first_name = isset($input['first_name'])
            ? sanitize_text_field(wp_unslash($input['first_name']))
            : '';
        $last_name = isset($input['last_name'])
            ? sanitize_text_field(wp_unslash($input['last_name']))
            : '';
        $email = isset($input['email'])
            ? trim(wp_unslash($input['email']))
            : '';
        $phone = isset($input['phone'])
            ? sanitize_text_field(wp_unslash($input['phone']))
            : '';
        $status = isset($input['status'])
            ? sanitize_text_field(wp_unslash($input['status']))
            : 'active';
        $notes = isset($input['notes'])
            ? sanitize_textarea_field(wp_unslash($input['notes']))
            : '';

        if ($first_name === '') {
            $errors[] = __('First name is required.', 'mrhbazhni-booking');
        }

        if (strlen($first_name) > 100) {
            $errors[] = __('First name must be 100 characters or fewer.', 'mrhbazhni-booking');
        }

        if ($last_name === '') {
            $errors[] = __('Last name is required.', 'mrhbazhni-booking');
        }

        if (strlen($last_name) > 100) {
            $errors[] = __('Last name must be 100 characters or fewer.', 'mrhbazhni-booking');
        }

        if ($email !== '') {
            if (!is_email($email)) {
                $errors[] = __("L'adresse email du membre est invalide.", 'mrhbazhni-booking');
            } else {
                $email = sanitize_email($email);
                if ($this->repository->email_exists($email, $exclude_staff_id)) {
                    $errors[] = __('A staff member with this email already exists.', 'mrhbazhni-booking');
                }
            }
        }

        if (strlen($phone) > 30) {
            $errors[] = __('Phone must be 30 characters or fewer.', 'mrhbazhni-booking');
        }

        if (!in_array($status, ['active', 'inactive'], true)) {
            $errors[] = __('Invalid staff status.', 'mrhbazhni-booking');
            $status = 'active';
        }

        $language_codes = $this->sanitize_languages($input['languages'] ?? []);

        $data = [
            'first_name' => $first_name,
            'last_name' => $last_name,
            'email' => $email !== '' ? $email : null,
            'phone' => $phone !== '' ? $phone : null,
            'languages' => wp_json_encode($language_codes),
            'status' => $status,
            'notes' => $notes !== '' ? $notes : null,
        ];

        return [
            'success' => empty($errors),
            'errors' => $errors,
            'data' => $data,
        ];
    }

    private function sanitize_languages($languages): array {
        if (!is_array($languages)) {
            return [];
        }

        $allowed_codes = array_keys($this->languages);
        $clean_codes = [];

        foreach ($languages as $language) {
            if (!is_scalar($language)) {
                continue;
            }

            $code = sanitize_text_field(wp_unslash($language));
            if (in_array($code, $allowed_codes, true) && !in_array($code, $clean_codes, true)) {
                $clean_codes[] = $code;
            }
        }

        return $clean_codes;
    }

    private function decode_languages($languages): array {
        if (is_array($languages)) {
            return $this->sanitize_languages($languages);
        }

        $decoded = json_decode((string) $languages, true);
        return $this->sanitize_languages(is_array($decoded) ? $decoded : []);
    }

    private function default_staff_data(): array {
        return [
            'staff_id' => 0,
            'first_name' => '',
            'last_name' => '',
            'email' => '',
            'phone' => '',
            'languages' => '[]',
            'status' => 'active',
            'notes' => '',
        ];
    }

    private function require_permission(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage operational staff.', 'mrhbazhni-booking'));
        }
    }

    private function is_post_request(): bool {
        return isset($_SERVER['REQUEST_METHOD']) && strtoupper((string) $_SERVER['REQUEST_METHOD']) === 'POST';
    }
}
