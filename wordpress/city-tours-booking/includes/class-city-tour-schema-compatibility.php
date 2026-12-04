<?php
/** Shared, fail-closed boundary between legacy City and departure inventory. */
defined('ABSPATH') || exit;

final class CityToursCityTourSchemaCompatibility {
    private $db;
    private $request_id;

    public function __construct(mysqli $db) {
        $this->db = $db;
        $this->request_id = bin2hex(random_bytes(8));
    }

    private function sql_error($sql, $errno, $sqlstate) {
        error_log(json_encode([
            'event' => 'city_booking_sql_error',
            'request_id' => $this->request_id,
            'query_id' => substr(hash('sha256', $sql), 0, 16),
            'sqlstate' => $sqlstate,
            'errno' => (int) $errno,
        ]));
    }

    public function statement($sql, array $values = []) {
        $stmt = null;
        try {
            $stmt = $this->db->prepare($sql);
            if (!$stmt) {
                $this->sql_error($sql, $this->db->errno, $this->db->sqlstate);
                throw new RuntimeException('Booking query failed');
            }
            if ($values) {
                $stmt->bind_param(str_repeat('s', count($values)), ...$values);
            }
            if (!$stmt->execute()) {
                $this->sql_error($sql, $stmt->errno, $stmt->sqlstate);
                throw new RuntimeException('Booking query failed');
            }
            return $stmt;
        } catch (mysqli_sql_exception $e) {
            $this->sql_error($sql, $e->getCode(), $e->getSqlState());
            if ($stmt) $stmt->close();
            throw new RuntimeException('Booking query failed');
        } catch (Throwable $e) {
            if ($stmt) $stmt->close();
            throw $e;
        }
    }

    public function rows($sql, array $values = []) {
        $stmt = $this->statement($sql, $values);
        try {
            return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        } finally {
            $stmt->close();
        }
    }

    public function table_present($table, $required = false) {
        $probes = [
            'tour_departures' => 'SELECT departure_id, tour_id FROM tour_departures LIMIT 0',
            'seasonal_periods' => 'SELECT period_name, season_type, start_month, start_day, end_month, end_day, multiplier FROM seasonal_periods LIMIT 0',
        ];
        if (!isset($probes[$table])) throw new InvalidArgumentException('Unsupported schema probe');
        $sql = $probes[$table];
        try {
            $result = $this->db->query($sql);
            if ($result !== false) {
                $result->free();
                return true;
            }
            $errno = $this->db->errno;
            $state = $this->db->sqlstate;
        } catch (mysqli_sql_exception $e) {
            $errno = $e->getCode();
            $state = $e->getSqlState();
        }
        // Only the exact missing-table condition is a legacy schema capability.
        if (!$required && (int) $errno === 1146 && $state === '42S02') return false;
        $this->sql_error($sql, $errno, $state);
        throw new RuntimeException('Booking schema unavailable');
    }

    public function is_classic_tour(array $tour, $has_departures = null) {
        $product_id = (int) ($tour['wc_product_id'] ?? 0);
        if ($product_id < 1 || !function_exists('wc_get_product') || !function_exists('get_post_meta')) {
            throw new RuntimeException('Tour classification unavailable');
        }
        $product = wc_get_product($product_id);
        $types = get_post_meta($product_id, '_mzh_experience_type', false);
        if (!$product || !in_array($product->get_type(), ['simple', 'tour'], true)
            || !is_array($types) || count($types) > 1) {
            throw new RuntimeException('Tour classification unavailable');
        }
        $type = $types ? $types[0] : '';
        if ($type === 'organized_trip') return false;
        // Empty is the existing product enum, not a fallback for arbitrary values.
        if ($type !== '') throw new RuntimeException('Tour classification unavailable');
        $mappings = $this->rows('SELECT tour_id FROM tours WHERE wc_product_id = ? LIMIT 2', [$product_id]);
        if (count($mappings) !== 1 || (int) $mappings[0]['tour_id'] !== (int) $tour['tour_id']) {
            throw new RuntimeException('Tour classification unavailable');
        }
        $has_departures = $has_departures === null ? $this->table_present('tour_departures') : $has_departures;
        if ($has_departures && $this->rows('SELECT departure_id FROM tour_departures WHERE tour_id = ? LIMIT 1', [$tour['tour_id']])) {
            return false;
        }
        return true;
    }
}
