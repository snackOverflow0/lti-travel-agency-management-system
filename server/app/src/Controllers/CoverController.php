<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Audit, Auth, Db, Http, HttpError, Validate};
/** Trip cover photos (1.7.0). A trip uses the photo chosen for it; otherwise LTI picks one automatically from the Library photo folder
 *  whose name matches the trip (the Tern photo library is organised by cruise, e.g. "Greek Odyssey", "Rhine Getaway"). */
final class CoverController {
    private static function norm(string $s): string { return trim((string)preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower(str_replace(['&', '’'], ['and', "'"], $s)))); }
    private static array $folderCache = [];
    /** First photo (with its file on the server) in the photo folder whose name best matches the text. */
    public static function autoCover(string $text): ?int {
        $t = ' ' . self::norm($text) . ' '; if (trim($t) === '') return null;
        if (!self::$folderCache) foreach (Db::all("SELECT id, name FROM content_folders WHERE section='photos'") as $f) { $n = self::norm((string)$f['name']); if (strlen($n) >= 5 && !in_array($n, ['ocean', 'river', 'reversed ocean'], true)) self::$folderCache[(int)$f['id']] = $n; }
        $best = null; $len = 0; foreach (self::$folderCache as $id => $n) if (strpos($t, ' ' . $n . ' ') !== false && strlen($n) > $len) { $best = $id; $len = strlen($n); }
        if (!$best) return null;
        foreach (Db::all("SELECT body_json FROM content_templates WHERE folder_id=? AND kind='document' AND status='active' ORDER BY id LIMIT 12", [$best]) as $r) { $b = json_decode((string)$r['body_json'], true) ?: [];
            $doc = (int)($b['documentId'] ?? 0); if (($b['type'] ?? '') === 'photo' && LibraryController::photoFileExists($doc)) return $doc; }
        return null; }
    /** Cruise name and embark / disembark ports from the trip's first booking that has them (from the supplier statement). */
    public static function cruiseInfo(int $tripId): array { $o = ['cruise' => '', 'from' => '', 'to' => '']; if (!Db::hasColumn('bookings', 'details_json')) return $o;
        $b = Db::one("SELECT details_json FROM bookings WHERE trip_id=? AND details_json IS NOT NULL ORDER BY id LIMIT 1", [$tripId]); if (!$b) return $o;
        $d = json_decode((string)$b['details_json'], true) ?: []; return ['cruise' => (string)($d['cruiseName'] ?? ''), 'from' => (string)($d['embarkPort'] ?? ''), 'to' => (string)($d['disembarkPort'] ?? '')]; }
    public static function cruiseName(int $tripId): string { return self::cruiseInfo($tripId)['cruise']; }
    /** The itinerary template a trip follows: the one it was created from, else the one matching its cruise, name and direction (embark → disembark port). */
    public static function tripTemplate(int $tripId, string $name, ?string $cruise = null): ?int {
        if (Db::hasTable('content_template_usage')) { $x = Db::one("SELECT u.template_id FROM content_template_usage u JOIN content_templates c ON c.id=u.template_id WHERE u.trip_id=? AND c.kind='itinerary' AND c.status<>'archived' ORDER BY u.id DESC LIMIT 1", [$tripId]); if ($x) return (int)$x['template_id']; }
        $ci = self::cruiseInfo($tripId);
        try { $m = \LTI\ImportRepair::findTemplate($cruise ?? $ci['cruise'], $name, $ci['from'], $ci['to']); return $m ? (int)$m['id'] : null; } catch (\Throwable $e) { return null; } }
    private static function key(string $s): string { return trim((string)preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($s))); }
    /** Photos for a trip's client view: the cover, and a photo for each activity title or place, taken from the itinerary template the trip follows.
     *  $docUrl turns a library photo id into a URL the caller may open (staff and travelers use different addresses). */
    public static function photoMap(array $trip, callable $docUrl): array {
        $tid = (int)$trip['id']; $tpl = self::tripTemplate($tid, (string)$trip['name']); $cover = null; $photos = []; $docs = [];
        if (Db::hasColumn('trips', 'cover_document_id') && !empty($trip['cover_document_id']) && LibraryController::photoFileExists((int)$trip['cover_document_id'])) { $cover = $docUrl((int)$trip['cover_document_id'], 1600); $docs[] = (int)$trip['cover_document_id']; }
        if ($tpl) { $tc = self::templateCover($tpl);
            if (!$cover && $tc) { if (!empty($tc['documentId'])) { $cover = $docUrl((int)$tc['documentId'], 1600); $docs[] = (int)$tc['documentId']; } elseif (!empty($tc['url'])) $cover = $tc['url']; }
            $r = Db::one("SELECT body_json FROM content_templates WHERE id=?", [$tpl]); $b = $r ? (json_decode((string)$r['body_json'], true) ?: []) : [];
            foreach ((array)($b['days'] ?? []) as $d) { if (!is_array($d)) continue; foreach ((array)($d['items'] ?? []) as $it) { if (!is_array($it)) continue; $u = null;
                if (!empty($it['photoDocumentId'])) { $u = $docUrl((int)$it['photoDocumentId'], 800); $docs[] = (int)$it['photoDocumentId']; }
                elseif (!empty($it['imageUrl']) && preg_match('#^https://cdn\.tern\.travel/#', (string)$it['imageUrl'])) $u = (string)$it['imageUrl'];
                if (!$u) continue; foreach ([(string)($it['title'] ?? ''), (string)($it['place'] ?? '')] as $k) { $k = self::key($k); if ($k !== '' && !isset($photos[$k])) $photos[$k] = $u; } } } }
        return ['cover' => $cover, 'photos' => (object)$photos, 'docs' => array_values(array_unique($docs))]; }
    /** GET /trips/{id}/photo-map (staff) */
    public static function staffMap(array $pa): array { $u = Auth::require('trips.view'); $t = TripController::findRow($u, (int)$pa['id']);
        $m = self::photoMap($t, function (int $id, int $w) { return './api/library/photos/' . $id . '/image?w=' . $w; }); unset($m['docs']); return $m; }
    /** The photo an itinerary template is shown with: its cover (as in the Tern preview), else the first photo of its first days. */
    private static array $tplCover = [];
    public static function templateCover(int $tplId): ?array {
        if (array_key_exists($tplId, self::$tplCover)) return self::$tplCover[$tplId];
        $r = Db::one("SELECT title, body_json FROM content_templates WHERE id=?", [$tplId]); $out = null;
        if ($r) { $b = json_decode((string)$r['body_json'], true) ?: []; $ok = function ($u) { return is_string($u) && preg_match('#^https://cdn\.tern\.travel/#', $u); };
            $tdef = ($b['coverSource'] ?? '') === 'tern-default';   // Tern's default (Hawaii) picture: fine on the template preview, wrong for a trip - use the itinerary's own photo
            if (!$tdef && !empty($b['coverDocumentId']) && LibraryController::photoFileExists((int)$b['coverDocumentId'])) $out = ['documentId' => (int)$b['coverDocumentId']];
            elseif (!$tdef && $ok($b['coverUrl'] ?? null)) $out = ['url' => (string)$b['coverUrl']];
            else foreach (array_slice((array)($b['days'] ?? []), 0, 4) as $d) { if (!is_array($d)) continue;
                if (!empty($d['coverDocumentId']) && LibraryController::photoFileExists((int)$d['coverDocumentId'])) { $out = ['documentId' => (int)$d['coverDocumentId']]; break; }
                foreach ((array)($d['items'] ?? []) as $it) { if (!is_array($it)) continue;
                    if (!empty($it['photoDocumentId']) && LibraryController::photoFileExists((int)$it['photoDocumentId'])) { $out = ['documentId' => (int)$it['photoDocumentId']]; break 2; }
                    if ($ok($it['imageUrl'] ?? null)) { $out = ['url' => (string)$it['imageUrl']]; break 2; } } }
            if ($out) { $route = trim((string)preg_replace('/^.*?-\s*/u', '', (string)$r['title'])); $out['template'] = (string)$r['title']; $out['route'] = $route !== (string)$r['title'] ? $route : ''; } }
        return self::$tplCover[$tplId] = $out; }
    /** GET /trips/covers → {items: {tripId: {documentId|url, auto, source, route}}} for the trips this user can see.
     *  Order: the photo chosen for the trip → the photo of the itinerary the trip follows (created from it, or matched by cruise name) → the cruise's photo folder. */
    public static function list(): array { $u = Auth::require('trips.view'); [$w, $p] = TripController::scope($u); $has = Db::hasColumn('trips', 'cover_document_id'); $out = [];
        foreach (Db::all('SELECT t.id, t.name, t.destination' . ($has ? ', t.cover_document_id' : '') . ' FROM trips t WHERE t.deleted_at IS NULL AND ' . $w . ' ORDER BY t.id DESC LIMIT 500', $p) as $t) {
            $row = null; $tpl = null;
            if ($has && $t['cover_document_id'] && LibraryController::photoFileExists((int)$t['cover_document_id'])) $row = ['documentId' => (int)$t['cover_document_id'], 'auto' => false, 'source' => 'chosen'];
            $cruise = self::cruiseName((int)$t['id']); $tpl = self::tripTemplate((int)$t['id'], (string)$t['name'], $cruise);
            $tc = $tpl ? self::templateCover($tpl) : null;
            if (!$row && $tc) $row = array_intersect_key($tc, ['documentId' => 1, 'url' => 1]) + ['auto' => true, 'source' => 'itinerary'];
            if (!$row) { $doc = self::autoCover($cruise . ' ' . $t['name'] . ' ' . (string)$t['destination']); if ($doc) $row = ['documentId' => $doc, 'auto' => true, 'source' => 'folder']; }
            if ($row || $tc) { $row = $row ?: []; if ($tc) { $row['template'] = $tc['template']; if (trim((string)$t['destination']) === '' && $tc['route'] !== '') $row['route'] = $tc['route']; } $out[(string)$t['id']] = $row; } }
        return ['items' => (object)$out]; }
    /** PUT /trips/{id}/cover {documentId|null}: choose a library photo as the cover, or go back to automatic. */
    public static function set(array $pa): array { $u = Auth::require('trips.edit'); $t = TripController::findRow($u, (int)$pa['id']); $d = Http::body();
        if (!Db::hasColumn('trips', 'cover_document_id')) throw new HttpError(409, 'Apply database updates first (Settings › System check)');
        $doc = isset($d['documentId']) && $d['documentId'] !== null ? (int)$d['documentId'] : null;
        if ($doc && !Db::one("SELECT id FROM documents WHERE id=? AND category='library' AND deleted_at IS NULL AND mime_type LIKE 'image/%'", [$doc])) throw new HttpError(422, Validate::MSG, ['documentId' => 'Choose a photo from the Library']);
        Db::exec('UPDATE trips SET cover_document_id=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [$doc, $t['id']]); Audit::log((int)$u['id'], 'trip.cover_set', 'trip', $t['id'], ['documentId' => $doc]);
        return ['ok' => true, 'tripId' => (int)$t['id'], 'documentId' => $doc]; }
}
