<?php
/**
 * Organized trip departure capacity and booking hold lifecycle.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripCapacityLockAdapter {
    private const HOLD_TTL_MINUTES = 15;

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
     * Return a read-only capacity snapshot for one organized departure.
     */
    public function get_capacity_snapshot(int $tour_id, int $departure_id): array {
        if ($tour_id <= 0 || $departure_id <= 0 || !$this->has_connection()) {
            return $this->capacity_failure();
        }

        $departure = $this->get_departure($tour_id, $departure_id, false);
        if (!$departure || (int) ($departure['capacity_total'] ?? 0) <= 0) {
            return $this->capacity_failure();
        }

        $snapshot = $this->build_capacity_snapshot($departure);
        if (!$snapshot['success']) {
            return $snapshot;
        }

        $snapshot['available'] = $snapshot['remaining'] > 0;

        return $snapshot;
    }

    /**
     * Validate a departure using the same rules as hold acquisition.
     */
    public function validate_departure(int $tour_id, int $departure_id): array {
        if ($tour_id <= 0 || $departure_id <= 0 || !$this->has_connection()) {
            return ['valid' => false, 'code' => 'invalid_hold_request', 'departure' => null];
        }

        $departure = $this->get_departure($tour_id, $departure_id, false);
        $validation = $this->validate_departure_for_hold($departure, $this->current_datetime());

        return [
            'valid' => (bool) ($validation['valid'] ?? false),
            'code' => (string) ($validation['code'] ?? 'departure_not_found'),
            'departure' => $departure,
        ];
    }

    /**
     * Atomically acquire a future checkout hold for one organized departure.
     */
    public function acquire_hold(int $tour_id, int $departure_id, int $participants, string $session_id = '', string $lock_token = ''): array {
        if ($tour_id <= 0 || $departure_id <= 0 || $participants <= 0 || !$this->has_connection()) {
            return $this->hold_failure('invalid_hold_request');
        }

        if ($lock_token === '') {
            $lock_token = $this->generate_lock_token();
        } elseif (!$this->is_valid_lock_token($lock_token)) {
            return $this->hold_failure('invalid_lock_token');
        }

        $existing = $this->get_hold($lock_token);
        if ($existing) {
            return $this->handle_existing_hold($existing, $tour_id, $departure_id, $participants);
        }

        $db = $this->connection;
        $now = $this->current_datetime();
        $expires_at = $this->datetime_plus_minutes($now, self::HOLD_TTL_MINUTES);

        try {
            $db->begin_transaction();

            $departure = $this->get_departure($tour_id, $departure_id, true);
            $validation = $this->validate_departure_for_hold($departure, $now);
            if (!$validation['valid']) {
                $db->rollback();
                return $this->hold_failure($validation['code']);
            }

            $snapshot = $this->build_capacity_snapshot($departure, $now);
            if (!$snapshot['success']) {
                $db->rollback();
                return $this->hold_failure('capacity_unavailable');
            }

            $remaining_before = (int) $snapshot['remaining'];
            if ($participants > $remaining_before) {
                $db->rollback();
                return [
                    'success' => false,
                    'available' => false,
                    'code' => 'insufficient_capacity',
                    'lock_token' => null,
                    'expires_at' => null,
                    'participants' => $participants,
                    'capacity_total' => (int) $snapshot['capacity_total'],
                    'remaining_before' => $remaining_before,
                    'remaining_after' => $remaining_before,
                ];
            }

            $lock_date = $this->build_lock_datetime($departure);
            $inserted = $this->execute_statement(
                'INSERT INTO booking_locks (tour_id, lock_date, participants_count, lock_token, session_id, expires_at, status) VALUES (?, ?, ?, ?, ?, ?, ?)',
                'isissss',
                [$tour_id, $lock_date, $participants, $lock_token, $session_id, $expires_at, 'active']
            );

            if (!$inserted) {
                $db->rollback();
                return $this->hold_failure('hold_create_failed');
            }

            $db->commit();

            return [
                'success' => true,
                'available' => true,
                'code' => 'hold_acquired',
                'lock_token' => $lock_token,
                'expires_at' => $expires_at,
                'participants' => $participants,
                'capacity_total' => (int) $snapshot['capacity_total'],
                'remaining_before' => $remaining_before,
                'remaining_after' => max(0, $remaining_before - $participants),
            ];
        } catch (Throwable $throwable) {
            $this->rollback_safely();
            $this->log('Hold acquisition failed.');
            return $this->hold_failure('hold_acquisition_failed');
        }
    }

    /**
     * Atomically restore or extend the same-token checkout hold.
     */
    public function reacquire_hold(int $tour_id, int $departure_id, int $participants, string $session_id, string $lock_token): array {
        if ($tour_id <= 0 || $departure_id <= 0 || $participants <= 0 || !$this->has_connection()) {
            return $this->hold_failure('invalid_hold_request');
        }

        if (!$this->is_valid_lock_token($lock_token)) {
            return $this->hold_failure('invalid_lock_token');
        }

        $db = $this->connection;
        $now = $this->current_datetime();
        $expires_at = $this->datetime_plus_minutes($now, self::HOLD_TTL_MINUTES);

        try {
            $db->begin_transaction();

            $departure = $this->get_departure($tour_id, $departure_id, true);
            $validation = $this->validate_departure_for_hold($departure, $now);
            if (!$validation['valid']) {
                $db->rollback();
                return $this->hold_failure($validation['code']);
            }

            $hold = $this->get_hold_for_update($lock_token);
            if ($hold && !$this->hold_is_compatible_with_departure($hold, $tour_id, $departure, $participants)) {
                $db->rollback();
                return $this->hold_failure('hold_token_conflict');
            }

            if ($hold && strtolower((string) ($hold['status'] ?? '')) === 'active' && (string) ($hold['expires_at'] ?? '') > $now) {
                $snapshot = $this->build_capacity_snapshot($departure, $now);
                $remaining_after = $snapshot['success'] ? (int) $snapshot['remaining'] : null;
                $db->commit();

                return [
                    'success' => true,
                    'available' => true,
                    'code' => 'hold_reacquired',
                    'lock_token' => $lock_token,
                    'expires_at' => (string) $hold['expires_at'],
                    'participants' => $participants,
                    'capacity_total' => $snapshot['success'] ? (int) $snapshot['capacity_total'] : null,
                    'remaining_before' => $snapshot['success'] ? $remaining_after + $participants : null,
                    'remaining_after' => $remaining_after,
                ];
            }

            $snapshot = $this->build_capacity_snapshot($departure, $now);
            if (!$snapshot['success']) {
                $db->rollback();
                return $this->hold_failure('capacity_unavailable');
            }

            $remaining_before = (int) $snapshot['remaining'];
            if ($participants > $remaining_before) {
                $db->rollback();
                return [
                    'success' => false,
                    'available' => false,
                    'code' => 'insufficient_capacity',
                    'lock_token' => null,
                    'expires_at' => null,
                    'participants' => $participants,
                    'capacity_total' => (int) $snapshot['capacity_total'],
                    'remaining_before' => $remaining_before,
                    'remaining_after' => $remaining_before,
                ];
            }

            $lock_date = $this->build_lock_datetime($departure);
            if ($hold) {
                $stored = $this->execute_statement(
                    'UPDATE booking_locks SET tour_id = ?, lock_date = ?, participants_count = ?, session_id = ?, expires_at = ?, status = ? WHERE lock_token = ?',
                    'isissss',
                    [$tour_id, $lock_date, $participants, $session_id, $expires_at, 'active', $lock_token]
                );
            } else {
                $stored = $this->execute_statement(
                    'INSERT INTO booking_locks (tour_id, lock_date, participants_count, lock_token, session_id, expires_at, status) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    'isissss',
                    [$tour_id, $lock_date, $participants, $lock_token, $session_id, $expires_at, 'active']
                );
            }

            if (!$stored) {
                $db->rollback();
                return $this->hold_failure('hold_reacquire_failed');
            }

            $db->commit();

            return [
                'success' => true,
                'available' => true,
                'code' => 'hold_reacquired',
                'lock_token' => $lock_token,
                'expires_at' => $expires_at,
                'participants' => $participants,
                'capacity_total' => (int) $snapshot['capacity_total'],
                'remaining_before' => $remaining_before,
                'remaining_after' => max(0, $remaining_before - $participants),
            ];
        } catch (Throwable $throwable) {
            $this->rollback_safely();
            $this->log('Hold reacquisition failed.');
            return $this->hold_failure('hold_reacquire_failed');
        }
    }

    /**
     * Read one persisted hold by token.
     */
    public function get_hold(string $lock_token): ?array {
        if (!$this->is_valid_lock_token($lock_token) || !$this->has_connection()) {
            return null;
        }

        return $this->select_one(
            'SELECT lock_id, tour_id, lock_date, participants_count, lock_token, session_id, expires_at, status, created_at FROM booking_locks WHERE lock_token = ? LIMIT 1',
            's',
            [$lock_token]
        );
    }

    /**
     * Validate that an existing hold still protects a future reservation.
     */
    public function validate_hold(string $lock_token, int $tour_id, int $departure_id, int $participants): array {
        if ($tour_id <= 0 || $departure_id <= 0 || $participants <= 0) {
            return $this->validation_result(false, 'invalid_hold_request');
        }

        $hold = $this->get_hold($lock_token);
        if (!$hold) {
            return $this->validation_result(false, 'hold_not_found');
        }

        $departure = $this->get_departure($tour_id, $departure_id, false);
        if (!$departure) {
            return $this->validation_result(false, 'departure_not_found');
        }

        $now = $this->current_datetime();
        $departure_validation = $this->validate_departure_for_hold($departure, $now);
        if (!$departure_validation['valid']) {
            return $this->validation_result(false, $departure_validation['code']);
        }

        if (strtolower((string) ($hold['status'] ?? '')) !== 'active') {
            return $this->validation_result(false, 'hold_not_active', $hold, $departure);
        }

        if ((string) ($hold['expires_at'] ?? '') <= $now) {
            return $this->validation_result(false, 'hold_expired', $hold, $departure);
        }

        if ((int) ($hold['tour_id'] ?? 0) !== $tour_id) {
            return $this->validation_result(false, 'hold_tour_mismatch', $hold, $departure);
        }

        if ((int) ($hold['participants_count'] ?? 0) !== $participants) {
            return $this->validation_result(false, 'hold_participants_mismatch', $hold, $departure);
        }

        if (!$this->hold_matches_departure_date($hold, $departure)) {
            return $this->validation_result(false, 'hold_departure_mismatch', $hold, $departure);
        }

        return $this->validation_result(true, 'ok', $hold, $departure);
    }

    /**
     * Release an active hold without deleting the row.
     */
    public function release_hold(string $lock_token): bool {
        $hold = $this->get_hold($lock_token);
        if (!$hold) {
            return false;
        }

        $status = strtolower((string) ($hold['status'] ?? ''));
        if ($status === 'released' || $status === 'expired') {
            return true;
        }

        if ($status !== 'active') {
            return true;
        }

        if ((string) ($hold['expires_at'] ?? '') <= $this->current_datetime()) {
            return true;
        }

        return $this->execute_statement(
            'UPDATE booking_locks SET status = ? WHERE lock_token = ? AND status = ?',
            'sss',
            ['released', $lock_token, 'active']
        );
    }

    /**
     * Extend an active, non-expired hold by the standard TTL.
     */
    public function renew_hold(string $lock_token): array {
        $hold = $this->get_hold($lock_token);
        if (!$hold) {
            return $this->renew_failure('hold_not_found');
        }

        if (strtolower((string) ($hold['status'] ?? '')) !== 'active') {
            return $this->renew_failure('hold_not_active');
        }

        $now = $this->current_datetime();
        if ((string) ($hold['expires_at'] ?? '') <= $now) {
            return $this->renew_failure('hold_expired');
        }

        $departure_date = substr((string) ($hold['lock_date'] ?? ''), 0, 10);
        if (!$this->is_valid_date($departure_date)) {
            return $this->renew_failure('hold_departure_mismatch');
        }

        $departure = $this->get_departure_by_tour_date((int) $hold['tour_id'], $departure_date, false);
        if (!$departure) {
            return $this->renew_failure('departure_not_found');
        }

        $db = $this->connection;
        $expires_at = $this->datetime_plus_minutes($now, self::HOLD_TTL_MINUTES);

        try {
            $db->begin_transaction();

            $locked_departure = $this->get_departure((int) $departure['tour_id'], (int) $departure['departure_id'], true);
            $departure_validation = $this->validate_departure_for_hold($locked_departure, $now);
            if (!$departure_validation['valid']) {
                $db->rollback();
                return $this->renew_failure($departure_validation['code']);
            }

            $current_hold = $this->get_hold($lock_token);
            if (!$current_hold || strtolower((string) ($current_hold['status'] ?? '')) !== 'active' || (string) ($current_hold['expires_at'] ?? '') <= $now) {
                $db->rollback();
                return $this->renew_failure('hold_expired');
            }

            if (!$this->hold_matches_departure_date($current_hold, $locked_departure)) {
                $db->rollback();
                return $this->renew_failure('hold_departure_mismatch');
            }

            $renewed = $this->execute_statement(
                'UPDATE booking_locks SET expires_at = ? WHERE lock_token = ? AND status = ? AND expires_at > ?',
                'ssss',
                [$expires_at, $lock_token, 'active', $now]
            );

            if (!$renewed) {
                $db->rollback();
                return $this->renew_failure('hold_renew_failed');
            }

            $db->commit();

            return [
                'success' => true,
                'available' => true,
                'code' => 'hold_renewed',
                'lock_token' => $lock_token,
                'expires_at' => $expires_at,
            ];
        } catch (Throwable $throwable) {
            $this->rollback_safely();
            $this->log('Hold renewal failed.');
            return $this->renew_failure('hold_renew_failed');
        }
    }

    /**
     * Mark stale active holds as expired.
     */
    public function expire_stale_holds(): int {
        if (!$this->has_connection()) {
            return 0;
        }

        $stmt = $this->prepare_statement(
            'UPDATE booking_locks SET status = ? WHERE status = ? AND expires_at <= ?',
            'sss',
            ['expired', 'active', $this->current_datetime()]
        );

        if (!$stmt) {
            return 0;
        }

        $affected = 0;
        if ($stmt->execute()) {
            $affected = max(0, (int) $stmt->affected_rows);
        } else {
            $this->log('Stale hold expiry failed.');
        }

        $stmt->close();

        return $affected;
    }

    private function handle_existing_hold(array $hold, int $tour_id, int $departure_id, int $participants): array {
        $departure = $this->get_departure($tour_id, $departure_id, false);
        if (!$departure) {
            return $this->hold_failure('departure_not_found');
        }

        $now = $this->current_datetime();
        $matches = (int) ($hold['tour_id'] ?? 0) === $tour_id
            && (int) ($hold['participants_count'] ?? 0) === $participants
            && strtolower((string) ($hold['status'] ?? '')) === 'active'
            && (string) ($hold['expires_at'] ?? '') > $now
            && $this->hold_matches_departure_date($hold, $departure);

        if (!$matches) {
            return $this->hold_failure('hold_token_conflict');
        }

        $snapshot = $this->build_capacity_snapshot($departure, $now);
        $remaining_after = $snapshot['success'] ? (int) $snapshot['remaining'] : 0;

        return [
            'success' => true,
            'available' => true,
            'code' => 'hold_acquired',
            'lock_token' => (string) $hold['lock_token'],
            'expires_at' => (string) $hold['expires_at'],
            'participants' => $participants,
            'capacity_total' => $snapshot['success'] ? (int) $snapshot['capacity_total'] : null,
            'remaining_before' => $snapshot['success'] ? $remaining_after + $participants : null,
            'remaining_after' => $remaining_after,
        ];
    }

    private function build_capacity_snapshot(?array $departure, ?string $now = null): array {
        if (!$departure) {
            return $this->capacity_failure();
        }

        $capacity_total = (int) ($departure['capacity_total'] ?? 0);
        if ($capacity_total <= 0) {
            return $this->capacity_failure();
        }

        $departure_id = (int) ($departure['departure_id'] ?? 0);
        $tour_id = (int) ($departure['tour_id'] ?? 0);
        $departure_date = (string) ($departure['departure_date'] ?? '');

        if ($departure_id <= 0 || $tour_id <= 0 || !$this->is_valid_date($departure_date)) {
            return $this->capacity_failure();
        }

        $now = $now ?: $this->current_datetime();
        $confirmed = $this->get_committed_participant_count($departure_id);
        $held = $this->get_active_hold_participant_count($tour_id, $departure_id, $departure_date, $now);

        if ($confirmed === null || $held === null) {
            return $this->capacity_failure();
        }

        $remaining = max(0, $capacity_total - $confirmed - $held);

        return [
            'success' => true,
            'available' => $remaining > 0,
            'code' => 'ok',
            'capacity_total' => $capacity_total,
            'confirmed' => $confirmed,
            'held' => $held,
            'remaining' => $remaining,
        ];
    }

    private function get_departure(int $tour_id, int $departure_id, bool $for_update): ?array {
        $sql = 'SELECT departure_id, tour_id, departure_date, reference_start_time, capacity_total, minimum_to_operate, booking_cutoff_datetime, status, created_at, updated_at FROM tour_departures WHERE departure_id = ? AND tour_id = ? LIMIT 1';
        if ($for_update) {
            $sql .= ' FOR UPDATE';
        }

        return $this->select_one($sql, 'ii', [$departure_id, $tour_id]);
    }

    private function get_departure_by_tour_date(int $tour_id, string $date, bool $for_update): ?array {
        if ($tour_id <= 0 || !$this->is_valid_date($date)) {
            return null;
        }

        $sql = 'SELECT departure_id, tour_id, departure_date, reference_start_time, capacity_total, minimum_to_operate, booking_cutoff_datetime, status, created_at, updated_at FROM tour_departures WHERE tour_id = ? AND departure_date = ? LIMIT 1';
        if ($for_update) {
            $sql .= ' FOR UPDATE';
        }

        return $this->select_one($sql, 'is', [$tour_id, $date]);
    }

    private function get_hold_for_update(string $lock_token): ?array {
        if (!$this->is_valid_lock_token($lock_token) || !$this->has_connection()) {
            return null;
        }

        return $this->select_one(
            'SELECT lock_id, tour_id, lock_date, participants_count, lock_token, session_id, expires_at, status, created_at FROM booking_locks WHERE lock_token = ? LIMIT 1 FOR UPDATE',
            's',
            [$lock_token]
        );
    }

    private function hold_is_compatible_with_departure(array $hold, int $tour_id, array $departure, int $participants): bool {
        return (int) ($hold['tour_id'] ?? 0) === $tour_id
            && (int) ($hold['participants_count'] ?? 0) === $participants
            && $this->hold_matches_departure_date($hold, $departure);
    }

    private function validate_departure_for_hold(?array $departure, string $now): array {
        if (!$departure) {
            return ['valid' => false, 'code' => 'departure_not_found'];
        }

        $status = strtolower((string) ($departure['status'] ?? ''));
        if (!in_array($status, ['open', 'confirmed'], true)) {
            return ['valid' => false, 'code' => $status === 'cancelled' ? 'departure_cancelled' : 'departure_closed'];
        }

        if ((int) ($departure['capacity_total'] ?? 0) <= 0) {
            return ['valid' => false, 'code' => 'capacity_unavailable'];
        }

        $departure_date = (string) ($departure['departure_date'] ?? '');
        if (!$this->is_valid_date($departure_date) || $departure_date < substr($now, 0, 10)) {
            return ['valid' => false, 'code' => 'departure_past'];
        }

        $cutoff = trim((string) ($departure['booking_cutoff_datetime'] ?? ''));
        if ($cutoff !== '' && $cutoff <= $now) {
            return ['valid' => false, 'code' => 'booking_cutoff_reached'];
        }

        return ['valid' => true, 'code' => 'ok'];
    }

    private function get_committed_participant_count(int $departure_id): ?int {
        $row = $this->select_one(
            'SELECT COALESCE(SUM(total_participants), 0) AS participant_count FROM reservations WHERE departure_id = ? AND status IN (?, ?)',
            'iss',
            [$departure_id, 'confirmed', 'completed']
        );

        if ($row === null) {
            return null;
        }

        return (int) ($row['participant_count'] ?? 0);
    }

    private function get_active_hold_participant_count(int $tour_id, int $departure_id, string $departure_date, string $now): ?int {
        [$range_start, $range_end] = $this->lock_date_range($departure_date);

        $row = $this->select_one(
            'SELECT COALESCE(SUM(bl.participants_count), 0) AS participant_count FROM booking_locks bl WHERE bl.tour_id = ? AND bl.lock_date >= ? AND bl.lock_date < ? AND bl.status = ? AND bl.expires_at > ? AND NOT EXISTS (SELECT 1 FROM reservations r WHERE r.reservation_token = bl.lock_token AND r.departure_id = ? AND r.status IN (?, ?))',
            'issssiss',
            [$tour_id, $range_start, $range_end, 'active', $now, $departure_id, 'confirmed', 'completed']
        );

        if ($row === null) {
            return null;
        }

        return (int) ($row['participant_count'] ?? 0);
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

    private function build_lock_datetime(array $departure): string {
        $date = (string) ($departure['departure_date'] ?? '');
        $time = $this->normalize_time((string) ($departure['reference_start_time'] ?? '00:00:00'));

        return $date . ' ' . $time;
    }

    private function normalize_time(string $time): string {
        $time = trim($time);
        if (preg_match('/^\d{2}:\d{2}$/', $time)) {
            return $time . ':00';
        }

        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) {
            return $time;
        }

        return '00:00:00';
    }

    private function lock_date_range(string $departure_date): array {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $departure_date . ' 00:00:00', $this->get_site_timezone());
        if (!$start instanceof DateTimeImmutable) {
            return [$departure_date . ' 00:00:00', $departure_date . ' 23:59:59'];
        }

        return [
            $start->format('Y-m-d H:i:s'),
            $start->modify('+1 day')->format('Y-m-d H:i:s'),
        ];
    }

    private function hold_matches_departure_date(array $hold, array $departure): bool {
        $hold_date = substr((string) ($hold['lock_date'] ?? ''), 0, 10);
        return $this->is_valid_date($hold_date) && $hold_date === (string) ($departure['departure_date'] ?? '');
    }

    private function generate_lock_token(): string {
        try {
            return 'org_' . bin2hex(random_bytes(24));
        } catch (Throwable $throwable) {
            if (function_exists('openssl_random_pseudo_bytes')) {
                return 'org_' . bin2hex(openssl_random_pseudo_bytes(24));
            }

            return 'org_' . hash('sha256', microtime(true) . wp_rand());
        }
    }

    private function is_valid_lock_token(string $lock_token): bool {
        $length = strlen($lock_token);
        return $length >= 16 && $length <= 128 && preg_match('/^[A-Za-z0-9_\-:.]+$/', $lock_token) === 1;
    }

    private function current_datetime(): string {
        return (new DateTimeImmutable('now', $this->get_site_timezone()))->format('Y-m-d H:i:s');
    }

    private function datetime_plus_minutes(string $datetime, int $minutes): string {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $datetime, $this->get_site_timezone());
        if (!$date instanceof DateTimeImmutable) {
            $date = new DateTimeImmutable('now', $this->get_site_timezone());
        }

        return $date->modify('+' . $minutes . ' minutes')->format('Y-m-d H:i:s');
    }

    private function get_site_timezone(): DateTimeZone {
        if (function_exists('wp_timezone')) {
            $timezone = wp_timezone();
            if ($timezone instanceof DateTimeZone) {
                return $timezone;
            }
        }

        if (function_exists('wp_timezone_string')) {
            $timezone_string = wp_timezone_string();
            if ($timezone_string) {
                return new DateTimeZone($timezone_string);
            }
        }

        if (function_exists('get_option')) {
            $timezone_string = get_option('timezone_string');
            if ($timezone_string) {
                return new DateTimeZone($timezone_string);
            }
        }

        return new DateTimeZone('UTC');
    }

    private function is_valid_date(string $date): bool {
        $date_object = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $date_object instanceof DateTimeImmutable && $date_object->format('Y-m-d') === $date;
    }

    private function has_connection(): bool {
        return $this->connection instanceof mysqli;
    }

    private function capacity_failure(): array {
        return [
            'success' => false,
            'available' => false,
            'code' => 'capacity_unavailable',
            'capacity_total' => null,
            'confirmed' => null,
            'held' => null,
            'remaining' => 0,
        ];
    }

    private function hold_failure(string $code): array {
        return [
            'success' => false,
            'available' => false,
            'code' => $code,
            'lock_token' => null,
            'expires_at' => null,
            'participants' => null,
            'capacity_total' => null,
            'remaining_before' => null,
            'remaining_after' => null,
        ];
    }

    private function renew_failure(string $code): array {
        return [
            'success' => false,
            'available' => false,
            'code' => $code,
            'lock_token' => null,
            'expires_at' => null,
        ];
    }

    private function validation_result(bool $valid, string $code, ?array $hold = null, ?array $departure = null): array {
        return [
            'valid' => $valid,
            'code' => $code,
            'message' => $valid ? 'Hold is valid.' : 'Hold is not valid.',
            'hold' => $hold,
            'departure' => $departure,
        ];
    }

    private function rollback_safely(): void {
        if ($this->has_connection()) {
            try {
                $this->connection->rollback();
            } catch (Throwable $throwable) {
                $this->log('Rollback failed.');
            }
        }
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('MRHBA Organized Trip Capacity Lock Adapter: ' . $message);
        }
    }
}
