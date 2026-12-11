<?php
declare(strict_types=1);
namespace LTI;
/** Allowlisted placeholder renderer: {{group.field}} only. No expressions, code or filters are ever evaluated. */
final class Template {
    const VARS = ['contact.first_name' => 'Contact first name', 'contact.last_name' => 'Contact last name', 'trip.name' => 'Trip name', 'trip.departure_date' => 'Trip departure date', 'trip.start_date' => 'Trip start date', 'trip.end_date' => 'Trip end date', 'trip.destination' => 'Trip destination', 'trip.link' => 'Client portal link',
        'booking.reference' => 'Booking reference', 'invoice.number' => 'Invoice number', 'invoice.balance' => 'Invoice balance (with currency)', 'advisor.name' => 'Assigned advisor name', 'agency.name' => 'Agency name', 'agency.phone' => 'Agency phone', 'agency.seller_of_travel' => 'Seller of Travel registration numbers',
        'trip.return_date' => 'Trip return date', 'trip.month' => 'Month of departure', 'booking.confirmation' => 'Supplier confirmation number', 'booking.ship' => 'Ship name (without "Viking")', 'booking.cruise_name' => 'Cruise / itinerary name',
        'booking.stateroom' => 'Stateroom number', 'booking.category' => 'Stateroom category', 'booking.embark_port' => 'Embarkation port', 'booking.disembark_port' => 'Disembarkation port', 'booking.nights' => 'Cruise nights',
        'booking.final_payment_date' => 'Final payment date', 'booking.balance' => 'Balance due', 'booking.deposit' => 'Deposit amount', 'booking.total' => 'Booking total'];
    /** Tern's agency templates use "(First Name)" style blanks that an advisor filled by hand. These map to real fields. */
    const TERN = ['(First Name)' => 'contact.first_name', '(Trip Name)' => 'trip.name', '(Ship Name)' => 'booking.ship', '(Last Name)' => 'contact.last_name', '(Itinerary Name)' => 'booking.cruise_name', '(Departure Date)' => 'trip.departure_date', '(Return Date)' => 'trip.return_date',
        '(Ship)' => 'booking.ship', '(Category Name)' => 'booking.category', '(Cabin Number)' => 'booking.stateroom', 'Cabin (Number)' => 'Cabin {{booking.stateroom}}', '(Confirmation Number)' => 'booking.confirmation',
        '(Final Payment Date)' => 'booking.final_payment_date', '(Final Payment Due Date)' => 'booking.final_payment_date', '(Due Date)' => 'booking.final_payment_date', '(Balance Amount)' => 'booking.balance', 'Balance due: (Amount)' => 'Balance due: {{booking.balance}}',
        '(Embarkation City)' => 'booking.embark_port', 'Embarkation: (Port)' => 'Embarkation: {{booking.embark_port}}', '(Destination)' => 'trip.destination', '(Month)' => 'trip.month', '(Phone)' => 'agency.phone'];
    public static function fromTern(string $text): string {
        foreach (self::TERN as $k => $v) { $to = strpos($v, '{{') !== false ? $v : '{{' . $v . '}}'; $text = str_replace($k, $to, $text);
            // the same placeholders written with square brackets, e.g. "[Departure Date]"
            if ($k[0] === '(' && substr($k, -1) === ')') $text = str_ireplace('[' . substr($k, 1, -1) . ']', $to, $text); }
        /* 1.11.55: a field's name typed by hand in square brackets ("[Invoice number]", "[Balance due]", "[Ship name]") is that field, as if picked from Insert field */
        $text = self::typedFields($text);
        /* 1.11.53: amounts already carry their "$" ("$6,462.08"), so a "$" typed in front of the field ("${{booking.balance}}") is dropped: never "$$" */
        return (string)preg_replace('/\$\s*(\{\{\s*(?:booking\.(?:balance|deposit|total)|invoice\.balance)\s*\}\})/', '$1', $text); }
    public static function typedFields(string $text): string { if (strpos($text, '[') === false) return $text; static $map = null;
        if ($map === null) { $map = []; foreach (self::VARS as $k => $label) { $l = mb_strtolower(trim((string)$label)); $map[$l] = $k; $short = trim((string)preg_replace('/\s*\([^)]*\)\s*$/', '', $l)); if ($short !== '' && !isset($map[$short])) $map[$short] = $k; } }
        return (string)preg_replace_callback('/\[([A-Za-z][A-Za-z0-9 \/\-]{1,60})\]/', function ($m) use ($map) { $l = mb_strtolower(trim((string)preg_replace('/\s+/', ' ', $m[1]))); return isset($map[$l]) ? '{{' . $map[$l] . '}}' : $m[0]; }, $text); }
    /** 1.11.41: real names that contain brackets are not blanks: the trip name and destination, the client's name and the bracket parts of
     *  Library itinerary titles such as "(Civitavecchia)". Placeholders like "(Hotel Name)" are still caught. */
    public static function knownOut(string $t, ?int $tripId, ?int $contactId): string { $k = [];
        if ($tripId) { $r = Db::one('SELECT name, destination FROM trips WHERE id=?', [$tripId]); if ($r) { $k[] = (string)$r['name']; $k[] = (string)$r['destination']; } }
        if ($contactId) { $r = Db::one('SELECT first_name, last_name FROM contacts WHERE id=?', [$contactId]); if ($r) $k[] = trim($r['first_name'] . ' ' . (string)$r['last_name']); }
        foreach (Db::all("SELECT DISTINCT title FROM content_templates WHERE kind='itinerary' AND (title LIKE '%(%' OR title LIKE '%[%')") as $r) {
            $k[] = (string)$r['title']; if (preg_match_all('/[\(\[][^()\[\]]{1,60}[\)\]]/', (string)$r['title'], $m)) foreach ($m[0] as $x) $k[] = $x; }
        $k = array_values(array_unique(array_filter($k, function ($x) { return trim($x) !== '' && (strpos($x, '(') !== false || strpos($x, '[') !== false); })));
        usort($k, function ($a, $b) { return strlen($b) - strlen($a); });
        return $k ? str_replace($k, '', $t) : $t; }
    /** Blanks still left for a person to fill, e.g. "(Hotel Name)". */
    public static function blanks(string $text): array {
        $text = (string)preg_replace('#!\[[^\]\n]*\](?:\(https://[^\s)]+\))+#', '', $text); // a photo line is not a blank
        if (strpos($text, '§IDEAS§') !== false) return ['the Next Voyage Ideas (pick Library itineraries on the trip)'];
        $text = (string)preg_replace('/(?:^|\n\n)(?:[^\n]+\n)*?### [^\n]*(?:\n[^\n]+)*/', "\n\n", $text); /* 1.11.53: a picked Next Voyage idea (### name, dates, ports like "Taormina (Messina)") is real Library text, not a blank */
        preg_match_all('/\((?:[a-z]+ ){0,2}(?:guidance|details|list|insert|add|describe|summary|routing|numbers|information|info|suggestions|recommendations)\b[^:()]{0,20}:[^()]{3,160}\)|\([A-Z][a-z]+(?:,\s*[a-z][a-z ]+){2,6}\)|\((?:local|destination|the local) currency\)|\((?:[A-Z][A-Za-z#\/+]*)(?: [A-Za-z0-9#\/+]+){0,4}\)|\[(?:[A-Z][A-Za-z#\/+]*)(?: [A-Za-z0-9#\/+]+){0,4}\]|\(\s*\d+\s*days?\b[^()]{0,60}\)/', $text, $m);
        return array_values(array_unique($m[0])); }
    /** Stored template bodies may be HTML (from the importer); outgoing bodies are plain text that the mailer escapes. */
    public static function plain(string $html): string { if (strpos($html, '<') === false && strpos($html, '&') === false) return $html; $t = preg_replace(['#<br\s*/?>#i', '#</p>\s*#i', '#</(div|li|h\d)>#i'], ["\n", "\n\n", "\n"], $html); return trim(html_entity_decode(strip_tags((string)$t), ENT_QUOTES | ENT_HTML5, 'UTF-8')); }
    const ALIASES = ['client.first_name' => 'contact.first_name', 'client.last_name' => 'contact.last_name'];   // used by the Revision 27 sample templates
    public static function tokens(string $text): array { preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/', $text, $m); return $m[1]; }
    /** Unknown or malformed placeholders -> list of problems (empty when valid). */
    public static function validate(string $text): array {
        $bad = []; foreach (self::tokens($text) as $t) { $k = self::ALIASES[$t] ?? $t; if (!isset(self::VARS[$k])) $bad[] = '{{' . $t . '}}'; }
        if (preg_match('/\{\{[^}]*$|<\?|<script/i', $text)) $bad[] = 'unclosed placeholder or executable markup';
        return array_values(array_unique($bad));
    }
    /** Build values for the linked records (caller has already checked the user may see them). */
    public static function context(?int $contactId, ?int $tripId, ?int $bookingId, ?int $invoiceId): array {
        $v = ['agency.name' => (string)(Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='agency_name'")['v'] ?? 'Luxury Travel Institute')];
        if ($bookingId && ($b = Db::one('SELECT reference, trip_id FROM bookings WHERE id=?', [$bookingId]))) { $v['booking.reference'] = $b['reference']; $tripId = $tripId ?: (int)$b['trip_id']; }
        /* 1.11.53: an email on a trip without a picked invoice uses the trip's open client invoice (the newest with a balance, else the newest issued) */
        if (!$invoiceId && $tripId && Db::hasTable('invoices')) { $ik = Db::hasColumn('invoices', 'kind') ? " AND COALESCE(kind,'standard')<>'commission'" : ''; $ir = Db::hasColumn('invoices', 'recipient_type') ? " AND COALESCE(recipient_type,'client')='client'" : '';
            $oi = Db::one("SELECT id FROM invoices WHERE trip_id=? AND status NOT IN ('draft','void')$ik$ir ORDER BY (balance > 0) DESC, id DESC LIMIT 1", [$tripId]); if ($oi) $invoiceId = (int)$oi['id']; }
        if ($invoiceId && ($i = Db::one('SELECT number, balance, currency, trip_id, contact_id FROM invoices WHERE id=?', [$invoiceId]))) { $v['invoice.number'] = $i['number']; $v['invoice.balance'] = self::money((float)$i['balance'], (string)$i['currency']); /* 1.11.53: "$4,462.08" like every other amount (was "USD 4462.08") */ $tripId = $tripId ?: ($i['trip_id'] ? (int)$i['trip_id'] : null); $contactId = $contactId ?: ($i['contact_id'] ? (int)$i['contact_id'] : null); }
        if ($tripId && ($t = Db::one('SELECT t.name, t.start_date, t.end_date, t.destination, t.primary_contact_id, u.full_name advisor FROM trips t LEFT JOIN users u ON u.id=t.owner_id WHERE t.id=?', [$tripId]))) { $v['trip.name'] = $t['name']; if ($t['start_date']) { $v['trip.departure_date'] = $v['trip.start_date'] = date('F j, Y', strtotime($t['start_date'])); } if ($t['end_date']) $v['trip.end_date'] = date('F j, Y', strtotime($t['end_date'])); if ($t['destination']) $v['trip.destination'] = $t['destination']; if (!empty($GLOBALS['LTI_CFG']['app_url'])) $v['trip.link'] = rtrim($GLOBALS['LTI_CFG']['app_url'], '/') . '/#/portal'; if ($t['advisor']) $v['advisor.name'] = $t['advisor']; $contactId = $contactId ?: ($t['primary_contact_id'] ? (int)$t['primary_contact_id'] : null); }
        if ($tripId && empty($v['booking.confirmation'])) { $b = $bookingId ? Db::one('SELECT * FROM bookings WHERE id=?', [$bookingId]) : Db::one("SELECT * FROM bookings WHERE trip_id=? AND status<>'cancelled' ORDER BY (booking_type='cruise') DESC, (details_json IS NULL), id LIMIT 1", [$tripId]); /* 1.11.53: a trip with only a tour / hotel / other booking too */ if ($b) { $bv = self::bookingVars($b); foreach (['trip.departure_date', 'trip.return_date'] as $kk) if (isset($bv[$kk])) $v[$kk] = $bv[$kk]; $v += $bv; $shipDates = isset($bv['trip.return_date']); } }
        $ph = Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='agency_phone'"); if ($ph && $ph['v'] !== '') $v['agency.phone'] = $ph['v'];
        if (class_exists(\LTI\Controllers\SettingsController::class) && ($sot = \LTI\Controllers\SettingsController::sellerOfTravelText()) !== '') $v['agency.seller_of_travel'] = $sot;
        $t = $t ?? null; if (!empty($t['start_date'])) $v['trip.month'] = date('F', strtotime($t['start_date'])); if (!empty($t['end_date']) && empty($shipDates)) $v['trip.return_date'] = date('F j, Y', strtotime($t['end_date']));
        /* 1.11.53: values every trip has, for trips entered by hand (no statement): the cruise / itinerary name and destination from the trip,
           the final payment date from the payment schedule */
        if ($tripId && !empty($t)) { $nm = trim((string)($t['destination'] ?: $t['name']));
            if (!$t['destination'] && !empty($t['primary_contact_id']) && ($pc = Db::one('SELECT first_name, last_name FROM contacts WHERE id=?', [(int)$t['primary_contact_id']]))) { $cn = trim($pc['first_name'] . ' ' . $pc['last_name']); if ($cn !== '') $nm = trim((string)preg_replace('/\s+[-–—]\s+' . preg_quote($cn, '/') . '\s*$/iu', '', $nm)); } /* "Greek Isles - Robert Testrosa" -> "Greek Isles" */ if (empty($v['booking.cruise_name']) && $nm !== '') $v['booking.cruise_name'] = $nm; if (empty($v['trip.destination']) && $nm !== '') $v['trip.destination'] = $nm;
            if (empty($v['booking.final_payment_date']) && Db::hasTable('payment_schedules') && ($ps = Db::one("SELECT MAX(due_date) d FROM payment_schedules WHERE trip_id=? AND status IN ('scheduled','partially_paid')", [$tripId])) && !empty($ps['d'])) $v['booking.final_payment_date'] = date('F j, Y', strtotime((string)$ps['d'])); }
        if ($contactId && ($c = Db::one('SELECT c.first_name, c.last_name, u.full_name advisor FROM contacts c LEFT JOIN users u ON u.id=c.assigned_to WHERE c.id=?', [$contactId]))) { $v['contact.first_name'] = $c['first_name']; $v['contact.last_name'] = (string)$c['last_name']; if (empty($v['advisor.name']) && $c['advisor']) $v['advisor.name'] = $c['advisor']; }
        return $v;
    }
    /** booking.* values from a booking row (details_json is written by the statement import). */
    public static function bookingVars(array $b): array { $d = isset($b['details_json']) && $b['details_json'] ? (json_decode((string)$b['details_json'], true) ?: []) : []; $cur = (string)($b['currency'] ?? 'USD'); $v = [];
        if (!empty($b['confirmation_number'])) $v['booking.confirmation'] = (string)$b['confirmation_number'];
        foreach (['ship' => 'booking.ship', 'cruiseName' => 'booking.cruise_name', 'stateroom' => 'booking.stateroom', 'category' => 'booking.category', 'embarkPort' => 'booking.embark_port', 'disembarkPort' => 'booking.disembark_port', 'nights' => 'booking.nights'] as $k => $key)
            if (isset($d[$k]) && $d[$k] !== '' && $d[$k] !== null) $v[$key] = $k === 'ship' ? preg_replace('/^Viking\s+/i', '', (string)$d[$k]) : ($k === 'category' ? ucwords(strtolower((string)$d[$k])) : (string)$d[$k]);
        if (!empty($d['finalPaymentDate'])) $v['booking.final_payment_date'] = date('F j, Y', strtotime($d['finalPaymentDate']));
        // 1.11.48: for a cruise the departure / return dates in emails are the ship's embarkation and disembarkation (not the flight dates)
        if (!empty($d['embarkDate'])) $v['trip.departure_date'] = date('F j, Y', strtotime($d['embarkDate'])); if (!empty($d['disembarkDate'])) $v['trip.return_date'] = date('F j, Y', strtotime($d['disembarkDate']));
        foreach (['balance' => 'booking.balance', 'deposit' => 'booking.deposit', 'total' => 'booking.total'] as $k => $key) if (isset($d[$k]) && $d[$k] !== null) $v[$key] = self::money((float)$d[$k], $cur);
        /* 1.11.53: [Balance due] follows the client payments recorded in LTI (the same figure as the booking's Balance due), not only the statement */
        if (!empty($b['id']) && class_exists(\LTI\Controllers\BookingController::class) && (isset($d['balance']) || (float)($b['amount'] ?? 0) > 0)) { $pf = \LTI\Controllers\BookingController::paidFor((int)$b['id']); $v['booking.balance'] = self::money((float)$pf['balanceDue'], $cur); }
        if (empty($v['booking.total']) && (float)($b['amount'] ?? 0) > 0) $v['booking.total'] = self::money((float)$b['amount'], $cur);
        return $v; }
    /** "$1,234.50" for US dollars, "EUR 1,234.50" otherwise (never "$$" or "USD $"). */
    public static function money(float $a, string $cur): string { $cur = strtoupper(trim($cur)) ?: 'USD'; return ($cur === 'USD' ? '$' : $cur . ' ') . number_format($a, 2); }
    /** Returns [renderedText, missing[]]. Values are inserted as plain text; HTML is produced later by escaping. */
    public static function render(string $text, array $ctx): array {
        $text = self::fromTern($text); $missing = [];
        $out = preg_replace_callback('/\{\{\s*([^{}]*?)\s*\}\}/', function ($m) use ($ctx, &$missing) { $k = self::ALIASES[$m[1]] ?? $m[1]; if (!isset(self::VARS[$k])) { $missing[] = $m[1]; return ''; } if (!isset($ctx[$k]) || $ctx[$k] === '') { $missing[] = $k; return ''; } return str_replace(["\r", "\0"], '', (string)$ctx[$k]); }, $text);
        return [$out, array_values(array_unique($missing))];
    }
    /** Email body as HTML: tidy spacing (one blank line between paragraphs, no runs of empty lines), real paragraphs and lists,
     *  clickable links, planningourcruise.com highlighted, and the agency footer with the planningourcruise QR code (cid:poc-qr) when one is given. */
    public static function html(string $plain, bool $qr = false): string {
        $t = str_replace(["\r\n", "\r"], "\n", $plain);
        $t = preg_replace('/[ \t\x{00A0}]+$/mu', '', $t); $t = preg_replace('/^[ \t\x{00A0}]+$/mu', '', (string)$t);
        $t = trim((string)preg_replace('/\n{3,}/', "\n\n", (string)$t));
        $out = '';
        $bullet = '/^\s*(?:[-•*·]|\d+[.)])\s+/u';
        foreach (preg_split('/\n{2,}/', $t) as $para) { $text = []; $list = [];
            $flushT = function () use (&$text, &$out) { if ($text) { $out .= '<p style="margin:0 0 16px">' . implode('<br>', array_map([self::class, 'inline'], $text)) . '</p>'; $text = []; } };
            $flushL = function () use (&$list, &$out) { if ($list) { $out .= '<ul style="margin:0 0 16px;padding-left:22px">' . implode('', array_map(function ($l) { return '<li style="margin:0 0 6px">' . self::inline($l) . '</li>'; }, $list)) . '</ul>'; $list = []; } };
            foreach (explode("\n", $para) as $l) {
                // 1.11.27: "![name](https://…)" is a photo and "### Name" a heading (Next Voyage Ideas)
                if (preg_match('#^\s*!\[([^\]]*)\]((?:\(https://[^\s)]+\)){2,3})\s*$#', $l, $im3)) { $flushT(); $flushL(); preg_match_all('#\((https://[^\s)]+)\)#', $im3[2], $us); $w = (int)floor(100 / count($us[1]));
                    $out .= '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;max-width:560px;border-collapse:collapse;margin:0 0 10px"><tr>' . implode('', array_map(function ($u) use ($im3, $w) { return '<td style="width:' . $w . '%;padding:0 3px 0 0"><img src="' . htmlspecialchars($u, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($im3[1], ENT_QUOTES, 'UTF-8') . '" width="180" style="display:block;width:100%;height:auto;border-radius:6px"></td>'; }, $us[1])) . '</tr></table>'; continue; } // 1.11.33: 3 photos
                if (preg_match('#^\s*!\[([^\]]*)\]\((https://[^\s)]+)\)\s*$#', $l, $im)) { $flushT(); $flushL(); $out .= '<img src="' . htmlspecialchars($im[2], ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($im[1], ENT_QUOTES, 'UTF-8') . '" width="560" style="display:block;width:100%;max-width:560px;height:auto;border-radius:8px;margin:0 0 10px">'; continue; }
                if (preg_match('/^\s*###\s+(.+)$/', $l, $hm)) { $flushT(); $flushL(); $out .= '<p style="margin:0 0 4px;font-size:12pt;font-weight:bold;color:#0B1F3A">' . self::inline($hm[1]) . '</p>'; continue; }
                if (preg_match($bullet, $l)) { $flushT(); $list[] = (string)preg_replace($bullet, '', $l); } else { $flushL(); $text[] = $l; } }
            $flushT(); $flushL(); }
        $foot = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:26px 0 0;width:100%;border-collapse:collapse"><tr><td style="background:#0B1F3A;border-radius:10px;padding:16px 18px;color:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5">'
            . ($qr ? '<img src="cid:poc-qr" alt="QR code for planningourcruise.com" width="96" height="96" style="float:right;margin:0 0 0 14px;border-radius:6px;background:#ffffff;padding:4px">' : '')
            . '<b style="color:#E9C979;font-size:15px">Planning your next cruise?</b><br>Scan the code or visit <a href="https://planningourcruise.com" style="color:#E9C979;font-weight:bold">planningourcruise.com</a> to tell us where you would like to go next.</td></tr></table>';
        return '<div style="background:#F4F7FB;padding:24px 12px"><div style="max-width:620px;margin:0 auto;background:#ffffff;border-radius:12px;padding:28px 28px 24px;font-family:Rockwell,\'Rockwell Nova\',\'Roboto Slab\',Georgia,serif;font-size:12pt;line-height:1.55;color:#1d2433">' . $out . $foot . '</div></div>';
    }
    /** 1.11.32: key details in bold — the value after a short label ("Stateroom: 203"), dates, amounts, times, phone numbers,
     *  booking/confirmation numbers and anything written as **text**. Links are protected first so they are never changed. */
    const MONTHS = '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|June?|July?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)';
    public static function boldDetails(string $h): string {
        $keep = []; $hold = function ($html) use (&$keep) { $keep[] = $html; return "\x01" . (count($keep) - 1) . "\x02"; };
        $h = (string)preg_replace_callback('#<a [^>]*>.*?</a>#s', function ($m) use ($hold) { return $hold($m[0]); }, $h);
        $h = (string)preg_replace_callback('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', function ($m) use ($hold) { return $hold('<b>' . $m[1] . '</b>'); }, $h);
        // "Label: value" lines (Ship, Stateroom, Confirmation number, Balance due, Embarkation…): the whole value is bold
        if (preg_match('/^([A-Z][A-Za-z0-9 \/().,&;#\'’-]{1,44}?):[ \t]+(\S.{0,110})$/u', $h, $m) && strpos($m[1], '. ') === false && !preg_match('/^(Dear|Hi|Hello|Note|Please|P\.S|PS)\b/i', $m[1]) && strpos($m[2], "\x01") === false && !preg_match('/^\p{Ll}/u', $m[2]) && !preg_match('/[.!?]\s+\S.*[.!?]$/u', $m[2])) {
            $v = rtrim($m[2], '.,;'); $h = $m[1] . ': ' . $hold('<b>' . $v . '</b>') . substr($m[2], strlen($v)); }
        $M = self::MONTHS; $day = '\d{1,2}(?:st|nd|rd|th)?';
        $date = '(?:(?:Mon|Tues|Wednes|Thurs|Fri|Satur|Sun)day,?\s+)?' . $M . '\.?\s+' . $day . '(?:,?\s+\d{4})?(?:\s*[–—-]\s*(?:' . $M . '\.?\s+)?' . $day . ',?\s+\d{4})?';
        $date2 = $day . '\s+' . $M . '\s+\d{4}(?:\s*[–—-]\s*' . $day . '\s+' . $M . '\s+\d{4})?';
        $money = '(?:US)?\$\s?\d{1,3}(?:,\d{3})*(?:\.\d{2})?(?!\d)|\bUSD\s?\d{1,3}(?:,\d{3})*(?:\.\d{2})?';
        $time = '\b\d{1,2}:\d{2}\s?(?:[AaPp]\.[Mm]\.|[AaPp][Mm](?![\w]))';
        $phone = '(?:\+1[\s.-]?)?\(\d{3}\)\s?\d{3}[\s.-]\d{4}(?:\s?(?:ext\.?|x)\s?\d{1,5})?|(?<![\d\w])(?:\+?1[\s.-])?\d{3}[.-]\d{3}[.-]\d{4}(?:\s?(?:ext\.?|x)\s?\d{1,5})?|\+\d{11,12}(?!\d)';
        $h = (string)preg_replace_callback('/(' . $date . '|' . $date2 . ')|(' . $money . ')|(' . $time . ')|(' . $phone . ')|(\b(?:booking|confirmation|reservation|invoice)(?:\s+(?:number|no\.?))?\s*#?\s*)(\d{5,})\b|(#)(\d{4,})\b/iu', function ($m) {
            if (isset($m[6]) && $m[6] !== '') return $m[5] . '<b>' . $m[6] . '</b>';
            if (!empty($m[7])) return '#<b>' . $m[8] . '</b>';
            return '<b>' . $m[0] . '</b>'; }, $h);
        return (string)preg_replace_callback("/\x01(\d+)\x02/", function ($m) use ($keep) { return $keep[(int)$m[1]]; }, (string)preg_replace_callback("/\x01(\d+)\x02/", function ($m) use ($keep) { return $keep[(int)$m[1]]; }, $h)); }
    /** Plain-text copy: the **markers** are dropped. */
    public static function plainText(string $t): string { $t = (string)preg_replace('#^[ \t]*!\[[^\]\n]*\](?:\(https?://[^\s)]+\))+[ \t]*\n?#m', '', $t); $t = (string)preg_replace('/^[ \t]*#{1,6}[ \t]+/m', '', $t); // 1.11.55: photos and ### headings (Next Voyage ideas)
        $t = (string)preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '$1', $t); $t = (string)preg_replace('/(^|[^*\w])\*(?=\S)([^*\n]+?)(?<=\S)\*(?![*\w])/u', '$1$2', $t); return (string)preg_replace('#\[([^\]\n]+)\]\((https?://[^\s)]+)\)#', '$1 ($2)', $t); }
    private static function inline(string $l): string {
        $h = htmlspecialchars($l, ENT_QUOTES, 'UTF-8');
        // 1.11.48: [text](https://…) links from the template editor (kept aside so the plain-URL linker below doesn't touch them)
        $keep = []; $h = (string)preg_replace_callback('#\[([^\]\n]+)\]\((https?://[^\s)]+)\)#', function ($m) use (&$keep) { $keep[] = '<a href="' . $m[2] . '" style="color:#1B3A6B">' . $m[1] . '</a>'; return "\x01L" . chr(97 + min(25, count($keep) - 1)) . "\x01"; }, $h);
        $h = (string)preg_replace_callback('#\b(https?://[^\s<]+[^\s<.,;:!?)\]])#i', function ($m) { return '<a href="' . $m[1] . '" style="color:#1B3A6B">' . $m[1] . '</a>'; }, $h);
        $h = (string)preg_replace_callback('#(?<![/\w.])((?:www\.)?planningourcruise\.com)(?![\w/])#i', function ($m) { return '<a href="https://planningourcruise.com" style="background:#FFF3D1;color:#0B1F3A;font-weight:bold;padding:1px 4px;border-radius:4px">' . $m[1] . '</a>'; }, $h);
        $h = self::boldDetails($h);
        $h = (string)preg_replace('/(^|[^*\w])\*(?=\S)([^*\n]+?)(?<=\S)\*(?![*\w])/u', '$1<em>$2</em>', $h); // *italic*
        return (string)preg_replace_callback("/\x01L([a-z])\x01/", function ($m) use ($keep) { return $keep[ord($m[1]) - 97] ?? ''; }, $h);
    }
}
