<?php
/**
 * Admin controller for Organized Trips departure teams.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursDepartureTeamAdminController {
    private const MINUTES_PER_DAY = 24 * 60;
    private const PHONE_MISSING_WARNING = 'actor_phone_missing_warning';

    /**
     * @var CityToursDepartureTeamAdminRepository
     */
    private $repository;

    /**
     * @var CityToursOrganizedOperationalStaffService|null
     */
    private $staff_service;

    /**
     * @var CityToursOrganizedOperationalStaffRepository|null
     */
    private $staff_repository;

    public function __construct(CityToursDepartureTeamAdminRepository $repository) {
        $this->repository = $repository;
    }

    public function display_page(): void {
        $this->require_permission();

        if ($this->is_post_request()) {
            $post_action = isset($_POST['ctb_departure_team_action'])
                ? sanitize_key(wp_unslash($_POST['ctb_departure_team_action']))
                : '';

            if ($post_action === 'assign') {
                $this->handle_assign();
                return;
            }

            if (in_array($post_action, ['confirm', 'complete', 'cancel'], true)) {
                $this->handle_lifecycle($post_action);
                return;
            }
        }

        $departure_id = $this->current_departure_id();
        if ($departure_id > 0) {
            $this->display_team_page($departure_id);
            return;
        }

        $this->display_list();
    }

    public function display_list(): void {
        $this->require_permission();

        $departures = array_map(
            [$this, 'prepare_departure_row'],
            $this->repository->list_departures()
        );

        include plugin_dir_path(__FILE__) . 'views/departure-list.php';
    }

    private function display_team_page(int $departure_id): void {
        $list_url = admin_url('admin.php?page=ctb-departure-teams');
        $form_url = add_query_arg(
            [
                'page' => 'ctb-departure-teams',
                'departure_id' => $departure_id,
            ],
            admin_url('admin.php')
        );
        $nonce_action = 'ctb_departure_team_assign_' . $departure_id;
        $departure = $this->repository->get_departure($departure_id);
        $departure = $departure ? $this->prepare_departure_row($departure) : null;
        $active_staff = $this->prepare_active_staff($this->repository->list_active_staff());
        $active_guides = $this->prepare_active_guides($this->repository->list_active_guides());
        $assignments = [];

        if ($departure) {
            $team_result = $this->get_staff_service()->get_departure_team($departure_id);
            if (!empty($team_result['success'])) {
                $assignments = $this->prepare_assignments((array) ($team_result['assignments'] ?? []));
            }
        }

        [$notice_type, $notice_message] = $this->resolve_notice();
        $warning_notice = $this->resolve_warning_notice();

        include plugin_dir_path(__FILE__) . 'views/departure-team.php';
    }

    private function handle_assign(): void {
        $this->require_permission();

        $departure_id = isset($_POST['departure_id']) ? absint($_POST['departure_id']) : 0;
        check_admin_referer('ctb_departure_team_assign_' . $departure_id);

        $result = ['success' => false, 'code' => 'invalid_departure'];
        if ($departure_id > 0) {
            $request = [
                'departure_id' => $departure_id,
                'actor_type' => $this->sanitize_key_field($_POST['actor_type'] ?? null),
                'actor_id' => isset($_POST['actor_id']) ? absint($_POST['actor_id']) : 0,
                'assignment_role' => $this->sanitize_key_field($_POST['assignment_role'] ?? null),
                'service_start_date' => $this->nullable_text_field($_POST['service_start_date'] ?? null),
                'service_end_date' => $this->nullable_text_field($_POST['service_end_date'] ?? null),
                'service_start_time' => $this->nullable_text_field($_POST['service_start_time'] ?? null),
                'service_end_time' => $this->nullable_text_field($_POST['service_end_time'] ?? null),
                'notes' => $this->nullable_textarea_field($_POST['notes'] ?? null),
            ];

            $result = $this->get_staff_service()->assign_actor($request);
        }

        $notice_type = !empty($result['success']) ? 'success' : 'error';
        $redirect_url = add_query_arg(
            [
                'page' => 'ctb-departure-teams',
                'departure_id' => $departure_id,
                'notice_type' => $notice_type,
                'notice_code' => (string) ($result['code'] ?? 'unknown'),
            ],
            admin_url('admin.php')
        );

        if (($result['success'] ?? false) === true
            && ($result['code'] ?? '') === 'assignment_created'
            && isset($result['warnings']) && is_array($result['warnings'])
            && $result['warnings'] === [self::PHONE_MISSING_WARNING]) {
            $redirect_url = add_query_arg('warning_code', self::PHONE_MISSING_WARNING, $redirect_url);
        }

        wp_safe_redirect($redirect_url);
        exit;
    }

    private function handle_lifecycle(string $action): void {
        $this->require_permission();

        $departure_id = isset($_POST['departure_id']) ? absint($_POST['departure_id']) : 0;
        $assignment_id = isset($_POST['assignment_id']) ? absint($_POST['assignment_id']) : 0;
        $result = ['success' => false, 'code' => 'invalid_request'];
        $idempotent = false;

        if ($departure_id > 0 && $assignment_id > 0) {
            check_admin_referer('ctb_departure_team_' . $action . '_' . $assignment_id);

            $assignment = $this->get_staff_repository()->get_assignment($assignment_id);

            if (!$assignment) {
                $result = ['success' => false, 'code' => 'assignment_not_found'];
            } elseif ((int) ($assignment['departure_id'] ?? 0) !== $departure_id) {
                $result = ['success' => false, 'code' => 'assignment_context_mismatch'];
            } else {
                $current_status = strtolower((string) ($assignment['status'] ?? ''));
                $idempotent = (
                    ($action === 'confirm' && $current_status === 'confirmed')
                    || ($action === 'complete' && $current_status === 'completed')
                    || ($action === 'cancel' && $current_status === 'cancelled')
                );

                if ($action === 'confirm') {
                    $result = $this->get_staff_service()->confirm_assignment($assignment_id);
                } elseif ($action === 'complete') {
                    $result = $this->get_staff_service()->complete_assignment($assignment_id);
                } else {
                    $result = $this->get_staff_service()->cancel_assignment($assignment_id);
                }
            }
        }

        $notice_type = !empty($result['success']) ? 'success' : 'error';
        $redirect_url = add_query_arg(
            [
                'page' => 'ctb-departure-teams',
                'departure_id' => $departure_id,
                'notice_type' => $notice_type,
                'notice_code' => (string) ($result['code'] ?? 'unknown'),
                'notice_action' => $action,
                'idempotent' => $idempotent ? '1' : '0',
            ],
            admin_url('admin.php')
        );

        wp_safe_redirect($redirect_url);
        exit;
    }

    private function prepare_departure_row(array $departure): array {
        $product_id = (int) ($departure['wc_product_id'] ?? 0);

        return [
            'departure_id' => (int) ($departure['departure_id'] ?? 0),
            'tour_id' => (int) ($departure['tour_id'] ?? 0),
            'wc_product_id' => $product_id,
            'trip_title' => $this->resolve_product_title($product_id),
            'departure_date' => (string) ($departure['departure_date'] ?? ''),
            'trip_dates' => $this->format_trip_dates(
                (string) ($departure['departure_date'] ?? ''),
                (int) ($departure['duration_minutes'] ?? 0)
            ),
            'departure_status' => (string) ($departure['departure_status'] ?? ''),
            'tour_status' => (string) ($departure['tour_status'] ?? ''),
            'capacity_total' => (int) ($departure['capacity_total'] ?? 0),
            'team_count' => (int) ($departure['team_count'] ?? 0),
        ];
    }

    private function prepare_active_staff(array $staff_members): array {
        return array_map(function (array $staff_member): array {
            $languages = $this->language_labels((string) ($staff_member['languages'] ?? ''));
            $name = trim((string) ($staff_member['first_name'] ?? '') . ' ' . (string) ($staff_member['last_name'] ?? ''));
            $display_name = $languages === '' ? $name : $name . ' - ' . $languages;

            return [
                'staff_id' => (int) ($staff_member['staff_id'] ?? 0),
                'display_name' => $display_name,
            ];
        }, $staff_members);
    }

    private function prepare_active_guides(array $guides): array {
        return array_map(function (array $guide): array {
            $languages = $this->language_labels((string) ($guide['languages'] ?? ''));
            $name = trim((string) ($guide['first_name'] ?? '') . ' ' . (string) ($guide['last_name'] ?? ''));
            $display_name = $languages === '' ? $name : $name . ' - ' . $languages;

            return [
                'guide_id' => (int) ($guide['guide_id'] ?? 0),
                'display_name' => $display_name,
            ];
        }, $guides);
    }

    private function prepare_assignments(array $assignments): array {
        return array_map(function (array $assignment): array {
            $assignment['service_dates_display'] = $this->format_service_dates(
                $assignment['service_start_date'] ?? null,
                $assignment['service_end_date'] ?? null
            );
            $assignment['service_time_display'] = $this->format_service_time(
                $assignment['service_start_time'] ?? null,
                $assignment['service_end_time'] ?? null
            );

            return $assignment;
        }, $assignments);
    }

    private function resolve_product_title(int $product_id): string {
        if ($product_id <= 0) {
            return __('Product unavailable', 'mrhbazhni-booking');
        }

        if (function_exists('wc_get_product')) {
            $product = wc_get_product($product_id);
            if ($product && method_exists($product, 'get_name')) {
                $name = trim((string) $product->get_name());
                if ($name !== '') {
                    return $name;
                }
            }
        }

        if (function_exists('get_the_title')) {
            $title = trim((string) get_the_title($product_id));
            if ($title !== '') {
                return $title;
            }
        }

        return sprintf(
            /* translators: %d: WooCommerce product ID. */
            __('Product #%d', 'mrhbazhni-booking'),
            $product_id
        );
    }

    private function format_trip_dates(string $departure_date, int $duration_minutes): string {
        $start = $this->date_object($departure_date);
        if (!$start || $duration_minutes <= 0 || $duration_minutes % self::MINUTES_PER_DAY !== 0) {
            return __('Invalid duration', 'mrhbazhni-booking');
        }

        $duration_days = (int) ($duration_minutes / self::MINUTES_PER_DAY);
        $end = $start->modify('+' . max(0, $duration_days - 1) . ' days');

        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            return $start->format('Y-m-d');
        }

        return $start->format('Y-m-d') . ' - ' . $end->format('Y-m-d');
    }

    private function format_service_dates($start_date, $end_date): string {
        $start_date = trim((string) $start_date);
        $end_date = trim((string) $end_date);

        if ($start_date === '' && $end_date === '') {
            return __('Whole trip', 'mrhbazhni-booking');
        }

        if ($start_date !== '' && $start_date === $end_date) {
            return $start_date;
        }

        return trim($start_date . ' - ' . $end_date, ' -');
    }

    private function format_service_time($start_time, $end_time): string {
        $start_time = $this->format_time_value($start_time);
        $end_time = $this->format_time_value($end_time);

        if ($start_time === '' && $end_time === '') {
            return '-';
        }

        return trim($start_time . ' - ' . $end_time, ' -');
    }

    private function format_time_value($time): string {
        $time = trim((string) $time);
        return strlen($time) >= 5 ? substr($time, 0, 5) : $time;
    }

    private function language_labels(string $stored_languages): string {
        $decoded = json_decode($stored_languages, true);
        if (!is_array($decoded)) {
            return '';
        }

        $labels = [
            'ar' => __('Arabic', 'mrhbazhni-booking'),
            'en' => __('English', 'mrhbazhni-booking'),
            'fr' => __('French', 'mrhbazhni-booking'),
            'es' => __('Spanish', 'mrhbazhni-booking'),
            'de' => __('German', 'mrhbazhni-booking'),
            'it' => __('Italian', 'mrhbazhni-booking'),
        ];

        $selected = [];
        foreach ($decoded as $code) {
            $code = (string) $code;
            if (isset($labels[$code])) {
                $selected[] = $labels[$code];
            }
        }

        return implode(', ', $selected);
    }

    private function resolve_notice(): array {
        $notice_type = isset($_GET['notice_type']) ? sanitize_key(wp_unslash($_GET['notice_type'])) : '';
        $notice_code = isset($_GET['notice_code']) ? sanitize_key(wp_unslash($_GET['notice_code'])) : '';
        $notice_action = isset($_GET['notice_action']) ? sanitize_key(wp_unslash($_GET['notice_action'])) : '';
        $idempotent = isset($_GET['idempotent']) && $_GET['idempotent'] === '1';

        if (!in_array($notice_type, ['success', 'error'], true) || $notice_code === '') {
            return ['', ''];
        }

        return [$notice_type, $this->notice_message($notice_code, $notice_type, $notice_action, $idempotent)];
    }

    private function resolve_warning_notice(): ?array {
        $warning_code = $_GET['warning_code'] ?? null;
        $notice_type = $_GET['notice_type'] ?? null;
        $notice_code = $_GET['notice_code'] ?? null;
        if (!is_string($warning_code) || !is_string($notice_type) || !is_string($notice_code)) {
            return null;
        }

        if (sanitize_key(wp_unslash($notice_type)) !== 'success'
            || sanitize_key(wp_unslash($notice_code)) !== 'assignment_created'
            || sanitize_key(wp_unslash($warning_code)) !== self::PHONE_MISSING_WARNING) {
            return null;
        }

        return [
            'type' => 'warning',
            'message' => __('Téléphone absent : complétez le profil de ce membre pour faciliter la coordination opérationnelle.', 'mrhbazhni-booking'),
        ];
    }

    private function notice_message(string $code, string $notice_type, string $notice_action = '', bool $idempotent = false): string {
        if ($idempotent && $code === 'assignment_confirmed') {
            return __('This assignment is already confirmed.', 'mrhbazhni-booking');
        }

        if ($idempotent && $code === 'assignment_completed') {
            return __('This assignment is already completed.', 'mrhbazhni-booking');
        }

        if ($idempotent && $code === 'assignment_cancelled') {
            return __('This assignment is already cancelled.', 'mrhbazhni-booking');
        }

        $messages = [
            'assignment_created' => __('Team member assigned successfully.', 'mrhbazhni-booking'),
            'assignment_already_exists' => __('This team member is already assigned to this departure in this role.', 'mrhbazhni-booking'),
            'assignment_service_window_conflict' => __('Une affectation existe déjà pour ce membre et ce rôle avec une autre fenêtre de service ; aucune modification automatique n’a été appliquée.', 'mrhbazhni-booking'),
            'assignment_confirmed' => __('Assignment confirmed successfully.', 'mrhbazhni-booking'),
            'assignment_completed' => __('Assignment completed successfully.', 'mrhbazhni-booking'),
            'assignment_cancelled' => __('Assignment cancelled successfully.', 'mrhbazhni-booking'),
            'assignment_not_found' => __('Assignment not found.', 'mrhbazhni-booking'),
            'assignment_transition_invalid' => __('This assignment cannot be moved to that status.', 'mrhbazhni-booking'),
            'assignment_context_mismatch' => __('This assignment does not belong to the selected departure.', 'mrhbazhni-booking'),
            'invalid_request' => __('Unable to update this assignment.', 'mrhbazhni-booking'),
            'invalid_departure' => __('The selected departure is not valid.', 'mrhbazhni-booking'),
            'departure_not_found' => __('Departure not found.', 'mrhbazhni-booking'),
            'tour_inactive' => __('This tour is not active.', 'mrhbazhni-booking'),
            'departure_not_operational' => __('This departure is not assignable.', 'mrhbazhni-booking'),
            'organized_duration_invalid' => __('The trip duration is not valid for assignment.', 'mrhbazhni-booking'),
            'staff_not_found' => __('Staff member not found.', 'mrhbazhni-booking'),
            'staff_inactive' => __('This staff member is inactive.', 'mrhbazhni-booking'),
            'invalid_staff' => __('Please select a valid staff member.', 'mrhbazhni-booking'),
            'guide_not_found' => __('Guide not found.', 'mrhbazhni-booking'),
            'guide_inactive' => __('This guide is inactive.', 'mrhbazhni-booking'),
            'guide_certification_missing' => __('This guide does not have an eligible verified guide certification.', 'mrhbazhni-booking'),
            'guide_certification_pending' => __('This guide certification is still pending verification.', 'mrhbazhni-booking'),
            'guide_certification_rejected' => __('This guide certification has been rejected.', 'mrhbazhni-booking'),
            'guide_certification_expired' => __('This guide certification has expired.', 'mrhbazhni-booking'),
            'guide_certification_invalid' => __('This guide certification record is invalid.', 'mrhbazhni-booking'),
            'invalid_role' => __('Please select a valid assignment role.', 'mrhbazhni-booking'),
            'service_date_range_incomplete' => __('Service dates must include both a start date and an end date.', 'mrhbazhni-booking'),
            'service_time_range_incomplete' => __('Service times must include both a start time and an end time.', 'mrhbazhni-booking'),
            'service_date_invalid' => __('The service dates are not valid for this departure.', 'mrhbazhni-booking'),
            'service_date_outside_trip' => __('The service dates are outside this trip.', 'mrhbazhni-booking'),
            'service_time_invalid' => __('The service times are not valid.', 'mrhbazhni-booking'),
            'service_time_order_invalid' => __('The service time range is not valid.', 'mrhbazhni-booking'),
            'assignment_already_completed' => __('This team member already has a completed assignment for this role.', 'mrhbazhni-booking'),
            'assignment_cancelled_exists' => __('A cancelled assignment already exists for this team member and role.', 'mrhbazhni-booking'),
            'assignment_create_failed' => __('Unable to assign this team member.', 'mrhbazhni-booking'),
        ];

        if (isset($messages[$code])) {
            return $messages[$code];
        }

        return $notice_type === 'success'
            ? __('Assignment request completed.', 'mrhbazhni-booking')
            : ($notice_action === '' ? __('Unable to assign this team member.', 'mrhbazhni-booking') : __('Unable to update this assignment.', 'mrhbazhni-booking'));
    }

    private function get_staff_service(): CityToursOrganizedOperationalStaffService {
        if ($this->staff_service instanceof CityToursOrganizedOperationalStaffService) {
            return $this->staff_service;
        }

        require_once dirname(__DIR__, 2) . '/includes/class-organized-operational-staff-service.php';

        $this->staff_service = new CityToursOrganizedOperationalStaffService($this->get_staff_repository());

        return $this->staff_service;
    }

    private function get_staff_repository(): CityToursOrganizedOperationalStaffRepository {
        if ($this->staff_repository instanceof CityToursOrganizedOperationalStaffRepository) {
            return $this->staff_repository;
        }

        require_once dirname(__DIR__, 2) . '/includes/class-organized-operational-staff-repository.php';

        $connection = $this->repository->get_connection();
        $this->staff_repository = new CityToursOrganizedOperationalStaffRepository($connection);

        return $this->staff_repository;
    }

    private function date_object(string $date): ?DateTimeImmutable {
        $date_object = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $date_object instanceof DateTimeImmutable && $date_object->format('Y-m-d') === $date ? $date_object : null;
    }

    private function nullable_text_field($value): ?string {
        if ($value === null || !is_scalar($value)) {
            return null;
        }

        $value = sanitize_text_field(wp_unslash($value));
        return $value === '' ? null : $value;
    }

    private function nullable_textarea_field($value): ?string {
        if ($value === null || !is_scalar($value)) {
            return null;
        }

        $value = sanitize_textarea_field(wp_unslash($value));
        return $value === '' ? null : $value;
    }

    private function sanitize_key_field($value): string {
        if ($value === null || !is_scalar($value)) {
            return '';
        }

        return sanitize_key(wp_unslash($value));
    }

    private function current_departure_id(): int {
        return isset($_GET['departure_id']) ? absint($_GET['departure_id']) : 0;
    }

    private function is_post_request(): bool {
        return isset($_SERVER['REQUEST_METHOD']) && strtoupper((string) $_SERVER['REQUEST_METHOD']) === 'POST';
    }

    private function require_permission(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to view departure teams.', 'mrhbazhni-booking'));
        }
    }
}
