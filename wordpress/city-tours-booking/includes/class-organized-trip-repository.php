<?php
/**
 * Read-only database access for organized trips.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripRepository {
    /**
     * @var mysqli|null
     */
    private $connection;

    /**
     * @param mysqli|null $connection Optional connection injection for tests.
     */
    public function __construct($connection = null) {
        if ($connection instanceof mysqli) {
            $this->connection = $connection;
            return;
        }

        if (class_exists('CityToursExternalDB')) {
            $db = CityToursExternalDB::get_connection();
            $this->connection = ($db instanceof mysqli) ? $db : null;
        }
    }

    /**
     * Get one active tour by its external tour id.
     */
    public function get_tour_by_id(int $tour_id): ?array {
        if ($tour_id <= 0) {
            return null;
        }

        return $this->select_one(
            'SELECT * FROM tours WHERE tour_id = ? AND status = ? LIMIT 1',
            'is',
            [$tour_id, 'active']
        );
    }

    /**
     * Get the uniquely mapped active tour for a WooCommerce product id.
     */
    public function get_tour_by_product_id(int $product_id): ?array {
        if ($product_id <= 0) {
            return null;
        }

        $rows = $this->select_all(
            'SELECT * FROM tours WHERE wc_product_id = ? AND status = ? LIMIT 2',
            'is',
            [$product_id, 'active']
        );

        if (count($rows) === 1) {
            return $rows[0];
        }

        if (count($rows) > 1) {
            $this->log('Ambiguous organized trip product mapping detected.');
        }

        return null;
    }

    /**
     * Get a departure, validating ownership by tour id.
     */
    public function get_departure(int $tour_id, int $departure_id): ?array {
        if ($tour_id <= 0 || $departure_id <= 0) {
            return null;
        }

        return $this->select_one(
            'SELECT departure_id, tour_id, departure_date, reference_start_time, capacity_total, minimum_to_operate, booking_cutoff_datetime, status, created_at, updated_at FROM tour_departures WHERE departure_id = ? AND tour_id = ? LIMIT 1',
            'ii',
            [$departure_id, $tour_id]
        );
    }

    /**
     * Get the departure for a tour/date pair.
     */
    public function get_departure_by_tour_date(int $tour_id, string $date): ?array {
        if ($tour_id <= 0 || !$this->is_valid_date($date)) {
            return null;
        }

        return $this->select_one(
            'SELECT departure_id, tour_id, departure_date, reference_start_time, capacity_total, minimum_to_operate, booking_cutoff_datetime, status, created_at, updated_at FROM tour_departures WHERE tour_id = ? AND departure_date = ? LIMIT 1',
            'is',
            [$tour_id, $date]
        );
    }

    /**
     * Get future departures from a starting date.
     */
    public function get_future_departures(int $tour_id, string $from_date): array {
        if ($tour_id <= 0 || !$this->is_valid_date($from_date)) {
            return [];
        }

        return $this->select_all(
            'SELECT departure_id, tour_id, departure_date, reference_start_time, capacity_total, minimum_to_operate, booking_cutoff_datetime, status, created_at, updated_at FROM tour_departures WHERE tour_id = ? AND departure_date >= ? ORDER BY departure_date ASC, reference_start_time ASC',
            'is',
            [$tour_id, $from_date]
        );
    }

    /**
     * Get active pickup points for a tour.
     */
    public function get_active_pickup_points(int $tour_id): array {
        if ($tour_id <= 0) {
            return [];
        }

        return $this->select_all(
            'SELECT pickup_id, tour_id, city, meeting_point, address, pickup_time, arrival_before_minutes, note, sort_order, status, created_at, updated_at FROM tour_pickup_points WHERE tour_id = ? AND status = ? ORDER BY sort_order ASC, pickup_time ASC, pickup_id ASC',
            'is',
            [$tour_id, 'active']
        );
    }

    /**
     * Get one active pickup point, validating ownership by tour id.
     */
    public function get_pickup_point(int $tour_id, int $pickup_id): ?array {
        if ($tour_id <= 0 || $pickup_id <= 0) {
            return null;
        }

        return $this->select_one(
            'SELECT pickup_id, tour_id, city, meeting_point, address, pickup_time, arrival_before_minutes, note, sort_order, status, created_at, updated_at FROM tour_pickup_points WHERE pickup_id = ? AND tour_id = ? AND status = ? LIMIT 1',
            'iis',
            [$pickup_id, $tour_id, 'active']
        );
    }

    /**
     * Get the first compatible active slot for technical reservation compatibility.
     */
    public function get_internal_slot(int $tour_id, string $date): ?array {
        if ($tour_id <= 0 || !$this->is_valid_date($date)) {
            return null;
        }

        $slots = $this->select_all(
            'SELECT slot_id, tour_id, start_time, end_time, week_days, status FROM time_slots WHERE tour_id = ? AND status = ? ORDER BY start_time ASC, slot_id ASC',
            'is',
            [$tour_id, 'active']
        );

        foreach ($slots as $slot) {
            if ($this->week_days_match_date($slot['week_days'] ?? '', $date)) {
                return $slot;
            }
        }

        return null;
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
        $fields = $metadata->fetch_fields();

        foreach ($fields as $field) {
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

    private function is_valid_date(string $date): bool {
        $date_object = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $date_object instanceof DateTimeImmutable && $date_object->format('Y-m-d') === $date;
    }

    private function week_days_match_date($week_days, string $date): bool {
        $week_days = trim((string) $week_days);
        if ($week_days === '' || $week_days === '*' || strtolower($week_days) === 'all') {
            return true;
        }

        $date_object = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$date_object instanceof DateTimeImmutable) {
            return false;
        }

        $iso_day = (int) $date_object->format('N');
        $php_day = (int) $date_object->format('w');
        $decoded = json_decode($week_days, true);
        $tokens = is_array($decoded) ? $decoded : preg_split('/[\s,|]+/', strtolower($week_days), -1, PREG_SPLIT_NO_EMPTY);

        if (empty($tokens)) {
            return true;
        }

        $day_names = [
            'monday' => 1,
            'mon' => 1,
            'tuesday' => 2,
            'tue' => 2,
            'wednesday' => 3,
            'wed' => 3,
            'thursday' => 4,
            'thu' => 4,
            'friday' => 5,
            'fri' => 5,
            'saturday' => 6,
            'sat' => 6,
            'sunday' => 7,
            'sun' => 7,
        ];

        foreach ($tokens as $token) {
            $token = strtolower(trim((string) $token, " \t\n\r\0\x0B\"'[]"));
            if ($token === '') {
                continue;
            }

            if (is_numeric($token)) {
                $day = (int) $token;
                if (($day === 0 && $php_day === 0) || ($day >= 1 && $day <= 7 && $day === $iso_day)) {
                    return true;
                }
                continue;
            }

            if (isset($day_names[$token]) && $day_names[$token] === $iso_day) {
                return true;
            }
        }

        return false;
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('MRHBA Organized Trip Repository: ' . $message);
        }
    }
}
