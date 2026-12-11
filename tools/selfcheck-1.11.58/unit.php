<?php
// LTI 1.11.58 unit checks (no database): php tools/selfcheck-1.11.58/unit.php
namespace LTI; if (!class_exists('LTI\Db')) { class Db { static function one(...$a) { return null; } static function all(...$a) { return []; } static function hasColumn(...$a) { return false; } static function hasTable(...$a) { return false; } } }
if (!class_exists('LTI\Template')) { class Template {} }
$root = dirname(__DIR__, 2) . '/lti_app/src/'; require $root . 'ScheduleRules.php';
require_once $root . 'Controllers/MaintenanceController.php';
$fail = 0; $ok = function ($name, $cond, $got = null) use (&$fail) { echo ($cond ? 'PASS ' : 'FAIL ') . $name . ($cond ? '' : ' → ' . json_encode($got)) . "\n"; if (!$cond) $fail++; };
$lines = function (array $items) { return ScheduleRules::stayLines(array_map(function ($h) { return ['name' => $h['label'], 'when' => $h['when']]; }, ScheduleRules::extHotels($items))); };
// hotel-line builder
$want = ['Pre-cruise hotel: Hotel Les Trois Rois, Basel (2 nights)', 'Post-cruise hotel: Hotel Okura Amsterdam (2 nights)'];
$ok('hotels: agency statement order', $lines(['Pre-Cruise Extension', '2 Nights Basel - Hotel Les Trois Rois', 'Post-Cruise Extension', '2 Nights Amsterdam - Hotel Okura Amsterdam']) === $want, $lines(['Pre-Cruise Extension', '2 Nights Basel - Hotel Les Trois Rois', 'Post-Cruise Extension', '2 Nights Amsterdam - Hotel Okura Amsterdam']));
$ok('hotels: headings first', $lines(['Pre-Cruise Extension', 'Post-Cruise Extension', '2 Nights Basel - Hotel Les Trois Rois', '2 Nights Amsterdam - Hotel Okura Amsterdam']) === $want);
$ok('hotels: Additional Items + day list, no repeat', $lines(['Pre-Cruise Extension', '2 Nights Basel - Hotel Les Trois Rois', 'Post-Cruise Extension', '2 Nights Amsterdam - Hotel Okura Amsterdam', 'Pre-Cruise Extension: Hotel Les Trois Rois - 2 Nights', 'Post-Cruise Extension: Hotel Okura Amsterdam - 2 Nights']) === $want);
$ok('hotels: only post', $lines(['Post-Cruise Extension', '2 Nights Amsterdam - Hotel Okura Amsterdam']) === ['Post-cruise hotel: Hotel Okura Amsterdam (2 nights)']);
$ok('hotels: none', $lines(['Pre-Cruise Extension']) === []);
$ok('hotels: unplaced extension', $lines(['Prague Extension', '3 Nights Prague - Hotel Paris Prague']) === ['Hotels and extensions: Hotel Paris Prague (3 nights)']);
// trip words
$t = ScheduleRules::landWords("Watch for your Welcome Aboard package.\nPreferred first name for onboard use\ndeparture logistics and port map; excursions summary in order by port.\nOnce aboard, check the daily program for talks and onboard events.\nBring cards for onboard, some local currency for ashore.\n[Next Voyage Ideas: your advisor adds the voyages here (pick them on the trip)]\nYour Bon Voyage Package\nPorts of call, embark, disembark, sailing, stateroom, cabin, the ship, aboard.");
$ok('trip words: none of the cruise words left', !preg_match('/\b(aboard|onboard|ashore|port|ports|embark|disembark|sailing|stateroom|cabin|ship|voyages?|cruise)\b/i', $t), $t);
foreach (['Welcome package', 'Preferred first name to use during the trip', 'departure logistics and maps', 'in order by day', 'Once you arrive, check the daily program with your guide', 'cards for most purchases, some local currency for tips and markets', '[Next Trip Ideas: your advisor adds the trips here', 'Your Welcome Package'] as $p) $ok('trip words: "' . $p . '"', strpos($t, $p) !== false, $t);
$ok('trip words: next trip ideas wording', strpos(ScheduleRules::nextVoyage(['first' => 'Ann', 'cruise' => 'Nairobi, Kenya']), 'about your trip to Nairobi, Kenya.') !== false);
$ok('greeting: two travellers', ScheduleRules::greet(['Test Anna', 'Test Maria']) === 'Test Anna and Test Maria');
$ok('greeting: three travellers', ScheduleRules::greet(['Anna', 'Maria', 'Tom']) === 'Anna, Maria and Tom');
// Remove test data matcher
foreach (['TEST Micato Kenya' => true, 'QA TEST Trip' => true, 'Test Bailey' => true, 'TEST – Empires of the Mediterranean (Lane)' => true, 'Mrs Test Maria Testrosa' => true, 'Michael Testa' => false, 'Testimonials 2027' => false, 'Paris & The Heart Of Normandy - Trula Dixon' => false] as $n => $want2)
    $ok('matcher: ' . $n, \LTI\Controllers\MaintenanceController::isTestName($n) === $want2);
echo $fail ? "\n$fail FAILED\n" : "\nAll passed\n"; exit($fail ? 1 : 0);
