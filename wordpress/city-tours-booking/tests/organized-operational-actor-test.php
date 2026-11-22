<?php
/** Standalone CLI QA: in-memory fixtures and SQL capture only, no WordPress or DB connection. */
if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../includes/class-organized-operational-staff-repository.php';
require_once __DIR__ . '/../includes/class-organized-operational-staff-service.php';

$counts = [];
function check_actor_test(bool $condition, string $group, string $label): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $group . ' / ' . $label);
    }
    $GLOBALS['counts'][$group] = ($GLOBALS['counts'][$group] ?? 0) + 1;
}

class ActorMemoryRepository extends CityToursOrganizedOperationalStaffRepository {
    public $staff = [7 => ['status' => 'active']];
    public $guides = [];
    public $assignments = [];
    public $context = [
        'departure_id' => 81, 'tour_id' => 91, 'departure_date' => '2027-01-10',
        'departure_status' => 'open', 'tour_status' => 'active', 'duration_minutes' => 4320,
    ];
    public $writes = 0;
    public $lookups = [];
    public $fail_create = false;
    public $fail_update = false;

    public function __construct() {}
    public function get_staff(int $id): ?array {
        $this->lookups[] = 'staff';
        return $this->staff[$id] ?? null;
    }
    public function get_guide(int $id): ?array {
        $this->lookups[] = 'guide';
        return $this->guides[$id] ?? null;
    }
    public function get_departure_context(int $id): ?array {
        return $id === 81 ? $this->context : null;
    }
    public function get_assignment(int $id): ?array {
        return $this->assignments[$id] ?? null;
    }
    public function get_assignment_by_actor_identity(int $departure_id, string $type, int $id, string $role): ?array {
        $column = $type === 'staff' ? 'staff_id' : 'guide_id';
        foreach ($this->assignments as $row) {
            if ($row['departure_id'] === $departure_id && $row[$column] === $id && $row['assignment_role'] === $role) {
                return $row;
            }
        }
        return null;
    }
    public function create_assignment(array $data): array {
        if ($this->fail_create) {
            return ['success' => false];
        }
        if (($data['staff_id'] === null) === ($data['guide_id'] === null)) {
            throw new RuntimeException('Actor XOR violated');
        }
        $id = count($this->assignments) + 1;
        $data['assignment_id'] = $id;
        $this->assignments[$id] = $data;
        $this->writes++;
        return ['success' => true, 'assignment_id' => $id, 'assignment' => $data];
    }
    public function update_assignment_status(int $id, string $from, string $to): bool {
        if ($this->fail_update || ($this->assignments[$id]['status'] ?? null) !== $from) {
            return false;
        }
        $this->assignments[$id]['status'] = $to;
        $this->writes++;
        return true;
    }
}

function actor_fixture(string $certification = 'eligible', array $overrides = []): array {
    $qualification = ['type' => 'guide_certification', 'verification_status' => 'verified', 'expiry_date' => '2027-01-10'];
    if (in_array($certification, ['pending', 'rejected'], true)) {
        $qualification['verification_status'] = $certification;
    }
    if ($certification === 'expired') {
        $qualification['expiry_date'] = '2027-01-09';
    }
    $storage = $certification === 'none' ? null : ($certification === 'invalid' ? '{' : [$qualification]);
    return $overrides + ['guide_id' => 7, 'status' => 'active', 'is_active' => 1, 'qualifications' => $storage];
}
function actor_service(ActorMemoryRepository $repo): CityToursOrganizedOperationalStaffService {
    return new CityToursOrganizedOperationalStaffService($repo, new CityToursGuideQualificationEligibility('2027-01-10'));
}
function actor_request(string $type = 'guide', string $role = 'certified_guide', array $extra = []): array {
    return $extra + ['departure_id' => 81, 'actor_type' => $type, 'actor_id' => 7, 'assignment_role' => $role];
}

$roles = [
    ['guide', 'certified_guide', 'eligible', [], 'assignment_created'],
    ['guide', 'certified_guide', 'pending', [], 'guide_certification_pending'],
    ['guide', 'certified_guide', 'rejected', [], 'guide_certification_rejected'],
    ['guide', 'certified_guide', 'expired', [], 'guide_certification_expired'],
    ['guide', 'certified_guide', 'eligible', ['status' => 'inactive'], 'guide_inactive'],
    ['staff', 'certified_guide', 'eligible', [], 'actor_role_invalid'],
    ['guide', 'driver_guide', 'eligible', [], 'assignment_created'],
    ['staff', 'driver_guide', 'eligible', [], 'actor_role_invalid'],
    ['staff', 'driver', 'eligible', [], 'assignment_created'],
    ['guide', 'driver', 'eligible', [], 'actor_role_invalid'],
    ['staff', 'trip_leader', 'eligible', [], 'assignment_created'],
    ['guide', 'trip_leader', 'none', [], 'assignment_created'],
    ['guide', 'trip_leader', 'rejected', [], 'assignment_created'],
    ['guide', 'trip_leader', 'eligible', ['status' => 'inactive'], 'guide_inactive'],
    ['unknown', 'trip_leader', 'eligible', [], 'invalid_actor_type'],
    ['guide', 'trip_leader', 'pending', [], 'assignment_created'],
    ['guide', 'trip_leader', 'expired', [], 'assignment_created'],
    ['guide', 'trip_leader', 'invalid', [], 'assignment_created'],
    ['guide', 'certified_guide', 'none', [], 'guide_certification_missing'],
    ['guide', 'certified_guide', 'invalid', [], 'guide_certification_invalid'],
    ['guide', 'certified_guide', 'eligible', ['is_active' => 0], 'guide_inactive'],
    ['guide', 'trip_leader', 'none', ['is_active' => 0], 'guide_inactive'],
    ['guide', 'trip_leader', 'none', ['status' => 'ACTIVE'], 'guide_inactive'],
    ['guide', 'driver_guide', 'pending', [], 'guide_certification_pending'],
    ['guide', 'driver_guide', 'rejected', [], 'guide_certification_rejected'],
    ['guide', 'driver_guide', 'expired', [], 'guide_certification_expired'],
    ['guide', 'driver_guide', 'invalid', [], 'guide_certification_invalid'],
    ['guide', 'driver_guide', 'none', [], 'guide_certification_missing'],
    ['guide', 'driver_guide', 'eligible', ['is_active' => 0], 'guide_inactive'],
];
foreach ($roles as $i => [$type, $role, $certification, $overrides, $code]) {
    $repo = new ActorMemoryRepository();
    $repo->guides[7] = actor_fixture($certification, $overrides);
    $result = actor_service($repo)->assign_actor(actor_request($type, $role));
    $allowed = $code === 'assignment_created';
    check_actor_test($result['code'] === $code && $result['success'] === $allowed, 'roles', 'case ' . ($i + 1));
    check_actor_test($repo->writes === ($allowed ? 1 : 0), 'roles', 'eligibility before insert ' . ($i + 1));
    if ($allowed) {
        $row = $result['assignment'];
        check_actor_test($row['staff_id'] === ($type === 'staff' ? 7 : null) && $row['guide_id'] === ($type === 'guide' ? 7 : null), 'roles', 'actor XOR');
        check_actor_test(!array_key_exists('qualifications', $row) && !array_key_exists('certification', $row), 'roles', 'no certification data emitted');
    }
}

$windows = [
    'A whole trip' => [[], 'assignment_created'],
    'B full day' => [['service_start_date' => '2027-01-11', 'service_end_date' => '2027-01-11'], 'assignment_created'],
    'C half day' => [['service_start_date' => '2027-01-11', 'service_end_date' => '2027-01-11', 'service_start_time' => '09:00', 'service_end_time' => '13:00'], 'assignment_created'],
    'D multiday' => [['service_start_date' => '2027-01-10', 'service_end_date' => '2027-01-11', 'service_start_time' => '14:00', 'service_end_time' => '12:00'], 'assignment_created'],
    'E one date' => [['service_start_date' => '2027-01-10'], 'service_date_range_incomplete'],
    'F one time' => [['service_start_date' => '2027-01-10', 'service_end_date' => '2027-01-10', 'service_start_time' => '09:00'], 'service_time_range_incomplete'],
    'G times only' => [['service_start_time' => '09:00', 'service_end_time' => '13:00'], 'service_date_range_incomplete'],
    'H equal time' => [['service_start_date' => '2027-01-10', 'service_end_date' => '2027-01-10', 'service_start_time' => '13:00', 'service_end_time' => '13:00'], 'service_time_order_invalid'],
    'H inverted time' => [['service_start_date' => '2027-01-10', 'service_end_date' => '2027-01-10', 'service_start_time' => '14:00', 'service_end_time' => '12:00'], 'service_time_order_invalid'],
    'I outside' => [['service_start_date' => '2027-01-09', 'service_end_date' => '2027-01-10'], 'service_date_outside_trip'],
    'inclusive end' => [['service_start_date' => '2027-01-12', 'service_end_date' => '2027-01-12'], 'assignment_created'],
    'after end' => [['service_start_date' => '2027-01-12', 'service_end_date' => '2027-01-13'], 'service_date_outside_trip'],
    'invalid clock' => [['service_start_date' => '2027-01-10', 'service_end_date' => '2027-01-10', 'service_start_time' => '25:00', 'service_end_time' => '26:00'], 'service_time_invalid'],
];
foreach (['staff', 'guide'] as $type) {
    foreach ($windows as $label => [$extra, $code]) {
        $repo = new ActorMemoryRepository();
        $repo->guides[7] = actor_fixture();
        $result = actor_service($repo)->assign_actor(actor_request($type, 'trip_leader', $extra));
        check_actor_test($result['code'] === $code && $repo->writes === ($code === 'assignment_created' ? 1 : 0), 'windows-' . $type, $label);
        if ($code === 'assignment_created') {
            check_actor_test($result['trip_window'] === ['start_date' => '2027-01-10', 'end_date' => '2027-01-12', 'duration_days' => 3], 'windows-' . $type, 'inclusive trip');
            foreach (['service_start_date', 'service_end_date', 'service_start_time', 'service_end_time'] as $key) {
                $expected = $extra[$key] ?? null;
                if ($expected !== null && strpos($key, 'time') !== false) {
                    $expected .= ':00';
                }
                check_actor_test($result['assignment'][$key] === $expected, 'windows-' . $type, $label . ' normalized ' . $key);
            }
        }
    }

    foreach (['assigned' => 'assignment_already_exists', 'confirmed' => 'assignment_already_exists', 'completed' => 'assignment_already_completed', 'cancelled' => 'assignment_cancelled_exists'] as $status => $code) {
        $repo = new ActorMemoryRepository();
        $repo->guides[7] = actor_fixture();
        $service = actor_service($repo);
        $created = $service->assign_actor(actor_request($type, 'trip_leader'));
        $repo->assignments[$created['assignment_id']]['status'] = $status;
        $repeat = $service->assign_actor(actor_request($type, 'trip_leader'));
        check_actor_test($repeat['code'] === $code && $repeat['success'] === in_array($status, ['assigned', 'confirmed'], true) && $repo->writes === 1, 'duplicates-' . $type, $status);
    }

    foreach (['assigned', 'confirmed', 'completed', 'cancelled'] as $from) {
        foreach (['confirm_assignment' => 'confirmed', 'complete_assignment' => 'completed', 'cancel_assignment' => 'cancelled'] as $method => $to) {
            $repo = new ActorMemoryRepository();
            $repo->guides[7] = actor_fixture();
            $service = actor_service($repo);
            $id = $service->assign_actor(actor_request($type, 'trip_leader'))['assignment_id'];
            $repo->assignments[$id]['status'] = $from;
            $allowed = $from === $to || ($from === 'assigned' && in_array($to, ['confirmed', 'cancelled'], true)) || ($from === 'confirmed' && in_array($to, ['completed', 'cancelled'], true));
            $result = $service->$method($id);
            check_actor_test($result['success'] === $allowed && $repo->assignments[$id]['status'] === ($allowed ? $to : $from), 'lifecycle-' . $type, $from . ' -> ' . $to);
            check_actor_test($repo->writes === (1 + (int) ($allowed && $from !== $to)), 'lifecycle-' . $type, 'idempotent mutation count');
        }
    }
    $repo = new ActorMemoryRepository();
    $repo->guides[7] = actor_fixture();
    $service = actor_service($repo);
    $id = $service->assign_actor(actor_request($type, 'trip_leader'))['assignment_id'];
    check_actor_test($service->confirm_assignment($id)['success'] && $service->complete_assignment($id)['success'] && $repo->assignments[$id]['status'] === 'completed', 'lifecycle-' . $type, 'full lifecycle');

    foreach ([['tour_status', 'inactive', 'tour_inactive'], ['departure_status', 'cancelled', 'departure_not_operational'], ['duration_minutes', 60, 'organized_duration_invalid'], ['duration_minutes', 0, 'organized_duration_invalid']] as [$key, $value, $code]) {
        $repo = new ActorMemoryRepository();
        $repo->guides[7] = actor_fixture();
        $repo->context[$key] = $value;
        $result = actor_service($repo)->assign_actor(actor_request($type, 'trip_leader'));
        check_actor_test($result['code'] === $code && $repo->writes === 0, 'context-' . $type, $key . '=' . $value);
    }
    $repo = new ActorMemoryRepository();
    $repo->guides[7] = actor_fixture();
    $repo->context['departure_status'] = 'confirmed';
    check_actor_test(actor_service($repo)->assign_actor(actor_request($type, 'trip_leader'))['success'], 'context-' . $type, 'confirmed departure remains allowed');
}

$repo = new ActorMemoryRepository();
$repo->guides[7] = actor_fixture();
$service = actor_service($repo);
$staff = $service->assign_staff(['departure_id' => 81, 'staff_id' => 7, 'assignment_role' => 'driver', 'actor_type' => 'guide', 'actor_id' => 99]);
$guide = $service->assign_guide(['departure_id' => 81, 'guide_id' => 7, 'assignment_role' => 'certified_guide']);
check_actor_test($staff['success'] && $staff['assignment']['staff_id'] === 7 && $staff['assignment']['guide_id'] === null, 'api', 'legacy wrapper explicit staff');
check_actor_test($guide['success'] && $guide['assignment']['guide_id'] === 7 && $guide['assignment']['staff_id'] === null, 'api', 'guide wrapper');
$staff = $service->assign_actor(actor_request('staff', 'trip_leader'));
$guide = $service->assign_actor(actor_request('guide', 'trip_leader'));
check_actor_test($staff['success'] && $guide['success'] && $staff['assignment_id'] !== $guide['assignment_id'], 'api', 'same numeric id different actor sources');
check_actor_test($service->assign_staff(['departure_id' => 81])['code'] === 'invalid_staff', 'api', 'legacy invalid staff code');
check_actor_test($service->assign_actor(actor_request('guide', 'unknown'))['code'] === 'invalid_role', 'api', 'unknown role');
foreach (['staff', 'guide'] as $type) {
    $repo = new ActorMemoryRepository();
    $repo->staff = [];
    $result = actor_service($repo)->assign_actor(actor_request($type, 'trip_leader'));
    check_actor_test($result['code'] === $type . '_not_found' && $repo->lookups === [$type] && $repo->writes === 0, 'api', 'missing ' . $type . ' never falls back');
}
$repo = new ActorMemoryRepository();
$repo->staff[7]['status'] = 'inactive';
check_actor_test(actor_service($repo)->assign_actor(actor_request('staff', 'driver'))['code'] === 'staff_inactive' && $repo->writes === 0, 'api', 'inactive staff');
$repo = new ActorMemoryRepository();
$repo->guides[7] = actor_fixture();
unset($repo->guides[7]['is_active']);
check_actor_test(actor_service($repo)->assign_actor(actor_request())['success'], 'api', 'legacy activity flag absent');
$repo = new ActorMemoryRepository();
$repo->fail_create = true;
check_actor_test(actor_service($repo)->assign_actor(actor_request('staff', 'driver'))['code'] === 'assignment_create_failed', 'api', 'insert failure');
$repo->fail_create = false;
$service = actor_service($repo);
$id = $service->assign_staff(['departure_id' => 81, 'staff_id' => 7, 'assignment_role' => 'driver'])['assignment_id'];
$repo->fail_update = true;
check_actor_test($service->confirm_assignment($id)['code'] === 'assignment_transition_invalid' && $repo->assignments[$id]['status'] === 'assigned', 'api', 'conditional update failure');

// mysqli subclasses deliberately skip all internal constructors: no socket is ever opened.
class ActorWriteCaptured extends RuntimeException {}
class ActorCaptureDb extends mysqli {
    public $queries = [];
    public $rows = [];
    public function __construct() {}
    public function prepare($query) {
        return new ActorCaptureStatement($this, $query);
    }
}
class ActorCaptureStatement extends mysqli_stmt {
    private $db;
    private $sql;
    private $types = '';
    private $params = [];
    public function __construct(ActorCaptureDb $db, string $sql) {
        $this->db = $db;
        $this->sql = $sql;
    }
    public function bind_param($types, &...$vars) {
        $this->types = $types;
        $this->params = $vars;
        return true;
    }
    public function execute($params = null) {
        $this->db->queries[] = ['sql' => $this->sql, 'types' => $this->types, 'params' => $this->params];
        if (!preg_match('/^SELECT\b/', $this->sql)) {
            throw new ActorWriteCaptured('Write captured, never executed');
        }
        return true;
    }
    public function get_result() { return new ActorCaptureResult($this->db->rows); }
    public function close() { return true; }
}
class ActorCaptureResult extends mysqli_result {
    private $rows;
    public function __construct(array $rows) { $this->rows = $rows; }
    public function fetch_assoc() { return array_shift($this->rows); }
    public function free() {}
}
$db = new ActorCaptureDb();
$repository = new CityToursOrganizedOperationalStaffRepository($db);
$db->rows = [actor_fixture()];
check_actor_test($repository->get_active_guide(7) !== null, 'repository', 'active guide read');
$db->rows = [actor_fixture('none', ['is_active' => 0])];
check_actor_test($repository->get_active_guide(7) === null, 'repository', 'activity contradiction rejected');
$db->rows = [actor_fixture('invalid')];
check_actor_test($repository->get_active_guide(7) !== null, 'repository', 'active guide independent of certification');
foreach (['staff', 'guide'] as $type) {
    $repository->get_assignment_by_actor_identity(81, $type, 7, 'trip_leader');
    $query = end($db->queries);
    $other = $type === 'staff' ? 'guide' : 'staff';
    check_actor_test(strpos($query['sql'], $type . '_id = ?') !== false && strpos($query['sql'], $other . '_id IS NULL') !== false && $query['params'] === [81, 7, 'trip_leader'], 'repository', 'prepared identity ' . $type);
    try {
        $repository->create_assignment(['departure_id' => 81, 'staff_id' => $type === 'staff' ? 7 : null, 'guide_id' => $type === 'guide' ? 7 : null, 'assignment_role' => 'trip_leader']);
        throw new RuntimeException('Expected simulated write capture');
    } catch (ActorWriteCaptured $capture) {
        $query = end($db->queries);
        check_actor_test($query['types'] === 'iiisssssss' && count($query['params']) === 10 && substr_count($query['sql'], '?') === 10, 'repository', 'prepared insert arity ' . $type);
        check_actor_test($query['params'][1] === ($type === 'staff' ? 7 : null) && $query['params'][2] === ($type === 'guide' ? 7 : null), 'repository', 'bound SQL NULL XOR ' . $type);
    }
}
$before = count($db->queries);
foreach ([[], ['staff_id' => 7, 'guide_id' => 7], ['staff_id' => 0], ['guide_id' => -1]] as $invalid) {
    check_actor_test(!$repository->create_assignment($invalid)['success'] && count($db->queries) === $before, 'repository', 'invalid XOR rejected before SQL');
}
$repository->get_assignment_by_identity(81, 7, 'driver');
check_actor_test(strpos(end($db->queries)['sql'], 'staff_id = ?') !== false, 'repository', 'legacy identity wrapper');
$before = count($db->queries);
check_actor_test($repository->get_assignment_by_actor_identity(81, 'unknown', 7, 'driver') === null && count($db->queries) === $before, 'repository', 'no arbitrary identifier');
$repository->list_departure_assignments(81);
$sql = end($db->queries)['sql'];
foreach (['actor_type', 'actor_id', 'actor_first_name', 'actor_last_name', 'actor_email', 'actor_status', 'first_name', 'last_name', 'email', 'phone', 'languages', 'staff_status', 'qualifications'] as $alias) {
    check_actor_test(strpos($sql, 'AS ' . $alias) !== false, 'repository', 'team alias ' . $alias);
}
check_actor_test(strpos($sql, 'LEFT JOIN guides') !== false && strpos($sql, 'LEFT JOIN operational_staff') !== false, 'repository', 'both actors listed');
check_actor_test(strpos($sql, 'NULL AS qualifications') !== false && !preg_match('/(?:g|os)\.qualifications|issuer|reference|g\.notes/', $sql), 'repository', 'no raw qualifications or certification details');

foreach ($counts as $group => $count) {
    echo $group . ': ' . $count . ' assertions PASS' . PHP_EOL;
}
echo 'TOTAL: ' . array_sum($counts) . ' assertions PASS' . PHP_EOL;
echo 'REAL_DATABASE_CONNECTIONS=0' . PHP_EOL;
echo 'REAL_DATA_WRITES=0' . PHP_EOL;
