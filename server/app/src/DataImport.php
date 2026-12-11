<?php
declare(strict_types=1);
namespace LTI;
/** Imports rows from the agency's "LTI import" spreadsheets (CSV parsed in the browser, sent in batches).
 *  Every row gets a source_key so running the same file again updates nothing twice. Records belong to $ownerId
 *  (assigned advisor); library items are shared with all staff and record the owner as creator. */
final class DataImport {
    const TYPES = ['contacts', 'suppliers', 'trips', 'bookings', 'itinerary_days', 'automations'];
    private array $out = ['added' => 0, 'existing' => 0, 'problems' => []];
    private int $owner; private int $by; private bool $dry;
    private function __construct(int $owner, int $by, bool $dry) { $this->owner = $owner; $this->by = $by; $this->dry = $dry; } // PHP 7.4 compatible (no constructor promotion)
    public static function run(string $type, array $rows, int $owner, int $by, bool $dry): array {
        if (!in_array($type, self::TYPES, true)) throw new HttpError(422, 'Unknown import type');
        $i = new self($owner, $by, $dry); $fn = [$i, str_replace('_', '', ucwords($type, '_'))];
        $work = function () use ($rows, $fn) { foreach ($rows as $r) { $before = $this->out['added']; try { $fn($r); } catch (\Throwable $e) { $this->out['added'] = $before; $this->problem($r, $e->getMessage()); } } }; // a failed row is never counted as added
        $work = \Closure::bind($work, $i, self::class); if ($dry) $work(); else Db::tx($work); return $i->out; }
    private static array $fold = [];
    /** Shared library folder by name (created when missing); river cruises go to River, the rest to Ocean, as in the agency's Tern library. */
    public static function folder(string $section, string $name, ?int $parent = null): int { $k = "$section|$name|$parent"; if (isset(self::$fold[$k])) return self::$fold[$k];
        $f = Db::one('SELECT id FROM content_folders WHERE section=? AND name=? AND ' . ($parent ? 'parent_id=?' : 'parent_id IS NULL') . ' ORDER BY id LIMIT 1', $parent ? [$section, $name, $parent] : [$section, $name]);
        return self::$fold[$k] = $f ? (int)$f['id'] : Db::insert("INSERT INTO content_folders (name, parent_id, section, created_at, updated_at, origin, source_key) VALUES (?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),'tern',?)", [mb_substr($name, 0, 120), $parent, $section, 'tern:folder:' . sha1("$section|$name|$parent")]); }
    /** 1.11.30: merge itinerary templates that share a name (an earlier import made a second copy). Keeps the oldest template (trips may link to it),
     *  gives it the newest copy's days and folder, keeps any overview, videos, photos or pricing either copy has, and archives the extra copy. One-time. */
    public static function mergeDuplicateItineraries(bool $force = false): int { if (!$force && Db::one("SELECT 1 FROM app_settings WHERE setting_key='itin_dedupe_1130'")) return 0; $merged = 0;
        foreach (Db::all("SELECT title FROM content_templates WHERE kind='itinerary' AND status<>'archived' GROUP BY title HAVING COUNT(*) > 1") as $g) {
            $rows = Db::all("SELECT id, folder_id, body_json, updated_at FROM content_templates WHERE kind='itinerary' AND status<>'archived' AND title=? ORDER BY id", [$g['title']]);
            $keep = $rows[0]; $newest = $rows[0]; foreach ($rows as $r) if ((string)$r['updated_at'] > (string)$newest['updated_at']) $newest = $r;
            $b = json_decode((string)$newest['body_json'], true) ?: [];
            foreach ($rows as $r) { $x = json_decode((string)$r['body_json'], true) ?: []; foreach ($x as $k => $v) if (!in_array($k, ['days', 'source', 'locations'], true) && in_array($b[$k] ?? null, [null, '', []], true) && !in_array($v, [null, '', []], true)) $b[$k] = $v; }
            Db::exec('UPDATE content_templates SET body_json=?, folder_id=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [json_encode($b, JSON_UNESCAPED_UNICODE), $newest['folder_id'] ?: $keep['folder_id'], $keep['id']]);
            foreach ($rows as $r) if ((int)$r['id'] !== (int)$keep['id']) { Db::exec("UPDATE content_templates SET status='archived', title=LEFT(CONCAT(title, ' (merged duplicate)'), 190), updated_at=UTC_TIMESTAMP() WHERE id=?", [$r['id']]); $merged++; } }
        Db::exec("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('itin_dedupe_1130', ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=UTC_TIMESTAMP()", [(string)$merged]);
        return $merged; }
    public static function itineraryFolder(string $title, ?string $folder = null): int { $folder = trim((string)$folder);
        if ($folder !== '' && $folder !== '(no folder)') { // 1.11.29: the sheet's Folder wins; "Parent / Child" is a sub-folder inside its parent
            $parts = array_values(array_filter(array_map('trim', explode(' / ', $folder)), 'strlen')); $id = null;
            foreach ($parts as $i => $p) { if ($i === 0) $p = ['OCEAN' => 'Ocean', 'RIVER' => 'River', 'EXPEDITION' => 'Expedition', 'EXPEDITIONS' => 'Expedition'][strtoupper($p)] ?? $p; $id = self::folder('itinerary', mb_substr($p, 0, 120), $id); }
            return $id; }
        return self::folder('itinerary', preg_match('/\b(river|danube|rhine|seine|douro|mekong|nile|elbe|rh[oô]ne|moselle|main)\b/i', $title) ? 'River' : 'Ocean'); }
    /** Put imported Tern items into their folders (also fixes items imported before folders were assigned). */
    public static function placeInFolders(): int { $n = 0;
        foreach (Db::all("SELECT id, title FROM content_templates WHERE origin='tern' AND kind='itinerary' AND folder_id IS NULL") as $t) { Db::exec('UPDATE content_templates SET folder_id=? WHERE id=?', [self::itineraryFolder($t['title']), $t['id']]); $n++; }
        foreach (Db::all("SELECT id, name FROM content_folders WHERE origin='tern' AND section='itinerary' AND name LIKE 'Reversed%' AND parent_id IS NULL") as $f) Db::exec('UPDATE content_folders SET parent_id=? WHERE id=?', [self::folder('itinerary', 'Ocean'), $f['id']]);
        foreach (Db::all("SELECT id, body_json FROM content_templates WHERE origin='tern' AND kind='workflow_reference' AND folder_id IS NULL") as $t) { $b = json_decode((string)$t['body_json'], true) ?: []; $fn = trim((string)($b['folder'] ?? ''));
            if ($fn !== '' && $fn !== '(no folder)') { Db::exec('UPDATE content_templates SET folder_id=? WHERE id=?', [self::folder('workflows', $fn), $t['id']]); $n++; } }
        return $n; }
    private function problem(array $r, string $m): void { if (count($this->out['problems']) < 100) $this->out['problems'][] = ['row' => (int)($r['_row'] ?? 0), 'problem' => mb_substr($m, 0, 200)]; }
    private static function v(array $r, string $k): string { return trim((string)($r[$k] ?? '')); }
    private static function date(string $s): ?string { $s = trim($s); if ($s === '') return null; if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return $s; $t = strtotime($s); return $t ? gmdate('Y-m-d', $t) : null; }
    private static function num(string $s): ?string { $s = preg_replace('/[^0-9.\-]/', '', $s); return $s === '' || !is_numeric($s) ? null : (string)round((float)$s, 2); }
    private function seen(string $table, string $key): ?int { $r = Db::one("SELECT id FROM $table WHERE source_key=?", [$key]); if ($r) { $this->out['existing']++; return (int)$r['id']; } return null; }
    private function contacts(array $r): void { $fn = self::v($r, 'First name'); $ln = self::v($r, 'Last name'); $em = mb_strtolower(self::v($r, 'Email'));
        if ($fn === '' && $ln === '' && $em === '') throw new \RuntimeException('Empty row'); $key = 'import:contact:v2:' . sha1(mb_strtolower("$fn|$ln|$em"));
        // Family members often share one email address, so a contact is the same person only when the name matches too (1.5.0).
        if ($this->seen('contacts', $key)) return; if ($x = Db::one('SELECT id FROM contacts WHERE deleted_at IS NULL AND LOWER(TRIM(first_name))=? AND LOWER(TRIM(COALESCE(last_name, \'\')))=? AND (email=? OR email IS NULL OR ?=\'\') ORDER BY id LIMIT 1', [mb_strtolower($fn), mb_strtolower($ln), $em, $em])) { $this->out['existing']++; if (!$this->dry) Db::exec('UPDATE contacts SET source_key=COALESCE(source_key, ?) WHERE id=?', [$key, $x['id']]); return; }
        $type = mb_strtolower(self::v($r, 'Type')); $type = in_array($type, ['client', 'lead', 'traveler'], true) ? $type : 'client'; $pc = strtoupper(substr(self::v($r, 'Passport country'), 0, 2));
        $this->out['added']++; if ($this->dry) return;
        $id = Db::insert("INSERT INTO contacts (first_name, last_name, email, phone, contact_type, source, birthday, anniversary, passport_country, passport_expiry, notes, assigned_to, created_by, created_at, updated_at, version, source_key) VALUES (?,?,?,?,?,'Tern',?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,?)",
            [$fn ?: '(no first name)', $ln, $em ?: null, self::v($r, 'Phone') ?: null, $type, self::date(self::v($r, 'Birthday')), self::date(self::v($r, 'Anniversary')), preg_match('/^[A-Z]{2}$/', $pc) ? $pc : null, self::date(self::v($r, 'Passport expiry')), self::v($r, 'Notes') ?: null, $this->owner, $this->by, $key]);
        foreach (array_filter(array_map('trim', explode(',', self::v($r, 'Tags')))) as $tag) { $t = Db::one('SELECT id FROM tags WHERE name=?', [$tag]); $tid = $t ? (int)$t['id'] : Db::insert("INSERT INTO tags (name, origin, created_at) VALUES (?,'tern',UTC_TIMESTAMP())", [mb_substr($tag, 0, 60)]); Db::exec('INSERT IGNORE INTO contact_tags (contact_id, tag_id) VALUES (?,?)', [$id, $tid]); } }
    private function suppliers(array $r): void { $n = self::v($r, 'Name'); if ($n === '') throw new \RuntimeException('Supplier name is empty');
        if ($x = Db::one('SELECT id FROM suppliers WHERE name=?', [$n])) { $this->out['existing']++; return; } // names are unique in LTI: identical names are one supplier
        $cat = mb_strtolower(self::v($r, 'Category')); $cat = in_array($cat, ['hotel', 'cruise', 'tour', 'transfer', 'air', 'insurance', 'other'], true) ? $cat : 'other'; $this->out['added']++; if ($this->dry) return;
        $notes = trim(implode("\n", array_filter([self::v($r, 'Contact person') ? 'Contact: ' . self::v($r, 'Contact person') : '', self::v($r, 'Notes')])));
        Db::exec("INSERT INTO suppliers (name, category, commission_rate, email, phone, website, notes, status, created_by, created_at, updated_at, version, source_key) VALUES (?,?,?,?,?,?,?,'active',?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,?)",
            [mb_substr($n, 0, 190), $cat, self::num(self::v($r, 'Commission %')), self::v($r, 'Email') ?: null, self::v($r, 'Phone') ?: null, mb_substr(self::v($r, 'Website'), 0, 255) ?: null, $notes ?: null, $this->by, 'import:supplier:' . sha1(mb_strtolower($n))]); }
    private static function ternId(string $link): ?string { return preg_match('#/trips/(\d+)#', $link, $m) ? $m[1] : null; }
    private function trips(array $r): void { $n = self::v($r, 'Trip name'); if ($n === '') throw new \RuntimeException('Trip name is empty'); $tid = self::ternId(self::v($r, 'Tern link'));
        $key = $tid ? "tern:trip:$tid" : 'import:trip:' . sha1($n . '|' . self::v($r, 'Start date') . '|' . ($r['_row'] ?? '')); if ($this->seen('trips', $key)) return;
        $st = ['inquiry' => 'Inquiry', 'planning' => 'Planning', 'proposal' => 'Proposal', 'approved' => 'Approved', 'booked' => 'Booked', 'traveling' => 'Traveling', 'traveled' => 'Traveled', 'cancelled' => 'Cancelled', 'archived' => 'Archived'][mb_strtolower(self::v($r, 'Status'))] ?? 'Inquiry';
        $em = mb_strtolower(self::v($r, 'Client email')); $client = self::v($r, 'Client name') !== '' ? Db::one("SELECT id FROM contacts WHERE CONCAT_WS(' ', first_name, last_name)=? AND deleted_at IS NULL LIMIT 1", [self::v($r, 'Client name')]) : null;
        if (!$client && $em !== '') $client = Db::one('SELECT id FROM contacts WHERE email=? AND deleted_at IS NULL ORDER BY id LIMIT 1', [$em]); // name first: several people can share an email
        $this->out['added']++; if ($this->dry) return; $cur = strtoupper(substr(self::v($r, 'Currency'), 0, 3));
        $notes = trim(implode("\n", array_filter([self::v($r, 'Notes'), self::num(self::v($r, 'Trip value')) ? 'Trip value (from Tern): ' . self::v($r, 'Trip value') . ' ' . $cur : '', $tid ? 'Tern: ' . self::v($r, 'Tern link') : ''])));
        $id = Db::insert("INSERT INTO trips (name, status, trip_type, primary_contact_id, destination, start_date, end_date, owner_id, created_by, currency, notes, tags_json, created_at, updated_at, version, source_key) VALUES (?,?,'standard',?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,?)",
            [mb_substr($n, 0, 190), $st, $client['id'] ?? null, mb_substr(self::v($r, 'Destination'), 0, 190) ?: null, self::date(self::v($r, 'Start date')), self::date(self::v($r, 'End date')), $this->owner, $this->by, preg_match('/^[A-Z]{3}$/', $cur) ? $cur : 'USD', $notes ?: null, json_encode(array_values(array_filter(array_map('trim', explode(',', self::v($r, 'Tags')))))), $key]);
        if ($client) Db::exec("INSERT IGNORE INTO trip_travelers (trip_id, contact_id, permission) VALUES (?,?,'primary')", [$id, $client['id']]);
        foreach (array_filter(array_map('trim', explode(',', self::v($r, 'Travelers')))) as $tn) { $c = Db::one("SELECT id FROM contacts WHERE CONCAT_WS(' ', first_name, last_name)=? AND deleted_at IS NULL LIMIT 1", [$tn]); if ($c) Db::exec("INSERT IGNORE INTO trip_travelers (trip_id, contact_id, permission) VALUES (?,?,'full')", [$id, $c['id']]); } }
    private function bookings(array $r): void { $key = 'import:booking:' . sha1(($r['_row'] ?? '') . '|' . json_encode(array_diff_key($r, ['_row' => 1]))); if ($this->seen('bookings', $key)) return;
        $tid = self::ternId(self::v($r, 'Tern trip link')); $trip = $tid ? Db::one('SELECT id FROM trips WHERE source_key=?', ["tern:trip:$tid"]) : null;
        if (!$trip && self::v($r, 'Trip name') !== '') $trip = Db::one('SELECT id FROM trips WHERE name=? AND deleted_at IS NULL ORDER BY id LIMIT 1', [self::v($r, 'Trip name')]);
        if (!$trip) throw new \RuntimeException('Trip not found: import the Trips sheet first');
        $sup = self::v($r, 'Supplier') !== '' ? Db::one('SELECT id FROM suppliers WHERE name=?', [self::v($r, 'Supplier')]) : null;
        $cat = mb_strtolower(self::v($r, 'Category')); $cat = in_array($cat, ['accommodation', 'cruise', 'flight', 'tour', 'transfer', 'insurance', 'other'], true) ? $cat : 'other';
        $st = mb_strtolower(self::v($r, 'Status')); $st = in_array($st, ['pending', 'confirmed', 'cancelled'], true) ? $st : 'pending'; $this->out['added']++; if ($this->dry) return;
        $amt = self::num(self::v($r, 'Amount'));
        $notes = trim(implode("\n", array_filter([$amt === null ? 'Amount not given in Tern' : '', self::v($r, 'Description'), self::v($r, 'Travelers') ? 'Travelers: ' . self::v($r, 'Travelers') : '', self::v($r, 'Notes'), $sup || self::v($r, 'Supplier') === '' ? '' : 'Supplier (from Tern): ' . self::v($r, 'Supplier')])));
        $cur = strtoupper(substr(self::v($r, 'Currency'), 0, 3));
        Db::exec("INSERT INTO bookings (reference, trip_id, supplier_id, booking_type, status, confirmation_number, travel_date, end_date, amount, currency, commission_expected, agent_id, notes, created_by, created_at, updated_at, version, source_key) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,?)",
            ['T-' . strtoupper(substr(sha1($key), 0, 10)), $trip['id'], $sup['id'] ?? null, $cat, $st, mb_substr(self::v($r, 'Confirmation number'), 0, 60) ?: null, self::date(self::v($r, 'Start date')), self::date(self::v($r, 'End date')),
             $amt ?? '0.00', preg_match('/^[A-Z]{3}$/', $cur) ? $cur : 'USD', self::num(self::v($r, 'Commission')) ?? '0.00', $this->owner, $notes ?: null, $this->by, $key]); }
    /** One call per template: $r = ['Template name' => ..., 'items' => [row, row, ...]]. The template's days are replaced, so re-running is safe. */
    private function itineraryDays(array $r): void { $n = trim((string)($r['Template name'] ?? '')); if ($n === '') throw new \RuntimeException('Template name is empty'); $days = [];
        $ov = []; $vids = []; $cover = ''; $dayTitles = []; $ternId = trim((string)($r['Template ID'] ?? '')); $full = $ternId !== ''; // a Tern export: Tern is the source of truth
        usort($r['items'], function ($x, $y) { return [(int)($x['Day'] ?? 0), (int)($x['Order'] ?? 0)] <=> [(int)($y['Day'] ?? 0), (int)($y['Order'] ?? 0)]; });
        foreach ($r['items'] ?? [] as $it) { $d = (int)($it['Day'] ?? 0); $ty = strtolower(self::v($it, 'Type'));
            if ($d === 0 && ($ty === 'overview' || preg_match('/^\s*overview\s*$/i', self::v($it, 'Title')))) { if (self::v($it, 'Description') !== '') $ov[] = self::v($it, 'Description'); continue; }
            if ($d === 0 && $ty === 'video') { $u = self::v($it, 'Video URL'); if (preg_match('#^https://#', $u)) $vids[] = ['url' => $u, 'title' => self::v($it, 'Title')]; continue; }
            if ($d === 0 && $ty === 'cover') { $u = self::v($it, 'Photo URL'); if (preg_match('#^https://#', $u)) $cover = $u; continue; }
            if (self::v($it, 'Day title') !== '' && !isset($dayTitles[$d])) $dayTitles[$d] = self::v($it, 'Day title');
            if ($ty === 'day' && self::v($it, 'Title') === '') { $days[$d] = $days[$d] ?? []; continue; } // a day without items
            $photo = self::v($it, 'Photo URL'); $end = self::v($it, 'End time');
            $days[$d][] = array_filter(['place' => self::v($it, 'Place'), 'title' => self::v($it, 'Title'), 'type' => self::v($it, 'Type'), 'time' => self::v($it, 'Time') ?: self::v($it, 'Start time'), 'endTime' => $end ?: null,
                'description' => self::v($it, 'Description'), 'notes' => self::v($it, 'Notes'), 'imageUrl' => preg_match('#^https://#', $photo) ? $photo : null], function ($v) { return $v !== null; }); continue;
            $days[$d][] = ['place' => self::v($it, 'Place'), 'title' => self::v($it, 'Title'), 'type' => self::v($it, 'Type'), 'time' => self::v($it, 'Time'), 'description' => self::v($it, 'Description'), 'notes' => self::v($it, 'Notes')]; }
        ksort($days); $daysOut = []; foreach ($days as $d => $items) $daysOut[] = array_filter(['day' => $d, 'title' => $dayTitles[$d] ?? null, 'items' => $items], function ($v) { return $v !== null; });
        $t = $full ? Db::one("SELECT id, body_json FROM content_templates WHERE kind='itinerary' AND source_key=? AND status<>'archived' LIMIT 1", ['tern:tpl:' . $ternId]) : null;
        if (!$t && trim((string)($r['Folder'] ?? '')) !== '' && !$this->dry) { $fid = self::itineraryFolder($n, $r['Folder']); $t = Db::one("SELECT id, body_json FROM content_templates WHERE kind='itinerary' AND title=? AND folder_id=? AND status<>'archived' ORDER BY id LIMIT 1", [mb_substr($n, 0, 190), $fid]); }
        if (!$t) $t = Db::one("SELECT id, body_json FROM content_templates WHERE kind='itinerary' AND title=? AND status<>'archived' ORDER BY id LIMIT 1", [mb_substr($n, 0, 190)]);
        $prev = trim((string)($r['Previous name'] ?? '')); // 1.11.30: a corrected name updates the template that had the old one
        if (!$t && $prev !== '' && ($t = Db::one("SELECT id, body_json FROM content_templates WHERE kind='itinerary' AND title=? AND status<>'archived' ORDER BY id LIMIT 1", [mb_substr($prev, 0, 190)])) && !$this->dry) Db::exec('UPDATE content_templates SET title=? WHERE id=?', [mb_substr($n, 0, 190), $t['id']]);
        $places = array_values(array_unique(array_filter(array_map(function ($d) { return $d['items'][0]['place'] ?? ''; }, $daysOut)))); $ovText = trim(implode("\n\n", $ov));
        if ($t) { $this->out['existing']++; if ($this->dry) return;
            if (trim((string)($r['Folder'] ?? '')) !== '') Db::exec('UPDATE content_templates SET folder_id=? WHERE id=?', [self::itineraryFolder($n, $r['Folder']), $t['id']]); // Tern's folder wins over the old name-based guess
            $b = json_decode((string)$t['body_json'], true) ?: []; // 1.11.30: keep everything already on the template (overview, videos, photos, pricing)
            if (!empty($r['append'])) { $have = []; foreach ($b['days'] ?? [] as $x) $have[(int)$x['day']] = $x['items']; foreach ($daysOut as $x) $have[(int)$x['day']] = array_merge($have[(int)$x['day']] ?? [], $x['items']); ksort($have); $daysOut = []; foreach ($have as $dn => $its) $daysOut[] = ['day' => $dn, 'items' => $its]; } // a large template arrives in parts
            $b['days'] = $daysOut; $b['source'] = 'Tern'; if ($places) $b['locations'] = $places;
            if ($full) { if ($ovText !== '') { $b['overview'] = $ovText; unset($b['overviewHtml']); } $b['videos'] = $vids;
                if ($cover !== '') { $b['coverUrl'] = $cover; $b['coverSource'] = 'tern'; unset($b['coverDocumentId']); }
                Db::exec('UPDATE content_templates SET source_key=? WHERE id=?', ['tern:tpl:' . $ternId, $t['id']]); }
            elseif ($ovText !== '' && trim((string)($b['overview'] ?? '')) === '' && empty($b['overviewHtml'])) $b['overview'] = $ovText;
            Db::exec('UPDATE content_templates SET body_json=?, ' . (Db::hasColumn('content_templates', 'body_summary') ? 'body_summary=NULL, ' : '') . 'updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [json_encode($b, JSON_UNESCAPED_UNICODE), $t['id']]); return; }
        $this->out['added']++; if ($this->dry) return;
        Db::exec("INSERT INTO content_templates (folder_id, kind, title, summary, body_json, tags_json, status, created_by, updated_by, created_at, updated_at, version, origin, source_key, owner_user_id) VALUES (?,'itinerary',?,?,?,'[]','active',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,'tern',?,NULL)",
            [self::itineraryFolder($n, $r['Folder'] ?? null), mb_substr($n, 0, 190), count($daysOut) . ' days', json_encode(array_filter(['source' => 'Tern', 'locations' => $places, 'overview' => $ovText ?: null, 'videos' => $vids ?: null, 'coverUrl' => $cover ?: null, 'coverSource' => $cover ? 'tern' : null, 'days' => $daysOut], function ($v) { return $v !== null; }), JSON_UNESCAPED_UNICODE), $this->owner, $this->owner, $full ? 'tern:tpl:' . $ternId : 'tern:itin:' . sha1($n)]); }
    /** One call per automation template: $r = ['Folder' =>, 'Template name' =>, 'items' => [step rows]]. Stored as a shared read-only reference. */
    private function automations(array $r): void { $n = trim((string)($r['Template name'] ?? '')); if ($n === '') throw new \RuntimeException('Template name is empty'); $f = trim((string)($r['Folder'] ?? ''));
        $first = $r['items'][0] ?? []; $steps = array_map(function ($it) { return ['step' => self::v($it, 'Step number'), 'actionType' => self::v($it, 'Action type'), 'details' => self::v($it, 'Action details'), 'emailSubject' => self::v($it, 'Email subject'), 'emailBody' => self::v($it, 'Email body'), 'taskTitle' => self::v($it, 'Task title'), 'taskDue' => self::v($it, 'Task due')]; }, $r['items'] ?? []);
        $body = ['kind' => 'automation template', 'source' => 'Tern', 'folder' => $f, 'appliesTo' => self::v($first, 'Applies to'), 'trigger' => self::v($first, 'Trigger'), 'timing' => self::v($first, 'Timing'), 'conditions' => self::v($first, 'Conditions'), 'status' => self::v($first, 'Status'), 'steps' => $steps];
        $key = 'tern:auto:' . sha1($f . '|' . $n); $x = Db::one('SELECT id FROM content_templates WHERE source_key=?', [$key]);
        if ($x) { $this->out['existing']++; if (!$this->dry) Db::exec('UPDATE content_templates SET body_json=?, ' . (Db::hasColumn('content_templates', 'body_summary') ? 'body_summary=NULL, ' : '') . 'updated_at=UTC_TIMESTAMP() WHERE id=?', [json_encode($body, JSON_UNESCAPED_UNICODE), $x['id']]); return; }
        $this->out['added']++; if ($this->dry) return;
        Db::exec("INSERT INTO content_templates (folder_id, kind, title, summary, body_json, tags_json, status, created_by, updated_by, created_at, updated_at, version, origin, source_key, owner_user_id) VALUES (?,'workflow_reference',?,?,?,'[]','active',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,'tern',?,NULL)",
            [$f !== '' && $f !== '(no folder)' ? self::folder('workflows', $f) : null, mb_substr($n, 0, 190), mb_substr(trim(($f ? "$f · " : '') . $body['trigger'] . ' · ' . count($steps) . ' steps'), 0, 500), json_encode($body, JSON_UNESCAPED_UNICODE), $this->owner, $this->owner, $key]); }
}
