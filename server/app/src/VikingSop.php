<?php
declare(strict_types=1);
namespace LTI;
/** 1.11.61: the Viking Client Email Automation SOP (Luxury Travel Institute), one set for every Viking booking. It replaces the old
 *  RIVERS / OCEANS / EXPEDITIONS Tern email sets for Viking trips (trips with another supplier keep their set).
 *
 *  Timing: Day 1 right away; everything else at 6:00 AM New York time. A step whose time passed less than 48 hours ago goes out now
 *  (catch-up); older ones are skipped. Day N = N days after the booking (deposit) date; the insurance deadline is deposit + 14 days.
 *  Every (…) value is filled from the booking, the statement and the advisor's staff profile; an email that still misses one is saved
 *  as a draft with a review task, never sent with a blank. Signature: Sincerely, **advisor** (bold), phone, email.
 *  The output rows have the same shape as AutomationSchedule::build(). */
final class VikingSop {
    const SURVEY = 'https://planningourcruise.com/#survey';
    const TZ = 'America/New_York';
    const HOUR = 6;
    const INS = ['ins1', 'ins2', 'ins3', 'insCall'];
    /* 1.11.62: the Office Manager's direct line, as printed in the SOP ("Call my Office Manager, Hannah Viscount at (772) 267-9139"). */
    const HANNAH_PHONE = '(772) 267-9139';

    /** The 18 steps: key, name, kind, type, when [base, days] (base: booked | fp | start | end | now), extra flags. */
    public static function steps(): array { return [
        ['sop:booking', 'Booking Confirmation', 'booking', 'email', ['now', 0]],
        ['sop:ins1', 'Travel Insurance: First Reminder', 'ins1', 'email', ['booked', 2]],
        ['sop:ins2', 'Travel Insurance: Second Reminder', 'ins2', 'email', ['booked', 7]],
        ['sop:ins3', 'Travel Insurance: Final Reminder', 'ins3', 'email', ['booked', 13]],
        ['sop:insCall', 'CALL CLIENT: Travel Insurance Deadline Tomorrow', 'insCall', 'task', ['booked', 13]],
        ['sop:fp7', 'Final Payment 7-Day Notice', 'fp7', 'email', ['fp', -7]],
        ['sop:airplus', 'CONTACT CLIENT: Viking Air Plus Flights Now Open', 'airplus', 'task', ['start', -270], 'airPlus' => true],
        ['sop:pre124', 'Pre-Departure Recap', 'pre124', 'email', ['start', -124]],
        ['sop:call30', 'CALL CLIENT: 30-Day Check-In', 'call30', 'task', ['start', -30]],
        ['sop:recap30', '30-Day Check-In Recap', 'recap30', 'email', ['start', -29], 'draft' => 'Add the notes from the 30-day call (Key items discussed), check the packing guidance, then send'],
        ['sop:address', 'Mailing Address Confirmation', 'address', 'email', ['start', -30]],
        ['sop:hannah', 'Bon Voyage package (Hannah V)', 'welcome', 'task', ['start', -25]],
        ['sop:bonvoyage', 'Bon Voyage Package Shipped', 'bonvoyage', 'email', ['start', -14], 'draft' => 'Manual send: send it from Emails › Drafts once the Bon Voyage package has shipped'],
        ['sop:call10', 'CALL CLIENT: 10-Day Check-In', 'call10', 'task', ['start', -10]],
        ['sop:pre7', '7 Days to Go: Final Confirmation & Travel Tips', 'pre7tips', 'email', ['start', -7]],
        ['sop:home', 'Welcome Home & Feedback Survey', 'home', 'email', ['end', 1]],
        // the "REMINDER: Send Next Voyage Ideas" task is made by AutomationSchedule::apply (3 days before this email, so on the day after return)
        ['sop:nextvoyage', 'Next Voyage Ideas', 'nextvoyage', 'email', ['end', 4]],
        ['sop:anniv', 'One-Year Trip Anniversary', 'anniv', 'email', ['start', 365]],
    ]; }

    /** @param array $ctx same as AutomationSchedule::build() plus: sop (values below), tripId, contactId */
    public static function build(array $ctx): array {
        $tz = new \DateTimeZone(self::TZ); $now = ($ctx['now'] ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone($tz);
        $d = (array)($ctx['data'] ?? []); $v = (array)($ctx['sop'] ?? []);
        $booked = (string)($v['bookedReal'] ?? ($ctx['booked'] ?? $now->format('Y-m-d'))); $sent = (array)($v['sentSubjects'] ?? []); $fp = (string)($ctx['finalPaymentDate'] ?? '');
        $bases = ['booked' => $booked, 'fp' => $fp, 'start' => (string)($ctx['start'] ?? ''), 'end' => (string)($ctx['end'] ?? '')];
        $sentW = (array)($ctx['sentByWorkflow'] ?? []); $offAll = AutomationSchedule::offKeys(); $offHere = (array)($ctx['skipKeys'] ?? []);
        $tripMate = ($d['tripMate'] ?? null) === 'bought'; $paidFull = !empty($d['fullyPaid']); $hannah = null; $out = [];
        foreach (self::steps() as $s) { [$key, $name, $kind, $type, $when] = $s; [$bk, $n] = $when;
            if (!empty($s['airPlus']) && empty($v['airPlus'])) continue; // Air Plus bookings only: no row at all for the others
            $o = ['key' => $key, 'refId' => 0, 'n' => 0, 'name' => $name, 'kind' => $kind, 'type' => $type, 'rule' => '', 'status' => $type === 'task' ? 'task' : 'send', 'reason' => '', 'subject' => '', 'preview' => '', 'blanks' => []];
            $immediate = $bk === 'now'; $at = $now;
            if ($immediate) { $o['rule'] = 'right away'; }
            elseif (($bases[$bk] ?? '') === '') { $at = $now; $o['status'] = 'skip';
                $o['reason'] = $bk === 'fp' ? 'No final payment date on the statement' : ($bk === 'end' ? 'The trip has no return date yet' : ($bk === 'start' ? 'The trip has no departure date yet' : 'No booking date')); }
            else { $at = (new \DateTimeImmutable($bases[$bk] . ' 00:00:00', $tz))->modify(($n >= 0 ? '+' : '') . $n . ' days')->setTime(self::HOUR, 0);
                $o['rule'] = self::ruleText($bk, $n) . ', 6:00 AM New York time';
                if ($at < $now) { if ($now->getTimestamp() - $at->getTimestamp() <= 48 * 3600) { $at = $now->modify('+5 minutes'); $o['reason'] = 'Catch-up: its date passed less than 48 hours ago'; }
                    else { $o['status'] = 'skip'; $o['reason'] = 'This date has already passed'; } } }
            if ($o['status'] !== 'skip') {
                if ($tripMate && in_array($kind, self::INS, true)) { $o['status'] = 'skip'; $o['reason'] = 'Viking TripMate travel protection was bought: no insurance reminder needed'; }
                elseif ($paidFull && $kind === 'fp7') { $o['status'] = 'skip'; $o['reason'] = 'Paid in full (balance $0): no final payment reminder needed'; }
                elseif ($kind === 'anniv' && !empty($v['newerTrip'])) { $o['status'] = 'skip'; $o['reason'] = 'The client has a new trip: no anniversary email'; }
                elseif ($kind === 'booking' && $booked < $now->modify('-13 days')->format('Y-m-d')) { $o['status'] = 'skip'; $o['reason'] = 'Booked more than 13 days ago: no booking confirmation now'; }
                elseif (($re = self::SENT_RE[$kind] ?? null) && ($hit = self::sentMatch($sent, $re, $kind === 'booking' ? 3650 : 3))) { $o['status'] = 'skip'; $o['reason'] = 'Already sent on ' . date('M j, Y', strtotime($hit . ' UTC')) . ': not sent again'; }
                elseif ($kind === 'booking' && ($sw = $sentW[AutomationSchedule::normName('booking confirmation')] ?? null)) { $o['status'] = 'skip'; $o['reason'] = 'Already sent on ' . date('M j, Y', strtotime($sw[1] . ' UTC')) . ' by the workflow "' . $sw[0] . '": not sent again'; }
                elseif (in_array($key, $offHere, true)) { $o['status'] = 'skip'; $o['reason'] = 'Turned off for this booking'; }
                elseif (in_array($key, $offAll, true)) { $o['status'] = 'skip'; $o['reason'] = 'Turned off for every booking'; } }
            [$subj, $body] = self::content($kind, $v);
            [$subj, $m1] = self::fill($subj, $v); [$body, $m2] = self::fill($body, $v); $missing = array_values(array_unique(array_merge($m1, $m2)));
            $o['subject'] = $subj;
            if ($type === 'email') { $o['body'] = $body; $o['preview'] = mb_substr((string)preg_replace('/\s+/', ' ', Template::plainText($body)), 0, 220);
                $o['blanks'] = $missing;
                if ($o['status'] === 'send') {
                    if ($kind === 'nextvoyage') { $o['status'] = 'hold'; $o['reason'] = 'Waits for the advisor to pick 3 Library itineraries; the advisor gets a task'; }
                    elseif ($missing) { $o['status'] = 'draft'; $o['reason'] = 'Needs ' . implode(', ', array_slice($missing, 0, 4)) . (count($missing) > 4 ? '…' : '') . ' first'; }
                    elseif (!empty($s['draft'])) { $o['status'] = 'draft'; $o['reason'] = $s['draft']; } } }
            else { $o['preview'] = $body;
                if ($kind === 'welcome') { $hannah = $hannah ?? ScheduleRules::hannah(); $o['assignTo'] = 'hannah'; $o['assigneeName'] = $hannah['name']; $o['notify'] = $hannah['email']; } }
            $o['at'] = $at->format('Y-m-d\TH:i'); $o['atUtc'] = $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'); $o['tz'] = self::TZ; $o['dateLabel'] = $at->format('D, M j, Y · g:i A T'); $o['dateText'] = $at->format('F j, Y');
            $o['atObj'] = $at; $out[] = $o; }
        usort($out, function ($a, $b) { return $a['atObj'] <=> $b['atObj']; });
        foreach ($out as &$r) unset($r['atObj']); unset($r);
        return $out;
    }
    /** A step already sent on this trip (e.g. by the old email set before the upgrade), by the subject of sent emails; within $days days. */
    /* 1.11.61a: each insurance step matches only its own subject. All three shared "/insurance/i", so one accepted reminder
       marked every insurance step "Already sent" and its queued reminder was cancelled — or, worse, stayed queued and sent twice. */
    const SENT_RE = ['booking' => '/officially booked|booking confirmation/i', 'ins1' => '/protect your voyage|travel insurance reminder/i', 'ins2' => '/7 days left|pre-?existing/i', 'ins3' => '/deadline is tomorrow/i', 'fp7' => '/final payment/i',
        'pre124' => '/pre-?departure/i', 'address' => '/mailing address/i', 'pre7tips' => '/7 days to go|travel tips|one week/i', 'home' => '/welcome home|survey/i', 'anniv' => '/anniversary/i'];
    private static function sentMatch(array $sent, string $re, int $days): ?string { $since = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        foreach ($sent as $x) if ((string)$x[1] >= $since && preg_match($re, (string)$x[0])) return (string)$x[1]; return null; }
    private static function ruleText(string $bk, int $n): string {
        if ($bk === 'booked') return 'Day ' . $n . ' after booking';
        if ($bk === 'fp') return abs($n) . ' days before the final payment date (from the statement)';
        if ($bk === 'end') return $n . ' day' . ($n === 1 ? '' : 's') . ' after return';
        return $n > 0 ? ($n === 365 ? 'one year after departure' : $n . ' days after departure') : abs($n) . ' days before departure'; }

    /** {key} is replaced by the value; a missing value becomes "(Label)" and is listed as missing. */
    const LABELS = ['first' => 'First Name', 'client' => 'Client Name', 'itinerary' => 'Itinerary Name', 'ship' => 'Ship', 'depart' => 'Departure Date', 'return' => 'Return Date', 'category' => 'Stateroom Category',
        'cabin' => 'Cabin Number', 'confirmation' => 'Confirmation Number', 'balance' => 'Balance Amount', 'fp' => 'Final Payment Date', 'insBy' => 'Deposit Date + 14', 'advisorName' => 'Advisor Name',
        'phone' => 'Advisor Phone', 'advisorEmail' => 'Advisor Email', 'clientPhone' => 'Client Phone', 'address' => 'Mailing Address', 'emergency' => 'Emergency contacts', 'packing' => 'Packing guidance'];
    public static function fill(string $t, array $v): array { $miss = [];
        $t = (string)preg_replace_callback('/\{(\w+)\}/', function ($m) use ($v, &$miss) { $x = $v[$m[1]] ?? null;
            /* 1.11.61a: a missing client phone no longer prints "(Client Phone)". The SOP puts the advisor's phone wherever
               the text asks for one, so use it; when there is no advisor phone either, the caller drops the whole line. */
            if (($x === null || $x === '' || $x === []) && $m[1] === 'clientPhone') { $ph = trim((string)($v['phone'] ?? '')); if ($ph !== '') return $ph; }
            if ($x === null || $x === '' || $x === []) { $l = self::LABELS[$m[1]] ?? $m[1]; $miss[] = $l; return '(' . $l . ')'; } return (string)$x; }, $t);
        $t = (string)preg_replace('/^[^\n]*\(Client Phone\)[^\n]*\n?/m', '', $t);
        return [$t, array_values(array_unique($miss))]; }

    private static function sign(): string { return "\n\nSincerely,\n**{advisorName}**\n{phone}\n{advisorEmail}"; }

    /** Subject and body (plain text: **bold** headings, • bullets) of one step, with {key} fields. */
    public static function content(string $kind, array $v): array { $S = self::sign();
        switch ($kind) {
        case 'booking': return ["VIKING: You're Officially Booked — Viking {ship}, {depart}",
            "Dear {first},\n\nWonderful news! You are officially booked on the Viking {itinerary}.\n\n**YOUR BOOKING**\n• Voyage: {itinerary} aboard the Viking {ship}\n• Departure: {depart}\n• Stateroom: {category}, #{cabin}\n• Viking Confirmation #: {confirmation}\n• Final payment: {balance} due {fp}\n\n"
            . "**IMPORTANT: TRAVEL INSURANCE**\n• Travel insurance must be purchased within 14 days of your deposit (by {insBy}) for pre-existing conditions to be covered.\n\n"
            . "**WHAT'S NEXT**\n• Your Welcome Package will arrive by mail within the next week or so. It includes your Guest Statement, Guest Information Form, Pre-Purchased Items and Shore Excursions (if applicable), and a letter explaining how to log in to MyVikingJourney and complete your Guest Information Form.\n"
            . "• You will receive tracking updates from USPS by email about your Welcome Package.\n• You can log in to MyVikingJourney now to start selecting shore excursions. The full list of shore excursions becomes available 6 months before departure.\n"
            . "• Shore excursions open for booking in MyVikingJourney at different times, depending on when you booked and which type of stateroom you booked. I'll let you know when yours open.\n"
            . "• I will reach out about 124 days and, 270 days if you have upgraded to Viking Airplus, before departure to begin your pre-departure preparations.\n"
            . "\nOf course, at anytime you have a question, please don't hesitate to call me!" . $S];
        case 'ins1': return ['VIKING: Protect Your Voyage — Travel Insurance Reminder',
            "Dear {first},\n\nA quick reminder about travel insurance for your Viking {itinerary}.\n\n**TRAVEL INSURANCE**\n• Purchase by {insBy} for pre-existing conditions to be covered.\n• Insurance can help protect you against trip cancellation, medical emergencies and travel delays.\n• Reply to this email or call me at {phone} if you'd like a quote." . $S];
        case 'ins2': return ['VIKING: Travel Insurance — 7 Days Left for Pre-Existing Coverage',
            "Dear {first},\n\nYou still have time to protect your trip.\n\n**TRAVEL INSURANCE**\n• Deadline for pre-existing condition coverage: {insBy}\n• After this date, pre-existing conditions may not be covered.\n• I'm happy to help you choose a plan. Just reply or call me at {phone}." . $S];
        case 'ins3': return ['VIKING: Final Reminder — Travel Insurance Deadline Is Tomorrow',
            "Dear {first},\n\nThis is your final reminder.\n\n**TRAVEL INSURANCE**\n• Travel insurance must be purchased by tomorrow, {insBy}, for pre-existing conditions to be covered.\n• If you've already purchased coverage, please disregard this email.\n• Call me at {phone} or reply today if you need help." . $S];
        case 'insCall': return ['CALL CLIENT: Travel Insurance Deadline Tomorrow — {client}',
            "• Client: {client}\n• Phone: {clientPhone}\n• Viking Confirmation #: {confirmation}\n• Insurance deadline: {insBy}\n• Please call if insurance has not been purchased yet."];
        case 'fp7': return ['VIKING: Final Payment Due in 7 Days — {fp}',
            "Dear {first},\n\nA friendly reminder that your final payment is coming up.\n\n**FINAL PAYMENT**\n• Amount due: {balance}\n• Due date: {fp}\n• To make your payment, please call me at {phone}.\n• If you've already paid, please disregard this email." . $S];
        case 'airplus': return ['CONTACT CLIENT: Viking Air Plus Flights Now Open — {client}',
            "• Client: {client}\n• Phone: {clientPhone}\n• Viking Confirmation #: {confirmation}\n• Departure: {depart}\n• Flights can now be booked through Viking Air Plus."];
        case 'pre124': return ['VIKING: Your Pre-Departure Plan — {itinerary}',
            "Dear {first},\n\nYour Viking voyage is getting closer! Here's what to expect from now until departure.\n\n**YOUR PLAN**\n• Now: Finish your Guest Information Form and shore excursion selections in MyVikingJourney.\n• About 30 days before: I'll call to check in.\n• Roughly 2 weeks before: Your Bon Voyage package will be on its way.\n• About 7 days before: I'll send a final confirmation and travel tips email.\n• Please check that each passport is valid at least six months after your return date.\n"
            . "\nOf course, at anytime you have a question, please don't hesitate to call me!" . $S];
        case 'call30': case 'call10': return ['CALL CLIENT: ' . ($kind === 'call30' ? '30' : '10') . '-Day Check-In — {client}',
            "• Client: {client}\n• Phone: {clientPhone}\n• Viking Confirmation #: {confirmation}\n• Departure: {depart}"];
        case 'recap30': return ['VIKING: Thanks for Chatting — 30-Day Check-In Recap',
            "Dear {first},\n\nThank you for taking the time to talk with me. Here's a quick recap.\n\n**RECAP**\n• Departure: {depart}\n• Key items discussed: (Notes)\n• Next step: your Bon Voyage package ships in roughly 2 weeks.\n\n**WHAT TO PACK**\n{packing}" . $S];
        case 'address': return ['VIKING: Please Confirm Your Mailing Address',
            /* 1.11.62: only the green words of the SOP move here — "me" becomes "my Office Manager, Hannah Viscount" and the {phone}
               placeholders become the office line; the rest of the sentence is the wording that was already sent. */
            "Dear {first},\n\nYour Bon Voyage package will be shipping soon. Please confirm where to send it.\n\n**YOUR ADDRESS**\n• Current address on file: {address}\n• To confirm or update, you can reply to this email, call my Office Manager, Hannah Viscount at " . self::HANNAH_PHONE . ", or text my Office Manager your name and mailing address at " . self::HANNAH_PHONE . "."
            . "\n\nOf course, at anytime you have a question, please don't hesitate to call me!" . $S];
        case 'welcome': return ['Prepare the Bon Voyage package — {client}',
            "• Client: {client}\n• Voyage: {itinerary} aboard the Viking {ship}\n• Viking Confirmation #: {confirmation}\n• Departure: {depart}\n• Mailing address: {address}\n• Ship it so it arrives about 2 weeks before departure, then send the \"Bon Voyage Package Shipped\" email (Emails › Drafts)."];
        case 'bonvoyage': return ['VIKING: Your Bon Voyage Package Is on Its Way!',
            "Dear {first},\n\nYour Bon Voyage package has been sent. It's an exclusive courtesy for guests who book through Luxury Travel Institute.\n\n**INSIDE YOUR PACKAGE**\n• Document holder with luggage tags and transfer stickers\n• Hardcover book containing your final documents\n• Two water bottles (hand wash only)\n• Backpack\n• TSA-approved makeup bag\n• European travel plug adapter (when your itinerary includes a hotel stay)\n\n**PLEASE NOTE**\n• You will receive tracking updates from USPS by email.\n• Please let me know once it arrives and we can go over the package together."
            . "\n\nOf course, at anytime you have a question, please don't hesitate to call me!" . $S];
        case 'pre7tips': return ['VIKING: 7 Days to Go — Final Confirmation & Travel Tips',
            "Dear {first},\n\nJust one week to go! Here's everything at a glance.\n\n**YOUR TRIP**\n• Voyage: {itinerary} aboard the Viking {ship}\n• Departure: {depart}\n• Stateroom: #{cabin}\n• Viking Confirmation #: {confirmation}\n\n"
            . "**EMERGENCY CONTACTS**\n{emergency}\n• Our emergency contact information is also on the front cover of your hardcover final documents book. Please keep it close throughout your trip.\n\n"
            . "**TRAVEL TIPS**\n• Bring your passport, final documents book and any required visas in your carry-on.\n• Attach your Viking Leather luggage tags to every bag.\n• Confirm your flights and seats with the airline website within 24 hours of departure.\n• Keep medications and spare batteries in your carry-on.\n• Wear comfortable walking shoes; excursions often include uneven ground.\n• Make sure your mobile number is saved in MyVikingJourney so Viking can text you about any flight changes.\n\n"
            . "Of course, at anytime while you are traveling, I am available for you, please don't hesitate to call me!\n\nBon voyage!\n**{advisorName}**\n{phone}\n{advisorEmail}"];
        case 'home': return ['Welcome Home, {first}! How Was Your Voyage?',
            "Dear {first},\n\nWelcome home! I hope your Viking {itinerary} was unforgettable.\n\n**YOUR FEEDBACK**\n• I'd love to hear about it. Please take a moment to complete our short survey: " . self::SURVEY . "\n• You can also scan the QR code at the bottom of this email.\n\n**ONE LAST THING**\n• If you enjoyed working with us, please recommend us to your friends and family.\n• You'll receive a referral bonus of \$500 per couple for every friend who books with us." . $S];
        case 'nvTask': return ['REMINDER: Send Next Voyage Ideas — {client}',
            "• Client: {client}\n• Viking Confirmation #: {confirmation}\n• Client returned on: {return}\n• Pick 3 Library itineraries under Next Voyage Ideas on the trip; the \"Where to Next\" email goes out once they are picked."];
        case 'nextvoyage': return ['VIKING: Where to Next, {first}?',
            "Dear {first},\n\nReady to start dreaming about your next adventure? Here are a few ideas picked for you.\n\n" . ScheduleRules::IDEAS . "\n\n**RETURNING GUEST BONUS**\n• \$100 off per person when you book your next trip with us." . $S];
        case 'anniv': return ['Happy One-Year Voyage Anniversary, {first}!',
            "Dear {first},\n\nOne year ago today you were setting off on the Viking {itinerary}!\n\n• I hope those memories still make you smile.\n• When you're ready for your next journey, your returning guest bonus is waiting: \$100 off per person.\n• Just reply or call me at {phone}. I'd love to help plan it." . $S];
        }
        return ['', ''];
    }

    /** The values for one trip (called by AutomationSchedule::planTrip). */
    public static function values(int $tripId, array $t, ?array $b, array $dj, array $data, array $adv, ?string $fp, string $booked, ?int $cid, array $vars): array {
        $c = $cid ? Db::one('SELECT first_name, last_name, phone, address_line, city, state, postal_code FROM contacts WHERE id=?', [$cid]) : null;
        $addr = $c ? trim(implode(', ', array_filter([trim((string)$c['address_line']), trim((string)$c['city']), trim(trim((string)$c['state']) . ' ' . trim((string)$c['postal_code']))], 'strlen'))) : '';
        $ship = trim((string)preg_replace('/^Viking\s+/i', '', (string)($data['ship'] ?? ($dj['ship'] ?? ''))));
        $itin = trim((string)($dj['cruiseName'] ?? ($vars['booking.cruise_name'] ?? '')));
        $airPlus = !empty($dj['airPlus']) || (bool)preg_match('/air\s*plus|viking air\b/i', json_encode([$dj['addOns'] ?? [], $dj['air'] ?? null, $dj['flights'] ?? null]) ?: '');
        $start = (string)($t['start_date'] ?? '');
        $bd = (string)($dj['bookingDate'] ?? ''); $bookedReal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $bd) && $bd <= gmdate('Y-m-d') ? $bd : substr((string)($t['created_at'] ?? gmdate('Y-m-d')), 0, 10); // the real booking (deposit) date: Day N counts from it
        $newer = $cid && $start !== '' ? (bool)Db::one("SELECT 1 FROM trips WHERE id<>? AND deleted_at IS NULL AND status NOT IN ('Cancelled') AND primary_contact_id=? AND (start_date>? OR created_at>?) LIMIT 1", [$tripId, $cid, $start, (string)$t['created_at']]) : false;
        return ['first' => (string)($vars['contact.first_name'] ?? ($c['first_name'] ?? '')), 'client' => (string)($data['guests'] ?? '') ?: trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')),
            'clientPhone' => ScheduleRules::phone((string)($c['phone'] ?? '')), 'itinerary' => $itin, 'ship' => $ship, 'depart' => $data['depart'] ?? null, 'return' => $data['return'] ?? null,
            'category' => $data['category'] ?? null, 'cabin' => (string)($data['cabin'] ?? ''), 'confirmation' => (string)($data['confirmation'] ?? ''), 'balance' => self::balance($b, $data),
            'fp' => ScheduleRules::label($fp), 'insBy' => ScheduleRules::label(date('Y-m-d', strtotime($booked . ' +14 days'))), 'advisorName' => (string)($adv['name'] ?? ''), 'phone' => $adv['phone'] ?? null,
            'advisorEmail' => (string)($adv['email'] ?? ''), 'address' => $addr, 'emergency' => self::emergency($adv), 'packing' => self::packing($itin . ' ' . implode(' ', (array)($data['ports'] ?? [])) . ' ' . (string)($t['name'] ?? ''), $start),
            'airPlus' => $airPlus, 'newerTrip' => $newer, 'bookedReal' => $bookedReal,
            'sentSubjects' => array_map(function ($r) { return [(string)$r['subject'], (string)$r['at']]; }, Db::all("SELECT subject, COALESCE(accepted_at, updated_at) at FROM emails WHERE trip_id=? AND direction='outbound' AND status IN ('accepted','sending','unknown')", [$tripId]))]; }
    private static function balance(?array $b, array $data): ?string {
        if ($b && class_exists(\LTI\Controllers\BookingController::class)) { $pf = \LTI\Controllers\BookingController::paidFor((int)$b['id']); if ((float)$pf['balanceDue'] > 0) return Template::money((float)$pf['balanceDue'], (string)($b['currency'] ?? 'USD')); }
        return $data['balance'] ?? null; }

    /** The trip's advisor, Andy and Chloe (staff profiles), each with name and phone; one line each, no one twice. Null when a phone is missing. */
    public static function emergency(array $adv): ?string { $people = []; $ids = [];
        if (!empty($adv['id'])) { $people[] = [(string)$adv['name'], $adv['phone'] ?? null, 'your travel advisor']; $ids[] = (int)$adv['id']; }
        foreach (['andy%', 'chloe%'] as $like) { $u = Db::one("SELECT u.id, u.full_name, u.phone FROM users u WHERE LOWER(u.full_name) LIKE ? AND u.is_active=1 ORDER BY u.id LIMIT 1", [$like]);
            if (!$u) return null; if (in_array((int)$u['id'], $ids, true)) continue; $ids[] = (int)$u['id']; $people[] = [(string)$u['full_name'], ScheduleRules::phone((string)$u['phone']), '']; }
        $lines = []; foreach ($people as $p) { if (!$p[1]) return null; $lines[] = '• ' . $p[0] . ($p[2] !== '' ? ' (' . $p[2] . ')' : '') . ': ' . $p[1]; }
        return implode("\n", $lines); }

    /** Typical day highs / lows (°F) by month for each region, and what to pack. Edit here; no outside service is used. */
    const CLIMATE = [
        'expedition-antarctic' => ['/antarctic|antarctica|south georgia|falkland|drake/i', [[38, 30], [37, 29], [34, 26], [30, 22], [28, 20], [26, 18], [26, 18], [26, 18], [28, 20], [30, 22], [33, 26], [36, 28]]],
        'expedition-arctic' => ['/arctic|svalbard|greenland|spitsbergen|longyearbyen|canadian arctic|northwest passage/i', [[20, 8], [20, 8], [22, 10], [28, 16], [36, 28], [43, 34], [48, 38], [46, 37], [39, 31], [30, 22], [24, 14], [22, 10]]],
        'nordic' => ['/norway|norwegian|fjord|iceland|northern lights|scandinav|baltic|bergen|tromso|tromsø|stockholm|copenhagen|helsinki|tallinn/i', [[34, 26], [35, 26], [40, 29], [48, 35], [57, 43], [63, 50], [68, 54], [66, 53], [58, 46], [49, 40], [41, 33], [36, 28]]],
        'british' => ['/british isles|scotland|ireland|england|london|edinburgh|dublin|greenwich/i', [[46, 37], [47, 37], [51, 39], [56, 42], [62, 47], [67, 52], [71, 56], [70, 55], [65, 51], [58, 46], [51, 41], [47, 38]]],
        'alaska' => ['/alaska|juneau|ketchikan|skagway|sitka|glacier bay/i', [[32, 24], [35, 26], [39, 29], [48, 35], [56, 42], [62, 48], [64, 51], [63, 50], [56, 45], [47, 38], [38, 30], [34, 26]]],
        'egypt' => ['/egypt|nile|cairo|luxor|aswan|pharaoh/i', [[72, 48], [75, 50], [81, 55], [90, 63], [97, 70], [100, 74], [100, 75], [99, 75], [96, 71], [89, 64], [81, 56], [74, 50]]],
        'asia' => ['/mekong|vietnam|cambodia|thailand|bangkok|japan|china|asia|india|ganges/i', [[85, 68], [88, 70], [91, 74], [93, 77], [91, 77], [89, 77], [88, 76], [88, 76], [87, 75], [86, 74], [85, 71], [84, 68]]],
        'mississippi' => ['/mississippi|new orleans|memphis|st\.? louis|st\.? paul/i', [[50, 34], [55, 37], [64, 45], [73, 53], [81, 62], [88, 70], [91, 73], [90, 72], [84, 65], [74, 54], [63, 44], [53, 37]]],
        'tropical' => ['/caribbean|panama|central america|south america|amazon|galap|hawaii|tahiti|polynesia|mexico|costa rica/i', [[84, 72], [84, 72], [85, 73], [86, 74], [87, 76], [88, 77], [88, 77], [88, 77], [88, 76], [87, 75], [86, 74], [85, 73]]],
        'south-pacific' => ['/australia|new zealand|sydney|auckland/i', [[78, 64], [78, 64], [76, 61], [71, 56], [66, 51], [62, 47], [61, 45], [63, 46], [67, 50], [71, 54], [74, 58], [77, 62]]],
        'mediterranean' => ['/mediterran|greek|greece|athens|italy|italian|rome|venice|adriatic|croatia|spain|barcelona|iberia|portugal|lisbon|turkey|istanbul|malta|sicily|monaco|riviera|douro|porto/i', [[57, 43], [59, 44], [63, 47], [68, 52], [75, 59], [83, 66], [88, 71], [88, 71], [81, 65], [73, 58], [65, 51], [59, 45]]],
        'europe-rivers' => ['/rhine|danube|main|moselle|seine|rh[oô]ne|elbe|budapest|vienna|passau|amsterdam|basel|paris|normandy|bordeaux|tulip|christmas market|river/i', [[38, 28], [42, 29], [50, 34], [59, 40], [67, 48], [73, 54], [77, 58], [77, 57], [69, 51], [58, 43], [47, 36], [40, 30]]],
    ];
    public static function region(string $text): string { foreach (self::CLIMATE as $k => $c) if (preg_match($c[0], $text)) return $k; return 'europe-rivers'; }
    public static function packing(string $text, string $start): ?string { if ($start === '') return null; $r = self::region($text); $mi = (int)date('n', strtotime($start)) - 1; [$hi, $lo] = self::CLIMATE[$r][1][$mi];
        $month = date('F', strtotime($start)); $exp = strpos($r, 'expedition') === 0;
        $L = ['• Typical weather in ' . $month . ': highs around ' . $hi . '°F and lows around ' . $lo . '°F.'];
        if ($exp) { $L[] = '• Pack warm base layers (thermal tops and leggings), a fleece or down mid-layer, warm hat, gloves, scarf and waterproof pants.';
            $L[] = '• Viking provides an expedition jacket and loans waterproof boots on board for landings; bring warm wool socks.';
            $L[] = '• Sunglasses and high-SPF sunscreen: the light off snow and ice is strong.'; }
        elseif ($hi >= 80) { $L[] = '• Light, breathable clothing (cotton or linen), a sun hat, sunglasses and high-SPF sunscreen.'; $L[] = '• A light cover-up or long sleeves for temples, churches and air-conditioned rooms.'; }
        elseif ($hi >= 65) { $L[] = '• Light layers for warm days, plus a light sweater or jacket for cool mornings and evenings.'; $L[] = '• Sunglasses, a sun hat and sunscreen.'; }
        elseif ($hi >= 50) { $L[] = '• Layers: long sleeves, a sweater or fleece, and a medium jacket.'; $L[] = '• A compact umbrella or light rain jacket.'; }
        else { $L[] = '• A warm winter coat, hat, gloves and scarf, with warm layers underneath.'; $L[] = '• Waterproof shoes with good grip; streets and decks can be wet or icy.'; }
        $L[] = '• Comfortable walking shoes for excursions; many towns have cobblestones and uneven ground.';
        $L[] = $exp ? '• Dress code: casual and practical every day; there are no formal nights.' : '• Dress code: Viking is country-club casual every day; there are no formal nights and no tuxedos or gowns are needed. Many guests change into smart casual for dinner (collared shirt and slacks, or a dress or blouse).';
        return implode("\n", $L); }

    /** At send time: the anniversary email is not sent once the client has a new trip. */
    public static function annivBlocked(array $e): bool { if (!preg_match('/^plan:t(\d+):sop:anniv$/', (string)($e['plan_key'] ?? ''), $m)) return false;
        $t = Db::one('SELECT primary_contact_id, start_date, created_at FROM trips WHERE id=?', [(int)$m[1]]); if (!$t || !$t['primary_contact_id']) return false;
        return (bool)Db::one("SELECT 1 FROM trips WHERE id<>? AND deleted_at IS NULL AND status NOT IN ('Cancelled') AND primary_contact_id=? AND (start_date>? OR created_at>?) LIMIT 1", [(int)$m[1], (int)$t['primary_contact_id'], (string)$t['start_date'], (string)$t['created_at']]); }

    /** Once, after the upgrade: Viking trips that still have unsent emails from the old RIVERS / OCEANS / EXPEDITIONS sets are scheduled again
     *  with this set (the old unsent emails are removed; sent ones stay in the history). 5 trips per run, so it never slows the site. */
    public static function migrateOnce(): void { if (Db::one("SELECT 1 FROM app_settings WHERE setting_key='sop_1161_done'") || !Db::hasColumn('emails', 'plan_key')) return;
        $last = (int)(Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='sop_1161_last'")['v'] ?? 0); $n = 0;
        $by = (int)(Db::one("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code='owner' AND u.is_active=1 ORDER BY u.id LIMIT 1")['id'] ?? 0);
        foreach (Db::all("SELECT DISTINCT e.trip_id id FROM emails e JOIN trips t ON t.id=e.trip_id AND t.deleted_at IS NULL AND t.status NOT IN ('Cancelled','Archived')
            WHERE e.trip_id>? AND e.plan_key LIKE 'plan:t%:r%' AND e.status IN ('draft','queued','failed') ORDER BY e.trip_id LIMIT 5", [$last]) as $r) {
            try { AutomationSchedule::planTrip((int)$r['id'], $by); } catch (\Throwable $x) { error_log('[LTI] Viking SOP move, trip ' . $r['id'] . ': ' . $x->getMessage()); }
            $last = (int)$r['id']; $n++; }
        if ($n === 0) Db::exec("INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('sop_1161_done', '1', UTC_TIMESTAMP())");
        else Db::exec("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('sop_1161_last', ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=UTC_TIMESTAMP()", [(string)$last]); }

    /** Viking trip: no other supplier on the booking. */
    public static function isViking(?array $b, string $supName, array $dj): bool { return $supName === '' || (bool)preg_match('/viking/i', $supName) || !empty($dj['bookingNumber']); }
}
