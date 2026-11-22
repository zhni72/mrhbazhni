<?php
/**
 * Organized trip validation and business rules.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripDomain {
    /**
     * @var CityToursOrganizedTripRepository
     */
    private $repository;

    public function __construct(CityToursOrganizedTripRepository $repository) {
        $this->repository = $repository;
    }

    /**
     * Check whether a WooCommerce product is marked as an organized trip.
     */
    public function is_organized_product(int $product_id): bool {
        if ($product_id <= 0 || !function_exists('get_post_meta')) {
            return false;
        }

        return get_post_meta($product_id, '_mzh_experience_type', true) === 'organized_trip';
    }

    /**
     * Resolve the unique active tour mapped to a product.
     */
    public function resolve_active_tour_for_product(int $product_id): ?array {
        if ($product_id <= 0) {
            return null;
        }

        return $this->repository->get_tour_by_product_id($product_id);
    }

    /**
     * Validate that a departure exists and is bookable by persisted state/date/cutoff.
     */
    public function validate_departure(int $tour_id, int $departure_id, ?DateTimeImmutable $now = null): array {
        $departure = $this->repository->get_departure($tour_id, $departure_id);
        if (!$departure) {
            return $this->result(false, 'departure_not_found', 'This departure is not available.', null);
        }

        $status = strtolower((string) ($departure['status'] ?? ''));
        if ($status === 'cancelled') {
            return $this->result(false, 'departure_cancelled', 'This departure has been cancelled.', $departure);
        }

        if ($status === 'closed') {
            return $this->result(false, 'departure_closed', 'This departure is closed for booking.', $departure);
        }

        if (!in_array($status, ['open', 'confirmed'], true)) {
            return $this->result(false, 'departure_closed', 'This departure is not open for booking.', $departure);
        }

        $timezone = $this->get_site_timezone();
        $now = $now ? $now->setTimezone($timezone) : new DateTimeImmutable('now', $timezone);
        $today = $now->format('Y-m-d');
        $departure_date = (string) ($departure['departure_date'] ?? '');

        if (!$this->is_valid_date($departure_date)) {
            return $this->result(false, 'departure_not_found', 'This departure date is not available.', $departure);
        }

        if ($departure_date < $today) {
            return $this->result(false, 'departure_past', 'This departure date has already passed.', $departure);
        }

        $cutoff = trim((string) ($departure['booking_cutoff_datetime'] ?? ''));
        if ($cutoff !== '') {
            try {
                $cutoff_time = new DateTimeImmutable($cutoff, $timezone);
                if ($now >= $cutoff_time) {
                    return $this->result(false, 'booking_cutoff_reached', 'Booking is closed for this departure.', $departure);
                }
            } catch (Exception $exception) {
                return $this->result(false, 'booking_cutoff_reached', 'Booking is closed for this departure.', $departure);
            }
        }

        return $this->result(true, 'ok', 'Departure is available for booking.', $departure);
    }

    /**
     * Validate per-booking participant rules from the tour row.
     */
    public function validate_participants(array $tour, int $adults, int $children): array {
        $total = $adults + $children;
        $min_capacity = max(1, (int) ($tour['min_capacity'] ?? 1));
        $max_capacity = max($min_capacity, (int) ($tour['max_capacity'] ?? 12));

        if ($adults < 1) {
            return $this->participant_result(false, 'invalid_adults', 'Bookings require at least one adult.', $total);
        }

        if ($children < 0) {
            return $this->participant_result(false, 'invalid_children', 'Invalid child participant count.', $total);
        }

        if ($total < $min_capacity) {
            return $this->participant_result(false, 'minimum_participants', sprintf('This tour requires a minimum of %d participants.', $min_capacity), $total);
        }

        if ($total > $max_capacity) {
            return $this->participant_result(false, 'maximum_participants', sprintf('This tour accepts a maximum of %d participants.', $max_capacity), $total);
        }

        return $this->participant_result(true, 'ok', 'Participant count is valid.', $total);
    }

    /**
     * Validate pickup ownership and active state.
     */
    public function validate_pickup(int $tour_id, int $pickup_id): array {
        $pickup = $this->repository->get_pickup_point($tour_id, $pickup_id);
        if (!$pickup) {
            return [
                'valid' => false,
                'code' => 'pickup_not_found',
                'message' => 'Please choose an available pickup point.',
                'pickup' => null,
            ];
        }

        return [
            'valid' => true,
            'code' => 'ok',
            'message' => 'Pickup point is valid.',
            'pickup' => $pickup,
        ];
    }

    /**
     * Normalize persisted departure status for display/flow decisions.
     */
    public function get_departure_confirmation_state(array $departure): string {
        $status = strtolower((string) ($departure['status'] ?? 'open'));

        if (in_array($status, ['confirmed', 'open', 'closed', 'cancelled'], true)) {
            return $status;
        }

        return 'closed';
    }

    /**
     * Validate the internal technical slot required by the existing reservation schema.
     */
    public function validate_internal_slot(int $tour_id, string $date): array {
        $slot = $this->repository->get_internal_slot($tour_id, $date);
        if (!$slot) {
            return [
                'valid' => false,
                'code' => 'internal_slot_not_found',
                'message' => 'This departure cannot be booked online yet.',
                'slot' => null,
            ];
        }

        return [
            'valid' => true,
            'code' => 'ok',
            'message' => 'Internal booking slot is available.',
            'slot' => $slot,
        ];
    }

    private function result(bool $valid, string $code, string $message, ?array $departure): array {
        return [
            'valid' => $valid,
            'code' => $code,
            'message' => $message,
            'departure' => $departure,
        ];
    }

    private function participant_result(bool $valid, string $code, string $message, int $total): array {
        return [
            'valid' => $valid,
            'code' => $code,
            'message' => $message,
            'total_participants' => $total,
        ];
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
}
