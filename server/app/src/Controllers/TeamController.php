<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Db, Http, HttpError, Audit};
/** Team sharing: contact collaborators, notes with @mentions, activity history, library sharing. */
final class TeamController {
    private static function need(string $table): void { if (!Db::hasTable($table)) throw new HttpError(409, 'Apply database updates first (Settings › System check)'); }
    private static function entity(string $type, int $id): array { self::need('record_notes'); // access check: throws 404 when the user cannot see the record
        if ($type === 'trip') { $u = Auth::require('trips.view'); return TripController::findRow($u, $id); }
        if ($type === 'contact') { $u = Auth::require('contacts.view'); [$w, $p] = ContactController::scope($u); $r = Db::one("SELECT c.* FROM contacts c WHERE c.id=? AND c.deleted_at IS NULL AND $w", array_merge([$id], $p)); if (!$r) throw new HttpError(404, 'Contact not found'); return $r; }
        throw new HttpError(422, 'Unknown record type'); }
    private static function staff(): array { return Db::all("SELECT u.id, u.full_name FROM users u JOIN roles r ON r.id=u.role_id WHERE r.is_staff=1 AND u.is_active=1 ORDER BY u.full_name"); }
    /* ---- contact collaborators ---- */
    public static function contactCollaborators(array $pa): array { self::entity('contact', (int)$pa['id']);
        return ['items' => array_map(fn($r) => ['userId' => (int)$r['id'], 'name' => $r['full_name']], Db::all('SELECT u.id, u.full_name FROM contact_collaborators cc JOIN users u ON u.id=cc.user_id WHERE cc.contact_id=? ORDER BY u.full_name', [(int)$pa['id']]))]; }
    public static function addContactCollaborator(array $pa): array { $u = Auth::require('contacts.edit'); $c = self::entity('contact', (int)$pa['id']); $uid = (int)(Http::body()['userId'] ?? 0);
        if (!in_array($uid, array_map(fn($s) => (int)$s['id'], self::staff()), true)) throw new HttpError(422, 'Choose an active staff member', ['userId' => 'Not an active staff member']);
        Db::exec('INSERT IGNORE INTO contact_collaborators (contact_id, user_id, added_at) VALUES (?,?,UTC_TIMESTAMP())', [$c['id'], $uid]); Audit::log((int)$u['id'], 'contact.collaborator_added', 'contact', (int)$c['id'], ['userId' => $uid]);
        return self::contactCollaborators($pa); }
    public static function removeContactCollaborator(array $pa): array { $u = Auth::require('contacts.edit'); $c = self::entity('contact', (int)$pa['id']);
        Db::exec('DELETE FROM contact_collaborators WHERE contact_id=? AND user_id=?', [$c['id'], (int)$pa['userId']]); Audit::log((int)$u['id'], 'contact.collaborator_removed', 'contact', (int)$c['id'], ['userId' => (int)$pa['userId']]);
        return self::contactCollaborators($pa); }
    public static function shareAllContacts(): array { $u = Auth::require('staff.manage'); $n = Db::exec('UPDATE contacts SET agency_managed=1 WHERE agency_managed=0 AND deleted_at IS NULL');
        Audit::log((int)$u['id'], 'contacts.shared_with_team', 'system', null, ['count' => $n]); return ['shared' => $n]; }
    /* ---- notes with @mentions ---- */
    public static function notes(): array { Auth::require(); $t = (string)($_GET['entity'] ?? ''); $id = (int)($_GET['id'] ?? 0); self::entity($t, $id);
        return ['items' => array_map(fn($r) => ['id' => (int)$r['id'], 'body' => $r['body'], 'authorId' => (int)$r['user_id'], 'author' => $r['full_name'], 'createdAt' => $r['created_at']],
            Db::all('SELECT n.*, u.full_name FROM record_notes n LEFT JOIN users u ON u.id=n.user_id WHERE n.entity_type=? AND n.entity_id=? AND n.deleted_at IS NULL ORDER BY n.id DESC', [$t, $id]))]; }
    public static function addNote(): array { $u = Auth::require(); $d = Http::body(); $t = (string)($d['entity'] ?? ''); $id = (int)($d['id'] ?? 0); $rec = self::entity($t, $id);
        $body = trim((string)($d['body'] ?? '')); if ($body === '') throw new HttpError(422, 'Write a note first', ['body' => 'Required']); if (mb_strlen($body) > 5000) throw new HttpError(422, 'Notes can be up to 5,000 characters', ['body' => 'Too long']);
        $nid = Db::insert('INSERT INTO record_notes (entity_type, entity_id, user_id, body, created_at, updated_at) VALUES (?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())', [$t, $id, (int)$u['id'], $body]);
        $label = $t === 'trip' ? ($rec['name'] ?? 'a trip') : trim(($rec['first_name'] ?? '') . ' ' . ($rec['last_name'] ?? '')); $mentioned = [];
        foreach (self::staff() as $s) if ((int)$s['id'] !== (int)$u['id'] && mb_stripos($body, '@' . $s['full_name']) !== false) { $mentioned[] = (int)$s['id'];
            Db::exec("INSERT INTO notifications (user_id, message, ref_type, ref_id, category, source, created_at) VALUES (?,?,?,?,'mention','note',UTC_TIMESTAMP())", [(int)$s['id'], mb_substr($u['full_name'] . ' mentioned you on ' . $label, 0, 255), $t, $id]); }
        Audit::log((int)$u['id'], 'note.added', $t, $id, ['noteId' => $nid, 'mentioned' => $mentioned]);
        return ['id' => $nid, 'mentioned' => count($mentioned)] + self::notesFor($t, $id); }
    private static function notesFor(string $t, int $id): array { $_GET['entity'] = $t; $_GET['id'] = $id; return self::notes(); }
    public static function deleteNote(array $pa): array { $u = Auth::require(); $n = Db::one('SELECT * FROM record_notes WHERE id=? AND deleted_at IS NULL', [(int)$pa['id']]); if (!$n) throw new HttpError(404, 'Note not found');
        self::entity($n['entity_type'], (int)$n['entity_id']); if ((int)$n['user_id'] !== (int)$u['id'] && !Auth::can('staff.manage')) throw new HttpError(403, 'Only the author or an administrator can delete this note');
        Db::exec('UPDATE record_notes SET deleted_at=UTC_TIMESTAMP() WHERE id=?', [$n['id']]); Audit::log((int)$u['id'], 'note.deleted', $n['entity_type'], (int)$n['entity_id'], ['noteId' => (int)$n['id']]); return ['ok' => true]; }
    /* ---- activity history ---- */
    public static function activity(): array { Auth::require(); $t = (string)($_GET['entity'] ?? ''); $id = (int)($_GET['id'] ?? 0); self::entity($t, $id);
        return ['items' => array_map(fn($r) => ['action' => $r['action'], 'detail' => json_decode((string)$r['detail'], true), 'by' => $r['full_name'], 'at' => $r['created_at']],
            Db::all('SELECT a.action, a.detail, a.created_at, u.full_name FROM audit_log a LEFT JOIN users u ON u.id=a.user_id WHERE a.entity_type=? AND a.entity_id=? ORDER BY a.id DESC LIMIT 200', [$t, (string)$id]))]; }
    /* ---- library sharing: agency access (none / view / edit) and chosen people ---- */
    private static function libItem(string $type, int $id): array { $tb = $type === 'folder' ? 'content_folders' : 'content_templates'; $a = $type === 'folder' ? 'f' : 't';
        $r = Db::one("SELECT $a.* FROM $tb $a WHERE $a.id=? AND " . LibraryController::vis($a), [$id]); if (!$r) throw new HttpError(404, 'Not found'); return $r; }
    public static function sharing(array $pa): array { Auth::require('library.view'); $type = $pa['type'] === 'folders' ? 'folder' : 'template'; $r = self::libItem($type, (int)$pa['id']);
        $owner = $r['owner_user_id'] ? Db::one('SELECT id, full_name FROM users WHERE id=?', [(int)$r['owner_user_id']]) : null;
        return ['owner' => $owner ? ['id' => (int)$owner['id'], 'name' => $owner['full_name']] : null, 'agencyAccess' => $owner ? $r['agency_access'] : 'edit', 'canManage' => self::canManage($r),
            'people' => array_map(fn($s) => ['userId' => (int)$s['user_id'], 'name' => $s['full_name'], 'canEdit' => (bool)$s['can_edit']], Db::all('SELECT s.user_id, s.can_edit, u.full_name FROM library_shares s JOIN users u ON u.id=s.user_id WHERE s.item_type=? AND s.item_id=? ORDER BY u.full_name', [$type, (int)$r['id']]))]; }
    private static function canManage(array $r): bool { $me = (int)Auth::user()['id']; return $r['owner_user_id'] === null ? Auth::can('library.manage') : ((int)$r['owner_user_id'] === $me || Auth::can('staff.manage')); }
    public static function setSharing(array $pa): array { $u = Auth::require('library.view'); $type = $pa['type'] === 'folders' ? 'folder' : 'template'; $r = self::libItem($type, (int)$pa['id']);
        if (!self::canManage($r)) throw new HttpError(403, 'Only the owner can change sharing'); $d = Http::body(); $acc = (string)($d['agencyAccess'] ?? 'none');
        if (!in_array($acc, ['none', 'view', 'edit'], true)) throw new HttpError(422, 'Choose who in the agency can see it', ['agencyAccess' => 'Invalid']);
        $staff = array_map(fn($s) => (int)$s['id'], self::staff()); $tb = $type === 'folder' ? 'content_folders' : 'content_templates';
        Db::tx(function () use ($r, $u, $acc, $d, $staff, $type, $tb) { $owner = $r['owner_user_id'] ?: (int)$u['id'];
            Db::exec("UPDATE $tb SET owner_user_id=?, agency_access=? WHERE id=?", [$owner, $acc, $r['id']]); Db::exec('DELETE FROM library_shares WHERE item_type=? AND item_id=?', [$type, $r['id']]);
            foreach ((array)($d['people'] ?? []) as $p) { $uid = (int)($p['userId'] ?? 0); if ($uid && $uid !== (int)$owner && in_array($uid, $staff, true)) Db::exec('INSERT IGNORE INTO library_shares (item_type, item_id, user_id, can_edit) VALUES (?,?,?,?)', [$type, $r['id'], $uid, empty($p['canEdit']) ? 0 : 1]); } });
        Audit::log((int)$u['id'], 'library.sharing_changed', $type, (int)$r['id'], ['agencyAccess' => $acc]); return self::sharing($pa); }
}
