<?php
declare(strict_types=1);
namespace LTI;
/** 1.11.27: the rules that turn the agency's Tern cruise automations into a clean client email schedule.
 *  - every step has a kind (booking, ins1, fp14, pre124 …) taken from its automation title;
 *  - subjects are cleaned (no AUTOMATED, Task:, day 5, 24hr, "15." numbering) and the agreed subjects are used;
 *  - blanks are filled from the statement, the trip and the advisor; a line or sentence whose data LTI doesn't have is left out
 *    rather than sent with "[Hotel Name]" in it; the agent phone is never guessed;
 *  - weekend send and due dates move to the Friday before. */
final class ScheduleRules {
    const HANNAH_EMAIL = 'hannahv@luxurytravelinstitute.com';
    /** Agreed client subjects, by kind ({cruise} {fp} {decisionBy} are filled in). Kinds not listed keep their cleaned template subject. */
    const SUBJECTS = [
        'travelers' => 'Traveler Details & Passport Request',
        'ins1' => 'Travel insurance for your Viking voyage — decision by {decisionBy}',
        'insR' => 'Travel Insurance – First Reminder',
        'insF' => 'Travel Insurance – Final Reminder',
        'ins2' => 'Travel Insurance – Second Reminder',
        'ins3' => 'Last reminder - please secure your travel insurance',
        'fp14' => 'Two Weeks Left - Final Payment Due {fp} for {cruise}',
        'fp7' => 'One Week Left - Final Payment Due {fp}',
        'pre124' => '124-Day Pre-Departure Recap',
        'pre30' => '30-Day Check-In Recap',
        'pre14' => 'Two Weeks Out - Your Bon Voyage Package Is On Its Way',
        'pre7tips' => 'One Week to Go',
        'pre7recap' => '7-Day Confirmation Recap',
        'home' => 'Welcome Home & Feedback Survey',
        'nextvoyage' => 'Next Voyage Ideas',
    ];

    /** The kind of an automation step, from its title ("13. 14-Day Pre-Departure Packet - AUTOMATED …"). */
    public static function kind(string $title): string {
        $t = mb_strtolower(preg_replace('/^\s*\d+\.\s*/', '', $title));
        $rules = [
            'welcome' => '/hannah|welcome package/', 'thanks' => '/thank\s*you card|before trip anniversary/', 'anniv' => '/anniversary|one year/',
            'travelers' => '/traveler details|passport request/', 'ins1' => '/insurance.*(first|1st)|insurance.*24\s*hr/', 'ins2' => '/insurance.*(day\s*5|second|2nd)/',
            'ins3' => '/insurance.*(day\s*1[24]|last|final)/', 'fp30' => '/final payment\s*30/', 'fp14' => '/final payment\s*14/', 'fp7' => '/final payment\s*7/',
            'pre124' => '/124/', 'pre30' => '/30-?\s*day check|30-?\s*days? before/', 'address' => '/mailing address|address (check|confirmation)|21-?\s*days/',
            'pre14' => '/14-?\s*day pre-?departure|bon voyage package/', 'pre7tips' => '/travel tips|bon voyage &|one week to go/', 'pre7recap' => '/confirmation recap|everything confirmed/',
            'home' => '/welcome home|feedback survey/', 'nextvoyage' => '/next voyage/', 'booking' => '/booking confirmation|officially booked/'];
        foreach ($rules as $k => $re) if (preg_match($re, $t)) return $k;
        return 'other';
    }
    /** "AUTOMATED 14days before…", "Task:", "day 5", "24hr", "2nd reminder", "15." are working notes, never client subjects. */
    public static function cleanSubject(string $s): string {
        $s = preg_replace('/^\s*(?:re:\s*)?/i', '', $s); $s = preg_replace('/^\s*\d+\.\s*/', '', (string)$s); $s = preg_replace('/^\s*task:\s*/i', '', (string)$s);
        $s = preg_replace('/^\s*VIKING:\s*/i', '', (string)$s);
        $s = preg_replace('/\s*[-–—]?\s*AUTOMATED\b.*$/i', '', (string)$s);
        $s = preg_replace('/\s*[-–—,]?\s*\b(?:day\s*\d+|\d+\s*hrs?|(?:1st|2nd|3rd|first|second|third)\s+reminder)\b/i', '', (string)$s);
        $s = trim(preg_replace('/\s{2,}/', ' ', (string)$s), " \t-–—:,");
        return $s;
    }
    /** A Saturday or Sunday becomes the Friday before. Returns the same day for weekdays. */
    public static function friday(\DateTimeImmutable $d): \DateTimeImmutable { $w = (int)$d->format('N'); return $w === 6 ? $d->modify('-1 day') : ($w === 7 ? $d->modify('-2 days') : $d); }
    public static function fridayYmd(?string $ymd): ?string { if (!$ymd) return $ymd; return self::friday(new \DateTimeImmutable($ymd . ' 12:00:00'))->format('Y-m-d'); }
    public static function monday(\DateTimeImmutable $d): \DateTimeImmutable { $w = (int)$d->format('N'); return $w === 6 ? $d->modify('+2 days') : ($w === 7 ? $d->modify('+1 day') : $d); }
    public static function label(?string $ymd): ?string { return $ymd ? date('F j, Y', strtotime($ymd)) : null; }
    public static function phone(?string $p): ?string { $p = trim((string)$p); if ($p === '') return null; $d = preg_replace('/\D/', '', $p);
        if (strlen($d) === 11 && $d[0] === '1') $d = substr($d, 1); return strlen($d) === 10 ? '(' . substr($d, 0, 3) . ') ' . substr($d, 3, 3) . '-' . substr($d, 6) : $p; }

    /** The staff member who prepares welcome packages and thank-you cards (Hannah V), or null when she has no LTI login. */
    public static function hannah(): ?array {
        $em = mb_strtolower((string)(Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='automation_task_email'")['v'] ?? '')) ?: self::HANNAH_EMAIL;
        $u = Db::one('SELECT id, full_name, email FROM users WHERE LOWER(email)=? AND is_active=1 LIMIT 1', [$em]);
        return ['id' => $u ? (int)$u['id'] : null, 'name' => $u ? (string)$u['full_name'] : 'Hannah V', 'email' => $em];
    }

    /** The advisor for a booking's emails: the statement's advisor, then the booking agent, then the trip owner. Phone from their staff profile,
     *  else the advisor phone printed on the statement for that same advisor. Never another person's number. */
    public static function advisor(array $ids, ?string $statementPhone = null, ?int $statementAdvisorId = null): array {
        foreach ($ids as $id) { if (!$id) continue; $u = Db::one('SELECT id, full_name, email, phone FROM users WHERE id=?', [(int)$id]); if (!$u) continue;
            $ph = self::phone((string)$u['phone']); if (!$ph && $statementAdvisorId && (int)$u['id'] === $statementAdvisorId) $ph = self::phone($statementPhone);
            return ['id' => (int)$u['id'], 'name' => (string)$u['full_name'], 'email' => (string)$u['email'], 'phone' => $ph]; }
        return ['id' => null, 'name' => '', 'email' => '', 'phone' => null];
    }

    /** The values the emails are filled with, from one booking. $x: first, guests (names), cruise, ship, start, end, category, cabin, confirmation,
     *  balance, currency, embarkPort, disembarkPort, embarkDate, embarkTime, itinerary [[date,text,detail]], advisor [name, phone], agency. */
    /** 1.11.33 */
    public static function money($v, string $cur = 'USD'): ?string { return $v !== null && $v !== '' && is_numeric($v) ? ($cur === 'USD' ? '$' : $cur . ' ') . number_format((float)$v, 2) : null; }
    /** 1.11.33: shipboard credit lines (Viking promotion with its code, the agency's own credit, a new onboard booking credit). */
    /** 1.11.41: paid in full on the statement: balance 0 (or less), or payments at least the grand total. */
    public static function fullyPaid(array $x): bool {
        if (isset($x['balance']) && is_numeric($x['balance'])) return (float)$x['balance'] <= 0.005;
        return isset($x['total'], $x['paid']) && is_numeric($x['total']) && is_numeric($x['paid']) && (float)$x['total'] > 0 && (float)$x['paid'] >= (float)$x['total'] - 0.005; }
    public static function sbcLines(array $s, string $cur, string $agency): array { $o = [];
        if (!empty($s['viking']) && (float)$s['viking'] > 0) $o[] = self::money($s['viking'], $cur) . ' from Viking' . (!empty($s['vikingCode']) ? ' (promotion code ' . $s['vikingCode'] . ')' : '');
        if (!empty($s['lti']) && (float)$s['lti'] > 0) $o[] = self::money($s['lti'], $cur) . ' from ' . $agency;
        if (!empty($s['onboard']) && (float)$s['onboard'] > 0) $o[] = self::money($s['onboard'], $cur) . ' onboard booking credit';
        if (!empty($s['fcv']) && (float)$s['fcv'] > 0) $o[] = self::money($s['fcv'], $cur) . ' LTI FCV (Luxury Travel Institute Feature Cruise Venture)'; // 1.11.41
        return $o; }
    public static function data(array $x): array {
        $cur = (string)($x['currency'] ?? 'USD'); $bal = isset($x['balance']) && $x['balance'] !== null && $x['balance'] !== '' ? ($cur === 'USD' ? '$' : $cur . ' ') . number_format((float)$x['balance'], 2) : null;
        $ports = []; $flights = []; $hotel = null; $itHotels = [];
        foreach ((array)($x['itinerary'] ?? []) as $it) { $t = trim((string)($it['text'] ?? '')); if ($t === '') continue; $det = trim((string)($it['detail'] ?? ''));
            if (preg_match('/^(Depart|Arrive)\b/i', $t)) { $flights[] = $t . ($det !== '' ? ' (' . $det . ')' : ''); continue; }
            if (preg_match('/\bhotel\b/i', $t . ' ' . $det)) { $hn = (string)preg_replace('/^(Check[- ]in( at)?|Stay at|Overnight at)\s+/i', '', $t); $hotel = $hotel ?? ['name' => $hn, 'confirmation' => '', 'nights' => '']; $itHotels[] = ['name' => $hn, 'date' => (string)($it['date'] ?? '')]; continue; }
            if (preg_match('/^(Transfer|Sailing|Cruising|Scenic|At sea|Day at sea)\b/i', $t)) continue;
            $p = preg_replace('/^(Embark|Disembark)\s+In\s+/i', '', $t); $p = trim((string)preg_replace('/\s+on\s+.*$/i', '', (string)$p)); $p = trim((string)strtok((string)$p, ','));
            if ($p !== '' && mb_strlen($p) <= 40 && !in_array($p, $ports, true)) $ports[] = mb_convert_case(mb_strtolower($p), MB_CASE_TITLE); }
        foreach ((array)($x['addOns'] ?? []) as $ao) if (!$hotel && preg_match('/\bhotel\b/i', (string)$ao)) $hotel = ['name' => (string)$ao, 'confirmation' => '', 'nights' => ''];
        $ext = array_values(array_filter(array_map('strval', (array)($x['addOns'] ?? [])), function ($a) { return (bool)preg_match('/\bextension\b/i', $a); }));
        /* 1.11.49: every hotel or extension under Additional Items (and hotel nights in the itinerary), each marked before embarkation (pre),
           after disembarkation (post) or unclear: by its name ("Pre-Cruise", "Post-Cruise") or by its date against the ship dates */
        $emb = (string)($x['embarkDate'] ?? ''); $dis = (string)($x['disembarkDate'] ?? ''); $stays = []; $seen = [];
        $when = function (string $name, string $date) use ($emb, $dis, $itHotels) {
            if (preg_match('/\bpre[- ]?(cruise|tour|voyage)\b/i', $name)) return 'pre'; if (preg_match('/\bpost[- ]?(cruise|tour|voyage)\b/i', $name)) return 'post';
            if ($date === '') { $words = array_filter(preg_split('/[^a-z0-9]+/i', mb_strtolower($name)), function ($w) { return mb_strlen($w) > 2 && !in_array($w, ['hotel', 'hotels', 'stay', 'night', 'nights', 'the', 'and', 'extension', 'cruise', 'pre', 'post'], true) && !ctype_digit($w); });
                foreach ($itHotels as $h) { if ($h['date'] === '') continue; foreach ($words as $w) if (mb_stripos($h['name'], $w) !== false) { $date = $h['date']; break 2; } } }
            if ($date !== '' && $emb !== '' && $date < $emb) return 'pre'; if ($date !== '' && $dis !== '' && $date >= $dis) return 'post'; return ''; };
        /* 1.11.58: hotel names from the extension headings and their detail lines ("Pre-cruise hotel: Hotel Les Trois Rois, Basel (2 nights)"),
           not the heading ("Pre-Cruise Extension"); the day list's hotel lines add any hotel the Additional Items didn't name */
        $itLines = []; foreach ((array)($x['itinerary'] ?? []) as $it) { if (!empty($it['detail']) && is_string($it['detail'])) foreach (explode(' · ', $it['detail']) as $dp) $itLines[] = (preg_match('/\bpre[- ]?cruise\b/i', (string)($it['text'] ?? '')) ? 'Pre-Cruise Extension: ' : (preg_match('/\bpost[- ]?cruise\b/i', (string)($it['text'] ?? '')) ? 'Post-Cruise Extension: ' : '')) . $dp; }
        foreach (self::extHotels(array_merge((array)($x['addOns'] ?? []), $itLines)) as $eh) { $w = $eh['when'] !== '' ? $eh['when'] : $when($eh['hotel'], ''); $stays[] = ['name' => $eh['label'], 'when' => $w]; }
        if (!$stays) foreach ((array)($x['addOns'] ?? []) as $ao) { $ao = self::stayName((string)$ao); if ($ao === '' || !preg_match('/\b(hotel|extension|stay)\b/i', $ao) || preg_match('/^(pre|post)[- ]?(cruise|tour|voyage)\s+extension$/i', $ao)) continue; $stays[] = ['name' => $ao, 'when' => $when($ao, '')]; }
        if (!$stays) foreach ($itHotels as $h) { $hn = self::stayName($h['name']); if ($hn !== '') $stays[] = ['name' => $hn, 'when' => $when($hn, $h['date'])]; }
        $stays = self::uniqueStays($stays); /* 1.11.51: each hotel or extension once */
        if (!$ports) $ports = array_values(array_filter([(string)($x['embarkPort'] ?? ''), (string)($x['disembarkPort'] ?? '')]));
        $ship = preg_replace('/^Viking\s+/i', '', (string)($x['ship'] ?? ''));
        $ret = $x['end'] ?? null;
        return ['first' => (string)($x['first'] ?? ''), 'guests' => (string)($x['guests'] ?? ''), 'cruise' => (string)($x['cruise'] ?? ''), 'ship' => $ship,
            // 1.11.48: the voyage line uses the ship's embarkation and disembarkation dates; the trip dates (with flights and extensions) are a separate line
            'depart' => self::label(!empty($x['embarkDate']) ? $x['embarkDate'] : ($x['start'] ?? null)), 'return' => self::label(!empty($x['disembarkDate']) ? $x['disembarkDate'] : $ret),
            'tripDepart' => self::label($x['start'] ?? null), 'tripReturn' => self::label(!empty($x['tripEnd']) ? $x['tripEnd'] : $ret), 'category' => !empty($x['category']) ? ucwords(strtolower((string)$x['category']), " -") : null,
            'cabin' => (string)($x['cabin'] ?? ''), 'confirmation' => (string)($x['confirmation'] ?? ''), 'balance' => $bal, 'destination' => (string)($x['cruise'] ?? ''),
            'month' => !empty($x['start']) ? date('F', strtotime($x['start'])) : null, 'phone' => $x['advisor']['phone'] ?? null, 'advisorName' => (string)($x['advisor']['name'] ?? ''),
            'agency' => (string)($x['agency'] ?? 'Luxury Travel Institute'), 'embarkPort' => !empty($x['embarkPort']) ? mb_convert_case(mb_strtolower((string)$x['embarkPort']), MB_CASE_TITLE) : null,
            'embarkDate' => self::label($x['embarkDate'] ?? ($x['start'] ?? null)), 'embarkTime' => (string)($x['embarkTime'] ?? ''), 'hotel' => $hotel, 'stays' => $stays, 'extensions' => $stays ? [] : $ext, 'flights' => $flights ? implode('; ', $flights) : null,
            'ports' => $ports, 'tripMate' => ($x['tripMate'] ?? null) === 'bought' ? 'bought' : (($x['tripMate'] ?? null) === 'declined' ? 'declined' : null),
            'grandTotal' => self::money($x['total'] ?? null, $cur), 'achPct' => is_numeric($x['achPct'] ?? null) && (float)$x['achPct'] > 0 ? (float)$x['achPct'] : null,
            'achAmount' => empty($x['achTaken']) && is_numeric($x['achPct'] ?? null) && (float)$x['achPct'] > 0 && isset($x['total']) && is_numeric($x['total']) ? self::money(round((float)$x['total'] * (1 - (float)$x['achPct'] / 100), 2), $cur) : null,
            'achBalance' => empty($x['achTaken']) && is_numeric($x['achPct'] ?? null) && (float)$x['achPct'] > 0 && isset($x['total'], $x['paid']) && is_numeric($x['total']) && is_numeric($x['paid']) ? self::money(round((float)$x['total'] * (1 - (float)$x['achPct'] / 100) - (float)$x['paid'], 2), $cur) : null,
            'fullyPaid' => self::fullyPaid($x), // 1.11.41: the statement shows nothing left to pay
            'sbc' => self::sbcLines((array)($x['sbc'] ?? []), $cur, (string)($x['agency'] ?? 'Luxury Travel Institute')), 'afterHours' => self::phone((string)(Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='agency_after_hours_phone'")['v'] ?? '')), 'passportBy' => $ret ? date('F j, Y', strtotime($ret . ' +6 months')) : null];
    }

    /* ---------------------------------------------------------------- bodies */
    const SIGNOFF = '/^\s*(Sincerely|Warmly|Warm regards|Warm wishes|Kind regards|Best regards|Best|Cheers),?\s*$/i';
    /** Placeholders: anything in square brackets, or "(Title Case Words)" such as "(First Name)", "(Time Option 1)". */
    public static function hasBlank(string $s): bool {
        if (preg_match('/\((?:[a-z]+ ){0,2}(?:guidance|details|list|insert|add|describe|summary|routing|numbers|information|info|suggestions|recommendations)\b[^:()]{0,20}:[^()]{3,160}\)|\([A-Z][a-z]+(?:,\s*[a-z][a-z ]+){2,6}\)|\((?:local|destination|the local) currency\)/u', $s)) return true; /* 1.11.53: a writing note left in a template, e.g. "(packing guidance: layers, weather range, dress code notes)" */
        return (bool)preg_match('/\[|\((?:\d+\s*days? after[^)]*|specific [^)]*|[A-Z][\w#\/+&\'’-]*(?:\s+(?:[A-Z0-9][\w#\/+&\'’-]*|#))*)\)/u', $s); }
    /** "Pre-cruise hotel: …", "Post-cruise hotel: …", "Hotels and extensions: …" (timing not clear). */
    /** 1.11.53: a trip with another supplier (not Viking): the supplier's short name ("Azamara Club Cruises" -> "Azamara"). */
    public static function supplierShort(string $n): string { $n = trim((string)preg_replace('/\s+(?:Club\s+)?(?:Cruises?|Cruise\s+Lines?|Lines?|Voyages|Expeditions)\s*$/i', '', trim($n))); return $n; }
    /** Sentences that only make sense for Viking (Viking's own promotions, app, phone line, Air+, TripMate, MyViking) are removed and
     *  "Viking" becomes the trip's supplier, so a non-Viking trip never gets Viking text. */
    public static function neutral(string $t, string $sup): string {
        $sup = trim($sup) !== '' ? trim($sup) : 'cruise line';
        $mark = '/Viking\s*24\/7|Bon Voyage Promotion|Onboard Booking Promotion|Viking Air\+|Air\+|Master Viking|MyViking|My Viking Journey|Viking Voyager|Voyager app|TripMate|vikingcruises|vikingrivercruises|Explorer Society|Viking Rep\b|1-877-668-4546|luggage tags, sent to us directly by Viking|guest statement and the|terms and conditions are attached|Please look them over and let me know if anything needs a correction/i';
        $t = self::dropSentences($t, function ($x) use ($mark) { return (bool)preg_match($mark, $x); });
        $t = (string)preg_replace('/\bVIKING:\s*/', '', $t);
        $t = (string)preg_replace('/\byour Viking ship\b/i', 'your ship', $t);
        $t = (string)preg_replace('/\bViking\b/u', $sup, $t);
        return self::dedupeSup($t, $sup); }
    /** 1.11.57: a booking that is not a cruise (safari, tour, hotel): cruise words become trip words. Case is kept ("Voyage" -> "Trip"). */
    public static function landWords(string $t): string {
        /* 1.11.58: whole phrases first (so they read naturally), then single words */
        $map = [
            '/\bBon Voyage Package\b/i' => 'Welcome Package', '/\bHappy Travels Package\b/i' => 'Welcome Package', '/\bWelcome Aboard package\b/i' => 'Welcome package', '/\bWelcome Aboard\b/' => 'Welcome',
            /* 1.11.59 */ '/\bcurrency and tipping guide for your ports\b/i' => 'currency and tipping guide for your destinations', '/\bBefore Your Package Ships\b/' => 'Before Your Package Is Sent', '/\bpackage ships\b/i' => 'package is sent',
            '/\bhaving your ports in order\b/i' => 'having your plans in order', '/\bspecific port\b/i' => 'specific place', '/\byour ports\b/i' => 'your destinations', '/\b(embarkation|departure) port\b/i' => 'starting point', '/\bin port\b/i' => 'at each stop',
            '/\bPreferred first name for onboard use\b/i' => 'Preferred first name to use during the trip', '/\bfor onboard use\b/i' => 'to use during the trip',
            '/\bdeparture logistics and port maps?\b/i' => 'departure logistics and maps', '/\bport maps?\b/i' => 'maps', '/\bin order by port\b/i' => 'in order by day', '/\bby port\b/i' => 'by day',
            '/\bOnce aboard, check the daily program for talks and onboard events\b/i' => 'Once you arrive, check the daily program with your guide', '/\bOnce aboard\b/' => 'Once you arrive', '/\bonce aboard\b/' => 'once you arrive', '/\bonboard events\b/i' => 'activities',
            '/\bcards for onboard, some local currency for ashore\b/i' => 'cards for most purchases, some local currency for tips and markets', '/\bfor onboard\b/i' => 'for most purchases', '/\bfor ashore\b/i' => 'for tips and markets',
            '/\bPorts? of call\b/' => 'Places you visit', '/\bports? of call\b/' => 'places you visit', '/\bBefore You Sail\b/' => 'Before You Go', '/\bbefore you sail\b/' => 'before you go',
            '/\bBON VOYAGE\b/' => 'HAPPY TRAVELS', '/\bBon Voyage\b/' => 'Happy Travels', '/\bBon voyage\b/' => 'Happy travels', '/\bbon voyage\b/' => 'happy travels',
            '/\bNext Voyage Ideas\b/' => 'Next Trip Ideas', '/\bshore excursions?\b/i' => 'excursions', '/\bstaterooms?\b/i' => 'room', '/\bcabins?\b/i' => 'room', '/\bdisembarkation\b/i' => 'return', '/\bembarkation\b/i' => 'departure',
            '/\bDisembark\b/' => 'Finish', '/\bdisembark\b/' => 'finish', '/\bEmbark\b/' => 'Start', '/\bembark\b/' => 'start',
            '/\btruly special sailing\b/i' => 'a truly special trip', '/\bset sail\b/i' => 'set off', '/\bsailing\b/i' => 'trip', '/\bsail\b/i' => 'travel',
            '/\bOnboard\b/' => 'During the trip', '/\bonboard\b/' => 'during the trip', '/\bAboard\b/' => 'On the trip', '/\baboard\b/' => 'on the trip', '/\bashore\b/i' => 'out and about',
            '/\bthe ship\b/' => 'the trip', '/\bThe ship\b/' => 'The trip', '/\bships\b/' => 'trips', '/\bship\b/' => 'trip', '/\bShip\b/' => 'Trip',
            '/\bvoyages\b/' => 'trips', '/\bVoyages\b/' => 'Trips', '/\bvoyage\b/' => 'trip', '/\bVoyage\b/' => 'Trip', '/\bVOYAGE\b/' => 'TRIP',
            '/\bcruises\b/' => 'trips', '/\bcruise\b/' => 'trip', '/\bCruise\b/' => 'Trip',
            '/\bports\b/' => 'stops', '/\bport\b/' => 'stop', '/\bPorts\b(?!\s+[A-Z])/' => 'Stops', '/\bPort\b(?!\s+[A-Z])/' => 'Stop']; /* 1.11.59: any port left ("Port Elizabeth" stays a place name) */
        foreach ($map as $re => $to) $t = (string)preg_replace($re, $to, $t);
        return $t; }
    /** 1.11.58: a trip whose main booking is not a cruise (safari, tour, hotel): its emails use trip words. */
    public static function isLandTrip(int $tripId): bool { $b = Db::one("SELECT b.booking_type, b.supplier_id, b.details_json, s.name sname FROM bookings b LEFT JOIN suppliers s ON s.id=b.supplier_id WHERE b.trip_id=? AND b.status<>'cancelled' ORDER BY (b.booking_type='cruise') DESC, b.id DESC LIMIT 1", [$tripId]);
        if (!$b) return false; $dj = json_decode((string)($b['details_json'] ?? ''), true) ?: []; $sup = (string)($b['sname'] ?? '');
        return $sup !== '' && !preg_match('/viking/i', $sup) && empty($dj['bookingNumber']) && (string)$b['booking_type'] !== 'cruise' && !preg_match('/cruise|voyage|river|ocean|yacht|expedition ship/i', $sup); }
    /** 1.11.58: the greeting names every traveller: "Test Anna and Test Maria", "Anna, Maria and Tom". */
    public static function greet(array $firsts): string { $f = array_values(array_unique(array_filter(array_map(function ($x) { return trim((string)$x); }, $firsts), 'strlen')));
        if (count($f) <= 1) return $f[0] ?? ''; $last = array_pop($f); return implode(', ', $f) . ' and ' . $last; }
    public static function ideasLabel(bool $land): string { return $land ? self::landWords(self::IDEAS_LABEL) : self::IDEAS_LABEL; }
    /** "Your Azamara Azamara Greek Isles" -> "Your Azamara Greek Isles" (run again once the fields are filled in). */
    public static function dedupeSup(string $t, string $sup): string { $sup = trim($sup); if ($sup === '') return $t; $q = preg_quote($sup, '/');
        $t = (string)preg_replace('/\b' . $q . '\s+(?=' . $q . '\b)/iu', '', $t);
        /* "Keep these numbers …:" with no phone number left under it (the Viking line was taken out) */
        if (preg_match('/^.*Keep these numbers[^\n]*\n+(?![^\n]*\d{3}[\s.)-]*\d{3}[\s.-]*\d{4})/mi', $t)) $t = (string)preg_replace('/^[^\n]*Keep these numbers[^\n]*\n+/mi', '', $t);
        return $t; }
    /** Removes the sentences for which $drop() is true; a bullet or "Label: …" line that matches goes whole; empty paragraphs go. */
    public static function dropSentences(string $t, callable $drop): string { $out = [];
        foreach (explode("\n", $t) as $line) { if (trim($line) === '' ) { $out[] = $line; continue; }
            if (preg_match('/^\s*(?:[•*\-]|\d+\.|[A-Z][^:.!?]{0,40}:)\s/u', $line)) { if (!$drop($line)) $out[] = $line; continue; }
            $parts = preg_split('/(?<=[.!?])\s+(?=[A-Z“"(])/u', $line); $keep = array_values(array_filter($parts, function ($x) use ($drop) { return !$drop($x); }));
            if ($keep) $out[] = implode(' ', $keep); }
        return trim((string)preg_replace("/\n{3,}/", "\n\n", implode("\n", $out))); }
    /** 1.11.53: the sentences (or bullet lines) using a field this trip has no value for, e.g. the ship name on a non-Viking booking entered by hand. */
    public static function pruneMissing(string $t, array $vars): string {
        return self::dropSentences($t, function ($x) use ($vars) { if (!preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/', $x, $m)) return false;
            foreach ($m[1] as $k) { $k = \LTI\Template::ALIASES[$k] ?? $k; if (!isset($vars[$k]) || $vars[$k] === '' || $vars[$k] === null) return true; } return false; }); }
    /** 1.11.51: a hotel name without an itinerary date or "Disembark In Paris - " in front, or "(2 nights)" stuck to it twice. */
    /** 1.11.58: hotel stays from the statement's Additional Items, in reading order. A heading ("Pre-Cruise Extension", "Post-Cruise Extension")
     *  is paired with the detail line under it ("2 Nights Basel - Hotel Les Trois Rois"); a detail line from the day list ("Hotel Les Trois Rois - 2 Nights")
     *  works too. Returns [['when' => pre|post|'', 'hotel', 'city', 'nights', 'label' => 'Hotel Les Trois Rois, Basel (2 nights)']]. Headings alone are dropped. */
    public static function extHotels(array $items): array {
        $isHead = function ($t) { return (bool)preg_match('/^\s*(pre|post)[- ]?(cruise|tour|voyage)\s+(extension|hotel|stay)s?\s*:?\s*$/i', $t); };
        $whenOf = function ($t) { return preg_match('/\bpre[- ]?(cruise|tour|voyage)\b/i', $t) ? 'pre' : (preg_match('/\bpost[- ]?(cruise|tour|voyage)\b/i', $t) ? 'post' : ''); };
        $out = []; $pending = []; // headings waiting for their detail line
        foreach ($items as $raw) { $t = trim(preg_replace('/\s+/u', ' ', (string)$raw)); if ($t === '') continue;
            if ($isHead($t)) { $pending[] = $whenOf($t); continue; }
            $w0 = $whenOf($t); $t = trim((string)preg_replace('/^\s*(pre|post)[- ]?(cruise|tour|voyage)\s+(extension|hotel|stay)s?\s*[:\-–]\s*/i', '', $t));
            $h = self::parseStay($t); if (!$h) continue;
            $h['when'] = $w0 !== '' ? $w0 : ($pending ? array_shift($pending) : ''); $out[] = $h; }
        // the same hotel once (from the Additional Items and from the day list)
        $u = []; foreach ($out as $h) { $k = mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', $h['hotel'])); if (isset($u[$k])) { if ($u[$k]['when'] === '') $u[$k]['when'] = $h['when']; if (!$u[$k]['nights']) $u[$k]['nights'] = $h['nights']; if ($u[$k]['city'] === '') $u[$k]['city'] = $h['city']; continue; } $u[$k] = $h; }
        return array_values(array_map(function ($h) { $h['label'] = self::stayLabel($h); return $h; }, $u)); }
    /** "2 Nights Basel - Hotel Les Trois Rois" / "Hotel Les Trois Rois - 2 Nights" / "Hotel Okura Amsterdam (2 nights)" -> hotel, city, nights. Null when it names no hotel. */
    public static function parseStay(string $t): ?array { $t = trim($t, " \t•-–:"); if ($t === '') return null;
        if (preg_match('/^(\d{1,2})\s+Nights?\s+(?:in\s+)?(.+?)\s+[-–]\s+(.+)$/iu', $t, $m)) return ['hotel' => trim($m[3]), 'city' => trim($m[2]), 'nights' => (int)$m[1]];
        if (preg_match('/^(.+?)\s+[-–]\s+(\d{1,2})\s+Nights?$/iu', $t, $m)) return ['hotel' => trim($m[1]), 'city' => '', 'nights' => (int)$m[2]];
        if (preg_match('/^(.+?)\s*\((\d{1,2})\s+nights?\)$/iu', $t, $m)) return ['hotel' => trim($m[1]), 'city' => '', 'nights' => (int)$m[2]];
        if (preg_match('/\b(hotel|inn|resort|lodge|suites?|palace|okura|hilton|marriott|sofitel|ritz|kempinski|intercontinental|hyatt|sheraton)\b/i', $t) && !preg_match('/\bextension\b/i', $t)) return ['hotel' => $t, 'city' => '', 'nights' => 0];
        return null; }
    public static function stayLabel(array $h): string { $city = trim((string)$h['city']); $hotel = trim((string)$h['hotel']);
        $s = $hotel . ($city !== '' && mb_stripos($hotel, $city) === false ? ', ' . $city : '');
        return $s . (!empty($h['nights']) ? ' (' . (int)$h['nights'] . ' night' . ((int)$h['nights'] === 1 ? '' : 's') . ')' : ''); }
    public static function stayName(string $n): string { $n = trim(preg_replace('/\s+/u', ' ', $n));
        $n = (string)preg_replace('/^(?:(?:MON|TUE|WED|THU|FRI|SAT|SUN)[A-Z]*,?\s+)?(?:[A-Z]{3,9}\.?\s+\d{1,2},?\s+\d{4}|\d{4}-\d{2}-\d{2}|\d{1,2}\/\d{1,2}\/\d{2,4})\s*[-–:]?\s*/i', '', $n);
        $n = (string)preg_replace('/^(?:(?:Embark|Disembark|Arrive|Depart)\s+(?:In|At)\s+[^-–:]+?\s*[-–:]\s+|Check[- ]in(?: at)?\s+|Stay at\s+|Overnight at\s+)/i', '', $n);
        return trim($n, " \t-–:•"); }
    /** Compare names ignoring case, punctuation and "(3 nights)". */
    public static function stayKey(string $n): string { return mb_strtolower((string)preg_replace('/[^a-z0-9]+/i', '', (string)preg_replace('/\(\s*\d+\s*nights?\s*\)/i', '', self::stayName($n)))); }
    /** Each hotel or extension once (the same name, or one name inside the other); a known before/after timing wins over an unclear one. */
    public static function uniqueStays(array $stays): array { $out = [];
        foreach ($stays as $s0) { $n = (string)($s0['name'] ?? ''); $k = self::stayKey($n); if ($k === '') continue; $w = (string)($s0['when'] ?? ''); $dup = false;
            foreach ($out as $i => $o) { $ok = self::stayKey($o['name']); if ($ok === $k || (mb_strlen($k) >= 8 && mb_strlen($ok) >= 8 && (mb_strpos($ok, $k) !== false || mb_strpos($k, $ok) !== false))) {
                    if ($out[$i]['when'] === '' && $w !== '') $out[$i]['when'] = $w; $dup = true; break; } }
            if (!$dup) $out[] = ['name' => $n, 'when' => $w]; }
        return $out; }
    public static function stayLines(array $stays): array { $stays = self::uniqueStays($stays); $g = ['pre' => [], 'post' => [], '' => []]; foreach ($stays as $s0) $g[$s0['when'] ?? ''][] = $s0['name'];
        $out = []; foreach (['pre' => 'Pre-cruise hotel', 'post' => 'Post-cruise hotel', '' => 'Hotels and extensions'] as $k => $lab) if ($g[$k]) $out[] = $lab . ': ' . implode('; ', $g[$k]); return $out; }
    private static function ph(string $name): string { return '[\[(]\s*' . $name . '\s*[\])]'; }

    /** Fills a template body for one client. $d: first, cruise, ship, depart, return, category, cabin, confirmation, fp, balance, destination, month,
     *  phone, advisorName, agency, embarkPort, embarkDate, embarkTime, hotel ['name','confirmation','nights'] | null, flights, ports[], decisionBy,
     *  passportBy, daysUntil. Returns [body, flags] — flags: phone (the advisor phone was needed but is missing). */
    public static function fillBody(string $kind, string $body, array $d): array {
        $flags = []; $t = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $body);
        $t = (string)preg_replace('/^Subject:.*\n+/i', '', $t);
        // working notes left in a template ("15. 7-Day Confirmation Recap - AUTOMATED…" and the text under it)
        $t = (string)preg_replace('/\n\s*\d{1,2}\.\s+[^\n]*(AUTOMATED|days? (before|after)|PROMPT)[\s\S]*$/i', '', $t);
        if ($kind === 'pre7recap') $t = (string)preg_replace('/\n\s*15\.\s[\s\S]*$/', '', $t);
        $t = (string)preg_replace('/^.*(AI TERN|\*\*PROMPT|PROMPT:).*\n?/mi', '', $t);
        $v = function ($k) use ($d) { $x = $d[$k] ?? null; return ($x === null || $x === '' || $x === []) ? null : $x; };
        $sub = function (string $re, $val) use (&$t) { if ($val === null) return; $t = (string)preg_replace('/' . $re . '/iu', str_replace(['\\', '$'], ['\\\\', '\\$'], (string)$val), $t); };
        if ($kind === 'pre7tips') $t = self::tips($t, $d);
        if ($kind === 'pre14' && !$v('hotel')) $t = (string)preg_replace('/^.*power converter.*\n?/mi', '', $t);
        // lines that only make sense with data LTI may not have
        $hotel = $v('hotel');
        if (!empty($d['stays'])) { $lines = self::stayLines($d['stays']); $first = true; /* 1.11.51: the first hotel line of the template becomes the list; any other Pre/Post-cruise hotel or "Hotels and extensions" line goes, so nothing is listed twice */
            $t = (string)preg_replace_callback('/^(\W*)(?:Pre-?cruise hotels?|Post-?cruise hotels?|Hotels and extensions):.*(?:\n|$)/mi', function ($m) use ($lines, &$first) { if (!$first) return ''; $first = false; $nl = substr($m[0], -1) === "\n" ? "\n" : ''; return implode("\n", array_map(function ($l) use ($m) { return $m[1] . $l; }, $lines)) . $nl; }, $t); $hotel = null; }
        if ($hotel) { $t = (string)preg_replace_callback('/^(.*Pre-?cruise hotel:).*$/mi', function ($m) use ($hotel) { return $m[1] . ' ' . implode(', ', array_filter([$hotel['name'] ?? '', !empty($hotel['confirmation']) ? 'confirmation ' . $hotel['confirmation'] : '', !empty($hotel['nights']) ? $hotel['nights'] . ' night' . ((int)$hotel['nights'] === 1 ? '' : 's') : ''])); }, $t); }
        if ($kind === 'pre124' && $v('extensions')) { $add = implode("\n", array_map(function ($x) { return '• Extension: ' . $x; }, $d['extensions']));
            $t = preg_match('/^.*Pre-?cruise hotel:.*$/mi', $t) ? (string)preg_replace('/^(.*Pre-?cruise hotel:.*)$/mi', "$1\n" . str_replace('$', '\\$', $add), $t, 1) : (string)preg_replace('/^(.*Stateroom:.*)$/mi', "$1\n" . str_replace('$', '\\$', $add), $t, 1); }
        if ($v('flights')) $t = (string)preg_replace_callback('/^(.*\bFlights:).*$/mi', function ($m) use ($d) { return $m[1] . ' ' . $d['flights']; }, $t);
        $t = self::fillLine($t, $d);
        $t = str_ireplace('Stateroom Stateroom #', 'Stateroom #', $t);
        $t = (string)preg_replace('/([a-z,])[ \t]*\n(?:[ \t]*\n)?[ \t]*(?=[a-z])/', '$1 ', $t); // a sentence broken over two lines (or paragraphs) in the template
        if ($v('phone') === null && preg_match('/' . self::ph('Phone') . '/i', $t)) $flags['phone'] = true;
        // anything still blank: a bullet or "Label: [x]" line goes; otherwise only the sentence with the blank goes
        $out = [];
        foreach (explode("\n", $t) as $line) {
            if (!self::hasBlank($line)) { $out[] = $line; continue; }
            if (preg_match('/^\s*(?:[-•*·]|\d+[.)])/u', $line) || preg_match('/^\s*[A-Z][^.!?:]{0,60}:\s/u', $line) || preg_match('/\[(ADVISOR|One or two|specific detail|Tip\s*\d)/i', $line) || preg_match('/I still remember you telling me/i', $line)) continue;
            $sent = preg_split('/(?<=[.!?])\s+(?=[A-Z"“])/u', $line); $keep = array_filter($sent, function ($s) { return !self::hasBlank($s); });
            $l = trim(implode(' ', $keep)); if ($l !== '') $out[] = $l; }
        $t = implode("\n", $out);
        $t = (string)preg_replace('/^(\s*(?:Dear|Hi|Hello))\s*,/mi', '$1 ' . ($v('first') ?? 'there') . ',', $t);
        $t = self::sign($t, $d, $flags);
        $t = trim((string)preg_replace("/\n{3,}/", "\n\n", (string)preg_replace('/[ \t]+$/m', '', $t)));
        return [$t, $flags];
    }
    /** Fills the blanks LTI has data for, in brackets or parentheses; leaves the others for fillBody to remove. */
    /** Collapse a doubled currency sign ("$$7,346.00" from a template that adds its own $). */
    public static function money1(string $t): string { return (string)preg_replace('/\$\s*\$+/', '$', $t); }
    public static function fillLine(string $t, array $d): string {
        $v = function ($k) use ($d) { $x = $d[$k] ?? null; return ($x === null || $x === '' || $x === []) ? null : $x; };
        $sub = function (string $re, $val) use (&$t) { if ($val === null) return; $t = (string)preg_replace('/' . $re . '/iu', str_replace(['\\', '$'], ['\\\\', '\\$'], (string)$val), $t); };
        $t = (string)preg_replace('/\s*·\s*' . self::ph('After-hours emergency line') . '/iu', $v('afterHours') !== null ? ' · after hours ' . str_replace('$', '\\$', (string)$d['afterHours']) : '', $t);
        // contextual blanks first ("Cabin [Number] · Confirmation [Number]" needs two different values)
        $sub('Cabin\s+' . self::ph('Number'), $v('cabin') !== null ? 'Cabin ' . $d['cabin'] : null);
        $sub('Confirmation\s+' . self::ph('Number'), $v('confirmation') !== null ? 'Confirmation ' . $d['confirmation'] : null);
        if ($v('confirmation') !== null) $t = (string)preg_replace('/(confirmation (?:number|#):?)\s*' . self::ph('(?:Number|Confirmation Number)') . '/iu', '$1 ' . str_replace('$', '\\$', (string)$d['confirmation']), $t);
        $sub('\$\s*' . self::ph('Balance Amount'), $v('balance'));
        $sub('(Balance due:)\s*' . self::ph('Amount'), $v('balance') !== null ? 'Balance due: ' . $d['balance'] : null);
        if ($v('daysUntil') !== null && (int)$d['daysUntil'] > 0) $sub(self::ph('Number') . '\s+days until\s+' . self::ph('Destination'), $d['daysUntil'] . ' days until your ' . ($v('cruise') ?? 'voyage'));
        $sub('(closes)\s+' . self::ph('Date'), $v('decisionBy') !== null ? 'closes ' . $d['decisionBy'] : null);
        $sub('(valid beyond)\s+' . self::ph('Date'), $v('passportBy') !== null ? 'valid beyond ' . $d['passportBy'] : null);
        if ($v('embarkPort') !== null) { $emb = 'Embarkation: ' . $d['embarkPort'] . ($v('embarkDate') ? ', ' . $d['embarkDate'] : '') . ($v('embarkTime') ? ', check-in from ' . $d['embarkTime'] : '');
            $t = (string)preg_replace('/Embarkation:\s*' . self::ph('Port') . '(?:,\s*' . self::ph('Date') . ')?(?:,\s*check-in from\s*' . self::ph('Time') . ')?/iu', str_replace('$', '\\$', $emb), $t); }
        // simple names, in brackets or parentheses
        $ports = array_values(array_filter((array)($d['ports'] ?? [])));
        $map = ['First Name' => $v('first'), 'Itinerary Name' => $v('cruise'), 'Trip Name' => $v('cruise'), 'Ship(?: Name)?' => $v('ship'), 'Departure Date' => $v('depart'), 'Return Date' => $v('return'),
            'Category Name' => $v('category'), 'Cabin Number' => $v('cabin'), 'Confirmation Number' => $v('confirmation'), 'Final Payment(?: Due)? Date' => $v('fp'), 'Due Date' => $v('fp'),
            'Balance Amount' => $v('balance'), 'Amount' => $v('balance'), 'Destination' => $v('destination'), 'Month' => $v('month'), 'Phone' => $v('phone'),
            'Embarkation City' => $v('embarkPort'), 'Port' => $ports ? $ports[0] : $v('embarkPort'), '\d+\s*days after booked status' => $v('decisionBy'),
            'specific port or excursion' => $ports ? $ports[intdiv(count($ports), 2)] : null];
        foreach ($map as $k => $val) $sub(self::ph($k), $val);
        return $t;
    }
    /** Ends the email at the sign-off and adds the advisor's name, the agency and the advisor's phone. */
    private static function sign(string $t, array $d, array &$flags): string {
        $lines = explode("\n", rtrim($t)); $at = null; foreach ($lines as $i => $l) if (preg_match(self::SIGNOFF, $l)) $at = $i;
        if ($at === null) { $lines[] = ''; $lines[] = 'Sincerely,'; $at = count($lines) - 1; }
        $lines = array_slice($lines, 0, $at + 1);
        if (!empty($d['advisorName'])) $lines[] = (string)$d['advisorName'];
        $lines[] = (string)($d['agency'] ?? 'Luxury Travel Institute');
        if (!empty($d['phone'])) $lines[] = (string)$d['phone']; else $flags['phone'] = true;
        return implode("\n", $lines);
    }
    /** "One Week to Go": the advisor-written tip lines are replaced by practical tips that hold for every Viking sailing. */
    private static function tips(string $t, array $d): string {
        $port = $d['embarkPort'] ?? ''; $tips = [
            '• Check the ' . ($port !== '' ? $port . ' ' : '') . 'forecast a day or two before you leave and keep a light layer in your carry-on for the first day.',
            '• Plan to reach the ship early in the check-in window. Your stateroom may not be ready right away, but you can leave your bags, have lunch and settle in.',
            '• Download the Viking Voyager app before you leave home. It has your daily program, excursion times and the deck plans.',
            '• Keep your passport, medications and a change of clothes in your carry-on, in case a checked bag arrives late.'];
        $done = false; $out = [];
        foreach (explode("\n", $t) as $l) { if (preg_match('/\[Tip\s*\d/i', $l)) { if (!$done) { foreach ($tips as $x) $out[] = $x; $done = true; } continue; } $out[] = $l; }
        return implode("\n", $out);
    }
    /** "Travel insurance reminder", the day after booking (no Tern template for it). */
    public static function insuranceReminder(array $d): string {
        return 'Dear ' . ($d['first'] ?? 'there') . ",\n\nA quick reminder about travel insurance for your Viking " . ($d['cruise'] ?? 'voyage') . '.'
            . (!empty($d['decisionBy']) ? ' To keep the pre-existing condition waiver available, the policy needs to be in place by ' . $d['decisionBy'] . '.' : '')
            . "\n\nJust reply to this email with a yes or a no thank you, and I will take care of the rest.\n\nSincerely,";
    }
    /** "You're Officially Booked": written fresh from this booking (the Tern template was typed out for one client and must never be reused). */
    public static function bookingConfirmation(array $d): string {
        $ship = !empty($d['ship']) ? 'Viking ' . $d['ship'] : ''; $cruise = (string)($d['cruise'] ?? 'Viking voyage'); /* 1.11.53: no "aboard the your Viking ship" when the ship is not known */
        $L = [];
        $L[] = 'Voyage: ' . $cruise . ($ship !== '' ? ' aboard the ' . $ship : '') . (!empty($d['depart']) ? ', ' . $d['depart'] . (!empty($d['return']) ? ' – ' . $d['return'] : '') : '');
        if (!empty($d['tripDepart']) && ($d['tripDepart'] !== ($d['depart'] ?? null) || ($d['tripReturn'] ?? null) !== ($d['return'] ?? null))) $L[] = 'Trip dates (with flights and extensions): ' . $d['tripDepart'] . (!empty($d['tripReturn']) ? ' – ' . $d['tripReturn'] : '');
        if (!empty($d['category']) || !empty($d['cabin'])) $L[] = 'Stateroom: ' . trim(($d['category'] ?? '') . (!empty($d['cabin']) ? ($d['category'] ? ', ' : '') . 'Stateroom ' . $d['cabin'] : ''));
        if (!empty($d['confirmation'])) $L[] = 'Viking confirmation number: ' . $d['confirmation'];
        if (!empty($d['embarkPort'])) $L[] = 'Embarkation: ' . $d['embarkPort'] . (!empty($d['embarkDate']) ? ', ' . $d['embarkDate'] : '');
        if (!empty($d['stays'])) foreach (self::stayLines($d['stays']) as $sl) $L[] = $sl; elseif (!empty($d['hotel']['name'])) $L[] = 'Pre-cruise hotel: ' . $d['hotel']['name'];
        foreach ((array)($d['extensions'] ?? []) as $x) if ($x !== '') $L[] = 'Extension: ' . $x;
        if (!empty($d['grandTotal'])) $L[] = 'Grand total: ' . $d['grandTotal'];
        foreach ((array)($d['sbc'] ?? []) as $x) $L[] = 'Shipboard credit: ' . $x;
        if (($d['tripMate'] ?? null) === 'bought') $L[] = 'Travel protection: Viking TripMate';
        $D = [];
        if (!empty($d['decisionBy']) && ($d['tripMate'] ?? null) !== 'bought') $D[] = 'Travel insurance: please let me know your decision by ' . $d['decisionBy'] . ' so the pre-existing condition coverage stays available.';
        if (!empty($d['fullyPaid'])) $D[] = 'Final payment: paid in full. Thank you!'; // 1.11.41
        elseif (!empty($d['fp'])) $D[] = 'Final payment: ' . (!empty($d['balance']) ? $d['balance'] . ' ' : '') . 'due ' . $d['fp'] . '.';
        if (empty($d['fullyPaid']) && !empty($d['achAmount'])) $D[] = 'Paying by eCheck/ACH: ' . rtrim(rtrim(number_format((float)$d['achPct'], 2), '0'), '.') . '% off the grand total, so the grand total is ' . $d['achAmount'] . (!empty($d['achBalance']) ? ' and the balance due is ' . $d['achBalance'] : '') . '.';
        return 'Dear ' . ($d['first'] ?? 'there') . ",\n\nWonderful news — you are officially booked on the " . $cruise . ($ship !== '' ? ' aboard the ' . $ship : '') . (!empty($d['depart']) ? ', departing ' . $d['depart'] : '') . "! I am thrilled to have secured this voyage for you."
            . "\n\nHere is a summary of your booking:\n• " . implode("\n• ", $L)
            . ($D ? "\n\nYour important dates:\n• " . implode("\n• ", $D) : '')
            . "\n\nYour guest statement and the Viking terms and conditions are attached for your records. Please look them over and let me know if anything needs a correction."
            . "\n\nWatch your doorstep over the next few weeks: your Welcome Aboard package is on its way, with your booking summary, a packing checklist, your travel insurance details and my contact information."
            . "\n\nI will be in touch about 124 days before departure to go over everything together. In the meantime, if you have any questions at all, just reply to this email or give me a call.\n\nSincerely,";
    }
    /** "Travel Insurance – Final Reminder", 10 days after booking (between the second and the last reminder). */
    public static function insuranceFinal(array $d): string {
        return 'Dear ' . ($d['first'] ?? 'there') . ",\n\nThis is my final reminder about travel insurance for your Viking " . ($d['cruise'] ?? 'voyage') . '.'
            . (!empty($d['decisionBy']) ? ' To keep the pre-existing condition coverage available, the policy has to be in place by ' . $d['decisionBy'] . ', which is only a few days away.' : '')
            . "\n\nIf you would like me to arrange it, or if you have decided to travel without it, just reply to this email and let me know.\n\nSincerely,";
    }
    const IDEAS = '§IDEAS§';
    const IDEAS_LABEL = '[Next Voyage Ideas: your advisor adds the voyages here (pick them on the trip)]'; // 1.11.48: what people see instead of the token
    /** "Next Voyage Ideas": the advisor picks Library itineraries; they replace the §IDEAS§ line before the email can go. */
    public static function nextVoyage(array $d): string {
        return 'Dear ' . ($d['first'] ?? 'there') . ",\n\nWelcome home again. I hope you are settling back in and still smiling about your " . (preg_match('/^[^,]{2,60},\s*[A-Z][\w .\'-]{1,40}$/u', (string)($d['cruise'] ?? '')) ? 'trip to ' . $d['cruise'] : ($d['cruise'] ?? 'voyage')) . ".\n\n"
            . "While it is all still fresh, here are a few voyages I think you would enjoy next:\n\n" . self::IDEAS . "\n\n"
            . "If one of them catches your eye, just reply to this email and I will check dates, staterooms and current offers for you. No commitment involved.\n\nSincerely,";
    }
    /** Plain-text blocks for picked Library itineraries: photo line (![alt](url)), name and length, dates, short description, link. */
    public static function ideaBlocks(array $ideas): string {
        $out = [];
        foreach ($ideas as $x) { $b = [];
            if (count((array)($x['photos'] ?? [])) >= 2) $b[] = '![' . str_replace([']', '['], '', (string)$x['title']) . ']' . implode('', array_map(function ($u) { return '(' . $u . ')'; }, array_slice((array)$x['photos'], 0, 3))); // 1.11.33: 3 photos side by side
            elseif (!empty($x['photo'])) $b[] = '![' . str_replace([']', '['], '', (string)$x['title']) . '](' . $x['photo'] . ')';
            $b[] = '### ' . $x['title'] . (!empty($x['days']) ? ' · ' . $x['days'] . ' days' : '');
            if (!empty($x['dates'])) $b[] = 'Dates: ' . $x['dates'];
            if (!empty($x['description'])) $b[] = $x['description'];
            if (!empty($x['link'])) $b[] = 'See the full itinerary: ' . $x['link'];
            $out[] = implode("\n", $b); }
        return implode("\n\n", $out);
    }
    /** Task descriptions without the Tern AI prompt instructions. */
    public static function cleanTask(string $s): string {
        $s = (string)preg_replace('/^\s*(Urgent|Email notification):[^;]*;\s*/mi', '', $s); $s = (string)preg_replace('/(Urgent|Email notification):\s*(yes|no);?\s*/i', '', $s);
        $s = (string)preg_replace('/^\s*Description:\s*/i', '', trim($s));
        $s = (string)preg_replace('/\s*(PROMPT\s*AI\s*TERN|\*\*PROMPT|AI TERN|PROMPT:)[\s\S]*$/i', '', $s);
        return trim((string)preg_replace('/\s{2,}/', ' ', $s));
    }
}
