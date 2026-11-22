<?php
/**
 * Frontend shortcode and AJAX controller for Organized Trip booking.
 *
 * @package MRHBAZHNI_BOOKING
 */

if (!defined('ABSPATH')) {
    exit;
}

class CityToursOrganizedTripBookingFrontend {
    private const NONCE_ACTION = 'mrhba_organized_trip_booking';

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
     * @var CityToursOrganizedTripPricingResolver
     */
    private $pricing_resolver;

    /**
     * @var CityToursOrganizedTripCartService
     */
    private $cart_service;

    /**
     * @var bool
     */
    private $hooks_registered = false;

    public function __construct(
        CityToursOrganizedTripRepository $repository,
        CityToursOrganizedTripDomain $domain,
        CityToursOrganizedTripCapacityLockAdapter $capacity_lock_adapter,
        CityToursOrganizedTripPricingResolver $pricing_resolver,
        CityToursOrganizedTripCartService $cart_service
    ) {
        $this->repository = $repository;
        $this->domain = $domain;
        $this->capacity_lock_adapter = $capacity_lock_adapter;
        $this->pricing_resolver = $pricing_resolver;
        $this->cart_service = $cart_service;
    }

    public function register_hooks(): void {
        if ($this->hooks_registered) {
            return;
        }

        add_shortcode('mrhba_organized_trip_booking', [$this, 'render_shortcode']);
        add_action('wp_ajax_mrhba_organized_trip_quote', [$this, 'ajax_quote']);
        add_action('wp_ajax_nopriv_mrhba_organized_trip_quote', [$this, 'ajax_quote']);
        add_action('wp_ajax_mrhba_organized_trip_add_to_cart', [$this, 'ajax_add_to_cart']);
        add_action('wp_ajax_nopriv_mrhba_organized_trip_add_to_cart', [$this, 'ajax_add_to_cart']);

        $this->hooks_registered = true;
    }

    public function render_shortcode($atts = []): string {
        $atts = shortcode_atts([
            'product_id' => 0,
        ], (array) $atts, 'mrhba_organized_trip_booking');

        $product_id = $this->resolve_product_id((int) $atts['product_id']);
        if ($product_id <= 0 || !$this->domain->is_organized_product($product_id)) {
            return '';
        }

        $tour = $this->domain->resolve_active_tour_for_product($product_id);
        if (!$tour) {
            return '';
        }

        $tour_id = (int) ($tour['tour_id'] ?? 0);
        $departures = $this->get_bookable_departures($tour_id);
        $pickups = $this->get_pickups($tour_id);

        if (!$departures || !$pickups) {
            return '';
        }

        $this->enqueue_assets();

        $template = CTB_PLUGIN_PATH . 'templates/organized-trip-booking.php';
        if (!file_exists($template)) {
            return '';
        }

        $view = [
            'product_id' => $product_id,
            'tour_name' => (string) ($tour['name'] ?? ''),
            'departures' => $departures,
            'pickups' => $pickups,
            'adults' => 1,
            'children' => 0,
            'session_id' => $this->generate_session_id(),
            'transaction_token' => $this->generate_transaction_token(),
        ];

        ob_start();
        include $template;
        return (string) ob_get_clean();
    }

    public function ajax_quote(): void {
        if (!$this->is_post_request()) {
            $this->send_error('invalid_request');
        }

        if (!$this->verify_ajax_nonce()) {
            $this->send_error('invalid_request');
        }

        $request = $this->normalize_ajax_request();
        $validated = $this->validate_booking_selection($request);
        if (!$validated['success']) {
            $this->send_error($validated['code']);
        }

        $tour = $validated['tour'];
        $departure = $validated['departure'];
        $pickup = $validated['pickup'];
        $total_participants = (int) $validated['total_participants'];

        $snapshot = $this->capacity_lock_adapter->get_capacity_snapshot((int) $tour['tour_id'], $request['departure_id']);
        if (empty($snapshot['success']) || $total_participants > (int) ($snapshot['remaining'] ?? 0)) {
            $this->send_error('capacity_unavailable');
        }

        $pricing = $this->pricing_resolver->resolve(
            (int) $tour['tour_id'],
            (string) $departure['departure_date'],
            $request['adults'],
            $request['children']
        );

        if (!$this->pricing_is_valid($pricing)) {
            $this->send_error('pricing_unavailable');
        }

        wp_send_json_success([
            'code' => 'quote_ready',
            'available' => true,
            'currency' => 'EUR',
            'departure' => [
                'label' => $this->format_date((string) $departure['departure_date']),
                'state' => $this->format_departure_state($this->domain->get_departure_confirmation_state($departure)),
            ],
            'pickup' => [
                'label' => $this->build_pickup_label($pickup),
                'time' => $this->format_time((string) ($pickup['pickup_time'] ?? '')),
            ],
            'travellers' => [
                'label' => $this->format_travellers($request['adults'], $request['children']),
                'total' => $total_participants,
            ],
            'price' => [
                'total' => number_format((float) $pricing['total_price'], 2, '.', ''),
                'display' => number_format((float) $pricing['total_price'], 2, '.', '') . ' EUR',
            ],
        ]);
    }

    public function ajax_add_to_cart(): void {
        if (!$this->is_post_request()) {
            $this->send_error('invalid_request');
        }

        if (!$this->verify_ajax_nonce()) {
            $this->send_error('invalid_request');
        }

        $request = $this->normalize_ajax_request();
        $validated = $this->validate_booking_selection($request);
        if (!$validated['success']) {
            $this->send_error($validated['code']);
        }

        $snapshot = $this->capacity_lock_adapter->get_capacity_snapshot(
            (int) $validated['tour']['tour_id'],
            $request['departure_id']
        );

        if (empty($snapshot['success']) || (int) $validated['total_participants'] > (int) ($snapshot['remaining'] ?? 0)) {
            $this->send_error('capacity_unavailable');
        }

        $this->ensure_woocommerce_session();

        $result = $this->cart_service->start_and_add([
            'product_id' => $request['product_id'],
            'departure_id' => $request['departure_id'],
            'pickup_id' => $request['pickup_id'],
            'adults' => $request['adults'],
            'children' => $request['children'],
            'session_id' => $request['session_id'],
            'transaction_token' => $request['transaction_token'],
        ]);

        if (empty($result['success'])) {
            $this->send_error((string) ($result['code'] ?? 'booking_failed'));
        }

        wp_send_json_success([
            'code' => (string) ($result['code'] ?? 'cart_booking_added'),
            'checkout_url' => function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/checkout/'),
        ]);
    }

    private function resolve_product_id(int $override_product_id): int {
        if ($override_product_id > 0 && get_post_type($override_product_id) === 'product') {
            return $override_product_id;
        }

        if (function_exists('is_product') && is_product()) {
            $queried = get_queried_object_id();
            return $queried ? (int) $queried : 0;
        }

        global $product, $post;
        if (is_object($product) && method_exists($product, 'get_id')) {
            return (int) $product->get_id();
        }

        if ($post && isset($post->ID) && get_post_type((int) $post->ID) === 'product') {
            return (int) $post->ID;
        }

        return 0;
    }

    private function get_bookable_departures(int $tour_id): array {
        $today = function_exists('current_time') ? current_time('Y-m-d') : date('Y-m-d');
        $departures = [];

        foreach ($this->repository->get_future_departures($tour_id, $today) as $departure) {
            $departure_id = (int) ($departure['departure_id'] ?? 0);
            $validation = $this->domain->validate_departure($tour_id, $departure_id);
            if (empty($validation['valid'])) {
                continue;
            }

            $snapshot = $this->capacity_lock_adapter->get_capacity_snapshot($tour_id, $departure_id);
            if (empty($snapshot['success']) || (int) ($snapshot['remaining'] ?? 0) <= 0) {
                continue;
            }

            $state = $this->domain->get_departure_confirmation_state($departure);
            $departures[] = [
                'departure_id' => $departure_id,
                'date' => (string) ($departure['departure_date'] ?? ''),
                'label' => $this->format_date((string) ($departure['departure_date'] ?? '')),
                'state' => $state,
                'state_label' => $this->format_departure_state($state),
            ];
        }

        return $departures;
    }

    private function get_pickups(int $tour_id): array {
        $pickups = [];

        foreach ($this->repository->get_active_pickup_points($tour_id) as $pickup) {
            $pickups[] = [
                'pickup_id' => (int) ($pickup['pickup_id'] ?? 0),
                'label' => $this->build_pickup_label($pickup),
                'time' => $this->format_time((string) ($pickup['pickup_time'] ?? '')),
                'arrival_before_minutes' => (int) ($pickup['arrival_before_minutes'] ?? 0),
                'note' => trim((string) ($pickup['note'] ?? '')),
            ];
        }

        return array_values(array_filter($pickups, static function ($pickup) {
            return $pickup['pickup_id'] > 0 && $pickup['label'] !== '';
        }));
    }

    private function validate_booking_selection(array $request): array {
        if ($request['product_id'] <= 0 || !$this->domain->is_organized_product($request['product_id'])) {
            return $this->validation_failure('not_organized_product');
        }

        $tour = $this->domain->resolve_active_tour_for_product($request['product_id']);
        if (!$tour) {
            return $this->validation_failure('tour_mapping_unavailable');
        }

        $tour_id = (int) ($tour['tour_id'] ?? 0);
        if ($tour_id <= 0 || $request['departure_id'] <= 0 || $request['pickup_id'] <= 0) {
            return $this->validation_failure('invalid_booking_request');
        }

        $departure_validation = $this->domain->validate_departure($tour_id, $request['departure_id']);
        if (empty($departure_validation['valid'])) {
            return $this->validation_failure((string) ($departure_validation['code'] ?? 'departure_not_found'));
        }

        $participant_validation = $this->domain->validate_participants($tour, $request['adults'], $request['children']);
        if (empty($participant_validation['valid'])) {
            return $this->validation_failure((string) ($participant_validation['code'] ?? 'invalid_participants'));
        }

        $pickup_validation = $this->domain->validate_pickup($tour_id, $request['pickup_id']);
        if (empty($pickup_validation['valid'])) {
            return $this->validation_failure((string) ($pickup_validation['code'] ?? 'pickup_not_found'));
        }

        return [
            'success' => true,
            'code' => 'ok',
            'tour' => $tour,
            'departure' => $departure_validation['departure'],
            'pickup' => $pickup_validation['pickup'],
            'total_participants' => (int) $participant_validation['total_participants'],
        ];
    }

    private function normalize_ajax_request(): array {
        return [
            'product_id' => $this->positive_int($_POST['product_id'] ?? 0),
            'departure_id' => $this->positive_int($_POST['departure_id'] ?? 0),
            'pickup_id' => $this->positive_int($_POST['pickup_id'] ?? 0),
            'adults' => $this->positive_int($_POST['adults'] ?? 0),
            'children' => $this->positive_int($_POST['children'] ?? 0),
            'session_id' => sanitize_text_field((string) ($_POST['session_id'] ?? '')),
            'transaction_token' => sanitize_text_field((string) ($_POST['transaction_token'] ?? '')),
        ];
    }

    private function is_post_request(): bool {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST';
    }

    private function positive_int($value): int {
        return max(0, (int) $value);
    }

    private function verify_ajax_nonce(): bool {
        $nonce = sanitize_text_field((string) ($_POST['nonce'] ?? ''));
        return $nonce !== '' && wp_verify_nonce($nonce, self::NONCE_ACTION);
    }

    private function enqueue_assets(): void {
        $css = CTB_PLUGIN_PATH . 'assets/organized-trip-booking.css';
        $js = CTB_PLUGIN_PATH . 'assets/organized-trip-booking.js';

        wp_enqueue_style(
            'mrhba-organized-trip-booking',
            CTB_PLUGIN_URL . 'assets/organized-trip-booking.css',
            [],
            file_exists($css) ? (string) filemtime($css) : '1.0.0'
        );

        wp_enqueue_script(
            'mrhba-organized-trip-booking',
            CTB_PLUGIN_URL . 'assets/organized-trip-booking.js',
            [],
            file_exists($js) ? (string) filemtime($js) : '1.0.0',
            true
        );

        wp_localize_script('mrhba-organized-trip-booking', 'mrhbaOrganizedBooking', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE_ACTION),
            'checkout_url' => function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/checkout/'),
            'i18n' => [
                'chooseDeparture' => __('Please choose a departure.', 'mrhbazhni-booking'),
                'choosePickup' => __('Please choose a pickup point.', 'mrhbazhni-booking'),
                'checkTravellers' => __('Please check the number of travellers.', 'mrhbazhni-booking'),
                'loading' => __('Checking availability...', 'mrhbazhni-booking'),
                'continue' => __('Continue to checkout', 'mrhbazhni-booking'),
                'unavailable' => __('This trip is temporarily unavailable.', 'mrhbazhni-booking'),
                'defaultError' => __("We couldn't complete your booking. Please try again or contact us.", 'mrhbazhni-booking'),
            ],
        ]);
    }

    private function ensure_woocommerce_session(): void {
        if (!function_exists('WC')) {
            return;
        }

        if (WC()->session && method_exists(WC()->session, 'set_customer_session_cookie')) {
            WC()->session->set_customer_session_cookie(true);
        }

        if (!WC()->cart && function_exists('wc_load_cart')) {
            wc_load_cart();
        }
    }

    private function generate_transaction_token(): string {
        if (function_exists('wp_generate_uuid4')) {
            return 'organized:' . wp_generate_uuid4();
        }

        return 'organized:' . bin2hex(random_bytes(16));
    }

    private function generate_session_id(): string {
        if (function_exists('WC') && WC()->session && method_exists(WC()->session, 'get_customer_id')) {
            $session_id = sanitize_text_field((string) WC()->session->get_customer_id());
            if ($session_id !== '') {
                return $session_id;
            }
        }

        if (function_exists('wp_generate_uuid4')) {
            return 'organized-session:' . wp_generate_uuid4();
        }

        return 'organized-session:' . bin2hex(random_bytes(16));
    }

    private function pricing_is_valid(array $pricing): bool {
        foreach (['adult_price', 'child_price', 'subtotal', 'discount_rate', 'discount_amount', 'total_price'] as $key) {
            if (!isset($pricing[$key]) || !is_numeric($pricing[$key])) {
                return false;
            }
        }

        return (float) $pricing['total_price'] > 0;
    }

    private function validation_failure(string $code): array {
        return [
            'success' => false,
            'code' => $code,
        ];
    }

    private function send_error(string $code): void {
        wp_send_json_error([
            'code' => $code,
            'message' => $this->customer_message_for_code($code),
        ]);
    }

    private function customer_message_for_code(string $code): string {
        $messages = [
            'invalid_product' => __('This trip is temporarily unavailable.', 'mrhbazhni-booking'),
            'not_organized_product' => __('This trip is temporarily unavailable.', 'mrhbazhni-booking'),
            'tour_mapping_unavailable' => __('This trip is temporarily unavailable.', 'mrhbazhni-booking'),
            'departure_not_found' => __('This departure is no longer available. Please choose another date.', 'mrhbazhni-booking'),
            'departure_cancelled' => __('This departure is no longer available. Please choose another date.', 'mrhbazhni-booking'),
            'departure_closed' => __('This departure is no longer available. Please choose another date.', 'mrhbazhni-booking'),
            'departure_past' => __('This departure is no longer available. Please choose another date.', 'mrhbazhni-booking'),
            'booking_cutoff_reached' => __('This departure is no longer available. Please choose another date.', 'mrhbazhni-booking'),
            'invalid_participants' => __('Please check the number of travellers.', 'mrhbazhni-booking'),
            'invalid_adults' => __('Please check the number of travellers.', 'mrhbazhni-booking'),
            'invalid_children' => __('Please check the number of travellers.', 'mrhbazhni-booking'),
            'minimum_participants' => __('Please check the number of travellers.', 'mrhbazhni-booking'),
            'maximum_participants' => __('Please check the number of travellers.', 'mrhbazhni-booking'),
            'pickup_not_found' => __('Please choose a valid pickup point.', 'mrhbazhni-booking'),
            'pricing_unavailable' => __('Price is temporarily unavailable. Please try again.', 'mrhbazhni-booking'),
            'capacity_unavailable' => __('There are not enough places available for this departure.', 'mrhbazhni-booking'),
            'insufficient_capacity' => __('There are not enough places available for this departure.', 'mrhbazhni-booking'),
            'cart_not_empty' => __('Your cart already contains a booking. Please complete it or remove it before starting another one.', 'mrhbazhni-booking'),
            'cart_token_conflict' => __('Your cart already contains a booking. Please complete it or remove it before starting another one.', 'mrhbazhni-booking'),
        ];

        return $messages[$code] ?? __("We couldn't complete your booking. Please try again or contact us.", 'mrhbazhni-booking');
    }

    private function build_pickup_label(array $pickup): string {
        $parts = [];
        foreach (['city', 'meeting_point'] as $key) {
            $value = trim((string) ($pickup[$key] ?? ''));
            if ($value !== '') {
                $parts[] = $value;
            }
        }

        return implode(' - ', $parts);
    }

    private function format_departure_state(string $state): string {
        return $state === 'confirmed'
            ? __('Confirmed departure', 'mrhbazhni-booking')
            : __('Available departure', 'mrhbazhni-booking');
    }

    private function format_travellers(int $adults, int $children): string {
        $parts = [];
        if ($adults > 0) {
            $parts[] = sprintf($adults === 1 ? __('%d adult', 'mrhbazhni-booking') : __('%d adults', 'mrhbazhni-booking'), $adults);
        }
        if ($children > 0) {
            $parts[] = sprintf($children === 1 ? __('%d child', 'mrhbazhni-booking') : __('%d children', 'mrhbazhni-booking'), $children);
        }

        return implode(', ', $parts);
    }

    private function format_date(string $date): string {
        $timestamp = strtotime($date);
        if (!$timestamp) {
            return $date;
        }

        return function_exists('date_i18n') ? date_i18n(get_option('date_format'), $timestamp) : date('F j, Y', $timestamp);
    }

    private function format_time(string $time): string {
        $timestamp = strtotime($time);
        if (!$timestamp) {
            return $time;
        }

        return function_exists('date_i18n') ? date_i18n('H:i', $timestamp) : date('H:i', $timestamp);
    }
}
