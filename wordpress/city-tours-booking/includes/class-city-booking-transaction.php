<?php
/** Single transactional authority for the classic City booking path. */
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-city-tour-schema-compatibility.php';

final class CityToursCityBookingTransaction {
    private $db;
    private $schema;

    public function __construct($db = null) {
        $this->db = $db ?: CityToursExternalDB::get_connection();
        if (!$this->db instanceof mysqli) {
            throw new RuntimeException('Booking service unavailable');
        }
        $this->schema = new CityToursCityTourSchemaCompatibility($this->db);
    }

    private function statement($sql, array $values = []) {
        return $this->schema->statement($sql, $values);
    }

    private function row($sql, array $values = []) {
        $stmt = $this->statement($sql, $values);
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row;
    }

    private function transaction(callable $callback) {
        if (!$this->db->begin_transaction()) {
            throw new RuntimeException('Booking service unavailable');
        }
        try {
            $result = $callback();
            if (!$this->db->commit()) {
                throw new RuntimeException('Booking commit failed');
            }
            return $result;
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    private function tour($tour_id, $lock = false) {
        $tour = $this->row("SELECT * FROM tours WHERE tour_id = ?" . ($lock ? ' FOR UPDATE' : ''), [$tour_id]);
        if (!$tour || $tour['status'] !== 'active' || (int) $tour['max_capacity'] < 1) {
            throw new RuntimeException('Tour unavailable');
        }
        // Organized inventory belongs exclusively to its frozen departure adapter.
        if (!$this->schema->is_classic_tour($tour)) {
            throw new RuntimeException('Tour unavailable');
        }
        return $tour;
    }

    public static function session_id() {
        if (!function_exists('WC') || !WC()->session) {
            throw new RuntimeException('Booking session unavailable');
        }
        $id = (string) WC()->session->get_customer_id();
        if ($id === '') {
            throw new RuntimeException('Booking session unavailable');
        }
        return substr(hash_hmac('sha256', $id, wp_salt('auth')), 0, 32);
    }

    public static function valid_token($token) {
        return is_string($token) && preg_match('/\A[a-f0-9]{32}\z/D', $token) === 1;
    }

    private function remaining($tour, $date, $exclude_token = '') {
        // Preserve the legacy tour/day capacity scope. Count durable bookings once;
        // unlinked pending bookings consume inventory only through their live hold.
        $booked = $this->row("SELECT COALESCE(SUM(total_participants), 0) AS n FROM reservations
            WHERE tour_id = ? AND reservation_date = ?
            AND (status IN ('confirmed','completed') OR (status = 'pending' AND woocommerce_order_id > 0))",
            [$tour['tour_id'], $date]);
        $held = $this->row("SELECT COALESCE(SUM(b.participants_count), 0) AS n FROM booking_locks b
            WHERE b.tour_id = ? AND b.lock_date >= ? AND b.lock_date < DATE_ADD(?, INTERVAL 1 DAY)
            AND b.status = 'active' AND b.expires_at > CURRENT_TIMESTAMP AND b.lock_token <> ?
            AND NOT EXISTS (SELECT 1 FROM reservations r WHERE r.reservation_token = b.lock_token
                AND (r.status IN ('confirmed','completed') OR (r.status = 'pending' AND r.woocommerce_order_id > 0)))",
            [$tour['tour_id'], $date, $date, $exclude_token]);
        return max(0, (int) $tour['max_capacity'] - (int) $booked['n'] - (int) $held['n']);
    }

    public function checkRealTimeAvailability($tour_id, $date, $participants_count) {
        return $this->remaining($this->tour($tour_id), $date);
    }

    public function requires_booking($product_id) {
        $tours = $this->schema->rows('SELECT * FROM tours WHERE wc_product_id = ? LIMIT 2', [$product_id]);
        if (!$tours) return false;
        if (count($tours) !== 1 || !$this->schema->is_classic_tour($tours[0])) {
            throw new RuntimeException('Tour unavailable');
        }
        return true;
    }

    private function ensure_hold($reservation, $session_id) {
        $token = $reservation['reservation_token'];
        $hold = $this->row('SELECT *, expires_at > CURRENT_TIMESTAMP AS live FROM booking_locks WHERE lock_token = ? FOR UPDATE', [$token]);
        if ($hold && ((int) $hold['tour_id'] !== (int) $reservation['tour_id']
            || (int) $hold['participants_count'] !== (int) $reservation['total_participants']
            || substr($hold['lock_date'], 0, 10) !== $reservation['reservation_date']
            || !hash_equals((string) $hold['session_id'], $session_id))) {
            throw new RuntimeException('Booking token conflict');
        }
        $tour = $this->tour((int) $reservation['tour_id']);
        if ($this->remaining($tour, $reservation['reservation_date'], $token) < (int) $reservation['total_participants']) {
            throw new RuntimeException('Insufficient availability');
        }
        if ($hold) {
            $this->statement("UPDATE booking_locks SET status = 'active', expires_at = DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 10 MINUTE)
                WHERE lock_token = ?", [$token])->close();
        } else {
            $this->statement("INSERT INTO booking_locks (tour_id, lock_date, participants_count, lock_token, session_id, expires_at, status)
                VALUES (?, ?, ?, ?, ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 10 MINUTE), 'active')",
                [$reservation['tour_id'], $reservation['reservation_date'] . ' 00:00:00', $reservation['total_participants'], $token, $session_id])->close();
        }
    }

    public function reserve(array $data, callable $validate, callable $price) {
        return $this->transaction(function() use ($data, $validate, $price) {
            $tour = $this->tour($data['tour_id'], true);
            $validate($tour);
            $existing = $this->row('SELECT * FROM reservations WHERE reservation_token = ? FOR UPDATE', [$data['reservation_token']]);
            if ($existing) {
                foreach (['tour_id', 'slot_id', 'adults', 'children'] as $key) {
                    if ((int) $existing[$key] !== (int) $data[$key]) {
                        throw new RuntimeException('Booking token conflict');
                    }
                }
                if ($existing['reservation_date'] !== $data['date'] || $existing['status'] !== 'pending'
                    || !empty($existing['woocommerce_order_id']) || $existing['currency'] !== 'EUR') {
                    throw new RuntimeException('Booking token conflict');
                }
                $this->ensure_hold($existing, $data['session_id']);
                return $existing;
            }
            $pricing = $price();
            if (!$pricing || !is_finite((float) $pricing['total_price']) || $pricing['total_price'] <= 0) {
                throw new RuntimeException('Invalid calculated price');
            }
            $this->statement("INSERT INTO reservations
                (tour_id,slot_id,reservation_date,customer_name,customer_email,customer_phone,adults,children,total_participants,
                 base_price_adult,base_price_child,total_price,currency,status,reservation_token,created_at,updated_at)
                VALUES (?,?,?,?,'temp@example.com','',?,?,?,?,?,?,'EUR','pending',?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)",
                [$data['tour_id'], $data['slot_id'], $data['date'], "\u{00C0} compl\u{00E9}ter au checkout", $data['adults'], $data['children'], $data['adults'] + $data['children'],
                 $pricing['adult_price'], $pricing['child_price'], $pricing['total_price'], $data['reservation_token']])->close();
            $reservation = $this->row('SELECT * FROM reservations WHERE reservation_id = ?', [$this->db->insert_id]);
            $this->ensure_hold($reservation, $data['session_id']);
            return $reservation;
        });
    }

    public function validate_cart($id, $token, $product_id, $session_id) {
        if (!self::valid_token($token) || (int) $id < 1) {
            throw new RuntimeException('Invalid booking');
        }
        $initial = $this->row('SELECT * FROM reservations WHERE reservation_id = ? AND reservation_token = ?', [$id, $token]);
        if (!$initial) {
            throw new RuntimeException('Invalid booking');
        }
        return $this->transaction(function() use ($initial, $id, $token, $product_id, $session_id) {
            $tour = $this->tour((int) $initial['tour_id'], true);
            $r = $this->row('SELECT * FROM reservations WHERE reservation_id = ? AND reservation_token = ? FOR UPDATE', [$id, $token]);
            $hold = $this->row('SELECT session_id FROM booking_locks WHERE lock_token = ?', [$token]);
            if (!$r || !empty($r['departure_id']) || $r['status'] !== 'pending' || $r['currency'] !== 'EUR'
                || get_woocommerce_currency() !== 'EUR' || (int) $tour['wc_product_id'] !== (int) $product_id
                || !$hold || !hash_equals((string) $hold['session_id'], $session_id)
                || $r['reservation_date'] < current_time('Y-m-d') || (float) $r['total_price'] <= 0) {

                $reason = match (true) {
                    !$r => 'RESERVATION_NOT_FOUND',
                    !empty($r['departure_id']) => 'ORGANIZED_BOOKING',
                    $r['status'] !== 'pending' => 'RESERVATION_STATUS',
                    $r['currency'] !== 'EUR' => 'RESERVATION_CURRENCY',
                    get_woocommerce_currency() !== 'EUR' => 'WC_CURRENCY',
                    (int) $tour['wc_product_id'] !== (int) $product_id => 'PRODUCT_MISMATCH',
                    !$hold => 'HOLD_NOT_FOUND',
                    !hash_equals((string) $hold['session_id'], $session_id) => 'SESSION_MISMATCH',
                    $r['reservation_date'] < current_time('Y-m-d') => 'DATE_INVALID',
                    (float) $r['total_price'] <= 0 => 'PRICE_INVALID',
                    default => 'UNCLASSIFIED',
                };

                error_log('[CTB FINAL02] validation=' . $reason);

                throw new RuntimeException('Invalid booking');
            }
            if (empty($r['woocommerce_order_id'])) {
                $this->ensure_hold($r, $session_id);
            }
            return $r;
        });
    }

    public function sync_order($id, $token, $order_id, $product_id, $currency, $subtotal, array $customer, $status) {
        $initial = $this->row('SELECT * FROM reservations WHERE reservation_id = ?', [$id]);
        if (!$initial) {
            throw new RuntimeException('Invalid booking');
        }
        if (!empty($initial['departure_id'])) {
            return false;
        }
        return $this->transaction(function() use ($initial, $id, $token, $order_id, $product_id, $currency, $subtotal, $customer, $status) {
            // Same serialization order as reservation/hold acquisition.
            $this->row('SELECT tour_id FROM tours WHERE tour_id = ? FOR UPDATE', [$initial['tour_id']]);
            $r = $this->row('SELECT * FROM reservations WHERE reservation_id = ? FOR UPDATE', [$id]);
            if (!$r || !empty($r['departure_id']) || (!empty($r['woocommerce_order_id']) && (int) $r['woocommerce_order_id'] !== $order_id)) {
                throw new RuntimeException('Booking order conflict');
            }
            $owned = (int) ($r['woocommerce_order_id'] ?? 0) === $order_id;
            if (!$owned) {
                $tour = $this->tour((int) $r['tour_id']);
                if (!self::valid_token($token) || !hash_equals((string) $r['reservation_token'], $token)
                    || $r['status'] !== 'pending' || (int) $tour['wc_product_id'] !== $product_id
                    || $currency !== $r['currency'] || number_format((float) $subtotal, 2, '.', '') !== number_format((float) $r['total_price'], 2, '.', '')) {
                    throw new RuntimeException('Booking order conflict');
                }
                $hold = $this->row('SELECT session_id FROM booking_locks WHERE lock_token = ?', [$token]);
                if (!$hold || !hash_equals((string) $hold['session_id'], self::session_id())) {
                    throw new RuntimeException('Booking order conflict');
                }
                $this->ensure_hold($r, self::session_id());
            }
            // Repeated checkout events cannot downgrade a paid or terminal booking.
            if (($r['status'] === 'completed' && $status !== 'cancelled') || $r['status'] === 'cancelled'
                || ($r['status'] === 'confirmed' && $status === 'pending')) {
                $status = $r['status'];
            }
            $changed = !$owned || $r['status'] !== $status;
            foreach ($customer as $key => $value) {
                $changed = $changed || (string) $r[$key] !== (string) $value;
            }
            if ($changed) {
                $this->statement('UPDATE reservations SET customer_name=?,customer_email=?,customer_phone=?,woocommerce_order_id=?,status=?,updated_at=CURRENT_TIMESTAMP WHERE reservation_id=?',
                    [$customer['customer_name'], $customer['customer_email'], $customer['customer_phone'], $order_id, $status, $id])->close();
            }
            // Explicit self-assignment prevents the ON UPDATE timestamp from extending TTL.
            $this->statement("UPDATE booking_locks SET status='released', expires_at=expires_at WHERE lock_token=? AND status='active'", [$r['reservation_token']])->close();
            return $changed;
        });
    }

    public function release_owned($id, $token, $session_id) {
        $this->statement("UPDATE booking_locks b INNER JOIN reservations r ON r.reservation_token=b.lock_token
            SET b.status='released', b.expires_at=b.expires_at WHERE r.reservation_id=? AND b.lock_token=? AND b.session_id=?
            AND r.status='pending' AND (r.woocommerce_order_id IS NULL OR r.woocommerce_order_id=0) AND b.status='active'",
            [$id, $token, $session_id])->close();
    }

    public function cleanupExpiredLocks() {
        $stmt = $this->statement("UPDATE booking_locks SET status='expired', expires_at=expires_at WHERE expires_at<=CURRENT_TIMESTAMP AND status='active'");
        $count = $stmt->affected_rows;
        $stmt->close();
        return $count;
    }
}
