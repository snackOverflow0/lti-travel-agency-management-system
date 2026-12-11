<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Audit, Auth, AutomationSchedule, Db, Events, Http, HttpError, ImportRepair, Mailer, ScheduleRules, Template, Validate, VikingSop};
/** Viking guest statement (agency or client copy) and guest information form → contacts, trip, booking (PNR), itinerary and the
 *  automation email schedule. The PDF is read in the browser (pdf.js); this controller receives the fields it found.
 *  POST /statements/preview  shows what will be created or updated (nothing is saved)
 *  POST /statements/import   saves it; with choices.schedule the emails and tasks of the chosen automation folder are scheduled.
 *  A revised statement for the same booking number updates the booking, itinerary and unsent emails instead of duplicating them. */
final class StatementController {
    const SUPPLIER = ['RIVERS' => 'Viking River Cruises', 'OCEANS' => 'Viking Ocean Cruises', 'EXPEDITIONS' => 'Viking Expeditions'];
    const ISO3 = ['USA' => 'US', 'CAN' => 'CA', 'GBR' => 'GB', 'AUS' => 'AU', 'NZL' => 'NZ', 'IRL' => 'IE', 'DEU' => 'DE', 'FRA' => 'FR', 'MEX' => 'MX', 'PHL' => 'PH', 'NLD' => 'NL', 'CHE' => 'CH', 'ITA' => 'IT', 'ESP' => 'ES'];

    /* ------------------------------------------------------------ input */
    private static function s($v, int $max = 190): string { return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($v ?? ''))), 0, $max); }
    private static function d($v): ?string { $v = (string)($v ?? ''); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null; }
    private static function n($v): ?float { return is_numeric($v) ? round((float)$v, 2) : null; }
    private static function guest(array $g): array { $o = [];
        foreach (['title' => 20, 'first' => 100, 'middle' => 100, 'last' => 100, 'gender' => 20, 'address' => 190, 'city' => 100, 'state' => 60, 'zip' => 20, 'country' => 3, 'phone' => 30, 'mobile' => 30, 'email' => 190, 'passportCountry' => 3] as $k => $m) $o[$k] = self::s($g[$k] ?? '', $m);
        $o['email'] = filter_var($o['email'], FILTER_VALIDATE_EMAIL) ? mb_strtolower($o['email']) : ''; $o['passportExpiry'] = self::d($g['passportExpiry'] ?? null); $o['birthDate'] = self::d($g['birthDate'] ?? null);
        foreach (['cruiseFare', 'cruiseTotal', 'airTotal', 'total', 'commission', 'taxes'] as $k) $o[$k] = self::n($g[$k] ?? null);
        $o['rates'] = []; foreach ((array)($g['rates'] ?? []) as $rk => $rv) if (is_string($rk) && is_numeric($rv)) $o['rates'][mb_substr($rk, 0, 20)] = round((float)$rv, 2);
        $o['emailSeen'] = $o['email'] === '' ? self::s($g['email'] ?? '', 190) : ''; // 1.11.17: e.g. "andy@luxurytravelinstitu" (cut off on the form): shown, never saved
        $e = is_array($g['emergency'] ?? null) ? $g['emergency'] : null; $o['emergency'] = $e && self::s($e['name'] ?? '') !== '' ? ['name' => self::s($e['name'], 120), 'relationship' => self::s($e['relationship'] ?? '', 40), 'phone' => self::s($e['phone'] ?? '', 30)] : null;
        $o['gifComplete'] = isset($g['gifComplete']) ? (bool)$g['gifComplete'] : null; return $o; }
    /** One booking from up to 4 documents (statement and/or guest information form, same booking number). */
    private static function merge(array $docs, array $edits = []): array {
        $all = array_values(array_filter(array_slice($docs, 0, 6), function ($x) { return is_array($x) && in_array($x['type'] ?? '', ['statement', 'gif', 'prepurchased', 'invoice'], true); }));
        $pp = null; $inv = null; foreach ($all as $x) { if ($x['type'] === 'prepurchased' && !$pp) $pp = $x; if ($x['type'] === 'invoice' && !$inv) $inv = $x; }
        $docs = array_values(array_filter($all, function ($x) { return in_array($x['type'], ['statement', 'gif'], true); }));
        if (!$docs && $pp) { $n = preg_replace('/\D/', '', (string)($pp['bookingNumber'] ?? '')); // 1.11.45: a Pre-Purchased Items PDF on its own updates the credits of a booking already in LTI
            throw new HttpError(422, self::existingBooking($n) ? 'Booking ' . $n . ' is already in LTI. The shipboard credits page on its own updates its credits: use "Update credits".' : 'Booking ' . $n . ' is not in LTI yet. Import its guest statement first.'); }
        if (!$docs) throw new HttpError(422, 'Upload a Viking guest statement or guest information form (PDF)');
        if ($pp) $docs[] = $pp; // its booking number must match
        $nums = array_unique(array_filter(array_map(function ($x) { return preg_replace('/\D/', '', (string)($x['bookingNumber'] ?? '')); }, $docs)));
        if (!$nums) throw new HttpError(422, 'The booking number could not be read from the document');
        if (count($nums) > 1) throw new HttpError(422, 'These documents are for different bookings (' . implode(', ', $nums) . '). Import one booking at a time.');
        $docs = array_values(array_filter($docs, function ($x) { return $x['type'] !== 'prepurchased'; }));
        /* 1.11.61a: the agency copy wins when both copies are uploaded. The guest copy carries no commission column, so taking
           whichever statement came first silently dropped the statement's commission and its 15 % rate, and the booking fell back
           to the supplier's default rate. */
        $st = null; $gif = null; foreach ($docs as $x) { if ($x['type'] === 'statement' && (!$st || (($x['copy'] ?? '') === 'agency' && ($st['copy'] ?? '') !== 'agency'))) $st = $x; if ($x['type'] === 'gif' && !$gif) $gif = $x; }
        $src = $st ?: $gif; $m = ['bookingNumber' => reset($nums), 'docTypes' => array_values(array_unique(array_column($docs, 'type')))];
        foreach (['ship' => 80, 'cruiseId' => 40, 'cruiseName' => 190, 'embarkPort' => 120, 'disembarkPort' => 120, 'category' => 120, 'stateroom' => 20, 'status' => 40, 'currency' => 3, 'to' => 190, 'attention' => 120, 'copy' => 10, 'embarkTime' => 20, 'attentionPhone' => 30] as $k => $max)
            $m[$k] = self::s($src[$k] ?? ($gif[$k] ?? ''), $max);
        foreach (['embarkDate', 'disembarkDate', 'bookingDate', 'finalPaymentDate', 'issueDate'] as $k) $m[$k] = self::d($src[$k] ?? ($gif[$k] ?? null));
        foreach (['deposit', 'total', 'paid', 'balance', 'commission', 'taxes'] as $k) $m[$k] = self::n($st[$k] ?? null);
        // 1.11.17: what the reader could not read (missing) or doubts (uncertain), and where the statement and the guest form disagree
        $m['attentionEmail'] = self::s($st['attentionEmail'] ?? '', 190); $m['joined'] = !empty($st['joined']) || !empty($gif['joined']);
        $m['commissionRates'] = []; foreach ((array)($st['commissionRates'] ?? []) as $rk => $rv) if (is_string($rk) && is_numeric($rv)) $m['commissionRates'][mb_substr($rk, 0, 20)] = round((float)$rv, 2);
        $flags = function ($x) { return array_values(array_filter(array_map('strval', is_array($x) ? $x : []), function ($k) { return (bool)preg_match('/^[a-zA-Z]{2,30}$/', $k); })); };
        $m['uncertain'] = array_values(array_unique(array_merge($flags($st['uncertain'] ?? null), $flags($gif['uncertain'] ?? null)))); $m['conflicts'] = [];
        if ($st && $gif) foreach (['embarkDate' => 'Sail date', 'ship' => 'Ship', 'stateroom' => 'Stateroom', 'cruiseName' => 'Cruise name'] as $ck => $cl) { $a = trim((string)($st[$ck] ?? '')); $b = trim((string)($gif[$ck] ?? ''));
            if ($a !== '' && $b !== '' && self::norm($a) !== self::norm($b)) { $m['conflicts'][] = ['field' => $ck, 'label' => $cl, 'statement' => $a, 'form' => $b]; $m['uncertain'][] = $ck; } }
        $m['nights'] = (int)($st['nights'] ?? 0) ?: null; $m['guestCount'] = (int)($st['guestCount'] ?? 0) ?: null; $m['currency'] = preg_match('/^[A-Z]{3}$/', $m['currency']) ? $m['currency'] : 'USD';
        $m['addOns'] = array_values(array_slice(array_filter(array_map(function ($x) { return self::s(is_string($x) ? $x : '', 80); }, (array)($st['addOns'] ?? []))), 0, 6)); // 1.11.27
        /* 1.11.58: the day list and the Additional Items from every statement uploaded (agency + guest copy), so the hotel nights before and after the
           cruise are kept whichever copies are imported: before, only the first statement's day list counted (guest copy: Jun 14 – 21; agency: Jun 12 – 23) */
        $m['itinerary'] = []; $seenIt = [];
        foreach ($docs as $sx) { if (($sx['type'] ?? '') !== 'statement') continue;
            foreach (array_slice((array)($sx['addOns'] ?? []), 0, 8) as $ao) { $ao = self::s(is_string($ao) ? $ao : '', 80); if ($ao !== '' && !in_array($ao, $m['addOns'], true) && count($m['addOns']) < 10) $m['addOns'][] = $ao; }
            foreach (array_slice((array)($sx['itinerary'] ?? []), 0, 120) as $it) { if (!is_array($it) || !self::d($it['date'] ?? null) || self::s($it['text'] ?? '') === '') continue;
                $k = $it['date'] . '|' . self::norm((string)$it['text']); $det = self::s($it['detail'] ?? '', 190);
                if (isset($seenIt[$k])) { if ($det !== '' && $m['itinerary'][$seenIt[$k]]['detail'] === '') $m['itinerary'][$seenIt[$k]]['detail'] = $det; continue; }
                $seenIt[$k] = count($m['itinerary']); $m['itinerary'][] = ['date' => $it['date'], 'text' => self::s($it['text'], 190), 'detail' => $det]; } }
        usort($m['itinerary'], function ($a, $b) { return strcmp($a['date'], $b['date']); });
        // Guests: names, fares from the statement; contact details from the guest information form (matched by first + last name).
        $gs = array_map([self::class, 'guest'], array_slice((array)($st['guests'] ?? []), 0, 12)); $gg = array_map([self::class, 'guest'], array_slice((array)($gif['guests'] ?? []), 0, 12));
        if (!$gs) $gs = $gg; else foreach ($gs as &$g) foreach ($gg as $h) if (mb_strtolower($h['first'] . '|' . $h['last']) === mb_strtolower($g['first'] . '|' . $g['last'])) { foreach ($h as $k => $v) if ($v !== '' && $v !== null && ($g[$k] === '' || $g[$k] === null)) $g[$k] = $v; } unset($g);
        $m['guests'] = array_values(array_filter($gs, function ($g) { return $g['first'] !== '' || $g['last'] !== ''; }));
        if (!$m['guests']) throw new HttpError(422, 'No guest names were found in the document');
        foreach (['ship', 'cruiseName', 'stateroom', 'category', 'status', 'embarkPort', 'disembarkPort'] as $k) if (isset($edits[$k])) $m[$k] = self::s($edits[$k]);
        foreach (['embarkDate', 'disembarkDate', 'finalPaymentDate'] as $k) if (array_key_exists($k, $edits)) $m[$k] = self::d($edits[$k]);
        foreach (['total', 'paid', 'deposit', 'commission', 'taxes'] as $k) if (array_key_exists($k, $edits)) $m[$k] = self::n($edits[$k]);
        if ($m['total'] !== null && $m['paid'] !== null) $m['balance'] = round($m['total'] - $m['paid'], 2);
        $dates = array_column($m['itinerary'], 'date'); sort($dates);
        $m['start'] = $dates ? $dates[0] : $m['embarkDate']; $m['end'] = $dates ? end($dates) : ($m['disembarkDate'] ?: ($m['embarkDate'] && $m['nights'] ? date('Y-m-d', strtotime($m['embarkDate'] . ' +' . $m['nights'] . ' days')) : null));
        $m['folder'] = in_array($edits['folder'] ?? '', AutomationSchedule::FOLDERS, true) ? $edits['folder'] : self::cruiseType($m['ship'], $m['cruiseName']);
        // 1.11.15: commission. From the statement when it shows one; otherwise from the supplier's commission rate on the cruise fare
        // (after discounts, without air), so the booking and the 50/50 advisor split fill in. An amount typed on the review screen wins.
        $m['commissionSource'] = $m['commission'] !== null ? (array_key_exists('commission', $edits) ? 'entered' : 'statement') : 'none'; $m['commissionRate'] = null;
        $m['commissionBase'] = round(array_sum(array_map(function ($g) { return (float)($g['cruiseTotal'] ?? $g['cruiseFare'] ?? 0); }, $m['guests'])), 2);
        if ($m['commission'] === null) { $sup = Db::one('SELECT commission_rate FROM suppliers WHERE name=?', [self::SUPPLIER[$m['folder'] ?: 'RIVERS'] ?? 'Viking River Cruises']);
            /* 1.11.53: Viking pays 18% on the cruise fare (after discounts), 5% on air and 12% on add-ons such as extensions (the rates printed on the
               agency statement win, then the supplier's cruise rate). Before, a statement without a commission line (guest copy) gave $0 unless a
               supplier rate was set, and air / add-ons were never counted. */
            $rt = (array)($m['commissionRates'] ?? []); $rc = isset($rt['cruise']) ? (float)$rt['cruise'] : ($sup && (float)$sup['commission_rate'] > 0 ? (float)$sup['commission_rate'] : 18.0); $ra = isset($rt['air']) ? (float)$rt['air'] : 5.0; $rx = isset($rt['add-ons']) ? (float)$rt['add-ons'] : 12.0;
            $cAmt = 0.0; $parts = [0.0, 0.0, 0.0];
            foreach ($m['guests'] as $g) { $cr = (float)($g['cruiseTotal'] ?? $g['cruiseFare'] ?? 0); $air = (float)($g['airTotal'] ?? 0); $tot = (float)($g['total'] ?? 0); $add = $tot > 0 && $cr > 0 ? max(0.0, round($tot - $cr - $air - (float)($g['taxes'] ?? 0), 2)) : 0.0;
                $parts[0] += $cr; $parts[1] += $air; $parts[2] += $add; $cAmt += $cr * $rc / 100 + $air * $ra / 100 + $add * $rx / 100; }
            if ($cAmt > 0) { $m['commissionRate'] = $rc; $m['commission'] = round($cAmt, 2); $m['commissionSource'] = 'rates'; $m['commissionParts'] = ['cruise' => round($parts[0], 2), 'air' => round($parts[1], 2), 'addOns' => round($parts[2], 2), 'rates' => ['cruise' => $rc, 'air' => $ra, 'add-ons' => $rx]]; } }
        $m['advisorSharePct'] = (float)SettingsController::advisorSharePct(); $m['advisorShareDefault'] = $m['advisorSharePct'];
        // 1.11.27: the advisor and the advisor's share can be changed on the review screen
        if (isset($edits['advisorSharePct']) && is_numeric($edits['advisorSharePct'])) $m['advisorSharePct'] = max(0.0, min(100.0, round((float)$edits['advisorSharePct'], 2)));
        $adv = self::advisorFor($m['attention'], $m['attentionEmail']); $m['advisorFromStatement'] = $adv ? (int)$adv['id'] : null;
        if (!empty($edits['advisorId']) && ($pick = Db::one('SELECT u.id, u.full_name, u.email FROM users u WHERE u.id=? AND u.is_active=1', [(int)$edits['advisorId']]))) $adv = $pick;
        $m['advisorId'] = $adv ? (int)$adv['id'] : null; $m['advisorName'] = $adv ? $adv['full_name'] : null;
        // 1.11.33: Viking travel protection (TripMate), eCheck/ACH discount, shipboard credits, grand total, emails to every traveller
        // 1.11.45: every field of "Protection, discounts and credits" from the PDFs (statement, Pre-Purchased Items, Viking invoice) or the LTI rules, with its source
        $tm = $st['tripMate'] ?? null; $m['tripMateRead'] = in_array($tm, ['bought', 'declined'], true) ? $tm : null;
        [$cv, $csrc, $cdet] = \LTI\Credits::fromDocs($st, $pp, $inv, $edits, ['folder' => $m['folder'], 'guests' => count($m['guests']), 'fare' => $m['total'], 'cruise' => $m['cruiseName'], 'sail' => $m['embarkDate']]);
        $m['tripMate'] = $cv['tripMate']; $m['achPct'] = $cv['achPct']; $m['creditSrc'] = $csrc; $m['credits'] = $cdet;
        // 1.11.42: Viking already took the eCheck/ACH discount off the statement's Total ("E-Check Discount $(233.92)"). The % is still shown,
        // but the grand total is never discounted a second time. When only the amount is printed, the % is the discount over the Gross Total.
        $m['achDiscount'] = self::n($st['achDiscount'] ?? null); $m['grossTotal'] = self::n($st['grossTotal'] ?? null); $m['achTaken'] = $m['achDiscount'] !== null && $m['achDiscount'] > 0;
        if ($m['achTaken'] && !$m['achPct'] && !array_key_exists('achPct', $edits) && $m['grossTotal']) { $m['achPct'] = round($m['achDiscount'] / $m['grossTotal'] * 100, 1); $m['creditSrc']['achPct'] = ($st['copy'] ?? '') === 'agency' ? 'agency statement' : 'guest statement'; }
        // the eCheck/ACH discount comes off the grand total; what is left to pay by eCheck/ACH is that less the payments made
        $m['achAmount'] = !$m['achTaken'] && $m['achPct'] && $m['total'] !== null ? round($m['total'] * (1 - $m['achPct'] / 100), 2) : null;
        $m['achBalance'] = $m['achAmount'] !== null && $m['paid'] !== null ? round($m['achAmount'] - $m['paid'], 2) : null;
        $m['sbc'] = ['viking' => $cv['sbcViking'], 'silver' => $cv['sbcSilver'], 'vikingCode' => (string)$cv['sbcCode'], 'lti' => $cv['sbcLti'], 'onboard' => $cv['sbcOnboard'], 'fcv' => $cv['sbcFcv']];
        $m['sbcFcvRead'] = ($csrc['sbcFcv'] ?? '') !== '' && !in_array($csrc['sbcFcv'], ['LTI rule', 'Typed here', \LTI\Credits::NOT_FOUND], true);
        $m['emailAll'] = !array_key_exists('emailAll', $edits) || !empty($edits['emailAll']);
        $m['skipKeys'] = array_values(array_filter(array_map('strval', (array)($edits['skipKeys'] ?? [])), function ($k) { return (bool)preg_match('/^(?:r\d+|sop):[\w-]+$/', $k); }));
        if (!$m['embarkDate']) throw new HttpError(422, 'The sail date could not be read from the document');
        $m['hasStatement'] = in_array('statement', $m['docTypes'], true);
        $m['uncertain'] = array_values(array_diff(array_unique($m['uncertain']), array_keys($edits)));
        $keys = $m['hasStatement'] ? ['ship', 'cruiseName', 'embarkDate', 'disembarkDate', 'stateroom', 'category', 'deposit', 'finalPaymentDate', 'total', 'paid'] : ['ship', 'cruiseName', 'embarkDate', 'stateroom'];
        if ($m['hasStatement'] && $m['copy'] === 'agency') $keys[] = 'commission';
        $m['missing'] = array_values(array_filter($keys, function ($k) use ($m) { return !isset($m[$k]) || $m[$k] === '' || $m[$k] === null; }));
        return $m; }
    /** 1.11.17: the advisor named on the statement ("Attention"): the active staff member with that exact name, else with that email,
     *  else the only one whose full name appears in it as whole words ("Test Andy Bailey" is Andy Bailey). */
    public static function advisorFor(string $name, string $email = ''): ?array {
        $q = 'SELECT u.id, u.full_name, u.email FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.is_staff=1'; $name = trim($name); $email = mb_strtolower(trim($email));
        if ($name !== '' && ($a = Db::one($q . ' AND LOWER(u.full_name)=? LIMIT 1', [mb_strtolower($name)]))) return $a;
        if ($email !== '' && ($a = Db::one($q . ' AND LOWER(u.email)=? LIMIT 1', [$email]))) return $a;
        if ($name === '') return null; $low = ' ' . self::norm($name) . ' ';
        $hits = array_values(array_filter(Db::all($q), function ($u) use ($low) { $n = self::norm((string)$u['full_name']); return $n !== '' && strpos($n, ' ') !== false && strpos($low, ' ' . $n . ' ') !== false; }));
        return count($hits) === 1 ? $hits[0] : null; }
    /** Same rule as the browser reader: expedition ships, ocean ships, everything else is a river longship. */
    public static function cruiseType(string $ship, string $name): string { $s = mb_strtolower(preg_replace('/^viking\s+/i', '', trim($ship))); $n = mb_strtolower($name);
        if (preg_match('/octantis|polaris/', $s) || preg_match('/expedition|antarctic|arctic|great lakes|galapagos|kimberley/', $n)) return 'EXPEDITIONS';
        if (in_array($s, ['star', 'sea', 'sky', 'sun', 'orion', 'jupiter', 'venus', 'mars', 'neptune', 'saturn', 'vesta', 'sagittarius', 'capricorn', 'libra', 'aquarius'], true)) return 'OCEANS';
        return $s !== '' || preg_match('/river|rhine|danube|seine|douro|elbe|mekong|nile|mississippi|getaway/', $n) ? 'RIVERS' : 'OCEANS'; }

    /* ------------------------------------------------------------ matching */
    private static function contactFor(array $g): ?array {
        // 1.11.23: a different middle name means a different person ("Test John Carter" is not "Test Mary Carter")
        $mid = mb_strtolower(trim((string)($g['middle'] ?? ''))); $mw = Db::hasColumn('contacts', 'middle_name') && $mid !== '' ? " AND (COALESCE(TRIM(middle_name),'')='' OR LOWER(TRIM(middle_name))=?)" : '';
        $c = Db::one('SELECT id, first_name, last_name, email FROM contacts WHERE deleted_at IS NULL AND LOWER(TRIM(first_name))=? AND LOWER(TRIM(COALESCE(last_name,\'\')))=?' . $mw . ' ORDER BY (email=?) DESC, id LIMIT 1', array_merge([mb_strtolower($g['first']), mb_strtolower($g['last'])], $mw ? [$mid] : [], [$g['email']]));
        if (!$c && $g['email'] !== '') $c = Db::one('SELECT id, first_name, last_name, email FROM contacts WHERE deleted_at IS NULL AND email=? AND LOWER(TRIM(first_name))=? ORDER BY id LIMIT 1', [$g['email'], mb_strtolower($g['first'])]);
        return $c ?: null; }
    /** 1.11.16: guests the owner chose to leave out of this booking on an earlier import (lower-case "first last"). */
    private static function skippedFor(string $num): array { if (!Db::hasColumn('bookings', 'details_json')) return [];
        $r = Db::one("SELECT details_json FROM bookings WHERE confirmation_number=? ORDER BY (status='cancelled'), id LIMIT 1", [$num]); $d = $r && $r['details_json'] ? (json_decode((string)$r['details_json'], true) ?: []) : [];
        return array_values(array_filter(array_map('strval', (array)($d['skippedGuests'] ?? [])))); }
    /** Drop the guests marked "Don't add" (-2), or left out on an earlier import and not picked now; renumber the remaining choices. */
    public static function keepGuests(array $m, array $ch, array $skipBefore): array {
        $pick0 = []; foreach ((array)($ch['guests'] ?? []) as $x) if (isset($x['index'])) $pick0[(int)$x['index']] = (int)($x['contactId'] ?? -1);
        $keep = []; $newPick = []; $skipped = [];
        foreach ($m['guests'] as $i => $g) { $p = $pick0[$i] ?? -1; if ($p === -1 && in_array(self::gkey($g), $skipBefore, true)) $p = -2;
            if ($p === -2) { $skipped[] = self::gkey($g); continue; } $newPick[] = ['index' => count($keep), 'contactId' => $p]; $keep[] = $g; }
        if (!$keep && $skipBefore) return self::keepGuests($m, $ch, []); // 1.11.41: guests left out on an earlier import come back rather than leaving nobody
        if (!$keep) throw new HttpError(422, 'Keep at least one guest on the booking');
        $m['guests'] = $keep; $ch['guests'] = $newPick; $m['skippedGuests'] = array_values(array_unique($skipped)); return [$m, $ch]; }
    /** A person with this name was deleted from LTI on purpose (and nobody with the name is left): don't re-create them by default. */
    private static function wasDeleted(array $g): bool { return !self::contactFor($g) && (bool)Db::one("SELECT id FROM contacts WHERE deleted_at IS NOT NULL AND LOWER(TRIM(first_name))=? AND LOWER(TRIM(COALESCE(last_name,'')))=? LIMIT 1", [mb_strtolower($g['first']), mb_strtolower($g['last'])]); }
    private static function fullName(array $g): string { return trim((string)preg_replace('/\s+/u', ' ', $g['title'] . ' ' . $g['first'] . ' ' . self::midShown($g) . ' ' . $g['last'])); }
    /** 1.11.58: the middle name once ("Mr Test Anna Testrosa", not "Mr Test Anna Anna Testrosa" when it is already part of the first name). */
    private static function midShown(array $g): string { $mid = trim((string)($g['middle'] ?? '')); if ($mid === '') return ''; return preg_match('/(^|\s)' . preg_quote($mid, '/') . '$/iu', trim((string)$g['first'])) ? '' : $mid; }
    private static function gkey(array $g): string { return mb_strtolower(trim($g['first'] . ' ' . $g['last'])); }
    private static function existingBooking(string $num): ?array { return Db::one("SELECT b.id, b.trip_id, b.reference FROM bookings b WHERE b.confirmation_number=? ORDER BY (b.status='cancelled'), b.id LIMIT 1", [$num]) ?: null; }
    /** 1.11.47: archived or cancelled trips of this booking (or with the same cruise and dates), offered under "Archived (reopen)", never as the default. */
    private static function archivedTrips(array $m, ?array $bk): array { $ids = []; if ($bk && $bk['trip_id']) $ids[] = (int)$bk['trip_id'];
        $out = []; foreach (Db::all("SELECT id, name, start_date, end_date, status FROM trips WHERE deleted_at IS NULL AND status IN ('Archived','Cancelled') AND (id IN (" . ($ids ? implode(',', $ids) : '0') . ") OR (source_key=?)) ORDER BY id DESC LIMIT 5", ['viking:' . $m['bookingNumber']]) as $t)
            $out[] = ['id' => (int)$t['id'], 'name' => $t['name'], 'start' => $t['start_date'], 'end' => $t['end_date'], 'status' => $t['status']];
        return $out; }
    private static function tripFor(array $m, ?array $bk, ?int $contactId): ?array {
        if ($bk && $bk['trip_id'] && ($t = Db::one("SELECT id, name, start_date, end_date, created_at, status FROM trips WHERE id=? AND deleted_at IS NULL AND status NOT IN ('Archived','Cancelled')", [$bk['trip_id']]))) return $t; // 1.11.47
        $a = date('Y-m-d', strtotime($m['start'] . ' -3 days')); $b = date('Y-m-d', strtotime($m['start'] . ' +3 days'));
        if ($contactId && ($t = Db::one('SELECT t.id, t.name, t.start_date, t.end_date, t.created_at, t.status FROM trips t WHERE t.deleted_at IS NULL AND t.status NOT IN (\'Archived\',\'Cancelled\') AND t.start_date BETWEEN ? AND ? AND (t.primary_contact_id=? OR EXISTS (SELECT 1 FROM trip_travelers tt WHERE tt.trip_id=t.id AND tt.contact_id=?)) ORDER BY t.id LIMIT 1', [$a, $b, $contactId, $contactId]))) return $t;
        if ($m['cruiseName'] !== '' && ($t = Db::one('SELECT id, name, start_date, end_date, created_at, status FROM trips WHERE deleted_at IS NULL AND status NOT IN (\'Archived\',\'Cancelled\') AND start_date BETWEEN ? AND ? AND name LIKE ? ORDER BY id LIMIT 1', [$a, $b, '%' . str_replace(['%', '_'], ['\%', '\_'], $m['cruiseName']) . '%']))) return $t;
        return null; }
    /** 1.11.46: an import onto a booking already in LTI: the protection, discount and credit fields that will change (old → new), shown before Confirm. */
    private static function changesFor(?array $bk, array $m): array { if (!$bk || !Db::hasColumn('bookings', 'details_json')) return [];
        $r = Db::one('SELECT details_json FROM bookings WHERE id=?', [(int)$bk['id']]); $old = BookingController::extras(['details_json' => (string)($r['details_json'] ?? '')]); $sb = (array)($m['sbc'] ?? []);
        $new = ['tripMate' => $m['tripMate'] ?? null, 'achPct' => $m['achPct'] ?? null, 'sbcViking' => $sb['viking'] ?? null, 'sbcSilver' => $sb['silver'] ?? null, 'sbcCode' => (string)($sb['vikingCode'] ?? ''), 'sbcLti' => $sb['lti'] ?? null, 'sbcOnboard' => $sb['onboard'] ?? null, 'sbcFcv' => $sb['fcv'] ?? null];
        $lab = ['tripMate' => 'Viking travel protection (TripMate)', 'achPct' => 'eCheck/ACH discount (%)', 'sbcViking' => 'Viking shipboard credit', 'sbcSilver' => 'Silver beverage package and gratuities', 'sbcCode' => 'Viking promotion code', 'sbcLti' => 'LTI shipboard credit', 'sbcOnboard' => 'New onboard booking credit', 'sbcFcv' => 'LTI FCV'];
        $norm = function ($v) { return $v === null || $v === '' ? '' : (is_numeric($v) ? (string)round((float)$v, 2) : (string)$v); }; $out = [];
        foreach ($lab as $k => $l) if ($norm($old[$k] ?? null) !== $norm($new[$k])) $out[] = ['field' => $k, 'label' => $l, 'old' => $old[$k] ?? null, 'new' => $new[$k], 'source' => $m['creditSrc'][$k] ?? null];
        return $out; }
    private static function details(array $m): array { return ['source' => 'Viking statement', 'bookingNumber' => $m['bookingNumber'], 'ship' => $m['ship'], 'cruiseId' => $m['cruiseId'], 'cruiseName' => $m['cruiseName'], 'category' => $m['category'], 'stateroom' => $m['stateroom'],
        'embarkDate' => $m['embarkDate'], 'embarkPort' => $m['embarkPort'], 'embarkTime' => $m['embarkTime'], 'disembarkDate' => $m['disembarkDate'], 'disembarkPort' => $m['disembarkPort'], 'nights' => $m['nights'], 'bookingDate' => $m['bookingDate'],
        'deposit' => $m['deposit'], 'finalPaymentDate' => $m['finalPaymentDate'], 'total' => $m['total'], 'paid' => $m['paid'], 'balance' => $m['balance'], 'commission' => $m['commission'], 'issueDate' => $m['issueDate'], 'statementAt' => gmdate('Y-m-d H:i:s'), 'copy' => $m['copy'], 'folder' => $m['folder'],
        'taxes' => $m['taxes'] ?? null, 'addOns' => $m['addOns'] ?? [], 'commissionRates' => $m['commissionRates'] ?? [], 'advisorSharePct' => isset($m['advisorShareDefault']) && (float)$m['advisorSharePct'] !== (float)$m['advisorShareDefault'] ? (float)$m['advisorSharePct'] : null, 'advisorId' => $m['advisorId'] ?? null,
        'guests' => array_map(function ($g) { return ['name' => self::fullName($g), 'cruiseFare' => $g['cruiseFare'], 'total' => $g['total'], 'commission' => $g['commission'] ?? null, 'gifComplete' => $g['gifComplete']]; }, $m['guests']),
        'skippedGuests' => array_values($m['skippedGuests'] ?? []), 'tripMate' => $m['tripMate'] ?? null, 'achPct' => $m['achPct'] ?? null, 'achTaken' => !empty($m['achTaken']), 'achDiscount' => $m['achDiscount'] ?? null, 'grossTotal' => $m['grossTotal'] ?? null, 'sbc' => $m['sbc'] ?? null, 'emailAll' => $m['emailAll'] ?? true, 'creditSrc' => $m['creditSrc'] ?? null, 'credits' => $m['credits'] ?? null]; }
    private static function vars(array $m, array $g1, string $tripName, string $advisor): array {
        $v = ['contact.first_name' => $g1['first'], 'contact.last_name' => $g1['last'], 'trip.name' => $tripName, 'agency.name' => SettingsController::get_('agency_name', 'Luxury Travel Institute'), 'advisor.name' => $advisor, 'trip.destination' => $m['cruiseName']];
        if ($p = SettingsController::get_('agency_phone')) $v['agency.phone'] = $p; if (($sot = SettingsController::sellerOfTravelText()) !== '') $v['agency.seller_of_travel'] = $sot;
        if ($m['embarkDate']) { $v['trip.departure_date'] = $v['trip.start_date'] = date('F j, Y', strtotime($m['embarkDate'])); $v['trip.month'] = date('F', strtotime($m['embarkDate'])); }
        if ($m['disembarkDate'] ?: $m['end']) $v['trip.return_date'] = $v['trip.end_date'] = date('F j, Y', strtotime($m['disembarkDate'] ?: $m['end']));
        return $v + Template::bookingVars(['confirmation_number' => $m['bookingNumber'], 'currency' => $m['currency'], 'details_json' => json_encode(self::details($m))]); }
    /** 1.11.27: the advisor whose name and phone go on the emails: the statement's advisor (or the one picked on the review screen),
     *  then the booking agent, then the trip owner. */
    private static function emailAdvisor(array $m, ?int $bookingId, ?int $tripId): array {
        $ids = [$m['advisorId'] ?? null];
        if ($bookingId && ($b = Db::one('SELECT agent_id FROM bookings WHERE id=?', [$bookingId]))) $ids[] = $b['agent_id'] ? (int)$b['agent_id'] : null;
        if ($tripId && ($t = Db::one('SELECT owner_id FROM trips WHERE id=?', [$tripId]))) $ids[] = $t['owner_id'] ? (int)$t['owner_id'] : null;
        return ScheduleRules::advisor($ids, (string)($m['attentionPhone'] ?? ''), $m['advisorFromStatement'] ?? null); }
    /** The day the client booked: the statement's booking date when it is recent, else today (an older booking imported now still gets its insurance emails). */
    private static function bookedOn(array $m): string { $today = gmdate('Y-m-d'); $bd = $m['bookingDate'] ?? null;
        return ($bd && $bd <= $today && $bd >= gmdate('Y-m-d', strtotime('-13 days'))) ? $bd : $today; }
    private static function schedule(array $m, array $g1, string $tripName, ?string $created, int $perDay, array $adv, array $guests = []): array {
        if ($m['folder'] === '') return [];
        $names = array_map(function ($g) { return trim($g['first'] . ' ' . $g['last']); }, $guests ?: [$g1]);
        $data = ScheduleRules::data(['first' => ScheduleRules::greet(array_column($guests ?: [$g1], 'first')) ?: $g1['first'], 'guests' => implode(' & ', $names), 'cruise' => $m['cruiseName'], 'ship' => $m['ship'], 'start' => $m['start'], 'end' => $m['disembarkDate'] ?: $m['end'],
            'category' => $m['category'], 'cabin' => $m['stateroom'], 'confirmation' => $m['bookingNumber'], 'balance' => $m['balance'], 'currency' => $m['currency'], 'embarkPort' => $m['embarkPort'], 'disembarkPort' => $m['disembarkPort'] ?? '',
            'embarkDate' => $m['embarkDate'], 'disembarkDate' => $m['disembarkDate'] ?? null, 'tripEnd' => $m['end'], 'embarkTime' => $m['embarkTime'], 'itinerary' => $m['itinerary'], 'addOns' => $m['addOns'] ?? [], 'advisor' => $adv, 'agency' => SettingsController::get_('agency_name', 'Luxury Travel Institute'),
            'total' => $m['total'], 'paid' => $m['paid'], 'tripMate' => $m['tripMate'] ?? null, 'achPct' => $m['achPct'] ?? null, 'achTaken' => !empty($m['achTaken']), 'sbc' => $m['sbc'] ?? null]);
        /* 1.11.61: the Viking SOP set (VikingSop) replaces the RIVERS / OCEANS / EXPEDITIONS Tern emails for Viking bookings */
        $bd = (string)($m['bookingDate'] ?? ''); $bookedReal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $bd) && $bd <= gmdate('Y-m-d') ? $bd : gmdate('Y-m-d'); $g0 = $guests[0] ?? $g1;
        $sop = ['first' => $data['first'] ?? '', 'client' => $data['guests'] ?? '', 'clientPhone' => ScheduleRules::phone((string)(($g0['phone'] ?? '') ?: ($g0['mobile'] ?? ''))), 'itinerary' => (string)$m['cruiseName'], 'ship' => trim((string)preg_replace('/^Viking\s+/i', '', (string)$m['ship'])),
            'depart' => $data['depart'] ?? null, 'return' => $data['return'] ?? null, 'category' => $data['category'] ?? null, 'cabin' => (string)($data['cabin'] ?? ''), 'confirmation' => (string)$m['bookingNumber'], 'balance' => $data['balance'] ?? null,
            'fp' => ScheduleRules::label($m['finalPaymentDate'] ?? null), 'insBy' => ScheduleRules::label(date('Y-m-d', strtotime($bookedReal . ' +14 days'))), 'advisorName' => (string)$adv['name'], 'phone' => $adv['phone'] ?? null, 'advisorEmail' => (string)($adv['email'] ?? ''),
            'address' => trim(implode(', ', array_filter([trim((string)($g0['address'] ?? '')), trim((string)($g0['city'] ?? '')), trim(trim((string)($g0['state'] ?? '')) . ' ' . trim((string)($g0['zip'] ?? '')))], 'strlen'))), 'emergency' => VikingSop::emergency($adv),
            'packing' => VikingSop::packing($m['cruiseName'] . ' ' . implode(' ', (array)($data['ports'] ?? [])), (string)$m['start']), 'airPlus' => (bool)preg_match('/air\s*plus|viking air\b/i', json_encode([$m['addOns'] ?? [], $m['air'] ?? null]) ?: ''),
            'newerTrip' => false, 'bookedReal' => $bookedReal, 'sentSubjects' => []];
        return VikingSop::build(['start' => $m['start'], 'end' => $m['disembarkDate'] ?: $m['end'], 'finalPaymentDate' => $m['finalPaymentDate'], 'data' => $data, 'sop' => $sop, 'skipKeys' => $m['skipKeys'] ?? []]);
        return AutomationSchedule::build($m['folder'], ['start' => $m['start'], 'end' => $m['end'], 'created' => $created ?: gmdate('Y-m-d'), 'booked' => self::bookedOn($m), 'finalPaymentDate' => $m['finalPaymentDate'], 'perDay' => $perDay,
            'agencyTz' => SettingsController::get_('agency_timezone', 'America/New_York'), 'vars' => self::vars($m, $g1, $tripName, (string)$adv['name']), 'data' => $data, 'skipKeys' => $m['skipKeys'] ?? []]); }

    /* ------------------------------------------------------------ preview */
    public static function preview(): array { $u = Auth::require('bookings.manage'); $d = Http::body(); $ch = is_array($d['choices'] ?? null) ? $d['choices'] : [];
        $m = self::merge((array)($d['docs'] ?? []), is_array($ch['edits'] ?? null) ? $ch['edits'] : []); if (!empty($ch['noAutomation'])) $m['folder'] = '';
        $bk = self::existingBooking($m['bookingNumber']); $guests = [];
        $skipBefore = self::skippedFor($m['bookingNumber']); $pickP = []; foreach ((array)($ch['guests'] ?? []) as $x) if (isset($x['index'])) $pickP[(int)$x['index']] = (int)($x['contactId'] ?? -1);
        $seen = []; foreach ($m['guests'] as $i => $g) { $c = self::contactFor($g); if ($c && in_array((int)$c['id'], $seen, true)) $c = null; if ($c) $seen[] = (int)$c['id']; $was = in_array(self::gkey($g), $skipBefore, true); $del = !$was && !$c && self::wasDeleted($g);
            $guests[] = ['index' => $i, 'skipped' => $was, 'skipWhy' => $was ? 'left out last time' : null, 'wasDeleted' => $del, 'name' => self::fullName($g), 'first' => $g['first'], 'last' => $g['last'], 'email' => $g['email'], 'phone' => $g['mobile'] ?: $g['phone'],
            'address' => trim(implode(', ', array_filter([$g['address'], $g['city'], trim($g['state'] . ' ' . $g['zip']), $g['country']]))), 'passport' => $g['passportExpiry'] ? trim(($g['passportCountry'] ?: '') . ' · expires ' . $g['passportExpiry']) : '', 'emergency' => $g['emergency'],
            'total' => $g['total'], 'cruiseFare' => $g['cruiseFare'], 'cruiseTotal' => $g['cruiseTotal'], 'airTotal' => $g['airTotal'], 'commission' => $g['commission'], 'taxes' => $g['taxes'], 'rates' => $g['rates'], 'emailSeen' => $g['emailSeen'], 'gifComplete' => $g['gifComplete'], 'match' => $c ? ['id' => (int)$c['id'], 'name' => trim($c['first_name'] . ' ' . $c['last_name']), 'email' => (string)$c['email']] : null]; }
        $L = 0; foreach ($guests as $gi => $gx) { $pp = $pickP[$gi] ?? -1; if ($pp === -2 || ($pp === -1 && $gx['skipped'])) continue; $L = $gi; break; } // the first guest who is kept
        $c1 = $guests[$L]['match']['id'] ?? null; $trip = self::tripFor($m, $bk, $c1); self::useTripDates($m, $trip); $name = $trip ? $trip['name'] : trim(($m['cruiseName'] ?: 'Viking cruise') . ' - ' . $m['guests'][$L]['first'] . ' ' . $m['guests'][$L]['last']);
        $tx = self::exactTemplate($m['cruiseName'], $m['embarkPort'], (string)($m['disembarkPort'] ?? '')); $tpl = $tx['tpl']; $tid0 = (int)($ch['templateId'] ?? -1);
        $chosen = $tid0 > 0 ? Db::one("SELECT id, title FROM content_templates WHERE id=? AND kind='itinerary'", [$tid0]) : null;
        $adv = self::emailAdvisor($m, $bk ? (int)$bk['id'] : null, $trip ? (int)$trip['id'] : null); // no fallback to the person importing: a missing advisor is flagged
        $kept = []; foreach ($m['guests'] as $gi => $gg) { $pp = $pickP[$gi] ?? -1; if ($pp === -2 || ($pp === -1 && $guests[$gi]['skipped'])) continue; $kept[] = $gg; }
        $plan = self::schedule($m, $m['guests'][$L], $name, $trip ? substr((string)$trip['created_at'], 0, 10) : null, (int)($ch['perDay'] ?? 4), $adv, $kept);
        $warn = []; if (!Mailer::configured()) $warn[] = 'Email sending is not set up yet (Back office › Email setup). Scheduled emails wait until it is.';
        $noEmail = !$m['guests'][$L]['email'] && !($guests[$L]['match']['email'] ?? '');
        if ($noEmail) foreach ($plan as &$pe) if ($pe['type'] === 'email' && $pe['status'] === 'send') { $pe['status'] = 'draft'; $pe['reason'] = 'Saved as a draft until the client\'s email is added'; $pe['noEmail'] = true; } unset($pe); // 1.11.58: the summary matches the warning
        if ($noEmail) $warn[] = ($m['guests'][$L]['emailSeen'] ?? '') !== '' ? 'The email for ' . $guests[$L]['name'] . ' is cut off on the guest form, so it is not saved. Add it to the contact; emails are saved as drafts until then.' : 'No email address for ' . $guests[$L]['name'] . ': upload the guest information form, or add the email to the contact. Emails are saved as drafts until then.';
        if (!$tpl && $m['hasStatement'] && $tid0 < 0) $warn[] = count($tx['candidates']) > 1 ? count($tx['candidates']) . ' Library itineraries are named “' . $m['cruiseName'] . '” but none runs ' . $m['embarkPort'] . ' to ' . $m['disembarkPort'] . '. Pick the right one under Itinerary match.' : 'No Library itinerary is named “' . ($m['cruiseName'] ?: $name) . '”. Pick one under Itinerary match, or leave the trip without one.';
        if (!$m['finalPaymentDate']) $warn[] = 'No final payment date: the final payment reminders use the dates written in the automation.';
        if ($m['folder'] !== '' && !$plan) $warn[] = 'No automations found in the ' . $m['folder'] . ' folder.';
        if ($plan && !$adv['phone']) $warn[] = ($adv['name'] ?: 'The advisor') . ' has no phone number in Staff, so the emails are saved as drafts. Add the phone number, then check the preview again.';
        return ['booking' => array_diff_key($m, ['guests' => 1]), 'mode' => $bk ? 'update' : 'new', 'existingBooking' => $bk ? ['id' => (int)$bk['id'], 'reference' => $bk['reference'], 'tripId' => $bk['trip_id'] ? (int)$bk['trip_id'] : null] : null,
            'guests' => $guests, 'trip' => ['match' => $trip ? ['id' => (int)$trip['id'], 'name' => $trip['name'], 'start' => $trip['start_date'], 'end' => $trip['end_date'], 'status' => $trip['status']] : null, 'suggestedName' => $name, 'archived' => self::archivedTrips($m, $bk)],
            'template' => $tpl ? ['id' => (int)$tpl['id'], 'title' => $tpl['title']] : null, 'templateChosen' => $chosen ? ['id' => (int)$chosen['id'], 'title' => $chosen['title']] : null,
            'changes' => self::changesFor($bk, $m), 'templateCandidates' => $tx['candidates'], 'templateSuggestions' => $tx['suggestions'], 'itineraryName' => $m['cruiseName'], 'initialPayment' => self::initialPaymentInfo($bk ? (int)$bk['id'] : 0, $m),
            'folder' => $m['folder'], 'folders' => AutomationSchedule::folders(),
            'schedule' => array_map(function ($p) { unset($p['body']); return $p; }, $plan), 'counts' => self::counts($plan) + ['noEmail' => $noEmail ? count(array_filter($plan, function ($x) { return !empty($x['noEmail']); })) : 0, 'skipWhy' => self::skipWhy($plan)], 'warnings' => $warn, 'mailConfigured' => Mailer::configured(),
            'emailAdvisor' => $adv, 'advisors' => array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => $r['full_name']]; }, Db::all('SELECT u.id, u.full_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.is_staff=1 ORDER BY u.full_name'))]; }
    /** A guest information form alone has no return date: the schedule uses the trip's own dates. */
    private static function useTripDates(array &$m, ?array $trip): void { if ($m['hasStatement'] || !$trip) return; if ($trip['start_date']) $m['start'] = $trip['start_date']; if ($trip['end_date']) $m['end'] = $trip['end_date']; }
    private static function dayCount(array $m): int { if (!empty($m['nights']) && is_numeric($m['nights'])) return (int)$m['nights'] + 1; $a = $m['embarkDate'] ?? $m['start'] ?? null; $b = $m['disembarkDate'] ?? $m['end'] ?? null; return $a && $b ? (int)round((strtotime($b) - strtotime($a)) / 86400) + 1 : 0; }
    /** 1.11.58: why steps are left out, each with its own count (unticked, date passed, turned off for every booking, no final payment date, other). */
    private static function skipWhy(array $plan): array { $w = ['unticked' => 0, 'past' => 0, 'offAll' => 0, 'noFinal' => 0, 'sent' => 0, 'other' => 0];
        foreach ($plan as $p) { if ($p['status'] !== 'skip') continue; $r = (string)($p['reason'] ?? '');
            if ($r === 'Turned off for this booking') $w['unticked']++; elseif (stripos($r, 'already passed') !== false) $w['past']++; elseif ($r === 'Turned off for every booking') $w['offAll']++;
            elseif (stripos($r, 'final payment date') !== false) $w['noFinal']++; elseif (stripos($r, 'Already sent') === 0) $w['sent']++; else $w['other']++; }
        return $w; }
    private static function counts(array $plan): array { $c = ['send' => 0, 'draft' => 0, 'hold' => 0, 'skip' => 0, 'task' => 0]; foreach ($plan as $p) $c[$p['status']] = ($c[$p['status']] ?? 0) + 1; return $c; }

    /* ------------------------------------------------------------ import */
    /** 1.11.47: double-import guard. The same booking with the same PDFs within 60 seconds (a second click, a retried request) is not imported
     *  again: the first import's result comes back with duplicate=true. A lock makes a second request wait for the first one to finish. */
    public static function import(): array { Auth::require('bookings.manage'); Auth::require('trips.edit'); $d = Http::body();
        $sig = sha1((string)json_encode([(array)($d['docs'] ?? []), (int)(($d['choices'] ?? [])['tripId'] ?? -1)]));
        $dir = (defined('LTI_APP') ? LTI_APP : dirname(__DIR__, 2)) . '/storage/import_guard'; if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $f = "$dir/$sig.json"; $h = @fopen("$f.lock", 'c'); if ($h) flock($h, LOCK_EX);
        try { if (is_file($f) && filemtime($f) > time() - 60 && is_array($prev = json_decode((string)file_get_contents($f), true)) && Db::one('SELECT 1 FROM trips t JOIN bookings b ON b.trip_id=t.id WHERE t.id=? AND b.id=? AND t.deleted_at IS NULL', [(int)($prev['tripId'] ?? 0), (int)($prev['bookingId'] ?? 0)])) { $prev['duplicate'] = true; return $prev; } // the first import's trip must still be there
            $res = self::importRun(); @file_put_contents($f, json_encode($res)); if (!empty($res['tripId'])) { try { \LTI\AutomationSchedule::reconcile((int)$res['tripId']); } catch (\Throwable $e0) { } /* 1.11.60: reminders no longer needed are skipped */ }
            foreach ((array)glob("$dir/*.json") as $old) if (is_string($old) && filemtime($old) < time() - 3600) { @unlink($old); @unlink("$old.lock"); }
            return $res; }
        finally { if ($h) { flock($h, LOCK_UN); fclose($h); } } }
    private static function importRun(): array { $u = Auth::require('bookings.manage'); Auth::require('trips.edit'); $uid = (int)$u['id']; $d = Http::body(); $ch = is_array($d['choices'] ?? null) ? $d['choices'] : [];
        $m = self::merge((array)($d['docs'] ?? []), is_array($ch['edits'] ?? null) ? $ch['edits'] : []); if (!empty($ch['noAutomation'])) $m['folder'] = '';
        // 1.11.16: "Don't add this guest" (-2) leaves a guest out of the contacts, trip and booking. The choice is kept on the booking, so a
        // revised statement from Viking doesn't bring back someone who was deleted on purpose.
        $skipBefore = self::skippedFor($m['bookingNumber']); // 1.11.47: a guest deleted from LTI before is no longer left out on its own: only when the user picks "Don't add"
        [$m, $ch] = self::keepGuests($m, $ch, $skipBefore);
        $res = Db::tx(function () use ($m, $ch, $u, $uid) { $out = ['contactsCreated' => [], 'contactsUpdated' => [], 'tripCreated' => false, 'bookingCreated' => false, 'guestsLeftOut' => $m['skippedGuests']];
            // 1. Contacts
            $pick = []; foreach ((array)($ch['guests'] ?? []) as $x) if (isset($x['index'])) $pick[(int)$x['index']] = (int)($x['contactId'] ?? -1);
            $ids = [];
            foreach ($m['guests'] as $i => $g) { $cid = $pick[$i] ?? -1; if ($cid > 0 && !Db::one('SELECT id FROM contacts WHERE id=? AND deleted_at IS NULL', [$cid])) $cid = -1;
                if ($cid < 0) { $c = self::contactFor($g); $cid = $c && !in_array((int)$c['id'], $ids, true) ? (int)$c['id'] : 0; } // 1.11.23: two guests on one statement are never the same contact (couples often share one email)
                if ($cid === 0) { $cid = self::createContact($g, $m['bookingNumber'], $uid); $out['contactsCreated'][] = trim($g['first'] . ' ' . $g['last']); }
                elseif (self::updateContact($cid, $g, $m['bookingNumber'])) $out['contactsUpdated'][] = trim($g['first'] . ' ' . $g['last']);
                $ids[] = $cid; }
            // booked guests are won leads; the referrer chosen on the review screen is recorded on the lead guest
            $act = ContactController::leadActive(); if (preg_match('/confirm/i', $m['status'])) foreach ($ids as $cid) Db::exec('UPDATE contacts SET lead_status=? WHERE id=? AND (lead_status IS NULL OR lead_status<>?)', [$act === 'active' ? 'active' : 'won', $cid, $act === 'active' ? 'active' : 'won']); // 1.11.17: booked guests are Active
            if ($ids) ReferralController::autoSet($ids[0], $ch['referredByContactId'] ?? null, $ch['referredByUserId'] ?? null, $uid);
            foreach ($ids as $a) foreach ($ids as $b) if ($a !== $b) Db::exec("INSERT IGNORE INTO contact_relationships (contact_id, related_contact_id, relationship) VALUES (?,?,'Travel companion')", [$a, $b]);
            // 2. Trip
            $bk = self::existingBooking($m['bookingNumber']); $tripId = (int)($ch['tripId'] ?? -1); $trip = null;
            if ($tripId > 0) $trip = Db::one('SELECT id, name, start_date, end_date, created_at, status FROM trips WHERE id=? AND deleted_at IS NULL', [$tripId]);
            elseif ($tripId < 0) $trip = self::tripFor($m, $bk, $ids[0]);
            $status = preg_match('/confirm/i', $m['status']) ? 'Booked' : (preg_match('/cancel/i', $m['status']) ? 'Cancelled' : 'Planning');
            if ($trip && !$m['hasStatement']) { $tripId = (int)$trip['id']; self::useTripDates($m, $trip); Db::exec('UPDATE trips SET primary_contact_id=COALESCE(primary_contact_id, ?), updated_at=UTC_TIMESTAMP() WHERE id=?', [$ids[0], $tripId]); }
            elseif ($trip) { $tripId = (int)$trip['id'];
                Db::exec('UPDATE trips SET start_date=?, end_date=?, primary_contact_id=COALESCE(primary_contact_id, ?), destination=COALESCE(NULLIF(destination,\'\'), ?), status=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?',
                    [$m['start'], $m['end'], $ids[0], $m['cruiseName'] ?: null, in_array($trip['status'], ['Inquiry', 'Planning', 'Proposal', 'Approved', 'Archived', 'Cancelled'], true) || $status === 'Cancelled' ? $status : $trip['status'], $tripId]);
                if (in_array($trip['status'], ['Archived', 'Cancelled'], true)) { Db::exec('UPDATE trips SET archived_at=NULL WHERE id=?', [$tripId]); Audit::log($uid, 'trip.reopened', 'trip', $tripId, ['by' => 'statement import']); } } // 1.11.47: "Archived (reopen)" chosen
            else { $name = self::s($ch['tripName'] ?? '', 190) ?: trim(($m['cruiseName'] ?: 'Viking cruise') . ' - ' . $m['guests'][0]['first'] . ' ' . $m['guests'][0]['last']);
                // 1.11.20: the import key belongs to one trip. A booking moved to a new trip (or re-imported after its trip was deleted) takes the key along.
                Db::exec('UPDATE trips SET source_key=NULL WHERE source_key=?', ['viking:' . $m['bookingNumber']]);
                $tripId = Db::insert("INSERT INTO trips (name, status, trip_type, primary_contact_id, destination, start_date, end_date, owner_id, created_by, currency, notes, tags_json, created_at, updated_at, version, source_key) VALUES (?,?,'standard',?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,?)",
                    [$name, $status, $ids[0], $m['cruiseName'] ?: null, $m['start'], $m['end'], ($m['advisorId'] ?? null) ?: $uid, $uid, $m['currency'], 'Created from Viking booking ' . $m['bookingNumber'], json_encode(array_values(array_filter([$m['folder'] ?: null, 'Viking']))), 'viking:' . $m['bookingNumber']]);
                $trip = Db::one('SELECT id, name, start_date, end_date, created_at, status FROM trips WHERE id=?', [$tripId]); $out['tripCreated'] = true; }
            $hasPrimary = Db::one("SELECT tt.contact_id FROM trip_travelers tt JOIN contacts c ON c.id=tt.contact_id AND c.deleted_at IS NULL WHERE tt.trip_id=? AND tt.permission='primary' LIMIT 1", [$tripId]); // 1.11.15: a trip keeps one client
            foreach ($ids as $k => $cid) Db::exec('INSERT INTO trip_travelers (trip_id, contact_id, permission) VALUES (?,?,?) ON DUPLICATE KEY UPDATE permission=IF(permission=\'primary\', permission, VALUES(permission))', [$tripId, $cid, ($k === 0 && !$hasPrimary) ? 'primary' : 'full']);
            // 3. Supplier and booking (PNR)
            $supName = self::SUPPLIER[$m['folder'] ?: self::cruiseType($m['ship'], $m['cruiseName'])]; $sup = Db::one('SELECT id FROM suppliers WHERE name=?', [$supName]);
            $supId = $sup ? (int)$sup['id'] : Db::insert("INSERT INTO suppliers (name, category, is_preferred, status, created_by, created_at, updated_at, version) VALUES (?,'cruise',1,'active',?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)", [$supName, $uid]);
            $det = self::details($m); $bst = $status === 'Booked' ? 'confirmed' : ($status === 'Cancelled' ? 'cancelled' : 'pending'); $hasDet = Db::hasColumn('bookings', 'details_json');
            $notes = trim(implode("\n", array_filter([$m['ship'] . ($m['cruiseName'] ? ' · ' . $m['cruiseName'] : ''), $m['category'] ? 'Stateroom ' . $m['stateroom'] . ' · ' . $m['category'] : '', $m['finalPaymentDate'] ? 'Final payment due ' . $m['finalPaymentDate'] . ($m['balance'] !== null ? ' · balance ' . $m['balance'] . ' ' . $m['currency'] : '') : '', $m['paid'] !== null ? 'Paid to Viking so far: ' . $m['paid'] . ' ' . $m['currency'] : ''])));
            if ($bk && !$m['hasStatement']) $bid = (int)$bk['id']; // the guest form only adds travellers
            elseif ($bk) { $bid = (int)$bk['id']; $was = Db::one('SELECT status, travel_date, end_date, amount, commission_expected FROM bookings WHERE id=?', [$bid]) ?: []; Db::exec('UPDATE bookings SET trip_id=?, supplier_id=COALESCE(supplier_id, ?), booking_type=\'cruise\', status=?, travel_date=?, end_date=?, amount=COALESCE(?, amount), currency=?, commission_expected=COALESCE(?, commission_expected), notes=?' . ($hasDet ? ', details_json=?' : '') . ', updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?',
                    array_merge([$tripId, $supId, $bst, $m['embarkDate'], $m['disembarkDate'] ?: $m['end'], $m['total'], $m['currency'], $m['commission'], $notes], $hasDet ? [json_encode($det, JSON_UNESCAPED_UNICODE)] : [], [$bid]));
                $now = Db::one('SELECT status, travel_date, end_date, amount, commission_expected FROM bookings WHERE id=?', [$bid]) ?: []; $chg = []; foreach ($now as $k => $v) if ((string)($was[$k] ?? '') !== (string)$v) $chg[$k] = [$was[$k] ?? null, $v]; BookingController::logChanges($bid, $uid, $chg); }
            else { $ref = 'VK-' . $m['bookingNumber']; if (Db::one('SELECT id FROM bookings WHERE reference=?', [$ref])) $ref .= '-' . substr(bin2hex(random_bytes(2)), 0, 4);
                $bid = Db::insert('INSERT INTO bookings (reference, trip_id, supplier_id, booking_type, status, confirmation_number, travel_date, end_date, amount, currency, commission_expected, agent_id, notes, created_by, created_at, updated_at, version' . ($hasDet ? ', details_json' : '') . ") VALUES (?,?,?,'cruise',?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1" . ($hasDet ? ',?' : '') . ')',
                    array_merge([$ref, $tripId, $supId, $bst, $m['bookingNumber'], $m['embarkDate'], $m['disembarkDate'] ?: $m['end'], $m['total'] ?? 0, $m['currency'], $m['commission'] ?? 0, $m['advisorId'] ?: $uid, $notes, $uid], $hasDet ? [json_encode($det, JSON_UNESCAPED_UNICODE)] : [])); $out['bookingCreated'] = true; }
            // 1.11.27: advisor and advisor share chosen on the review screen
            $ed = is_array($ch['edits'] ?? null) ? $ch['edits'] : [];
            if (!empty($ed['advisorId']) && $m['advisorId']) Db::exec('UPDATE bookings SET agent_id=? WHERE id=?', [$m['advisorId'], $bid]);
            BookingController::ensureCommission($bid, $uid); // 1.11.29: the statement's commission is in the commission reports from the start
            if (array_key_exists('advisorSharePct', $ed) && $hasDet) BookingController::setShare($bid, (float)$m['advisorSharePct'] === (float)$m['advisorShareDefault'] ? null : (float)$m['advisorSharePct'], $uid);
            Db::exec('DELETE bt FROM booking_travelers bt JOIN contacts c ON c.id=bt.contact_id WHERE bt.booking_id=? AND c.deleted_at IS NOT NULL', [$bid]); // 1.11.15: no deleted people left on the booking
            foreach ($ids as $cid) Db::exec('INSERT IGNORE INTO booking_travelers (booking_id, contact_id) VALUES (?,?)', [$bid, $cid]);
            $out['initialPayment'] = $m['hasStatement'] ? self::initialPayment($bid, $tripId, $ids[0] ?? null, $m['currency'], $m['bookingNumber'], $uid, $m) : null;
            // 4. Itinerary
            $tplId = (int)($ch['templateId'] ?? -1); $tpl = $tplId > 0 ? Db::one("SELECT id, title, body_json FROM content_templates WHERE id=? AND kind='itinerary'", [$tplId]) : ($tplId < 0 ? self::exactTemplate($m['cruiseName'], $m['embarkPort'], (string)($m['disembarkPort'] ?? ''))['tpl'] : null);
            $out['itinerary'] = $m['hasStatement'] ? self::itinerary($tripId, $m, $tpl) : ['days' => 0, 'items' => 0, 'note' => 'The guest information form has no day-by-day itinerary; the trip itinerary was left as it was']; $out['template'] = $tpl['title'] ?? null;
            Audit::log($uid, 'statement.imported', 'trip', $tripId, ['booking' => $m['bookingNumber'], 'docs' => $m['docTypes'], 'bookingId' => $bid]);
            Events::emit('statement.imported', 'trip', $tripId, $uid, 'Viking booking ' . $m['bookingNumber'] . ' imported from ' . implode(' + ', array_map(function ($t) { return $t === 'gif' ? 'guest information form' : 'guest statement'; }, $m['docTypes'])));
            return $out + ['tripId' => $tripId, 'tripName' => $trip['name'], 'tripCreatedAt' => substr((string)$trip['created_at'], 0, 10), 'bookingId' => $bid, 'contactIds' => $ids]; });
        // 5. Automation schedule
        $res['schedule'] = null; $plan = [];
        // 1.11.43: the automation is only scheduled when the person pressed "Yes, start the automation" (automationConfirmed), never on a bare schedule flag
        if ($m['folder'] !== '' && !empty($ch['schedule']) && !empty($ch['automationConfirmed'])) {
            $adv = self::emailAdvisor($m, (int)$res['bookingId'], (int)$res['tripId']);
            $plan = self::schedule($m, $m['guests'][0], $res['tripName'], $res['tripCreatedAt'], (int)($ch['perDay'] ?? 4), $adv, $m['guests']);
            $c = Db::one('SELECT email FROM contacts WHERE id=?', [$res['contactIds'][0]]); $to = AutomationSchedule::recipients((int)$res['tripId'], $c && $c['email'] ? (string)$c['email'] : null, !empty($m['emailAll'])); // 1.11.33: every traveller with an email
            $owner = (int)($adv['id'] ?: (Db::one('SELECT owner_id FROM trips WHERE id=?', [$res['tripId']])['owner_id'] ?? 0)) ?: $uid; // review tasks go to the email advisor
            /* 1.11.61: saved through planTrip (Viking SOP set, real contact address, balance after payments): the same plan Trip › Automation shows */
            $tr = Db::one('SELECT tags_json FROM trips WHERE id=?', [(int)$res['tripId']]); if ($tr && AutomationSchedule::tripFolder($tr) === '') { $tg = json_decode((string)$tr['tags_json'], true) ?: []; $tg[] = $m['folder']; Db::exec('UPDATE trips SET tags_json=? WHERE id=?', [json_encode(array_values(array_unique($tg))), (int)$res['tripId']]); }
            $pt = AutomationSchedule::planTrip((int)$res['tripId'], 0, true); if (!empty($pt['plan'])) $plan = $pt['plan'];
            $pr = AutomationSchedule::planTrip((int)$res['tripId'], $uid); $res['schedule'] = !empty($pr['ok']) ? (array)$pr['result'] : ['queued' => 0, 'drafts' => 0, 'tasks' => 0, 'skipped' => 0, 'error' => (string)($pr['reason'] ?? '')]; if (!empty($pr['to'])) $to = $pr['to'];
            $res['schedule']['folder'] = $m['folder']; $res['schedule']['to'] = $to; }
        if (Db::hasTable('statement_imports')) Db::exec('INSERT INTO statement_imports (booking_number, doc_types, issue_date, trip_id, booking_id, folder, parsed_json, summary_json, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
            [$m['bookingNumber'], implode(',', $m['docTypes']), $m['issueDate'], $res['tripId'], $res['bookingId'], $m['folder'] ?: null, json_encode($m, JSON_UNESCAPED_UNICODE), json_encode(array_diff_key($res, ['contactIds' => 1]), JSON_UNESCAPED_UNICODE), $uid]);
        $res['counts'] = self::counts($plan); unset($res['tripCreatedAt']);
        $res['bookingReference'] = (string)(Db::one('SELECT reference FROM bookings WHERE id=?', [(int)$res['bookingId']])['reference'] ?? ''); $res['bookingNumber'] = $m['bookingNumber']; return $res; } // 1.11.47: for the success message

    /* ------------------------------------------------------------ after the PDFs are saved on the trip (1.11.27) */
    /** POST /statements/attach {tripId, invoiceDocumentId?}: called by the import screen once the PDFs are saved on the trip.
     *  - Hannah's Welcome Package notice gets the agency statement and the guest information form.
     *  - 1.11.32: the client's booking confirmation carries only the guest statement and the Viking terms. The Viking invoice stays on the trip
     *    (Invoices & receipts) and no "Your Viking invoice" draft is made. The agency statement and the guest information form never go to the client. */
    public static function attach(): array { $u = Auth::require('bookings.manage'); $d = Http::body(); $tid = (int)($d['tripId'] ?? 0);
        $t = Db::one('SELECT id, name, primary_contact_id, owner_id FROM trips WHERE id=? AND deleted_at IS NULL', [$tid]); if (!$t) throw new HttpError(404, 'Trip not found');
        $out = ['noticeFiles' => 0, 'confirmationEmailId' => null, 'guestStatementAttached' => false, 'invoiceKept' => !empty($d['invoiceDocumentId'])];
        if (!Db::hasTable('email_attachments')) return $out;
        $doc = function (string $where, array $p) use ($tid) { return Db::one("SELECT id FROM documents WHERE trip_id=? AND deleted_at IS NULL AND $where ORDER BY id DESC LIMIT 1", array_merge([$tid], $p)); };
        $agency = $doc("title LIKE 'Viking agency statement%'", []); $gif = $doc("category='guest_form'", []); $guest = $doc("category='statement' AND title NOT LIKE 'Viking agency statement%'", []);
        if (Db::hasColumn('emails', 'plan_key')) foreach (Db::all("SELECT id FROM emails WHERE trip_id=? AND plan_key LIKE ? AND subject LIKE 'New task: Welcome Package%' AND status IN ('queued','draft')", [$tid, 'note:t' . $tid . ':%']) as $e)
            foreach (array_filter([$agency['id'] ?? null, $gif['id'] ?? null]) as $docId) $out['noticeFiles'] += Db::exec('INSERT IGNORE INTO email_attachments (email_id, document_id, created_at) VALUES (?,?,UTC_TIMESTAMP())', [(int)$e['id'], (int)$docId]);
        // the booking confirmation that hasn't gone yet gets its files now, so staff see them on the email before it sends
        foreach (Db::all("SELECT * FROM emails WHERE trip_id=? AND direction='outbound' AND status IN ('queued','draft','scheduled') ORDER BY id", [$tid]) as $ce) if (\LTI\Attachments::isBookingConfirmation($ce)) {
            \LTI\Attachments::auto($ce);
            $out['confirmationEmailId'] = (int)$ce['id']; $out['guestStatementAttached'] = (bool)($guest && Db::one('SELECT 1 FROM email_attachments WHERE email_id=? AND document_id=?', [(int)$ce['id'], (int)$guest['id']])); break; }
        return $out; }

    /** 1.11.33: PUT /statements/step-off {key, off}: never send this automation step again (every booking), or turn it back on.
     *  Turning a step off also stops the copies already scheduled on every trip. */
    public static function stepOff(): array { $u = Auth::require('bookings.manage'); $d = Http::body();
        if (isset($d['keys']) && is_array($d['keys']) && empty($d['off'])) { // 1.11.55: turn several steps back on at once (Automations › Turn all back on)
            $want = array_values(array_filter(array_map('strval', $d['keys']), function ($k) { return (bool)preg_match('/^(?:r\d+|sop):[\w-]+$/', $k); }));
            $off = array_values(array_diff(AutomationSchedule::offKeys(), $want));
            Db::exec("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('schedule_off', ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=UTC_TIMESTAMP()", [json_encode($off)]);
            Audit::log((int)$u['id'], 'automation.steps_on', 'setting', 0, ['keys' => $want]); return ['off' => $off, 'stopped' => 0, 'turnedOn' => count($want)]; }
        $key = (string)($d['key'] ?? ''); if (!preg_match('/^(?:r\d+|sop):[\w-]+$/', $key)) throw new HttpError(422, 'Unknown step');
        $off = AutomationSchedule::offKeys(); $on = empty($d['off']); $off = $on ? array_values(array_diff($off, [$key])) : array_values(array_unique(array_merge($off, [$key])));
        Db::exec("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('schedule_off', ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=UTC_TIMESTAMP()", [json_encode($off)]);
        $stopped = $on ? 0 : AutomationSchedule::stopWhere('e.plan_key LIKE ?', ['plan:t%:' . $key], 'Turned off for every booking');
        Audit::log((int)$u['id'], 'automation.step_' . ($on ? 'on' : 'off'), 'setting', 0, ['key' => $key]); return ['off' => $off, 'stopped' => $stopped]; }

    /* ------------------------------------------------------------ contacts */
    private static function cols(): bool { return Db::hasColumn('contacts', 'middle_name'); }
    private static function gifNote(array $g, string $num): string { $l = [];
        if ($g['address'] !== '') $l[] = 'Address: ' . trim(implode(', ', array_filter([$g['address'], $g['city'], trim($g['state'] . ' ' . $g['zip']), $g['country']])));
        if ($g['passportExpiry']) $l[] = 'Passport: ' . ($g['passportCountry'] ?: '—') . ', expires ' . $g['passportExpiry'];
        if ($g['emergency']) $l[] = 'Emergency contact: ' . $g['emergency']['name'] . ($g['emergency']['relationship'] ? ' (' . $g['emergency']['relationship'] . ')' : '') . ($g['emergency']['phone'] ? ' ' . $g['emergency']['phone'] : '');
        if ($g['middle'] !== '') $l[] = 'Legal name: ' . trim((string)preg_replace('/\s+/u', ' ', $g['first'] . ' ' . self::midShown($g) . ' ' . $g['last']));
        return $l ? "[Viking $num]\n" . implode("\n", $l) : ''; }
    private static function iso2(string $c): ?string { $c = strtoupper($c); if (preg_match('/^[A-Z]{2}$/', $c)) return $c; return self::ISO3[$c] ?? null; }
    private static function createContact(array $g, string $num, int $uid): int {
        $note = self::gifNote($g, $num); $p = [$g['first'] ?: '(no first name)', $g['last'], $g['email'] ?: null, ($g['mobile'] ?: $g['phone']) ?: null, $note ?: null, $g['passportExpiry'], self::iso2($g['passportCountry']), $uid, $uid];
        $extra = self::cols() ? ', middle_name, title, gender, address_line, city, state, postal_code, country, emergency_json' : '';
        if ($extra) $p = array_merge($p, [$g['middle'] ?: null, $g['title'] ?: null, $g['gender'] ?: null, $g['address'] ?: null, $g['city'] ?: null, $g['state'] ?: null, $g['zip'] ?: null, self::iso2($g['country']), $g['emergency'] ? json_encode($g['emergency']) : null]);
        $id = Db::insert("INSERT INTO contacts (first_name, last_name, email, phone, notes, passport_expiry, passport_country, assigned_to, created_by, contact_type, source, created_at, updated_at, version$extra) VALUES (?,?,?,?,?,?,?,?,?,'traveler','Viking',UTC_TIMESTAMP(),UTC_TIMESTAMP(),1" . str_repeat(',?', $extra ? 9 : 0) . ')', $p);
        if (!empty($g['birthDate'])) Db::exec('UPDATE contacts SET birthday=? WHERE id=? AND birthday IS NULL', [$g['birthDate'], $id]); return $id; }
    /** Fills empty fields only (never overwrites what an advisor typed); adds the guest-form note once per booking. */
    private static function updateContact(int $id, array $g, string $num): bool { $c = Db::one('SELECT * FROM contacts WHERE id=?', [$id]); if (!$c) return false; $set = []; $p = [];
        $f = ['email' => $g['email'], 'phone' => $g['mobile'] ?: $g['phone'], 'passport_expiry' => $g['passportExpiry'], 'passport_country' => self::iso2($g['passportCountry']), 'birthday' => $g['birthDate'] ?? null];
        if (self::cols()) $f += ['middle_name' => $g['middle'], 'title' => $g['title'], 'gender' => $g['gender'], 'address_line' => $g['address'], 'city' => $g['city'], 'state' => $g['state'], 'postal_code' => $g['zip'], 'country' => self::iso2($g['country']), 'emergency_json' => $g['emergency'] ? json_encode($g['emergency']) : null];
        foreach ($f as $k => $v) if ($v !== null && $v !== '' && array_key_exists($k, $c) && ($c[$k] === null || $c[$k] === '')) { $set[] = "$k=?"; $p[] = $v; }
        $note = self::gifNote($g, $num); if ($note !== '' && strpos((string)$c['notes'], "[Viking $num]") === false) { $set[] = 'notes=?'; $p[] = trim((string)$c['notes'] . "\n\n" . $note); }
        if (!$set) return false; $p[] = $id; Db::exec('UPDATE contacts SET ' . implode(', ', $set) . ', updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', $p); return true; }

    /* ------------------------------------------------------------ itinerary */
    private static function norm(string $s): string { return trim((string)preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($s))); }
    /** Trip days from the statement's day-by-day list (one day per date), with port descriptions from the Library itinerary.
     *  Items this import or the data repair added before are replaced; items an advisor added are kept. */
    private static function itinerary(int $tid, array $m, ?array $tpl): array {
        if (!$m['start'] || !$m['end']) return ['days' => 0, 'items' => 0];
        $n = min(60, (int)round((strtotime($m['end']) - strtotime($m['start'])) / 86400) + 1); if ($n < 1) return ['days' => 0, 'items' => 0];
        $desc = []; if ($tpl) foreach ((json_decode((string)$tpl['body_json'], true) ?: [])['days'] ?? [] as $d) foreach ($d['items'] ?? [] as $it) if (mb_strtolower((string)($it['type'] ?? '')) === 'port') { $k = self::norm((string)strtok((string)($it['place'] ?? ''), ',')); if ($k !== '' && !isset($desc[$k]) && !empty($it['description'])) $desc[$k] = (string)$it['description']; }
        $opt = Db::one('SELECT id FROM itinerary_options WHERE trip_id=? ORDER BY sort_order, id LIMIT 1', [$tid]); $oid = $opt ? (int)$opt['id'] : Db::insert("INSERT INTO itinerary_options (trip_id, name, sort_order) VALUES (?, 'Option 1', 0)", [$tid]);
        if ($m['cruiseName'] !== '') Db::exec('UPDATE itinerary_options SET name=? WHERE id=?', [mb_substr($m['cruiseName'], 0, 120), $oid]); // 1.11.17: the itinerary carries the cruise name exactly
        foreach (Db::all("SELECT a.id FROM itinerary_activities a JOIN itinerary_days d ON d.id=a.day_id WHERE d.option_id=? AND a.booking_id IS NULL AND (a.details_json LIKE ? OR a.details_json LIKE ?)", [$oid, '%"source":"Library:%', '%"source":"Viking statement%']) as $x) Db::exec('DELETE FROM itinerary_activities WHERE id=?', [$x['id']]);
        $days = Db::all('SELECT id, title FROM itinerary_days WHERE option_id=? ORDER BY sort_order, id', [$oid]);
        for ($i = count($days); $i < $n; $i++) $days[] = ['id' => Db::insert('INSERT INTO itinerary_days (option_id, title, sort_order) VALUES (?,?,?)', [$oid, 'Day ' . ($i + 1), $i]), 'title' => 'Day ' . ($i + 1)];
        $have = []; foreach (Db::all('SELECT a.day_id, a.title FROM itinerary_activities a JOIN itinerary_days d ON d.id=a.day_id WHERE d.option_id=?', [$oid]) as $a) $have[$a['day_id']][self::norm($a['title'])] = 1;
        $items = 0; $so = []; $titled = [];
        /* 1.11.58: the hotel of each extension (from the Additional Items / day list) on its days, before and after the cruise */
        $xh = ['pre' => null, 'post' => null]; $itL = []; foreach ($m['itinerary'] as $it0) if ($it0['detail'] !== '') foreach (explode(' · ', $it0['detail']) as $dp) $itL[] = (preg_match('/\bpre[- ]?cruise\b/i', $it0['text']) ? 'Pre-Cruise Extension: ' : (preg_match('/\bpost[- ]?cruise\b/i', $it0['text']) ? 'Post-Cruise Extension: ' : '')) . $dp;
        foreach (\LTI\ScheduleRules::extHotels(array_merge((array)($m['addOns'] ?? []), $itL)) as $eh) if ($eh['when'] !== '' && !$xh[$eh['when']]) $xh[$eh['when']] = $eh['hotel'];
        foreach ($m['itinerary'] as $it) { $i = (int)round((strtotime($it['date']) - strtotime($m['start'])) / 86400); if (!isset($days[$i])) continue; $day = $days[$i]; $t = $it['text']; $loc = '';
            $side = preg_match('/\bpre[- ]?cruise\b/i', $t) || (!empty($m['embarkDate']) && $it['date'] < $m['embarkDate']) ? 'pre' : (preg_match('/\bpost[- ]?cruise\b/i', $t) || (!empty($m['disembarkDate']) && $it['date'] > $m['disembarkDate']) ? 'post' : '');
            if ($side !== '' && $xh[$side] && !preg_match('/^(Depart|Arrive|Transfer)\b/i', $t) && mb_stripos($t, $xh[$side]) === false) $t .= ' · ' . $xh[$side];
            if (preg_match('/^(Depart|Arrive)\b/i', $t)) $type = 'flight';
            elseif (preg_match('/^Transfer\b/i', $t)) $type = 'transfer';
            elseif (preg_match('/^(Embark|Disembark)\s+In\s+(.+?)(?:\s+on\s+(.+))?$/i', $t, $x)) { $type = 'cruise'; $loc = trim($x[2]); $t = ucfirst(strtolower($x[1])) . ' in ' . $loc . (!empty($x[3]) ? ' · ' . preg_replace_callback('/\b(\w)(\w*)/', function ($w) { return strtoupper($w[1]) . strtolower($w[2]); }, $x[3]) : ''); }
            else { $type = 'cruise'; if (!preg_match('/sailing/i', $t)) $loc = $t; }
            if (isset($have[$day['id']][self::norm($t)])) continue;
            $d = $loc !== '' ? ($desc[self::norm((string)strtok($loc, ','))] ?? null) : null; $note = trim(implode(' · ', array_filter([$it['detail'], preg_match('/^Embark/i', $t) && $m['embarkTime'] ? 'Embarkation from ' . $m['embarkTime'] : ''])));
            Db::exec('INSERT INTO itinerary_activities (day_id, activity_type, title, description, location, confirmation_number, client_note, details_json, sort_order) VALUES (?,?,?,?,?,?,?,?,?)',
                [$day['id'], $type, mb_substr($t, 0, 190), $d, $loc !== '' ? mb_substr($loc, 0, 190) : null, $type === 'cruise' && preg_match('/^Embark/i', $t) ? $m['bookingNumber'] : null, $note ?: null, json_encode(['source' => 'Viking statement ' . $m['bookingNumber'], 'supplier' => $type === 'cruise' ? 'Viking' : '']), $so[$i] = ($so[$i] ?? 0) + 1]);
            $have[$day['id']][self::norm($t)] = 1; $items++;
            if ($loc === '' && $type === 'flight' && !isset($titled[$i]) && preg_match('/^Day \d+$/', (string)$day['title'])) { Db::exec('UPDATE itinerary_days SET title=? WHERE id=?', ['Travel day', $day['id']]); $day['title'] = 'Travel day'; }
            if ($loc !== '' && !isset($titled[$i])) { Db::exec('UPDATE itinerary_days SET title=? WHERE id=?', [mb_substr($loc, 0, 190), $day['id']]); $titled[$i] = 1; } }
        $lib = $tpl ? self::libraryItems($oid, $days, $have, $m, $tpl) : 0; $items += $lib;
        self::linkTemplate($tid, $tpl);
        Db::exec('UPDATE trips SET itinerary_rev=itinerary_rev+1, updated_at=UTC_TIMESTAMP() WHERE id=?', [$tid]);
        return ['days' => $n, 'items' => $items, 'libraryItems' => $lib, 'name' => $m['cruiseName']]; }
    /** 1.11.17: the Library itinerary's excursions, notes and photos go on the matching cruise day (its day 1 is the embarkation day). */
    private static function libraryItems(int $oid, array $days, array &$have, array $m, array $tpl): int {
        $tdays = array_values((json_decode((string)$tpl['body_json'], true) ?: [])['days'] ?? []); if (!$tdays || !$m['start']) return 0;
        $off = $m['embarkDate'] ? (int)round((strtotime($m['embarkDate']) - strtotime($m['start'])) / 86400) : 0; $n = 0;
        foreach ($tdays as $k => $td) { $i = $off + $k; if (!isset($days[$i])) continue; $day = $days[$i]; $so = (int)(Db::one('SELECT COALESCE(MAX(sort_order),0) n FROM itinerary_activities WHERE day_id=?', [$day['id']])['n'] ?? 0);
            foreach ((array)($td['items'] ?? []) as $it) { if (!is_array($it) || mb_strtolower((string)($it['type'] ?? '')) === 'port') continue; $t = trim((string)($it['title'] ?? '')); if ($t === '' || isset($have[$day['id']][self::norm($t)])) continue;
                $type = in_array($it['type'] ?? '', ItineraryController::TYPES, true) ? (string)$it['type'] : 'excursion'; $det = ['source' => 'Library: ' . $tpl['title'], 'libraryTemplateId' => (int)$tpl['id']];
                foreach (['photos', 'photo', 'image', 'imageUrl', 'videos', 'video'] as $pk) if (!empty($it[$pk])) $det[$pk] = $it[$pk];
                Db::exec('INSERT INTO itinerary_activities (day_id, activity_type, title, description, location, client_note, details_json, sort_order) VALUES (?,?,?,?,?,?,?,?)',
                    [$day['id'], $type, mb_substr($t, 0, 190), (string)($it['description'] ?? '') ?: null, mb_substr((string)($it['place'] ?? ''), 0, 190) ?: null, (string)($it['notes'] ?? '') ?: null, json_encode($det, JSON_UNESCAPED_UNICODE), ++$so]);
                $have[$day['id']][self::norm($t)] = 1; $n++; } }
        return $n; }
    /** The trip keeps one Library itinerary link (cover photo, overview, videos); a different choice replaces it. */
    private static function linkTemplate(int $tid, ?array $tpl): void { if (!Db::hasTable('content_template_usage')) return;
        Db::exec('DELETE FROM content_template_usage WHERE trip_id=? AND activity_id IS NULL AND template_id IN (SELECT id FROM content_templates WHERE kind=\'itinerary\')', [$tid]);
        if ($tpl) Db::exec('INSERT INTO content_template_usage (template_id, trip_id, activity_id, used_by, created_at) VALUES (?,?,NULL,NULL,UTC_TIMESTAMP())', [(int)$tpl['id'], $tid]); }
    /** 1.11.17: the Library itinerary named exactly as the statement's cruise. Library names carry the route after a dash
     *  ("Grand European Tour - Budapest to Amsterdam"): the part before the dash must equal the cruise name, and when the route is known it
     *  must run from the embarkation port to the disembarkation port. No exact name, no link: staff pick one on the review screen. */
    public static function exactTemplate(string $cruise, string $from = '', string $to = ''): array {
        $key = function (string $x) { $x = str_replace(['–', '—', '’', '‘'], ['-', '-', "'", "'"], mb_strtolower($x)); return trim((string)preg_replace('/\s+/u', ' ', $x)); };
        $city = function (string $p) { return trim((string)preg_replace('/\s*[(,].*$/u', '', mb_strtolower($p))); };
        $want = $key($cruise); $out = ['tpl' => null, 'candidates' => [], 'suggestions' => []]; if ($want === '') return $out; $same = [];
        foreach (Db::all("SELECT id, title, body_json FROM content_templates WHERE kind='itinerary' AND status<>'archived' ORDER BY id") as $t) {
            $title = (string)$t['title']; $head = $title; $route = '';
            if (preg_match('/^(.*?)\s*-\s*((?:[^-]*\bto\b|roundtrip\b)[^-]*)$/iu', $title, $x)) { $head = $x[1]; $route = mb_strtolower($x[2]); }
            if ($key($head) !== $want && $key($title) !== $want) continue;
            $b = json_decode((string)$t['body_json'], true) ?: []; $rich = 0; foreach ((array)($b['days'] ?? []) as $d) foreach ((array)($d['items'] ?? []) as $it) $rich += 1 + (int)(trim((string)($it['description'] ?? '')) !== '');
            $same[] = $t + ['route' => $route, 'rich' => $rich]; }
        $out['candidates'] = array_map(function ($t) { return ['id' => (int)$t['id'], 'title' => $t['title']]; }, $same);
        $fc = $city($from); $tc = $city($to);
        $fit = array_values(array_filter($same, function ($t) use ($fc, $tc) { if ($t['route'] === '' || ($fc === '' && $tc === '')) return true; $p = preg_split('/\s+to\s+/u', $t['route']); $a = trim($p[0] ?? ''); $z = trim($p[1] ?? '');
            if (strpos($t['route'], 'roundtrip') !== false) return $fc === '' || strpos($t['route'], $fc) !== false; return ($fc === '' || strpos($a, $fc) !== false) && ($tc === '' || strpos($z, $tc) !== false); }));
        usort($fit, function ($a, $b) { return $b['rich'] <=> $a['rich'] ?: $a['id'] <=> $b['id']; }); // the same name and route twice (two copies): the fuller one
        if ($fit) $out['tpl'] = ['id' => (int)$fit[0]['id'], 'title' => $fit[0]['title'], 'body_json' => $fit[0]['body_json']];
        elseif (!$same) { $g = ImportRepair::findTemplate($cruise, $cruise, $from, $to, 0); if ($g) $out['suggestions'][] = ['id' => (int)$g['id'], 'title' => $g['title']]; }
        return $out; }
    const INITIAL_PAYMENT = '50.00';
    /** 1.11.17: every imported statement records one automatic $50 initial payment on its booking. Record only: no card is charged and
     *  nothing is sent. The key is the booking, so a revised statement for the same booking never adds a second one. */
    /** 1.11.42: no automatic payment when the statement already lists payments made to Viking (they ARE the deposit) or shows nothing
     *  left to pay; and it is never more than what is left on the grand total, so Paid can never go above the total. */
    public static function initialPaymentSkip(array $m): ?string {
        if (isset($m['paid']) && $m['paid'] !== null && (float)$m['paid'] > 0.005) return 'The statement already lists the payments made to Viking (' . number_format((float)$m['paid'], 2) . '), so no automatic payment is added.';
        if (isset($m['balance']) && $m['balance'] !== null && (float)$m['balance'] <= 0.005) return 'The statement shows nothing left to pay, so no automatic payment is added.';
        return null; }
    public static function initialPaymentAmount(array $m): string { $a = (float)self::INITIAL_PAYMENT;
        if (isset($m['total']) && $m['total'] !== null) $a = min($a, max(0.0, (float)$m['total'] - (float)($m['paid'] ?? 0)));
        return number_format($a, 2, '.', ''); }
    private static function initialPayment(int $bid, int $tripId, ?int $contactId, string $ccy, string $num, int $uid, array $m = []): array {
        $key = 'auto-initial:' . $bid; if ($p = Db::one('SELECT id, amount, received_on FROM payments WHERE idempotency_key=?', [$key])) return ['id' => (int)$p['id'], 'amount' => $p['amount'], 'receivedOn' => $p['received_on'], 'created' => false];
        if ($why = self::initialPaymentSkip($m)) return ['id' => null, 'amount' => '0.00', 'receivedOn' => null, 'created' => false, 'skipped' => $why];
        $amt = self::initialPaymentAmount($m); if ((float)$amt <= 0) return ['id' => null, 'amount' => '0.00', 'receivedOn' => null, 'created' => false, 'skipped' => 'Nothing is left to pay on the grand total.'];
        $ccy = Db::one('SELECT code FROM currencies WHERE code=?', [$ccy]) ? $ccy : 'USD'; $on = \LTI\Workflow::agencyToday(); $bcol = Db::hasColumn('payments', 'booking_id');
        $id = Db::insert('INSERT INTO payments (invoice_id, contact_id, trip_id' . ($bcol ? ', booking_id' : '') . ", amount, currency, method, reference, received_on, notes, status, verification, idempotency_key, recorded_by, created_at) VALUES (NULL,?,?" . ($bcol ? ',?' : '') . ",?,?,'other',?,?,?,'recorded','unverified',?,?,UTC_TIMESTAMP())",
            array_merge([$contactId, $tripId], $bcol ? [$bid] : [], [$amt, $ccy, 'Viking ' . $num, $on, 'Initial payment (auto)', $key, $uid]));
        Audit::log($uid, 'payment.initial_auto', 'payment', $id, ['bookingId' => $bid, 'tripId' => $tripId, 'amount' => $amt, 'currency' => $ccy]);
        return ['id' => $id, 'amount' => $amt, 'receivedOn' => $on, 'created' => true]; }
    private static function initialPaymentInfo(int $bid, array $m): array { $p = $bid ? Db::one('SELECT amount, received_on FROM payments WHERE idempotency_key=?', ['auto-initial:' . $bid]) : null;
        $skip = $p ? null : self::initialPaymentSkip($m);
        return ['amount' => self::initialPaymentAmount($m), 'currency' => $m['currency'], 'label' => 'Initial payment (auto)', 'already' => $p ? ['amount' => $p['amount'], 'receivedOn' => $p['received_on']] : null, 'willRecord' => !$p && !$skip && $m['hasStatement'] && (float)self::initialPaymentAmount($m) > 0, 'skipped' => $skip]; }
}
