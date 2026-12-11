<?php
declare(strict_types=1);
namespace LTI;
/** Inbound email (IMAP), fetched with a minimal hand-rolled client over a plain TLS socket — no PHP imap extension required,
 *  since shared hosting often doesn't have it enabled. Settings: Back office › Email setup › Inbound email, stored in
 *  app_settings (password encrypted via Secret), independent of the outgoing (SMTP) settings.
 *  Matches each message's sender address to a contact and logs it on the emails table (direction='inbound') so it shows
 *  in that contact's and trip's Emails tab, same as outbound mail. Each message is marked \Seen so it is fetched once. */
final class ImapFetcher {
    const KEY = 'imap_settings';
    private static function cfg(): array { $r = Db::one('SELECT setting_value v FROM app_settings WHERE setting_key=?', [self::KEY]); $s = $r ? (json_decode((string)$r['v'], true) ?: []) : [];
        if (($s['enabled'] ?? false) && !empty($s['password'])) $s['password'] = Secret::open((string)$s['password']); return $s; }
    public static function status(): array { $s = self::cfg(); $last = json_decode(self::setting('imap_last_run', 'null'), true);
        return ['enabled' => !empty($s['enabled']), 'host' => $s['host'] ?? '', 'port' => (int)($s['port'] ?? 993), 'encryption' => $s['encryption'] ?? 'ssl', 'username' => $s['username'] ?? '', 'passwordSet' => (json_decode(self::setting(self::KEY, '{}'), true)['password'] ?? '') !== '', 'lastRun' => $last]; }
    private static function setting(string $k, string $def = ''): string { $r = Db::one('SELECT setting_value v FROM app_settings WHERE setting_key=?', [$k]); return $r ? (string)$r['v'] : $def; }
    public static function save(array $d, int $uid): array { if (empty($d['enabled'])) { self::store(['enabled' => false], $uid); return self::status(); }
        $err = []; $host = trim((string)($d['host'] ?? '')); $port = (int)($d['port'] ?? 0); $enc = (string)($d['encryption'] ?? 'ssl'); $user = trim((string)($d['username'] ?? ''));
        if ($host === '' || !preg_match('/^[a-z0-9.-]+$/i', $host)) $err['host'] = 'Enter the mail server name, e.g. mail.yourdomain.com';
        if ($port < 1 || $port > 65535) $err['port'] = 'Enter a port (993 or 143)';
        if (!in_array($enc, ['ssl', 'starttls', 'none'], true)) $err['encryption'] = 'Choose SSL, STARTTLS or none';
        if ($user === '') $err['username'] = 'Enter the mailbox address';
        $old = json_decode(self::setting(self::KEY, '{}'), true) ?: []; $pw = array_key_exists('password', $d) && (string)$d['password'] !== '' ? (string)$d['password'] : null;
        if ($pw === null && ($old['password'] ?? '') === '') $err['password'] = 'Enter the mailbox password';
        if ($err) throw new HttpError(422, Validate::MSG, $err);
        self::store(['enabled' => true, 'host' => mb_strtolower($host), 'port' => $port, 'encryption' => $enc, 'username' => $user, 'password' => $pw !== null ? Secret::seal($pw) : (string)($old['password'] ?? '')], $uid);
        return self::status(); }
    private static function store(array $patch, int $uid): void { $old = json_decode(self::setting(self::KEY, '{}'), true) ?: []; $new = array_merge($old, $patch);
        Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', [self::KEY, json_encode($new), $uid]); }
    /** Connects, logs in, SELECTs INBOX; throws with a plain-English reason on any failure. Returns the open socket. */
    private static function open(array $c) {
        $wrap = $c['encryption'] === 'none' ? 'tcp' : ($c['encryption'] === 'starttls' ? 'tcp' : 'ssl');
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $s = @stream_socket_client("$wrap://{$c['host']}:{$c['port']}", $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) throw new \RuntimeException("Could not reach {$c['host']}:{$c['port']} ($errstr)"); stream_set_timeout($s, 12);
        self::readUntilTagged($s, '*'); $n = 0; $tag = fn() => 'a' . (++$n);
        if ($c['encryption'] === 'starttls') { self::cmd($s, $tag(), 'STARTTLS');
            if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new \RuntimeException('STARTTLS failed'); }
        $lu = str_replace(['\\', '"'], ['\\\\', '\\"'], $c['username']); $lp = str_replace(['\\', '"'], ['\\\\', '\\"'], $c['password']);
        $r = self::cmd($s, $tag(), "LOGIN \"$lu\" \"$lp\""); if (!self::ok($r)) throw new \RuntimeException('The mailbox rejected that username or password');
        $r = self::cmd($s, $tag(), 'SELECT INBOX'); if (!self::ok($r)) throw new \RuntimeException('Could not open the inbox'); return $s; }
    private static function cmd($s, string $tag, string $line): array { fwrite($s, "$tag $line\r\n"); return self::readUntilTagged($s, $tag); }
    private static function readUntilTagged($s, string $tag): array { $lines = []; while (!feof($s)) { $l = fgets($s, 8192); if ($l === false) break; $lines[] = rtrim($l, "\r\n");
            if (preg_match('/^' . preg_quote($tag, '/') . ' (OK|NO|BAD)/i', $l)) break; } return $lines; }
    private static function ok(array $lines): bool { foreach (array_reverse($lines) as $l) if (preg_match('/^a?\d* ?(OK|NO|BAD)/i', $l, $m)) return strtoupper($m[1]) === 'OK'; return false; }
    private static function decodeHeader(string $v): string { $v = @iconv_mime_decode($v, 0, 'UTF-8'); return $v !== false ? $v : $v; }
    private static function decodeBody(string $body, string $cte): string { $cte = strtolower(trim($cte));
        if ($cte === 'quoted-printable') return quoted_printable_decode($body); if ($cte === 'base64') { $d = base64_decode(preg_replace('/\s+/', '', $body), true); return $d !== false ? $d : $body; } return $body; }
    private static function search($s, string $tag, string $criteria): array { $u = [];
        foreach (self::cmd($s, $tag, 'UID SEARCH ' . $criteria) as $l) if (preg_match('/^\* SEARCH(.*)$/i', $l, $m)) $u = array_merge($u, array_values(array_filter(array_map('intval', preg_split('/\s+/', trim($m[1]))))));
        sort($u); return array_values(array_unique($u)); }
    /** The literal that follows "<marker> {N}" in a FETCH response. Lines come back without their CR, so N (counted with CRLF) is adjusted. */
    private static function literal(array $lines, string $marker): string {
        foreach ($lines as $k => $l) { if (!preg_match('/' . $marker . '\s*\{(\d+)\}$/', $l, $m)) continue;
            $need = (int)$m[1]; $out = [];
            for ($i = $k + 1, $n = count($lines); $i < $n && $need > 0; $i++) { $line = $lines[$i]; $len = strlen($line) + 2;
                if ($len > $need) { $out[] = substr($line, 0, max(0, $need)); $need = 0; break; } $out[] = $line; $need -= $len; }
            return implode("\n", $out); }
        return ''; }
    private static function setSetting(string $k, string $v): void { Db::exec("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=VALUES(updated_at)", [$k, $v]); }
    /**
     * Reads new mail from the inbox and keeps only what belongs in LTI (1.11.11):
     *  - planningourcruise.com inquiries (they also become a lead contact + reply task),
     *  - mail from a traveladvisor.pro address,
     *  - replies from known contacts (shown on that contact and trip, not in the Emails tab).
     * Everything else (personal mail, newsletters...) is not read or saved. LTI never marks messages as read or moves them:
     * it remembers the last message it looked at (by UID) instead. Inquiries from the last days are re-checked in case one was missed.
     */
    public static function fetchNew(int $max = 25): array {
        $c = self::cfg(); if (empty($c['enabled']) || empty($c['host']) || empty($c['password'])) return ['skipped' => true];
        $out = ['fetched' => 0, 'matched' => 0, 'inquiries' => 0, 'skipped' => 0, 'error' => null];
        try { $s = self::open($c);
            $uv = ''; foreach (self::cmd($s, 'a7', 'STATUS INBOX (UIDVALIDITY)') as $l) if (preg_match('/UIDVALIDITY\s+(\d+)/i', $l, $m)) $uv = $m[1];
            $lastUid = (int)self::setting('imap_last_uid', '0'); if ($uv !== '' && self::setting('imap_uidvalidity', '') !== $uv) { $lastUid = 0; self::setSetting('imap_uidvalidity', $uv); }
            $new = $lastUid > 0 ? self::search($s, 'a9', 'UID ' . ($lastUid + 1) . ':*') : self::search($s, 'a9', 'SINCE ' . gmdate('d-M-Y', time() - 2 * 86400));
            $new = array_values(array_filter($new, function ($u) use ($lastUid) { return $u > $lastUid; }));
            $since = gmdate('d-M-Y', time() - (self::setting('inq_backfilled', '') === '' ? 60 : 3) * 86400);
            $inq = self::search($s, 'a8', 'SINCE ' . $since . ' OR FROM "formsubmit.co" OR SUBJECT "PlanningOurCruise" SUBJECT "Consultation Request"');
            $newSet = array_flip($new); $uids = array_slice(array_values(array_unique(array_merge($new, $inq))), 0, $max); $maxUid = $lastUid;
            foreach ($uids as $uid) {
                if (isset($newSet[$uid])) $maxUid = max($maxUid, $uid);
                $hdr = self::literal(self::cmd($s, 'h' . $uid, "UID FETCH $uid (BODY.PEEK[HEADER.FIELDS (FROM TO CC SUBJECT MESSAGE-ID)])"), 'BODY\[HEADER\.FIELDS \([A-Z\- ]+\)\]');
                $hdr = preg_replace("/\n[ \t]+/", ' ', $hdr); $from = ''; $subj = ''; $msgId = null; $addr = ''; $to = '';
                if (preg_match_all('/^(?:To|Cc):\s*(.*)$/mi', $hdr, $tm)) $to = implode(' ', $tm[1]);
                if (preg_match('/^From:\s*(.*)$/mi', $hdr, $m)) $from = self::decodeHeader(trim($m[1]));
                if (preg_match('/^Subject:\s*(.*)$/mi', $hdr, $m)) $subj = self::decodeHeader(trim($m[1]));
                if (preg_match('/^Message-ID:\s*(.*)$/mi', $hdr, $m)) $msgId = trim($m[1]);
                if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $from, $m)) $addr = mb_strtolower($m[1]); elseif (preg_match('/[\w.+-]+@[\w.-]+/', $from, $m2)) $addr = mb_strtolower($m2[0]);
                $kind = Inquiries::kind($subj, $from);
                // 1.11.14: only mail from or to a traveladvisor.pro address, planningourcruise inquiries and Viking mail is kept
                $agency = (bool)preg_match('/@(?:[\w-]+\.)*traveladvisor\.pro\b/i', $addr . ' ' . $to);
                $viking = (bool)preg_match('/@(?:[\w-]+\.)*viking(?:cruises|rivercruises)?\.com$/i', $addr);
                if (!$kind && !$agency && !$viking) { $out['skipped']++; continue; }      // not for LTI: left alone, not saved
                $contact = !$kind && $addr !== '' ? Db::one('SELECT id FROM contacts WHERE email=? AND deleted_at IS NULL ORDER BY id LIMIT 1', [$addr]) : null;
                $dup = $msgId ? Db::one('SELECT id, contact_id FROM emails WHERE transport_message_id=?', [$msgId]) : null;
                // same inquiry seen before under a different id: same sender and subject in the last 30 days
                if (!$dup && $kind) $dup = Db::one("SELECT id, contact_id FROM emails WHERE direction='inbound' AND from_addr=? AND subject=? AND created_at > ? ORDER BY id LIMIT 1", [mb_substr($addr ?: $from, 0, 190), mb_substr($subj, 0, 255), gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
                if ($dup && (!$kind || !empty($dup['contact_id']) || ($msgId && Inquiries::seen($msgId)))) continue;   // already in LTI (an inquiry already linked to its contact is never redone)
                $raw = self::literal(self::cmd($s, 'b' . $uid, "UID FETCH $uid (BODY.PEEK[])"), 'BODY\[\]');
                if ($dup) { if ($kind) self::inquiry($raw, $kind, $subj, $msgId, (int)$dup['id'], $c['username'], $addr, $out); continue; }
                $body = Mime::readable($raw);
                $trip = $contact ? Db::one("SELECT id FROM trips WHERE (primary_contact_id=? OR id IN (SELECT trip_id FROM trip_travelers WHERE contact_id=?)) AND status NOT IN ('Cancelled','Archived') AND deleted_at IS NULL ORDER BY start_date IS NULL, start_date LIMIT 1", [$contact['id'], $contact['id']]) : null;
                $eid = Db::insert("INSERT INTO emails (direction, status, to_addr, from_addr, subject, body, contact_id, trip_id, sent_at, accepted_at, transport_message_id, created_at, updated_at, version) VALUES ('inbound','accepted',?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
                    [$c['username'], mb_substr($addr ?: $from, 0, 190), mb_substr($subj, 0, 255), mb_substr($body, 0, 20000), $contact['id'] ?? null, $trip['id'] ?? null, $msgId]);
                if ($contact) { $out['matched']++; Events::activity('contact', (int)$contact['id'], 'email.received', null, 'Email received: ' . mb_substr($subj, 0, 140)); }
                if ($kind) self::inquiry($raw, $kind, $subj, $msgId ?: ('uid:' . $uid . ':' . $subj), (int)$eid, $c['username'], $addr, $out);
                $out['fetched']++; }
            if ($maxUid > $lastUid) self::setSetting('imap_last_uid', (string)$maxUid);
            if (self::setting('inq_backfilled', '') === '') self::setSetting('inq_backfilled', gmdate('c'));
            fwrite($s, "z1 LOGOUT\r\n"); fclose($s);
        } catch (\Throwable $e) { $out['error'] = Jobs::redact($e->getMessage()); }
        self::setSetting('imap_last_run', json_encode(['at' => gmdate('c'), 'fetched' => $out['fetched'], 'matched' => $out['matched'], 'inquiries' => $out['inquiries'], 'skipped' => $out['skipped'], 'error' => $out['error']]));
        return $out; }
    /** Turn a planningourcruise inquiry into a lead contact + reply task. */
    private static function inquiry(string $raw, string $kind, string $subj, string $key, int $emailId, string $mailbox, string $from, array &$out): void {
        try { if (Inquiries::seen($key)) return;
            $r = Inquiries::record(Inquiries::parse($raw, $subj), $kind, $key, $emailId ?: null, $mailbox, $from);
            if (!empty($r['recorded'])) $out['inquiries']++;
        } catch (\Throwable $e) { error_log('[LTI] inquiry: ' . Jobs::redact($e->getMessage())); } }
    /** Called from the Email setup page's "Test connection" button: logs in and reports the inbox's message count, nothing more. */
    public static function test(): array { $c = self::cfg(); if (empty($c['host']) || empty($c['password'])) throw new HttpError(409, 'Save the inbound email settings first');
        try { $s = self::open($c); fwrite($s, "z1 LOGOUT\r\n"); fclose($s); return ['ok' => true, 'message' => 'Connected and opened the inbox successfully.']; }
        catch (\Throwable $e) { return ['ok' => false, 'message' => Jobs::redact($e->getMessage())]; } }
    /** Runs at most once every 5 minutes (checked by the caller via app_settings). */
    public static function tick(): void { $c = self::cfg(); if (empty($c['enabled'])) return;
        $last = json_decode(self::setting('imap_last_run', 'null'), true); if ($last && isset($last['at']) && strtotime($last['at']) > time() - 290) return;
        try { self::fetchNew(); } catch (\Throwable $e) { error_log('[LTI] IMAP fetch: ' . Jobs::redact($e->getMessage())); } }
}
