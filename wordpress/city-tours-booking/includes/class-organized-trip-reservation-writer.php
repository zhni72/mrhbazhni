<?php
/**
 * Organized trip reservation writer.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripReservationWriter {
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
     * Read one reservation by its transaction token.
     */
    public function get_by_token(string $token): ?array {
        if (!$this->is_valid_token($token) || !$this->has_connection()) {
            return null;
        }

        return $this->select_one(
            'SELECT * FROM reservations WHERE reservation_token = ? LIMIT 1',
            's',
            [$token]
        );
    }

    /**
     * Persist a pending organized trip reservation.
     */
    public function create_pending(array $data): array {
        $normalized = $this->normalize_pending_data($data);
        if (!$normalized['valid']) {
            return $this->result(false, $normalized['code']);
        }

        $reservation_data = $normalized['data'];
        $existing = $this->get_by_token($reservation_data['reservation_token']);
        if ($existing) {
            if ($this->is_compatible_pending_reservation($existing, $reservation_data)) {
                return $this->result(true, 'reservation_reused', (int) $existing['reservation_id'], $existing);
            }

            return $this->result(false, 'reservation_token_conflict');
        }

        if (!$this->has_connection()) {
            return $this->result(false, 'database_unavailable');
        }

        $sql = 'INSERT INTO reservations (tour_id, slot_id, reservation_date, departure_id, pickup_id, pickup_label, pickup_time, customer_name, customer_email, customer_phone, adults, children, total_participants, base_price_adult, base_price_child, total_price, currency, status, reservation_token) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
        $params = [
            $reservation_data['tour_id'],
            $reservation_data['slot_id'],
            $reservation_data['reservation_date'],
            $reservation_data['departure_id'],
            $reservation_data['pickup_id'],
            $reservation_data['pickup_label'],
            $reservation_data['pickup_time'],
            $reservation_data['customer_name'],
            $reservation_data['customer_email'],
            $reservation_data['customer_phone'],
            $reservation_data['adults'],
            $reservation_data['children'],
            $reservation_data['total_participants'],
            $reservation_data['base_price_adult'],
            $reservation_data['base_price_child'],
            $reservation_data['total_price'],
            $reservation_data['currency'],
            $reservation_data['status'],
            $reservation_data['reservation_token'],
        ];

        $stmt = $this->prepare_statement($sql, 'iisiisssssiiidddsss', $params);
        if (!$stmt) {
            return $this->result(false, 'reservation_create_failed');
        }

        $inserted = $stmt->execute();
        $reservation_id = $inserted ? (int) $stmt->insert_id : 0;
        $stmt->close();

        if ($inserted && $reservation_id > 0) {
            $reservation = $this->get_by_token($reservation_data['reservation_token']);
            return $this->result(true, 'reservation_created', $reservation_id, $reservation);
        }

        $existing_after_race = $this->get_by_token($reservation_data['reservation_token']);
        if ($existing_after_race && $this->is_compatible_pending_reservation($existing_after_race, $reservation_data)) {
            return $this->result(true, 'reservation_reused', (int) $existing_after_race['reservation_id'], $existing_after_race);
        }

        return $this->result(false, 'reservation_create_failed');
    }

    /**
     * Cancel a pending reservation by token.
     */
    public function cancel_pending_by_token(string $token): bool {
        if (!$this->is_valid_token($token) || !$this->has_connection()) {
            return false;
        }

        $reservation = $this->get_by_token($token);
        if (!$reservation) {
            return false;
        }

        $status = strtolower((string) ($reservation['status'] ?? ''));
        if ($status === 'cancelled') {
            return true;
        }

        if ($status !== 'pending') {
            return false;
        }

        return $this->execute_statement(
            'UPDATE reservations SET status = ? WHERE reservation_token = ? AND status = ?',
            'sss',
            ['cancelled', $token, 'pending']
        );
    }

    private function normalize_pending_data(array $data): array {
        $required = [
            'tour_id',
            'slot_id',
            'reservation_date',
            'departure_id',
            'pickup_id',
            'pickup_label',
            'pickup_time',
            'adults',
            'children',
            'total_participants',
            'base_price_adult',
            'base_price_child',
            'total_price',
            'reservation_token',
        ];

        foreach ($required as $key) {
            if (!array_key_exists($key, $data)) {
                return ['valid' => false, 'code' => 'missing_' . $key, 'data' => null];
            }
        }

        $tour_id = (int) $data['tour_id'];
        $slot_id = (int) $data['slot_id'];
        $departure_id = (int) $data['departure_id'];
        $pickup_id = (int) $data['pickup_id'];
        $reservation_date = (string) $data['reservation_date'];
        $adults = (int) $data['adults'];
        $children = (int) $data['children'];
        $total_participants = (int) $data['total_participants'];
        $base_price_adult = $this->to_price($data['base_price_adult']);
        $base_price_child = $this->to_price($data['base_price_child']);
        $total_price = $this->to_price($data['total_price']);
        $reservation_token = (string) $data['reservation_token'];

        if ($tour_id <= 0 || $slot_id <= 0 || $departure_id <= 0 || $pickup_id <= 0) {
            return ['valid' => false, 'code' => 'invalid_ids', 'data' => null];
        }

        if (!$this->is_valid_date($reservation_date)) {
            return ['valid' => false, 'code' => 'invalid_reservation_date', 'data' => null];
        }

        if ($adults < 1 || $children < 0 || $total_participants !== ($adults + $children) || $total_participants <= 0) {
            return ['valid' => false, 'code' => 'invalid_participants', 'data' => null];
        }

        if ($base_price_adult === null || $base_price_child === null || $total_price === null || $base_price_adult < 0 || $base_price_child < 0 || $total_price <= 0) {
            return ['valid' => false, 'code' => 'invalid_price', 'data' => null];
        }

        if (!$this->is_valid_token($reservation_token)) {
            return ['valid' => false, 'code' => 'invalid_reservation_token', 'data' => null];
        }

        return [
            'valid' => true,
            'code' => 'ok',
            'data' => [
                'tour_id' => $tour_id,
                'slot_id' => $slot_id,
                'reservation_date' => $reservation_date,
                'departure_id' => $departure_id,
                'pickup_id' => $pickup_id,
                'pickup_label' => sanitize_text_field((string) $data['pickup_label']),
                'pickup_time' => sanitize_text_field((string) $data['pickup_time']),
                'customer_name' => 'À compléter au checkout',
                'customer_email' => 'temp@example.com',
                'customer_phone' => '',
                'adults' => $adults,
                'children' => $children,
                'total_participants' => $total_participants,
                'base_price_adult' => $base_price_adult,
                'base_price_child' => $base_price_child,
                'total_price' => $total_price,
                'currency' => 'EUR',
                'status' => 'pending',
                'reservation_token' => sanitize_text_field($reservation_token),
            ],
        ];
    }

    private function is_compatible_pending_reservation(array $existing, array $expected): bool {
        if (strtolower((string) ($existing['status'] ?? '')) !== 'pending') {
            return false;
        }

        $checks = [
            'tour_id',
            'departure_id',
            'slot_id',
            'pickup_id',
            'adults',
            'children',
            'total_participants',
        ];

        foreach ($checks as $key) {
            if ((int) ($existing[$key] ?? 0) !== (int) $expected[$key]) {
                return false;
            }
        }

        return (string) ($existing['reservation_date'] ?? '') === $expected['reservation_date'];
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

    private function prepare_statement(string $sql, string $types = '', array $params = []): ?mysqli_stmt {
        if (!$this->has_connection()) {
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
        $refs[] = &$types;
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

    private function to_price($value): ?float {
        if (!is_numeric($value)) {
            return null;
        }

        return round((float) $value, 2);
    }

    private function is_valid_token(string $token): bool {
        $length = strlen($token);
        return $length > 0 && $length <= 100 && preg_match('/^[A-Za-z0-9_\-:.]+$/', $token) === 1;
    }

    private function is_valid_date(string $date): bool {
        $date_object = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $date_object instanceof DateTimeImmutable && $date_object->format('Y-m-d') === $date;
    }

    private function has_connection(): bool {
        return $this->connection instanceof mysqli;
    }

    private function result(bool $success, string $code, ?int $reservation_id = null, ?array $reservation = null): array {
        return [
            'success' => $success,
            'code' => $code,
            'reservation_id' => $reservation_id,
            'reservation' => $reservation,
        ];
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('MRHBA Organized Trip Reservation Writer: ' . $message);
        }
    }
}
