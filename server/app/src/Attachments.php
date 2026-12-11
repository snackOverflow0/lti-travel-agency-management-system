<?php
declare(strict_types=1);
namespace LTI;

/** Files sent with an email. 1.11.61a: a client's booking confirmation carries only the trip's guest statement and the
 *  Viking terms (added automatically). The guest information forms are no longer attached: the client already receives them
 *  from Viking in the Welcome Package. Never the Viking invoice or the agency statement (it shows the commission). */
final class Attachments {
    const MAX_BYTES = 15728640; // 15 MB total per email
    public static function enabled(): bool { return Db::hasTable('email_attachments'); }
    public static function isBookingConfirmation(array $e): bool { return (bool)preg_match('/booking\s*confirm|confirmation of your (booking|reservation)|you(\'|’)?re (officially )?(confirmed|booked)|officially booked|(booking|reservation) (is )?confirmed|confirmed for/i', (string)($e['subject'] ?? '')); }
    /** Add the automatic attachments for this email (safe to call again). Returns how many were added. */
    public static function auto(array $e): int { if (!self::enabled()) return 0;
        /* 1.11.61b: staff notices are settled here too. At creation time the statement PDFs are not saved on the trip yet, so the
           notice was sent with no attachments; by send time they exist. */
        if (self::isStaffNotice($e)) return self::attachStaffDocs($e);
        // 1.11.32: a client email only ever carries the guest statement and the Viking terms; anything else put on it earlier is taken off
        self::dropNotAllowed($e);
        if (!self::isBookingConfirmation($e)) return 0; $docs = self::candidates($e);
        $n = 0; foreach ($docs as $id) $n += Db::exec('INSERT IGNORE INTO email_attachments (email_id, document_id, created_at) VALUES (?,?,UTC_TIMESTAMP())', [(int)$e['id'], $id]);
        return $n; }
    /** 1.11.61b: the agency statement and the guest information form that a staff notice carries. */
    public static function attachStaffDocs(array $e): int { if (empty($e['trip_id']) || empty($e['id'])) return 0; $tid = (int)$e['trip_id']; $n = 0;
        $ag = Db::one("SELECT id FROM documents WHERE trip_id=? AND deleted_at IS NULL AND (title LIKE 'Viking agency statement%' OR LOWER(original_name) LIKE '%agency%statement%' OR LOWER(original_name) LIKE 'travel\\_agent%') ORDER BY id DESC LIMIT 1", [$tid]);
        $gf = Db::one("SELECT id FROM documents WHERE trip_id=? AND deleted_at IS NULL AND (category='guest_form' OR title LIKE 'Viking guest information form%') ORDER BY id DESC LIMIT 1", [$tid]);
        foreach ([$ag, $gf] as $d) if ($d) $n += Db::exec('INSERT IGNORE INTO email_attachments (email_id, document_id, created_at) VALUES (?,?,UTC_TIMESTAMP())', [(int)$e['id'], (int)$d['id']]);
        return $n; }
    /** 1.11.61a: the documents a booking confirmation carries: the guest statement and the Viking T&C only
     *  (never the agency statement, the invoice, or the guest information forms). */
    public static function candidates(array $e): array { $docs = [];
        if (!empty($e['trip_id'])) { $d = Db::one("SELECT d.id FROM documents d WHERE d.trip_id=? AND d.category='statement' AND NOT (d.title LIKE 'Viking agency statement%' OR LOWER(d.original_name) LIKE 'travel\\_agent%' OR LOWER(d.original_name) LIKE '%agency%statement%') AND d.deleted_at IS NULL ORDER BY d.id DESC LIMIT 1", [(int)$e['trip_id']]);
            // older imports filed Viking's guest copy of the statement (file name Guest_…) under travel documents; the agency copy (with commission) is never sent
            if (!$d) $d = Db::one("SELECT id FROM documents WHERE trip_id=? AND category IN ('travel_documents','statement') AND title LIKE 'Viking guest statement%' AND original_name LIKE 'Guest\\_%' AND original_name NOT LIKE 'Guest\\_Information%' AND deleted_at IS NULL ORDER BY id DESC LIMIT 1", [(int)$e['trip_id']]);
            if ($d) $docs[] = (int)$d['id']; }
        $nv = !empty($e['trip_id']) && self::nonViking((int)$e['trip_id']); /* 1.11.53: a non-Viking trip never gets the Viking terms */
        foreach (Db::all("SELECT id, title, original_name FROM documents WHERE category='agency_terms' AND deleted_at IS NULL ORDER BY id DESC LIMIT 3") as $d) if (!$nv || !preg_match('/viking/i', $d['title'] . ' ' . $d['original_name'])) $docs[] = (int)$d['id'];
        return array_values(array_unique($docs)); }
    /** 1.11.53: the trip's main booking is with another supplier (not Viking) and it has no Viking statement. */
    public static function nonViking(int $tripId): bool { $b = Db::one("SELECT b.details_json, s.name FROM bookings b LEFT JOIN suppliers s ON s.id=b.supplier_id WHERE b.trip_id=? AND b.status<>'cancelled' ORDER BY (b.booking_type='cruise') DESC, b.id DESC LIMIT 1", [$tripId]);
        if (!$b || trim((string)$b['name']) === '' || preg_match('/viking/i', (string)$b['name'])) return false; $dj = json_decode((string)($b['details_json'] ?? ''), true) ?: []; return empty($dj['bookingNumber']); }
    public static function guestStatementMissing(array $e): bool { return !empty($e['trip_id']) && !self::nonViking((int)$e['trip_id']) && !Db::one("SELECT 1 FROM documents WHERE trip_id=? AND deleted_at IS NULL AND ((category='statement' AND title NOT LIKE 'Viking agency statement%') OR title LIKE 'Viking guest statement%') LIMIT 1", [(int)$e['trip_id']]); }
    /** The planningourcruise QR code from Library › Photos (title contains "qr" and "planningourcruise"), embedded at the foot of every email. */
    public static function pocQr(): ?string { try { $s = Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='email_poc_qr'"); if ($s && $s['v'] === '0') return null;
            $t = Db::one("SELECT body_json FROM content_templates WHERE kind='document' AND status='active' AND LOWER(title) LIKE '%qr%' AND LOWER(title) LIKE '%planningourcruise%' ORDER BY id DESC LIMIT 1"); if (!$t) return null;
            $b = json_decode((string)$t['body_json'], true) ?: []; $d = Db::one('SELECT stored_name FROM documents WHERE id=? AND deleted_at IS NULL', [(int)($b['documentId'] ?? 0)]); if (!$d) return null;
            $p = \LTI\Controllers\DocumentController::storageDir() . '/' . $d['stored_name']; return preg_match('#^\d{4}/\d{2}/[a-f0-9]{64}(\.(jpg|png|gif|webp))?$#', (string)$d['stored_name']) && is_file($p) ? $p : null; } catch (\Throwable $e) { return null; } }
    /** 1.11.32: documents that never go to a client: the Viking invoice, the Viking agency statement (it shows the commission) and the guest information form.
     *  Staff notices (Hannah's "New task: …" emails) are internal and keep the agency statement and guest information form. */
    /** 1.11.61a: the guest information form never goes to the client either — the Booking Confirmation carries only the guest
     *  statement and the Viking T&C. The agency statement (by title or by Viking's file name "Travel_Agent_…" /
     *  "…Agency_Statement…") and the Viking invoice never do. */
    const NOT_FOR_CLIENT_SQL = "((d.category='invoices_receipts' AND (LOWER(d.title) LIKE '%invoice%' OR LOWER(d.original_name) LIKE '%invoice%')) OR (d.title LIKE 'Viking agency statement%' OR LOWER(d.original_name) LIKE 'travel\\_agent%' OR LOWER(d.original_name) LIKE '%agency%statement%') OR d.category='guest_form' OR d.title LIKE 'Viking guest information form%')";
    public static function isStaffNotice(array $e): bool { return (bool)preg_match('/^\s*New task:/i', (string)($e['subject'] ?? '')); }
    /** Take those documents off an unsent client email. Returns how many were removed. */
    public static function dropNotAllowed(array $e): int { if (!self::enabled() || empty($e['id']) || self::isStaffNotice($e)) return 0;
        return Db::exec("DELETE ea FROM email_attachments ea JOIN documents d ON d.id=ea.document_id JOIN emails e ON e.id=ea.email_id WHERE ea.email_id=? AND e.status IN ('draft','queued','scheduled','failed','sending') AND " . self::NOT_FOR_CLIENT_SQL, [(int)$e['id']]); }
    /** Unsent client emails that still carry one of them: taken off. Run by the worker after the deploy. */
    public static function cleanupNotAllowed(): int { if (!self::enabled()) return 0; $n = 0;
        foreach (Db::all("SELECT DISTINCT e.id, e.subject FROM emails e JOIN email_attachments ea ON ea.email_id=e.id JOIN documents d ON d.id=ea.document_id WHERE e.direction='outbound' AND e.status IN ('draft','queued','scheduled','failed') AND " . self::NOT_FOR_CLIENT_SQL . " LIMIT 200") as $e) $n += self::dropNotAllowed($e);
        return $n; }
    /** Is this document one that never goes to a client? */
    public static function notForClient(int $docId): bool { return (bool)Db::one('SELECT 1 FROM documents d WHERE d.id=? AND ' . self::NOT_FOR_CLIENT_SQL, [$docId]); }
    /** The trip's latest uploaded Viking invoice (Invoices & receipts). */
    public static function vikingInvoice(int $tripId): ?int { $d = Db::one("SELECT id FROM documents WHERE trip_id=? AND category='invoices_receipts' AND deleted_at IS NULL AND (LOWER(title) LIKE '%invoice%' OR LOWER(original_name) LIKE '%invoice%') ORDER BY id DESC LIMIT 1", [$tripId]); return $d ? (int)$d['id'] : null; }
    public static function list(int $emailId): array { if (!self::enabled()) return [];
        return array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => $r['title'] ?: $r['original_name'], 'size' => (int)$r['size_bytes'], 'category' => $r['category']]; },
            Db::all('SELECT d.id, d.title, d.original_name, d.size_bytes, d.category FROM email_attachments ea JOIN documents d ON d.id=ea.document_id WHERE ea.email_id=? AND d.deleted_at IS NULL ORDER BY ea.id', [$emailId])); }
    /** For the mailer: [path, filename] pairs that exist on disk, within the size cap. */
    public static function files(int $emailId): array { if (!self::enabled() || $emailId <= 0) return []; $dir = \LTI\Controllers\DocumentController::storageDir(); $out = []; $total = 0;
        foreach (Db::all('SELECT d.stored_name, d.original_name, d.title, d.size_bytes FROM email_attachments ea JOIN documents d ON d.id=ea.document_id WHERE ea.email_id=? AND d.deleted_at IS NULL ORDER BY ea.id', [$emailId]) as $r) {
            $p = $dir . '/' . $r['stored_name']; if (!preg_match('#^\d{4}/\d{2}/[a-f0-9]{64}(\.(jpg|png|gif|webp))?$#', (string)$r['stored_name']) || !is_file($p)) continue;
            $total += (int)$r['size_bytes']; if ($total > self::MAX_BYTES) break;
            $name = (string)($r['original_name'] ?: 'attachment'); if ($r['title'] && !preg_match('/\.[a-z0-9]{2,5}$/i', (string)$r['title'])) { $ext = pathinfo($name, PATHINFO_EXTENSION); $name = $r['title'] . ($ext ? '.' . $ext : ''); }
            $out[] = [$p, preg_replace('/[\r\n"]/', '', $name)]; }
        return $out; }
}
