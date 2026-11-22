<?php
/**
 * Read-only admin repository for Organized Trips departure teams.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursDepartureTeamAdminRepository {
    /**
     * @var mysqli|null
     */
    private $connection;

    public function __construct(mysqli $connection) {
        $this->connection = $connection;
    }

    public function get_connection(): ?mysqli {
        return $this->connection instanceof mysqli ? $this->connection : null;
    }

    public function list_departures(): array {
        return $this->select_all(
            "SELECT
                td.departure_id,
                td.tour_id,
                t.wc_product_id,
                td.departure_date,
                td.status AS departure_status,
                t.status AS tour_status,
                t.duration_minutes,
                td.capacity_total,
                COALESCE(team.team_count, 0) AS team_count
            FROM tour_departures td
            INNER JOIN tours t
                ON td.tour_id = t.tour_id
            LEFT JOIN (
                SELECT departure_id, COUNT(*) AS team_count
                FROM organized_staff_assignments
                WHERE status IN ('assigned', 'confirmed')
                GROUP BY departure_id
            ) team
                ON team.departure_id = td.departure_id
            ORDER BY td.departure_date ASC, td.departure_id ASC"
        );
    }

    public function get_departure(int $departure_id): ?array {
        if ($departure_id <= 0) {
            return null;
        }

        return $this->select_one(
            "SELECT
                td.departure_id,
                td.tour_id,
                t.wc_product_id,
                td.departure_date,
                td.status AS departure_status,
                t.status AS tour_status,
                t.duration_minutes,
                td.capacity_total,
                COALESCE(team.team_count, 0) AS team_count
            FROM tour_departures td
            INNER JOIN tours t
                ON td.tour_id = t.tour_id
            LEFT JOIN (
                SELECT departure_id, COUNT(*) AS team_count
                FROM organized_staff_assignments
                WHERE status IN ('assigned', 'confirmed')
                GROUP BY departure_id
            ) team
                ON team.departure_id = td.departure_id
            WHERE td.departure_id = ?
            LIMIT 1",
            'i',
            [$departure_id]
        );
    }

    public function list_active_staff(): array {
        return $this->select_all(
            "SELECT staff_id, first_name, last_name, email, languages
            FROM operational_staff
            WHERE status = ?
            ORDER BY last_name ASC, first_name ASC, staff_id ASC",
            's',
            ['active']
        );
    }

    public function list_active_guides(): array {
        return $this->select_all(
            "SELECT guide_id, first_name, last_name, email, languages
            FROM guides
            WHERE status = ? AND is_active = ?
            ORDER BY last_name ASC, first_name ASC, guide_id ASC",
            'si',
            ['active', 1]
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
            error_log('MRHBA Departure Team Admin: ' . $message);
        }
    }
}
