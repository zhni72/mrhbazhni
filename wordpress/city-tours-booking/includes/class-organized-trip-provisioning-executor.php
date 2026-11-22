<?php
/**
 * Transactional executor for organized trip provisioning.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripProvisioningExecutor {
    /**
     * @var mysqli
     */
    private $connection;

    /**
     * @var CityToursOrganizedTripProvisioningPreflightValidator
     */
    private $validator;

    /**
     * @var CityToursOrganizedTripProvisioningWriter
     */
    private $writer;

    /**
     * @var bool
     */
    private $last_query_failed = false;

    public function __construct(
        mysqli $connection,
        CityToursOrganizedTripProvisioningPreflightValidator $validator,
        CityToursOrganizedTripProvisioningWriter $writer
    ) {
        $this->connection = $connection;
        $this->validator = $validator;
        $this->writer = $writer;
    }

    public function provision(array $payload): array {
        return $this->execute_provisioning($payload, null);
    }

    public function provision_with_receipt(array $payload, CityToursOrganizedProvisioningReceiptContext $receipt): array {
        if (!$receipt->matches_connection($this->connection)) {
            return $this->failure('receipt_connection_mismatch');
        }
        return $this->execute_provisioning($payload, $receipt);
    }

    private function execute_provisioning(array $payload, ?CityToursOrganizedProvisioningReceiptContext $receipt): array {
        $preflight = $this->validator->validate($payload);
        if (($preflight['valid'] ?? false) !== true) {
            return [
                'success' => false,
                'code' => 'preflight_failed',
                'errors' => $preflight['errors'] ?? [],
                'warnings' => $preflight['warnings'] ?? [],
                'transaction_committed' => false,
            ];
        }

        $normalized = (array) ($preflight['normalized'] ?? []);
        $product_id = (int) ($normalized['product_id'] ?? 0);

        if ((int) (($preflight['checks']['inactive_mapping_count'] ?? 0)) > 0) {
            return $this->failure('inactive_mapping_requires_review');
        }

        $lock_name = $this->build_lock_name($product_id);
        $lock_acquired = false;
        $transaction_started = false;
        $receipt_commit_attempted = false;

        try {
            $lock_acquired = $this->acquire_advisory_lock($lock_name);
            if (!$lock_acquired) {
                return $this->failure('provisioning_lock_unavailable');
            }

            $critical = $this->critical_revalidation($product_id);
            if (!$critical['success']) {
                return $this->failure($critical['code']);
            }

            if (!$this->connection->begin_transaction()) {
                return $this->failure('transaction_start_failed');
            }
            $transaction_started = true;

            $mapping = $this->get_mapping_counts($product_id);
            if (!$mapping['success']) {
                $this->rollback_safely();
                $transaction_started = false;
                return $this->failure('mapping_lookup_failed');
            }

            if ($mapping['active'] > 0) {
                $this->rollback_safely();
                $transaction_started = false;
                return $this->failure('active_mapping_exists');
            }

            if ($mapping['inactive'] > 0) {
                $this->rollback_safely();
                $transaction_started = false;
                return $this->failure('inactive_mapping_requires_review');
            }

            if ($receipt !== null && !$receipt->revision_is_current()) {
                $this->rollback_safely();
                $transaction_started = false;
                return $this->failure('revision_conflict');
            }

            $write = $this->writer->write($normalized);
            if (($write['success'] ?? false) !== true) {
                $this->rollback_safely();
                $transaction_started = false;
                return $this->failure((string) ($write['code'] ?? 'provisioning_write_failed'));
            }

            $integrity = $this->verify_integrity($normalized, $write);
            if (!$integrity['success']) {
                $this->rollback_safely();
                $transaction_started = false;
                return $this->failure('integrity_check_failed');
            }

            $receipt_result = null;
            if ($receipt !== null) {
                $receipt_result = $receipt->record_success($this->success_result($product_id, $normalized, $write));
                $receipt_commit_attempted = true;
            }
            if (!$this->connection->commit()) {
                $this->rollback_safely();
                $transaction_started = false;
                return $receipt !== null ? $this->unknown_receipt_commit() : $this->failure('commit_failed');
            }
            $transaction_started = false;

            return $receipt_result ?? $this->success_result($product_id, $normalized, $write);
        } catch (Throwable $throwable) {
            if ($transaction_started) {
                $this->rollback_safely();
            }
            $this->log('Provisioning exception occurred.');
            return $receipt_commit_attempted ? $this->unknown_receipt_commit() : $this->failure('provisioning_exception');
        } finally {
            if ($lock_acquired) {
                $this->release_advisory_lock($lock_name);
            }
        }
    }

    private function unknown_receipt_commit(): array {
        return ['success' => false, 'code' => 'commit_outcome_unknown', 'transaction_committed' => null];
    }

    private function success_result(int $product_id, array $normalized, array $write): array {
        return [
                'success' => true,
                'code' => 'organized_tour_provisioned',
                'product_id' => $product_id,
                'tour_id' => (int) $write['tour_id'],
                'departure_ids' => array_values((array) $write['departure_ids']),
                'pickup_ids' => array_values((array) $write['pickup_ids']),
                'technical_slot_id' => (int) $write['technical_slot_id'],
                'seasonal_pricing_ids' => array_values((array) $write['seasonal_pricing_ids']),
                'pricing_rule_ids' => array_values((array) $write['pricing_rule_ids']),
                'counts' => [
                    'departures' => count((array) ($normalized['departures'] ?? [])),
                    'pickups' => count((array) ($normalized['pickups'] ?? [])),
                    'technical_slots' => 1,
                    'seasonal_pricing' => count((array) ($normalized['seasonal_pricing'] ?? [])),
                    'pricing_rules' => count((array) ($normalized['pricing_rules'] ?? [])),
                ],
                'transaction_committed' => true,
            ];
    }

    private function critical_revalidation(int $product_id): array {
        if (!$this->validate_current_product_state($product_id)) {
            return ['success' => false, 'code' => 'product_state_changed'];
        }

        $mapping = $this->get_mapping_counts($product_id);
        if (!$mapping['success']) {
            return ['success' => false, 'code' => 'mapping_lookup_failed'];
        }

        if ($mapping['active'] > 0) {
            return ['success' => false, 'code' => 'active_mapping_exists'];
        }

        if ($mapping['inactive'] > 0) {
            return ['success' => false, 'code' => 'inactive_mapping_requires_review'];
        }

        return ['success' => true, 'code' => 'ok'];
    }

    private function validate_current_product_state(int $product_id): bool {
        if ($product_id <= 0 || !function_exists('wc_get_product')) {
            return false;
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            return false;
        }

        $price = method_exists($product, 'get_price') ? $product->get_price() : null;
        $currency = function_exists('get_woocommerce_currency') ? strtoupper((string) get_woocommerce_currency()) : '';
        $experience_type = function_exists('get_post_meta')
            ? (string) get_post_meta($product_id, '_mzh_experience_type', true)
            : '';

        return method_exists($product, 'get_type')
            && $product->get_type() === 'simple'
            && method_exists($product, 'get_status')
            && $product->get_status() === 'publish'
            && is_numeric($price)
            && (float) $price > 0
            && method_exists($product, 'is_purchasable')
            && $product->is_purchasable()
            && method_exists($product, 'is_in_stock')
            && $product->is_in_stock()
            && $currency === 'EUR'
            && $experience_type === 'organized_trip';
    }

    private function verify_integrity(array $normalized, array $write): array {
        $tour_id = (int) ($write['tour_id'] ?? 0);
        $product_id = (int) ($normalized['product_id'] ?? 0);

        if ($tour_id <= 0 || $product_id <= 0) {
            return ['success' => false];
        }

        if ($this->count_rows('tours', 'wc_product_id = ?', 'i', [$product_id]) !== 1) {
            return ['success' => false];
        }

        if ($this->count_rows('tours', 'wc_product_id = ? AND status = ?', 'is', [$product_id, 'active']) !== 1) {
            return ['success' => false];
        }

        if ($this->count_rows('tours', 'tour_id = ? AND wc_product_id = ? AND status = ?', 'iis', [$tour_id, $product_id, 'active']) !== 1) {
            return ['success' => false];
        }

        if ($this->count_rows('tour_departures', 'tour_id = ?', 'i', [$tour_id]) !== count((array) ($normalized['departures'] ?? []))) {
            return ['success' => false];
        }

        if ($this->count_rows('tour_pickup_points', 'tour_id = ?', 'i', [$tour_id]) !== count((array) ($normalized['pickups'] ?? []))) {
            return ['success' => false];
        }

        if ($this->count_rows('time_slots', 'tour_id = ? AND status = ?', 'is', [$tour_id, 'active']) !== 1) {
            return ['success' => false];
        }

        if ($this->count_rows('time_slots', 'tour_id = ?', 'i', [$tour_id]) !== 1) {
            return ['success' => false];
        }

        if ($this->count_rows('tour_seasonal_pricing', 'tour_id = ?', 'i', [$tour_id]) !== count((array) ($normalized['seasonal_pricing'] ?? []))) {
            return ['success' => false];
        }

        if ($this->count_rows('pricing_rules', 'tour_id = ?', 'i', [$tour_id]) !== count((array) ($normalized['pricing_rules'] ?? []))) {
            return ['success' => false];
        }

        return ['success' => true];
    }

    private function get_mapping_counts(int $product_id): array {
        $rows = $this->select_all(
            'SELECT tour_id, status FROM tours WHERE wc_product_id = ?',
            'i',
            [$product_id]
        );

        if ($this->last_query_failed) {
            return ['success' => false, 'active' => 0, 'inactive' => 0];
        }

        $active = 0;
        $inactive = 0;
        foreach ($rows as $row) {
            if (strtolower((string) ($row['status'] ?? '')) === 'active') {
                $active++;
            } else {
                $inactive++;
            }
        }

        return ['success' => true, 'active' => $active, 'inactive' => $inactive];
    }

    private function count_rows(string $table, string $where, string $types, array $params): ?int {
        $allowed_tables = [
            'tours',
            'tour_departures',
            'tour_pickup_points',
            'time_slots',
            'tour_seasonal_pricing',
            'pricing_rules',
        ];

        if (!in_array($table, $allowed_tables, true)) {
            return null;
        }

        $row = $this->select_one(
            'SELECT COUNT(*) AS row_count FROM ' . $table . ' WHERE ' . $where,
            $types,
            $params
        );

        if ($this->last_query_failed || $row === null) {
            return null;
        }

        return (int) ($row['row_count'] ?? -1);
    }

    private function acquire_advisory_lock(string $lock_name): bool {
        $row = $this->select_one(
            'SELECT GET_LOCK(?, 5) AS lock_acquired',
            's',
            [$lock_name]
        );

        return !$this->last_query_failed && $row !== null && (int) ($row['lock_acquired'] ?? 0) === 1;
    }

    private function release_advisory_lock(string $lock_name): void {
        $this->select_one(
            'SELECT RELEASE_LOCK(?) AS lock_released',
            's',
            [$lock_name]
        );
    }

    private function build_lock_name(int $product_id): string {
        return 'mrhba_org_provision_product_' . max(0, $product_id);
    }

    private function select_one(string $sql, string $types = '', array $params = []): ?array {
        $rows = $this->select_all($sql, $types, $params);
        return $rows[0] ?? null;
    }

    private function select_all(string $sql, string $types = '', array $params = []): array {
        $this->last_query_failed = false;
        $stmt = $this->connection->prepare($sql);
        if (!$stmt) {
            $this->last_query_failed = true;
            $this->log('Provisioning statement preparation failed.');
            return [];
        }

        if ($types !== '' && !$this->bind_params($stmt, $types, $params)) {
            $stmt->close();
            $this->last_query_failed = true;
            return [];
        }

        if (!$stmt->execute()) {
            $stmt->close();
            $this->last_query_failed = true;
            $this->log('Provisioning statement execution failed.');
            return [];
        }

        $rows = $this->fetch_assoc_rows($stmt);
        $stmt->close();

        return $rows;
    }

    private function bind_params(mysqli_stmt $stmt, string $types, array $params): bool {
        if (strlen($types) !== count($params)) {
            $this->log('Provisioning statement parameter mismatch.');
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
        @$this->connection->rollback();
    }

    private function failure(string $code): array {
        return [
            'success' => false,
            'code' => $code,
            'transaction_committed' => false,
        ];
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('MRHBA Organized Trip Provisioning Executor: ' . $message);
        }
    }
}
