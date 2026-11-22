<?php
/**
 * Database writer for validated organized trip provisioning payloads.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripProvisioningWriter {
    /**
     * @var mysqli
     */
    private $connection;

    public function __construct(mysqli $connection) {
        $this->connection = $connection;
    }

    public function write(array $normalized): array {
        $tour = (array) ($normalized['tour'] ?? []);
        $product_id = (int) ($normalized['product_id'] ?? 0);

        $tour_id = $this->insert_tour($product_id, $tour);
        if ($tour_id <= 0) {
            return $this->failure('tour_insert_failed');
        }

        $departure_ids = $this->insert_departures($tour_id, (array) ($normalized['departures'] ?? []));
        if ($departure_ids === null) {
            return $this->failure('departure_insert_failed');
        }

        $pickup_ids = $this->insert_pickups($tour_id, (array) ($normalized['pickups'] ?? []));
        if ($pickup_ids === null) {
            return $this->failure('pickup_insert_failed');
        }

        $technical_slot_id = $this->insert_technical_slot($tour_id, (array) ($normalized['technical_slot'] ?? []));
        if ($technical_slot_id <= 0) {
            return $this->failure('technical_slot_insert_failed');
        }

        $seasonal_pricing_ids = $this->insert_seasonal_pricing($tour_id, (array) ($normalized['seasonal_pricing'] ?? []));
        if ($seasonal_pricing_ids === null) {
            return $this->failure('seasonal_pricing_insert_failed');
        }

        $pricing_rule_ids = $this->insert_pricing_rules($tour_id, (array) ($normalized['pricing_rules'] ?? []));
        if ($pricing_rule_ids === null) {
            return $this->failure('pricing_rule_insert_failed');
        }

        return [
            'success' => true,
            'tour_id' => $tour_id,
            'departure_ids' => $departure_ids,
            'pickup_ids' => $pickup_ids,
            'technical_slot_id' => $technical_slot_id,
            'seasonal_pricing_ids' => $seasonal_pricing_ids,
            'pricing_rule_ids' => $pricing_rule_ids,
        ];
    }

    private function insert_tour(int $product_id, array $tour): int {
        $stored = $this->execute_statement(
            'INSERT INTO tours (wc_product_id, name, duration_minutes, base_price_adult, base_price_child, max_capacity, min_capacity, ville, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'isiddiiss',
            [
                $product_id,
                (string) ($tour['name'] ?? ''),
                (int) ($tour['duration_minutes'] ?? 0),
                (float) ($tour['base_price_adult'] ?? 0),
                (float) ($tour['base_price_child'] ?? 0),
                (int) ($tour['max_capacity'] ?? 0),
                (int) ($tour['min_capacity'] ?? 0),
                (string) ($tour['ville'] ?? ''),
                'active',
            ]
        );

        return $stored ? (int) $this->connection->insert_id : 0;
    }

    private function insert_departures(int $tour_id, array $departures): ?array {
        $ids = [];

        foreach ($departures as $departure) {
            $stored = $this->execute_statement(
                'INSERT INTO tour_departures (tour_id, departure_date, reference_start_time, capacity_total, minimum_to_operate, booking_cutoff_datetime, status) VALUES (?, ?, ?, ?, ?, ?, ?)',
                'issiiss',
                [
                    $tour_id,
                    (string) ($departure['departure_date'] ?? ''),
                    (string) ($departure['reference_start_time'] ?? ''),
                    (int) ($departure['capacity_total'] ?? 0),
                    (int) ($departure['minimum_to_operate'] ?? 0),
                    $departure['booking_cutoff_datetime'] ?? null,
                    (string) ($departure['status'] ?? ''),
                ]
            );

            if (!$stored) {
                return null;
            }

            $departure_id = (int) $this->connection->insert_id;
            if ($departure_id <= 0) {
                return null;
            }

            $ids[] = $departure_id;
        }

        return $ids;
    }

    private function insert_pickups(int $tour_id, array $pickups): ?array {
        $ids = [];

        foreach ($pickups as $pickup) {
            $stored = $this->execute_statement(
                'INSERT INTO tour_pickup_points (tour_id, city, meeting_point, address, pickup_time, arrival_before_minutes, note, sort_order, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'issssisis',
                [
                    $tour_id,
                    (string) ($pickup['city'] ?? ''),
                    (string) ($pickup['meeting_point'] ?? ''),
                    $pickup['address'] ?? null,
                    (string) ($pickup['pickup_time'] ?? ''),
                    (int) ($pickup['arrival_before_minutes'] ?? 0),
                    $pickup['note'] ?? null,
                    (int) ($pickup['sort_order'] ?? 0),
                    (string) ($pickup['status'] ?? ''),
                ]
            );

            if (!$stored) {
                return null;
            }

            $pickup_id = (int) $this->connection->insert_id;
            if ($pickup_id <= 0) {
                return null;
            }

            $ids[] = $pickup_id;
        }

        return $ids;
    }

    private function insert_technical_slot(int $tour_id, array $slot): int {
        $week_days = json_encode(array_values((array) ($slot['week_days'] ?? [])));
        if (!is_string($week_days)) {
            return 0;
        }

        $stored = $this->execute_statement(
            'INSERT INTO time_slots (tour_id, start_time, end_time, week_days, status) VALUES (?, ?, ?, ?, ?)',
            'issss',
            [
                $tour_id,
                (string) ($slot['start_time'] ?? ''),
                (string) ($slot['end_time'] ?? ''),
                $week_days,
                (string) ($slot['status'] ?? ''),
            ]
        );

        return $stored ? (int) $this->connection->insert_id : 0;
    }

    private function insert_seasonal_pricing(int $tour_id, array $rows): ?array {
        $ids = [];

        foreach ($rows as $row) {
            $stored = $this->execute_statement(
                'INSERT INTO tour_seasonal_pricing (tour_id, season_name, season_type, start_date, end_date, adult_price, child_price, multiplier, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'issssddds',
                [
                    $tour_id,
                    (string) ($row['season_name'] ?? ''),
                    (string) ($row['season_type'] ?? ''),
                    (string) ($row['start_date'] ?? ''),
                    (string) ($row['end_date'] ?? ''),
                    (float) ($row['adult_price'] ?? 0),
                    (float) ($row['child_price'] ?? 0),
                    $row['multiplier'] ?? null,
                    (string) ($row['status'] ?? ''),
                ]
            );

            if (!$stored) {
                return null;
            }

            $season_id = (int) $this->connection->insert_id;
            if ($season_id <= 0) {
                return null;
            }

            $ids[] = $season_id;
        }

        return $ids;
    }

    private function insert_pricing_rules(int $tour_id, array $rows): ?array {
        $ids = [];

        foreach ($rows as $row) {
            $stored = $this->execute_statement(
                'INSERT INTO pricing_rules (tour_id, rule_type, min_people, max_people, adjustment_type, adjustment_value, start_date, end_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                'isiisdss',
                [
                    $tour_id,
                    (string) ($row['rule_type'] ?? ''),
                    (int) ($row['min_people'] ?? 0),
                    (int) ($row['max_people'] ?? 0),
                    (string) ($row['adjustment_type'] ?? ''),
                    (float) ($row['adjustment_value'] ?? 0),
                    $row['start_date'] ?? null,
                    $row['end_date'] ?? null,
                ]
            );

            if (!$stored) {
                return null;
            }

            $rule_id = (int) $this->connection->insert_id;
            if ($rule_id <= 0) {
                return null;
            }

            $ids[] = $rule_id;
        }

        return $ids;
    }

    private function execute_statement(string $sql, string $types, array $params): bool {
        $stmt = $this->connection->prepare($sql);
        if (!$stmt) {
            $this->log('Provisioning statement preparation failed.');
            return false;
        }

        if (!$this->bind_params($stmt, $types, $params)) {
            $stmt->close();
            return false;
        }

        $success = $stmt->execute();
        if (!$success) {
            $this->log('Provisioning statement execution failed.');
        }

        $stmt->close();

        return $success;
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

    private function failure(string $code): array {
        return [
            'success' => false,
            'code' => $code,
        ];
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('MRHBA Organized Trip Provisioning Writer: ' . $message);
        }
    }
}
