<?php
/**
 * Organized trip reservation lifecycle transitions for WooCommerce orders.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripOrderLifecycleService {
    /**
     * @var mysqli|null
     */
    private $connection;

    /**
     * @var CityToursOrganizedTripCapacityLockAdapter
     */
    private $capacity_lock_adapter;

    public function __construct($connection, CityToursOrganizedTripCapacityLockAdapter $capacity_lock_adapter) {
        $this->connection = ($connection instanceof mysqli) ? $connection : null;
        $this->capacity_lock_adapter = $capacity_lock_adapter;
    }

    public function link_reservation_to_order(array $data): array {
        $normalized = $this->normalize_link_data($data);
        if (!$normalized['valid']) {
            return $this->failure($normalized['code']);
        }

        if (!$this->has_connection()) {
            return $this->failure('database_unavailable');
        }

        $data = $normalized['data'];
        $db = $this->connection;

        try {
            $db->begin_transaction();

            $reservation = $this->get_reservation_for_update($data['reservation_id']);
            $validation = $this->validate_reservation_for_link($reservation, $data);
            if (!$validation['valid']) {
                $db->rollback();
                return $this->failure($validation['code']);
            }

            $current_order_id = (int) ($reservation['woocommerce_order_id'] ?? 0);
            $current_product_id = (int) ($reservation['woocommerce_product_id'] ?? 0);

            if ($current_order_id !== $data['order_id'] || $current_product_id !== $data['product_id']) {
                $linked = $this->execute_statement(
                    'UPDATE reservations SET woocommerce_order_id = ?, woocommerce_product_id = ?, customer_name = ?, customer_email = ?, customer_phone = ? WHERE reservation_id = ?',
                    'iisssi',
                    [
                        $data['order_id'],
                        $data['product_id'],
                        $data['customer_name'],
                        $data['customer_email'],
                        $data['customer_phone'],
                        $data['reservation_id'],
                    ]
                );

                if (!$linked) {
                    $db->rollback();
                    return $this->failure('reservation_link_failed');
                }
            }

            $db->commit();

            return $this->success('reservation_linked');
        } catch (Throwable $throwable) {
            $this->rollback_safely();
            $this->log('Reservation link failed.');
            return $this->failure('reservation_link_failed');
        }
    }

    public function confirm_reservation_for_order(int $reservation_id, int $order_id): array {
        if ($reservation_id <= 0 || $order_id <= 0 || !$this->has_connection()) {
            return $this->failure('invalid_confirm_request');
        }

        $db = $this->connection;
        $reservation_token = '';

        try {
            $db->begin_transaction();

            $reservation = $this->get_reservation_for_update($reservation_id);
            $validation = $this->validate_reservation_belongs_to_order($reservation, $order_id);
            if (!$validation['valid']) {
                $db->rollback();
                return $this->failure($validation['code']);
            }

            $status = strtolower((string) ($reservation['status'] ?? ''));
            if ($status === 'cancelled') {
                $db->rollback();
                return $this->failure('reservation_cancelled');
            }

            $reservation_token = (string) ($reservation['reservation_token'] ?? '');

            if ($status === 'pending') {
                $confirmed = $this->execute_statement(
                    'UPDATE reservations SET status = ? WHERE reservation_id = ? AND woocommerce_order_id = ? AND status = ?',
                    'siis',
                    ['confirmed', $reservation_id, $order_id, 'pending']
                );

                if (!$confirmed) {
                    $db->rollback();
                    return $this->failure('reservation_confirm_failed');
                }

                $db->commit();
                return $this->release_hold_after_success($reservation_token, 'reservation_confirmed');
            }

            if ($status === 'confirmed') {
                $db->commit();
                return $this->release_hold_after_success($reservation_token, 'reservation_confirmed');
            }

            if ($status === 'completed') {
                $db->commit();
                return $this->release_hold_after_success($reservation_token, 'reservation_completed_noop');
            }

            $db->rollback();
            return $this->failure('reservation_status_invalid');
        } catch (Throwable $throwable) {
            $this->rollback_safely();
            $this->log('Reservation confirmation failed.');
            return $this->failure('reservation_confirm_failed');
        }
    }

    public function complete_reservation_for_order(int $reservation_id, int $order_id): array {
        if ($reservation_id <= 0 || $order_id <= 0 || !$this->has_connection()) {
            return $this->failure('invalid_complete_request');
        }

        $db = $this->connection;
        $reservation_token = '';

        try {
            $db->begin_transaction();

            $reservation = $this->get_reservation_for_update($reservation_id);
            $validation = $this->validate_reservation_belongs_to_order($reservation, $order_id);
            if (!$validation['valid']) {
                $db->rollback();
                return $this->failure($validation['code']);
            }

            $status = strtolower((string) ($reservation['status'] ?? ''));
            $reservation_token = (string) ($reservation['reservation_token'] ?? '');

            if ($status === 'confirmed') {
                $completed = $this->execute_statement(
                    'UPDATE reservations SET status = ? WHERE reservation_id = ? AND woocommerce_order_id = ? AND status = ?',
                    'siis',
                    ['completed', $reservation_id, $order_id, 'confirmed']
                );

                if (!$completed) {
                    $db->rollback();
                    return $this->failure('reservation_complete_failed');
                }

                $db->commit();
                return $this->release_hold_after_success($reservation_token, 'reservation_completed');
            }

            if ($status === 'completed') {
                $db->commit();
                return $this->release_hold_after_success($reservation_token, 'reservation_completed_noop');
            }

            $db->rollback();
            if ($status === 'pending') {
                return $this->failure('reservation_not_confirmed');
            }

            if ($status === 'cancelled') {
                return $this->failure('reservation_cancelled');
            }

            return $this->failure('reservation_status_invalid');
        } catch (Throwable $throwable) {
            $this->rollback_safely();
            $this->log('Reservation completion failed.');
            return $this->failure('reservation_complete_failed');
        }
    }

    public function cancel_reservation_for_order(int $reservation_id, int $order_id): array {
        if ($reservation_id <= 0 || $order_id <= 0 || !$this->has_connection()) {
            return $this->failure('invalid_cancel_request');
        }

        $db = $this->connection;
        $reservation_token = '';
        $should_release_hold = false;

        try {
            $db->begin_transaction();

            $reservation = $this->get_reservation_for_update($reservation_id);
            $validation = $this->validate_reservation_belongs_to_order($reservation, $order_id);
            if (!$validation['valid']) {
                $db->rollback();
                return $this->failure($validation['code']);
            }

            $status = strtolower((string) ($reservation['status'] ?? ''));
            $reservation_token = (string) ($reservation['reservation_token'] ?? '');

            if ($status === 'cancelled') {
                $db->commit();
                if (!$this->release_hold($reservation_token)) {
                    return $this->success('reservation_cancelled', ['hold_release_failed' => true]);
                }

                return $this->success('reservation_cancelled');
            }

            if ($status === 'completed') {
                $db->commit();
                return $this->success('reservation_completed_noop');
            }

            if (in_array($status, ['pending', 'confirmed'], true)) {
                $cancelled = $this->execute_statement(
                    'UPDATE reservations SET status = ? WHERE reservation_id = ? AND woocommerce_order_id = ? AND status = ?',
                    'siis',
                    ['cancelled', $reservation_id, $order_id, $status]
                );

                if (!$cancelled) {
                    $db->rollback();
                    return $this->failure('reservation_cancel_failed');
                }

                $should_release_hold = true;
                $db->commit();

                if ($should_release_hold && !$this->release_hold($reservation_token)) {
                    return $this->success('reservation_cancelled', ['hold_release_failed' => true]);
                }

                return $this->success('reservation_cancelled');
            }

            $db->rollback();
            return $this->failure('reservation_status_invalid');
        } catch (Throwable $throwable) {
            $this->rollback_safely();
            $this->log('Reservation cancellation failed.');
            return $this->failure('reservation_cancel_failed');
        }
    }

    private function normalize_link_data(array $data): array {
        $normalized = [
            'reservation_id' => (int) ($data['reservation_id'] ?? 0),
            'order_id' => (int) ($data['order_id'] ?? 0),
            'product_id' => (int) ($data['product_id'] ?? 0),
            'departure_id' => (int) ($data['departure_id'] ?? 0),
            'pickup_id' => (int) ($data['pickup_id'] ?? 0),
            'adults' => (int) ($data['adults'] ?? -1),
            'children' => (int) ($data['children'] ?? -1),
            'total_participants' => (int) ($data['total_participants'] ?? 0),
            'customer_name' => $this->sanitize((string) ($data['customer_name'] ?? '')),
            'customer_email' => $this->sanitize_email((string) ($data['customer_email'] ?? '')),
            'customer_phone' => $this->sanitize((string) ($data['customer_phone'] ?? '')),
        ];

        if (
            $normalized['reservation_id'] <= 0
            || $normalized['order_id'] <= 0
            || $normalized['product_id'] <= 0
            || $normalized['departure_id'] <= 0
            || $normalized['pickup_id'] <= 0
            || $normalized['adults'] < 1
            || $normalized['children'] < 0
            || $normalized['total_participants'] <= 0
            || $normalized['adults'] + $normalized['children'] !== $normalized['total_participants']
            || $normalized['customer_email'] === ''
        ) {
            return ['valid' => false, 'code' => 'invalid_link_data', 'data' => null];
        }

        if ($normalized['customer_name'] === '') {
            $normalized['customer_name'] = 'Client';
        }

        return ['valid' => true, 'code' => 'ok', 'data' => $normalized];
    }

    private function validate_reservation_for_link(?array $reservation, array $data): array {
        if (!$reservation) {
            return ['valid' => false, 'code' => 'reservation_not_found'];
        }

        $status = strtolower((string) ($reservation['status'] ?? ''));
        if (!in_array($status, ['pending', 'confirmed', 'completed'], true)) {
            return ['valid' => false, 'code' => $status === 'cancelled' ? 'reservation_cancelled' : 'reservation_status_invalid'];
        }

        $current_order_id = (int) ($reservation['woocommerce_order_id'] ?? 0);
        if ($current_order_id > 0 && $current_order_id !== $data['order_id']) {
            return ['valid' => false, 'code' => 'reservation_order_conflict'];
        }

        $current_product_id = (int) ($reservation['woocommerce_product_id'] ?? 0);
        if ($current_product_id > 0 && $current_product_id !== $data['product_id']) {
            return ['valid' => false, 'code' => 'reservation_product_conflict'];
        }

        $checks = [
            'reservation_id',
            'departure_id',
            'pickup_id',
            'adults',
            'children',
            'total_participants',
        ];

        foreach ($checks as $key) {
            if ((int) ($reservation[$key] ?? 0) !== (int) $data[$key]) {
                return ['valid' => false, 'code' => 'reservation_' . $key . '_mismatch'];
            }
        }

        return ['valid' => true, 'code' => 'ok'];
    }

    private function validate_reservation_belongs_to_order(?array $reservation, int $order_id): array {
        if (!$reservation) {
            return ['valid' => false, 'code' => 'reservation_not_found'];
        }

        if ((int) ($reservation['woocommerce_order_id'] ?? 0) !== $order_id) {
            return ['valid' => false, 'code' => 'reservation_order_mismatch'];
        }

        return ['valid' => true, 'code' => 'ok'];
    }

    private function get_reservation_for_update(int $reservation_id): ?array {
        if ($reservation_id <= 0) {
            return null;
        }

        return $this->select_one(
            'SELECT * FROM reservations WHERE reservation_id = ? LIMIT 1 FOR UPDATE',
            'i',
            [$reservation_id]
        );
    }

    private function release_hold_after_success(string $reservation_token, string $code): array {
        if (!$this->release_hold($reservation_token)) {
            return $this->success($code, ['hold_release_failed' => true]);
        }

        return $this->success($code);
    }

    private function release_hold(string $reservation_token): bool {
        if (!$this->is_valid_token($reservation_token)) {
            return false;
        }

        return $this->capacity_lock_adapter->release_hold($reservation_token);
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

    private function rollback_safely(): void {
        if ($this->has_connection()) {
            @$this->connection->rollback();
        }
    }

    private function has_connection(): bool {
        return $this->connection instanceof mysqli;
    }

    private function sanitize(string $value): string {
        if (function_exists('sanitize_text_field')) {
            return sanitize_text_field($value);
        }

        return trim(strip_tags($value));
    }

    private function sanitize_email(string $value): string {
        if (function_exists('sanitize_email')) {
            return sanitize_email($value);
        }

        return filter_var(trim($value), FILTER_SANITIZE_EMAIL);
    }

    private function is_valid_token(string $token): bool {
        $length = strlen($token);
        return $length > 0 && $length <= 100 && preg_match('/^[A-Za-z0-9_\-:.]+$/', $token) === 1;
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

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('[CTB ORGANIZED ORDER LIFECYCLE SERVICE] ' . $message);
        }
    }
}
