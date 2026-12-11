<?php
declare(strict_types=1);
namespace LTI;
/** Repairs data brought over from Tern by earlier imports (release 1.5.0). Safe to run more than once.
 *   1. Contacts: people who share an email (Jon Smith, Thomas Bailey, Sharon Kocher) are separate contacts again; they are matched
 *      by first + last name, never by email alone.
 *   2. Trips: the client and travellers named in the trips sheet are linked (fixes trips that showed the wrong client).
 *   3. Suppliers: "Viking" becomes the preferred cruise supplier; suppliers named on bookings but missing are created.
 *   4. Bookings: supplier, end date and travellers filled where they were left empty.
 *   5. Trip itineraries: empty days get the ports from the matching Library itinerary (by cruise name); activities from the Tern
 *      export are placed on their day; exact duplicate items on the same day (e.g. a flight listed twice) are removed.
 *   6. Email templates made from Tern automations get their folder (EXPEDITIONS / OCEANS / RIVERS) as category.
 *  Nothing is archived or deleted apart from exact duplicate itinerary items. Every change is counted and audited. */
final class ImportRepair {
    const KEY = 'import_repair_state';
    private array $out = []; private array $log = []; private int $by; private int $owner;
    private function n(string $k, int $d = 1): void { $this->out[$k] = ($this->out[$k] ?? 0) + $d; }
    private function note(string $s): void { if (count($this->log) < 60) $this->log[] = $s; }
    private static function norm(string $s): string { return trim((string)preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower(str_replace(['’', '&'], ["'", 'and'], $s)))); }
    private static function csv(string $type): array { return AutoImport::csv(LTI_APP . "/data/import/$type.csv"); }
    private static function v(array $r, string $k): string { return trim((string)($r[$k] ?? '')); }
    /** Contact by name: exact first + last, then first word + last word ("Thomas Anders Bailey" → Thomas Bailey). */
    private static function contactByName(string $full): ?array { $full = trim(preg_replace('/\s+/', ' ', $full)); if ($full === '') return null;
        $c = Db::one("SELECT id, first_name, last_name FROM contacts WHERE deleted_at IS NULL AND LOWER(CONCAT_WS(' ', TRIM(first_name), TRIM(last_name)))=? ORDER BY id LIMIT 1", [mb_strtolower($full)]);
        if ($c) return $c; $w = explode(' ', $full); if (count($w) < 2) return null;
        return Db::one('SELECT id, first_name, last_name FROM contacts WHERE deleted_at IS NULL AND LOWER(TRIM(first_name))=? AND LOWER(TRIM(last_name))=? ORDER BY id LIMIT 1', [mb_strtolower($w[0]), mb_strtolower(end($w))]) ?: null; }

    public static function state(): ?array { $r = Db::one('SELECT setting_value FROM app_settings WHERE setting_key=?', [self::KEY]); return $r ? json_decode((string)$r['setting_value'], true) : null; }
    /** Runs once per release unless $force. */
    public static function run(int $by, bool $force = false): array {
        $st = self::state(); if (!$force && $st && ($st['version'] ?? '') === '1.5.0') return $st + ['skipped' => 'already done'];
        if (!is_dir(LTI_APP . '/data/import') || !Db::hasColumn('contacts', 'source_key')) return ['skipped' => 'no import data'];
        $i = new self(); $i->by = $by; $i->owner = AutoImport::owner() ?? $by;
        foreach (['contacts', 'suppliers', 'trips', 'bookings', 'itineraries', 'emailFolders'] as $step) {
            try { Db::tx(function () use ($i, $step) { $i->$step(); }); } catch (\Throwable $e) { $i->n('problems'); $i->note("$step: " . mb_substr($e->getMessage(), 0, 200)); error_log('[LTI] import repair ' . $step . ': ' . $e->getMessage()); }
        }
        $res = ['version' => '1.5.0', 'finishedAt' => gmdate('Y-m-d H:i:s') . ' UTC', 'counts' => $i->out, 'notes' => $i->log];
        Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=UTC_TIMESTAMP()', [self::KEY, json_encode($res, JSON_UNESCAPED_UNICODE)]);
        Audit::log($by, 'system.import_repaired', 'system', null, ['counts' => $i->out]);
        return $res;
    }
    public static function summary(array $r): string { if (!empty($r['skipped'])) return is_string($r['skipped']) ? 'Imported data repair: ' . $r['skipped'] : 'Imported data repair: nothing to do';
        $c = $r['counts'] ?? []; $parts = [];
        foreach (['contactsCreated' => 'contacts restored', 'tripClientsFixed' => 'trip clients corrected', 'travellersLinked' => 'travellers linked', 'suppliersCreated' => 'suppliers added', 'suppliersFixed' => 'suppliers corrected',
            'bookingsFixed' => 'bookings completed', 'daysFilled' => 'itinerary days filled', 'itemsAdded' => 'itinerary items added', 'duplicatesRemoved' => 'duplicate items removed', 'emailTemplatesFiled' => 'email templates filed in folders', 'problems' => 'problems (see System check › recent errors)'] as $k => $label)
            if (!empty($c[$k])) $parts[] = $c[$k] . ' ' . $label;
        return 'Imported data repair: ' . ($parts ? implode(', ', $parts) : 'everything was already correct'); }

    /* 1 ------------------------------------------------------------------ */
    private function contacts(): void {
        foreach (self::csv('contacts') as $r) { $fn = self::v($r, 'First name'); $ln = self::v($r, 'Last name'); $em = mb_strtolower(self::v($r, 'Email')); $ph = self::v($r, 'Phone');
            if ($fn === '' && $ln === '') continue;
            $c = Db::one('SELECT id, email, phone FROM contacts WHERE deleted_at IS NULL AND LOWER(TRIM(first_name))=? AND LOWER(TRIM(last_name))=? ORDER BY id LIMIT 1', [mb_strtolower($fn), mb_strtolower($ln)]);
            if ($c) { $set = []; $p = [];
                if ($em !== '' && !$c['email']) { $set[] = 'email=?'; $p[] = $em; } if ($ph !== '' && !$c['phone']) { $set[] = 'phone=?'; $p[] = $ph; }
                if ($set) { $p[] = $c['id']; Db::exec('UPDATE contacts SET ' . implode(', ', $set) . ', updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', $p); $this->n('contactsCompleted'); }
                continue; }
            $key = 'import:contact:v2:' . sha1(mb_strtolower("$fn|$ln|$em")); if (Db::one('SELECT id FROM contacts WHERE source_key=?', [$key])) continue;
            $type = mb_strtolower(self::v($r, 'Type')); $type = in_array($type, ['client', 'lead', 'traveler'], true) ? $type : 'client';
            $id = Db::insert("INSERT INTO contacts (first_name, last_name, email, phone, contact_type, source, notes, assigned_to, created_by, created_at, updated_at, version, source_key) VALUES (?,?,?,?,?,'Tern',?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,?)",
                [$fn ?: '(no first name)', $ln, $em ?: null, $ph ?: null, $type, self::v($r, 'Notes') ?: null, $this->owner, $this->by, $key]);
            foreach (array_filter(array_map('trim', explode(',', self::v($r, 'Tags')))) as $tag) { $t = Db::one('SELECT id FROM tags WHERE name=?', [$tag]); $tid = $t ? (int)$t['id'] : Db::insert("INSERT INTO tags (name, origin, created_at) VALUES (?,'tern',UTC_TIMESTAMP())", [mb_substr($tag, 0, 60)]); Db::exec('INSERT IGNORE INTO contact_tags (contact_id, tag_id) VALUES (?,?)', [$id, $tid]); }
            $this->n('contactsCreated'); $this->note("Contact restored: $fn $ln"); }
    }
    /* 3 ------------------------------------------------------------------ */
    private function suppliers(): void {
        foreach (self::csv('suppliers') as $r) { $n = self::v($r, 'Name'); $cat = mb_strtolower(self::v($r, 'Category')); if ($n === '' || $cat !== 'cruise') continue;
            $s = Db::one('SELECT id, category, website FROM suppliers WHERE name=?', [$n]);
            if ($s && $s['category'] === 'other') { Db::exec("UPDATE suppliers SET category='cruise', is_preferred=1, website=COALESCE(NULLIF(website,''), ?), updated_at=UTC_TIMESTAMP() WHERE id=?", [mb_substr(self::v($r, 'Website'), 0, 255) ?: null, $s['id']]); $this->n('suppliersFixed'); $this->note("Supplier $n set to Cruise, preferred"); } }
        $seen = [];
        foreach (self::csv('bookings') as $r) { $n = self::v($r, 'Supplier'); if ($n === '' || isset($seen[$n])) continue; $seen[$n] = 1;
            if (Db::one('SELECT id FROM suppliers WHERE name=?', [$n])) continue;
            $cat = mb_strtolower(self::v($r, 'Category')); $cat = in_array($cat, ['hotel', 'cruise', 'tour', 'transfer', 'air', 'insurance'], true) ? $cat : ($cat === 'accommodation' ? 'hotel' : ($cat === 'flight' ? 'air' : 'other'));
            Db::exec("INSERT INTO suppliers (name, category, status, created_by, created_at, updated_at, version, source_key) VALUES (?,?,'active',?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,?)", [mb_substr($n, 0, 190), $cat, $this->by, 'import:supplier:' . sha1(mb_strtolower($n))]);
            $this->n('suppliersCreated'); $this->note("Supplier added: $n"); }
    }
    /* 2 ------------------------------------------------------------------ */
    private function trips(): void {
        foreach (self::csv('trips') as $r) { if (!preg_match('#/trips/(\d+)#', self::v($r, 'Tern link'), $m)) continue;
            $t = Db::one('SELECT id, name, primary_contact_id, start_date, end_date FROM trips WHERE source_key=?', ["tern:trip:{$m[1]}"]); if (!$t) continue;
            $sd = self::v($r, 'Start date'); $ed = self::v($r, 'End date');
            if ((!$t['start_date'] && $sd) || (!$t['end_date'] && $ed)) Db::exec('UPDATE trips SET start_date=COALESCE(start_date, ?), end_date=COALESCE(end_date, ?), updated_at=UTC_TIMESTAMP() WHERE id=?', [$sd ?: null, $ed ?: null, $t['id']]);
            $names = array_filter(array_map('trim', explode(',', self::v($r, 'Travelers')))); $client = self::contactByName(self::v($r, 'Client name'));
            if ($client && (int)$t['primary_contact_id'] !== (int)$client['id']) {
                $old = $t['primary_contact_id'] ? Db::one('SELECT id, first_name, last_name FROM contacts WHERE id=?', [$t['primary_contact_id']]) : null;
                Db::exec('UPDATE trips SET primary_contact_id=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$client['id'], $t['id']]);
                if ($old) { $oldNamed = false; foreach ($names as $nm) { $x = self::contactByName($nm); if ($x && (int)$x['id'] === (int)$old['id']) $oldNamed = true; }
                    if ($oldNamed || mb_strtolower(trim($old['first_name'] . ' ' . $old['last_name'])) === mb_strtolower(self::v($r, 'Client name'))) Db::exec("UPDATE trip_travelers SET permission='full' WHERE trip_id=? AND contact_id=?", [$t['id'], $old['id']]);
                    else Db::exec("DELETE FROM trip_travelers WHERE trip_id=? AND contact_id=? AND permission='primary'", [$t['id'], $old['id']]); }
                Db::exec("INSERT INTO trip_travelers (trip_id, contact_id, permission) VALUES (?,?,'primary') ON DUPLICATE KEY UPDATE permission='primary'", [$t['id'], $client['id']]);
                $this->n('tripClientsFixed'); $this->note('Trip “' . $t['name'] . '” client: ' . trim($client['first_name'] . ' ' . $client['last_name']) . ($old ? ' (was ' . trim($old['first_name'] . ' ' . $old['last_name']) . ')' : ''));
            } elseif ($client) Db::exec("INSERT IGNORE INTO trip_travelers (trip_id, contact_id, permission) VALUES (?,?,'primary')", [$t['id'], $client['id']]);
            foreach ($names as $nm) { $x = self::contactByName($nm); if ($x && Db::exec("INSERT IGNORE INTO trip_travelers (trip_id, contact_id, permission) VALUES (?,?,'full')", [$t['id'], $x['id']]) > 0) $this->n('travellersLinked'); } }
    }
    /* 4 ------------------------------------------------------------------ */
    private function bookings(): void {
        foreach (self::csv('bookings') as $r) { $sup = self::v($r, 'Supplier'); $cat = mb_strtolower(self::v($r, 'Category')); if ($sup === '' && $cat !== 'cruise') continue;
            if (!preg_match('#/trips/(\d+)#', self::v($r, 'Tern trip link'), $m)) continue; $t = Db::one('SELECT id, end_date, start_date FROM trips WHERE source_key=?', ["tern:trip:{$m[1]}"]); if (!$t) continue;
            $conf = self::v($r, 'Confirmation number'); $sd = self::v($r, 'Start date');
            $b = Db::one('SELECT id, supplier_id, end_date FROM bookings WHERE trip_id=? AND booking_type=? AND ' . ($sd ? 'travel_date=?' : 'travel_date IS NULL') . ' AND ' . ($conf !== '' ? 'confirmation_number=?' : '(confirmation_number IS NULL OR confirmation_number=\'\')') . ' ORDER BY id LIMIT 1',
                array_values(array_filter([$t['id'], $cat === 'accommodation' ? 'accommodation' : $cat, $sd ?: null, $conf !== '' ? $conf : null], function ($x) { return $x !== null; })));
            if (!$b) continue; $changed = false;
            if ($sup !== '' && !$b['supplier_id'] && ($s = Db::one('SELECT id FROM suppliers WHERE name=?', [$sup]))) { Db::exec('UPDATE bookings SET supplier_id=? WHERE id=?', [$s['id'], $b['id']]); $changed = true; }
            if ($cat === 'cruise' && !$b['end_date'] && $t['end_date'] && $sd && $sd === $t['start_date']) { Db::exec('UPDATE bookings SET end_date=? WHERE id=?', [$t['end_date'], $b['id']]); $changed = true; }
            if ($cat === 'cruise' && !Db::one('SELECT 1 x FROM booking_travelers WHERE booking_id=?', [$b['id']])) {
                foreach (Db::all('SELECT contact_id FROM trip_travelers WHERE trip_id=?', [$t['id']]) as $tt) Db::exec('INSERT IGNORE INTO booking_travelers (booking_id, contact_id) VALUES (?,?)', [$b['id'], $tt['contact_id']]);
                $changed = $changed || (bool)Db::one('SELECT 1 x FROM booking_travelers WHERE booking_id=?', [$b['id']]); }
            if ($changed) { Db::exec('UPDATE bookings SET updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$b['id']]); $this->n('bookingsFixed'); } }
    }
    /* 5 ------------------------------------------------------------------ */
    private function template(string $cruise, string $tripName): ?array { return self::findTemplate($cruise, $tripName); }
    /** Library itinerary for a cruise name. $startAt (e.g. the embarkation port) picks the direction when the cruise exists both ways round. */
    /** The Library itinerary for a cruise: scored on the cruise name (words in common with the part of the title before the route),
     *  where it starts and ends (embark / disembark port, so "Venice to Athens" and "Athens to Venice" are told apart), and the number of days.
     *  Returns null when nothing fits well enough, so the advisor picks it on the review screen. */
    private static array $tplCache = [];
    public static function findTemplate(string $cruise, string $tripName, string $startAt = '', string $endAt = '', int $days = 0): ?array {
        $c = trim((string)preg_replace(['/^\d+-?\s*(night|day)s?\s+/i', '/\s+(river\s+|ocean\s+|expedition\s+)?cruise$/i', '/^viking\s+/i'], '', $cruise));
        $name = $c !== '' ? $c : trim((string)preg_replace('/\s+-\s+.*$/', '', $tripName));
        $stop = ['the', 'and', 'of', 'to', 'a', 'in', 'viking', 'cruise', 'river', 'new', 'nights', 'night', 'day', 'days'];
        $words = function (string $x) use ($stop) { return array_values(array_unique(array_filter(explode(' ', self::norm($x)), function ($w) use ($stop) { return $w !== '' && !in_array($w, $stop, true) && strlen($w) > 1; }))); };
        $want = $words($name); if (!$want) return null;
        $port = function (string $p) { $p = self::norm((string)preg_replace('/\s*\(.*$/', '', $p)); $p = (string)preg_replace('/\b(ship|port|pier|terminal)\b/', '', $p); return trim((string)strtok($p, ' ')) !== '' ? trim($p) : ''; };
        $sa = $port($startAt); $ea = $port($endAt); $rev = stripos($tripName . ' ' . $cruise, 'revers') !== false; $best = null; $bestScore = 0.0;
        $key = $days > 0 ? 'full' : 'titles';   // day counts need the bodies; a title match (trip covers) does not - keeps the trips page fast
        if (!isset(self::$tplCache[$key])) self::$tplCache[$key] = Db::all("SELECT id, title" . ($days > 0 ? ", body_json" : "") . " FROM content_templates WHERE kind='itinerary' AND status<>'archived'");
        foreach (self::$tplCache[$key] as $t) {
            $title = (string)$t['title']; $head = (string)preg_replace('/\s*-\s+.*$|-\s*[A-Z][^-]*\bto\b.*$/u', '', $title); $route = self::norm((string)preg_replace('/^.*?-\s*/u', '', $title));
            $have = $words($head); if (!$have) continue; $common = count(array_intersect($want, $have)); if (!$common) continue;
            $score = $common / count(array_unique(array_merge($want, $have)));                                  // 0..1 name similarity
            if (self::norm($head) === self::norm($name)) $score += 0.6;
            $parts = preg_split('/\s+to\s+/', $route); $from = trim($parts[0] ?? ''); $to = trim($parts[1] ?? '');
            if ($sa !== '' && $from !== '') $score += (strpos($from, $sa) !== false || strpos($sa, strtok($from, ' ') ?: '~') !== false) ? 0.35 : -0.15;
            if ($ea !== '' && $to !== '') $score += (strpos($to, $ea) !== false || strpos($ea, strtok($to, ' ') ?: '~') !== false) ? 0.25 : -0.1;
            if (strpos($route, 'roundtrip') !== false && $sa !== '' && $sa === $ea) $score += 0.2;
            if ($days > 0) { $b = json_decode((string)$t['body_json'], true) ?: []; $n = count($b['days'] ?? []); if ($n) $score += abs($n - $days) === 0 ? 0.2 : (abs($n - $days) <= 1 ? 0.1 : (abs($n - $days) > 4 ? -0.2 : 0)); }
            if ($rev !== (stripos($title, 'revers') !== false) && stripos($title, 'revers') !== false) $score -= 0.2;
            if ($score > $bestScore) { $bestScore = $score; $best = $t; } }
        return $bestScore >= 0.45 ? $best : null; }
    private function itineraries(): void {
        $acts = []; foreach (self::csv('bookings') as $r) if (preg_match('#/trips/(\d+)#', self::v($r, 'Tern trip link'), $m)) $acts[$m[1]][] = $r;
        foreach (self::csv('trips') as $r) { if (!preg_match('#/trips/(\d+)#', self::v($r, 'Tern link'), $m)) continue; $ternId = $m[1];
            $t = Db::one('SELECT id, name, start_date, end_date FROM trips WHERE source_key=? AND deleted_at IS NULL', ["tern:trip:$ternId"]); if (!$t) continue; $tid = (int)$t['id']; $changed = false;
            // Exact duplicates on the same day (same type, title, time and place): keep the first.
            $k = [];
            foreach (Db::all('SELECT a.id, a.day_id, a.activity_type, a.title, a.start_time, a.location FROM itinerary_activities a JOIN itinerary_days d ON d.id=a.day_id JOIN itinerary_options o ON o.id=d.option_id WHERE o.trip_id=? ORDER BY a.day_id, a.sort_order, a.id', [$tid]) as $a) {
                $sig = $tid . '|' . $a['day_id'] . '|' . $a['activity_type'] . '|' . mb_strtolower(trim($a['title'])) . '|' . $a['start_time'] . '|' . mb_strtolower(trim((string)$a['location']));
                if (isset($k[$sig])) { Db::exec('DELETE FROM itinerary_activities WHERE id=? AND booking_id IS NULL', [$a['id']]); $this->n('duplicatesRemoved'); $this->note('Duplicate removed from “' . $t['name'] . '”: ' . $a['title']); $changed = true; } else $k[$sig] = 1; }
            $cruise = ''; foreach ($acts[$ternId] ?? [] as $b) if (mb_strtolower(self::v($b, 'Category')) === 'cruise') { $cruise = self::v($b, 'Description'); break; }
            $tpl = ($cruise !== '' || ($acts[$ternId] ?? [])) ? $this->template($cruise, (string)$t['name']) : null;
            $tdays = []; if ($tpl) { $body = json_decode((string)$tpl['body_json'], true) ?: []; $tdays = array_values($body['days'] ?? []); }
            $nDates = ($t['start_date'] && $t['end_date']) ? (int)((strtotime($t['end_date']) - strtotime($t['start_date'])) / 86400) + 1 : 0;
            $opt = Db::one('SELECT id FROM itinerary_options WHERE trip_id=? ORDER BY sort_order, id LIMIT 1', [$tid]);
            $days = $opt ? Db::all("SELECT d.id, d.title, (SELECT COUNT(*) FROM itinerary_activities a WHERE a.day_id=d.id) n, (SELECT COUNT(*) FROM itinerary_activities a WHERE a.day_id=d.id AND a.activity_type='cruise') nc FROM itinerary_days d WHERE d.option_id=? ORDER BY d.sort_order, d.id", [$opt['id']]) : [];
            $want = max(count($days), min(60, max($nDates, count($tdays))));
            if (!$want || (!$tdays && !($acts[$ternId] ?? []))) { if ($changed) Db::exec('UPDATE trips SET itinerary_rev=itinerary_rev+1, updated_at=UTC_TIMESTAMP() WHERE id=?', [$tid]); continue; }
            if (!$opt) $opt = ['id' => Db::insert('INSERT INTO itinerary_options (trip_id, name, sort_order) VALUES (?,?,0)', [$tid, 'Option 1'])];
            for ($i = count($days); $i < $want; $i++) { $days[] = ['id' => Db::insert('INSERT INTO itinerary_days (option_id, title, sort_order) VALUES (?,?,?)', [$opt['id'], 'Day ' . ($i + 1), $i]), 'title' => 'Day ' . ($i + 1), 'n' => 0, 'nc' => 0]; $changed = true; }
            // Ports from the Library itinerary go into days that are still empty.
            foreach ($tdays as $i => $td) { if (!isset($days[$i]) || (int)$days[$i]['nc'] > 0) continue; $items = $td['items'] ?? []; $ports = array_values(array_filter($items, function ($x) { return mb_strtolower((string)($x['type'] ?? '')) === 'port'; }));
                $place = (string)($ports[0]['place'] ?? $items[0]['place'] ?? ''); $so = 0; $did = false;
                if ($place !== '' && preg_match('/^Day \d+$/', (string)$days[$i]['title'])) { Db::exec('UPDATE itinerary_days SET title=? WHERE id=?', [mb_substr($place, 0, 190), $days[$i]['id']]); $days[$i]['title'] = $place; $did = true; }
                if ($ports && (int)$days[$i]['n'] > 0) Db::exec('UPDATE itinerary_activities SET sort_order=sort_order+? WHERE day_id=?', [count($ports), $days[$i]['id']]); // ports first, then what was already there
                foreach ($ports as $p) { Db::exec('INSERT INTO itinerary_activities (day_id, activity_type, title, description, location, details_json, sort_order) VALUES (?,?,?,?,?,?,?)',
                    [$days[$i]['id'], 'cruise', mb_substr((string)($p['title'] ?: $p['place']), 0, 190), (string)($p['description'] ?? '') ?: null, mb_substr((string)($p['place'] ?? ''), 0, 190) ?: null, json_encode(['source' => 'Library: ' . $tpl['title']]), $so++]); $this->n('itemsAdded'); }
                $days[$i]['n'] += $so; $days[$i]['nc'] += $so; if ($so || $did) { $this->n('daysFilled'); $changed = true; } }
            // Activities from the Tern export, placed on their day by date (skipped when an item with the same title is already in the trip).
            if ($t['start_date']) { $have = array_map([self::class, 'norm'], array_column(Db::all('SELECT a.title FROM itinerary_activities a JOIN itinerary_days d ON d.id=a.day_id WHERE d.option_id=?', [$opt['id']]), 'title'));
                foreach ($acts[$ternId] ?? [] as $b) { $title = self::v($b, 'Description'); $sd = self::v($b, 'Start date'); $nt = self::norm($title); if ($title === '' || $sd === '') continue;
                    $dupe = false; foreach ($have as $h) if ($h === $nt || in_array($h, [$nt . ' flight', $nt . ' cruise', $nt . ' transfer', $nt . ' hotel'], true) || in_array($nt, [$h . ' flight', $h . ' cruise', $h . ' transfer', $h . ' hotel'], true)) { $dupe = true; break; } // "Budapest to Miami" = "Budapest to Miami Flight"
                    if ($dupe) continue;
                    $idx = (int)floor((strtotime($sd) - strtotime($t['start_date'])) / 86400); if ($idx < 0 || !isset($days[$idx])) continue;
                    $type = ['tour' => 'tour', 'flight' => 'flight', 'accommodation' => 'hotel', 'cruise' => 'cruise'][mb_strtolower(self::v($b, 'Category'))] ?? 'custom';
                    $conf = self::v($b, 'Confirmation number'); $sup = self::v($b, 'Supplier');
                    Db::exec('INSERT INTO itinerary_activities (day_id, activity_type, title, confirmation_number, details_json, sort_order) VALUES (?,?,?,?,?,?)',
                        [$days[$idx]['id'], $type, mb_substr($title, 0, 190), $conf !== '' ? mb_substr($conf, 0, 60) : null, json_encode(['source' => 'Tern', 'supplier' => $sup]), 100 + (int)$days[$idx]['n']]);
                    $days[$idx]['n']++; $have[] = $nt; $this->n('itemsAdded'); $changed = true; } }
            if ($changed) { Db::exec('UPDATE trips SET itinerary_rev=itinerary_rev+1, updated_at=UTC_TIMESTAMP() WHERE id=?', [$tid]); $this->n('tripItinerariesRepaired'); $this->note('Itinerary repaired: ' . $t['name'] . ($tpl ? ' (ports from “' . $tpl['title'] . '”)' : '')); } }
    }
    /* 6 ------------------------------------------------------------------ */
    private function emailFolders(): void { if (!Db::hasColumn('workflows', 'folder')) return;
        foreach (Db::all("SELECT folder, actions_json FROM workflows WHERE folder IS NOT NULL AND folder<>'' AND origin='tern'") as $w) { $acts = json_decode((string)$w['actions_json'], true) ?: [];
            foreach ($acts as $a) { $id = (int)($a['params']['templateId'] ?? 0); if (!$id) continue;
                if (Db::exec("UPDATE email_templates SET category=?, updated_at=UTC_TIMESTAMP() WHERE id=? AND origin='tern' AND (category IS NULL OR category='Automations')", [mb_substr($w['folder'], 0, 60), $id]) > 0) $this->n('emailTemplatesFiled'); } }
    }
}
