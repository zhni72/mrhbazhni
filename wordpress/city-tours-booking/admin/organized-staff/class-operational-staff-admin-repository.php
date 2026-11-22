<?php
/**
 * Admin repository for Organized Trips operational staff people.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOperationalStaffAdminRepository {
    /**
     * @var mysqli|null
     */
    private $connection;

    public function __construct(mysqli $connection) {
        $this->connection = $connection;
    }

    public function list_staff(): array {
        return $this->select_all(
            'SELECT staff_id, first_name, last_name, email, phone, languages, status, notes, created_at, updated_at FROM operational_staff ORDER BY last_name ASC, first_name ASC, staff_id ASC'
        );
    }

    public function get_staff(int $staff_id): ?array {
        if ($staff_id <= 0) {
            return null;
        }

        return $this->select_one(
            'SELECT staff_id, first_name, last_name, email, phone, languages, status, notes, created_at, updated_at FROM operational_staff WHERE staff_id = ? LIMIT 1',
            'i',
            [$staff_id]
        );
    }

    public function create_staff(array $data): array {
        $created = $this->execute_statement(
            'INSERT INTO operational_staff (first_name, last_name, email, phone, languages, status, notes) VALUES (?, ?, ?, ?, ?, ?, ?)',
            'sssssss',
            [
                (string) ($data['first_name'] ?? ''),
                (string) ($data['last_name'] ?? ''),
                $data['email'] ?? null,
                $data['phone'] ?? null,
                $data['languages'] ?? null,
                (string) ($data['status'] ?? 'active'),
                $data['notes'] ?? null,
            ]
        );

        if (!$created) {
            return [
                'success' => false,
                'staff_id' => 0,
            ];
        }

        $staff_id = (int) ($this->connection ? $this->connection->insert_id : 0);
        return [
            'success' => $staff_id > 0,
            'staff_id' => $staff_id,
        ];
    }

    public function update_staff(int $staff_id, array $data): bool {
        if ($staff_id <= 0) {
            return false;
        }

        return $this->execute_statement(
            'UPDATE operational_staff SET first_name = ?, last_name = ?, email = ?, phone = ?, languages = ?, status = ?, notes = ? WHERE staff_id = ?',
            'sssssssi',
            [
                (string) ($data['first_name'] ?? ''),
                (string) ($data['last_name'] ?? ''),
                $data['email'] ?? null,
                $data['phone'] ?? null,
                $data['languages'] ?? null,
                (string) ($data['status'] ?? 'active'),
                $data['notes'] ?? null,
                $staff_id,
            ]
        );
    }

    public function set_staff_status(int $staff_id, string $status): bool {
        if ($staff_id <= 0 || !in_array($status, ['active', 'inactive'], true)) {
            return false;
        }

        return $this->execute_statement(
            'UPDATE operational_staff SET status = ? WHERE staff_id = ?',
            'si',
            [$status, $staff_id]
        );
    }

    public function email_exists(string $email, ?int $exclude_staff_id = null): bool {
        $email = trim($email);
        if ($email === '') {
            return false;
        }

        if ($exclude_staff_id && $exclude_staff_id > 0) {
            return $this->select_count_is_positive(
                'SELECT COUNT(*) FROM operational_staff WHERE email = ? AND staff_id <> ?',
                'si',
                [$email, $exclude_staff_id]
            );
        }

        return $this->select_count_is_positive(
            'SELECT COUNT(*) FROM operational_staff WHERE email = ?',
            's',
            [$email]
        );
    }

    private function select_one(string $sql, string $types = '', array $params = []): ?array {
        $rows = $this->select_all($sql, $types, $params);
        return $rows[0] ?? null;
    }

    private function select_all(string $sql, string $types = '', array $params = []): array {
        $stmt = $this->prepare_statement($sql, $types, $params);
        if (!$stmt) {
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
        $stmt = $this->prepare_statement($sql, $types, $params);
        if (!$stmt) {
            return false;
        }

        $success = $stmt->execute();
        if (!$success) {
            $this->log('Database statement execution failed.');
        }

        $stmt->close();
        return $success;
    }

    private function select_count_is_positive(string $sql, string $types = '', array $params = []): bool {
        $stmt = $this->prepare_statement($sql, $types, $params);
        if (!$stmt) {
            return true;
        }

        if (!$stmt->execute()) {
            $this->log('Database statement execution failed.');
            $stmt->close();
            return true;
        }

        $count = 0;
        if (!$stmt->bind_result($count) || !$stmt->fetch()) {
            $this->log('Database statement result fetch failed.');
            $stmt->close();
            return true;
        }

        $stmt->close();
        return (int) $count > 0;
    }

    private function prepare_statement(string $sql, string $types = '', array $params = []): ?mysqli_stmt {
        if (!$this->connection instanceof mysqli) {
            return null;
        }

        $stmt = $this->connection->prepare($sql);
        if (!$stmt) {
            $this->log('Database statement preparation failed.');
            return null;
        }

        if ($types !== '' && !$this->bind_params($stmt, $types, $params)) {
            $stmt->close();
            return null;
        }

        return $stmt;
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
            error_log('MRHBA Organized Staff Admin: ' . $message);
        }
    }
}
