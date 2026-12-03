<?php
/** CLI-only contract QA: no WordPress bootstrap, database or external I/O. */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(1);
define('ABSPATH', __DIR__ . '/');
define('CTB_PLUGIN_PATH', dirname(__DIR__) . '/');
define('CTB_PLUGIN_URL', 'https://site.invalid/sub/wp-content/plugins/city-tours-booking/');
define('CTB_BOOKING_ENGINE_PATH', __DIR__ . '/_no_engine_/');
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

$assertions = 0;
$routes = [];
$hooks = [];
$localized = [];
$url_mode = 'pretty';
function expect($ok, $label) {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $GLOBALS['assertions']++;
}
function add_action($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook][] = $callback; }
function add_shortcode(...$args) {}
function register_rest_route($namespace, $path, $args) { $GLOBALS['routes']['/' . $namespace . $path] = $args; }
function __return_true() { return true; }
function wp_enqueue_style(...$args) {}
function wp_enqueue_script(...$args) {}
function wp_localize_script($handle, $name, $data) { $GLOBALS['localized'] = [$handle, $name, $data]; }
function admin_url($path) { return 'https://site.invalid/sub/wp-admin/' . $path; }
function wc_get_checkout_url() { return 'https://site.invalid/sub/checkout/'; }
function rest_url($path = '') {
    if ($GLOBALS['url_mode'] === 'plain') {
        return 'https://site.invalid/sub/index.php?rest_route=' . rawurlencode('/' . ltrim($path, '/'));
    }
    $base = $GLOBALS['url_mode'] === 'subsite' ? 'https://site.invalid/sub/' : 'https://site.invalid/';
    return $base . 'wp-json/' . ltrim($path, '/');
}
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function current_time($type) { return '2099-06-01 12:00:00'; }
function wp_generate_password($length, ...$args) { return str_repeat('t', $length); }
function get_post_status($id) { return $id === 3101 ? 'publish' : false; }
function get_option(...$args) { return false; }
function get_page_by_title(...$args) { return null; }
function wp_mail(...$args) { throw new RuntimeException('Email forbidden in contract QA'); }

class WP_REST_Response {
    public $data;
    public $status;
    public function __construct($data, $status) { $this->data = $data; $this->status = $status; }
    public function get_data() { return $this->data; }
    public function get_status() { return $this->status; }
}
class BookingRequest {
    private $data;
    public function __construct($data) { $this->data = $data; }
    public function get_json_params() { return $this->data; }
}
class BookingWpdb {
    public function prepare($query, ...$args) {
        return vsprintf($query, array_map(function($value) { return is_string($value) ? "'" . $value . "'" : $value; }, $args));
    }
}
class CityToursExternalDB {
    public static $inserts = [];
    public static $mode = 'ok';
    public static function get_row($query) {
        if (strpos($query, 'min_capacity') !== false) return ['min_capacity' => 1, 'max_capacity' => 12];
        if (strpos($query, 'wc_product_id') !== false) return ['wc_product_id' => self::$mode === 'unmapped' ? 0 : 3101];
        if (strpos($query, 'time_slots') !== false) {
            return self::$mode === 'slot_missing' ? null : ['slot_id' => 9, 'tour_id' => 27, 'start_time' => '09:00:00', 'end_time' => '11:00:00', 'week_days' => '*'];
        }
        if (strpos($query, 'tour_seasonal_pricing') !== false) return ['adult_price' => 60, 'child_price' => 30];
        if (strpos($query, 'pricing_rules') !== false) return ['adjustment_value' => 10];
        throw new RuntimeException('Unexpected mock read');
    }
    public static function insert($table, $row) {
        if ($table !== 'reservations') throw new RuntimeException('Unexpected mutation');
        if (self::$mode === 'insert_exception') throw new RuntimeException('Private backend detail');
        if (self::$mode === 'insert_failed') return false;
        self::$inserts[] = $row;
        return 91;
    }
}
$GLOBALS['wpdb'] = new BookingWpdb();

// Load the actual class only. Top-level plugin requires/hooks are never executed.
$tokens = token_get_all(file_get_contents(CTB_PLUGIN_PATH . 'city-tours-booking.php'));
$source = '';
$collect = false;
$depth = 0;
$opened = false;
foreach ($tokens as $i => $token) {
    if (!$collect && is_array($token) && $token[0] === T_CLASS) {
        $j = $i + 1;
        while (isset($tokens[$j]) && is_array($tokens[$j]) && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) $j++;
        if (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][1] === 'CityToursBooking') $collect = true;
    }
    if (!$collect) continue;
    $source .= is_array($token) ? $token[1] : $token;
    if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $opened = true; $depth++; }
    if ($token === '}') { $depth--; if ($opened && $depth === 0) break; }
}
expect($source !== '' && $depth === 0, 'actual class isolated without plugin bootstrap');
eval($source);
$booking = new CityToursBooking();
expect($hooks['rest_api_init'] === [[$booking, 'register_api_routes']], 'existing REST hook preserved');
$booking->register_api_routes();
$canonical = $routes['/city-tours/v1/init-booking'] ?? null;
$legacy = $routes['/city-tours/v1/init-booking.php'] ?? null;
expect(is_array($canonical) && $canonical === $legacy, 'canonical and legacy contracts identical');
expect($canonical['methods'] === 'POST', 'POST only');
expect($canonical['callback'] === [$booking, 'handle_booking_init_api'], 'existing callback reused');
expect($canonical['permission_callback'] === '__return_true' && call_user_func($canonical['permission_callback']), 'existing public guest permission preserved');
expect(count($routes) === 5 && isset($routes['/city-tours/v1/availability'], $routes['/city-tours/v1/reservations'], $routes['/city-tours/v1/test']), 'other existing routes unchanged');

$url_cases = [];
foreach (['pretty', 'subsite', 'plain'] as $url_mode) {
    $booking->enqueue_assets();
    expect($localized[0] === 'ctb-booking-widget' && $localized[1] === 'ctb_ajax', 'same localization handle: ' . $url_mode);
    expect($localized[2]['booking_init_url'] === rest_url('city-tours/v1/init-booking'), 'full canonical WP URL: ' . $url_mode);
    expect($localized[2]['api_base'] === rest_url('city-tours/v1/'), 'api_base compatibility: ' . $url_mode);
    expect($localized[2]['checkout_url'] === wc_get_checkout_url(), 'checkout localization unchanged');
    $url_cases[$url_mode] = $localized[2];
}

$payload = ['tour_id' => 27, 'date' => '2099-06-17', 'slot_id' => 9, 'adults' => 3, 'children' => 2, 'total_price' => 1, 'currency' => 'EUR'];
function call_booking($route, $payload, $mode = 'ok') {
    CityToursExternalDB::$mode = $mode;
    CityToursExternalDB::$inserts = [];
    return call_user_func($route['callback'], new BookingRequest($payload));
}
$success = call_booking($canonical, $payload);
expect($success->get_status() === 200 && $success->data['success'] === true, 'mock POST canonical success');
expect(count(CityToursExternalDB::$inserts) === 1, 'one in-memory insert');
expect($success->data['data']['total_price'] === 216.0, 'existing server price wins over client total');
expect($success->data['data']['reservation_id'] === 91 && $success->data['data']['wc_product_id'] === 3101, 'existing response IDs');
expect(CityToursExternalDB::$inserts[0]['status'] === 'pending' && CityToursExternalDB::$inserts[0]['currency'] === 'EUR', 'pending EUR contract unchanged');
expect($success->data['data']['time_slot'] === '09:00 - 11:00', 'time-slot response unchanged');
$old_success = call_booking($legacy, $payload);
expect($old_success->get_status() === 200 && $old_success->data === $success->data, 'legacy alias same callback response');

$invalid_cases = [
    ['tour_id' => 0], ['date' => ''], ['date' => '2099-02-30'],
    ['adults' => 0], ['children' => -1], ['adults' => 13, 'children' => 0],
];
foreach ($invalid_cases as $change) {
    $response = call_booking($canonical, array_replace($payload, $change));
    expect($response->get_status() === 400 && $response->data['success'] === false, 'existing input validation retained');
    expect(count(CityToursExternalDB::$inserts) === 0, 'no insert for invalid input');
}
foreach (['unmapped', 'slot_missing'] as $mode) {
    $response = call_booking($canonical, $payload, $mode);
    expect($response->get_status() === 400 && count(CityToursExternalDB::$inserts) === 0, 'existing mapping/slot validation: ' . $mode);
}
foreach (['insert_failed', 'insert_exception'] as $mode) {
    $response = call_booking($canonical, $payload, $mode);
    expect($response->get_status() === 500 && $response->data['success'] === false, 'existing failure response: ' . $mode);
    expect(strpos(json_encode($response->data), 'Private backend detail') === false, 'existing callback redacts exception');
}
echo 'PHP_REST_ASSERTIONS=' . $assertions . ' PASS' . PHP_EOL;
// Shared synthetic fixtures for the JS contract test; not production identifiers.
echo 'CTB_TEST_FIXTURES=' . json_encode(['localizations' => $url_cases, 'success' => $success->get_data()]) . PHP_EOL;
