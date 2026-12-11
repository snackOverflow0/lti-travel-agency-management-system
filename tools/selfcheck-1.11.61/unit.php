<?php
// LTI 1.11.61 unit checks for the Viking SOP set (no database): php tools/selfcheck-1.11.61/unit.php
namespace LTI; if (!class_exists('LTI\Db')) { class Db { static $users = []; static function one($q, $p = []) { if (stripos($q, 'FROM users u WHERE LOWER') !== false) { foreach (self::$users as $u) if (fnmatch(str_replace('%', '*', $p[0]), strtolower($u['full_name']))) return $u; return null; } if (stripos($q, 'FROM users WHERE LOWER(email)') !== false) return ['id' => 9, 'full_name' => 'Hannah V', 'email' => 'h@x.com']; return null; }
    static function all(...$a) { return []; } static function hasColumn(...$a) { return false; } static function hasTable(...$a) { return false; } static function exec(...$a) { return 0; } } }
$root = dirname(__DIR__, 2) . '/lti_app/src/'; foreach (['ScheduleRules', 'Template', 'AutomationSchedule', 'VikingSop'] as $f) require_once $root . $f . '.php';
$fail = 0; $ok = function ($name, $cond, $got = null) use (&$fail) { echo ($cond ? 'PASS ' : 'FAIL ') . $name . ($cond ? '' : ' → ' . json_encode($got, JSON_UNESCAPED_SLASHES)) . "\n"; if (!$cond) $fail++; };
Db::$users = [['id' => 2, 'full_name' => 'Andy Bailey', 'phone' => '352-922-5038 ext. 100'], ['id' => 3, 'full_name' => 'Chloe Sy', 'phone' => '3525551234']];
$adv = ['id' => 5, 'name' => 'Maria Advisor', 'email' => 'maria@lti.com', 'phone' => '(352) 555-0000'];
$v = ['first' => 'Anna and Tom', 'client' => 'Anna Test & Tom Test', 'clientPhone' => '(352) 555-1111', 'itinerary' => 'Rhine Getaway', 'ship' => 'Lif', 'depart' => 'June 10, 2027', 'return' => 'June 18, 2027', 'category' => 'Veranda',
    'cabin' => '305', 'confirmation' => '7123456', 'balance' => '$9,876.00', 'fp' => 'March 12, 2027', 'insBy' => 'December 23, 2026', 'advisorName' => 'Maria Advisor', 'phone' => '(352) 555-0000', 'advisorEmail' => 'maria@lti.com',
    'address' => '1 Main St, Ocala, FL 34470', 'emergency' => VikingSop::emergency($adv), 'packing' => VikingSop::packing('Rhine Getaway Basel', '2027-06-10'), 'airPlus' => false, 'newerTrip' => false, 'bookedReal' => '2026-12-09', 'sentSubjects' => []];
$now = new \DateTimeImmutable('2026-12-09 15:00:00', new \DateTimeZone('UTC'));
$plan = VikingSop::build(['now' => $now, 'start' => '2027-06-10', 'end' => '2027-06-18', 'finalPaymentDate' => '2027-03-12', 'data' => [], 'sop' => $v]);
$by = []; foreach ($plan as $p) $by[$p['key']] = $p;
$ok('18 steps without Air Plus (17 rows)', count($plan) === 17, count($plan));
$ok('Day 1 now, sent', $by['sop:booking']['status'] === 'send' && $by['sop:booking']['at'] === '2026-12-09T10:00', $by['sop:booking']);
$ok('Day 2 at 6 AM NY', $by['sop:ins1']['at'] === '2026-12-11T06:00');
$ok('Day 7 / Day 13', $by['sop:ins2']['at'] === '2026-12-16T06:00' && $by['sop:ins3']['at'] === '2026-12-22T06:00' && $by['sop:insCall']['type'] === 'task');
$ok('final payment −7 from statement', $by['sop:fp7']['at'] === '2027-03-05T06:00');
$ok('124 / 30 / 25 / 10 / 7 days', substr($by['sop:pre124']['at'], 0, 10) === '2027-02-06' && substr($by['sop:call30']['at'], 0, 10) === '2027-05-11' && substr($by['sop:hannah']['at'], 0, 10) === '2027-05-16' && substr($by['sop:call10']['at'], 0, 10) === '2027-05-31' && substr($by['sop:pre7']['at'], 0, 10) === '2027-06-03');
$ok('Hannah task goes to Hannah', ($by['sop:hannah']['assignTo'] ?? '') === 'hannah');
$ok('home + survey link', substr($by['sop:home']['at'], 0, 10) === '2027-06-19' && strpos($by['sop:home']['body'], 'https://planningourcruise.com/#survey') !== false);
$ok('next voyage held for picks', $by['sop:nextvoyage']['status'] === 'hold' && strpos($by['sop:nextvoyage']['body'], ScheduleRules::IDEAS) !== false);
$ok('anniversary one year later', substr($by['sop:anniv']['at'], 0, 10) === '2028-06-09');
$ok('recap 30 is a draft with (Notes)', $by['sop:recap30']['status'] === 'draft' && strpos($by['sop:recap30']['body'], '°F') !== false && strpos($by['sop:recap30']['body'], 'country-club casual') !== false);
$ok('Bon Voyage shipped = manual draft', $by['sop:bonvoyage']['status'] === 'draft' && strpos($by['sop:bonvoyage']['reason'], 'Manual') === 0);
$ok('no blanks in Day 1', !$by['sop:booking']['blanks'] && !preg_match('/\((?:' . implode('|', array_map('preg_quote', VikingSop::LABELS)) . ')\)/', $by['sop:booking']['body']), $by['sop:booking']['blanks']);
$ok('signature: bold name, phone, email', strpos($by['sop:booking']['body'], "Sincerely,\n**Maria Advisor**\n(352) 555-0000\nmaria@lti.com") !== false);
$ok('7-day emergency: advisor, Andy, Chloe', preg_match('/Maria Advisor \(your travel advisor\): \(352\) 555-0000\n• Andy Bailey: \(352\) 922-5038 ext\. 100|Andy Bailey: 352-922-5038/', $by['sop:pre7']['body']) && strpos($by['sop:pre7']['body'], 'Chloe Sy: (352) 555-1234') !== false, $by['sop:pre7']['body']);
$ok('tasks list confirmation #', strpos($by['sop:call30']['preview'], 'Viking Confirmation #: 7123456') !== false && strpos($by['sop:insCall']['preview'], "\n• Phone:") !== false);
$ok('subjects', $by['sop:booking']['subject'] === "VIKING: You're Officially Booked — Viking Lif, June 10, 2027" && $by['sop:fp7']['subject'] === 'VIKING: Final Payment Due in 7 Days — March 12, 2027');
// missing advisor phone -> draft, never sent
$v2 = $v; $v2['phone'] = null; $p2 = VikingSop::build(['now' => $now, 'start' => '2027-06-10', 'end' => '2027-06-18', 'finalPaymentDate' => '2027-03-12', 'data' => [], 'sop' => $v2]);
$ok('missing advisor phone: draft', $p2[0]['status'] === 'draft' && in_array('Advisor Phone', $p2[0]['blanks'], true), $p2[0]);
// TripMate, paid in full, Air Plus, new trip
$p3 = VikingSop::build(['now' => $now, 'start' => '2027-06-10', 'end' => '2027-06-18', 'finalPaymentDate' => '2027-03-12', 'data' => ['tripMate' => 'bought', 'fullyPaid' => true], 'sop' => ['airPlus' => true, 'newerTrip' => true] + $v]);
$b3 = []; foreach ($p3 as $p) $b3[$p['key']] = $p;
$ok('TripMate skips insurance', $b3['sop:ins1']['status'] === 'skip' && AutomationSchedule::isAutoSkip($b3['sop:ins2']['reason']) && $b3['sop:insCall']['status'] === 'skip');
$ok('paid in full skips final payment', $b3['sop:fp7']['status'] === 'skip' && AutomationSchedule::isAutoSkip($b3['sop:fp7']['reason']));
$ok('Air Plus task at −270', isset($b3['sop:airplus']) && substr($b3['sop:airplus']['at'], 0, 10) === '2026-09-13' && $b3['sop:airplus']['status'] === 'skip');
$ok('anniversary skipped with a new trip', $b3['sop:anniv']['status'] === 'skip');
// old booking: no Day 1 now, and passed steps skipped; catch-up within 48 h
$p4 = VikingSop::build(['now' => $now, 'start' => '2027-06-10', 'end' => '2027-06-18', 'finalPaymentDate' => '2027-03-12', 'data' => [], 'sop' => ['bookedReal' => '2026-11-25'] + $v]);
$b4 = []; foreach ($p4 as $p) $b4[$p['key']] = $p;
$ok('old booking: no confirmation now', $b4['sop:booking']['status'] === 'skip' && $b4['sop:ins1']['status'] === 'skip' && $b4['sop:ins3']['status'] === 'send', $b4['sop:ins3']);
$p5 = VikingSop::build(['now' => $now, 'start' => '2027-06-10', 'end' => '2027-06-18', 'finalPaymentDate' => '2027-03-12', 'data' => [], 'sop' => ['bookedReal' => '2026-12-06'] + $v]);
$b5 = []; foreach ($p5 as $p) $b5[$p['key']] = $p;
$ok('catch-up within 48 h', $b5['sop:ins1']['status'] === 'send' && strpos($b5['sop:ins1']['reason'], 'Catch-up') === 0, $b5['sop:ins1']);
$p6 = VikingSop::build(['now' => $now, 'start' => '2027-06-10', 'end' => '2027-06-18', 'finalPaymentDate' => '2027-03-12', 'data' => [], 'sop' => ['sentSubjects' => [["VIKING: You're Officially Booked", '2026-12-09 01:00:00']]] + $v]);
$ok('booking confirmation already sent: not again', $p6[0]['status'] === 'skip', $p6[0]);
// packing regions
$ok('region: Antarctica', VikingSop::region('Antarctic Explorer') === 'expedition-antarctic' && strpos(VikingSop::packing('Antarctic Explorer', '2027-01-05'), 'expedition jacket') !== false);
$ok('region: Egypt hot', strpos(VikingSop::packing('Pharaohs & Pyramids', '2027-07-01'), 'breathable') !== false);
// email HTML: Rockwell 12 pt, bold heading, bullets
$h = Template::html($by['sop:booking']['body']);
$ok('html: Rockwell 12pt', strpos($h, 'Rockwell') !== false && strpos($h, '12pt') !== false);
$ok('html: bold heading + list', strpos($h, '<b>YOUR BOOKING</b>') !== false && substr_count($h, '<li') >= 8, substr($h, 0, 900));
echo $fail ? "\n$fail FAILED\n" : "\nAll passed\n"; exit($fail ? 1 : 0);
