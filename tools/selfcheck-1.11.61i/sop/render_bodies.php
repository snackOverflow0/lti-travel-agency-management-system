<?php
/* 1.11.62: render every VikingSop email body to JSON, for a given VikingSop.php (old build or new build).
 *   C:\xampp\php\php.exe render_bodies.php <path to VikingSop.php> <out.json>
 * The two classes content() touches are stubbed, so no database is needed. */
declare(strict_types=1);
namespace LTI;

class ScheduleRules { const IDEAS = "• (Voyage Idea 1)\n• (Voyage Idea 2)\n• (Voyage Idea 3)"; }
class Template { public static function plainText(string $t): string { return $t; } }
class AutomationSchedule { public static function offKeys(): array { return []; } public static function normName(string $n): string { return strtolower($n); } }

require $argv[1];

$v = ['first' => 'Ethan', 'client' => 'Ethan Parker', 'itinerary' => 'Paris & The Heart of Normandy', 'ship' => 'Kari',
    'depart' => 'July 21, 2027', 'return' => 'July 28, 2027', 'category' => 'Veranda Stateroom', 'cabin' => '309',
    'confirmation' => '7123456', 'balance' => '4,799.00', 'fp' => 'March 11, 2027', 'insBy' => 'December 24, 2026',
    'advisorName' => 'Andy Bailey', 'phone' => '(352) 922-5038 ext. 100', 'advisorEmail' => 'andy@luxurytravelinstitute.com',
    'clientPhone' => '(352) 555-0101', 'address' => '5200 Newberry Road Ste E5, Gainesville, FL 32607',
    'emergency' => "• Andy Bailey (your travel advisor): (352) 922-5038 ext. 100",
    'packing' => '• Typical weather in July: highs around 77°F and lows around 58°F.'];
$kinds = ['booking', 'ins1', 'ins2', 'ins3', 'insCall', 'fp7', 'airplus', 'pre124', 'call30', 'recap30', 'address', 'welcome',
    'bonvoyage', 'call10', 'pre7tips', 'home', 'nvTask', 'nextvoyage', 'anniv'];
$out = [];
foreach ($kinds as $k) { [$subj, $txt] = VikingSop::content($k, $v); [$subj] = VikingSop::fill($subj, $v); [$txt] = VikingSop::fill($txt, $v); $out[$k] = ['subject' => $subj, 'body' => $txt]; }
file_put_contents($argv[2], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo "wrote " . $argv[2] . " (" . count($out) . " bodies)\n";
