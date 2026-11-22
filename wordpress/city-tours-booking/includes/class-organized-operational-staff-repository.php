<?php
/**
 * Database access for Organized Trips operational staff.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-guide-qualification-eligibility.php';

class CityToursOrganizedOperationalStaffRepository {
    /**
     * @var mysqli|null
     */
    private $connection;

    public function __construct(mysqli $connection) {
        $this->connection = $connection;
    }

    public function get_staff(int $staff_id): ?array {
        if ($staff_id <= 0) {
            return null;
        }

        return $this->select_one(
            'SELECT staff_id, first_name, last_name, email, phone, languages, capabilities, qualifications, status, notes, created_at, updated_at FROM operational_staff WHERE staff_id = ? LIMIT 1',
            'i',
            [$staff_id]
        );
    }

    public function get_active_staff(int $staff_id): ?array {
        if ($staff_id <= 0) {
            return null;
        }

        return $this->select_one(
            'SELECT staff_id, first_name, last_name, email, phone, languages, capabilities, qualifications, status, notes, created_at, updated_at FROM operational_staff WHERE staff_id = ? AND status = ? LIMIT 1',
            'is',
            [$staff_id, 'active']
        );
    }

    public function get_guide(int $guide_id): ?array {
        if ($guide_id <= 0) {
            return null;
        }

        return $this->select_one(
            'SELECT guide_id, first_name, last_name, email, phone, languages, status, is_active, qualifications FROM guides WHERE guide_id = ? LIMIT 1',
            'i',
            [$guide_id]
        );
    }

    public function get_active_guide(int $guide_id): ?array {
        $guide = $this->get_guide($guide_id);
        if (!$guide) {
            return null;
        }
        $eligibility = new CityToursGuideQualificationEligibility();
        return $eligibility->get_certification_status($guide)['code'] === 'inactive' ? null : $guide;
    }

    public function get_departure_context(int $departure_id): ?array {
        if ($departure_id <= 0) {
            return null;
        }

        return $this->select_one(
            'SELECT td.departure_id, td.tour_id, td.departure_date, td.status AS departure_status, t.duration_minutes, t.status AS tour_status FROM tour_departures td INNER JOIN tours t ON td.tour_id = t.tour_id WHERE td.departure_id = ? LIMIT 1',
            'i',
            [$departure_id]
        );
    }

    public function list_departure_assignments(int $departure_id): array {
        if ($departure_id <= 0) {
            return [];
        }

        return $this->select_all(
            "SELECT osa.assignment_id, osa.departure_id, osa.staff_id, osa.guide_id, osa.assignment_role,
                osa.service_start_date, osa.service_end_date, osa.service_start_time, osa.service_end_time,
                osa.status, osa.notes, osa.created_at, osa.updated_at,
                CASE WHEN osa.staff_id IS NOT NULL AND osa.guide_id IS NULL THEN 'staff'
                     WHEN osa.guide_id IS NOT NULL AND osa.staff_id IS NULL THEN 'guide' END AS actor_type,
                COALESCE(osa.staff_id, osa.guide_id) AS actor_id,
                COALESCE(os.first_name, g.first_name) AS actor_first_name,
                COALESCE(os.last_name, g.last_name) AS actor_last_name,
                COALESCE(os.email, g.email) AS actor_email,
                COALESCE(os.status, g.status) AS actor_status,
                COALESCE(os.first_name, g.first_name) AS first_name,
                COALESCE(os.last_name, g.last_name) AS last_name,
                COALESCE(os.email, g.email) AS email, COALESCE(os.phone, g.phone) AS phone,
                COALESCE(os.languages, g.languages) AS languages,
                os.capabilities, NULL AS qualifications, os.status AS staff_status
             FROM organized_staff_assignments osa
             LEFT JOIN operational_staff os ON osa.staff_id = os.staff_id AND osa.guide_id IS NULL
             LEFT JOIN guides g ON osa.guide_id = g.guide_id AND osa.staff_id IS NULL
             WHERE osa.departure_id = ?
             ORDER BY osa.assignment_role ASC, last_name ASC, first_name ASC, osa.assignment_id ASC",
            'i',
            [$departure_id]
        );
    }

    public function get_assignment(int $assignment_id): ?array {
        if ($assignment_id <= 0) {
            return null;
        }

        return $this->select_one(
            'SELECT assignment_id, departure_id, staff_id, guide_id, assignment_role, service_start_date, service_end_date, service_start_time, service_end_time, status, notes, created_at, updated_at FROM organized_staff_assignments WHERE assignment_id = ? LIMIT 1',
            'i',
            [$assignment_id]
        );
    }

    public function get_assignment_by_identity(int $departure_id, int $staff_id, string $assignment_role): ?array {
        return $this->get_assignment_by_actor_identity($departure_id, 'staff', $staff_id, $assignment_role);
    }

    public function get_assignment_by_actor_identity(int $departure_id, string $actor_type, int $actor_id, string $assignment_role): ?array {
        if ($departure_id <= 0 || $actor_id <= 0 || $assignment_role === '' || !in_array($actor_type, ['staff', 'guide'], true)) {
            return null;
        }

        $actor_column = $actor_type === 'staff' ? 'staff_id' : 'guide_id';
        $other_column = $actor_type === 'staff' ? 'guide_id' : 'staff_id';
        return $this->select_one(
            'SELECT assignment_id, departure_id, staff_id, guide_id, assignment_role, service_start_date, service_end_date, service_start_time, service_end_time, status, notes, created_at, updated_at FROM organized_staff_assignments WHERE departure_id = ? AND ' . $actor_column . ' = ? AND ' . $other_column . ' IS NULL AND assignment_role = ? LIMIT 1',
            'iis',
            [$departure_id, $actor_id, $assignment_role]
        );
    }

    public function create_assignment(array $data): array {
        $staff_id = isset($data['staff_id']) ? (int) $data['staff_id'] : null;
        $guide_id = isset($data['guide_id']) ? (int) $data['guide_id'] : null;
        if (($staff_id === null) === ($guide_id === null)
            || ($staff_id !== null && $staff_id <= 0) || ($guide_id !== null && $guide_id <= 0)) {
            return ['success' => false, 'assignment_id' => 0, 'assignment' => null];
        }

        $stored = $this->execute_statement(
            'INSERT INTO organized_staff_assignments (departure_id, staff_id, guide_id, assignment_role, service_start_date, service_end_date, service_start_time, service_end_time, status, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'iiisssssss',
            [
                (int) ($data['departure_id'] ?? 0),
                $staff_id,
                $guide_id,
                (string) ($data['assignment_role'] ?? ''),
                $data['service_start_date'] ?? null,
                $data['service_end_date'] ?? null,
                $data['service_start_time'] ?? null,
                $data['service_end_time'] ?? null,
                (string) ($data['status'] ?? 'assigned'),
                $data['notes'] ?? null,
            ]
        );

        if (!$stored) {
            return [
                'success' => false,
                'assignment_id' => 0,
                'assignment' => null,
            ];
        }

        $assignment_id = (int) ($this->connection ? $this->connection->insert_id : 0);
        return [
            'success' => $assignment_id > 0,
            'assignment_id' => $assignment_id,
            'assignment' => $assignment_id > 0 ? $this->get_assignment($assignment_id) : null,
        ];
    }

    public function update_assignment_status(int $assignment_id, string $from_status, string $to_status): bool {
        if ($assignment_id <= 0 || $from_status === '' || $to_status === '') {
            return false;
        }

        return $this->execute_statement(
            'UPDATE organized_staff_assignments SET status = ? WHERE assignment_id = ? AND status = ?',
            'sis',
            [$to_status, $assignment_id, $from_status]
        );
    }

    private function select_one(string $sql, string $types = '', array $params = []): ?array {
        $rows = $this->select_all($sql, $types, $params);
        return $rows[0] ?? null;
    }

    private function select_all(string $sql, string $types = '', array $params = []): array {
        if (!$this->connection instanceof mysqli) {
            return [];
        }

        $stmt = $this->connection->prepare($sql);
        if (!$stmt) {
            $this->log('Database statement preparation failed.');
            return [];
        }

        if ($types !== '' && !$this->bind_params($stmt, $types, $params)) {
            $stmt->close();
            return [];
        }

        if (!$stmt->execute()) {
            $this->log('Database statement execution failed.');
            $stmt->close();
            return [];
        }

        $rows = $this->fetch_assoc_rows($stmt);
        $stmt->close();

        return $rows;
    }

    private function execute_statement(string $sql, string $types = '', array $params = []): bool {
        if (!$this->connection instanceof mysqli) {
            return false;
        }

        $stmt = $this->connection->prepare($sql);
        if (!$stmt) {
            $this->log('Database statement preparation failed.');
            return false;
        }

        if ($types !== '' && !$this->bind_params($stmt, $types, $params)) {
            $stmt->close();
            return false;
        }

        $success = $stmt->execute();
        $affected_rows = $stmt->affected_rows;
        if (!$success) {
            $this->log('Database statement execution failed.');
        }

        $stmt->close();
        return $success && $affected_rows > 0;
    }

    private function bind_params(mysqli_stmt $stmt, string $types, array $params): bool {
        if (strlen($types) !== count($params)) {
            $this->log('Database statement parameter mismatch.');
            return false;
        }

        $refs = [];
        $refs[] = $types;
        foreach ($params as $key => $value) {
            $refs[] = &$params[$key];
        }

        return call_user_func_array([$stmt, 'bind_param'], $refs);
    }

    private function fetch_assoc_rows(mysqli_stmt $stmt): array {
        if (method_exists($stmt, 'get_result')) {
            $result = $stmt->get_result();
            if ($result instanceof mysqli_result) {
                $rows = [];
                while ($row = $result->fetch_assoc()) {
                    $rows[] = $row;
                }
                $result->free();
                return $rows;
            }
        }

        $metadata = $stmt->result_metadata();
        if (!$metadata instanceof mysqli_result) {
            return [];
        }

        $row = [];
        $refs = [];
        foreach ($metadata->fetch_fields() as $field) {
            $row[$field->name] = null;
            $refs[] = &$row[$field->name];
        }

        call_user_func_array([$stmt, 'bind_result'], $refs);

        $rows = [];
        while ($stmt->fetch()) {
            $rows[] = array_map(static function ($value) {
                return $value;
            }, $row);
        }

        $metadata->free();
        return $rows;
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('MRHBA Organized Operational Staff Repository: ' . $message);
        }
    }
}
