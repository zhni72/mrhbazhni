<?php
/** Standalone CLI QA. All persistence is simulated in memory; never load WordPress. */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) exit(1);
define('ABSPATH', __DIR__ . '/');
$capable = true;
$assertions = 0;
class WP_Error {
    private $message;
    public function __construct($code, $message) { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function current_user_can($capability) { return $GLOBALS['capable'] && $capability === 'manage_options'; }
function wp_verify_nonce($nonce, $action) { return $nonce === 'valid' && $action === 'ctb_guide_nonce'; }
function wp_create_nonce($action) { return 'valid'; }
function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function sanitize_textarea_field($value) { return trim(strip_tags($value)); }
function sanitize_email($value) { return trim($value); }
function wp_json_encode($value, $flags = 0, $depth = 512) { return json_encode($value, $flags, $depth); }
function current_datetime() { return new DateTimeImmutable('2026-12-31 00:30:00', new DateTimeZone('Europe/Paris')); }
function current_time($type) { return '2026-12-31 00:30:00'; }
function plugin_dir_path($path) { return dirname($path) . '/'; }
function add_action($hook, $callback) {}
function do_action($hook, ...$args) {}
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_html($value) { return esc_attr($value); }
function esc_textarea($value) { return esc_attr($value); }
function esc_url($value) { return esc_attr($value); }
function admin_url($path) { return '/wp-admin/' . $path; }
function selected($actual, $expected) { if ($actual === $expected) echo 'selected'; }
function wp_nonce_field($action, $name) { echo '<input name="' . esc_attr($name) . '" value="valid">'; }
function wp_die($message) { throw new RuntimeException($message); }
function wp_send_json_error($data, $status = 200) { throw new RuntimeException('JSON_ERROR:' . $status . ':' . $data['message']); }
function wp_send_json_success($data) { throw new RuntimeException('JSON_SUCCESS'); }
function expect($condition, $label) {
    if (!$condition) throw new RuntimeException('FAIL: ' . $label);
    $GLOBALS['assertions']++;
    echo 'PASS: ' . $label . PHP_EOL;
}
function certification($overrides = []) {
    return $overrides + ['type' => 'guide_certification', 'verification_status' => 'verified', 'expiry_date' => '2026-12-31'];
}
function guide_with($qualifications, $overrides = []) {
    return $overrides + ['status' => 'active', 'is_active' => 1, 'qualifications' => $qualifications];
}
require_once __DIR__ . '/../includes/class-guide-qualification-eligibility.php';
require_once __DIR__ . '/../admin/guides/class-guide-qualification-sanitizer.php';
$rules = new CityToursGuideQualificationEligibility('2026-12-31');
$cases = [
    ['NULL', null, 'none'],
    ['empty array', '[]', 'none'],
    ['malformed JSON', '{', 'invalid'],
    ['object root', '{}', 'invalid'],
    ['pending', [certification(['verification_status' => 'pending'])], 'pending'],
    ['rejected', [certification(['verification_status' => 'rejected'])], 'rejected'],
    ['future expiry', [certification(['expiry_date' => '2027-01-01'])], 'eligible'],
    ['expiry today', [certification()], 'eligible'],
    ['expired yesterday', [certification(['expiry_date' => '2026-12-30'])], 'expired'],
    ['no recorded expiry', [certification(['expiry_date' => null])], 'eligible'],
    ['old expired and renewal', [certification(['expiry_date' => '2026-12-30']), certification()], 'eligible'],
    ['rejected and current', [certification(['verification_status' => 'rejected']), certification()], 'eligible'],
    ['unknown type', [certification(['type' => 'unknown'])], 'none'],
    ['inactive', [certification()], 'inactive', ['status' => 'inactive']],
    ['malformed entry and valid independent entry', [false, certification()], 'eligible'],
];
foreach ($cases as $case) {
    $result = $rules->get_certification_status(guide_with($case[1], $case[3] ?? []));
    expect($result['code'] === $case[2] && $result['eligible'] === ($case[2] === 'eligible'), 'matrix: ' . $case[0]);
}
expect((new CityToursGuideQualificationEligibility('2027-01-01'))->get_certification_status(guide_with([certification()]))['code'] === 'expired', 'inclusive expiry boundary +1 day');
expect((new CityToursGuideQualificationEligibility())->is_certified_guide_eligible(guide_with([certification()])), 'site date used although UTC date is previous day');
expect(!$rules->is_certified_guide_eligible(guide_with([certification()], ['is_active' => 0])), 'contradictory activity flags fail closed');
expect($rules->is_certified_guide_eligible(['status' => 'active', 'qualifications' => [certification()]]), 'City status authoritative when legacy flag absent');
foreach (['null', 'true', '42', '"text"', '{"0":{"type":"guide_certification","verification_status":"verified"}}'] as $storage) {
    expect($rules->get_certification_status(guide_with($storage))['code'] === 'invalid', 'invalid storage root: ' . $storage);
}
foreach ([null, [], ['type' => 'guide_certification'], ['verification_status' => 'verified'], certification(['expiry_date' => '2026-02-30']), certification(['expiry_date' => []]), certification(['verification_status' => 'expired']), certification(['issued_date' => '2027-01-01']), certification(['verified_at' => '2026-12-31 24:00:00'])] as $index => $entry) {
    expect($rules->get_certification_status(guide_with([$entry]))['code'] === 'invalid', 'malformed entry fails closed: ' . $index);
}
expect($rules->get_valid_certification(guide_with([certification()]))['type'] === 'guide_certification', 'valid certification returned');
expect($rules->get_certification_status(guide_with([certification(['verification_status' => 'pending']), certification(['verification_status' => 'rejected'])]))['code'] === 'rejected', 'mixed status precedence is deterministic');

$utc = '2026-12-31 10:15:00';
$row = certification(['existing_index' => '0']);
$save = CityToursGuideQualificationSanitizer::normalize_submission([$row], [certification(['verification_status' => 'pending'])], $utc);
expect($save['success'] && json_decode($save['json'], true)[0]['verified_at'] === $utc, 'pending to verified sets UTC timestamp');
$original = certification(['verified_at' => '2026-11-01 12:00:00']);
$save = CityToursGuideQualificationSanitizer::normalize_submission([$row + ['verified_at' => '1999-01-01 00:00:00']], [$original], $utc);
expect(json_decode($save['json'], true)[0]['verified_at'] === $original['verified_at'], 'verified unchanged preserves timestamp and ignores submitted timestamp');
$save = CityToursGuideQualificationSanitizer::normalize_submission([certification(['existing_index' => '0', 'verification_status' => 'rejected'])], [$original], $utc);
expect($save['success'] && json_decode($save['json'], true)[0]['verified_at'] === null, 'verified to rejected clears timestamp');
$save = CityToursGuideQualificationSanitizer::normalize_submission([certification(['existing_index' => '0', 'verification_status' => 'pending'])], [$original], $utc);
expect(json_decode($save['json'], true)[0]['verified_at'] === null, 'verified to pending clears timestamp');
$save = CityToursGuideQualificationSanitizer::normalize_submission([$row], [certification(['verification_status' => 'rejected'])], $utc);
expect(json_decode($save['json'], true)[0]['verified_at'] === $utc, 'rejected to verified sets new timestamp');
$save = CityToursGuideQualificationSanitizer::normalize_submission([], null, $utc);
expect($save['success'] && $save['json'] === null, 'empty qualification set canonical NULL');
$save = CityToursGuideQualificationSanitizer::normalize_submission([certification(['label' => ' <b>Guide</b> ', 'issuer' => ' ', 'notes' => '<i>Internal</i>', 'expiry_date' => ''])], null, $utc);
$entry = json_decode($save['json'], true)[0];
expect($save['success'] && $entry['label'] === 'Guide' && $entry['issuer'] === null && $entry['expiry_date'] === null && $entry['notes'] === 'Internal', 'canonical sanitized JSON array and blank optional fields');
foreach ([certification(['expiry_date' => '2026-02-30']), certification(['verification_status' => 'expired']), certification(['type' => 'unknown']), certification(['expiry_date' => '<b>2026-12-31</b>']), certification(['issuer' => []])] as $index => $entry) {
    expect(!CityToursGuideQualificationSanitizer::normalize_submission([$entry], null, $utc)['success'], 'invalid admin input rejected: ' . $index);
}
expect(!CityToursGuideQualificationSanitizer::normalize_submission([], [$original], $utc)['success'], 'persisted history removal rejected');
expect(!CityToursGuideQualificationSanitizer::normalize_submission([$row, $row], [$original], $utc)['success'], 'duplicate history index rejected');
expect(!CityToursGuideQualificationSanitizer::normalize_submission([$row], '{}', $utc)['success'], 'malformed root cannot be overwritten');
$save = CityToursGuideQualificationSanitizer::normalize_submission([certification()], '[false,{}, {"type":"unknown","verification_status":"verified"}]', $utc);
$history = json_decode($save['json']);
expect($save['success'] && count($history) === 4 && $history[0] === false && $history[1] instanceof stdClass && $history[2]->type === 'unknown', 'malformed and unknown history retained while independent certification added');
$save = CityToursGuideQualificationSanitizer::normalize_submission([certification(['existing_index' => '0', 'expiry_date' => '2026-12-30']), certification()], [certification(['expiry_date' => '2026-12-30'])], $utc);
expect($save['success'] && count(json_decode($save['json'])) === 2, 'renewal appends instead of overwriting prior certification');

// Simulate the existing DB abstraction, intercepting every operation before any connection.
class QualificationTestRows extends mysqli_result {
    private $rows;
    public function __construct($rows) { $this->rows = $rows; }
    public function fetch_assoc(): ?array { return array_shift($this->rows); }
    public function free(): void {}
}
class QualificationTestStatement {
    public $insert_id = 77;
    private $connection;
    private $sql;
    private $values = [];
    public function __construct($connection, $sql) { $this->connection = $connection; $this->sql = $sql; }
    public function bind_param($types, ...$values) { $this->values = $values; }
    public function execute() {
        $data = [];
        if (strpos($this->sql, 'INSERT INTO guides') === 0) {
            preg_match('/\((.*?)\) VALUES/', $this->sql, $match);
            $columns = array_map('trim', explode(',', $match[1]));
        } elseif (strpos($this->sql, 'UPDATE guides SET') === 0) {
            preg_match('/SET (.*?) WHERE/', $this->sql, $match);
            $columns = array_map(static function ($part) { return trim(explode('=', $part)[0]); }, explode(',', $match[1]));
        } else { throw new RuntimeException('Unexpected simulated mutation'); }
        foreach ($columns as $index => $column) $data[$column] = $this->values[$index];
        $this->connection->last_write = $data;
        $this->connection->simulated_writes++;
        $this->connection->guide = array_merge($this->connection->guide, $data);
        return true;
    }
    public function close() {}
}
class QualificationTestConnection {
    public $last_write = [];
    public $simulated_writes = 0;
    public $guide = ['guide_id' => 77, 'status' => 'active', 'is_active' => 1, 'qualifications' => null];
    public function query($sql) {
        if (strpos($sql, 'SELECT ') !== 0) throw new RuntimeException('Unexpected query');
        return new QualificationTestRows([$this->guide]);
    }
    public function prepare($sql) { return new QualificationTestStatement($this, $sql); }
}
require_once __DIR__ . '/../admin/includes/class-external-db.php';
$db_property = new ReflectionProperty(CityToursExternalDB::class, 'connection');
$db_property->setAccessible(true);
$memory = new QualificationTestConnection();
$db_property->setValue(null, $memory);
require_once __DIR__ . '/../admin/guides/class-guide-saver.php';
require_once __DIR__ . '/../admin/guides/class-guides-controller.php';
$core = ['first_name' => 'QA', 'last_name' => 'Memory', 'email' => 'qa@example.com', 'phone' => '', 'ville' => 'Marrakech', 'languages' => ['en'], 'categories' => []];
$_POST = ['ctb_guide_nonce' => 'valid'];
$result = CityToursGuideSaver::save_guide($core);
expect($result === 77 && !array_key_exists('qualifications', $memory->last_write) && $memory->guide['qualifications'] === null, 'create without qualification interaction preserves canonical NULL in simulated persistence');
$result = CityToursGuideSaver::update_guide($core + ['guide_id' => 77, 'qualifications_present' => '1']);
expect($result && $memory->last_write['qualifications'] === null, 'edit untouched empty qualifications preserves NULL in simulated persistence');
$result = CityToursGuideSaver::update_guide($core + ['guide_id' => 77]);
expect($result && !array_key_exists('qualifications', $memory->last_write), 'legacy edit without qualification fields does not mutate qualification storage');
$result = CityToursGuideSaver::update_guide($core + ['guide_id' => 77, 'qualifications_present' => '1', 'qualifications' => [certification()]]);
expect($result && is_array(json_decode($memory->last_write['qualifications'])), 'adding valid qualification reaches simulated guide persistence only');
$writes = $memory->simulated_writes;
$result = CityToursGuideSaver::update_guide($core + ['guide_id' => 77, 'qualifications_present' => '1', 'qualifications' => [certification(['existing_index' => '0', 'expiry_date' => 'bad'])]]);
expect(is_wp_error($result) && $memory->simulated_writes === $writes, 'invalid qualification prevents all guide writes');
$_POST = [];
expect(is_wp_error(CityToursGuideSaver::save_guide($core)), 'saver rejects missing nonce');
$_POST = ['ctb_guide_nonce' => 'valid'];
$capable = false;
expect(is_wp_error(CityToursGuideSaver::save_guide($core)), 'saver rejects insufficient capability');
$controller = new CityToursGuidesController();
try { $controller->handle_guide_ajax(); throw new RuntimeException('Expected denial'); }
catch (RuntimeException $e) { expect(strpos($e->getMessage(), 'JSON_ERROR:403') === 0, 'controller rejects unauthenticated/nopriv fallback'); }
$capable = true;
$_POST = [];
try { $controller->handle_guide_ajax(); throw new RuntimeException('Expected denial'); }
catch (RuntimeException $e) { expect(strpos($e->getMessage(), 'JSON_ERROR:403') === 0, 'controller rejects missing nonce'); }
expect($memory->simulated_writes === $writes, 'denied requests create no simulated writes');

function render_form($guide, $submitted = null, $error = '', $notice = '') {
    ob_start();
    include __DIR__ . '/../admin/guides/views/guide-form.php';
    return ob_get_clean();
}
function form_xpath($html) {
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($document);
}
function qualification_rows_count($xpath) {
    return $xpath->query('//form//fieldset[@data-guide-qualification]')->length;
}
function qualification_controls_count($xpath) {
    return $xpath->query('//form//*[self::input or self::select or self::textarea][starts-with(@name,"qualifications[")]')->length;
}
$empty_create_html = $html = render_form(null);
expect(strpos($html, 'Guide Certification / Qualifications') !== false && strpos($html, 'ctb_guide_nonce') !== false, 'create form renders qualification section and nonce');
$xpath = form_xpath($html);
expect(qualification_rows_count($xpath) === 0 && $xpath->query('//*[@id="add-guide-qualification"]')->length === 1, 'create form initially shows Add qualification and zero rows');
expect(qualification_controls_count($xpath) === 0 && $xpath->query('//form//input[@name="qualifications_present"]')->length === 0, 'empty create form posts no default Pending fields or mutation marker');
expect($xpath->query('//form//*[@data-remove-qualification]')->length === 0 && strpos($html, '<template') === false, 'empty form contains no pre-rendered qualification template or remove control');
$display_core = array_merge($core, ['languages' => json_encode($core['languages']), 'categories' => json_encode($core['categories'])]);
foreach ([null, '[]'] as $empty_storage) {
    $empty_edit_html = render_form(guide_with($empty_storage) + $display_core + ['guide_id' => 77]);
    $xpath = form_xpath($empty_edit_html);
    expect(qualification_rows_count($xpath) === 0 && qualification_controls_count($xpath) === 0
        && $xpath->query('//form//input[@name="qualifications_present"]')->length === 0
        && strpos($empty_edit_html, 'Not configured') !== false, 'legacy edit empty storage renders no qualification mutation controls: ' . ($empty_storage ?? 'NULL'));
}
$html = render_form($memory->guide + $core);
expect(strpos($html, 'Verified At (UTC)') !== false && strpos($html, 'name="verified_at"') === false, 'edit form renders read-only verification timestamp');
$persisted_html = $html;
$xpath = form_xpath($html);
expect(qualification_rows_count($xpath) === 1 && $xpath->query('//form//input[@name="qualifications_present"]')->length === 1, 'persisted certification retains row and mutation marker');
expect($xpath->query('//form//*[@data-remove-qualification]')->length === 0, 'persisted history has no removal control');
expect($xpath->query('//form//*[self::input or self::select or self::textarea][contains(@name,"verified_at")]')->length === 0, 'verified_at has no editable form control');
$submitted = $core + ['qualifications' => [certification(['existing_index' => '0', 'issuer' => '<script>alert(1)</script>'])]];
$html = render_form($memory->guide + $core, $submitted, 'Invalid qualification');
expect(strpos($html, '&lt;script&gt;') !== false && strpos($html, 'value="<script>') === false && strpos($html, 'Invalid qualification') !== false, 'invalid submission redisplayed safely with admin error');
$unsaved_submission = $core + ['qualifications_present' => '1', 'qualifications' => [certification(['label' => 'Submitted renewal', 'issuer' => '<b>Submitted issuer</b>', 'expiry_date' => 'invalid-date'])]];
$unsaved_html = render_form(null, $unsaved_submission, 'Invalid qualification dates');
$xpath = form_xpath($unsaved_html);
expect(qualification_rows_count($xpath) === 1 && $xpath->query('//form//input[@name="qualifications_present"]')->length === 1
    && $xpath->query('//form//*[@data-remove-qualification]')->length === 1, 'validation failure redisplays explicitly added unsaved row and marker');
expect(strpos($unsaved_html, 'Submitted renewal') !== false && strpos($unsaved_html, '&lt;b&gt;Submitted issuer&lt;/b&gt;') !== false
    && strpos($unsaved_html, 'Invalid qualification dates') !== false, 'unsaved validation input and error redisplayed safely');
$no_qualification_error_html = render_form(null, $core, 'Missing unrelated field');
expect(qualification_rows_count(form_xpath($no_qualification_error_html)) === 0
    && form_xpath($no_qualification_error_html)->query('//form//input[@name="qualifications_present"]')->length === 0, 'unrelated validation error does not create a default certification');
$html = render_form(guide_with('{}') + $display_core + ['guide_id' => 77]);
$invalid_storage_html = $html;
$xpath = form_xpath($html);
expect(qualification_rows_count($xpath) === 0 && qualification_controls_count($xpath) === 0
    && $xpath->query('//form//input[@name="qualifications_present"]')->length === 0
    && $xpath->query('//*[@id="add-guide-qualification"]')->length === 0
    && strpos($html, 'storage is invalid') !== false, 'invalid storage remains read-only without qualification mutation fields');
$_GET = ['guide_id' => 77];
$_POST = ['ctb_save_guide' => '1', 'ctb_guide_nonce' => 'valid'] + $core + ['qualifications_present' => '1', 'qualifications' => [certification(['existing_index' => '0', 'verification_status' => 'expired'])]];
$writes = $memory->simulated_writes;
ob_start(); $controller->display_guide_form(); $html = ob_get_clean();
expect(strpos($html, 'valid verification status') !== false && $memory->simulated_writes === $writes, 'synchronous controller preserves guide data after validation failure');
$guides = [array_merge($memory->guide, ['qualifications' => json_encode([certification(['issuer' => 'SECRET_ISSUER', 'reference' => 'SECRET_REFERENCE', 'notes' => 'SECRET_NOTES'])])])];
ob_start(); include __DIR__ . '/../admin/guides/views/guides-list.php'; $list_html = ob_get_clean();
expect(strpos($list_html, 'Certification: Verified / Eligible') !== false, 'guide list renders derived certification badge');
expect(strpos($list_html, 'SECRET_') === false, 'guide list does not expose issuer, reference or internal notes');
expect(strpos($list_html, 'nonce=') !== false, 'legacy list action supplies real nonce');
echo 'ASSERTIONS=' . $assertions . PHP_EOL;
echo 'DATABASE_CONNECTIONS=0; DATABASE_WRITES_PERFORMED=0; EMAIL_SENT=0; LIVE_TOUCHED=NO' . PHP_EOL;
