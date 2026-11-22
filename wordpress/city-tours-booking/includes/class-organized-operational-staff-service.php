<?php
/**
 * Domain service for Organized Trips operational staff assignments.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-guide-qualification-eligibility.php';

class CityToursOrganizedOperationalStaffService {
    public const ROLE_TRIP_LEADER = 'trip_leader';
    public const ROLE_CERTIFIED_GUIDE = 'certified_guide';
    public const ROLE_DRIVER = 'driver';
    public const ROLE_DRIVER_GUIDE = 'driver_guide';

    public const STATUS_ASSIGNED = 'assigned';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    private const MINUTES_PER_DAY = 1440;

    /**
     * @var CityToursOrganizedOperationalStaffRepository
     */
    private $repository;

    private $guide_eligibility;

    public function __construct(CityToursOrganizedOperationalStaffRepository $repository, ?CityToursGuideQualificationEligibility $guide_eligibility = null) {
        $this->repository = $repository;
        $this->guide_eligibility = $guide_eligibility ?? new CityToursGuideQualificationEligibility();
    }

    public function assign_staff(array $request): array {
        $request['actor_type'] = 'staff';
        $request['actor_id'] = $request['staff_id'] ?? 0;
        return $this->assign_actor($request);
    }

    public function assign_guide(array $request): array {
        $request['actor_type'] = 'guide';
        $request['actor_id'] = $request['guide_id'] ?? 0;
        return $this->assign_actor($request);
    }

    public function assign_actor(array $request): array {
        $normalized = $this->normalize_assignment_request($request);
        if (!$normalized['success']) {
            return $normalized;
        }

        $data = $normalized['data'];
        $context_result = $this->resolve_trip_context($data['departure_id']);
        if (!$context_result['success']) {
            return $context_result;
        }

        $actor_result = $this->validate_actor($data);
        if (!$actor_result['success']) {
            return $actor_result;
        }

        $range_result = $this->validate_service_range($data, $context_result['trip_window']);
        if (!$range_result['success']) {
            return $range_result;
        }

        $existing = $this->repository->get_assignment_by_actor_identity(
            $data['departure_id'],
            $data['actor_type'],
            $data['actor_id'],
            $data['assignment_role']
        );

        if ($existing) {
            $status = strtolower((string) ($existing['status'] ?? ''));
            if (in_array($status, [self::STATUS_ASSIGNED, self::STATUS_CONFIRMED], true)) {
                if (!$this->service_windows_match($range_result, $existing)) {
                    return $this->failure('assignment_service_window_conflict');
                }

                return $this->success('assignment_already_exists', [
                    'assignment_id' => (int) ($existing['assignment_id'] ?? 0),
                    'assignment' => $existing,
                    'trip_window' => $context_result['trip_window'],
                ]);
            }

            if ($status === self::STATUS_COMPLETED) {
                return $this->failure('assignment_already_completed');
            }

            if ($status === self::STATUS_CANCELLED) {
                return $this->failure('assignment_cancelled_exists');
            }

            return $this->failure('assignment_transition_invalid');
        }

        $actor_email = trim((string) ($actor_result['actor']['email'] ?? ''));
        if ($actor_email === '') {
            return $this->failure('actor_email_required');
        }

        if (!is_email($actor_email)) {
            return $this->failure('actor_email_invalid');
        }

        $created = $this->repository->create_assignment([
            'departure_id' => $data['departure_id'],
            'staff_id' => $data['actor_type'] === 'staff' ? $data['actor_id'] : null,
            'guide_id' => $data['actor_type'] === 'guide' ? $data['actor_id'] : null,
            'assignment_role' => $data['assignment_role'],
            'service_start_date' => $range_result['service_start_date'],
            'service_end_date' => $range_result['service_end_date'],
            'service_start_time' => $range_result['service_start_time'],
            'service_end_time' => $range_result['service_end_time'],
            'status' => self::STATUS_ASSIGNED,
            'notes' => $data['notes'],
        ]);

        if (empty($created['success'])) {
            return $this->failure('assignment_create_failed');
        }

        $assignment = $created['assignment'] ?? null;

        if (function_exists('do_action')) {
            try {
                do_action(
                    'ctb_organized_team_assignment_created',
                    $assignment,
                    $context_result['trip_window']
                );
            } catch (Throwable $throwable) {
                if (function_exists('error_log')) {
                    error_log(
                        'MRHBA Organized Team event dispatch failed: '
                        . $throwable->getMessage()
                    );
                }
            }
        }

        $result_data = [
            'assignment_id' => (int) ($created['assignment_id'] ?? 0),
            'assignment' => $assignment,
            'trip_window' => $context_result['trip_window'],
        ];
        if (trim((string) ($actor_result['actor']['phone'] ?? '')) === '') {
            $result_data['warnings'] = ['actor_phone_missing_warning'];
        }

        return $this->success('assignment_created', $result_data);
    }

    public function confirm_assignment(int $assignment_id): array {
        return $this->transition_assignment(
            $assignment_id,
            self::STATUS_CONFIRMED,
            [self::STATUS_ASSIGNED],
            self::STATUS_CONFIRMED,
            'assignment_confirmed'
        );
    }

    public function complete_assignment(int $assignment_id): array {
        return $this->transition_assignment(
            $assignment_id,
            self::STATUS_COMPLETED,
            [self::STATUS_CONFIRMED],
            self::STATUS_COMPLETED,
            'assignment_completed'
        );
    }

    public function cancel_assignment(int $assignment_id): array {
        return $this->transition_assignment(
            $assignment_id,
            self::STATUS_CANCELLED,
            [self::STATUS_ASSIGNED, self::STATUS_CONFIRMED],
            self::STATUS_CANCELLED,
            'assignment_cancelled'
        );
    }

    public function get_departure_team(int $departure_id): array {
        if ($departure_id <= 0) {
            return $this->failure('invalid_departure');
        }

        return $this->success('departure_team_loaded', [
            'departure_id' => $departure_id,
            'assignments' => $this->repository->list_departure_assignments($departure_id),
        ]);
    }

    private function normalize_assignment_request(array $request): array {
        $departure_id = (int) ($request['departure_id'] ?? 0);
        $actor_type = (string) ($request['actor_type'] ?? '');
        $actor_id = (int) ($request['actor_id'] ?? 0);
        $assignment_role = $this->sanitize_key((string) ($request['assignment_role'] ?? ''));

        if ($departure_id <= 0) {
            return $this->failure('invalid_departure');
        }

        if (!in_array($actor_type, ['staff', 'guide'], true)) {
            return $this->failure('invalid_actor_type');
        }

        if ($actor_id <= 0) {
            return $this->failure($actor_type === 'staff' ? 'invalid_staff' : 'invalid_guide');
        }

        if (!in_array($assignment_role, $this->roles(), true)) {
            return $this->failure('invalid_role');
        }

        return $this->success('request_normalized', [
            'data' => [
                'departure_id' => $departure_id,
                'actor_type' => $actor_type,
                'actor_id' => $actor_id,
                'assignment_role' => $assignment_role,
                'service_start_date' => $this->nullable_string($request['service_start_date'] ?? null),
                'service_end_date' => $this->nullable_string($request['service_end_date'] ?? null),
                'service_start_time' => $this->nullable_string($request['service_start_time'] ?? null),
                'service_end_time' => $this->nullable_string($request['service_end_time'] ?? null),
                'notes' => $this->nullable_string($request['notes'] ?? null),
            ],
        ]);
    }

    private function validate_actor(array $data): array {
        $allowed_roles = [
            'staff' => [self::ROLE_DRIVER, self::ROLE_TRIP_LEADER],
            'guide' => [self::ROLE_CERTIFIED_GUIDE, self::ROLE_DRIVER_GUIDE, self::ROLE_TRIP_LEADER],
        ];
        if (!in_array($data['assignment_role'], $allowed_roles[$data['actor_type']], true)) {
            return $this->failure('actor_role_invalid');
        }

        if ($data['actor_type'] === 'staff') {
            $staff = $this->repository->get_staff($data['actor_id']);
            if (!$staff) {
                return $this->failure('staff_not_found');
            }
            return strtolower((string) ($staff['status'] ?? '')) === 'active'
                ? $this->success('actor_eligible', ['actor' => $staff]) : $this->failure('staff_inactive');
        }

        $guide = $this->repository->get_guide($data['actor_id']);
        if (!$guide) {
            return $this->failure('guide_not_found');
        }
        $certification = $this->guide_eligibility->get_certification_status($guide);
        if ($certification['code'] === 'inactive') {
            return $this->failure('guide_inactive');
        }
        // Trip leaders need activity only; driver-guide driving verification is deferred.
        if ($data['assignment_role'] === self::ROLE_TRIP_LEADER || $certification['eligible']) {
            return $this->success('actor_eligible', ['actor' => $guide]);
        }
        $reason = $certification['code'] === 'none' ? 'missing' : $certification['code'];
        return $this->failure('guide_certification_' . $reason);
    }

    private function resolve_trip_context(int $departure_id): array {
        $context = $this->repository->get_departure_context($departure_id);
        if (!$context) {
            return $this->failure('departure_not_found');
        }

        if (strtolower((string) ($context['tour_status'] ?? '')) !== 'active') {
            return $this->failure('tour_inactive');
        }

        if (!in_array(strtolower((string) ($context['departure_status'] ?? '')), ['open', 'confirmed'], true)) {
            return $this->failure('departure_not_operational');
        }

        $duration_minutes = (int) ($context['duration_minutes'] ?? 0);
        if ($duration_minutes <= 0 || $duration_minutes % self::MINUTES_PER_DAY !== 0) {
            return $this->failure('organized_duration_invalid');
        }

        $start_date = (string) ($context['departure_date'] ?? '');
        $start = $this->date_object($start_date);
        if (!$start) {
            return $this->failure('departure_not_found');
        }

        $duration_days = (int) ($duration_minutes / self::MINUTES_PER_DAY);
        $end = $start->modify('+' . max(0, $duration_days - 1) . ' days');

        return $this->success('trip_context_loaded', [
            'context' => $context,
            'trip_window' => [
                'start_date' => $start->format('Y-m-d'),
                'end_date' => $end->format('Y-m-d'),
                'duration_days' => $duration_days,
            ],
        ]);
    }

    private function service_windows_match(array $requested, array $stored): bool {
        foreach ([
            'service_start_date' => false,
            'service_end_date' => false,
            'service_start_time' => true,
            'service_end_time' => true,
        ] as $field => $is_time) {
            $requested_value = $this->normalize_service_window_value($requested[$field] ?? null, $is_time);
            $stored_value = $this->normalize_service_window_value($stored[$field] ?? null, $is_time);
            // Invalid nonblank times must not compare as an absent window.
            if ($requested_value === '' || $stored_value === '' || $requested_value !== $stored_value) {
                return false;
            }
        }

        return true;
    }

    private function normalize_service_window_value($value, bool $is_time): ?string {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return $is_time ? $this->normalize_time($value) : $value;
    }

    private function validate_service_range(array $data, array $trip_window): array {
        $start_date = $data['service_start_date'];
        $end_date = $data['service_end_date'];
        $start_time = $data['service_start_time'];
        $end_time = $data['service_end_time'];

        if (($start_date === null) !== ($end_date === null)) {
            return $this->failure('service_date_range_incomplete');
        }

        if (($start_time === null) !== ($end_time === null)) {
            return $this->failure('service_time_range_incomplete');
        }

        if ($start_date !== null) {
            $start = $this->date_object($start_date);
            $end = $this->date_object($end_date);
            $trip_start = $this->date_object((string) ($trip_window['start_date'] ?? ''));
            $trip_end = $this->date_object((string) ($trip_window['end_date'] ?? ''));

            if (!$start || !$end || !$trip_start || !$trip_end || $start > $end) {
                return $this->failure('service_date_invalid');
            }

            if ($start < $trip_start || $end > $trip_end) {
                return $this->failure('service_date_outside_trip');
            }
        }

        if ($start_time !== null) {
            if ($start_date === null || $end_date === null) {
                return $this->failure('service_date_range_incomplete');
            }

            $normalized_start_time = $this->normalize_time($start_time);
            $normalized_end_time = $this->normalize_time($end_time);
            if ($normalized_start_time === '' || $normalized_end_time === '') {
                return $this->failure('service_time_invalid');
            }

            if ($start_date === $end_date && $normalized_start_time >= $normalized_end_time) {
                return $this->failure('service_time_order_invalid');
            }

            $start_time = $normalized_start_time;
            $end_time = $normalized_end_time;
        }

        return $this->success('service_range_valid', [
            'service_start_date' => $start_date,
            'service_end_date' => $end_date,
            'service_start_time' => $start_time,
            'service_end_time' => $end_time,
        ]);
    }

    private function transition_assignment(int $assignment_id, string $to_status, array $allowed_from, string $idempotent_status, string $success_code): array {
        if ($assignment_id <= 0) {
            return $this->failure('assignment_not_found');
        }

        $assignment = $this->repository->get_assignment($assignment_id);
        if (!$assignment) {
            return $this->failure('assignment_not_found');
        }

        $current_status = strtolower((string) ($assignment['status'] ?? ''));
        if ($current_status === $idempotent_status) {
            return $this->success($success_code, [
                'assignment_id' => $assignment_id,
                'assignment' => $assignment,
            ]);
        }

        if (!in_array($current_status, $allowed_from, true)) {
            return $this->failure('assignment_transition_invalid');
        }

        if (!$this->repository->update_assignment_status($assignment_id, $current_status, $to_status)) {
            return $this->failure('assignment_transition_invalid');
        }

        $updated_assignment = $this->repository->get_assignment(
            $assignment_id
        );

        if (function_exists('do_action')) {
            try {
                do_action(
                    'ctb_organized_team_assignment_status_changed',
                    $updated_assignment,
                    $current_status,
                    $to_status
                );
            } catch (Throwable $throwable) {
                if (function_exists('error_log')) {
                    error_log(
                        'MRHBA Organized Team event dispatch failed: '
                        . $throwable->getMessage()
                    );
                }
            }
        }

        return $this->success($success_code, [
            'assignment_id' => $assignment_id,
            'assignment' => $updated_assignment,
        ]);
    }

    private function roles(): array {
        return [
            self::ROLE_TRIP_LEADER,
            self::ROLE_CERTIFIED_GUIDE,
            self::ROLE_DRIVER,
            self::ROLE_DRIVER_GUIDE,
        ];
    }

    private function date_object(string $date): ?DateTimeImmutable {
        $date_object = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $date_object instanceof DateTimeImmutable && $date_object->format('Y-m-d') === $date ? $date_object : null;
    }

    private function normalize_time(?string $time): string {
        $time = trim((string) $time);
        if (!preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $time, $matches)) {
            return '';
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        $second = isset($matches[3]) ? (int) $matches[3] : 0;

        if ($hour > 23 || $minute > 59 || $second > 59) {
            return '';
        }

        return sprintf('%02d:%02d:%02d', $hour, $minute, $second);
    }

    private function nullable_string($value): ?string {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);
        return $value === '' ? null : $this->sanitize_text($value);
    }

    private function sanitize_key(string $value): string {
        $value = strtolower(trim($value));
        return preg_replace('/[^a-z0-9_]/', '', $value) ?: '';
    }

    private function sanitize_text(string $value): string {
        if (function_exists('sanitize_textarea_field')) {
            return sanitize_textarea_field($value);
        }

        return trim(strip_tags($value));
    }

    private function success(string $code, array $extra = []): array {
        return array_merge([
            'success' => true,
            'code' => $code,
        ], $extra);
    }

    private function failure(string $code): array {
        return [
            'success' => false,
            'code' => $code,
        ];
    }
}
