<?php
/* 1.11.62 self-check: the Viking SOP edit touched only the highlighted text.
 *
 * "LTI NEW sop 2.docx" is the master copy of the SOP; the advisor marks each change in bright green and nothing else may
 * change. extract_green.py writes those paragraphs to sop_green.json (15 paragraphs, 43 highlighted runs). This script
 * renders every email body from VikingSop::content() with a full set of values, then checks:
 *   1. every highlighted line is in the email it belongs to;
 *   2. the word highlighted in the middle of a sentence sits in the sentence that was already sent (nothing else edited);
 *   3. the wording that was already sent is still there where the SOP did not highlight a change;
 *   4. the paragraphs that are NOT highlighted (the new 30-Day Check-In Recap body) were not applied.
 *
 * Run: C:\xampp\php\php.exe verify_sop.php sop_green.json
 */
declare(strict_types=1);
namespace LTI;

/* --- the two classes content() touches, stubbed so the file can be loaded without a database --- */
class ScheduleRules { const IDEAS = "• (Voyage Idea 1)\n• (Voyage Idea 2)\n• (Voyage Idea 3)"; }
class Template { public static function plainText(string $t): string { return $t; } }
class AutomationSchedule { public static function offKeys(): array { return []; } public static function normName(string $n): string { return strtolower($n); } }

/* the app to check: a release tree here, or the repository's server/app (2nd argument) */
$greenJson = $argv[1] ?? (__DIR__ . '/sop_green.json');
$appDir = $argv[2] ?? (__DIR__ . '/release/lti_app');
require (is_file($appDir . '/src/VikingSop.php') ? $appDir . '/src/VikingSop.php' : $appDir . '/VikingSop.php');

$fail = 0; $n = 0;
function check(string $name, bool $ok, string $info = ''): void { global $fail, $n; $n++; if (!$ok) $fail++; echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($info !== '' ? ' | ' . $info : '') . "\n"; }
function norm(string $s): string { $s = str_replace(["\u{2019}", "\u{2018}", "\u{201C}", "\u{201D}"], ["'", "'", '"', '"'], $s); return trim((string)preg_replace('/\s+/u', ' ', $s)); }
/* the SOP prints some sentences with a comma or a bracket the email does not carry; compare the words, not the punctuation */
function words(string $s): string { return strtolower(trim((string)preg_replace('/[^a-z0-9$%]+/i', ' ', $s))); }
function has(string $hay, string $needle): bool { $h = ' ' . words($hay) . ' '; $x = ' ' . words($needle) . ' '; return strpos($h, $x) !== false; }

/* --- a booking where every field is present, so no "(Label)" is left in any body --- */
$v = ['first' => 'Ethan', 'client' => 'Ethan Parker', 'itinerary' => 'Paris & The Heart of Normandy', 'ship' => 'Kari',
    'depart' => 'July 21, 2027', 'return' => 'July 28, 2027', 'category' => 'Veranda Stateroom', 'cabin' => '309',
    'confirmation' => '7123456', 'balance' => '4,799.00', 'fp' => 'March 11, 2027', 'insBy' => 'December 24, 2026',
    'advisorName' => 'Andy Bailey', 'phone' => '(352) 922-5038 ext. 100', 'advisorEmail' => 'andy@luxurytravelinstitute.com',
    'clientPhone' => '(352) 555-0101', 'address' => '5200 Newberry Road Ste E5, Gainesville, FL 32607',
    'emergency' => "• Andy Bailey (your travel advisor): (352) 922-5038 ext. 100",
    'packing' => '• Typical weather in July: highs around 77°F and lows around 58°F.'];

$kinds = ['booking', 'ins1', 'ins2', 'ins3', 'insCall', 'fp7', 'airplus', 'pre124', 'call30', 'recap30', 'address', 'welcome',
    'bonvoyage', 'call10', 'pre7tips', 'home', 'nvTask', 'nextvoyage', 'anniv'];
$body = []; $missing = [];
foreach ($kinds as $k) { [$subj, $txt] = VikingSop::content($k, $v); [$subj, $m1] = VikingSop::fill($subj, $v); [$txt, $m2] = VikingSop::fill($txt, $v);
    if ($txt === '') { echo "FAIL no body for $k\n"; $fail++; $n++; continue; }
    $body[$k] = $txt; foreach (array_merge($m1, $m2) as $f) $missing[$k][] = $f; }

$out = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lti_sop_bodies_out.txt';
$fh = @fopen($out, 'w');
if ($fh) { foreach ($body as $k => $t) fwrite($fh, "===== $k =====\n$t\n\n"); fclose($fh); echo "Bodies written to $out\n\n"; }

/* 1. no field is left blank in any body */
foreach ($missing as $k => $f) check("$k: every field filled", !$f, implode(', ', $f));

/* 2. every highlighted line is in its email */
$edits = json_decode((string)file_get_contents($greenJson), true);
if (!is_array($edits)) { echo "FAIL sop_green.json not readable\n"; exit(1); }
$runs = 0; $heading = 0;
foreach ($edits as $e) {
    $runs += (int)$e['runs'];
    $kind = (string)$e['kind']; $green = (string)$e['green']; $full = (string)$e['full'];
    if (words($green) === words($full) && (bool)preg_match('/^(\d+ )?(DAYS|DAY 1|PAYMENT)|^(Mailing Address|Bon Voyage|Welcome Home|Next Voyage|One-Year)/', (string)$full)) {
        $heading++; echo "INFO p{$e['p']} ({$kind}) is a section heading, not a sentence: " . norm($full) . "\n"; continue; }
    if (!isset($body[$kind])) { echo "INFO p{$e['p']} ({$kind}) has no body\n"; continue; }
    /* the line as the SOP prints it, or the highlighted words alone when the SOP line is a list item ("Call … at (772) …") */
    $ok = has($body[$kind], $full);
    check("p{$e['p']} $kind: the SOP line is in the email", $ok || has($body[$kind], $green), $ok ? '' : norm($green));
}
check("all 43 highlighted runs are covered", $runs === 43, (string)$runs);
check('one highlighted paragraph is a section heading', $heading === 1, (string)$heading);

/* 3. where the SOP highlights a word in the middle of a sentence, the sentence that was already sent stays */
check('address: the sentence keeps "you can reply to this email"', has($body['address'], 'To confirm or update, you can reply to this email'));
check('address: "call my Office Manager, Hannah Viscount at (772) 267-9139"', has($body['address'], 'call my Office Manager, Hannah Viscount at (772) 267-9139'));
check('address: "or text my Office Manager your name and mailing address at (772) 267-9139"', has($body['address'], 'or text my Office Manager your name and mailing address at (772) 267-9139'));
check('address: the office number appears on both lines', substr_count($body['address'], '(772) 267-9139') === 2, (string)substr_count($body['address'], '(772) 267-9139'));
check('pre7tips: "also" is kept (the SOP does not highlight its removal)', has($body['pre7tips'], 'Our emergency contact information is also on the front cover'));
check('booking: "and" joins the highlighted 270-day clause', has($body['booking'], 'I will reach out about 124 days and, 270 days if you have upgraded to Viking Airplus, before departure'));

/* 4. the wording that was replaced is gone */
foreach (['booking' => ['If you have Viking Air Plus', 'since flights can be booked starting 270 days'], 'address' => ['call me at', 'text me your name'],
    'pre7tips' => ["Andy's emergency contact information", 'at least 72 hours before departure'], 'home' => ['per traveler']] as $k => $list)
    foreach ($list as $s) check("$k: old wording removed: " . $s, !has($body[$k], $s));

/* 5. the paragraphs that are NOT highlighted were not applied */
foreach (['recap30' => ['Bon Voyage Promotion', 'Viking Voyager app', 'One month from now you will be aboard'],
    'booking' => ['stateroom Number']] as $k => $list)
    foreach ($list as $s) check("$k: unhighlighted SOP text not applied: " . $s, !has($body[$k], $s));
check('booking: the Stateroom line is untouched', has($body['booking'], 'Stateroom: Veranda Stateroom, #309'));
check('recap30: body still the shipped one', has($body['recap30'], 'Thank you for taking the time to talk with me'));

/* 6. the signature is still advisor, phone, email */
foreach (['booking', 'pre124', 'address', 'bonvoyage'] as $k) check("$k: signature untouched", strpos($body[$k], "Sincerely,\n**Andy Bailey**\n(352) 922-5038 ext. 100\nandy@luxurytravelinstitute.com") !== false);

echo "\n" . ($n - $fail) . "/$n passed\n";
exit($fail ? 1 : 0);
