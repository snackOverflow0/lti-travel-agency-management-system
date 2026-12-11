<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Audit, Auth, Db, HttpError};

/** Public links to one itinerary template ("Copy link" on the preview). The link opens itinerary.html#<token>,
 *  a standalone page that shows only that itinerary: no sign-in, no staff app, no other data. */
final class ShareController {
    private static function on(): void { if (!Db::hasTable('library_share_links')) throw new HttpError(409, 'Run Back office › Settings › System check › Apply database updates (026) first'); }

    /** POST /library/templates/{id}/share-link: the itinerary's active link (made once, then reused). */
    public static function create(array $pa): array { $u = Auth::require('library.view'); self::on();
        LibraryController::get($pa); // 404 when this user may not see the template
        $t = Db::one("SELECT id, kind FROM content_templates WHERE id=? AND status='active'", [(int)$pa['id']]);
        if (!$t || $t['kind'] !== 'itinerary') throw new HttpError(422, 'Only active itinerary templates can be shared');
        $r = Db::one('SELECT token FROM library_share_links WHERE template_id=? AND revoked_at IS NULL ORDER BY id DESC LIMIT 1', [(int)$t['id']]);
        if ($r) return ['token' => $r['token']];
        $tok = bin2hex(random_bytes(16));
        Db::insert('INSERT INTO library_share_links (template_id, token, created_by, created_at) VALUES (?,?,?,UTC_TIMESTAMP())', [(int)$t['id'], $tok, (int)$u['id']]);
        Audit::log((int)$u['id'], 'library.share_link_created', 'template', (int)$t['id']);
        return ['token' => $tok];
    }
    /** POST /library/templates/{id}/share-link/revoke: old links stop working; the next Copy link makes a new one. */
    public static function revoke(array $pa): array { $u = Auth::require('library.manage'); self::on(); LibraryController::get($pa);
        Db::exec('UPDATE library_share_links SET revoked_at=UTC_TIMESTAMP() WHERE template_id=? AND revoked_at IS NULL', [(int)$pa['id']]);
        Audit::log((int)$u['id'], 'library.share_link_revoked', 'template', (int)$pa['id']); return ['ok' => true]; }

    private static function find(string $tok): array {
        if (!preg_match('/^[a-f0-9]{32}$/', $tok) || !Db::hasTable('library_share_links')) throw new HttpError(404, 'This itinerary link is not available');
        $t = Db::one("SELECT t.id, t.title, t.body_json, t.updated_at, u.full_name updater FROM library_share_links l JOIN content_templates t ON t.id=l.template_id LEFT JOIN users u ON u.id=t.updated_by
            WHERE l.token=? AND l.revoked_at IS NULL AND t.status='active' AND t.kind='itinerary'", [$tok]);
        if (!$t) throw new HttpError(404, 'This itinerary link is not available');
        return $t;
    }
    /** Every library photo the itinerary uses (cover, day covers, item photos): the only photos its link may show. */
    private static function docIds(array $b): array { $ids = [];
        if (!empty($b['coverDocumentId'])) $ids[] = (int)$b['coverDocumentId'];
        foreach (array_slice((array)($b['photos'] ?? []), 0, 3) as $pid) if (is_numeric($pid)) $ids[] = (int)$pid; // 1.11.33: the itinerary's 3 photos
        foreach ((array)($b['days'] ?? []) as $d) { if (!is_array($d)) continue; if (!empty($d['coverDocumentId'])) $ids[] = (int)$d['coverDocumentId'];
            foreach ((array)($d['items'] ?? []) as $it) if (is_array($it) && !empty($it['photoDocumentId'])) $ids[] = (int)$it['photoDocumentId']; }
        return array_values(array_unique(array_filter($ids)));
    }
    /** Keeps simple formatting only (paragraphs, lists, bold, italic, links); drops scripts, styles and attributes. */
    public static function cleanHtml(string $h): string {
        $h = trim($h); if ($h === '') return '';
        $allowed = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'h3', 'h4', 'blockquote', 'a'];
        if (!class_exists('DOMDocument')) return nl2br(htmlspecialchars(strip_tags($h), ENT_QUOTES, 'UTF-8'));
        $doc = new \DOMDocument(); $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="r">' . $h . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD); libxml_clear_errors(); libxml_use_internal_errors($prev);
        $root = $doc->getElementById('r'); if (!$root) return '';
        $walk = function (\DOMNode $n) use (&$walk, $allowed, $doc) {
            foreach (iterator_to_array($n->childNodes) as $c) {
                if ($c instanceof \DOMElement) {
                    $tag = strtolower($c->tagName);
                    if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'svg', 'img'], true)) { $n->removeChild($c); continue; }
                    $walk($c);
                    if (!in_array($tag, $allowed, true)) { while ($c->firstChild) $n->insertBefore($c->firstChild, $c); $n->removeChild($c); continue; }
                    $href = $tag === 'a' ? $c->getAttribute('href') : '';
                    foreach (iterator_to_array($c->attributes) as $a) $c->removeAttribute($a->nodeName);
                    if ($tag === 'a') { if (preg_match('#^(https?://|mailto:)#i', $href)) { $c->setAttribute('href', $href); $c->setAttribute('rel', 'noopener noreferrer'); $c->setAttribute('target', '_blank'); } }
                } elseif ($c->nodeType === XML_COMMENT_NODE) $n->removeChild($c);
            }
        };
        $walk($root); $out = ''; foreach ($root->childNodes as $c) $out .= $doc->saveHTML($c);
        return trim($out);
    }
    private static function textToHtml(string $t): string { $t = trim($t); if ($t === '') return '';
        return implode('', array_map(function ($p) { return '<p>' . nl2br(htmlspecialchars(trim($p), ENT_QUOTES, 'UTF-8')) . '</p>'; }, preg_split('/\n\s*\n/', $t))); }

    /** GET /public/itineraries/{token}: the shared itinerary, ready to show. No sign-in. */
    public static function publicGet(array $pa): array {
        $tok = (string)($pa['token'] ?? ''); $t = self::find($tok); $b = json_decode((string)$t['body_json'], true) ?: [];
        $photo = function (?int $doc, ?string $url, int $w) use ($tok): ?string {
            if ($doc) return './api/public/itineraries/' . $tok . '/photos/' . $doc . '?w=' . $w;
            if ($url && preg_match('#^https://(cdn\.tern\.travel|(www\.)?traveladvisor\.pro|images\.unsplash\.com)/#', $url)) return $url; return null; };
        $days = []; $total = 0.0;
        foreach ((array)($b['days'] ?? []) as $i => $d) { if (!is_array($d)) continue; $items = [];
            foreach ((array)($d['items'] ?? []) as $it) { if (!is_array($it)) continue;
                $pr = $it['price'] ?? null; if (is_array($pr)) $pr = $pr['amount'] ?? null; if (is_numeric($pr)) $total += (float)$pr;
                $items[] = ['type' => (string)($it['type'] ?? ''), 'title' => (string)($it['title'] ?? $it['place'] ?? ''), 'place' => (string)($it['place'] ?? ''), 'time' => (string)($it['time'] ?? ''),
                    'html' => !empty($it['descriptionHtml']) ? self::cleanHtml((string)$it['descriptionHtml']) : self::textToHtml((string)($it['description'] ?? '')),
                    'photo' => $photo(isset($it['photoDocumentId']) ? (int)$it['photoDocumentId'] : null, $it['imageUrl'] ?? null, 800),
                    'photoLarge' => $photo(isset($it['photoDocumentId']) ? (int)$it['photoDocumentId'] : null, $it['imageUrl'] ?? null, 1600)]; }
            $place = (string)($d['title'] ?? ''); if ($place === '' && $items) $place = $items[0]['place'] ?: $items[0]['title'];
            $days[] = ['day' => $i + 1, 'title' => $place, 'cover' => $photo(isset($d['coverDocumentId']) ? (int)$d['coverDocumentId'] : null, null, 1600), 'items' => $items]; }
        $cover = $photo(isset($b['coverDocumentId']) ? (int)$b['coverDocumentId'] : null, $b['coverUrl'] ?? null, 2400);
        // hero photos: the first photo of each day, spread over the trip (first, middle, last) - shown side by side when there is no big cover
        $per = []; foreach ($days as $d) { $u = $d['cover']; if (!$u) foreach ($d['items'] as $it) if ($it['photoLarge']) { $u = $it['photoLarge']; break; } if ($u && !in_array($u, $per, true)) $per[] = $u; }
        $n = count($per); $hero = $n <= 3 ? $per : [$per[0], $per[intdiv($n - 1, 2)], $per[$n - 1]];
        $three = array_values(array_filter(array_map(function ($pid) use ($photo) { return is_numeric($pid) ? $photo((int)$pid, null, 1600) : null; }, array_slice((array)($b['photos'] ?? []), 0, 3)))); if ($three) $hero = $three; // 1.11.33: the itinerary's 3 photos
        $ov = !empty($b['overviewHtml']) ? self::cleanHtml((string)$b['overviewHtml']) : self::textToHtml((string)($b['overview'] ?? ''));
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        return ['itinerary' => ['title' => $t['title'], 'overviewHtml' => $ov, 'videos' => array_column(LibraryController::cleanVideos($b['videos'] ?? []), 'url'), 'cover' => $cover, 'heroPhotos' => $hero, 'days' => $days, 'total' => number_format($total, 2, '.', ''), 'budgetRange' => (string)($b['budgetRange'] ?? ''),
            'by' => (string)($t['updater'] ?? ''), 'agency' => SettingsController::get_('agency_name', 'Luxury Travel Institute'), 'updatedAt' => $t['updated_at']]];
    }
    /* ------------------------------------------------------------------ 1.11.9: trip links for the client
     * "Send to client" gives the client a link (itinerary.html#t<token>) that opens the trip laid out like the itinerary
     * preview: no sign-in needed. Tokens are kept in app_settings (trip_share:<token> -> trip id, trip_share_t:<trip> -> token),
     * so no database update is needed. Internal notes, confirmation numbers and commission are never included. */
    private static function setting(string $k): ?string { $r = Db::one('SELECT setting_value v FROM app_settings WHERE setting_key=?', [$k]); return $r ? (string)$r['v'] : null; }
    private static function put(string $k, ?string $v, int $uid): void {
        if ($v === null) { Db::exec('DELETE FROM app_settings WHERE setting_key=?', [$k]); return; }
        Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', [$k, $v, $uid]); }
    /** POST /trips/{id}/share-link: the trip's client link (made once, then reused). */
    public static function tripCreate(array $pa): array { $u = Auth::require('trips.view'); $t = TripController::findRow($u, (int)$pa['id']);
        /* 1.11.53: {limited: true} gives a separate link for Limited travelers: the same trip, with no prices, totals or payments */
        if (!empty(\LTI\Http::body()['limited'])) { $tl = self::setting('trip_share_tl:' . (int)$t['id']);
            if (!$tl || self::setting('trip_share:' . $tl) !== (string)(int)$t['id']) { $tl = bin2hex(random_bytes(16)); self::put('trip_share:' . $tl, (string)(int)$t['id'], (int)$u['id']); self::put('trip_share_lim:' . $tl, '1', (int)$u['id']); self::put('trip_share_tl:' . (int)$t['id'], $tl, (int)$u['id']);
                Audit::log((int)$u['id'], 'trip.share_link_created', 'trip', (int)$t['id'], ['limited' => true]); }
            return ['token' => 't' . $tl, 'url' => 'itinerary.html#t' . $tl, 'limited' => true]; }
        $tok = self::setting('trip_share_t:' . (int)$t['id']);
        if (!$tok || self::setting('trip_share:' . $tok) !== (string)(int)$t['id']) { $tok = bin2hex(random_bytes(16)); self::put('trip_share:' . $tok, (string)(int)$t['id'], (int)$u['id']); self::put('trip_share_t:' . (int)$t['id'], $tok, (int)$u['id']);
            Audit::log((int)$u['id'], 'trip.share_link_created', 'trip', (int)$t['id']); }
        return ['token' => 't' . $tok, 'url' => 'itinerary.html#t' . $tok]; }
    /** POST /trips/{id}/share-link/revoke: the old link stops working; the next send makes a new one. */
    public static function tripRevoke(array $pa): array { $u = Auth::require('trips.edit'); $t = TripController::findRow($u, (int)$pa['id']);
        $tok = self::setting('trip_share_t:' . (int)$t['id']); if ($tok) { self::put('trip_share:' . $tok, null, (int)$u['id']); self::put('trip_share_t:' . (int)$t['id'], null, (int)$u['id']); }
        $tl = self::setting('trip_share_tl:' . (int)$t['id']); if ($tl) { self::put('trip_share:' . $tl, null, (int)$u['id']); self::put('trip_share_lim:' . $tl, null, (int)$u['id']); self::put('trip_share_tl:' . (int)$t['id'], null, (int)$u['id']); }
        Audit::log((int)$u['id'], 'trip.share_link_revoked', 'trip', (int)$t['id']); return ['ok' => true]; }
    private static function findTrip(string $tok): array {
        if (!preg_match('/^[a-f0-9]{32}$/', $tok)) throw new HttpError(404, 'This trip link is not available');
        $id = self::setting('trip_share:' . $tok); $t = $id ? Db::one("SELECT * FROM trips WHERE id=? AND deleted_at IS NULL AND status<>'Cancelled'", [(int)$id]) : null; // 1.11.31: an archived trip's link keeps working
        if (!$t) throw new HttpError(404, 'This trip link is not available'); return $t; }
    /** Library photo ids an image address points at (./api/library/photos/{id}/image). */
    private static function libId(string $u): ?int { return preg_match('#(?:^|/)api/library/photos/(\d+)/image#', $u, $m) ? (int)$m[1] : null; }
    /** GET /public/trips/{token}: the trip for the client, shaped like a shared itinerary. */
    public static function publicTrip(array $pa): array {
        $tok = (string)($pa['token'] ?? ''); $t = self::findTrip($tok); $tid = (int)$t['id'];
        $doc = function (int $id, int $w) use ($tok) { return './api/public/trips/' . $tok . '/photos/' . $id . '?w=' . $w; };
        $map = CoverController::photoMap($t, $doc); $pm = (array)$map['photos'];
        $key = function ($s) { return trim((string)preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower((string)$s))); };
        $img = function (string $u, int $w) use ($doc) { if ($u === '') return null; $id = self::libId($u); if ($id) return $doc($id, $w);
            if (preg_match('#^https://#', $u) || preg_match('#^data:image/(png|jpe?g|webp|gif);base64,#', $u)) return $u; return null; };
        $it = ItineraryController::payload($tid); $opts = $it['published']['snapshot'] ?? null; if (!is_array($opts) || !$opts) $opts = $it['options'];
        if (isset($opts['options']) && is_array($opts['options'])) $opts = $opts['options'];
        $sel = $it['selectedOptionId']; $opt = null; foreach ($opts as $o) if (is_array($o) && ($o['id'] ?? null) === $sel) $opt = $o; if (!$opt) $opt = $opts[0] ?? ['days' => []];
        $days = []; $total = 0.0; $start = $t['start_date'] ? new \DateTime((string)$t['start_date']) : null;
        foreach ((array)($opt['days'] ?? []) as $i => $d) { if (!is_array($d)) continue; $items = [];
            foreach ((array)($d['acts'] ?? []) as $a) { if (!is_array($a)) continue;
                $title = (string)($a['title'] ?? ''); $place = (string)($a['loc'] ?? '');
                $p = $img((string)($a['img'] ?? ''), 800); $pl = $img((string)($a['img'] ?? ''), 1600);
                if (!$p) { foreach ([$title, $place] as $k) { $k = $key($k); if ($k !== '' && !empty($pm[$k])) { $p = $pl = (string)$pm[$k]; break; } } }
                $note = trim((string)($a['cnote'] ?? '')); $desc = trim((string)($a['desc'] ?? '')); if ($note !== '') $desc = $desc === '' ? $note : $desc . "\n\n" . $note;
                $items[] = ['type' => (string)($a['type'] ?? ''), 'title' => $title !== '' ? $title : $place, 'place' => $place, 'time' => (string)($a['time'] ?? ''), 'html' => self::textToHtml($desc), 'photo' => $p, 'photoLarge' => $pl ?: $p]; }
            $date = $start ? (clone $start)->modify('+' . $i . ' days')->format('Y-m-d') : null;
            $place = (string)($d['t'] ?? $d['title'] ?? ''); if ($place === '' && $items) $place = $items[0]['place'] ?: $items[0]['title'];
            $days[] = ['day' => $i + 1, 'date' => $date, 'title' => $place, 'cover' => null, 'items' => $items]; }
        $per = []; foreach ($days as $d) foreach ($d['items'] as $x) if ($x['photoLarge']) { if (!in_array($x['photoLarge'], $per, true)) $per[] = $x['photoLarge']; break; }
        $n = count($per); $hero = $n <= 3 ? $per : [$per[0], $per[intdiv($n - 1, 2)], $per[$n - 1]];
        $cover = $map['cover']; if ($cover && strpos($cover, '?w=1600') !== false) $cover = str_replace('?w=1600', '?w=2400', $cover);
        $bk = []; $sum = 0.0; foreach (Db::all("SELECT b.booking_type, b.amount, b.currency, b.travel_date, s.name supplier FROM bookings b LEFT JOIN suppliers s ON s.id=b.supplier_id WHERE b.trip_id=? AND b.status<>'cancelled' ORDER BY b.travel_date, b.id", [$tid]) as $r) {
            $bk[] = ['item' => (string)($r['supplier'] ?: ucfirst((string)$r['booking_type'])), 'type' => ucfirst((string)$r['booking_type']), 'date' => $r['travel_date'], 'amount' => number_format((float)$r['amount'], 2, '.', '')]; $sum += (float)$r['amount']; }
        $own = $t['owner_id'] ? Db::one('SELECT full_name, email' . (Db::hasColumn('users', 'phone') ? ', phone' : '') . ' FROM users WHERE id=?', [(int)$t['owner_id']]) : null;
        $trav = array_map(function ($r) { return trim($r['first_name'] . ' ' . ($r['last_name'] ?? '')); }, Db::all("SELECT c.first_name, c.last_name FROM trip_travelers tt JOIN contacts c ON c.id=tt.contact_id AND c.deleted_at IS NULL WHERE tt.trip_id=? ORDER BY (tt.permission='primary') DESC, c.first_name", [$tid]));
        $ag = SettingsController::get_('agency_name', 'Luxury Travel Institute');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        // 1.11.18: a trip linked to a Library itinerary (statement import) shows that itinerary's overview and videos
        $lib = Db::hasTable('content_template_usage') ? Db::one("SELECT c.body_json FROM content_template_usage u JOIN content_templates c ON c.id=u.template_id AND c.kind='itinerary' WHERE u.trip_id=? AND u.activity_id IS NULL ORDER BY u.id DESC LIMIT 1", [$tid]) : null;
        $lb = $lib ? (json_decode((string)$lib['body_json'], true) ?: []) : []; $lov = !empty($lb['overviewHtml']) ? self::cleanHtml((string)$lb['overviewHtml']) : self::textToHtml((string)($lb['overview'] ?? ''));
        $lim = self::setting('trip_share_lim:' . $tok) === '1'; if ($lim) { $bk = []; $sum = 0.0; } /* 1.11.53: the Limited travelers' link never shows prices or payments */
        return ['itinerary' => ['kind' => 'trip', 'pricingHidden' => $lim, 'title' => $t['name'], 'startDate' => $t['start_date'], 'endDate' => $t['end_date'], 'travelers' => $trav, 'overviewHtml' => $lov, 'videos' => array_column(LibraryController::cleanVideos($lb['videos'] ?? []), 'url'), 'cover' => $cover, 'heroPhotos' => $hero, 'days' => $days,
            'total' => number_format($sum, 2, '.', ''), 'bookings' => $bk, 'budgetRange' => '', 'by' => $own ? (string)$own['full_name'] : '', 'agency' => $ag,
            'advisor' => ['name' => $own ? (string)$own['full_name'] : $ag, 'email' => $own ? (string)$own['email'] : '', 'phone' => $own ? (string)($own['phone'] ?? '') : ''], 'updatedAt' => $t['updated_at']]];
    }
    /** GET /public/trips/{token}/photos/{id}: only photos the trip itself uses (its cover, its itinerary's photos, its activities). */
    public static function publicTripPhoto(array $pa): void {
        $tok = (string)($pa['token'] ?? ''); $t = self::findTrip($tok); $id = (int)($pa['id'] ?? 0); $ok = false;
        $map = CoverController::photoMap($t, function (int $i, int $w) { return ''; }); if (in_array($id, $map['docs'], true)) $ok = true;
        if (!$ok) { $it = ItineraryController::payload((int)$t['id']); foreach ($it['options'] as $o) foreach ((array)($o['days'] ?? []) as $d) foreach ((array)($d['acts'] ?? []) as $a) if (self::libId((string)($a['img'] ?? '')) === $id) { $ok = true; break 3; } }
        if (!$ok) throw new HttpError(404, 'Photo not found');
        DocumentController::serveLibraryImage($id, 'public');
    }
    /** GET /public/itineraries/{token}/photos/{id}: a photo of the shared itinerary (only photos it actually uses). */
    public static function publicPhoto(array $pa): void {
        $t = self::find((string)($pa['token'] ?? '')); $b = json_decode((string)$t['body_json'], true) ?: [];
        $id = (int)($pa['id'] ?? 0); if (!in_array($id, self::docIds($b), true)) throw new HttpError(404, 'Photo not found');
        DocumentController::serveLibraryImage($id, 'public');
    }
}
