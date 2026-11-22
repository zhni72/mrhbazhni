<?php
/**
 * Organized trip booking orchestration foundation.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripBookingOrchestrator {
    /**
     * @var CityToursOrganizedTripRepository
     */
    private $repository;

    /**
     * @var CityToursOrganizedTripDomain
     */
    private $domain;

    /**
     * @var CityToursOrganizedTripCapacityLockAdapter
     */
    private $capacity_lock_adapter;

    /**
     * @var CityToursOrganizedTripReservationWriter
     */
    private $reservation_writer;

    /**
     * @var callable
     */
    private $pricing_resolver;

    public function __construct(
        CityToursOrganizedTripRepository $repository,
        CityToursOrganizedTripDomain $domain,
        CityToursOrganizedTripCapacityLockAdapter $capacity_lock_adapter,
        CityToursOrganizedTripReservationWriter $reservation_writer,
        callable $pricing_resolver
    ) {
        $this->repository = $repository;
        $this->domain = $domain;
        $this->capacity_lock_adapter = $capacity_lock_adapter;
        $this->reservation_writer = $reservation_writer;
        $this->pricing_resolver = $pricing_resolver;
    }

    /**
     * Start an organized booking transaction without touching WooCommerce.
     */
    public function start_booking(array $request): array {
        $product_id = (int) ($request['product_id'] ?? 0);
        $departure_id = (int) ($request['departure_id'] ?? 0);
        $pickup_id = (int) ($request['pickup_id'] ?? 0);
        $adults = (int) ($request['adults'] ?? 0);
        $children = (int) ($request['children'] ?? 0);
        $session_id = sanitize_text_field((string) ($request['session_id'] ?? ''));
        $transaction_token = sanitize_text_field((string) ($request['transaction_token'] ?? ''));

        if ($product_id <= 0) {
            return $this->failure('invalid_product');
        }

        if (!$this->domain->is_organized_product($product_id)) {
            return $this->failure('not_organized_product');
        }

        $tour = $this->domain->resolve_active_tour_for_product($product_id);
        if (!$tour) {
            return $this->failure('tour_mapping_unavailable');
        }

        $tour_id = (int) ($tour['tour_id'] ?? 0);
        if ($tour_id <= 0 || $departure_id <= 0 || $pickup_id <= 0) {
            return $this->failure('invalid_booking_request');
        }

        $departure_validation = $this->domain->validate_departure($tour_id, $departure_id);
        if (!$departure_validation['valid']) {
            return $this->failure((string) $departure_validation['code'], (string) $departure_validation['message']);
        }

        $departure = $departure_validation['departure'];
        $departure_date = (string) ($departure['departure_date'] ?? '');

        $participant_validation = $this->domain->validate_participants($tour, $adults, $children);
        if (!$participant_validation['valid']) {
            return $this->failure((string) $participant_validation['code'], (string) $participant_validation['message']);
        }

        $total_participants = (int) $participant_validation['total_participants'];

        $pickup_validation = $this->domain->validate_pickup($tour_id, $pickup_id);
        if (!$pickup_validation['valid']) {
            return $this->failure((string) $pickup_validation['code'], (string) $pickup_validation['message']);
        }

        $pickup = $pickup_validation['pickup'];

        $slot_validation = $this->domain->validate_internal_slot($tour_id, $departure_date);
        if (!$slot_validation['valid']) {
            return $this->failure((string) $slot_validation['code'], (string) $slot_validation['message']);
        }

        $slot = $slot_validation['slot'];

        $pricing = $this->resolve_pricing($tour_id, $departure_date, $adults, $children);
        if (!$pricing['valid']) {
            return $this->failure('pricing_unavailable');
        }

        $pre_existing_hold = null;
        if ($transaction_token !== '') {
            $pre_existing_hold = $this->capacity_lock_adapter->get_hold($transaction_token);
        }

        $hold = $this->capacity_lock_adapter->acquire_hold(
            $tour_id,
            $departure_id,
            $total_participants,
            $session_id,
            $transaction_token
        );

        if (!$hold['success']) {
            return $this->failure((string) $hold['code']);
        }

        $reservation_token = (string) $hold['lock_token'];
        $reservation = $this->reservation_writer->create_pending([
            'tour_id' => $tour_id,
            'slot_id' => (int) ($slot['slot_id'] ?? 0),
            'reservation_date' => $departure_date,
            'departure_id' => $departure_id,
            'pickup_id' => $pickup_id,
            'pickup_label' => $this->build_pickup_label($pickup),
            'pickup_time' => (string) ($pickup['pickup_time'] ?? ''),
            'adults' => $adults,
            'children' => $children,
            'total_participants' => $total_participants,
            'base_price_adult' => $pricing['adult_price'],
            'base_price_child' => $pricing['child_price'],
            'total_price' => $pricing['total_price'],
            'reservation_token' => $reservation_token,
        ]);

        if (!$reservation['success']) {
            if (!$pre_existing_hold) {
                $released = $this->capacity_lock_adapter->release_hold($reservation_token);
                if (!$released) {
                    $this->log('Hold compensation release failed.');
                }
            }

            return $this->failure('booking_creation_failed');
        }

        $commercial_snapshot = $this->resolve_commercial_snapshot($reservation, $pricing);
        if (!$commercial_snapshot['valid']) {
            $this->log('Stored booking commercial snapshot is invalid.');
            return $this->failure('booking_snapshot_invalid');
        }

        return [
            'success' => true,
            'code' => 'booking_started',
            'reservation_id' => (int) $reservation['reservation_id'],
            'booking_token' => $reservation_token,
            'product_id' => $product_id,
            'tour_id' => $tour_id,
            'departure_id' => $departure_id,
            'departure_date' => $departure_date,
            'pickup_id' => $pickup_id,
            'pickup_label' => $this->build_pickup_label($pickup),
            'pickup_time' => (string) ($pickup['pickup_time'] ?? ''),
            'adults' => $adults,
            'children' => $children,
            'total_participants' => $total_participants,
            'total_price' => (float) $commercial_snapshot['total_price'],
            'currency' => 'EUR',
            'hold_expires_at' => (string) ($hold['expires_at'] ?? ''),
        ];
    }

    private function resolve_pricing(int $tour_id, string $departure_date, int $adults, int $children): array {
        $result = call_user_func($this->pricing_resolver, $tour_id, $departure_date, $adults, $children);
        if (!is_array($result)) {
            return ['valid' => false];
        }

        $required = [
            'adult_price',
            'child_price',
            'subtotal',
            'discount_rate',
            'discount_amount',
            'total_price',
        ];

        foreach ($required as $key) {
            if (!array_key_exists($key, $result) || !is_numeric($result[$key])) {
                return ['valid' => false];
            }
        }

        $adult_price = round((float) $result['adult_price'], 2);
        $child_price = round((float) $result['child_price'], 2);
        $subtotal = round((float) $result['subtotal'], 2);
        $discount_rate = round((float) $result['discount_rate'], 2);
        $discount_amount = round((float) $result['discount_amount'], 2);
        $total_price = round((float) $result['total_price'], 2);

        if ($adult_price < 0 || $child_price < 0 || $subtotal < 0 || $discount_rate < 0 || $discount_amount < 0 || $total_price <= 0) {
            return ['valid' => false];
        }

        return [
            'valid' => true,
            'adult_price' => $adult_price,
            'child_price' => $child_price,
            'subtotal' => $subtotal,
            'discount_rate' => $discount_rate,
            'discount_amount' => $discount_amount,
            'total_price' => $total_price,
        ];
    }

    private function resolve_commercial_snapshot(array $reservation, array $pricing): array {
        if (($reservation['code'] ?? '') !== 'reservation_reused') {
            return [
                'valid' => true,
                'adult_price' => (float) $pricing['adult_price'],
                'child_price' => (float) $pricing['child_price'],
                'total_price' => (float) $pricing['total_price'],
                'currency' => 'EUR',
            ];
        }

        $stored = $reservation['reservation'] ?? null;
        if (!is_array($stored)) {
            return ['valid' => false];
        }

        $adult_price = $this->to_price($stored['base_price_adult'] ?? null);
        $child_price = $this->to_price($stored['base_price_child'] ?? null);
        $total_price = $this->to_price($stored['total_price'] ?? null);
        $currency = strtoupper(trim((string) ($stored['currency'] ?? '')));

        if ($adult_price === null || $child_price === null || $total_price === null) {
            return ['valid' => false];
        }

        if ($adult_price < 0 || $child_price < 0 || $total_price <= 0 || $currency !== 'EUR') {
            return ['valid' => false];
        }

        return [
            'valid' => true,
            'adult_price' => $adult_price,
            'child_price' => $child_price,
            'total_price' => $total_price,
            'currency' => 'EUR',
        ];
    }

    private function to_price($value): ?float {
        if (!is_numeric($value)) {
            return null;
        }

        return round((float) $value, 2);
    }

    private function build_pickup_label(array $pickup): string {
        $parts = [];

        foreach (['city', 'meeting_point', 'address'] as $key) {
            $value = trim((string) ($pickup[$key] ?? ''));
            if ($value !== '') {
                $parts[] = $value;
            }
        }

        return sanitize_text_field(implode(' - ', $parts));
    }

    private function failure(string $code, string $message = ''): array {
        return [
            'success' => false,
            'code' => $code,
            'message' => $message,
            'reservation_id' => null,
            'booking_token' => null,
            'currency' => 'EUR',
        ];
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('MRHBA Organized Trip Booking Orchestrator: ' . $message);
        }
    }
}
