<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Audit, Auth, Db, Events, Http, HttpError, Validate};
/** Tags, roles and permissions, travelers list, support requests, and the Revision 27 settings import. */
final class AdminController {
    /* ---- agency tags ---- */
    private static function tagRows(): array { $trips = Db::all("SELECT tags_json FROM trips WHERE tags_json IS NOT NULL AND tags_json<>'' AND deleted_at IS NULL"); $tripUse = [];
        foreach ($trips as $t) foreach ((json_decode((string)$t['tags_json'], true) ?: []) as $n) $tripUse[mb_strtolower((string)$n)] = ($tripUse[mb_strtolower((string)$n)] ?? 0) + 1;
        return array_map(function ($r) use ($tripUse) { return ['id' => (int)$r['id'], 'name' => $r['name'], 'origin' => $r['origin'], 'contacts' => (int)$r['n'], 'trips' => $tripUse[mb_strtolower($r['name'])] ?? 0]; }, Db::all('SELECT t.*, (SELECT COUNT(*) FROM contact_tags ct WHERE ct.tag_id=t.id) n FROM tags t ORDER BY t.name')); }
    public static function tags(): array { Auth::require('contacts.view'); return ['items' => self::tagRows()]; }
    public static function createTag(): array { $u = Auth::require('staff.manage'); $n = trim((string)Validate::str(Http::body(), 'name', 60, true)); if (Db::one('SELECT id FROM tags WHERE name=?', [$n])) throw new HttpError(409, 'That tag already exists');
        $id = Db::insert('INSERT INTO tags (name, created_at) VALUES (?,UTC_TIMESTAMP())', [$n]); Audit::log((int)$u['id'], 'tag.created', 'tag', $id, ['name' => $n]); return ['items' => self::tagRows()]; }
    public static function renameTag(array $pa): array { $u = Auth::require('staff.manage'); $t = Db::one('SELECT * FROM tags WHERE id=?', [(int)$pa['id']]); if (!$t) throw new HttpError(404, 'Tag not found'); $n = trim((string)Validate::str(Http::body(), 'name', 60, true));
        if (Db::one('SELECT id FROM tags WHERE name=? AND id<>?', [$n, $t['id']])) throw new HttpError(409, 'That tag already exists'); Db::exec('UPDATE tags SET name=? WHERE id=?', [$n, $t['id']]); Audit::log((int)$u['id'], 'tag.renamed', 'tag', $t['id'], ['from' => $t['name'], 'to' => $n]); return ['items' => self::tagRows()]; }
    public static function deleteTag(array $pa): array { $u = Auth::require('staff.manage'); $row = null; foreach (self::tagRows() as $r) if ($r['id'] === (int)$pa['id']) $row = $r; if (!$row) throw new HttpError(404, 'Tag not found');
        if ($row['contacts'] || $row['trips']) throw new HttpError(409, "This tag is in use ({$row['contacts']} contacts, {$row['trips']} trips); remove it from them first"); Db::exec('DELETE FROM tags WHERE id=?', [$row['id']]); Audit::log((int)$u['id'], 'tag.deleted', 'tag', $row['id'], ['name' => $row['name']]); return ['items' => self::tagRows()]; }
    /* ---- roles and permissions ---- */
    const PORTAL_ONLY = ['portal.access'];
    public static function roles(): array { Auth::require('staff.manage'); $perms = Db::all('SELECT code, description FROM permissions ORDER BY code');
        $roles = array_map(function ($r) { return ['code' => $r['code'], 'name' => $r['name'], 'isStaff' => (bool)$r['is_staff'], 'users' => (int)$r['n'], 'locked' => $r['code'] === 'owner', 'permissions' => array_column(Db::all('SELECT p.code FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=? ORDER BY p.code', [$r['id']]), 'code')]; },
            Db::all('SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role_id=r.id AND u.is_active=1) n FROM roles r ORDER BY r.is_staff DESC, r.id'));
        return ['roles' => $roles, 'permissions' => $perms, 'canEdit' => (Auth::user()['role'] ?? '') === 'owner']; }
    /** Only owners may change permissions. The owner role is locked; the traveler role may only hold portal permissions; at least one owner must keep staff.manage. */
    public static function setRolePermissions(array $pa): array { $u = Auth::require('staff.manage'); if (($u['role'] ?? '') !== 'owner') throw new HttpError(403, 'Only an owner can change role permissions');
        $role = Db::one('SELECT * FROM roles WHERE code=?', [(string)$pa['code']]); if (!$role) throw new HttpError(404, 'Role not found'); if ($role['code'] === 'owner') throw new HttpError(409, 'The owner role cannot be changed');
        $want = array_values(array_unique(array_map('strval', is_array(Http::body()['permissions'] ?? null) ? Http::body()['permissions'] : [])));
        $known = array_column(Db::all('SELECT id, code FROM permissions'), 'id', 'code'); foreach ($want as $c) if (!isset($known[$c])) throw new HttpError(422, Validate::MSG, ['permissions' => 'Unknown permission ' . $c]);
        if (!$role['is_staff'] && array_diff($want, self::PORTAL_ONLY)) throw new HttpError(422, 'Client accounts can only have portal permissions');
        if ($role['is_staff'] && in_array('portal.access', $want, true)) throw new HttpError(422, 'Staff roles cannot use the traveler portal permission');
        $before = array_column(Db::all('SELECT p.code FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=?', [$role['id']]), 'code');
        Db::tx(function () use ($role, $want, $known) { Db::exec('DELETE FROM role_permissions WHERE role_id=?', [$role['id']]); foreach ($want as $c) Db::exec('INSERT INTO role_permissions (role_id, permission_id) VALUES (?,?)', [$role['id'], $known[$c]]); });
        Audit::log((int)$u['id'], 'role.permissions_changed', 'role', (int)$role['id'], ['role' => $role['code'], 'added' => array_values(array_diff($want, $before)), 'removed' => array_values(array_diff($before, $want))]); return self::roles(); }
    /* ---- travelers across visible trips ---- */
    public static function travelers(): array { $u = Auth::require('contacts.view'); [$tw, $tp] = TripController::scope($u); $q = trim((string)($_GET['q'] ?? '')); $w = ''; $p = $tp;
        if ($q !== '') { $l = '%' . addcslashes($q, '%_\\') . '%'; $w = " AND CONCAT_WS(' ', c.first_name, c.last_name, c.email) LIKE ?"; $p[] = $l; }
        $rows = Db::all("SELECT c.id, c.first_name, c.last_name, c.email, c.phone, c.passport_country, c.passport_expiry, GROUP_CONCAT(DISTINCT CONCAT(t.id,':',REPLACE(t.name,'|',' '),':',tt.permission) SEPARATOR '|') trips
            FROM trip_travelers tt JOIN trips t ON t.id=tt.trip_id AND t.deleted_at IS NULL JOIN contacts c ON c.id=tt.contact_id AND c.deleted_at IS NULL WHERE $tw$w GROUP BY c.id ORDER BY c.last_name, c.first_name LIMIT 500", $p);
        $soon = gmdate('Y-m-d', strtotime('+6 months'));
        return ['items' => array_map(function ($r) use ($soon) { return ['contactId' => (int)$r['id'], 'name' => trim($r['first_name'] . ' ' . $r['last_name']), 'email' => $r['email'], 'phone' => $r['phone'],
            'passportCountry' => $r['passport_country'], 'passportExpiry' => $r['passport_expiry'], 'passportExpiresSoon' => $r['passport_expiry'] && $r['passport_expiry'] < $soon,
            'trips' => array_map(function ($x) { [$id, $n, $perm] = array_pad(explode(':', $x, 3), 3, ''); return ['id' => (int)$id, 'name' => $n, 'permission' => $perm]; }, array_filter(explode('|', (string)$r['trips'])))]; }, $rows)]; }
    /* ---- support requests become real tasks for an administrator ---- */
    public static function supportRequest(): array { $u = Auth::require('tasks.manage'); $d = Http::body(); $cat = Validate::enum($d, 'category', ['Platform question', 'Bug report', 'Access / permissions', 'Integration request', 'Other'], 'Other'); $sub = Validate::str($d, 'subject', 200, true); $det = Validate::str($d, 'details', 5000);
        $to = Db::one("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code IN ('owner','admin') AND u.is_active=1 AND u.id<>? ORDER BY r.code='admin' DESC, u.id LIMIT 1", [(int)$u['id']]) ?: Db::one("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code='owner' AND u.is_active=1 ORDER BY u.id LIMIT 1");
        $id = Db::insert("INSERT INTO tasks (title, description, priority, status, assigned_to, source, created_by, created_at, updated_at, version) VALUES (?,?,?,'todo',?,'Support request',?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)", [mb_substr("[$cat] $sub", 0, 255), trim(($det ?? '') . "\n\nFrom: " . $u['full_name']), $cat === 'Bug report' ? 'high' : 'normal', $to ? (int)$to['id'] : null, (int)$u['id']]);
        if ($to) Events::notify((int)$to['id'], 'task_assignment', 'Support request from ' . $u['full_name'] . ': ' . mb_substr($sub, 0, 150), 'task', $id, 'event'); Audit::log((int)$u['id'], 'support.requested', 'task', $id); return ['taskId' => $id, 'assignedTo' => $to ? (int)$to['id'] : null]; }
    /** Import the agency's Tern templates and two contacts (data/tern_chloe.json), owned by one staff member. Idempotent (source_key). */
    public static function importTern(): array { $u = Auth::require('staff.manage'); $d = Http::body();
        $owner = Db::one("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND r.is_staff=1 AND u.is_active=1", [(int)($d['ownerUserId'] ?? 0)]);
        if (!$owner) throw new HttpError(422, 'Choose an active staff member', ['ownerUserId' => 'Not an active staff member']);
        return self::runTernImport((int)$owner['id'], (int)$u['id'], !empty($d['dryRun'])); }
    /** Data import from the agency's spreadsheets (owner or administrator). Rows arrive in batches from the browser. */
    public static function importRows(): array { $u = Auth::require('staff.manage'); $d = Http::body();
        if (!self::hasColumn('bookings', 'source_key')) throw new HttpError(409, 'Apply database updates first (Settings › System check)');
        $owner = Db::one("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND r.is_staff=1 AND u.is_active=1", [(int)($d['ownerUserId'] ?? 0)]);
        if (!$owner) throw new HttpError(422, 'Choose an active staff member', ['ownerUserId' => 'Not an active staff member']);
        $rows = is_array($d['rows'] ?? null) ? array_slice($d['rows'], 0, 1000) : []; @set_time_limit(120);
        $r = \LTI\DataImport::run((string)($d['type'] ?? ''), $rows, (int)$owner['id'], (int)$u['id'], !empty($d['dryRun']));
        if (empty($d['dryRun'])) Audit::log((int)$u['id'], 'data.imported', 'system', null, ['type' => $d['type'] ?? '', 'added' => $r['added']]); return $r; }
    /** Decision 5: imported placeholder "bookings" ($0, no supplier) are itinerary items. Move each into its trip's Option 1 on the right day,
     *  then remove the placeholder if nothing else refers to it. Only rows created by the data import are touched. Runs from the scheduler. */
    public static function convertPlaceholderBookings(int $limit = 200): int { if (!self::hasColumn('bookings', 'source_key')) return 0;
        $rows = Db::all("SELECT b.*, t.start_date AS trip_start, t.end_date AS trip_end FROM bookings b JOIN trips t ON t.id=b.trip_id WHERE b.source_key LIKE 'import:booking:%' AND b.supplier_id IS NULL AND b.amount=0 ORDER BY b.trip_id, b.travel_date, b.id LIMIT " . max(1, $limit));
        $refs = ['emails', 'commissions', 'document_lines', 'tasks', 'payment_schedules', 'calls', 'invoices', 'documents', 'itinerary_activities', 'supplier_payables']; $moved = 0;
        $type = ['cruise' => 'cruise', 'flight' => 'flight', 'accommodation' => 'hotel', 'tour' => 'activity', 'transfer' => 'transfer', 'insurance' => 'note', 'other' => 'activity'];
        foreach ($rows as $b) { foreach ($refs as $tb) if (Db::one("SELECT 1 FROM $tb WHERE booking_id=? LIMIT 1", [$b['id']])) continue 2;
            Db::tx(function () use ($b, $type, &$moved) { $opt = Db::one('SELECT id FROM itinerary_options WHERE trip_id=? ORDER BY sort_order, id LIMIT 1', [$b['trip_id']]);
                $oid = $opt ? (int)$opt['id'] : Db::insert("INSERT INTO itinerary_options (trip_id, name, sort_order) VALUES (?, 'Option 1', 0)", [$b['trip_id']]);
                $day = 1; if ($b['travel_date'] && $b['trip_start']) $day = max(1, (int)floor((strtotime($b['travel_date']) - strtotime($b['trip_start'])) / 86400) + 1);
                $have = (int)Db::one('SELECT COUNT(*) n FROM itinerary_days WHERE option_id=?', [$oid])['n'];
                for ($i = $have; $i < $day; $i++) Db::insert("INSERT INTO itinerary_days (option_id, title, sort_order) VALUES (?, '', ?)", [$oid, $i]);
                $did = (int)Db::one('SELECT id FROM itinerary_days WHERE option_id=? ORDER BY sort_order, id LIMIT 1 OFFSET ' . ($day - 1), [$oid])['id'];
                $lines = array_values(array_filter(array_map('trim', explode("\n", (string)$b['notes'])), fn($l) => $l !== '' && $l !== 'Amount not given in Tern'));
                $title = mb_substr($lines[0] ?? ucfirst((string)$b['booking_type']), 0, 190); $desc = implode("\n", array_slice($lines, 1));
                $sort = (int)Db::one('SELECT COUNT(*) n FROM itinerary_activities WHERE day_id=?', [$did])['n'];
                Db::insert('INSERT INTO itinerary_activities (day_id, activity_type, title, description, confirmation_number, sort_order) VALUES (?,?,?,?,?,?)', [$did, $type[$b['booking_type']] ?? 'activity', $title, $desc ?: null, $b['confirmation_number'], $sort]);
                Db::exec('DELETE FROM booking_travelers WHERE booking_id=?', [$b['id']]); Db::exec('DELETE FROM bookings WHERE id=?', [$b['id']]); $moved++; }); }
        return $moved; }
    /** Library items imported from Tern or Revision 27 are shared with all staff (as in Tern); run once by the scheduler. */
    public static function shareImportedLibrary(): void { if (Db::one("SELECT 1 FROM app_settings WHERE setting_key='library_shared_v1'")) return; if (!self::hasColumn('content_templates', 'owner_user_id')) return;
        foreach (['content_templates', 'content_folders'] as $t) Db::exec("UPDATE $t SET owner_user_id=NULL WHERE origin IN ('tern','revision27')");
        Db::exec("INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('library_shared_v1', ?, UTC_TIMESTAMP())", [gmdate('c')]); }
    /** Automatic, once: when Chloe Sy's account exists and her Tern data is not in yet, import it (called by the scheduler). */
    public static function autoTernImport(): ?array { if (Db::one("SELECT 1 FROM app_settings WHERE setting_key='tern_auto_imported'")) return null;
        $c = Db::one("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE LOWER(TRIM(u.full_name))='chloe sy' AND r.is_staff=1 AND u.is_active=1 ORDER BY u.id LIMIT 1"); if (!$c) return null;
        if (!is_file(LTI_APP . '/data/tern_chloe.json')) return null;
        $r = self::runTernImport((int)$c['id'], (int)$c['id'], false);
        Db::exec("INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('tern_auto_imported', ?, UTC_TIMESTAMP())", [gmdate('c')]); return $r; }
    public static function runTernImport(int $oid, int $byId, bool $dry): array {
        $owner = Db::one('SELECT id, full_name FROM users WHERE id=?', [$oid]); $u = ['id' => $byId];
        $snap = json_decode((string)@file_get_contents(LTI_APP . '/data/tern_chloe.json'), true); if (!$snap) throw new HttpError(404, 'Tern data file not found: upload lti_app/data');
        $n = ['itineraryTemplates' => 0, 'itineraryFolders' => 0, 'automationFolders' => 0, 'automationTemplates' => 0, 'contacts' => 0, 'alreadyImported' => 0];
        $folder = function (string $section, string $name) use ($oid, $dry, &$n) { $key = 'tern:' . $section . ':' . sha1($name); $f = Db::one('SELECT id FROM content_folders WHERE source_key=?', [$key]); if ($f) { $n['alreadyImported']++; return (int)$f['id']; }
            $n[$section === 'itinerary' ? 'itineraryFolders' : 'automationFolders']++; if ($dry) return null;
            return Db::insert("INSERT INTO content_folders (name, parent_id, section, created_by, created_at, updated_at, origin, source_key, owner_user_id) VALUES (?,NULL,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),'tern',?,NULL)", [mb_substr($name, 0, 120), $section, $oid, $key]); };
        $tpl = function (string $kind, string $title, string $summary, array $body, string $key, string $counter) use ($oid, $u, $dry, &$n) { if (Db::one('SELECT id FROM content_templates WHERE source_key=?', [$key])) { $n['alreadyImported']++; return; } $n[$counter]++; if ($dry) return;
            Db::exec("INSERT INTO content_templates (folder_id, kind, title, summary, body_json, tags_json, status, created_by, updated_by, created_at, updated_at, version, origin, source_key, owner_user_id) VALUES (NULL,?,?,?,?,'[]','active',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,'tern',?,NULL)",
                [$kind, mb_substr($title, 0, 190), mb_substr($summary, 0, 500), json_encode($body, JSON_UNESCAPED_UNICODE), $oid, $oid, $key]); };
        $work = function () use ($snap, $folder, $tpl, $oid, $u, $dry, &$n) {
            foreach ($snap['itineraryFolders'] as $f) $folder('itinerary', $f);
            foreach ($snap['automationFolders'] as $f) $folder('workflows', $f);
            foreach ($snap['itineraryTemplates'] as $t) { $l = $t['locations']; $tpl('itinerary', $t['name'], count($l) . ' stops: ' . ($l ? $l[0] . ' to ' . end($l) : ''), ['source' => 'Tern', 'locations' => $l, 'ternUpdated' => $t['updated']], 'tern:itin:' . sha1($t['name']), 'itineraryTemplates'); }
            foreach ($snap['automationTemplates'] as $t) $tpl('workflow_reference', $t['name'], $t['trigger'] . ' · ' . $t['actions'], ['kind' => 'automation template', 'source' => 'Tern', 'appliesTo' => $t['appliesTo'], 'trigger' => $t['trigger'], 'actions' => $t['actions'], 'status' => $t['status'], 'ternUpdated' => $t['updated']], 'tern:auto:' . sha1($t['name']), 'automationTemplates');
            foreach ($snap['contacts'] as $c) { $ex = $c['email'] ? Db::one('SELECT id FROM contacts WHERE email=? AND deleted_at IS NULL', [$c['email']]) : Db::one('SELECT id FROM contacts WHERE first_name=? AND last_name=? AND email IS NULL AND deleted_at IS NULL', [$c['firstName'], $c['lastName']]);
                if ($ex) { $n['alreadyImported']++; if (!$dry) Db::exec('UPDATE contacts SET assigned_to=? WHERE id=?', [$oid, $ex['id']]); continue; } $n['contacts']++; if ($dry) continue;
                Db::exec("INSERT INTO contacts (first_name, last_name, email, contact_type, source, assigned_to, created_by, created_at, updated_at, version) VALUES (?,?,?,'client','Tern',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)", [$c['firstName'], $c['lastName'], $c['email'], $oid, (int)$u['id']]); } };
        if ($dry) $work(); else { Db::tx($work); \LTI\DataImport::placeInFolders(); } if (!$dry) Audit::log((int)$u['id'], 'tern.imported', 'user', $oid, $n);
        return ['dryRun' => $dry, 'owner' => $owner['full_name']] + $n; }
    /** Convert Tern automation templates into draft workflows (owner or administrator); safe to run again. */
    public static function ternWorkflows(): array { $u = Auth::require('staff.manage'); \LTI\DataImport::placeInFolders(); return \LTI\TernWorkflows::convert((int)$u['id'], !empty(Http::body()['dryRun'])); }
    /** Database updates delivered after the first install, with a column or setting that shows each one is applied. */
    const UPDATES = ['010_library_import.sql' => ['content_folders', 'section'], '028_v1117.sql' => ['payments', 'booking_id'], '029_v1120.sql' => ['invoices', 'recipient_type'], '030_v1129.sql' => ['users', 'phone'], '011_admin_settings.sql' => ['tags', 'origin'], '012_automation_import.sql' => ['workflows', 'source_key'], '013_staff_only_webcron.sql' => ['workflows', 'activated_at'], '014_library_owner.sql' => ['content_templates', 'owner_user_id'], '015_data_import.sql' => ['bookings', 'source_key'], '016_team_sharing.sql' => ['trips', 'agency_managed'], '017_library_summary.sql' => ['content_templates', 'body_summary'], '018_workflow_folders.sql' => ['workflows', 'folder'], '020_imap_calendar.sql' => ['calendar_links', 'id'], '021_statement_import.sql' => ['statement_imports', 'id'], '022_trip_cover.sql' => ['trips', 'cover_document_id'], '023_production_wording.sql' => ['app_settings', 'setting_key'], '024_v110.sql' => ['email_attachments', 'id'], '025_v111.sql' => ['booking_changes', 'id'], '026_v113.sql' => ['library_share_links', 'id'], '027_v1114.sql' => ['emails', 'deleted_at']];
    private static function hasColumn(string $t, string $c): bool { return (bool)Db::one('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?', [$t, $c]); }
    public static function systemCheck(): array { Auth::require('staff.manage'); $cfg = $GLOBALS['LTI_CFG'];
        $t = microtime(true); Db::one('SELECT 1 x'); $rt = round((microtime(true) - $t) * 1000, 1);
        $updates = []; foreach (self::UPDATES as $f => [$tb, $col]) $updates[$f] = self::hasColumn($tb, $col) ? 'applied' : 'MISSING';
        if (!Db::one("SELECT 1 FROM app_settings WHERE setting_key='webcron_last'")) $updates['013_staff_only_webcron.sql'] = 'MISSING';
        if (!Db::one("SELECT 1 FROM app_settings WHERE setting_key='wording_180'")) $updates['023_production_wording.sql'] = 'MISSING';
        if (!Db::one("SELECT 1 FROM app_settings WHERE setting_key='phones_1129'")) $updates['030_v1129.sql'] = 'MISSING';
        ksort($updates, SORT_NATURAL); // 1.11.30: listed in number order
        $files = ['WebCron (scheduler)' => method_exists('LTI\\WebCron', 'tick'), 'AutomationImport' => class_exists('LTI\\AutomationImport'), 'Library owner rules' => method_exists('LTI\\Controllers\\LibraryController', 'vis'), 'Staff button' => method_exists('LTI\\Controllers\\StaffController', 'create')];
        $log = $cfg['error_log'] ?? null; $log = $log ?: LTI_APP . '/storage/logs/php-error.log'; $recent = [];
        if (is_readable($log)) { $lines = array_slice(file($log, FILE_IGNORE_NEW_LINES) ?: [], -400); foreach ($lines as $l) if (strpos($l, '[LTI') !== false) $recent[] = mb_substr($l, 0, 400); $recent = array_slice($recent, -15); }
        $last = Db::hasTable('scheduler_runs') ? Db::one('SELECT source, started_at, finished_at, error FROM scheduler_runs ORDER BY id DESC LIMIT 1') : null;
        $schedAgo = $last ? max(0, time() - (int)strtotime($last['started_at'] . ' UTC')) : null;
        $scheduler = ['lastRunAt' => $last ? $last['started_at'] . ' UTC' : null, 'minutesAgo' => $schedAgo === null ? null : intdiv($schedAgo, 60), 'source' => $last ? ($last['source'] === 'cli' ? 'cron job' : 'web') : null, 'error' => $last['error'] ?? null,
            'text' => $last ? 'Scheduler last ran: ' . gmdate('M j, Y H:i', (int)strtotime($last['started_at'] . ' UTC')) . ' UTC (' . ($schedAgo < 120 ? 'just now' : intdiv($schedAgo, 60) . ' min ago') . ', ' . ($last['source'] === 'cli' ? 'cron job' : 'web') . ')' : 'Scheduler last ran: never'];
        $warn = []; if ($schedAgo === null || $schedAgo > 900) $warn[] = 'The scheduler has not run in the last 15 minutes. Set up the cron job (see the deploy guide) so automations, emails and reminders run.';
        if (!empty($cfg['db']['persistent'])) $warn[] = "Connection reuse is on ('persistent' => true). If you see database errors, remove it from config.php.";
        if (!\LTI\Mailer::configured()) $warn[] = 'Email sending is not set up (Back office › Email setup), so automation emails wait in the outbox.';
        if (in_array('MISSING', $updates, true)) $warn[] = 'Some database updates are missing: use Apply database updates.';
        foreach ($files as $n => $okf) if (!$okf) $warn[] = "An old or missing file was detected ($n): upload the full lti_app/src folder from the release.";
        return ['version' => is_file(LTI_APP . '/VERSION') ? trim((string)file_get_contents(LTI_APP . '/VERSION')) : 'unknown', 'php' => PHP_VERSION,
            'extensions' => array_combine($e = ['pdo_mysql', 'mbstring', 'openssl', 'fileinfo', 'curl', 'json'], array_map('extension_loaded', $e)),
            'databaseRoundTripMs' => $rt, 'dataImport' => json_decode((string)(Db::one("SELECT setting_value FROM app_settings WHERE setting_key='data_import_state'")['setting_value'] ?? 'null'), true), 'databaseUpdates' => $updates, 'files' => $files, 'scheduler' => $scheduler, 'warnings' => $warn, 'recentErrors' => $recent, 'ok' => count(array_filter($warn, function ($x) { return strpos($x, 'Email') !== 0; })) === 0]; }
    /** Apply missing database updates (owner only). Statements that are already applied are recognised and skipped. */
    public static function updateDatabase(): array { $u = Auth::require('staff.manage'); if (($u['role'] ?? '') !== 'owner') throw new HttpError(403, 'Only the owner can apply database updates'); $done = [];
        Db::clearSchemaCache();
        foreach (array_keys(self::UPDATES) as $f) { $sql = (string)@file_get_contents(LTI_APP . '/migrations/' . $f); if ($sql === '') { $done[$f] = 'file not found: upload lti_app/migrations'; continue; }
            $sql = preg_replace('/^\s*--.*$/m', '', $sql); $n = 0; $skipped = 0;
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $st) { try { Db::pdo()->exec($st); $n++; } catch (\PDOException $e) { $code = (int)($e->errorInfo[1] ?? 0); if (in_array($code, [1050, 1060, 1061, 1062], true)) { $skipped++; continue; } throw $e; } }
            $done[$f] = "$n applied, $skipped already present"; }
        try { $rep = \LTI\ImportRepair::run((int)$u['id']); $done['Imported data'] = \LTI\ImportRepair::summary($rep); } catch (\Throwable $e) { $done['Imported data'] = 'repair failed: ' . mb_substr($e->getMessage(), 0, 200); error_log('[LTI] import repair: ' . $e->getMessage()); }
        Audit::log((int)$u['id'], 'system.database_updated', 'system', null, $done); return ['updates' => $done] + self::systemCheck(); }
    /** Where the time goes on this server: database connection, one round trip, and a typical query. */
    public static function timing(): array { Auth::require('staff.manage'); $c = $GLOBALS['LTI_CFG']['db'];
        $t = microtime(true); $pdo = new \PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], (int)($c['port'] ?? 3306), $c['name']), $c['user'], $c['pass']); $connect = (microtime(true) - $t) * 1000;
        $t = microtime(true); for ($i = 0; $i < 5; $i++) $pdo->query('SELECT 1')->fetchColumn(); $trip = (microtime(true) - $t) * 1000 / 5;
        $t = microtime(true); $pdo->query('SELECT COUNT(*) FROM trips')->fetchColumn(); $query = (microtime(true) - $t) * 1000;
        return ['databaseConnectMs' => round($connect, 1), 'roundTripMs' => round($trip, 1), 'simpleQueryMs' => round($query, 1), 'phpVersion' => PHP_VERSION,
            'connectionReuse' => !empty($c['persistent']), 'advice' => $connect > 100 ? "Connecting to the database is slow on this host: add 'persistent' => true to the db line in config.php." : 'Database connection speed is fine.']; }
    /* ---- Revision 27 automations rebuilt as DRAFT workflows ---- */
    public static function importAutomations(): array { $u = Auth::require('workflows.manage'); if (!Auth::can('staff.manage')) throw new HttpError(403, 'Only administrators can rebuild prototype automations');
        $dry = !empty(Http::body()['dryRun']); $r = \LTI\AutomationImport::run($dry, (int)$u['id']); if (!$dry) Audit::log((int)$u['id'], 'automations.imported', 'workflow', null, ['created' => $r['created']]); return $r; }
    /* ---- Remove the Revision 27 sample library content (keeps anything still used, and folders holding the agency's own items) ---- */
    public static function removeSamples(): array { $u = Auth::require('staff.manage'); $dry = !empty(Http::body()['dryRun']); $out = ['libraryItems' => 0, 'folders' => 0, 'emailTemplates' => 0, 'emailTemplatesKept' => 0];
        $work = function () use (&$out, $dry) {
            $tpls = Db::all("SELECT id FROM email_templates WHERE origin='revision27'"); $wfActs = implode(' ', array_column(Db::all("SELECT actions_json FROM workflows WHERE status<>'archived'"), 'actions_json'));
            foreach ($tpls as $t) { $id = (int)$t['id']; $used = preg_match('/"templateId":' . $id . '\b/', $wfActs) || Db::one('SELECT id FROM emails WHERE template_id=? LIMIT 1', [$id]);
                if ($used) { $out['emailTemplatesKept']++; continue; } $out['emailTemplates']++; if (!$dry) Db::exec('DELETE FROM email_templates WHERE id=?', [$id]); }
            $out['libraryItems'] = (int)Db::one("SELECT COUNT(*) n FROM content_templates WHERE origin='revision27'")['n']; if (!$dry) Db::exec("DELETE FROM content_templates WHERE origin='revision27'");
            do { $leaves = Db::all("SELECT f.id FROM content_folders f WHERE f.origin='revision27' AND NOT EXISTS (SELECT 1 FROM content_folders c WHERE c.parent_id=f.id) AND NOT EXISTS (SELECT 1 FROM content_templates t WHERE t.folder_id=f.id" . ($dry ? " AND (t.origin IS NULL OR t.origin<>'revision27')" : '') . ")");
                if ($dry) { $out['folders'] = (int)Db::one("SELECT COUNT(*) n FROM content_folders f WHERE f.origin='revision27' AND NOT EXISTS (SELECT 1 FROM content_templates t WHERE t.folder_id=f.id AND (t.origin IS NULL OR t.origin<>'revision27'))")['n']; break; }
                foreach ($leaves as $l) Db::exec('DELETE FROM content_folders WHERE id=?', [$l['id']]); $out['folders'] += count($leaves); } while ($leaves);
        };
        if ($dry) $work(); else Db::tx($work); if (!$dry) Audit::log((int)$u['id'], 'library.samples_removed', 'library', null, $out); return ['dryRun' => $dry] + $out; }
    /* ---- Revision 27 settings import: configuration only; fictional contact details and sample legal text are not imported ---- */
    public static function importSettings(): array { $u = Auth::require('staff.manage'); $dry = !empty(Http::body()['dryRun']); $snap = LTI_APP . '/data/revision27_settings.json'; if (!is_file($snap)) throw new HttpError(404, 'Settings snapshot not found');
        $s = json_decode((string)file_get_contents($snap), true)['data']; $out = ['tags' => ['imported' => 0, 'skipped' => 0], 'settings' => ['imported' => [], 'kept existing' => []], 'notImported' => ['agency email, phone and email signature (fictional placeholders)', 'terms and conditions (sample legal text)']];
        foreach ($s['tripTags'] as $t) { if (Db::one('SELECT id FROM tags WHERE name=?', [$t])) { $out['tags']['skipped']++; continue; } $out['tags']['imported']++; if (!$dry) Db::exec("INSERT INTO tags (name, origin, created_at) VALUES (?,'revision27',UTC_TIMESTAMP())", [$t]); }
        $defaults = ['brand_color' => '#c19a3b', 'date_format' => 'MMM D, YYYY', 'week_start' => 'Sun', 'agency_timezone' => 'America/New_York'];
        foreach (['brand_color' => $s['set']['brand'] ?? null, 'date_format' => $s['set']['datefmt'] ?? null, 'week_start' => $s['set']['weekStart'] ?? null, 'agency_timezone' => $s['set']['tz'] ?? null, 'agency_name' => $s['set']['agency'] ?? null] as $k => $v) {
            if ($v === null) continue; $cur = SettingsController::get_($k); if ($cur !== '' && $cur !== ($defaults[$k] ?? null) && $cur !== $v) { $out['settings']['kept existing'][] = $k; continue; }
            $out['settings']['imported'][] = $k; if (!$dry) Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', [$k, (string)$v, (int)$u['id']]); }
        if (!$dry) Audit::log((int)$u['id'], 'settings.imported', 'settings', null, ['source' => 'revision27']); return ['dryRun' => $dry] + $out; }
}
