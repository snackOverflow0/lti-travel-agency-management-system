<?php require '/tmp/claude-0/ltitest/lti_app/bootstrap.php';
set_exception_handler(function ($e) { echo get_class($e), ': ', $e->getMessage(), ' @', $e->getFile(), ':', $e->getLine(), PHP_EOL; });
$base = ['first' => 'Robert', 'cruise' => 'Paris & The Heart Of Normandy', 'ship' => 'Viking Kari', 'start' => '2027-07-19', 'end' => '2027-07-28', 'tripEnd' => '2027-07-31', 'embarkDate' => '2027-07-21', 'disembarkDate' => '2027-07-28', 'confirmation' => '99992105', 'currency' => 'USD'];
$cases = [
 'named pre + post' => ['addOns' => ['Paris Pre-Cruise Hotel Stay', 'Paris Post-Cruise Hotel Stay']],
 'by itinerary dates' => ['addOns' => ['Hotel Le Marais (2 nights)', 'Hotel Opera (3 nights)'], 'itinerary' => [['date' => '2027-07-19', 'text' => 'Check in at Hotel Le Marais'], ['date' => '2027-07-21', 'text' => 'Embark In Paris on Viking Kari'], ['date' => '2027-07-28', 'text' => 'Check in at Hotel Opera']]],
 'unclear' => ['addOns' => ['Normandy Beaches Extension']],
];
foreach ($cases as $n => $c) { $d = \LTI\ScheduleRules::data($base + $c); echo "== $n", PHP_EOL; foreach (explode("\n", \LTI\ScheduleRules::bookingConfirmation($d)) as $l) if (preg_match('/hotel|extension/i', $l)) echo "  $l", PHP_EOL; }
$tpl = "Booking details:\n• Stateroom: 309\n• Pre-cruise hotel: (Hotel Name)\n• Flights: (Flights)";
$r = \LTI\ScheduleRules::fillBody('booking', $tpl, \LTI\ScheduleRules::data($base + $cases['named pre + post'])); echo "== template line", PHP_EOL, $r[0], PHP_EOL;
