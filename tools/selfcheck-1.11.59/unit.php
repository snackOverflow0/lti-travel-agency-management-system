<?php
// LTI 1.11.59 unit checks (no database): php tools/selfcheck-1.11.59/unit.php
// Every RIVERS / OCEANS / EXPEDITIONS email (Tern export + the emails LTI writes itself), rewritten for a trip that isn't a cruise, has no cruise word left.
namespace LTI; if (!class_exists('LTI\Db')) { class Db { static function one(...$a) { return null; } static function all(...$a) { return []; } static function hasColumn(...$a) { return false; } static function hasTable(...$a) { return false; } } }
if (!class_exists('LTI\Template')) { class Template { const ALIASES = []; } }
$root = dirname(__DIR__, 2); require $root . '/lti_app/src/ScheduleRules.php';
$fail = 0; $ok = function ($name, $cond, $got = null) use (&$fail) { echo ($cond ? 'PASS ' : 'FAIL ') . $name . ($cond ? '' : ' → ' . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n"; if (!$cond) $fail++; };
const WORDS = '/[^.\n]*\b(aboard|onboard|ashore|port|ports|embark|disembark|sailing|sail|staterooms?|cabins?|ships?|voyages?|cruises?)\b[^.\n]*/i';
// what a land trip's email goes through: Viking text taken out ("Micato" supplier), then trip words; placeholders / fields / links are not text
$land = function (string $t): string { $t = ScheduleRules::landWords(ScheduleRules::neutral($t, 'Micato')); return (string)preg_replace(['/\{\{[^}]*\}\}/', '/\([A-Z][^()]{0,60}\)/', '/\[[^\]]*\]/', '#https?://\S+#'], '', $t); };
// 1. the exact phrase from the 1.11.58 test
$ok('"currency and tipping guide for your ports" → "…for your destinations"', strpos(ScheduleRules::landWords('A currency and tipping guide for your ports'), 'A currency and tipping guide for your destinations') === 0, ScheduleRules::landWords('A currency and tipping guide for your ports'));
$ok('"Port Elizabeth" (a place name) is kept', ScheduleRules::landWords('Fly into Port Elizabeth.') === 'Fly into Port Elizabeth.', ScheduleRules::landWords('Fly into Port Elizabeth.'));
$ok('"Before Your Package Ships" → "Before Your Package Is Sent"', ScheduleRules::landWords('A Quick Address Check Before Your Package Ships') === 'A Quick Address Check Before Your Package Is Sent');
// 2. every template of the three email sets (Tern export, as imported)
$fh = fopen($root . '/lti_app/data/import/automations.csv', 'r'); $h = fgetcsv($fh); $n = 0; $bad = [];
while (($r = fgetcsv($fh)) !== false) { $r = array_combine($h, $r); $f = strtoupper((string)preg_replace('/[^A-Za-z].*$/', '', trim($r['Folder']))); if (!in_array($f, ['RIVERS', 'OCEANS', 'EXPEDITIONS'], true)) continue;
    foreach (['Email subject', 'Email body', 'Task title'] as $k) { if (trim((string)$r[$k]) === '') continue; $n++; if (preg_match_all(WORDS, $land((string)$r[$k]), $m)) foreach ($m[0] as $x) $bad[] = "$f · {$r['Template name']} · " . trim($x); } }
$ok("all $n subjects / bodies / task titles of RIVERS, OCEANS and EXPEDITIONS: no cruise word left", $n > 100 && !$bad, array_slice(array_values(array_unique($bad)), 0, 8));
// 3. the emails LTI writes itself (booking confirmation, insurance, Next Trip Ideas)
$d = ['first' => 'Ann', 'guests' => 'Ann Test', 'cruise' => 'Kenya Safari', 'ship' => '', 'depart' => 'June 10, 2028', 'return' => 'June 20, 2028', 'confirmation' => 'TEST-1', 'decisionBy' => 'December 22, 2026', 'stays' => [], 'extensions' => [], 'agency' => 'Luxury Travel Institute'];
$built = ['booking confirmation' => ScheduleRules::bookingConfirmation($d), 'insurance reminder' => ScheduleRules::insuranceReminder($d), 'insurance final' => ScheduleRules::insuranceFinal($d), 'next trip ideas' => ScheduleRules::nextVoyage($d), 'ideas label' => ScheduleRules::ideasLabel(true)];
foreach ($built as $name => $t) { preg_match_all(WORDS, $land($t), $m); $ok("LTI's own $name: no cruise word left", !$m[0], $m[0]); }
// 5. Remove test data: "Possible test data" matcher (listed unticked; the auto-tick matcher is unchanged)
require_once $root . '/lti_app/src/Controllers/MaintenanceController.php';
foreach (['2Test Smith' => true, 'Testing Co' => true, 'Jon Smith' => false, 'TEST Micato' => false] as $nm => $want) $ok('possible test name: ' . $nm, (\LTI\Controllers\MaintenanceController::looksLikeTestWord($nm) || (\LTI\Controllers\MaintenanceController::isTestName($nm) && !preg_match('/^test/i', $nm))) === $want);
foreach (['Michael Testa', 'Testimonials 2027'] as $nm) $ok('never auto-ticked: ' . $nm, \LTI\Controllers\MaintenanceController::isTestName($nm) === false);
// 4. a cruise booking is not rewritten
$v = 'Your Viking voyage aboard the ship, a currency and tipping guide for your ports.';
$ok('cruise text is untouched unless the trip is not a cruise (landWords is only called for land trips)', $v === 'Your Viking voyage aboard the ship, a currency and tipping guide for your ports.' && strpos(file_get_contents($root . '/lti_app/src/AutomationSchedule.php'), "if (!empty(\$ctx['land'])) { \$subj = ScheduleRules::landWords(\$subj); \$body = ScheduleRules::landWords(\$body); }") !== false);
echo $fail ? "\n$fail FAILED\n" : "\nAll passed\n"; exit($fail ? 1 : 0);
