<?php
/**
 * Generic organized trip transactional pricing resolver.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripPricingResolver {
    /**
     * @var mysqli
     */
    private $connection;

    /**
     * @var bool
     */
    private $last_query_failed = false;

    public function __construct(mysqli $connection) {
        $this->connection = $connection;
    }

    public function resolve(int $tour_id, string $departure_date, int $adults, int $children): array {
        if ($tour_id <= 0 || !$this->is_valid_date($departure_date) || $adults < 1 || $children < 0) {
            return [];
        }

        $total_participants = $adults + $children;
        if ($total_participants <= 0) {
            return [];
        }

        $tour = $this->load_active_tour_pricing($tour_id);
        if (!$tour) {
            return [];
        }

        $adult_price = $this->normalize_money($tour['base_price_adult'] ?? null);
        $child_price = $this->normalize_money($tour['base_price_child'] ?? null);
        if ($adult_price === null || $child_price === null || $adult_price <= 0 || $child_price < 0) {
            return [];
        }

        $seasonal = $this->load_applicable_seasonal_pricing($tour_id, $departure_date);
        if ($seasonal['ambiguous'] || $seasonal['invalid']) {
            return [];
        }

        if (is_array($seasonal['pricing'])) {
            $adult_price = $this->normalize_money($seasonal['pricing']['adult_price'] ?? null);
            $child_price = $this->normalize_money($seasonal['pricing']['child_price'] ?? null);
            if ($adult_price === null || $child_price === null || $adult_price <= 0 || $child_price < 0) {
                return [];
            }
        }

        $subtotal = $this->normalize_money(($adults * $adult_price) + ($children * $child_price));
        if ($subtotal === null || $subtotal <= 0) {
            return [];
        }

        $discount = $this->resolve_group_discount($tour_id, $departure_date, $total_participants, $subtotal);
        if (!$discount['valid']) {
            return [];
        }

        $discount_rate = $discount['discount_rate'];
        $discount_amount = $discount['discount_amount'];
        $total_price = $this->normalize_money($subtotal - $discount_amount);

        if ($total_price === null || $total_price <= 0) {
            return [];
        }

        return [
            'adult_price' => (float) $adult_price,
            'child_price' => (float) $child_price,
            'subtotal' => (float) $subtotal,
            'discount_rate' => (float) $discount_rate,
            'discount_amount' => (float) $discount_amount,
            'total_price' => (float) $total_price,
        ];
    }

    private function load_active_tour_pricing(int $tour_id): ?array {
        return $this->select_one(
            'SELECT tour_id, base_price_adult, base_price_child, status FROM tours WHERE tour_id = ? AND status = ? LIMIT 1',
            'is',
            [$tour_id, 'active']
        );
    }

    private function load_applicable_seasonal_pricing(int $tour_id, string $departure_date): array {
        $rows = $this->select_all(
            'SELECT adult_price, child_price FROM tour_seasonal_pricing WHERE tour_id = ? AND status = ? AND start_date <= ? AND end_date >= ? LIMIT 2',
            'isss',
            [$tour_id, 'active', $departure_date, $departure_date]
        );

        if ($this->last_query_failed) {
            return ['pricing' => null, 'ambiguous' => false, 'invalid' => true];
        }

        if (count($rows) > 1) {
            return ['pricing' => null, 'ambiguous' => true, 'invalid' => false];
        }

        if (count($rows) === 0) {
            return ['pricing' => null, 'ambiguous' => false, 'invalid' => false];
        }

        $adult_price = $this->normalize_money($rows[0]['adult_price'] ?? null);
        $child_price = $this->normalize_money($rows[0]['child_price'] ?? null);
        if ($adult_price === null || $child_price === null || $adult_price <= 0 || $child_price < 0) {
            return ['pricing' => null, 'ambiguous' => false, 'invalid' => true];
        }

        return [
            'pricing' => [
                'adult_price' => $adult_price,
                'child_price' => $child_price,
            ],
            'ambiguous' => false,
            'invalid' => false,
        ];
    }

    private function resolve_group_discount(int $tour_id, string $departure_date, int $total_participants, float $subtotal): array {
        $rows = $this->select_all(
            'SELECT rule_id, adjustment_type, adjustment_value FROM pricing_rules WHERE tour_id = ? AND rule_type = ? AND min_people <= ? AND max_people >= ? AND (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date >= ?) LIMIT 2',
            'isiiss',
            [$tour_id, 'group_discount', $total_participants, $total_participants, $departure_date, $departure_date]
        );

        if ($this->last_query_failed) {
            return $this->discount_failure();
        }

        if (count($rows) > 1) {
            return $this->discount_failure();
        }

        if (count($rows) === 0) {
            return [
                'valid' => true,
                'discount_rate' => 0.00,
                'discount_amount' => 0.00,
            ];
        }

        $rule = $rows[0];
        $adjustment_type = strtolower(trim((string) ($rule['adjustment_type'] ?? '')));
        $adjustment_value = $this->normalize_money($rule['adjustment_value'] ?? null);
        if ($adjustment_value === null) {
            return $this->discount_failure();
        }

        if ($adjustment_type === 'percentage') {
            $discount_rate = $this->normalize_money(abs($adjustment_value));
            if ($discount_rate === null || $discount_rate < 0 || $discount_rate >= 100) {
                return $this->discount_failure();
            }

            $discount_amount = $this->normalize_money($subtotal * $discount_rate / 100);
            if ($discount_amount === null || $discount_amount < 0 || $discount_amount >= $subtotal) {
                return $this->discount_failure();
            }

            return [
                'valid' => true,
                'discount_rate' => $discount_rate,
                'discount_amount' => $discount_amount,
            ];
        }

        if ($adjustment_type === 'fixed') {
            $discount_amount = $this->normalize_money(abs($adjustment_value));
            if ($discount_amount === null || $discount_amount < 0 || $discount_amount >= $subtotal) {
                return $this->discount_failure();
            }

            return [
                'valid' => true,
                'discount_rate' => 0.00,
                'discount_amount' => $discount_amount,
            ];
        }

        return $this->discount_failure();
    }

    private function discount_failure(): array {
        return [
            'valid' => false,
            'discount_rate' => 0.00,
            'discount_amount' => 0.00,
        ];
    }

    private function select_one(string $sql, string $types = '', array $params = []): ?array {
        $rows = $this->select_all($sql, $types, $params);
        return $rows[0] ?? null;
    }

    private function select_all(string $sql, string $types = '', array $params = []): array {
        $this->last_query_failed = false;
        $stmt = $this->prepare_statement($sql, $types, $params);
        if (!$stmt) {
            $this->last_query_failed = true;
            return [];
        }

        if (!$stmt->execute()) {
            $this->log('Pricing statement execution failed.');
            $stmt->close();
            $this->last_query_failed = true;
            return [];
        }

        $rows = $this->fetch_assoc_rows($stmt);
        $stmt->close();

        return $rows;
    }

    private function prepare_statement(string $sql, string $types = '', array $params = []): ?mysqli_stmt {
        $stmt = $this->connection->prepare($sql);
        if (!$stmt) {
            $this->log('Pricing statement preparation failed.');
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
            $this->log('Pricing statement parameter mismatch.');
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

    private function normalize_money($value): ?float {
        if (!is_numeric($value)) {
            return null;
        }

        return round((float) $value, 2);
    }

    private function is_valid_date(string $date): bool {
        $date_object = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $date_object instanceof DateTimeImmutable && $date_object->format('Y-m-d') === $date;
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('MRHBA Organized Trip Pricing Resolver: ' . $message);
        }
    }
}
