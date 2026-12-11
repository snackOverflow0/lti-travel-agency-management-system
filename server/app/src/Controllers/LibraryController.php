<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Audit, Db, Http, HttpError, Validate};
final class LibraryController {
    const KINDS = ['itinerary', 'activity', 'checklist', 'supplier_info', 'document', 'guide', 'task', 'workflow_reference'];
    const SECTIONS = ['general', 'itinerary', 'photos', 'tasks', 'workflows'];
    /** Private items (owner_user_id set) are visible only to their owner; NULL means shared with all staff. */
    /** Who can see a library item or folder: shared with all (no owner), the owner, the agency (view or edit), chosen people, or (for items) everyone who can see a shared folder it is in. */
    public static function vis(string $a): string { $me = (int)(Auth::user()['id'] ?? 0); $type = $a === 'f' ? 'folder' : 'template';
        if (!Db::hasColumn('content_templates', 'agency_access') || !Db::hasTable('library_shares')) return "($a.owner_user_id IS NULL OR $a.owner_user_id=$me)"; // before update 016
        $own = "($a.owner_user_id IS NULL OR $a.owner_user_id=$me OR $a.agency_access<>'none' OR EXISTS (SELECT 1 FROM library_shares ls WHERE ls.item_type='$type' AND ls.item_id=$a.id AND ls.user_id=$me))";
        if ($a === 'f') return $own;
        return "($own OR ($a.folder_id IS NOT NULL AND EXISTS (SELECT 1 FROM content_folders pf WHERE pf.id=$a.folder_id AND pf.owner_user_id IS NOT NULL AND (pf.agency_access<>'none' OR EXISTS (SELECT 1 FROM library_shares fs WHERE fs.item_type='folder' AND fs.item_id=pf.id AND fs.user_id=$me)))))"; }
    /** Edit rights: no owner, the owner, agency edit access, or a person (or folder) share with edit rights. View-only items can still be duplicated. */
    private static function requireEdit(array $t): void { $me = (int)(Auth::user()['id'] ?? 0);
        if ($t['owner_user_id'] === null || (int)$t['owner_user_id'] === $me || ($t['agency_access'] ?? 'edit') === 'edit' || Auth::can('staff.manage') || !Db::hasTable('library_shares')) return;
        if (Db::one("SELECT 1 FROM library_shares WHERE item_type='template' AND item_id=? AND user_id=? AND can_edit=1", [(int)$t['id'], $me])) return;
        if (!empty($t['folder_id']) && Db::one("SELECT 1 FROM library_shares WHERE item_type='folder' AND item_id=? AND user_id=? AND can_edit=1", [(int)$t['folder_id'], $me])) return;
        throw new HttpError(403, 'This item is shared with you as view only'); }
    private static function folder(int $id): array { $f = Db::one('SELECT * FROM content_folders f WHERE f.id=? AND ' . self::vis('f'), [$id]); if (!$f) throw new HttpError(404, 'Folder not found'); return $f; }
    private static function tpl(int $id): array { $t = Db::one('SELECT t.*, u.full_name updater FROM content_templates t LEFT JOIN users u ON u.id=t.updated_by WHERE t.id=? AND ' . self::vis('t'), [$id]); if (!$t) throw new HttpError(404, 'Template not found'); return $t; }
    /** Small fields kept in list responses. Full bodies (imported itinerary days can be hundreds of KB) load with GET /library/templates/{id}. */
    const SUMMARY_KEYS = ['source', 'ternUpdated', 'type', 'documentId', 'mime', 'size', 'location', 'supplier', 'kind', 'trigger', 'appliesTo', 'status', 'actions', 'folder', 'cover', 'coverDocumentId', 'priority', 'dueInDays'];
    public static function summarize(array $b): array {
        $o = []; foreach (self::SUMMARY_KEYS as $k) if (array_key_exists($k, $b) && (is_scalar($b[$k]) || $b[$k] === null)) $o[$k] = is_string($b[$k]) ? mb_substr($b[$k], 0, 300) : $b[$k];
        $loc = isset($b['locations']) && is_array($b['locations']) ? array_values(array_filter($b['locations'], function ($x) { return is_string($x) && trim($x) !== '' && strtolower(trim($x)) !== 'null'; })) : [];
        $o['locations'] = array_slice($loc, 0, 1); $o['locationCount'] = count($loc); $o['lastLocation'] = $loc ? end($loc) : null;
        $o['dayCount'] = isset($b['days']) && is_array($b['days']) ? count($b['days']) : 0;
        $o['itemCount'] = isset($b['items']) && is_array($b['items']) ? count($b['items']) : 0;
        return $o; }
    /** Is the image file of a library photo really on the server? (Photos whose files were lost show a placeholder and can be uploaded again.) */
    private static array $fileOk = [];
    public static function photoFileExists(int $docId): bool { if (!$docId) return false; if (isset(self::$fileOk[$docId])) return self::$fileOk[$docId];
        $d = Db::one("SELECT stored_name FROM documents WHERE id=? AND deleted_at IS NULL", [$docId]); $dir = rtrim($GLOBALS['LTI_CFG']['storage_dir'] ?? (LTI_APP . '/storage/documents'), '/\\');
        return self::$fileOk[$docId] = $d && preg_match('#^\d{4}/\d{2}/[a-f0-9]{64}(\.(jpg|png|gif|webp))?$#', (string)$d['stored_name']) && is_file($dir . '/' . $d['stored_name']); }
    /** Check many photo files with one query instead of one per photo. */
    public static function prefetchFiles(array $ids): void { $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($i) { return $i > 0 && !isset(self::$fileOk[$i]); }))); if (!$ids) return;
        $dir = rtrim($GLOBALS['LTI_CFG']['storage_dir'] ?? (LTI_APP . '/storage/documents'), '/\\');
        foreach (array_chunk($ids, 500) as $ch) { $found = []; foreach (Db::all('SELECT id, stored_name FROM documents WHERE deleted_at IS NULL AND id IN (' . implode(',', $ch) . ')') as $d) $found[(int)$d['id']] = (string)$d['stored_name'];
            foreach ($ch as $i) self::$fileOk[$i] = isset($found[$i]) && preg_match('#^\d{4}/\d{2}/[a-f0-9]{64}(\.(jpg|png|gif|webp))?$#', $found[$i]) && is_file($dir . '/' . $found[$i]); } }
    /** GET /library/photos/missing: every photo whose file is not on the server, with its folder path, so it can be copied again. */
    public static function missingPhotos(): array { Auth::require('library.manage'); $folders = []; foreach (Db::all("SELECT id, name, parent_id FROM content_folders WHERE section='photos'") as $f) $folders[(int)$f['id']] = $f;
        $path = function (?int $id) use ($folders) { $p = []; for ($g = 0; $id && isset($folders[$id]) && $g < 20; $g++) { array_unshift($p, $folders[$id]['name']); $id = $folders[$id]['parent_id'] === null ? null : (int)$folders[$id]['parent_id']; } return implode(' / ', $p); };
        $out = []; $checked = 0; $rows = Db::all("SELECT id, title, folder_id, body_json, created_at FROM content_templates WHERE kind='document' AND status='active' AND body_json LIKE '%\"type\":\"photo\"%' ORDER BY id");
        self::prefetchFiles(array_map(function ($t) { $b = json_decode((string)$t['body_json'], true) ?: []; return (int)($b['documentId'] ?? 0); }, $rows));
        foreach ($rows as $t) { $b = json_decode((string)$t['body_json'], true) ?: []; $checked++;
            if (self::photoFileExists((int)($b['documentId'] ?? 0))) continue;
            $out[] = ['id' => (int)$t['id'], 'documentId' => (int)($b['documentId'] ?? 0), 'title' => $t['title'], 'location' => (string)($b['location'] ?? ''), 'folderId' => $t['folder_id'] === null ? null : (int)$t['folder_id'], 'folder' => $path($t['folder_id'] === null ? null : (int)$t['folder_id']), 'createdAt' => $t['created_at']]; }
        return ['checked' => $checked, 'missing' => count($out), 'items' => $out]; }
    /** PUT /library/photos/{id}/document {documentId}: points a library photo at a newly uploaded file (used to replace a missing file). */
    public static function relinkPhoto(array $pa): array { $u = Auth::require('library.manage'); $d = Http::body(); $t = Db::one("SELECT * FROM content_templates WHERE id=? AND kind='document' AND status='active'", [(int)$pa['id']]); if (!$t) throw new HttpError(404, 'Photo not found');
        $b = json_decode((string)$t['body_json'], true) ?: []; if (($b['type'] ?? '') !== 'photo') throw new HttpError(422, 'This library item is not a photo');
        $doc = Db::one("SELECT id, mime_type, size_bytes FROM documents WHERE id=? AND category='library' AND deleted_at IS NULL", [(int)($d['documentId'] ?? 0)]); if (!$doc || strpos((string)$doc['mime_type'], 'image/') !== 0) throw new HttpError(422, Validate::MSG, ['documentId' => 'Upload the image to the library first']);
        $old = (int)($b['documentId'] ?? 0); $b['documentId'] = (int)$doc['id']; $b['mime'] = $doc['mime_type']; $b['size'] = (int)$doc['size_bytes']; $b['replacedDocumentId'] = $old;
        Db::exec('UPDATE content_templates SET body_json=?, ' . (Db::hasColumn('content_templates', 'body_summary') ? 'body_summary=NULL, ' : '') . 'updated_by=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [json_encode($b, JSON_UNESCAPED_UNICODE), (int)$u['id'], $t['id']]);
        Audit::log((int)$u['id'], 'library.photo_relinked', 'template', $t['id'], ['from' => $old, 'to' => (int)$doc['id']]); unset(self::$fileOk[(int)$doc['id']]);
        return ['ok' => true, 'id' => (int)$t['id'], 'documentId' => (int)$doc['id']]; }
    private static ?array $usage = null;
    private static function usageCount(int $id): int { if (self::$usage !== null && array_key_exists($id, self::$usage)) return self::$usage[$id]; return (int)Db::one('SELECT COUNT(*) n FROM content_template_usage WHERE template_id=?', [$id])['n']; }
    public static function placesFrom(array $days): array { $out = [];
        foreach ($days as $d) { if (!is_array($d)) continue; $p = trim((string)($d['title'] ?? $d['place'] ?? ''));
            if ($p === '' && !empty($d['items'][0])) $p = trim((string)($d['items'][0]['place'] ?? $d['items'][0]['title'] ?? ''));
            $p = (string)preg_replace('/^(day\s*\d+\s*[:·-]\s*)/i', '', $p); if ($p !== '' && !preg_match('/^(sail|cruise|explore|scenic|at sea)/i', $p) && !in_array($p, $out, true)) $out[] = $p; }
        return $out; }
    private static function out(array $t, bool $summary = false): array {
        if ($summary) { $b = isset($t['body_summary']) && $t['body_summary'] !== null ? json_decode($t['body_summary'], true) : null; if (!is_array($b)) $b = self::summarize(json_decode((string)($t['body_json'] ?? '[]'), true) ?: []); }
        else $b = json_decode($t['body_json'], true);
        $title = (string)$t['title']; $missing = null;
        if (is_array($b) && ($b['type'] ?? '') === 'photo') {
            // Photos copied from Tern are all called "image.png": show the place instead.
            if (preg_match('/^(image|img|photo)[-_ ]?\d*\.(png|jpe?g|gif|webp)$/i', $title) && trim((string)($b['location'] ?? '')) !== '') $title = trim((string)$b['location']);
            $missing = !self::photoFileExists((int)($b['documentId'] ?? 0)); }
        // itineraries saved without a locations list (e.g. Rhine Getaway – Basel to Amsterdam): take the places from the days
        if (is_array($b) && $t['kind'] === 'itinerary' && empty($b['locations']) && !$summary && !empty($b['days']) && is_array($b['days'])) { $b['locations'] = self::placesFrom($b['days']); }
        elseif (is_array($b) && $t['kind'] === 'itinerary' && $summary && empty($b['locations']) && empty($b['locationCount'])) { $full = json_decode((string)($t['body_json'] ?? ''), true); if (is_array($full) && !empty($full['days'])) { $pl = self::placesFrom($full['days']); $b['locations'] = array_slice($pl, 0, 1); $b['locationCount'] = count($pl); $b['lastLocation'] = $pl ? end($pl) : null; } }
        return ['origin' => $t['origin'] ?? null, 'id' => (int)$t['id'], 'folderId' => $t['folder_id'] === null ? null : (int)$t['folder_id'], 'kind' => $t['kind'], 'title' => $title, 'fileMissing' => $missing, 'summary' => $t['summary'], 'body' => $b, 'summaryOnly' => $summary, 'ownerUserId' => isset($t['owner_user_id']) && $t['owner_user_id'] !== null ? (int)$t['owner_user_id'] : null,
        'tags' => $t['tags_json'] ? json_decode($t['tags_json'], true) : [], 'status' => $t['status'], 'version' => (int)$t['version'], 'updatedAt' => $t['updated_at'], 'updatedBy' => $t['updater'] ?? null,
        'usageCount' => self::usageCount((int)$t['id'])]; }
    public static function folders(): array { Auth::require('library.view'); $sec = (string)($_GET['section'] ?? ''); if ($sec !== '') Validate::enum(['s' => $sec], 's', self::SECTIONS);
        $rows = Db::all("SELECT f.*, (SELECT COUNT(*) FROM content_templates t WHERE t.folder_id=f.id AND t.status='active' AND " . self::vis('t') . ") n FROM content_folders f WHERE " . self::vis('f') . ($sec !== '' ? ' AND f.section=' . Db::pdo()->quote($sec) : '') . " ORDER BY f.name");
        // templateCount includes every sub-folder at any depth (a parent such as Ocean that only holds sub-folders used to show 0).
        $kids = []; $direct = []; foreach ($rows as $r) { $direct[(int)$r['id']] = (int)$r['n']; if ($r['parent_id'] !== null) $kids[(int)$r['parent_id']][] = (int)$r['id']; }
        $total = function (int $id, int $depth = 0) use (&$total, $kids, $direct) { $n = $direct[$id] ?? 0; if ($depth < 20) foreach ($kids[$id] ?? [] as $k) $n += $total($k, $depth + 1); return $n; };
        return ['items' => array_map(function ($r) use ($total, $kids) { $id = (int)$r['id']; return ['id' => $id, 'name' => $r['name'], 'section' => $r['section'], 'origin' => $r['origin'], 'parentId' => $r['parent_id'] === null ? null : (int)$r['parent_id'],
            'templateCount' => $total($id), 'directCount' => (int)$r['n'], 'childFolderCount' => count($kids[$id] ?? [])]; }, $rows)]; }
    private static function parent(array $d, ?int $self): ?int {
        if (!array_key_exists('parentId', $d) || $d['parentId'] === null || $d['parentId'] === '') return null;
        $pid = (int)$d['parentId']; self::folder($pid);
        for ($x = $pid, $guard = 0; $x !== null && $guard < 50; $guard++) { if ($self !== null && $x === $self) throw new HttpError(422, 'A folder cannot be moved inside itself'); $r = Db::one('SELECT parent_id FROM content_folders WHERE id=?', [$x]); $x = $r && $r['parent_id'] !== null ? (int)$r['parent_id'] : null; }
        return $pid;
    }
    private static function uniqueName(string $name, ?int $parent, int $except, string $section = 'general'): void { if (Db::one('SELECT id FROM content_folders WHERE section=' . Db::pdo()->quote($section) . ' AND name=? AND ' . ($parent === null ? 'parent_id IS NULL' : 'parent_id=' . $parent) . ' AND id<>?', [$name, $except])) throw new HttpError(409, 'A folder with this name already exists here'); }
    public static function createFolder(): array { $u = Auth::require('library.manage'); $d = Http::body(); $name = Validate::str($d, 'name', 120, true); $p = self::parent($d, null); $sec = Validate::enum($d, 'section', self::SECTIONS, $p ? self::folder($p)['section'] : 'general'); self::uniqueName($name, $p, 0, $sec);
        $id = Db::insert('INSERT INTO content_folders (name,parent_id,section,created_by,created_at,updated_at) VALUES (?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())', [$name, $p, $sec, (int)$u['id']]); Audit::log((int)$u['id'], 'library.folder_created', 'folder', $id); return ['folder' => ['id' => $id, 'name' => $name, 'parentId' => $p]]; }
    public static function updateFolder(array $pa): array { $u = Auth::require('library.manage'); $f = self::folder((int)$pa['id']); $d = Http::body(); $name = array_key_exists('name', $d) ? Validate::str($d, 'name', 120, true) : $f['name'];
        $p = array_key_exists('parentId', $d) ? self::parent($d, (int)$f['id']) : ($f['parent_id'] === null ? null : (int)$f['parent_id']); self::uniqueName($name, $p, (int)$f['id'], $f['section']);
        Db::exec('UPDATE content_folders SET name=?, parent_id=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [$name, $p, $f['id']]); Audit::log((int)$u['id'], 'library.folder_updated', 'folder', $f['id']); return ['folder' => ['id' => (int)$f['id'], 'name' => $name, 'parentId' => $p]]; }
    public static function deleteFolder(array $pa): array { $u = Auth::require('library.manage'); $f = self::folder((int)$pa['id']);
        if (Db::one('SELECT id FROM content_templates WHERE folder_id=? LIMIT 1', [$f['id']]) || Db::one('SELECT id FROM content_folders WHERE parent_id=? LIMIT 1', [$f['id']])) throw new HttpError(409, 'Move or archive the folder’s contents first');
        Db::exec('DELETE FROM library_shares WHERE entity_type=? AND entity_id=?', ['folder', $f['id']]); Db::exec('DELETE FROM content_folders WHERE id=?', [$f['id']]); Audit::log((int)$u['id'], 'library.folder_deleted', 'folder', $f['id']); return ['ok' => true]; }
    /** GET /library/templates
     *  ?kind=itinerary or kind=activity,checklist · folderId=<id>|none · q=search · tag=photo · status=active|archived|all
     *  ?summary=1 returns light bodies (see SUMMARY_KEYS) · page / perPage (perPage max 500; default 50 with summary=1, 500 otherwise for older screens)
     *  Response: items, total, page, perPage. */
    public static function list(): array {
        Auth::require('library.view'); $w = [self::vis('t')]; $p = [];
        $st = (string)($_GET['status'] ?? 'active'); if ($st !== 'all') { Validate::enum(['s' => $st], 's', ['active', 'archived']); $w[] = 't.status=?'; $p[] = $st; }
        if (($k = (string)($_GET['kind'] ?? '')) !== '') { $kinds = array_values(array_unique(array_filter(explode(',', $k))));
            foreach ($kinds as $kk) Validate::enum(['k' => $kk], 'k', self::KINDS); $w[] = 't.kind IN (' . implode(',', array_fill(0, count($kinds), '?')) . ')'; $p = array_merge($p, $kinds); }
        if (isset($_GET['folderId']) && $_GET['folderId'] !== '') { if ($_GET['folderId'] === 'none') $w[] = 't.folder_id IS NULL'; else { $w[] = 't.folder_id=?'; $p[] = (int)$_GET['folderId']; } }
        // tab: mine = everything I own or the agency shares (default); shared = items another person owns and shared with me
        if (($_GET['scope'] ?? '') === 'shared' && Db::hasColumn('content_templates', 'owner_user_id')) { $w[] = 't.owner_user_id IS NOT NULL AND t.owner_user_id<>' . (int)(Auth::user()['id'] ?? 0); }
        elseif (($_GET['scope'] ?? '') === 'mine' && Db::hasColumn('content_templates', 'owner_user_id')) { $w[] = '(t.owner_user_id IS NULL OR t.owner_user_id=' . (int)(Auth::user()['id'] ?? 0) . ')'; }
        if (($tag = trim((string)($_GET['tag'] ?? ''))) !== '') { $w[] = 't.tags_json LIKE ?'; $p[] = '%' . addcslashes(json_encode(mb_substr($tag, 0, 40)), '%_\\') . '%'; }
        $summary = !empty($_GET['summary']);
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $like = '%' . addcslashes($q, '%_\\') . '%';
            if ($summary) { $w[] = '(t.title LIKE ? OR t.summary LIKE ? OR t.tags_json LIKE ?)'; array_push($p, $like, $like, $like); }
            else { $w[] = '(t.title LIKE ? OR t.summary LIKE ? OR t.tags_json LIKE ? OR t.body_json LIKE ?)'; array_push($p, $like, $like, $like, $like); } }
        $per = (int)($_GET['perPage'] ?? ($summary ? 50 : 500)); $per = max(1, min(500, $per)); $page = max(1, (int)($_GET['page'] ?? 1));
        // 1.11.19: full itinerary bodies are large (World Voyages are 1.5 MB+); 293 of them came to 54 MB and 14-28 s, which can stall the host. Unless light summaries are asked for, at most 25 a page.
        if (!$summary && in_array('itinerary', array_map('trim', explode(',', (string)($_GET['kind'] ?? ''))), true)) $per = min($per, 25);
        $where = 'WHERE ' . implode(' AND ', $w);
        $total = (int)Db::one("SELECT COUNT(*) n FROM content_templates t $where", $p)['n'];
        $hasSum = Db::hasColumn('content_templates', 'body_summary');
        $cols = $summary ? 't.id, t.folder_id, t.kind, t.title, t.summary, t.tags_json, t.status, t.version, t.updated_at, t.origin' . (Db::hasColumn('content_templates', 'owner_user_id') ? ', t.owner_user_id' : '') . ($hasSum ? ', t.body_summary, CASE WHEN t.body_summary IS NULL THEN t.body_json ELSE NULL END body_json' : ', t.body_json') : 't.*';
        $rows = Db::all("SELECT $cols, u.full_name updater FROM content_templates t LEFT JOIN users u ON u.id=t.updated_by $where ORDER BY t.title LIMIT $per OFFSET " . (($page - 1) * $per), $p);
        // usage counts for the whole page in one query (was one query per template)
        self::$usage = []; $ids = array_map(function ($r) { return (int)$r['id']; }, $rows);
        if ($ids) { foreach ($ids as $id) self::$usage[$id] = 0; foreach (Db::all('SELECT template_id, COUNT(*) n FROM content_template_usage WHERE template_id IN (' . implode(',', $ids) . ') GROUP BY template_id') as $r) self::$usage[(int)$r['template_id']] = (int)$r['n']; }
        // remember summaries that had to be computed, so the next listing never reads the full body
        if ($summary && $hasSum) foreach ($rows as $r) if (($r['body_summary'] ?? null) === null && isset($r['body_json'])) {
            $sumJson = json_encode(self::summarize(json_decode((string)$r['body_json'], true) ?: []), JSON_UNESCAPED_UNICODE); Db::exec('UPDATE content_templates SET body_summary=? WHERE id=?', [$sumJson, $r['id']]); }
        self::prefetchFiles(array_map(function ($r) use ($summary) { $b = $summary && isset($r['body_summary']) && $r['body_summary'] !== null ? json_decode((string)$r['body_summary'], true) : json_decode((string)($r['body_json'] ?? '[]'), true); return is_array($b) && ($b['type'] ?? '') === 'photo' ? (int)($b['documentId'] ?? 0) : 0; }, $rows));
        $items = array_map(function ($r) use ($summary) { return self::out($r, $summary); }, $rows); self::$usage = null;
        return ['items' => $items, 'total' => $total, 'page' => $page, 'perPage' => $per];
    }
    public static function get(array $pa): array { Auth::require('library.view'); return ['template' => self::out(self::tpl((int)$pa['id']))]; }
    /** 1.11.18: an itinerary video is a Vimeo or YouTube embed link (never a hosted file). Returns the player URL, or null. */
    public static function videoUrl(string $u): ?string { $u = trim($u);
        if (preg_match('#^https://player\.vimeo\.com/video/(\d+)#', $u, $m) || preg_match('#^https://(?:www\.)?vimeo\.com/(\d+)#', $u, $m)) return 'https://player.vimeo.com/video/' . $m[1];
        if (preg_match('#^https://(?:www\.)?youtube(?:-nocookie)?\.com/(?:embed/|watch\?v=)([\w-]{6,})#', $u, $m) || preg_match('#^https://youtu\.be/([\w-]{6,})#', $u, $m)) return 'https://www.youtube-nocookie.com/embed/' . $m[1];
        return null; }
    public static function cleanVideos($v): array { $out = []; $seen = [];
        foreach (array_slice(is_array($v) ? $v : [], 0, 12) as $x) { $url = self::videoUrl(is_array($x) ? (string)($x['url'] ?? '') : (string)$x); if (!$url || isset($seen[$url])) continue; $seen[$url] = 1;
            $out[] = ['url' => $url, 'title' => is_array($x) ? mb_substr(trim((string)($x['title'] ?? '')), 0, 120) : '', 'source' => is_array($x) ? mb_substr((string)($x['source'] ?? ''), 0, 20) : '']; }
        return $out; }
    /** Key for matching itinerary names across Tern and LTI: case, spacing around dashes and curly quotes don't matter. */
    public static function nameKey(string $s): string { $s = mb_strtolower(str_replace(['–', '—', '‘', '’'], ['-', '-', "'", "'"], $s));
        return trim((string)preg_replace(['/\s*-\s*/u', '/\s+/u'], ['-', ' '], $s)); }
    /** 1.11.18: copy the video embeds of Tern's itinerary templates (lti_app/data/tern_videos_1118.json, read from Tern on Nov 22, 2026)
     *  into the Library itineraries with the same name. Each entry is the first 12 characters of sha1(name key) and the Vimeo link.
     *  Every LTI itinerary with that name gets it (copies included). Adds missing videos only; dryRun reports without saving. */
    public static function copyTernVideos(): array { $u = Auth::require('library.manage'); if (!Auth::can('staff.manage')) throw new HttpError(403, 'Only administrators can copy the Tern videos');
        $d = Http::body(); $dry = !empty($d['dryRun']); $f = LTI_APP . '/data/tern_videos_1118.json';
        if (isset($d['items']) && is_array($d['items'])) $list = $d['items'];
        elseif (is_file($f)) $list = json_decode((string)file_get_contents($f), true) ?: [];
        else throw new HttpError(422, 'The Tern video list was not found on the server (lti_app/data/tern_videos_1118.json). The videos were already copied on Nov 22, 2026, so nothing needs doing.');
        $want = []; foreach ($list as $x) { $h = strtolower((string)($x['h'] ?? '')); $url = self::videoUrl((string)($x['video'] ?? '')); if (preg_match('/^[0-9a-f]{12}$/', $h) && $url) $want[$h][] = $url; }
        $out = ['ternTemplates' => count($want), 'matchedNames' => 0, 'templatesUpdated' => 0, 'videosAdded' => 0, 'alreadyThere' => 0, 'examples' => [], 'dryRun' => $dry]; $hit = [];
        foreach (Db::all("SELECT id, title, body_json FROM content_templates WHERE kind='itinerary' AND status<>'archived' ORDER BY id") as $t) { $h = substr(sha1(self::nameKey((string)$t['title'])), 0, 12); if (!isset($want[$h])) continue; $hit[$h] = 1;
            $b = json_decode((string)$t['body_json'], true) ?: []; $cur = self::cleanVideos($b['videos'] ?? []); $have = array_column($cur, 'url'); $add = array_values(array_diff(array_unique($want[$h]), $have));
            if (!$add) { $out['alreadyThere']++; continue; } foreach ($add as $url) $cur[] = ['url' => $url, 'title' => '', 'source' => 'Tern']; $b['videos'] = $cur; $out['templatesUpdated']++; $out['videosAdded'] += count($add);
            if (count($out['examples']) < 5) $out['examples'][] = ['id' => (int)$t['id'], 'title' => $t['title'], 'videos' => $add];
            if (!$dry) Db::exec('UPDATE content_templates SET body_json=?, updated_by=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [json_encode($b, JSON_UNESCAPED_UNICODE), (int)$u['id'], (int)$t['id']]); }
        $out['matchedNames'] = count($hit); $out['notInLti'] = count($want) - count($hit);
        if (!$dry) Audit::log((int)$u['id'], 'library.tern_videos_copied', 'template', null, ['templates' => $out['templatesUpdated'], 'videos' => $out['videosAdded']]);
        return $out; }
    private static function fields(array $d, ?array $cur): array {
        $body = $d['body'] ?? ($cur ? json_decode($cur['body_json'], true) : []); if (!is_array($body)) throw new HttpError(422, Validate::MSG, ['body' => 'Invalid content']);
        if (isset($body['videos'])) $body['videos'] = self::cleanVideos($body['videos']); // 1.11.18: embed links only
        if (isset($body['photos'])) $body['photos'] = array_values(array_slice(array_filter(array_map('intval', (array)$body['photos'])), 0, 3)); // 1.11.33: up to 3 photos per itinerary
        $json = json_encode($body, JSON_UNESCAPED_UNICODE); if (strlen($json) > 4000000) throw new HttpError(413, 'Template content is too large');
        $folder = array_key_exists('folderId', $d) ? ($d['folderId'] === null || $d['folderId'] === '' ? null : (int)self::folder((int)$d['folderId'])['id']) : ($cur ? $cur['folder_id'] : null);
        $tags = isset($d['tags']) && is_array($d['tags']) ? array_slice(array_values(array_unique(array_filter(array_map(function ($x) { return mb_substr(trim((string)$x), 0, 40); }, $d['tags'])))), 0, 20) : ($cur && $cur['tags_json'] ? json_decode($cur['tags_json'], true) : []);
        return ['folder_id' => $folder, 'kind' => Validate::enum($d, 'kind', self::KINDS, $cur ? $cur['kind'] : null) ?? (function () { throw new HttpError(422, Validate::MSG, ['kind' => 'Required']); })(),
            'title' => Validate::str($d, 'title', 190, $cur === null) ?? $cur['title'], 'summary' => array_key_exists('summary', $d) ? Validate::str($d, 'summary', 500) : ($cur ? $cur['summary'] : null), 'body_json' => $json, 'tags_json' => json_encode($tags, JSON_UNESCAPED_UNICODE)]
            + (Db::hasColumn('content_templates', 'body_summary') ? ['body_summary' => json_encode(self::summarize($body), JSON_UNESCAPED_UNICODE)] : []);
    }
    public static function create(): array { $u = Auth::require('library.manage'); $f = self::fields(Http::body(), null); $cols = array_keys($f);
        $id = Db::insert('INSERT INTO content_templates (' . implode(',', $cols) . ',status,created_by,updated_by,created_at,updated_at,version) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ",'active',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)", array_merge(array_values($f), [(int)$u['id'], (int)$u['id']]));
        Audit::log((int)$u['id'], 'library.template_created', 'template', $id); return ['template' => self::out(self::tpl($id))]; }
    public static function update(array $pa): array { $u = Auth::require('library.manage'); $cur = self::tpl((int)$pa['id']); self::requireEdit($cur); $d = Http::body();
        if (isset($d['version']) && (int)$d['version'] !== (int)$cur['version']) throw new HttpError(409, 'This template was changed by someone else. Reload and try again.');
        $f = self::fields($d, $cur); $sets = implode(',', array_map(function ($c) { return "$c=?"; }, array_keys($f)));
        Db::exec("UPDATE content_templates SET $sets, updated_by=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?", array_merge(array_values($f), [(int)$u['id'], $cur['id']]));
        Audit::log((int)$u['id'], 'library.template_updated', 'template', $cur['id']); return ['template' => self::out(self::tpl((int)$cur['id']))]; }
    public static function duplicate(array $pa): array { $u = Auth::require('library.manage'); $cur = self::tpl((int)$pa['id']);
        $id = Db::insert("INSERT INTO content_templates (folder_id,kind,title,summary,body_json,tags_json,status,created_by,updated_by,created_at,updated_at,version,owner_user_id) VALUES (?,?,?,?,?,?,'active',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1," . ($cur['owner_user_id'] === null ? 'NULL' : (int)$cur['owner_user_id']) . ")", [$cur['folder_id'], $cur['kind'], mb_substr($cur['title'] . ' (copy)', 0, 190), $cur['summary'], $cur['body_json'], $cur['tags_json'], (int)$u['id'], (int)$u['id']]);
        if (Db::hasColumn('content_templates', 'body_summary')) Db::exec('UPDATE content_templates SET body_summary=(SELECT x.s FROM (SELECT body_summary s FROM content_templates WHERE id=?) x) WHERE id=?', [$cur['id'], $id]);
        Audit::log((int)$u['id'], 'library.template_duplicated', 'template', $id, ['from' => (int)$cur['id']]); return ['template' => self::out(self::tpl($id))]; }
    public static function archive(array $pa, bool $restore = false): array { $u = Auth::require('library.manage'); $cur = self::tpl((int)$pa['id']); self::requireEdit($cur);
        Db::exec('UPDATE content_templates SET status=?, updated_by=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$restore ? 'active' : 'archived', (int)$u['id'], $cur['id']]);
        Audit::log((int)$u['id'], $restore ? 'library.template_restored' : 'library.template_archived', 'template', $cur['id']); return ['template' => self::out(self::tpl((int)$cur['id']))]; }
    /** Use a template on a trip: activity templates are appended to a day of the trip draft; checklists add packing items; every use is recorded. */
    public static function useOnTrip(array $pa): array {
        $u = Auth::require('trips.edit'); Auth::require('library.view'); $t = self::tpl((int)$pa['id']); if ($t['status'] !== 'active') throw new HttpError(409, 'Archived templates cannot be used');
        $d = Http::body(); $trip = TripController::findRow($u, (int)($d['tripId'] ?? 0)); $body = json_decode($t['body_json'], true) ?: []; $actId = null;
        Db::tx(function () use ($t, $d, $trip, $body, $u, &$actId) {
            if ($t['kind'] === 'activity') {
                $day = Db::one('SELECT d.id FROM itinerary_days d JOIN itinerary_options o ON o.id=d.option_id WHERE d.id=? AND o.trip_id=?', [(int)($d['dayId'] ?? 0), $trip['id']]);
                if (!$day) throw new HttpError(422, Validate::MSG, ['dayId' => 'Choose a day of this trip']);
                $sort = (int)Db::one('SELECT COALESCE(MAX(sort_order),-1)+1 n FROM itinerary_activities WHERE day_id=?', [$day['id']])['n'];
                $actId = Db::insert('INSERT INTO itinerary_activities (day_id, activity_type, title, description, location, price, client_note, details_json, sort_order) VALUES (?,?,?,?,?,?,?,?,?)', [$day['id'], in_array($body['type'] ?? '', ItineraryController::TYPES, true) ? $body['type'] : 'custom', mb_substr((string)($body['title'] ?? $t['title']), 0, 190), mb_substr((string)($body['description'] ?? ''), 0, 5000), mb_substr((string)($body['location'] ?? ''), 0, 190), is_numeric($body['price'] ?? null) ? (float)$body['price'] : null, mb_substr((string)($body['clientNote'] ?? ''), 0, 5000), json_encode(['supplier' => (string)($body['supplier'] ?? '')]), $sort]);
                Db::exec('UPDATE trips SET itinerary_rev=itinerary_rev+1, updated_at=UTC_TIMESTAMP() WHERE id=?', [$trip['id']]);
            } elseif ($t['kind'] === 'checklist') {
                $meta = json_decode((string)Db::one('SELECT itinerary_meta_json m FROM trips WHERE id=?', [$trip['id']])['m'], true) ?: []; $pack = $meta['pack'] ?? []; $have = array_column($pack, 't');
                foreach ((array)($body['items'] ?? []) as $it) { $it = mb_substr((string)$it, 0, 190); if ($it !== '' && !in_array($it, $have, true)) $pack[] = ['t' => $it, 'x' => 0]; }
                $meta['pack'] = array_slice($pack, 0, 200); Db::exec('UPDATE trips SET itinerary_meta_json=?, itinerary_rev=itinerary_rev+1, updated_at=UTC_TIMESTAMP() WHERE id=?', [json_encode($meta, JSON_UNESCAPED_UNICODE), $trip['id']]);
            }
            Db::exec('INSERT INTO content_template_usage (template_id, trip_id, activity_id, used_by, created_at) VALUES (?,?,?,?,UTC_TIMESTAMP())', [$t['id'], $trip['id'], $actId, (int)$u['id']]);
            Audit::log((int)$u['id'], 'library.template_used', 'trip', $trip['id'], ['template' => (int)$t['id']]);
        });
        return ['ok' => true, 'activityId' => $actId];
    }
    /** Admin-only: import the Revision 27 library snapshot. dryRun reports what would be imported without writing. */
    public static function importRevision27(): array { $u = Auth::require('library.manage'); if (!Auth::can('staff.manage')) throw new HttpError(403, 'Only administrators can run the library import');
        $d = Http::body(); $dry = !empty($d['dryRun']); $owner = null;
        if (!empty($d['ownerUserId'])) { $owner = Db::one("SELECT u.id, u.full_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND r.is_staff=1 AND u.is_active=1", [(int)$d['ownerUserId']]);
            if (!$owner) throw new HttpError(422, 'Choose an active staff member', ['ownerUserId' => 'Not an active staff member']); }
        $r = \LTI\LibraryImport::run($dry, (int)$u['id']);
        if ($owner && !$dry) { foreach (['content_templates', 'content_folders'] as $t) Db::exec("UPDATE $t SET owner_user_id=?, agency_access='none' WHERE origin='revision27'", [(int)$owner['id']]);
            Audit::log((int)$u['id'], 'library.assigned', 'user', (int)$owner['id'], ['origin' => 'revision27']); }
        return $r + ['assignedTo' => $owner ? $owner['full_name'] : null, 'visibleTo' => $owner ? 'only ' . $owner['full_name'] : 'all staff']; }
}
