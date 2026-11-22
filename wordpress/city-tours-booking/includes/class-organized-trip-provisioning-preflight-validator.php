<?php
/**
 * Read-only preflight validator for organized trip provisioning payloads.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripProvisioningPreflightValidator {
    /**
     * @var mysqli
     */
    private $connection;

    /**
     * @var array
     */
    private $errors = [];

    /**
     * @var array
     */
    private $warnings = [];

    /**
     * @var array
     */
    private $checks = [];

    /**
     * @var bool
     */
    private $last_query_failed = false;

    public function __construct(mysqli $connection) {
        $this->connection = $connection;
    }

    public function validate(array $payload): array {
        $this->errors = [];
        $this->warnings = [];
        $this->checks = [];
        $normalized = [];

        $product_id = (int) ($payload['product_id'] ?? 0);
        $normalized['product_id'] = $product_id;
        $this->validate_product($product_id);
        $this->validate_existing_mapping($product_id);

        $tour = $this->validate_tour((array) ($payload['tour'] ?? []));
        if ($tour !== null) {
            $normalized['tour'] = $tour;
        }

        $min_capacity = is_array($tour) ? (int) $tour['min_capacity'] : 0;
        $departures = $this->validate_departures((array) ($payload['departures'] ?? []), $min_capacity);
        $normalized['departures'] = $departures;

        $pickups = $this->validate_pickups((array) ($payload['pickups'] ?? []));
        $normalized['pickups'] = $pickups;

        $slot = $this->validate_technical_slot($payload['technical_slot'] ?? null);
        if ($slot !== null) {
            $normalized['technical_slot'] = $slot;
        }

        $seasonal_pricing = $this->validate_seasonal_pricing((array) ($payload['seasonal_pricing'] ?? []));
        $normalized['seasonal_pricing'] = $seasonal_pricing;

        $pricing_rules = $this->validate_pricing_rules((array) ($payload['pricing_rules'] ?? []));
        $normalized['pricing_rules'] = $pricing_rules;

        return [
            'valid' => count($this->errors) === 0,
            'errors' => $this->errors,
            'warnings' => $this->warnings,
            'normalized' => count($this->errors) === 0 ? $normalized : [],
            'checks' => $this->checks,
        ];
    }

    private function validate_product(int $product_id): void {
        if ($product_id <= 0) {
            $this->add_error('invalid_product_id', 'product_id', 'Product ID must be greater than zero.');
            return;
        }

        if (!function_exists('wc_get_product')) {
            $this->add_error('woocommerce_unavailable', 'product_id', 'WooCommerce product lookup is unavailable.');
            return;
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            $this->add_error('product_not_found', 'product_id', 'WooCommerce product was not found.');
            return;
        }

        $this->checks['woo_product_found'] = true;

        if (!method_exists($product, 'get_type') || $product->get_type() !== 'simple') {
            $this->add_error('product_type_invalid', 'product_id', 'WooCommerce product must be simple.');
        }

        if (!method_exists($product, 'get_status') || $product->get_status() !== 'publish') {
            $this->add_error('product_status_invalid', 'product_id', 'WooCommerce product must be published.');
        }

        $price = method_exists($product, 'get_price') ? $product->get_price() : null;
        if (!is_numeric($price) || (float) $price <= 0) {
            $this->add_error('product_price_invalid', 'product_id', 'WooCommerce product price must be numeric and greater than zero.');
        }

        if (!method_exists($product, 'is_purchasable') || !$product->is_purchasable()) {
            $this->add_error('product_not_purchasable', 'product_id', 'WooCommerce product must be purchasable.');
        }

        if (!method_exists($product, 'is_in_stock') || !$product->is_in_stock()) {
            $this->add_error('product_not_in_stock', 'product_id', 'WooCommerce product must be in stock.');
        }

        $currency = function_exists('get_woocommerce_currency') ? strtoupper((string) get_woocommerce_currency()) : '';
        if ($currency !== 'EUR') {
            $this->add_error('store_currency_invalid', 'product_id', 'WooCommerce store currency must be EUR.');
        }

        $experience_type = function_exists('get_post_meta')
            ? (string) get_post_meta($product_id, '_mzh_experience_type', true)
            : '';
        if ($experience_type !== 'organized_trip') {
            $this->add_error('product_experience_type_invalid', 'product_id', 'Product must be marked as an organized trip.');
        }
    }

    private function validate_existing_mapping(int $product_id): void {
        if ($product_id <= 0) {
            return;
        }

        $rows = $this->select_all(
            'SELECT tour_id, status FROM tours WHERE wc_product_id = ?',
            'i',
            [$product_id]
        );

        if ($this->last_query_failed) {
            $this->add_error('mapping_lookup_failed', 'product_id', 'Existing tour mapping could not be validated.');
            return;
        }

        $active_count = 0;
        $inactive_count = 0;
        foreach ($rows as $row) {
            if (strtolower((string) ($row['status'] ?? '')) === 'active') {
                $active_count++;
            } else {
                $inactive_count++;
            }
        }

        $this->checks['active_mapping_count'] = $active_count;
        $this->checks['inactive_mapping_count'] = $inactive_count;

        if ($active_count > 0) {
            $this->add_error('active_mapping_exists', 'product_id', 'An active tour mapping already exists for this product.');
        }

        if ($inactive_count > 0) {
            $this->add_warning('inactive_mapping_exists', 'product_id', 'Inactive tour mapping exists for this product and should be reviewed.');
        }
    }

    private function validate_tour(array $tour): ?array {
        $name = $this->clean_string($tour['name'] ?? '');
        $ville = $this->clean_string($tour['ville'] ?? '');
        $duration_days = $this->nullable_int($tour['duration_days'] ?? null);
        $duration_nights = $this->nullable_int($tour['duration_nights'] ?? null);
        $base_price_adult = $this->nullable_money($tour['base_price_adult'] ?? null);
        $base_price_child = $this->nullable_money($tour['base_price_child'] ?? null);
        $min_capacity = $this->nullable_int($tour['min_capacity'] ?? null);
        $max_capacity = $this->nullable_int($tour['max_capacity'] ?? null);

        if ($name === '') {
            $this->add_error('tour_name_required', 'tour.name', 'Tour name is required.');
        }

        if ($ville === '') {
            $this->add_error('tour_ville_required', 'tour.ville', 'Tour city is required.');
        }

        if ($duration_days === null || $duration_days < 1) {
            $this->add_error('duration_days_invalid', 'tour.duration_days', 'Duration days must be at least 1.');
        }

        if ($duration_nights === null || $duration_nights < 0) {
            $this->add_error('duration_nights_invalid', 'tour.duration_nights', 'Duration nights must be zero or greater.');
        }

        if ($duration_days !== null && $duration_nights !== null && $duration_nights >= $duration_days) {
            $this->add_error('duration_nights_too_high', 'tour.duration_nights', 'Duration nights must be lower than duration days.');
        }

        if ($base_price_adult === null || $base_price_adult <= 0) {
            $this->add_error('adult_price_invalid', 'tour.base_price_adult', 'Adult base price must be greater than zero.');
        }

        if ($base_price_child === null || $base_price_child < 0) {
            $this->add_error('child_price_invalid', 'tour.base_price_child', 'Child base price must be zero or greater.');
        }

        if ($min_capacity === null || $min_capacity < 1) {
            $this->add_error('min_capacity_invalid', 'tour.min_capacity', 'Minimum capacity must be at least 1.');
        }

        if ($max_capacity === null || ($min_capacity !== null && $max_capacity < $min_capacity)) {
            $this->add_error('max_capacity_invalid', 'tour.max_capacity', 'Maximum capacity must be greater than or equal to minimum capacity.');
        }

        if (count($this->errors) > 0 && ($duration_days === null || $duration_nights === null || $base_price_adult === null || $base_price_child === null || $min_capacity === null || $max_capacity === null)) {
            return null;
        }

        return [
            'name' => $name,
            'ville' => $ville,
            'duration_days' => (int) $duration_days,
            'duration_nights' => (int) $duration_nights,
            'duration_minutes' => (int) $duration_days * 1440,
            'base_price_adult' => $base_price_adult,
            'base_price_child' => $base_price_child,
            'min_capacity' => (int) $min_capacity,
            'max_capacity' => (int) $max_capacity,
        ];
    }

    private function validate_departures(array $departures, int $min_capacity): array {
        if (count($departures) === 0) {
            $this->add_error('departures_required', 'departures', 'At least one departure is required.');
            return [];
        }

        $normalized = [];
        $dates = [];

        foreach ($departures as $index => $departure) {
            $field = 'departures.' . $index;
            $departure = (array) $departure;
            $date = $this->clean_string($departure['departure_date'] ?? '');
            $time = $this->normalize_time($departure['reference_start_time'] ?? '');
            $capacity_total = $this->nullable_int($departure['capacity_total'] ?? null);
            $minimum_to_operate = $this->nullable_int($departure['minimum_to_operate'] ?? null);
            $cutoff = $this->nullable_string($departure['booking_cutoff_datetime'] ?? null);
            $status = strtolower($this->clean_string($departure['status'] ?? ''));

            if (!$this->is_valid_date($date)) {
                $this->add_error('departure_date_invalid', $field . '.departure_date', 'Departure date must use YYYY-MM-DD.');
            } elseif (isset($dates[$date])) {
                $this->add_error('departure_date_duplicate', $field . '.departure_date', 'Departure dates must be unique.');
            } else {
                $dates[$date] = true;
            }

            if ($time === '') {
                $this->add_error('reference_start_time_invalid', $field . '.reference_start_time', 'Reference start time must be valid.');
            }

            if ($capacity_total === null || $capacity_total <= 0) {
                $this->add_error('departure_capacity_invalid', $field . '.capacity_total', 'Departure capacity must be greater than zero.');
            }

            if ($minimum_to_operate === null || $minimum_to_operate < 1 || ($capacity_total !== null && $minimum_to_operate > $capacity_total)) {
                $this->add_error('minimum_to_operate_invalid', $field . '.minimum_to_operate', 'Minimum to operate must be between 1 and departure capacity.');
            }

            if ($min_capacity > 0 && $capacity_total !== null && $min_capacity > $capacity_total) {
                $this->add_error('departure_below_booking_minimum', $field . '.capacity_total', 'Departure capacity must support the minimum booking capacity.');
            }

            if ($cutoff !== null) {
                if (!$this->is_valid_datetime($cutoff)) {
                    $this->add_error('booking_cutoff_invalid', $field . '.booking_cutoff_datetime', 'Booking cutoff must use YYYY-MM-DD HH:MM:SS.');
                } elseif ($this->is_valid_date($date) && $time !== '' && $cutoff >= $date . ' ' . $time) {
                    $this->add_error('booking_cutoff_too_late', $field . '.booking_cutoff_datetime', 'Booking cutoff must be before departure start.');
                }
            }

            if (!in_array($status, ['open', 'confirmed', 'closed', 'cancelled'], true)) {
                $this->add_error('departure_status_invalid', $field . '.status', 'Departure status is invalid.');
            }

            $normalized[] = [
                'departure_date' => $date,
                'reference_start_time' => $time,
                'capacity_total' => $capacity_total,
                'minimum_to_operate' => $minimum_to_operate,
                'booking_cutoff_datetime' => $cutoff,
                'status' => $status,
            ];
        }

        return $normalized;
    }

    private function validate_pickups(array $pickups): array {
        if (count($pickups) === 0) {
            $this->add_error('pickups_required', 'pickups', 'At least one pickup is required.');
            return [];
        }

        $normalized = [];
        $active_count = 0;
        $active_sort_orders = [];

        foreach ($pickups as $index => $pickup) {
            $field = 'pickups.' . $index;
            $pickup = (array) $pickup;
            $city = $this->clean_string($pickup['city'] ?? '');
            $meeting_point = $this->clean_string($pickup['meeting_point'] ?? '');
            $address = $this->nullable_string($pickup['address'] ?? null);
            $pickup_time = $this->normalize_time($pickup['pickup_time'] ?? '');
            $arrival_before_minutes = $this->nullable_int($pickup['arrival_before_minutes'] ?? null);
            $note = $this->nullable_string($pickup['note'] ?? null);
            $sort_order = $this->nullable_int($pickup['sort_order'] ?? null);
            $status = strtolower($this->clean_string($pickup['status'] ?? ''));

            if ($city === '') {
                $this->add_error('pickup_city_required', $field . '.city', 'Pickup city is required.');
            }

            if ($meeting_point === '') {
                $this->add_error('pickup_meeting_point_required', $field . '.meeting_point', 'Pickup meeting point is required.');
            }

            if ($pickup_time === '') {
                $this->add_error('pickup_time_invalid', $field . '.pickup_time', 'Pickup time must be valid.');
            }

            if ($arrival_before_minutes === null || $arrival_before_minutes < 0) {
                $this->add_error('arrival_before_minutes_invalid', $field . '.arrival_before_minutes', 'Arrival-before value must be zero or greater.');
            }

            if ($sort_order === null || $sort_order < 0) {
                $this->add_error('pickup_sort_order_invalid', $field . '.sort_order', 'Pickup sort order must be zero or greater.');
            }

            if (!in_array($status, ['active', 'inactive'], true)) {
                $this->add_error('pickup_status_invalid', $field . '.status', 'Pickup status is invalid.');
            }

            if ($status === 'active') {
                $active_count++;
                if ($sort_order !== null) {
                    if (isset($active_sort_orders[$sort_order])) {
                        $this->add_error('pickup_sort_order_duplicate', $field . '.sort_order', 'Active pickup sort order values must be unique.');
                    }
                    $active_sort_orders[$sort_order] = true;
                }
            }

            $normalized[] = [
                'city' => $city,
                'meeting_point' => $meeting_point,
                'address' => $address,
                'pickup_time' => $pickup_time,
                'arrival_before_minutes' => $arrival_before_minutes,
                'note' => $note,
                'sort_order' => $sort_order,
                'status' => $status,
            ];
        }

        if ($active_count === 0) {
            $this->add_error('active_pickup_required', 'pickups', 'At least one active pickup is required.');
        }

        return $normalized;
    }

    private function validate_technical_slot($slot): ?array {
        if (!is_array($slot)) {
            $this->add_error('technical_slot_required', 'technical_slot', 'Exactly one technical slot is required.');
            return null;
        }

        $start_time = $this->normalize_time($slot['start_time'] ?? '');
        $end_time = $this->normalize_time($slot['end_time'] ?? '');
        $week_days = $this->normalize_week_days($slot['week_days'] ?? null);
        $status = strtolower($this->clean_string($slot['status'] ?? ''));

        if ($start_time === '') {
            $this->add_error('technical_slot_start_invalid', 'technical_slot.start_time', 'Technical slot start time must be valid.');
        }

        if ($end_time === '') {
            $this->add_error('technical_slot_end_invalid', 'technical_slot.end_time', 'Technical slot end time must be valid.');
        }

        if ($status !== 'active') {
            $this->add_error('technical_slot_status_invalid', 'technical_slot.status', 'Technical slot must be active.');
        }

        if ($week_days !== [1, 2, 3, 4, 5, 6, 7]) {
            $this->add_error('technical_slot_week_days_invalid', 'technical_slot.week_days', 'Technical slot week days must cover all weekdays.');
        }

        return [
            'start_time' => $start_time,
            'end_time' => $end_time,
            'week_days' => $week_days,
            'status' => $status,
        ];
    }

    private function validate_seasonal_pricing(array $rows): array {
        $normalized = [];

        foreach ($rows as $index => $row) {
            $field = 'seasonal_pricing.' . $index;
            $row = (array) $row;
            $season_name = $this->clean_string($row['season_name'] ?? '');
            $season_type = strtolower($this->clean_string($row['season_type'] ?? ''));
            $start_date = $this->clean_string($row['start_date'] ?? '');
            $end_date = $this->clean_string($row['end_date'] ?? '');
            $adult_price = $this->nullable_money($row['adult_price'] ?? null);
            $child_price = $this->nullable_money($row['child_price'] ?? null);
            $multiplier = array_key_exists('multiplier', $row) ? $this->nullable_money($row['multiplier']) : null;
            $status = strtolower($this->clean_string($row['status'] ?? ''));

            if ($season_name === '') {
                $this->add_error('season_name_required', $field . '.season_name', 'Season name is required.');
            }

            if (!in_array($season_type, ['low', 'medium', 'high', 'peak'], true)) {
                $this->add_error('season_type_invalid', $field . '.season_type', 'Season type is invalid.');
            }

            if (!$this->is_valid_date($start_date)) {
                $this->add_error('season_start_date_invalid', $field . '.start_date', 'Season start date must use YYYY-MM-DD.');
            }

            if (!$this->is_valid_date($end_date)) {
                $this->add_error('season_end_date_invalid', $field . '.end_date', 'Season end date must use YYYY-MM-DD.');
            }

            if ($this->is_valid_date($start_date) && $this->is_valid_date($end_date) && $start_date > $end_date) {
                $this->add_error('season_date_range_invalid', $field . '.end_date', 'Season end date must be on or after start date.');
            }

            if ($adult_price === null || $adult_price <= 0) {
                $this->add_error('season_adult_price_invalid', $field . '.adult_price', 'Season adult price must be greater than zero.');
            }

            if ($child_price === null || $child_price < 0) {
                $this->add_error('season_child_price_invalid', $field . '.child_price', 'Season child price must be zero or greater.');
            }

            if (array_key_exists('multiplier', $row) && ($multiplier === null || $multiplier <= 0)) {
                $this->add_error('season_multiplier_invalid', $field . '.multiplier', 'Season multiplier must be greater than zero.');
            }

            if (!in_array($status, ['active', 'inactive'], true)) {
                $this->add_error('season_status_invalid', $field . '.status', 'Season status is invalid.');
            }

            $normalized[] = [
                'season_name' => $season_name,
                'season_type' => $season_type,
                'start_date' => $start_date,
                'end_date' => $end_date,
                'adult_price' => $adult_price,
                'child_price' => $child_price,
                'multiplier' => $multiplier,
                'status' => $status,
            ];
        }

        $this->detect_seasonal_overlaps($normalized);

        return $normalized;
    }

    private function validate_pricing_rules(array $rows): array {
        $normalized = [];

        foreach ($rows as $index => $row) {
            $field = 'pricing_rules.' . $index;
            $row = (array) $row;
            $rule_type = strtolower($this->clean_string($row['rule_type'] ?? ''));
            $min_people = $this->nullable_int($row['min_people'] ?? null);
            $max_people = $this->nullable_int($row['max_people'] ?? null);
            $adjustment_type = strtolower($this->clean_string($row['adjustment_type'] ?? ''));
            $adjustment_value = $this->nullable_money($row['adjustment_value'] ?? null);
            $start_date = $this->nullable_string($row['start_date'] ?? null);
            $end_date = $this->nullable_string($row['end_date'] ?? null);

            if ($rule_type !== 'group_discount') {
                $this->add_error('pricing_rule_type_invalid', $field . '.rule_type', 'Only group discount pricing rules are supported.');
            }

            if ($min_people === null || $min_people < 1) {
                $this->add_error('pricing_rule_min_people_invalid', $field . '.min_people', 'Minimum people must be at least 1.');
            }

            if ($max_people === null || ($min_people !== null && $max_people < $min_people)) {
                $this->add_error('pricing_rule_max_people_invalid', $field . '.max_people', 'Maximum people must be greater than or equal to minimum people.');
            }

            if (!in_array($adjustment_type, ['percentage', 'fixed'], true)) {
                $this->add_error('pricing_rule_adjustment_type_invalid', $field . '.adjustment_type', 'Adjustment type is invalid.');
            }

            if ($adjustment_value === null || $adjustment_value == 0.0) {
                $this->add_error('pricing_rule_adjustment_value_invalid', $field . '.adjustment_value', 'Adjustment value must be numeric and non-zero.');
            } elseif ($adjustment_type === 'percentage' && abs($adjustment_value) >= 100) {
                $this->add_error('pricing_rule_percentage_invalid', $field . '.adjustment_value', 'Percentage discount magnitude must be lower than 100.');
            } elseif ($adjustment_type === 'fixed' && abs($adjustment_value) <= 0) {
                $this->add_error('pricing_rule_fixed_invalid', $field . '.adjustment_value', 'Fixed discount magnitude must be greater than zero.');
            }

            if ($start_date !== null && !$this->is_valid_date($start_date)) {
                $this->add_error('pricing_rule_start_date_invalid', $field . '.start_date', 'Rule start date must use YYYY-MM-DD.');
            }

            if ($end_date !== null && !$this->is_valid_date($end_date)) {
                $this->add_error('pricing_rule_end_date_invalid', $field . '.end_date', 'Rule end date must use YYYY-MM-DD.');
            }

            if ($start_date !== null && $end_date !== null && $this->is_valid_date($start_date) && $this->is_valid_date($end_date) && $start_date > $end_date) {
                $this->add_error('pricing_rule_date_range_invalid', $field . '.end_date', 'Rule end date must be on or after start date.');
            }

            $normalized[] = [
                'rule_type' => $rule_type,
                'min_people' => $min_people,
                'max_people' => $max_people,
                'adjustment_type' => $adjustment_type,
                'adjustment_value' => $adjustment_value,
                'start_date' => $start_date,
                'end_date' => $end_date,
            ];
        }

        $this->detect_pricing_rule_overlaps($normalized);

        return $normalized;
    }

    private function detect_seasonal_overlaps(array $rows): void {
        $active = array_values(array_filter($rows, static function ($row) {
            return ($row['status'] ?? '') === 'active'
                && is_string($row['start_date'] ?? null)
                && is_string($row['end_date'] ?? null);
        }));

        for ($i = 0; $i < count($active); $i++) {
            for ($j = $i + 1; $j < count($active); $j++) {
                if ($active[$i]['start_date'] <= $active[$j]['end_date'] && $active[$j]['start_date'] <= $active[$i]['end_date']) {
                    $this->add_error('seasonal_period_overlap', 'seasonal_pricing', 'Active seasonal pricing periods must not overlap.');
                    return;
                }
            }
        }
    }

    private function detect_pricing_rule_overlaps(array $rows): void {
        $eligible = array_values(array_filter($rows, static function ($row) {
            return ($row['rule_type'] ?? '') === 'group_discount'
                && is_int($row['min_people'] ?? null)
                && is_int($row['max_people'] ?? null);
        }));

        for ($i = 0; $i < count($eligible); $i++) {
            for ($j = $i + 1; $j < count($eligible); $j++) {
                $people_overlap = $eligible[$i]['min_people'] <= $eligible[$j]['max_people']
                    && $eligible[$j]['min_people'] <= $eligible[$i]['max_people'];
                $date_overlap = $this->date_ranges_overlap(
                    $eligible[$i]['start_date'],
                    $eligible[$i]['end_date'],
                    $eligible[$j]['start_date'],
                    $eligible[$j]['end_date']
                );

                if ($people_overlap && $date_overlap) {
                    $this->add_error('pricing_rule_overlap', 'pricing_rules', 'Group discount rules must not overlap by people range and date range.');
                    return;
                }
            }
        }
    }

    private function date_ranges_overlap(?string $start_a, ?string $end_a, ?string $start_b, ?string $end_b): bool {
        if ($end_a !== null && $start_b !== null && $end_a < $start_b) {
            return false;
        }

        if ($end_b !== null && $start_a !== null && $end_b < $start_a) {
            return false;
        }

        return true;
    }

    private function normalize_week_days($value): array {
        if (is_string($value)) {
            $parts = preg_split('/\s*,\s*/', trim($value));
        } elseif (is_array($value)) {
            $parts = $value;
        } else {
            return [];
        }

        $days = [];
        foreach ($parts as $part) {
            if (is_numeric($part)) {
                $days[] = (int) $part;
            }
        }

        $days = array_values(array_unique($days));
        sort($days, SORT_NUMERIC);

        return $days;
    }

    private function normalize_time($value): string {
        $time = $this->clean_string($value);
        if (!preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $time, $matches)) {
            return '';
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        $second = isset($matches[3]) && $matches[3] !== '' ? (int) $matches[3] : 0;

        if ($hour > 23 || $minute > 59 || $second > 59) {
            return '';
        }

        return sprintf('%02d:%02d:%02d', $hour, $minute, $second);
    }

    private function nullable_int($value): ?int {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', trim($value))) {
            return (int) $value;
        }

        return null;
    }

    private function nullable_money($value): ?float {
        if (!is_numeric($value)) {
            return null;
        }

        return round((float) $value, 2);
    }

    private function nullable_string($value): ?string {
        if ($value === null) {
            return null;
        }

        $value = $this->clean_string($value);
        return $value === '' ? null : $value;
    }

    private function clean_string($value): string {
        $value = trim((string) $value);
        if (function_exists('sanitize_text_field')) {
            return sanitize_text_field($value);
        }

        return trim(strip_tags($value));
    }

    private function is_valid_date(string $date): bool {
        $date_object = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $date_object instanceof DateTimeImmutable && $date_object->format('Y-m-d') === $date;
    }

    private function is_valid_datetime(string $datetime): bool {
        $date_object = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $datetime);
        return $date_object instanceof DateTimeImmutable && $date_object->format('Y-m-d H:i:s') === $datetime;
    }

    private function select_all(string $sql, string $types = '', array $params = []): array {
        $this->last_query_failed = false;
        $stmt = $this->connection->prepare($sql);
        if (!$stmt) {
            $this->last_query_failed = true;
            $this->log('Preflight statement preparation failed.');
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
            $this->log('Preflight statement execution failed.');
            return [];
        }

        $rows = $this->fetch_assoc_rows($stmt);
        $stmt->close();

        return $rows;
    }

    private function bind_params(mysqli_stmt $stmt, string $types, array $params): bool {
        if (strlen($types) !== count($params)) {
            $this->log('Preflight statement parameter mismatch.');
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

    private function add_error(string $code, string $field, string $message): void {
        $this->errors[] = [
            'code' => $code,
            'field' => $field,
            'message' => $message,
        ];
    }

    private function add_warning(string $code, string $field, string $message): void {
        $this->warnings[] = [
            'code' => $code,
            'field' => $field,
            'message' => $message,
        ];
    }

    private function log(string $message): void {
        if (function_exists('error_log')) {
            error_log('MRHBA Organized Trip Provisioning Preflight Validator: ' . $message);
        }
    }
}
