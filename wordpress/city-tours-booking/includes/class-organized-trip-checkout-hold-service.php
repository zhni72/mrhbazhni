<?php
/**
 * Organized trip checkout hold validation and same-token reacquisition.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripCheckoutHoldService {
    /**
     * @var CityToursOrganizedTripRepository
     */
    private $repository;

    /**
     * @var CityToursOrganizedTripDomain
     */
    private $domain;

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
    private $currency_resolver;

    public function __construct(
        CityToursOrganizedTripRepository $repository,
        CityToursOrganizedTripDomain $domain,
        CityToursOrganizedTripReservationWriter $reservation_writer,
        CityToursOrganizedTripCapacityLockAdapter $capacity_lock_adapter,
        callable $currency_resolver
    ) {
        $this->repository = $repository;
        $this->domain = $domain;
        $this->reservation_writer = $reservation_writer;
        $this->capacity_lock_adapter = $capacity_lock_adapter;
        $this->currency_resolver = $currency_resolver;
    }

    public function validate_cart_item(array $cart_item): array {
        if (($cart_item['mrhba_booking_type'] ?? '') !== 'organized_trip') {
            return $this->success('not_organized', false, false);
        }

        $contract = $this->normalize_cart_contract($cart_item);
        if (!$contract['valid']) {
            return $this->failure($contract['code'], true);
        }

        $data = $contract['data'];
        if (!$this->domain->is_organized_product($data['product_id'])) {
            return $this->failure('product_not_organized', true);
        }

        $tour = $this->domain->resolve_active_tour_for_product($data['product_id']);
        if (!$tour) {
            return $this->failure('tour_mapping_not_found', true);
        }

        $data['tour_id'] = (int) ($tour['tour_id'] ?? 0);
        if ($data['tour_id'] <= 0) {
            return $this->failure('tour_mapping_not_found', true);
        }

        $participant_validation = $this->domain->validate_participants(
            $tour,
            $data['adults'],
            $data['children']
        );
        if (empty($participant_validation['valid'])) {
            return $this->failure((string) ($participant_validation['code'] ?? 'invalid_participants'), true);
        }

        $reservation = $this->reservation_writer->get_by_token($data['token']);
        if (!$reservation) {
            return $this->failure('reservation_not_found', true);
        }

        $reservation_check = $this->validate_reservation_matches_cart($reservation, $data);
        if (!$reservation_check['valid']) {
            return $this->failure($reservation_check['code'], true);
        }

        $store_currency = $this->resolve_currency();
        if ($store_currency !== 'EUR') {
            return $this->failure('store_currency_mismatch', true);
        }

        if (strtoupper((string) ($reservation['currency'] ?? '')) !== 'EUR') {
            return $this->failure('reservation_currency_mismatch', true);
        }

        $departure_validation = $this->capacity_lock_adapter->validate_departure($data['tour_id'], $data['departure_id']);
        if (empty($departure_validation['valid'])) {
            return $this->failure((string) ($departure_validation['code'] ?? 'departure_not_found'), true);
        }

        $pickup_validation = $this->domain->validate_pickup($data['tour_id'], $data['pickup_id']);
        if (empty($pickup_validation['valid'])) {
            return $this->failure((string) ($pickup_validation['code'] ?? 'pickup_not_found'), true);
        }

        $hold_validation = $this->capacity_lock_adapter->validate_hold(
            $data['token'],
            $data['tour_id'],
            $data['departure_id'],
            $data['participants']
        );

        if (!empty($hold_validation['valid'])) {
            return $this->success('hold_valid', true, false, $data, $reservation);
        }

        $code = (string) ($hold_validation['code'] ?? 'hold_invalid');
        if (in_array($code, ['hold_not_found', 'hold_not_active', 'hold_expired'], true)) {
            return $this->success($code, true, true, $data, $reservation);
        }

        return $this->failure($code, true);
    }

    public function guarantee_hold(array $cart_item, string $session_id = ''): array {
        $validation = $this->validate_cart_item($cart_item);
        if (empty($validation['success'])) {
            return $validation;
        }

        if (empty($validation['organized'])) {
            return $validation;
        }

        $data = $validation['cart_contract'] ?? null;
        if (!is_array($data)) {
            return $this->failure('invalid_cart_contract', true);
        }

        if (empty($validation['requires_reacquire'])) {
            $renewed = $this->capacity_lock_adapter->renew_hold($data['token']);
            if (!empty($renewed['success'])) {
                return $this->success('hold_renewed', true, false, $data, $validation['reservation'] ?? null);
            }

            $renew_code = (string) ($renewed['code'] ?? 'hold_renew_failed');
            if (!in_array($renew_code, ['hold_not_found', 'hold_not_active', 'hold_expired'], true)) {
                return $this->failure($renew_code, true);
            }
        }

        $reacquired = $this->capacity_lock_adapter->reacquire_hold(
            $data['tour_id'],
            $data['departure_id'],
            $data['participants'],
            $this->sanitize($session_id),
            $data['token']
        );

        if (empty($reacquired['success'])) {
            return $this->failure((string) ($reacquired['code'] ?? 'hold_reacquire_failed'), true, true);
        }

        return $this->success('hold_reacquired', true, false, $data, $validation['reservation'] ?? null);
    }

    private function normalize_cart_contract(array $cart_item): array {
        $token = $this->sanitize((string) ($cart_item['mrhba_token'] ?? ''));
        $adults = (int) ($cart_item['mrhba_adults'] ?? -1);
        $children = (int) ($cart_item['mrhba_children'] ?? -1);
        $participants = (int) ($cart_item['mrhba_total_participants'] ?? -1);
        $calculated_participants = $adults + $children;

        $data = [
            'product_id' => (int) ($cart_item['product_id'] ?? 0),
            'reservation_id' => (int) ($cart_item['mrhba_reservation_id'] ?? 0),
            'token' => $token,
            'custom_price' => $this->normalize_money($cart_item['mrhba_custom_price'] ?? null),
            'departure_id' => (int) ($cart_item['mrhba_departure_id'] ?? 0),
            'departure_date' => $this->sanitize((string) ($cart_item['mrhba_departure_date'] ?? '')),
            'pickup_id' => (int) ($cart_item['mrhba_pickup_id'] ?? 0),
            'pickup_label' => $this->sanitize((string) ($cart_item['mrhba_pickup_label'] ?? '')),
            'pickup_time' => $this->sanitize((string) ($cart_item['mrhba_pickup_time'] ?? '')),
            'adults' => $adults,
            'children' => $children,
            'participants' => $participants,
            'quantity' => (int) ($cart_item['quantity'] ?? 0),
            'tour_id' => 0,
        ];

        if ($data['product_id'] <= 0 || $data['reservation_id'] <= 0 || !$this->is_valid_token($token)) {
            return ['valid' => false, 'code' => 'invalid_cart_contract', 'data' => null];
        }

        if ($data['custom_price'] === null || $data['departure_id'] <= 0 || $data['pickup_id'] <= 0 || $data['departure_date'] === '') {
            return ['valid' => false, 'code' => 'invalid_cart_contract', 'data' => null];
        }

        if ($adults < 0 || $children < 0 || $participants <= 0 || $calculated_participants !== $participants) {
            return ['valid' => false, 'code' => 'invalid_participants', 'data' => null];
        }

        if ($data['quantity'] !== 1) {
            return ['valid' => false, 'code' => 'invalid_cart_contract', 'data' => null];
        }

        if (!$this->is_valid_date($data['departure_date'])) {
            return ['valid' => false, 'code' => 'invalid_departure_date', 'data' => null];
        }

        return ['valid' => true, 'code' => 'ok', 'data' => $data];
    }

    private function validate_reservation_matches_cart(array $reservation, array &$data): array {
        if (strtolower((string) ($reservation['status'] ?? '')) !== 'pending') {
            return ['valid' => false, 'code' => 'reservation_not_pending'];
        }

        if ((int) ($reservation['reservation_id'] ?? 0) !== $data['reservation_id']) {
            return ['valid' => false, 'code' => 'reservation_id_mismatch'];
        }

        if ((int) ($reservation['tour_id'] ?? 0) !== $data['tour_id']) {
            return ['valid' => false, 'code' => 'reservation_tour_mismatch'];
        }

        if ((int) ($reservation['departure_id'] ?? 0) !== $data['departure_id']) {
            return ['valid' => false, 'code' => 'reservation_departure_mismatch'];
        }

        if ((string) ($reservation['reservation_date'] ?? '') !== $data['departure_date']) {
            return ['valid' => false, 'code' => 'reservation_date_mismatch'];
        }

        if ((int) ($reservation['pickup_id'] ?? 0) !== $data['pickup_id']) {
            return ['valid' => false, 'code' => 'reservation_pickup_mismatch'];
        }

        if ($this->sanitize((string) ($reservation['pickup_label'] ?? '')) !== $data['pickup_label']) {
            return ['valid' => false, 'code' => 'reservation_pickup_mismatch'];
        }

        if ($this->normalize_time((string) ($reservation['pickup_time'] ?? '')) !== $this->normalize_time($data['pickup_time'])) {
            return ['valid' => false, 'code' => 'reservation_pickup_mismatch'];
        }

        if ((int) ($reservation['adults'] ?? 0) !== $data['adults'] || (int) ($reservation['children'] ?? 0) !== $data['children']) {
            return ['valid' => false, 'code' => 'reservation_participants_mismatch'];
        }

        if ((int) ($reservation['total_participants'] ?? 0) !== $data['participants']) {
            return ['valid' => false, 'code' => 'reservation_participants_mismatch'];
        }

        $reservation_total = $this->normalize_money($reservation['total_price'] ?? null);
        if ($reservation_total === null || $reservation_total !== $data['custom_price']) {
            return ['valid' => false, 'code' => 'reservation_total_mismatch'];
        }

        return ['valid' => true, 'code' => 'ok'];
    }

    private function resolve_currency(): string {
        try {
            $currency = call_user_func($this->currency_resolver);
        } catch (Throwable $throwable) {
            return '';
        }

        return strtoupper(trim((string) $currency));
    }

    private function normalize_money($value): ?string {
        if (!is_numeric($value)) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    private function normalize_time(string $time): string {
        $time = trim($time);
        if (preg_match('/^\d{2}:\d{2}$/', $time)) {
            return $time . ':00';
        }

        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) {
            return $time;
        }

        return '';
    }

    private function is_valid_date(string $date): bool {
        $date_object = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $date_object instanceof DateTimeImmutable && $date_object->format('Y-m-d') === $date;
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

    private function success(string $code, bool $organized, bool $requires_reacquire = false, ?array $cart_contract = null, ?array $reservation = null): array {
        return [
            'success' => true,
            'organized' => $organized,
            'code' => $code,
            'requires_reacquire' => $requires_reacquire,
            'cart_contract' => $cart_contract,
            'reservation' => $reservation,
        ];
    }

    private function failure(string $code, bool $organized, bool $requires_reacquire = false): array {
        return [
            'success' => false,
            'organized' => $organized,
            'code' => $code,
            'requires_reacquire' => $requires_reacquire,
            'cart_contract' => null,
            'reservation' => null,
        ];
    }
}
