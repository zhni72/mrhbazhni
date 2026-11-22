<?php
/**
 * Organized trip cart service foundation.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripCartService {
    /**
     * @var CityToursOrganizedTripBookingOrchestrator
     */
    private $booking_orchestrator;

    /**
     * @var CityToursOrganizedTripReservationWriter
     */
    private $reservation_writer;

    /**
     * @var CityToursOrganizedTripCapacityLockAdapter
     */
    private $capacity_lock_adapter;

    /**
     * @var callable
     */
    private $cart_provider;

    /**
     * @var callable
     */
    private $currency_resolver;

    public function __construct(
        CityToursOrganizedTripBookingOrchestrator $booking_orchestrator,
        CityToursOrganizedTripReservationWriter $reservation_writer,
        CityToursOrganizedTripCapacityLockAdapter $capacity_lock_adapter,
        callable $cart_provider,
        callable $currency_resolver
    ) {
        $this->booking_orchestrator = $booking_orchestrator;
        $this->reservation_writer = $reservation_writer;
        $this->capacity_lock_adapter = $capacity_lock_adapter;
        $this->cart_provider = $cart_provider;
        $this->currency_resolver = $currency_resolver;
    }

    /**
     * Start an organized booking transaction and add its product to the provided cart.
     */
    public function start_and_add(array $request): array {
        $cart = $this->resolve_cart();
        if (!$cart) {
            return $this->failure('cart_unavailable');
        }

        if ($this->resolve_currency() !== 'EUR') {
            return $this->failure('currency_mismatch');
        }

        $clean_request = $this->normalize_request($request);
        if (!$clean_request['valid']) {
            return $this->failure($clean_request['code']);
        }

        $booking_request = $clean_request['request'];
        $transaction_token = $booking_request['transaction_token'];
        $cart_state = $this->inspect_cart($cart, $transaction_token);

        if (!$cart_state['valid']) {
            return $this->failure($cart_state['code']);
        }

        $transaction_existed_before = false;
        if ($transaction_token !== '') {
            $transaction_existed_before = $this->reservation_writer->get_by_token($transaction_token) !== null
                || $this->capacity_lock_adapter->get_hold($transaction_token) !== null;
        }

        $booking = $this->booking_orchestrator->start_booking($booking_request);
        if (!$booking['success']) {
            return $this->failure((string) ($booking['code'] ?? 'booking_start_failed'), (string) ($booking['message'] ?? ''));
        }

        if ($cart_state['same_token_item']) {
            if (!$this->cart_item_matches_booking($cart_state['same_token_item'], $booking)) {
                return $this->failure('cart_token_conflict');
            }

            return [
                'success' => true,
                'code' => 'cart_booking_reused',
                'reservation_id' => (int) $booking['reservation_id'],
                'booking_token' => (string) $booking['booking_token'],
                'cart_item_key' => (string) $cart_state['same_token_key'],
                'total_price' => (float) $booking['total_price'],
                'currency' => 'EUR',
            ];
        }

        $cart_item_data = $this->build_cart_item_data($booking);
        $cart_item_key = null;

        try {
            $cart_item_key = $cart->add_to_cart(
                (int) $booking['product_id'],
                1,
                0,
                [],
                $cart_item_data
            );
        } catch (Throwable $throwable) {
            $this->log('Organized cart add failed.');
        }

        if (!is_string($cart_item_key) || $cart_item_key === '') {
            $this->compensate_cart_add_failure((string) $booking['booking_token'], $transaction_existed_before);
            return $this->failure('cart_add_failed');
        }

        return [
            'success' => true,
            'code' => 'cart_booking_added',
            'reservation_id' => (int) $booking['reservation_id'],
            'booking_token' => (string) $booking['booking_token'],
            'cart_item_key' => $cart_item_key,
            'total_price' => (float) $booking['total_price'],
            'currency' => 'EUR',
        ];
    }

    /**
     * Cancel and release a removed organized cart line.
     */
    public function cleanup_removed_item(array $cart_item): array {
        if (!$this->is_organized_cart_item($cart_item)) {
            return ['success' => true, 'code' => 'not_organized_item'];
        }

        $token = (string) ($cart_item['mrhba_token'] ?? '');
        if (!$this->is_valid_token($token)) {
            return ['success' => false, 'code' => 'invalid_booking_token'];
        }

        $cancelled = $this->reservation_writer->cancel_pending_by_token($token);
        if (!$cancelled) {
            return ['success' => false, 'code' => 'reservation_cancel_failed'];
        }

        $released = $this->capacity_lock_adapter->release_hold($token);

        return [
            'success' => $released,
            'code' => $released ? 'organized_item_cleaned' : 'hold_release_failed',
        ];
    }

    private function resolve_cart() {
        try {
            $cart = call_user_func($this->cart_provider);
        } catch (Throwable $throwable) {
            $this->log('Cart provider failed.');
            return null;
        }

        if (!is_object($cart) || !method_exists($cart, 'get_cart') || !method_exists($cart, 'add_to_cart')) {
            return null;
        }

        return $cart;
    }

    private function resolve_currency(): string {
        try {
            $currency = call_user_func($this->currency_resolver);
        } catch (Throwable $throwable) {
            $this->log('Currency resolver failed.');
            return '';
        }

        return strtoupper(trim((string) $currency));
    }

    private function normalize_request(array $request): array {
        $clean = [
            'product_id' => (int) ($request['product_id'] ?? 0),
            'departure_id' => (int) ($request['departure_id'] ?? 0),
            'pickup_id' => (int) ($request['pickup_id'] ?? 0),
            'adults' => (int) ($request['adults'] ?? 0),
            'children' => (int) ($request['children'] ?? 0),
            'session_id' => $this->sanitize((string) ($request['session_id'] ?? '')),
            'transaction_token' => $this->sanitize((string) ($request['transaction_token'] ?? '')),
        ];

        if ($clean['product_id'] <= 0 || $clean['departure_id'] <= 0 || $clean['pickup_id'] <= 0) {
            return ['valid' => false, 'code' => 'invalid_booking_request', 'request' => null];
        }

        if ($clean['adults'] < 1 || $clean['children'] < 0) {
            return ['valid' => false, 'code' => 'invalid_participants', 'request' => null];
        }

        if ($clean['transaction_token'] !== '' && !$this->is_valid_token($clean['transaction_token'])) {
            return ['valid' => false, 'code' => 'invalid_transaction_token', 'request' => null];
        }

        return ['valid' => true, 'code' => 'ok', 'request' => $clean];
    }

    private function inspect_cart($cart, string $transaction_token): array {
        $items = $cart->get_cart();
        if (!is_array($items)) {
            return ['valid' => false, 'code' => 'cart_unavailable', 'same_token_item' => null, 'same_token_key' => null];
        }

        if (count($items) === 0) {
            return ['valid' => true, 'code' => 'cart_empty', 'same_token_item' => null, 'same_token_key' => null];
        }

        if ($transaction_token === '') {
            return ['valid' => false, 'code' => 'cart_not_empty', 'same_token_item' => null, 'same_token_key' => null];
        }

        if (count($items) !== 1) {
            return ['valid' => false, 'code' => 'cart_not_empty', 'same_token_item' => null, 'same_token_key' => null];
        }

        $key = array_key_first($items);
        $item = $items[$key];
        if (!is_array($item) || !$this->is_organized_cart_item($item)) {
            return ['valid' => false, 'code' => 'cart_not_empty', 'same_token_item' => null, 'same_token_key' => null];
        }

        if ((string) ($item['mrhba_token'] ?? '') !== $transaction_token) {
            return ['valid' => false, 'code' => 'cart_token_conflict', 'same_token_item' => null, 'same_token_key' => null];
        }

        return ['valid' => true, 'code' => 'cart_same_token', 'same_token_item' => $item, 'same_token_key' => $key];
    }

    private function cart_item_matches_booking(array $cart_item, array $booking): bool {
        return (int) ($cart_item['product_id'] ?? 0) === (int) ($booking['product_id'] ?? 0)
            && (int) ($cart_item['mrhba_reservation_id'] ?? 0) === (int) ($booking['reservation_id'] ?? 0)
            && (string) ($cart_item['mrhba_token'] ?? '') === (string) ($booking['booking_token'] ?? '');
    }

    private function build_cart_item_data(array $booking): array {
        $reservation_id = (int) $booking['reservation_id'];
        $booking_token = (string) $booking['booking_token'];

        return [
            'mrhba_booking_type' => 'organized_trip',
            'mrhba_reservation_id' => $reservation_id,
            'mrhba_token' => $booking_token,
            'mrhba_custom_price' => (float) $booking['total_price'],
            'mrhba_departure_id' => (int) $booking['departure_id'],
            'mrhba_departure_date' => (string) $booking['departure_date'],
            'mrhba_pickup_id' => (int) $booking['pickup_id'],
            'mrhba_pickup_label' => (string) $booking['pickup_label'],
            'mrhba_pickup_time' => (string) $booking['pickup_time'],
            'mrhba_adults' => (int) $booking['adults'],
            'mrhba_children' => (int) $booking['children'],
            'mrhba_total_participants' => (int) $booking['total_participants'],
            'unique_key' => hash('sha256', 'organized_trip|' . $reservation_id . '|' . $booking_token),
        ];
    }

    private function compensate_cart_add_failure(string $booking_token, bool $transaction_existed_before): void {
        if ($transaction_existed_before || !$this->is_valid_token($booking_token)) {
            return;
        }

        $cancelled = $this->reservation_writer->cancel_pending_by_token($booking_token);
        if (!$cancelled) {
            $this->log('Reservation compensation cancellation failed.');
            return;
        }

        $released = $this->capacity_lock_adapter->release_hold($booking_token);
        if (!$released) {
            $this->log('Hold compensation release failed.');
        }
    }

    private function is_organized_cart_item(array $cart_item): bool {
        return ($cart_item['mrhba_booking_type'] ?? '') === 'organized_trip';
    }

    private function is_valid_token(string $token): bool {
        $length = strlen($token);
        return $length > 0 && $length <= 100 && preg_match('/^[A-Za-z0-9_\-:.]+$/', $token) === 1;
    }

    private function sanitize(string $value): string {
        if (function_exists('sanitize_text_field')) {
            return sanitize_text_field($value);
        }

        return trim(strip_tags($value));
    }

    private function failure(string $code, string $message = ''): array {
        return [
            'success' => false,
            'code' => $code,
            'message' => $message,
            'reservation_id' => null,
            'booking_token' => null,
            'cart_item_key' => null,
            'total_price' => null,
            'currency' => 'EUR',
        ];
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('MRHBA Organized Trip Cart Service: ' . $message);
        }
    }
}
