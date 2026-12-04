<?php
if (getenv('FINAL01_QA') !== '1') exit(90);
require '/var/www/html/wp-load.php';
$db = CityToursExternalDB::get_connection();
$errno = 0;
try {
    $result = $db->query('SELECT departure_id FROM tour_departures WHERE tour_id=27 LIMIT 1');
    if (!$result) $errno = $db->errno;
} catch (mysqli_sql_exception $e) { $errno = $e->getCode(); }
if ($errno !== 1146) throw new RuntimeException('Missing table not reproduced');
$failed = false;
try {
    (new CityToursCityBookingTransaction($db))->reserve([
        'tour_id'=>27,'slot_id'=>9,'date'=>'2099-06-17','adults'=>1,'children'=>0,
        'reservation_token'=>str_repeat('a',32),'session_id'=>'synthetic',
    ], static function(){}, static fn()=>['adult_price'=>60,'child_price'=>30,'total_price'=>60]);
} catch (RuntimeException $e) { $failed = true; }
if (!$failed || (int)$db->query('SELECT COUNT(*) n FROM reservations')->fetch_assoc()['n'] !== 0
    || (int)$db->query('SELECT COUNT(*) n FROM booking_locks')->fetch_assoc()['n'] !== 0) {
    throw new RuntimeException('Baseline did not fail without partial writes');
}
echo "BEFORE_PATCH_ERROR=1146/42S02 BOOKING_FAILED=YES ORPHANS=0\n";
