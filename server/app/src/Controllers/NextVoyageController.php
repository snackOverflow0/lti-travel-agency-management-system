<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Db, Events, Http, HttpError, Jobs, ScheduleRules};
/** 1.11.27: "Next Voyage Ideas". The automation email waits (draft) until the advisor picks one or more Library itineraries;
 *  then it is filled with each idea's photo, name, length, dates and a short description, and queued for its send date. */
final class NextVoyageController {
    const MAX = 4;
    private static function key(int $tripId): string { return 'nextvoyage:t' . $tripId; }
    private static function state(int $tripId): array { $r = Db::one('SELECT setting_value v FROM app_settings WHERE setting_key=?', [self::key($tripId)]); return $r ? (json_decode((string)$r['v'], true) ?: []) : []; }
    private static function keep(int $tripId, array $st): void {
        $v = json_encode($st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (Db::one('SELECT setting_key FROM app_settings WHERE setting_key=?', [self::key($tripId)])) Db::exec('UPDATE app_settings SET setting_value=?, updated_at=UTC_TIMESTAMP() WHERE setting_key=?', [$v, self::key($tripId)]);
        else Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?,?,UTC_TIMESTAMP())', [self::key($tripId), $v]); }
    /** 1.11.56: true when itineraries were picked for this trip and this email is the one built from them. */
    public static function picked(int $tripId, int $emailId): bool { $st = self::state($tripId); return !empty($st['ideas']) && (int)($st['emailId'] ?? 0) === $emailId; }
    /** The trip's Next Voyage Ideas email (waiting or already queued), or null. */
    public static function email(int $tripId): ?array {
        $st = self::state($tripId);
        $live = Db::hasColumn('emails', 'deleted_at') ? ' AND deleted_at IS NULL' : ''; /* 1.11.52: never an email that was deleted or replaced */
        if (!empty($st['emailId']) && ($e = Db::one('SELECT * FROM emails WHERE id=? AND trip_id=?' . $live, [(int)$st['emailId'], $tripId]))) return $e;
        if (!Db::hasColumn('emails', 'plan_key')) return null;
        return Db::one("SELECT * FROM emails WHERE trip_id=? AND plan_key LIKE ? AND body LIKE ?" . $live . " ORDER BY (status='cancelled'), id DESC LIMIT 1", [$tripId, 'plan:t' . $tripId . ':%', '%' . ScheduleRules::IDEAS . '%']); }
    /** 1.11.53: the picked ideas written in place of the §IDEAS§ line (any copy of the email: draft, preview, Resend copy, queue, send).
     *  Uses the saved blocks; for picks saved before 1.11.53 they are rebuilt from the Library. Unchanged when nothing is picked yet. */
    public static function fill(?int $tripId, string $body): string {
        if (!$tripId || strpos($body, ScheduleRules::IDEAS) === false) return $body; $st = self::state($tripId); $bl = (string)($st['blocks'] ?? '');
        if ($bl === '' && !empty($st['ideas'])) { $ideas = []; foreach ((array)$st['ideas'] as $x) { try { $ideas[] = self::idea((int)($x['templateId'] ?? 0), (string)($x['dates'] ?? ''), (string)($x['note'] ?? ''), (int)($st['by'] ?? 0)); } catch (\Throwable $t) { } }
            if ($ideas) { $bl = ScheduleRules::ideaBlocks($ideas); $st['blocks'] = $bl; self::keep($tripId, $st); } }
        return $bl === '' ? $body : str_replace(ScheduleRules::IDEAS, $bl, $body); }
    private static function trip(int $id): array { $t = Db::one('SELECT id, name, owner_id FROM trips WHERE id=? AND deleted_at IS NULL', [$id]); if (!$t) throw new HttpError(404, 'Trip not found'); return $t; }
    /* 1.11.61a: the SOP calls this step "hold" until the advisor picks 3 ideas. The row is stored as a draft (the email status
       enum has no "hold"), so the read face reports "hold" while the ideas placeholder is still in the body. */
    private static function out(int $tripId): array { $e = self::email($tripId); $st = self::state($tripId);
        $waiting = $e ? strpos((string)$e['body'], ScheduleRules::IDEAS) !== false : false;
        $shown = $e ? (($waiting && $e['status'] === 'draft') ? 'hold' : $e['status']) : null;
        return ['email' => $e ? ['id' => (int)$e['id'], 'status' => $shown, 'subject' => $e['subject'], 'scheduledAt' => $e['scheduled_at'] ?? null, 'to' => $e['to_addr'], 'waiting' => $waiting] : null,
            'ideas' => array_values($st['ideas'] ?? [])]; }
    public static function get(array $pa): array { Auth::require('trips.view'); self::trip((int)$pa['id']); return self::out((int)$pa['id']); }

    /** POST {ideas: [{templateId, dates?, note?}]}: fill the email and queue it for its send date (now when that has passed). */
    public static function save(array $pa): array { $u = Auth::require('trips.edit'); $t = self::trip((int)$pa['id']); $tid = (int)$t['id']; $d = Http::body();
        $e = self::email($tid); if (!$e) throw new HttpError(404, 'This trip has no Next Voyage Ideas email. It is created by the statement import (RIVERS / OCEANS / EXPEDITIONS).');
        /* 1.11.52: only a sent (or sending) email is "already sent"; a Cancelled (stopped) one is scheduled again */
        if (in_array($e['status'], ['sent', 'sending', 'accepted', 'unknown'], true) || ($e['status'] !== 'cancelled' && !empty($e['sent_at']))) throw new HttpError(409, 'The Next Voyage Ideas email has already been sent' . (!empty($e['sent_at']) ? ' (' . $e['sent_at'] . ' UTC)' : ''));
        if (!in_array($e['status'], ['draft', 'queued', 'failed', 'scheduled', 'cancelled'], true)) throw new HttpError(409, 'The Next Voyage Ideas email cannot be scheduled (status: ' . $e['status'] . ')');
        $tr = Db::one('SELECT status, archived_at FROM trips WHERE id=?', [$tid]);
        if ($e['status'] === 'cancelled' && $tr && (!empty($tr['archived_at']) || in_array($tr['status'], ['Archived', 'Cancelled'], true))) throw new HttpError(409, 'This trip is archived or cancelled, so its emails do not go out. Reopen the trip first, then pick the itineraries.');
        $wasCancelled = $e['status'] === 'cancelled';
        $picked = array_slice(array_values(array_filter((array)($d['ideas'] ?? []), 'is_array')), 0, self::MAX); if (!$picked) throw new HttpError(422, 'Pick at least one Library itinerary');
        $ideas = []; foreach ($picked as $p) $ideas[] = self::idea((int)($p['templateId'] ?? 0), mb_substr(trim((string)($p['dates'] ?? '')), 0, 80), mb_substr(trim((string)($p['note'] ?? '')), 0, 300), (int)$u['id']);
        $st = self::state($tid); $base = (string)($st['base'] ?? ''); if ($base === '' || strpos($base, ScheduleRules::IDEAS) === false) $base = (string)$e['body'];
        if (strpos($base, ScheduleRules::IDEAS) === false) throw new HttpError(409, 'The email text was changed by hand; edit it in Emails instead');
        $blocks = ScheduleRules::ideaBlocks($ideas); $body = str_replace(ScheduleRules::IDEAS, $blocks, $base);
        Db::tx(function () use ($e, $body, $tid, $ideas, $base, $u, $wasCancelled, $blocks) {
            $when = (string)($e['scheduled_at'] ?? ''); if ($when === '' || strtotime($when . ' UTC') < time()) $when = gmdate('Y-m-d H:i:s', time() + 120);
            $to = array_values(array_filter(array_map('trim', preg_split('/[,;]/', (string)$e['to_addr'])))); /* 1.11.52: "a@x.com, b@y.com" (two guests) is valid too */
            $status = $to && count(array_filter($to, function ($a) { return (bool)filter_var($a, FILTER_VALIDATE_EMAIL); })) === count($to) ? 'queued' : 'draft';
            Db::exec('UPDATE emails SET body=?, status=?, scheduled_at=?, error=NULL, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$body, $status, $when, (int)$e['id']]);
            Db::exec("UPDATE scheduled_jobs SET status='cancelled', updated_at=UTC_TIMESTAMP() WHERE dedupe_key=? AND status='pending'", ['email:' . (int)$e['id']]); Db::exec("DELETE FROM scheduled_jobs WHERE dedupe_key=? AND status='cancelled'", ['email:' . (int)$e['id']]);
            if ($status === 'queued') Jobs::enqueue('email.send', ['emailId' => (int)$e['id']], $when, 'email:' . (int)$e['id'], 3);
            if (!empty($e['plan_key'])) Db::exec("UPDATE tasks SET status='completed', completed_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP(), version=version+1 WHERE dedupe_key=? AND status NOT IN ('completed','archived')", [mb_substr($e['plan_key'] . ':pick', 0, 190)]);
            /* 1.11.53: other copies of this email on the trip (a Resend / Duplicate draft still showing the placeholder) get the ideas too */
            foreach (Db::all("SELECT id, body FROM emails WHERE trip_id=? AND id<>? AND status IN ('draft','queued','failed') AND body LIKE ?", [$tid, (int)$e['id'], '%' . ScheduleRules::IDEAS . '%']) as $o) Db::exec('UPDATE emails SET body=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [str_replace(ScheduleRules::IDEAS, $blocks, (string)$o['body']), (int)$o['id']]);
            self::keep($tid, ['emailId' => (int)$e['id'], 'base' => $base, 'blocks' => $blocks, 'ideas' => array_map(function ($x) { unset($x['photo'], $x['photos']); return $x; }, $ideas), 'by' => (int)$u['id'], 'at' => gmdate('c')]);
            Events::activity('trip', $tid, 'nextvoyage.picked', (int)$u['id'], ($wasCancelled ? 'Next Voyage Ideas scheduled again (it was cancelled): ' : 'Next Voyage Ideas picked: ') . mb_substr(implode(', ', array_column($ideas, 'title')), 0, 200)); });
        return self::out($tid) + ['preview' => $body]; }

    /** One idea from a Library itinerary: name, length, photo (Tern photo or the itinerary's share-link photo), link, dates and description. */
    private static function idea(int $id, string $dates, string $note, int $uid): array {
        $t = Db::one("SELECT id, title, body_json FROM content_templates WHERE id=? AND kind='itinerary' AND status='active'", [$id]); if (!$t) throw new HttpError(422, 'Library itinerary ' . $id . ' was not found');
        $b = json_decode((string)$t['body_json'], true) ?: []; $base = rtrim((string)($GLOBALS['LTI_CFG']['app_url'] ?? 'https://traveladvisor.pro'), '/');
        $tok = null; if (Db::hasTable('library_share_links')) { $r = Db::one('SELECT token FROM library_share_links WHERE template_id=? AND revoked_at IS NULL ORDER BY id DESC LIMIT 1', [$id]);
            if ($r) $tok = (string)$r['token']; else { $tok = bin2hex(random_bytes(16)); Db::insert('INSERT INTO library_share_links (template_id, token, created_by, created_at) VALUES (?,?,?,UTC_TIMESTAMP())', [$id, $tok, $uid]); } }
        $photo = null; if (!empty($b['coverUrl']) && preg_match('#^https://#', (string)$b['coverUrl'])) $photo = (string)$b['coverUrl'];
        elseif (!empty($b['coverDocumentId']) && $tok) $photo = $base . '/api/public/itineraries/' . $tok . '/photos/' . (int)$b['coverDocumentId'] . '?w=1200';
        elseif (!empty($b['cover']) && is_string($b['cover']) && preg_match('#^https://#', $b['cover'])) $photo = (string)$b['cover']; // 1.11.55: the Library cover photo
        if (!$photo && $tok) foreach ((array)($b['days'] ?? []) as $dy) if (!empty($dy['coverDocumentId'])) { $photo = $base . '/api/public/itineraries/' . $tok . '/photos/' . (int)$dy['coverDocumentId'] . '?w=1200'; break; }
        if (!$photo) foreach ((array)($b['days'] ?? []) as $dy) { foreach ((array)($dy['items'] ?? []) as $it) { if (!empty($it['imageUrl']) && preg_match('#^https://#', (string)$it['imageUrl'])) { $photo = (string)$it['imageUrl']; break 2; } if (!empty($it['photoDocumentId']) && $tok) { $photo = $base . '/api/public/itineraries/' . $tok . '/photos/' . (int)$it['photoDocumentId'] . '?w=1200'; break 2; } } }
        $desc = $note; if ($desc === '') { $places = [];
            foreach ((array)($b['locations'] ?? []) as $l) { $n = is_array($l) ? (string)($l['name'] ?? $l['title'] ?? '') : (string)$l; $n = self::place($n); if ($n !== '' && !in_array($n, $places, true)) $places[] = $n; }
            if (!$places) foreach ((array)($b['days'] ?? []) as $dy) { $n = trim((string)($dy['title'] ?? '')); if ($n === '') foreach ((array)($dy['items'] ?? []) as $it) if (($it['type'] ?? '') === 'port' || !empty($it['place'])) { $n = trim((string)($it['place'] ?? $it['title'] ?? '')); break; } $n = self::place($n); if ($n !== '' && !in_array($n, $places, true)) $places[] = $n; }
            if ($places) $desc = 'Visiting ' . implode(' · ', array_slice($places, 0, 7)) . (count($places) > 7 ? ' and more' : '') . '.'; }
        $days = count(array_filter((array)($b['days'] ?? []), 'is_array'));
        $photos = $tok ? array_values(array_map(function ($pid) use ($base, $tok) { return $base . '/api/public/itineraries/' . $tok . '/photos/' . (int)$pid . '?w=800'; }, array_filter(array_slice((array)($b['photos'] ?? []), 0, 3), 'is_numeric'))) : []; // 1.11.33: the itinerary's 3 photos
        return ['templateId' => $id, 'title' => (string)$t['title'], 'days' => $days ?: null, 'dates' => $dates, 'description' => $desc, 'photo' => $photo, 'photos' => $photos, 'link' => $tok ? $base . '/itinerary.html#' . $tok : null]; }

    /** "Embarkation in Budapest" / "Budapest, Hungary" → "Budapest" (1.11.28). */
    private static function place(string $n): string { $n = trim((string)preg_replace('/^(dis)?embark(ation)?\s+(in|at|from)\s+/i', '', trim($n))); $n = trim((string)strtok($n, ',')); return preg_match('/^(day\s*\d+|at sea|scenic|sailing|cruising)\b/i', $n) ? '' : $n; }
    /** Hourly: a Next Voyage Ideas email whose send date came with nothing picked waits, and the advisor is reminded once a day. */
    public static function remind(): int { if (!Db::hasColumn('emails', 'plan_key')) return 0; $n = 0;
        foreach (Db::all("SELECT id, trip_id, plan_key, created_by FROM emails WHERE status='draft' AND scheduled_at <= UTC_TIMESTAMP() AND body LIKE ? AND plan_key LIKE 'plan:t%' LIMIT 50", ['%' . ScheduleRules::IDEAS . '%']) as $e) {
            $tk = Db::one('SELECT assigned_to FROM tasks WHERE dedupe_key=?', [mb_substr($e['plan_key'] . ':pick', 0, 190)]); $t = $e['trip_id'] ? Db::one('SELECT owner_id, name FROM trips WHERE id=?', [(int)$e['trip_id']]) : null;
            $uid = (int)(($tk['assigned_to'] ?? 0) ?: ($t['owner_id'] ?? 0) ?: $e['created_by']); if (!$uid) continue;
            Events::notify($uid, 'automation', 'Next Voyage Ideas for ' . ($t['name'] ?? 'a trip') . ' is waiting: pick Library itineraries on the trip so it can go out.', 'trip', $e['trip_id'] ? (int)$e['trip_id'] : null, 'automation', 'nv-remind:' . $e['id'] . ':' . gmdate('Y-m-d')); $n++; }
        return $n; }
}
