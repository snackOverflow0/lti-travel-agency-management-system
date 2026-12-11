<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Attachments, Auth, Db, Http, HttpError};

/** Attach trip or agency documents (guest statement, guest information form, terms) to an email that has not been sent yet. */
final class EmailAttachmentController {
    private static function email(int $id): array { $e = Db::one('SELECT id, status, trip_id, contact_id, subject FROM emails WHERE id=?', [$id]); if (!$e) throw new HttpError(404, 'Email not found'); return $e; }
    public static function list(array $pa): array { Auth::require('email.send'); $e = self::email((int)$pa['id']);
        $sug = []; $w = ["d.deleted_at IS NULL", "(d.category='agency_terms'" . ($e['trip_id'] ? ' OR d.trip_id=' . (int)$e['trip_id'] : '') . ($e['contact_id'] ? ' OR d.contact_id=' . (int)$e['contact_id'] : '') . ')'];
        $seenDoc = []; foreach (Db::all('SELECT d.id, d.title, d.original_name, d.category, d.size_bytes, d.sha256 FROM documents d WHERE ' . implode(' AND ', $w) . " AND d.category<>'library' ORDER BY d.id DESC LIMIT 60") as $d) if (!isset($seenDoc[$k = ($d['sha256'] ?: '') . '|' . mb_strtolower((string)($d['title'] ?: $d['original_name']))]) && ($seenDoc[$k] = true)) $sug[] = ['id' => (int)$d['id'], 'name' => $d['title'] ?: $d['original_name'], 'category' => $d['category'], 'size' => (int)$d['size_bytes']];
        if (!Attachments::isStaffNotice($e)) $sug = array_values(array_filter($sug, function ($x) { return !Attachments::notForClient((int)$x['id']); }));
        // 1.11.49: an unsent booking confirmation shows the real files it will carry (added now), and says so when the guest statement is missing
        $bc = Attachments::isBookingConfirmation($e); if ($bc && in_array($e['status'], ['draft', 'queued', 'failed', 'cancelled'], true)) Attachments::auto($e);
        return ['items' => Attachments::list((int)$e['id']), 'available' => $sug, 'autoRule' => $bc, 'guestStatementMissing' => $bc && Attachments::guestStatementMissing($e), 'status' => $e['status'], 'direction' => $e['direction'] ?? 'outbound']; }
    public static function add(array $pa): array { Auth::require('email.send'); $e = self::email((int)$pa['id']);
        if (!in_array($e['status'], ['draft', 'queued', 'failed', 'scheduled'], true)) throw new HttpError(409, 'This email has already been sent');
        $doc = (int)(Http::body()['documentId'] ?? 0); if (!Db::one("SELECT id FROM documents WHERE id=? AND deleted_at IS NULL AND category<>'library'", [$doc])) throw new HttpError(422, 'Choose a document');
        // 1.11.32: a client email carries only the guest statement and the Viking terms
        if (!Attachments::isStaffNotice($e) && Attachments::notForClient($doc)) throw new HttpError(422, 'This document is never sent to clients (the Viking invoice or the agency statement). Client emails carry the guest statement, the Viking T&C and the guest information form.');
        Db::exec('INSERT IGNORE INTO email_attachments (email_id, document_id, created_at) VALUES (?,?,UTC_TIMESTAMP())', [(int)$e['id'], $doc]);
        return self::list($pa); }
    public static function remove(array $pa): array { Auth::require('email.send'); $e = self::email((int)$pa['id']);
        if (!in_array($e['status'], ['draft', 'queued', 'failed', 'scheduled'], true)) throw new HttpError(409, 'This email has already been sent');
        Db::exec('DELETE FROM email_attachments WHERE email_id=? AND document_id=?', [(int)$e['id'], (int)$pa['doc']]); return self::list($pa); }
}
