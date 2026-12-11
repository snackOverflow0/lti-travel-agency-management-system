<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Audit, Db, Http, HttpError, Validate, Events};
/** Files live outside the web root; MySQL holds metadata only. Every download goes through PHP permission checks. */
final class DocumentController {
    const ALLOWED = ['pdf' => ['application/pdf'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'gif' => ['image/gif'], 'webp' => ['image/webp'],
        'txt' => ['text/plain'], 'csv' => ['text/csv', 'text/plain', 'application/csv'], 'doc' => ['application/msword', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xls' => ['application/vnd.ms-excel', 'application/octet-stream'], 'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream']];
    const CATEGORIES = ['travel_documents', 'passports_ids', 'insurance', 'invoices_receipts', 'supplier', 'contracts', 'images', 'other', 'library', 'statement', 'guest_form', 'agency_terms'];
    public static function storageDir(): string { return self::dir(); }
    private static function dir(): string { $d = $GLOBALS['LTI_CFG']['storage_dir'] ?? (LTI_APP . '/storage/documents'); if (!is_dir($d)) mkdir($d, 0750, true); return rtrim($d, '/\\'); }
    private static function maxBytes(): int { return (int)($GLOBALS['LTI_CFG']['upload_max_bytes'] ?? 10485760); }
    /** A user may access a document they uploaded, or one linked to a trip/contact/booking they may see; supplier documents need documents.view only. */
    private static function canAccess(array $u, array $d): bool {
        if ((int)$d['uploaded_by'] === (int)$u['id'] || Auth::can('settings.manage')) return true;
        if ($d['category'] === 'library' && Auth::can('library.view')) return true; // library photos are shared with everyone who uses the library
        try { if ($d['trip_id']) { TripController::findRow($u, (int)$d['trip_id']); return true; } } catch (HttpError $e) { }
        try { if ($d['contact_id']) { ContactController::find($u, (int)$d['contact_id']); return true; } } catch (HttpError $e) { }
        if ($d['booking_id']) { $b = Db::one('SELECT trip_id FROM bookings WHERE id=?', [$d['booking_id']]); try { if ($b) { TripController::findRow($u, (int)$b['trip_id']); return true; } } catch (HttpError $e) { } }
        return $d['supplier_id'] !== null && !$d['trip_id'] && !$d['contact_id'] && !$d['booking_id'];
    }
    private static function find(array $u, int $id, bool $includeArchived = false): array {
        $d = Db::one('SELECT d.*, u.full_name uploader FROM documents d LEFT JOIN users u ON u.id=d.uploaded_by WHERE d.id=?' . ($includeArchived ? '' : ' AND d.deleted_at IS NULL'), [$id]);
        if (!$d || !self::canAccess($u, $d)) throw new HttpError(404, 'Document not found');
        return $d;
    }
    private static function out(array $d): array {
        return ['id' => (int)$d['id'], 'name' => $d['title'] ?: $d['original_name'], 'originalName' => $d['original_name'], 'mimeType' => $d['mime_type'], 'size' => (int)$d['size_bytes'], 'category' => $d['category'], 'visibility' => $d['visibility'],
            'tripId' => $d['trip_id'] === null ? null : (int)$d['trip_id'], 'contactId' => $d['contact_id'] === null ? null : (int)$d['contact_id'], 'bookingId' => $d['booking_id'] === null ? null : (int)$d['booking_id'], 'supplierId' => $d['supplier_id'] === null ? null : (int)$d['supplier_id'],
            'uploadedBy' => $d['uploader'] ?? null, 'createdAt' => $d['created_at'], 'archivedAt' => $d['deleted_at'], 'previewable' => strpos($d['mime_type'], 'image/') === 0 || $d['mime_type'] === 'application/pdf'];
    }
    private static function links(array $u, array $src, ?array $cur): array {
        $l = [];
        foreach (['tripId' => 'trip_id', 'contactId' => 'contact_id', 'bookingId' => 'booking_id', 'supplierId' => 'supplier_id'] as $k => $col) {
            if (!array_key_exists($k, $src)) { $l[$col] = $cur ? $cur[$col] : null; continue; }
            $id = $src[$k] === null || $src[$k] === '' ? null : (int)$src[$k]; $l[$col] = $id; if ($id === null) continue;
            if ($col === 'trip_id') TripController::findRow($u, $id); elseif ($col === 'contact_id') ContactController::find($u, $id);
            elseif ($col === 'booking_id') { $b = Db::one('SELECT trip_id FROM bookings WHERE id=?', [$id]); if (!$b) throw new HttpError(422, Validate::MSG, ['bookingId' => 'Unknown booking']); TripController::findRow($u, (int)$b['trip_id']); }
            else { if (!Db::one('SELECT id FROM suppliers WHERE id=?', [$id])) throw new HttpError(422, Validate::MSG, ['supplierId' => 'Unknown supplier']); }
        }
        return $l;
    }
    public static function list(): array {
        $u = Auth::require('documents.view'); $w = []; $p = [];
        $w[] = !empty($_GET['archived']) ? 'd.deleted_at IS NOT NULL' : 'd.deleted_at IS NULL';
        $w[] = "NOT (d.category='images' AND d.original_name LIKE 'profile-photo.%' AND d.trip_id IS NULL AND d.contact_id IS NULL)"; // profile photos are not documents
        foreach (['tripId' => 'd.trip_id', 'contactId' => 'd.contact_id', 'bookingId' => 'd.booking_id', 'supplierId' => 'd.supplier_id'] as $k => $col) if (($v = (int)($_GET[$k] ?? 0)) > 0) { $w[] = "$col=?"; $p[] = $v; }
        if (($c = (string)($_GET['category'] ?? '')) !== '') { Validate::enum(['c' => $c], 'c', self::CATEGORIES); $w[] = 'd.category=?'; $p[] = $c; }
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $like = '%' . addcslashes($q, '%_\\') . '%'; $w[] = '(d.title LIKE ? OR d.original_name LIKE ?)'; array_push($p, $like, $like); }
        $rows = Db::all('SELECT d.*, u.full_name uploader FROM documents d LEFT JOIN users u ON u.id=d.uploaded_by WHERE ' . implode(' AND ', $w) . ' ORDER BY d.id DESC LIMIT 500', $p);
        $items = []; foreach ($rows as $r) if (self::canAccess($u, $r)) $items[] = self::out($r);
        return ['items' => $items];
    }
    public static function get(array $pa): array { $u = Auth::require('documents.view'); return ['document' => self::out(self::find($u, (int)$pa['id']))]; }
    public static function upload(): array {
        $u = Auth::require('documents.manage');
        $f = $_FILES['file'] ?? null;
        if (!$f || !is_array($f) || is_array($f['name'])) throw new HttpError(422, 'Choose one file to upload');
        if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || ($f['size'] ?? 0) > self::maxBytes()) throw new HttpError(413, 'The file is larger than the ' . round(self::maxBytes() / 1048576) . ' MB limit');
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new HttpError(422, 'The upload did not complete. Please try again.');
        $orig = mb_substr(basename(str_replace('\\', '/', (string)$f['name'])), 0, 200); $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED[$ext])) throw new HttpError(415, 'File type not allowed. Allowed: ' . implode(', ', array_keys(self::ALLOWED)));
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: 'application/octet-stream';
        if (!in_array($mime, self::ALLOWED[$ext], true)) throw new HttpError(415, 'The file content does not match its extension');
        if ((int)$f['size'] <= 0) throw new HttpError(422, 'The file is empty');
        $src = $_POST; $links = self::links($u, $src, null);
        $cat = Validate::enum($src, 'category', self::CATEGORIES, 'other');
        if ($cat === 'library' && strpos($mime, 'image/') !== 0) throw new HttpError(415, 'Library photos must be JPG, PNG, GIF or WebP images'); $vis = Validate::enum($src, 'visibility', ['internal', 'client'], 'internal');
        $stored = bin2hex(random_bytes(32)); $sub = gmdate('Y/m'); $dir = self::dir() . '/' . $sub; if (!is_dir($dir)) mkdir($dir, 0750, true);
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $stored)) throw new HttpError(500, 'Could not store the file');
        $id = Db::insert('INSERT INTO documents (original_name, title, stored_name, mime_type, size_bytes, sha256, category, visibility, trip_id, contact_id, booking_id, supplier_id, uploaded_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',
            [$orig, Validate::str($src, 'title', 255) ?: $orig, $sub . '/' . $stored, $mime, (int)$f['size'], hash_file('sha256', $dir . '/' . $stored), $cat, $vis, $links['trip_id'], $links['contact_id'], $links['booking_id'], $links['supplier_id'], (int)$u['id']]);
        Audit::log((int)$u['id'], 'document.uploaded', 'document', $id, ['name' => $orig, 'size' => (int)$f['size']]);
        if ($links['trip_id']) Events::emit('document.uploaded', 'trip', (int)$links['trip_id'], (int)$u['id'], 'Document uploaded: ' . mb_substr($orig, 0, 150));
        foreach (['contact_id' => 'contact', 'booking_id' => 'booking'] as $c => $t) if ($links[$c]) Events::activity($t, (int)$links[$c], 'document.uploaded', (int)$u['id'], 'Document uploaded: ' . mb_substr($orig, 0, 150));
        /* 1.11.48: a guest statement, guest information form or Viking T&C added to a trip later goes onto its unsent booking confirmation right away
           (the agency statement and the invoice never do: Attachments::auto only takes the client documents) */
        if ($links['trip_id'] && in_array($cat, ['statement', 'guest_form', 'agency_terms'], true) && \LTI\Attachments::enabled())
            try { foreach (Db::all("SELECT * FROM emails WHERE trip_id=? AND direction='outbound' AND status IN ('draft','queued') AND deleted_at IS NULL", [(int)$links['trip_id']]) as $em) \LTI\Attachments::auto($em); } catch (\Throwable $x) { error_log('[LTI attach] ' . $x->getMessage()); }
        return ['document' => self::out(self::find($u, $id))];
    }
    public static function update(array $pa): array {
        $u = Auth::require('documents.manage'); $cur = self::find($u, (int)$pa['id']); $d = Http::body(); $links = self::links($u, $d, $cur);
        $title = array_key_exists('name', $d) ? (Validate::str($d, 'name', 255, true)) : $cur['title'];
        Db::exec('UPDATE documents SET title=?, category=?, visibility=?, trip_id=?, contact_id=?, booking_id=?, supplier_id=?, updated_at=UTC_TIMESTAMP() WHERE id=?',
            [$title, Validate::enum($d, 'category', self::CATEGORIES, $cur['category']), Validate::enum($d, 'visibility', ['internal', 'client'], $cur['visibility']), $links['trip_id'], $links['contact_id'], $links['booking_id'], $links['supplier_id'], $cur['id']]);
        Audit::log((int)$u['id'], 'document.updated', 'document', $cur['id'], ['name' => $title]);
        return ['document' => self::out(self::find($u, (int)$cur['id']))];
    }
    public static function archive(array $pa): array {
        $u = Auth::require('documents.manage'); $cur = self::find($u, (int)$pa['id']);
        Db::exec('UPDATE documents SET deleted_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE id=?', [$cur['id']]);   // file is retained for audit/recovery
        Audit::log((int)$u['id'], 'document.archived', 'document', $cur['id']);
        return ['ok' => true];
    }
    private static function stream(array $d, bool $inline): void {
        $path = self::dir() . '/' . $d['stored_name'];
        if (!preg_match('#^\d{4}/\d{2}/[a-f0-9]{64}(\.(jpg|png|gif|webp))?$#', $d['stored_name']) || !is_file($path)) throw new HttpError(404, 'File not found on the server');
        $okInline = $inline && (strpos($d['mime_type'], 'image/') === 0 || $d['mime_type'] === 'application/pdf');
        $name = preg_replace('/[^\w.\- ]+/', '_', $d['title'] ?: $d['original_name']);
        header('Content-Type: ' . ($okInline ? $d['mime_type'] : 'application/octet-stream')); header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($okInline ? 'inline' : 'attachment') . '; filename="' . $name . '"'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        readfile($path); exit;
    }
    public static function download(array $pa): void { $u = Auth::require('documents.view'); $d = self::find($u, (int)$pa['id']); Audit::log((int)$u['id'], 'document.downloaded', 'document', $d['id']); self::stream($d, !empty($_GET['inline'])); }
    /** Library photo thumbnails/previews: images only, no audit row per view, cacheable in the user's own browser for a day. */
    /** GET /library/photos/{id}/image[?w=400|800|1600]: the photo, or a smaller copy made once with GD and kept in storage/cache/thumbs.
     *  Stored files never change (their names are content hashes), so browsers may keep them for a year.
     *  A photo whose file is missing returns a light placeholder image (and X-LTI-Missing: 1) instead of a broken image. */
    public static function libraryImage(array $pa): void { Auth::require('library.view'); self::serveLibraryImage((int)$pa['id'], 'private'); }
    /** Sends a library photo (resized when ?w= is given). Used by the app and by public itinerary links (which check the photo belongs to the shared itinerary). */
    public static function serveLibraryImage(int $docId, string $cache = 'private'): void {
        $d = Db::one("SELECT * FROM documents WHERE id=? AND category='library' AND deleted_at IS NULL", [$docId]);
        if (!$d || strpos($d['mime_type'], 'image/') !== 0) throw new HttpError(404, 'Photo not found');
        $path = self::dir() . '/' . $d['stored_name'];
        if (!preg_match('#^\d{4}/\d{2}/[a-f0-9]{64}(\.(jpg|png|gif|webp))?$#', $d['stored_name']) || !is_file($path)) { self::missingImage(); }
        $w = (int)($_GET['w'] ?? 0); $w = $w <= 0 ? 0 : ($w <= 400 ? 400 : ($w <= 800 ? 800 : ($w <= 1600 ? 1600 : 0)));   // above 1600: the original file (sharp full-width covers)
        if ($w && ($t = self::thumb($path, (int)$d['id'], $w))) { $path = $t; $mime = 'image/jpeg'; } else { $mime = $d['mime_type']; $w = 0; }
        $etag = '"' . substr((string)($d['sha256'] ?? $d['stored_name']), 0, 24) . ($w ? '-' . $w : '') . '"';
        header('Cache-Control: ' . ($cache === 'public' ? 'public' : 'private') . ', max-age=31536000, immutable'); header('ETag: ' . $etag);
        if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
        if (function_exists('session_write_close')) @session_write_close();
        header('Content-Type: ' . $mime); header('Content-Length: ' . filesize($path)); header('Content-Disposition: inline');
        header('X-Content-Type-Options: nosniff'); header("Content-Security-Policy: default-src 'none'; sandbox");
        readfile($path); exit; }
    /** 1.11.7: profile photos. A staff member uploads their own picture (JPG, PNG or WebP, up to 5 MB); it is kept as an internal
     *  'images' document and its id is stored in app_settings as avatar:<user id>. Everyone signed in as staff can see it. */
    public static function avatarId(int $uid): ?int { $r = Db::one('SELECT setting_value v FROM app_settings WHERE setting_key=?', ['avatar:' . $uid]); return $r && (int)$r['v'] > 0 ? (int)$r['v'] : null; }
    public static function uploadAvatar(): array {
        $u = Auth::require(); $f = $_FILES['file'] ?? null;
        if (!$f || !is_array($f) || is_array($f['name']) || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new HttpError(422, 'Choose a photo to upload');
        if ((int)$f['size'] <= 0 || (int)$f['size'] > 5 * 1048576) throw new HttpError(413, 'The photo must be smaller than 5 MB');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: '';
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null; if (!$ext) throw new HttpError(415, 'Use a JPG, PNG or WebP photo');
        $stored = bin2hex(random_bytes(32)); $sub = gmdate('Y/m'); $dir = self::dir() . '/' . $sub; if (!is_dir($dir)) mkdir($dir, 0750, true);
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $stored)) throw new HttpError(500, 'Could not store the photo');
        $id = Db::insert("INSERT INTO documents (original_name, title, stored_name, mime_type, size_bytes, sha256, category, visibility, uploaded_by, created_at, updated_at) VALUES (?,?,?,?,?,?,'images','internal',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())",
            ['profile-photo.' . $ext, 'Profile photo · ' . $u['full_name'], $sub . '/' . $stored, $mime, (int)$f['size'], hash_file('sha256', $dir . '/' . $stored), (int)$u['id']]);
        $old = self::avatarId((int)$u['id']); if ($old) Db::exec('UPDATE documents SET deleted_at=UTC_TIMESTAMP() WHERE id=? AND uploaded_by=?', [$old, (int)$u['id']]);
        Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', ['avatar:' . (int)$u['id'], (string)$id, (int)$u['id']]);
        Audit::log((int)$u['id'], 'profile.photo_changed', 'user', (int)$u['id']);
        return ['avatarUrl' => self::avatarUrl((int)$u['id'])]; }
    public static function removeAvatar(): array { $u = Auth::require(); $old = self::avatarId((int)$u['id']);
        if ($old) { Db::exec('UPDATE documents SET deleted_at=UTC_TIMESTAMP() WHERE id=?', [$old]); Db::exec('DELETE FROM app_settings WHERE setting_key=?', ['avatar:' . (int)$u['id']]); Audit::log((int)$u['id'], 'profile.photo_removed', 'user', (int)$u['id']); }
        return ['avatarUrl' => null]; }
    public static function avatarUrl(int $uid): ?string { $id = self::avatarId($uid); return $id ? './api/users/' . $uid . '/avatar?v=' . $id : null; }
    /** GET /users/{id}/avatar[?w=]: staff only (not travelers). */
    public static function avatar(array $pa): void {
        $u = Auth::require(); if (($u['role'] ?? '') === 'traveler' || !in_array('trips.view', $u['permissions'] ?? [], true)) throw new HttpError(403, 'Not allowed');
        $id = self::avatarId((int)$pa['id']); $d = $id ? Db::one("SELECT * FROM documents WHERE id=? AND category='images' AND deleted_at IS NULL", [$id]) : null;
        if (!$d) throw new HttpError(404, 'No profile photo');
        $path = self::dir() . '/' . $d['stored_name']; if (!preg_match('#^\d{4}/\d{2}/[a-f0-9]{64}$#', $d['stored_name']) || !is_file($path)) throw new HttpError(404, 'No profile photo');
        $w = (int)($_GET['w'] ?? 0); $mime = $d['mime_type']; if ($w > 0 && ($t = self::thumb($path, (int)$d['id'], 400))) { $path = $t; $mime = 'image/jpeg'; }
        if (function_exists('session_write_close')) @session_write_close();
        header('Cache-Control: private, max-age=31536000, immutable'); header('Content-Type: ' . $mime); header('Content-Length: ' . filesize($path)); header('Content-Disposition: inline');
        header('X-Content-Type-Options: nosniff'); header("Content-Security-Policy: default-src 'none'; sandbox"); readfile($path); exit; }
    private static function missingImage(): void {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="260" viewBox="0 0 400 260"><rect width="400" height="260" fill="#eef1f5"/><g fill="none" stroke="#9aa5b5" stroke-width="6" stroke-linejoin="round"><rect x="150" y="80" width="100" height="76" rx="8"/><path d="M156 148l26-28 20 20 14-14 28 22"/></g><circle cx="225" cy="102" r="8" fill="#9aa5b5"/><text x="200" y="196" text-anchor="middle" font-family="Arial, sans-serif" font-size="17" fill="#5b6575">Photo file missing – upload again</text></svg>';
        header('Content-Type: image/svg+xml'); header('Cache-Control: private, max-age=300'); header('X-LTI-Missing: 1'); header('X-Content-Type-Options: nosniff'); header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
        echo $svg; exit; }
    /** JPEG copy no wider than $w px (quality 82). Skipped (returns null) without GD, for huge images, or when the original is already small. */
    private static function thumb(string $src, int $id, int $w): ?string {
        if (!function_exists('imagecreatetruecolor')) return null;
        $dir = LTI_APP . '/storage/cache/thumbs'; $out = $dir . '/' . $id . '-' . $w . '.jpg'; if (is_file($out) && filemtime($out) >= filemtime($src)) return $out;
        $info = @getimagesize($src); if (!$info || $info[0] <= 0) return null; [$sw, $sh] = $info;
        if ($sw <= $w && filesize($src) < 300000) return null; if ($sw * $sh > 40000000) return null; // keep memory safe on shared hosting
        $im = null; switch ($info[2]) { case IMAGETYPE_JPEG: $im = @imagecreatefromjpeg($src); break; case IMAGETYPE_PNG: $im = @imagecreatefrompng($src); break; case IMAGETYPE_GIF: $im = @imagecreatefromgif($src); break; case IMAGETYPE_WEBP: $im = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : null; break; }
        if (!$im) return null; $nw = min($w, $sw); $nh = max(1, (int)round($sh * $nw / $sw));
        $dst = imagecreatetruecolor($nw, $nh); imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); imagecopyresampled($dst, $im, 0, 0, 0, 0, $nw, $nh, $sw, $sh);
        if (!is_dir($dir)) @mkdir($dir, 0750, true); $tmp = $out . '.' . getmypid(); $ok = is_dir($dir) && @imagejpeg($dst, $tmp, 82) && @rename($tmp, $out);
        imagedestroy($im); imagedestroy($dst); if (!$ok) { @unlink($tmp); return null; } return $out; }
    /** POST /documents/from-url — fetches an image the person pastes (e.g. copied from another browser tab) straight into the library. Images only, 6 MB cap. */
    public static function fromUrl(): array { $u = Auth::require('documents.manage'); $d = Http::body(); $url = trim((string)($d['url'] ?? ''));
        $p = parse_url($url); if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) throw new HttpError(422, Validate::MSG, ['url' => 'Paste a full image address starting with http(s)://']);
        $ips = @gethostbynamel($p['host']) ?: []; if (filter_var($p['host'], FILTER_VALIDATE_IP)) $ips = [$p['host']];
        if (!$ips) throw new HttpError(422, Validate::MSG, ['url' => 'That address could not be found']);
        foreach ($ips as $ip) if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) throw new HttpError(422, Validate::MSG, ['url' => 'That address is not reachable from here']);
        $max = 6291456; $port = (int)($p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80)); $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RESOLVE => [$p['host'] . ':' . $port . ':' . $ips[0]], CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_RANGE => '0-' . ($max - 1), CURLOPT_USERAGENT => 'LTI-Advisor']);
        $bytes = curl_exec($ch); $ctype = strtolower(trim(explode(';', (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE))[0])); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        if (!is_string($bytes) || $code >= 400 || $code === 0) throw new HttpError(422, Validate::MSG, ['url' => 'The image could not be downloaded (' . ($code ?: 'no answer') . ')']);
        if ($code >= 300) throw new HttpError(422, Validate::MSG, ['url' => 'That address redirects; paste the final image address']);
        if (strlen($bytes) > $max) throw new HttpError(422, Validate::MSG, ['url' => 'That image is larger than 6 MB']);
        $info = @getimagesizefromstring($bytes); $mimeMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
        $mime = $info['mime'] ?? $ctype; if (!isset($mimeMap[$mime])) throw new HttpError(422, Validate::MSG, ['url' => 'That address is not a JPG, PNG, GIF or WebP image']);
        $ext = $mimeMap[$mime]; $name = Validate::str($d, 'name', 190); if ($name === '') $name = basename((string)($p['path'] ?? '')) ?: 'Photo';
        $stored = bin2hex(random_bytes(32)); $sub = gmdate('Y/m'); $dir = self::dir() . '/' . $sub; if (!is_dir($dir)) mkdir($dir, 0750, true);
        $full = "$dir/$stored.$ext"; if (@file_put_contents($full, $bytes) === false) throw new HttpError(500, 'Could not store the file');
        $id = Db::insert("INSERT INTO documents (original_name, title, stored_name, mime_type, size_bytes, sha256, category, visibility, uploaded_by, created_at, updated_at) VALUES (?,?,?,?,?,?,'library','internal',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())",
            [mb_substr($name, 0, 255), mb_substr($name, 0, 255), "$sub/$stored.$ext", $mime, strlen($bytes), hash('sha256', $bytes), (int)$u['id']]);
        Audit::log((int)$u['id'], 'document.uploaded', 'document', $id, ['name' => $name, 'size' => strlen($bytes), 'source' => 'url']);
        return ['document' => self::out(self::find($u, $id))]; }
    /** Travelers download client-visible documents linked to their published trips. */
    public static function portalDownload(array $pa): void {
        $u = Auth::require('portal.access'); $c = Db::one('SELECT id FROM contacts WHERE portal_user_id=? AND deleted_at IS NULL', [$u['id']]); if (!$c) throw new HttpError(404, 'Document not found');
        $d = Db::one("SELECT d.* FROM documents d JOIN trips t ON t.id=d.trip_id JOIN trip_travelers tt ON tt.trip_id=t.id AND tt.contact_id=? WHERE d.id=? AND d.deleted_at IS NULL AND d.visibility='client' AND t.is_published=1 AND t.archived_at IS NULL", [$c['id'], (int)$pa['id']]);
        if (!$d) throw new HttpError(404, 'Document not found');
        /* 1.11.53: a Limited traveler never gets statements, invoices or receipts (prices and payments) */
        if (in_array((string)$d['category'], ['statement', 'invoices_receipts', 'invoice', 'receipt', 'payment'], true) && (Db::one('SELECT permission FROM trip_travelers WHERE trip_id=? AND contact_id=?', [(int)$d['trip_id'], (int)$c['id']])['permission'] ?? '') === 'limited') throw new HttpError(404, 'Document not found');
        Audit::log((int)$u['id'], 'document.portal_downloaded', 'document', $d['id']); self::stream($d, !empty($_GET['inline']));
    }
}
