<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Audit, Db, Events, Http, HttpError, Phone, Secret};

/**
 * Quo (formerly OpenPhone) and Travel Insured International.
 * Secrets are sealed with Secret (never returned to the browser). Settings live in app_settings as JSON.
 */
final class IntegrationController {
    const QUO = 'integration_quo';
    const TI = 'integration_travelinsured';

    private static function load(string $key): array { $r = Db::one('SELECT setting_value v, updated_at FROM app_settings WHERE setting_key=?', [$key]); $j = $r ? (json_decode((string)$r['v'], true) ?: []) : []; $j['_updatedAt'] = $r['updated_at'] ?? null; return $j; }
    private static function save(string $key, array $v, int $uid): void { unset($v['_updatedAt']);
        Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=UTC_TIMESTAMP()', [$key, json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $uid]); }
    private static function open(?string $sealed): string { if (!$sealed) return ''; try { return Secret::open($sealed); } catch (\Throwable $e) { return ''; } }
    private static function appUrl(): string { return rtrim((string)($GLOBALS['LTI_CFG']['app_url'] ?? ''), '/'); }

    /* ---------------- Quo ---------------- */
    private static function quoOut(array $q): array {
        if (empty($q['webhookToken'])) $q['webhookToken'] = '';
        return ['configured' => !empty($q['apiKey']), 'apiKeySaved' => !empty($q['apiKey']), 'signingSecretSaved' => !empty($q['signingSecret']),
            'webhookUrl' => $q['webhookToken'] ? self::appUrl() . '/api/integrations/quo/webhook?k=' . $q['webhookToken'] : null,
            'notifyMissed' => !isset($q['notifyMissed']) || !empty($q['notifyMissed']), 'lastEventAt' => $q['lastEventAt'] ?? null, 'lastEventType' => $q['lastEventType'] ?? null,
            'lastTest' => $q['lastTest'] ?? null, 'updatedAt' => $q['_updatedAt'] ?? null];
    }
    public static function quo(): array { Auth::require('staff.manage'); return self::quoOut(self::load(self::QUO)); }
    public static function updateQuo(): array { $u = Auth::require('staff.manage'); $d = Http::body(); $q = self::load(self::QUO);
        if (isset($d['apiKey']) && trim((string)$d['apiKey']) !== '') { $k = trim((string)$d['apiKey']); if (mb_strlen($k) > 200) throw new HttpError(422, 'Please check the highlighted fields', ['apiKey' => 'Too long']); $q['apiKey'] = Secret::seal($k); }
        if (isset($d['signingSecret']) && trim((string)$d['signingSecret']) !== '') { $q['signingSecret'] = Secret::seal(trim((string)$d['signingSecret'])); }
        if (!empty($d['clearSigningSecret'])) unset($q['signingSecret']);
        if (array_key_exists('notifyMissed', $d)) $q['notifyMissed'] = !empty($d['notifyMissed']);
        if (empty($q['webhookToken']) || !empty($d['newWebhookUrl'])) $q['webhookToken'] = bin2hex(random_bytes(20));
        self::save(self::QUO, $q, (int)$u['id']); Audit::log((int)$u['id'], 'integration.quo.updated', 'setting', null);
        return self::quoOut(self::load(self::QUO));
    }
    public static function testQuo(): array { $u = Auth::require('staff.manage'); $q = self::load(self::QUO); $key = self::open($q['apiKey'] ?? null);
        if ($key === '') throw new HttpError(422, 'Save the Quo API key first');
        [$code, $body] = self::http('GET', 'https://api.openphone.com/v1/phone-numbers', ['Authorization: ' . $key], null);
        $ok = $code === 200; $j = json_decode($body, true); $nums = $ok ? array_map(function ($n) { return ($n['name'] ?? '') . ' ' . ($n['formattedNumber'] ?? $n['number'] ?? ''); }, array_slice($j['data'] ?? [], 0, 5)) : [];
        $q['lastTest'] = ['ok' => $ok, 'at' => gmdate('Y-m-d H:i') . ' UTC', 'message' => $ok ? ('Connected. Numbers: ' . (implode(', ', array_map('trim', $nums)) ?: 'none')) : ('Quo answered ' . $code . ': ' . mb_substr(self::errText($j, $body), 0, 160))];
        self::save(self::QUO, $q, (int)$u['id']); return ['ok' => $ok, 'message' => $q['lastTest']['message']];
    }
    /** Verify Quo's signature. Newer webhooks: Standard Webhooks (webhook-id/timestamp/signature). Legacy: openphone-signature "hmac;1;ts;sig". */
    public static function verifyQuo(string $raw, array $h, string $secret): bool {
        $key = $secret; if (strpos($key, 'whsec_') === 0) $key = substr($key, 6); $bin = base64_decode($key, true); if ($bin === false) $bin = $key;
        $id = $h['webhook-id'] ?? ''; $ts = $h['webhook-timestamp'] ?? ''; $sig = $h['webhook-signature'] ?? '';
        if ($id !== '' && $ts !== '' && $sig !== '') { if (abs(time() - (int)$ts) > 600) return false;
            $calc = base64_encode(hash_hmac('sha256', $id . '.' . $ts . '.' . $raw, $bin, true));
            foreach (preg_split('/\s+/', trim($sig)) as $part) { $p = explode(',', $part, 2); if (count($p) === 2 && hash_equals($calc, $p[1])) return true; } return false; }
        $op = $h['openphone-signature'] ?? '';
        if ($op !== '') { $f = explode(';', $op); if (count($f) < 4) return false; [$scheme, $ver, $t, $s] = $f;
            $j = json_decode($raw, true); $compact = $j === null ? $raw : json_encode($j, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            foreach ([$raw, $compact] as $body) { if (hash_equals(base64_encode(hash_hmac('sha256', $t . '.' . $body, $bin, true)), $s)) return true; } return false; }
        return false;
    }
    /** Public webhook from Quo. URL carries a random token; the signature is checked too when a signing secret is saved. */
    public static function quoWebhook(): array {
        $q = self::load(self::QUO); $tok = (string)($_GET['k'] ?? '');
        if (empty($q['webhookToken']) || !hash_equals((string)$q['webhookToken'], $tok)) throw new HttpError(404, 'Not found');
        $raw = (string)file_get_contents('php://input'); if (strlen($raw) > 1048576) throw new HttpError(413, 'Too large');
        $h = []; foreach ($_SERVER as $k => $v) if (strpos($k, 'HTTP_') === 0) $h[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
        $sec = self::open($q['signingSecret'] ?? null);
        if ($sec !== '' && !self::verifyQuo($raw, $h, $sec)) throw new HttpError(401, 'Bad signature');
        $j = json_decode($raw, true); if (!is_array($j)) throw new HttpError(400, 'Invalid JSON');
        $res = self::handleQuoEvent($j, $q);
        $q['lastEventAt'] = gmdate('Y-m-d H:i:s') . ' UTC'; $q['lastEventType'] = $res['type'];
        self::save(self::QUO, $q, 0);
        return ['ok' => true] + $res;
    }
    /** Turn a Quo call event into a Call history row (one row per Quo call id). Exposed for tests. */
    public static function handleQuoEvent(array $j, array $q = []): array {
        $type = (string)($j['type'] ?? ($j['object']['type'] ?? '')); $data = $j['data'] ?? ($j['object']['data'] ?? []);
        $c = $data['object'] ?? ($data['resource'] ?? ($data['call'] ?? $data)); if (!is_array($c)) $c = [];
        if (strpos($type, 'call.') !== 0) return ['type' => $type, 'handled' => false];
        $callId = (string)($c['id'] ?? ($c['callId'] ?? '')); if ($callId === '') return ['type' => $type, 'handled' => false];
        $inbound = in_array(strtolower((string)($c['direction'] ?? 'incoming')), ['incoming', 'inbound'], true);
        $other = (string)($inbound ? ($c['from'] ?? '') : (is_array($c['to'] ?? null) ? ($c['to'][0] ?? '') : ($c['to'] ?? '')));
        if (is_array($other)) $other = (string)($other['phoneNumber'] ?? '');
        $n = $other !== '' ? Phone::normalize($other) : ['e164' => null, 'display' => $other];
        $contactId = null; if ($n['e164']) { $m = Db::one('SELECT cp.contact_id FROM contact_phones cp JOIN contacts k ON k.id=cp.contact_id AND k.deleted_at IS NULL WHERE cp.phone_e164=? ORDER BY cp.is_preferred DESC LIMIT 1', [$n['e164']]); $contactId = $m ? (int)$m['contact_id'] : null; }
        $dur = isset($c['duration']) ? (int)$c['duration'] : null; $answered = !empty($c['answeredAt']) || ($dur !== null && $dur > 0 && ($c['status'] ?? '') === 'completed');
        $hasVm = !empty($c['voicemail']) || $type === 'call.voicemail.completed';
        $status = $type === 'call.ringing' ? 'attempted' : ($hasVm ? ($inbound ? 'missed' : 'voicemail_left') : ($answered ? 'connected' : ($inbound ? 'missed' : 'no_answer')));
        $started = self::ts($c['createdAt'] ?? null) ?: gmdate('Y-m-d H:i:s'); $ended = self::ts($c['completedAt'] ?? null);
        $peid = 'quo:' . $callId; $cur = Db::one('SELECT id, status, contact_id FROM calls WHERE provider_event_id=?', [$peid]);
        $notes = [];
        if ($hasVm) { $vm = $c['voicemail'] ?? []; $notes[] = 'Voicemail' . (!empty($vm['transcript']) ? ': ' . mb_substr((string)$vm['transcript'], 0, 1500) : ' left') . (!empty($vm['url']) ? ' (' . $vm['url'] . ')' : ''); }
        if ($type === 'call.summary.completed' && !empty($c['summary'])) $notes[] = 'Quo summary: ' . mb_substr(is_array($c['summary']) ? implode(' ', $c['summary']) : (string)$c['summary'], 0, 2000);
        if ($type === 'call.recording.completed' && !empty($c['media'][0]['url'])) $notes[] = 'Recording: ' . $c['media'][0]['url'];
        if (!$cur) {
            $id = Db::insert("INSERT INTO calls (mode, source, verification, direction, status, phone, phone_e164, contact_id, staff_id, started_at, ended_at, duration_seconds, duration_source, provider_event_id, created_at, updated_at) VALUES ('phone_handoff','provider_verified','verified',?,?,?,?,?,NULL,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())",
                [$inbound ? 'inbound' : 'outbound', $status, mb_substr($n['display'] ?? $other, 0, 40), $n['e164'], $contactId, $started, $ended, $dur, $dur !== null ? 'measured' : 'unknown', $peid]);
            Db::exec('INSERT INTO call_events (call_id, user_id, event, before_json, after_json, created_at) VALUES (?,NULL,?,NULL,NULL,UTC_TIMESTAMP())', [$id, 'quo.' . $type]);
        } else { $id = (int)$cur['id'];
            if ($type !== 'call.ringing' && !in_array($type, ['call.summary.completed', 'call.transcript.completed', 'call.recording.completed'], true)) Db::exec('UPDATE calls SET status=?, ended_at=COALESCE(?, ended_at), duration_seconds=COALESCE(?, duration_seconds), duration_source=IF(? IS NULL, duration_source, \'measured\'), contact_id=COALESCE(contact_id, ?), updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$status, $ended, $dur, $dur, $contactId, $id]);
            Db::exec('INSERT INTO call_events (call_id, user_id, event, before_json, after_json, created_at) VALUES (?,NULL,?,NULL,NULL,UTC_TIMESTAMP())', [$id, 'quo.' . $type]); }
        foreach ($notes as $nt) Db::exec('INSERT INTO call_notes (call_id, user_id, body, created_at) VALUES (?,NULL,?,UTC_TIMESTAMP())', [$id, $nt]);
        $cid = $contactId ?: ($cur['contact_id'] ?? null);
        $who = $cid ? (string)(Db::one("SELECT TRIM(CONCAT(first_name,' ',COALESCE(last_name,''))) n FROM contacts WHERE id=?", [$cid])['n'] ?? '') : ($n['display'] ?? $other);
        if ($cid && in_array($type, ['call.completed', 'call.missed'], true)) Events::activity('contact', (int)$cid, 'call.logged', null, ($inbound ? 'Incoming' : 'Outgoing') . ' call (Quo) · ' . $status, ['callId' => $id]);
        if ($inbound && in_array($status, ['missed'], true) && in_array($type, ['call.completed', 'call.missed', 'call.voicemail.completed'], true) && (!isset($q['notifyMissed']) || !empty($q['notifyMissed'])))
            foreach (Db::all("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.code IN ('owner','admin')") as $x)
                Events::notify((int)$x['id'], 'call', 'Missed call from ' . ($who ?: 'unknown number') . ($hasVm ? ' (voicemail)' : ''), 'call', $id, 'quo', 'quo-missed:' . $callId . ':' . $x['id']);
        if ($inbound && $type === 'call.ringing')
            foreach (Db::all("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.code IN ('owner','admin')") as $x)
                Events::notify((int)$x['id'], 'call', 'Incoming call from ' . ($who ?: 'unknown number'), 'call', $id, 'quo', 'quo-ring:' . $callId . ':' . $x['id']);
        return ['type' => $type, 'handled' => true, 'callId' => $id, 'status' => $status];
    }
    /* ---------------- Phone.com ---------------- */
    const PCOM = 'integration_phonecom';
    private static function pcomOut(array $p): array {
        return ['configured' => !empty($p['token']) && !empty($p['voipId']), 'tokenSaved' => !empty($p['token']), 'voipId' => (string)($p['voipId'] ?? ''), 'extension' => (string)($p['extension'] ?? ''),
            'notifyMissed' => !isset($p['notifyMissed']) || !empty($p['notifyMissed']), 'autoSync' => !isset($p['autoSync']) || !empty($p['autoSync']),
            'lastSyncAt' => $p['lastSyncAt'] ?? null, 'lastSyncCount' => $p['lastSyncCount'] ?? null, 'lastError' => $p['lastError'] ?? null,
            'lastTest' => $p['lastTest'] ?? null, 'updatedAt' => $p['_updatedAt'] ?? null, 'webUrl' => 'https://my.phone.com/', 'staffExt' => (object)($p['staffExt'] ?? [])];
    }
    public static function phonecom(): array { Auth::require('staff.manage'); return self::pcomOut(self::load(self::PCOM)); }
    public static function updatePhonecom(): array { $u = Auth::require('staff.manage'); $d = Http::body(); $p = self::load(self::PCOM); $err = [];
        if (array_key_exists('voipId', $d)) { $v = trim((string)$d['voipId']); if ($v !== '' && !preg_match('/^\d{1,12}$/', $v)) $err['voipId'] = 'Numbers only'; else $p['voipId'] = $v; }
        if (array_key_exists('extension', $d)) { $v = trim((string)$d['extension']); if ($v !== '' && !preg_match('/^\d{1,12}$/', $v)) $err['extension'] = 'Numbers only (or leave blank for all)'; else $p['extension'] = $v; }
        if (isset($d['token']) && trim((string)$d['token']) !== '') { $k = preg_replace('/^Bearer\s+/i', '', trim((string)$d['token'])); if (mb_strlen($k) > 600) $err['token'] = 'Too long'; else $p['token'] = Secret::seal($k); }
        if (!empty($d['clearToken'])) unset($p['token']);
        // 1.11.38: which Phone.com extension (ID) rings for each staff member when they click a number
        if (isset($d['staffExt']) && is_array($d['staffExt'])) { $m = []; foreach ($d['staffExt'] as $uid => $ext) { $ext = trim((string)$ext); if ($ext === '') continue; if (!ctype_digit((string)$uid) || !preg_match('/^\d{1,12}$/', $ext)) { $err['staffExt'] = 'Extension IDs are numbers only'; continue; } $m[(string)(int)$uid] = $ext; } $p['staffExt'] = $m; }
        if (array_key_exists('notifyMissed', $d)) $p['notifyMissed'] = !empty($d['notifyMissed']);
        if (array_key_exists('autoSync', $d)) $p['autoSync'] = !empty($d['autoSync']);
        if ($err) throw new HttpError(422, 'Please check the highlighted fields', $err);
        self::save(self::PCOM, $p, (int)$u['id']); Audit::log((int)$u['id'], 'integration.phonecom.updated', 'setting', null);
        return self::pcomOut(self::load(self::PCOM));
    }
    private static function pcomGet(array $p, string $path, array $q): array { $tok = self::open($p['token'] ?? null);
        if ($tok === '' || empty($p['voipId'])) throw new HttpError(422, 'Save the Phone.com account (VoIP) ID and API token first');
        $url = 'https://api.phone.com/v4/accounts/' . rawurlencode((string)$p['voipId']) . $path . ($q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '');
        [$code, $body] = self::http('GET', $url, ['Authorization: Bearer ' . $tok, 'Accept: application/json'], null);
        return [$code, $body, json_decode($body, true)];
    }
    /** 1.11.38: GET /integrations/phonecom/extensions: the account's extensions (ID, number, name) for the staff list. */
    public static function phonecomExtensions(): array { Auth::require('staff.manage'); $p = self::load(self::PCOM); [$code, $body, $j] = self::pcomGet($p, '/extensions', ['limit' => 200]);
        if ($code !== 200) throw new HttpError(422, 'Phone.com answered ' . $code . ': ' . mb_substr(self::errText(is_array($j) ? $j : null, $body), 0, 160));
        $items = self::pcomExtList($p); $auto = self::autoMatch($p, $items);
        return ['items' => array_map(function ($x) { unset($x['emails']); return $x; }, $items), 'auto' => (object)$auto]; }
    /** The account's extensions with any email addresses found in each record (for matching staff). */
    private static function pcomExtList(array $p): array { [$code, $body, $j] = self::pcomGet($p, '/extensions', ['limit' => 200, 'full_list' => 'true']);
        if ($code !== 200) throw new HttpError(422, 'Phone.com answered ' . $code . ': ' . mb_substr(self::errText(is_array($j) ? $j : null, $body), 0, 160));
        $items = array_map(function ($x) { $em = []; array_walk_recursive($x, function ($v) use (&$em) { if (is_string($v) && filter_var($v, FILTER_VALIDATE_EMAIL)) $em[] = mb_strtolower($v); });
            return ['id' => (string)($x['id'] ?? ''), 'number' => (string)($x['extension'] ?? ''), 'name' => (string)($x['name'] ?? ''), 'emails' => array_values(array_unique($em))]; }, (array)($j['items'] ?? []));
        usort($items, function ($a, $b) { return (int)$a['number'] <=> (int)$b['number']; }); return $items; }
    /** 1.11.38: staff → extension, worked out automatically: the email on the extension, then the full name, then a first name only one extension uses.
     *  An owner's choice under Staff extensions always wins. */
    private static function autoMatch(array $p, array $items): array { $out = []; $norm = function ($s) { return trim(preg_replace('/[^a-z0-9 ]+/', ' ', mb_strtolower((string)$s))); };
        foreach (Db::all("SELECT id, full_name, email FROM users WHERE is_active=1") as $u) { $em = mb_strtolower((string)$u['email']); $fn = $norm($u['full_name']); $first = explode(' ', $fn)[0] ?? ''; $hit = null;
            foreach ($items as $x) if ($em !== '' && in_array($em, $x['emails'], true)) { $hit = $x['id']; break; }
            if (!$hit && $fn !== '') foreach ($items as $x) { $xn = $norm($x['name']); if ($xn !== '' && ($xn === $fn || strpos($xn, $fn) !== false || ($fn !== '' && strpos($fn, $xn) !== false && strlen($xn) > 3))) { $hit = $x['id']; break; } }
            if (!$hit && strlen($first) > 2) { $c = array_values(array_filter($items, function ($x) use ($norm, $first) { return in_array($first, explode(' ', $norm($x['name'])), true); })); if (count($c) === 1) $hit = $c[0]['id']; }
            if ($hit) $out[(string)(int)$u['id']] = $hit; }
        return $out; }
    /** 1.11.38: POST /calls/dial {number}: Phone.com rings the staff member's own extension first, then calls the client. */
    public static function dial(): array { $u = Auth::require('contacts.view'); $p = self::load(self::PCOM); $d = Http::body();
        $ext = (string)(($p['staffExt'] ?? [])[(string)(int)$u['id']] ?? '');
        if ($ext === '') { // worked out automatically from Phone.com (email or name on the extension), remembered for next time
            try { $auto = self::autoMatch($p, self::pcomExtList($p)); $ext = (string)($auto[(string)(int)$u['id']] ?? ''); if ($ext !== '') { $p['staffExt'] = ($p['staffExt'] ?? []) + [(string)(int)$u['id'] => $ext]; self::save(self::PCOM, $p, (int)$u['id']); } } catch (\Throwable $x) { }
        }
        if ($ext === '') throw new HttpError(409, 'No Phone.com extension is set for you yet: LTI could not match your name or email to an extension. An owner can pick it under your initials › Integrations › Phone.com › Staff extensions.');
        // same rules as the Phone panel: the country picked there (or the agency default) decides how a number without + is read
        $n = Phone::normalize((string)($d['number'] ?? ''), isset($d['country']) ? (string)$d['country'] : null);
        if (!empty($n['error']) || empty($n['e164'])) throw new HttpError(422, 'Check the number: ' . ($n['error'] ?: 'it does not look like a phone number') . '. For a number outside the US/Canada, pick its country or type it with + and the country code.');
        $num = (string)$n['e164'];
        $tok = self::open($p['token'] ?? null); if ($tok === '' || empty($p['voipId'])) throw new HttpError(422, 'Phone.com is not connected yet');
        $url = 'https://api.phone.com/v4/accounts/' . rawurlencode((string)$p['voipId']) . '/extensions/' . rawurlencode($ext) . '/calls';
        [$code, $body] = self::http('POST', $url, ['Authorization: Bearer ' . $tok, 'Accept: application/json', 'Content-Type: application/json'], json_encode(['caller_extension' => (int)$ext, 'callee_phone_number' => $num]));
        $j = json_decode($body, true); $ok = $code >= 200 && $code < 300;
        Audit::log((int)$u['id'], 'call.dial', 'contact', isset($d['contactId']) ? (int)$d['contactId'] : null, ['number' => $num, 'ext' => $ext, 'code' => $code]);
        if (!$ok) throw new HttpError(422, 'Phone.com could not place the call (' . $code . '): ' . mb_substr(self::errText(is_array($j) ? $j : null, $body), 0, 200));
        return ['ok' => true, 'number' => $num, 'extension' => $ext, 'message' => 'Phone.com is ringing your phone. Answer it and you will be connected to ' . $num . '.']; }
    public static function testPhonecom(): array { $u = Auth::require('staff.manage'); $p = self::load(self::PCOM);
        [$code, $body, $j] = self::pcomGet($p, '/call-logs', ['limit' => 1]); $ok = $code === 200;
        $msg = $ok ? ('Connected. ' . (isset($j['total']) ? (int)$j['total'] . ' calls in the log.' : 'Call log reachable.')) : ($code === 401 || $code === 403 ? 'Phone.com refused the token (' . $code . '). Ask the Phone.com account admin for an API token with call-log access.' : 'Phone.com answered ' . $code . ': ' . mb_substr(self::errText(is_array($j) ? $j : null, $body), 0, 160));
        $p['lastTest'] = ['ok' => $ok, 'at' => gmdate('Y-m-d H:i') . ' UTC', 'message' => $msg]; self::save(self::PCOM, $p, (int)$u['id']);
        return ['ok' => $ok, 'message' => $msg];
    }
    public static function syncPhonecomNow(): array { $u = Auth::require('staff.manage'); $r = self::syncPhonecom(true); return $r + self::pcomOut(self::load(self::PCOM)); }
    /** Called by the scheduler every ~5 minutes; pulls new call-log rows and records them like Quo calls. */
    public static function phonecomTick(): void { $p = self::load(self::PCOM); if (empty($p['token']) || empty($p['voipId']) || (isset($p['autoSync']) && empty($p['autoSync']))) return;
        $last = isset($p['lastSyncAt']) ? strtotime((string)$p['lastSyncAt']) : 0; if ($last && time() - $last < 290) return;
        try { self::syncPhonecom(false); } catch (\Throwable $e) { error_log('[LTI] phone.com sync: ' . $e->getMessage()); } }
    /** Pick the first present field from a list of candidate names (Phone.com does not document every field name). */
    private static function pick(array $a, array $keys) { foreach ($keys as $k) { if (isset($a[$k]) && $a[$k] !== '' && $a[$k] !== null) return $a[$k]; } return null; }
    public static function syncPhonecom(bool $manual): array { $p = self::load(self::PCOM);
        $since = isset($p['cursor']) ? (int)$p['cursor'] : time() - 7 * 86400; $added = 0; $seen = 0; $maxT = $since; $offset = 0; $err = null;
        for ($page = 0; $page < 10; $page++) {
            $q = ['limit' => 100, 'offset' => $offset, 'filters[start_time]' => 'gt:' . $since, 'sort[start_time]' => 'asc'];
            if (!empty($p['extension'])) $q['filters[extension]'] = (string)$p['extension'];
            [$code, $body, $j] = self::pcomGet($p, '/call-logs', $q);
            if ($code !== 200) { $err = 'Phone.com answered ' . $code . ': ' . mb_substr(self::errText(is_array($j) ? $j : null, $body), 0, 160); break; }
            $items = is_array($j) ? ($j['items'] ?? ($j['data'] ?? (isset($j[0]) ? $j : []))) : [];
            foreach ($items as $c) { if (!is_array($c)) continue; $seen++; $r = self::handlePhonecomCall($c, $p); if ($r['added'] ?? false) $added++; if (!empty($r['t']) && $r['t'] > $maxT) $maxT = $r['t']; }
            if (count($items) < 100) break; $offset += 100;
        }
        $p = self::load(self::PCOM); $p['lastSyncAt'] = gmdate('Y-m-d H:i:s'); $p['lastSyncCount'] = $added; $p['lastError'] = $err; if (!$err) $p['cursor'] = max($since, $maxT - 60);
        self::save(self::PCOM, $p, 0);
        if ($manual && $err) throw new HttpError(422, $err);
        return ['ok' => !$err, 'added' => $added, 'seen' => $seen, 'message' => $err ?: ($added . ' new call' . ($added === 1 ? '' : 's') . ' recorded (' . $seen . ' checked)')];
    }
    public static function handlePhonecomCall(array $c, array $p = []): array {
        $id = (string)(self::pick($c, ['id', 'uuid', 'call_id']) ?? ''); if ($id === '') return ['added' => false];
        $dirRaw = strtolower((string)(self::pick($c, ['direction', 'call_direction']) ?? 'in')); $inbound = !in_array($dirRaw, ['out', 'outbound', 'outgoing'], true);
        $caller = self::pick($c, ['caller_id', 'caller', 'from', 'caller_number']); $called = self::pick($c, ['called_number', 'called', 'to', 'dialed_number']);
        if (is_array($caller)) $caller = self::pick($caller, ['number', 'phone_number', 'e164']) ?? ''; if (is_array($called)) $called = self::pick($called, ['number', 'phone_number', 'e164']) ?? '';
        $other = (string)($inbound ? $caller : $called); $n = $other !== '' ? Phone::normalize($other) : ['e164' => null, 'display' => $other];
        $st = self::pick($c, ['start_time', 'created_at', 'start', 'started_at']); $t = is_numeric($st) ? (int)$st : ($st ? (int)strtotime((string)$st) : 0);
        $started = $t ? gmdate('Y-m-d H:i:s', $t) : gmdate('Y-m-d H:i:s');
        $dur = self::pick($c, ['call_duration', 'duration', 'billed_duration', 'talk_time']); $dur = $dur !== null && is_numeric($dur) ? (int)$dur : null;
        $fa = strtolower((string)(self::pick($c, ['final_action', 'result', 'status', 'disposition']) ?? ''));
        $vm = strpos($fa, 'voicemail') !== false || strpos($fa, 'vm') === 0; $missedWord = preg_match('/miss|no.?answer|abandon|busy|fail|hang/', $fa);
        $answered = !$vm && !$missedWord && ($dur ?? 0) > 0;
        $status = $vm ? ($inbound ? 'missed' : 'voicemail_left') : ($answered ? 'connected' : ($inbound ? 'missed' : 'no_answer'));
        $peid = 'phonecom:' . $id; if (Db::one('SELECT id FROM calls WHERE provider_event_id=?', [$peid])) return ['added' => false, 't' => $t];
        $contactId = null; if ($n['e164']) { $m = Db::one('SELECT cp.contact_id FROM contact_phones cp JOIN contacts k ON k.id=cp.contact_id AND k.deleted_at IS NULL WHERE cp.phone_e164=? ORDER BY cp.is_preferred DESC LIMIT 1', [$n['e164']]); $contactId = $m ? (int)$m['contact_id'] : null; }
        $ended = $t && $dur !== null ? gmdate('Y-m-d H:i:s', $t + $dur) : null;
        $cid = Db::insert("INSERT INTO calls (mode, source, verification, direction, status, phone, phone_e164, contact_id, staff_id, started_at, ended_at, duration_seconds, duration_source, provider_event_id, created_at, updated_at) VALUES ('phone_handoff','provider_verified','verified',?,?,?,?,?,NULL,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())",
            [$inbound ? 'inbound' : 'outbound', $status, mb_substr((string)($n['display'] ?: $other), 0, 40), $n['e164'], $contactId, $started, $ended, $dur, $dur !== null ? 'measured' : 'unknown', $peid]);
        Db::exec('INSERT INTO call_events (call_id, user_id, event, before_json, after_json, created_at) VALUES (?,NULL,?,NULL,NULL,UTC_TIMESTAMP())', [$cid, 'phonecom.call-log']);
        if ($vm) Db::exec('INSERT INTO call_notes (call_id, user_id, body, created_at) VALUES (?,NULL,?,UTC_TIMESTAMP())', [$cid, 'Voicemail left (listen in Phone.com)']);
        $who = $contactId ? (string)(Db::one("SELECT TRIM(CONCAT(first_name,' ',COALESCE(last_name,''))) n FROM contacts WHERE id=?", [$contactId])['n'] ?? '') : ($n['display'] ?: $other);
        if ($contactId) Events::activity('contact', $contactId, 'call.logged', null, ($inbound ? 'Incoming' : 'Outgoing') . ' call (Phone.com) · ' . $status, ['callId' => $cid]);
        if ($inbound && $status === 'missed' && (!isset($p['notifyMissed']) || !empty($p['notifyMissed'])) && $t > time() - 2 * 86400)
            foreach (Db::all("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.code IN ('owner','admin')") as $x)
                Events::notify((int)$x['id'], 'call', 'Missed call from ' . ($who ?: 'unknown number') . ($vm ? ' (voicemail)' : ''), 'call', $cid, 'phonecom', 'pcom-missed:' . $id . ':' . $x['id']);
        return ['added' => true, 't' => $t, 'callId' => $cid, 'status' => $status];
    }
    private static function ts($v): ?string { if (!$v) return null; $t = strtotime((string)$v); return $t ? gmdate('Y-m-d H:i:s', $t) : null; }

    /* ---------------- Travel Insured ---------------- */
    private static function tiOut(array $t): array {
        return ['configured' => !empty($t['accessKey']) && !empty($t['apiToken']) && !empty($t['endpoint']) && !empty($t['agencyNumber']),
            'endpoint' => $t['endpoint'] ?? '', 'agencyNumber' => $t['agencyNumber'] ?? '', 'agentId' => $t['agentId'] ?? '',
            'accessKeySaved' => !empty($t['accessKey']), 'apiTokenSaved' => !empty($t['apiToken']), 'lastTest' => $t['lastTest'] ?? null, 'updatedAt' => $t['_updatedAt'] ?? null];
    }
    public static function travelInsured(): array { Auth::require('staff.manage'); return self::tiOut(self::load(self::TI)); }
    public static function updateTravelInsured(): array { $u = Auth::require('staff.manage'); $d = Http::body(); $t = self::load(self::TI); $err = [];
        if (array_key_exists('endpoint', $d)) { $e = trim((string)$d['endpoint']); if ($e !== '' && (!preg_match('#^https://[a-z0-9.\-]+(/[^\s]*)?$#i', $e) || !preg_match('#travelinsured\.com#i', $e))) $err['endpoint'] = 'Use the https:// GraphQL address Travel Insured gave you (…travelinsured.com…)'; else $t['endpoint'] = $e; }
        foreach (['agencyNumber' => 40, 'agentId' => 40] as $k => $max) if (array_key_exists($k, $d)) { $v = trim((string)$d[$k]); if (mb_strlen($v) > $max) $err[$k] = 'Too long'; else $t[$k] = $v; }
        foreach (['accessKey', 'apiToken'] as $k) if (isset($d[$k]) && trim((string)$d[$k]) !== '') $t[$k] = Secret::seal(trim((string)$d[$k]));
        if ($err) throw new HttpError(422, 'Please check the highlighted fields', $err);
        self::save(self::TI, $t, (int)$u['id']); Audit::log((int)$u['id'], 'integration.travelinsured.updated', 'setting', null);
        return self::tiOut(self::load(self::TI));
    }
    private static function tiCall(array $t, string $query, array $vars): array {
        $tok = self::open($t['apiToken'] ?? null); $key = self::open($t['accessKey'] ?? null);
        if ($tok === '' || $key === '' || empty($t['endpoint'])) throw new HttpError(422, 'Travel Insured is not connected yet (Profile settings › Integrations)');
        [$code, $body] = self::http('POST', (string)$t['endpoint'], ['Authorization: ApiKey ' . $tok, 'x-api-key: ' . $key, 'Content-Type: application/json'], json_encode(['query' => $query, 'variables' => (object)$vars]));
        $j = json_decode($body, true); return [$code, is_array($j) ? $j : ['raw' => mb_substr($body, 0, 400)]];
    }
    public static function testTravelInsured(): array { $u = Auth::require('staff.manage'); $t = self::load(self::TI);
        [$code, $j] = self::tiCall($t, 'query PurchaseOptions { purchaseOptions { marketingChannels { marketingChannelId marketingChannelName } } }', []);
        $ok = $code === 200 && empty($j['errors']);
        $t['lastTest'] = ['ok' => $ok, 'at' => gmdate('Y-m-d H:i') . ' UTC', 'message' => $ok ? 'Connected to Travel Insured' : ('Travel Insured answered ' . $code . ': ' . mb_substr(self::errText($j, ''), 0, 200))];
        self::save(self::TI, $t, (int)$u['id']); return ['ok' => $ok, 'message' => $t['lastTest']['message']];
    }
    /** What a quote would be built from: the trip, its travelers and the guest information form fields (birth date, state). */
    public static function quoteInput(array $pa): array { $u = Auth::require('trips.view'); $trip = TripController::findRow($u, (int)$pa['id']);
        $rows = Db::all("SELECT k.id, k.first_name, k.last_name, k.birthday, k.state, k.country FROM trip_travelers tt JOIN contacts k ON k.id=tt.contact_id WHERE tt.trip_id=? AND k.deleted_at IS NULL ORDER BY tt.permission='primary' DESC, k.id", [(int)$trip['id']]);
        if (!$rows && !empty($trip['primary_contact_id'])) $rows = Db::all('SELECT id, first_name, last_name, birthday, state, country FROM contacts WHERE id=?', [(int)$trip['primary_contact_id']]);
        $tv = array_map(function ($r) { return ['contactId' => (int)$r['id'], 'firstName' => $r['first_name'], 'lastName' => (string)$r['last_name'], 'dateOfBirth' => $r['birthday'], 'state' => $r['state'], 'country' => $r['country'] ?: 'US', 'missing' => array_values(array_filter([$r['birthday'] ? null : 'date of birth', $r['state'] ? null : 'state']))]; }, $rows);
        $cost = Db::one("SELECT COALESCE(SUM(amount),0) c FROM bookings WHERE trip_id=? AND status<>'cancelled'", [(int)$trip['id']]);
        return ['tripId' => (int)$trip['id'], 'departureDate' => $trip['start_date'], 'returnDate' => $trip['end_date'], 'destination' => $trip['destination'] ?? '', 'travelers' => $tv,
            'tripCostTotal' => $cost ? round((float)$cost['c'], 2) : 0, 'connected' => self::tiOut(self::load(self::TI))['configured']];
    }
    /** Ask Travel Insured for a single-trip quote. Field names follow Travel Insured's v2 quote guide; errors from their API are shown as they come. */
    public static function quote(array $pa): array { $u = Auth::require('trips.view'); $in = self::quoteInput($pa); $d = Http::body(); $t = self::load(self::TI);
        $dest = array_values(array_filter(array_map(function ($x) { return strtoupper(trim((string)$x)); }, (array)($d['destinations'] ?? [])), function ($x) { return preg_match('/^[A-Z]{2}$/', $x); }));
        if (!$dest) throw new HttpError(422, 'Please check the highlighted fields', ['destinations' => 'Add at least one destination country code (e.g. FR, IT)']);
        $costs = (array)($d['tripCosts'] ?? []); $tv = [];
        foreach ($in['travelers'] as $i => $x) { if ($x['missing']) throw new HttpError(422, 'Missing ' . implode(' and ', $x['missing']) . ' for ' . trim($x['firstName'] . ' ' . $x['lastName']) . '. Add it to the contact (or upload the guest information form) first.');
            $tv[] = ['firstName' => $x['firstName'], 'lastName' => $x['lastName'], 'dateOfBirth' => $x['dateOfBirth'], 'tripCost' => (float)($costs[$i] ?? ($in['tripCostTotal'] / max(1, count($in['travelers']))))]; }
        if (!$tv) throw new HttpError(422, 'Add a traveler to the trip first');
        if (!$in['departureDate'] || !$in['returnDate']) throw new HttpError(422, 'Set the trip’s start and end dates first');
        $req = ['agencyNumber' => (string)($t['agencyNumber'] ?? ''), 'residencyCountryIsoCode' => $in['travelers'][0]['country'] ?: 'US', 'residencyStateIsoCode' => strtoupper((string)$in['travelers'][0]['state']),
            'trip' => ['departureDate' => $in['departureDate'], 'returnDate' => $in['returnDate'], 'destinations' => $dest, 'primaryTraveler' => $tv[0], 'additionalTravelers' => array_slice($tv, 1)]];
        if (!empty($t['agentId'])) $req['agentId'] = (string)$t['agentId'];
        [$code, $j] = self::tiCall($t, 'mutation GenerateQuote($quoteRequest: QuoteRequestInput!) { quote(quoteRequest: $quoteRequest) { quoteNumber products { productId productName productCode } } }', ['quoteRequest' => $req]);
        if ($code !== 200 || !empty($j['errors'])) throw new HttpError(422, 'Travel Insured could not quote: ' . mb_substr(self::errText($j, ''), 0, 300));
        $qt = $j['data']['quote'] ?? []; Events::activity('trip', (int)$in['tripId'], 'insurance.quoted', (int)$u['id'], 'Travel Insured quote ' . ($qt['quoteNumber'] ?? '') . ' (' . count($qt['products'] ?? []) . ' plans)');
        return ['quote' => $qt];
    }

    /* ---------------- shared ---------------- */
    private static function errText(?array $j, string $raw): string { if (is_array($j)) { if (!empty($j['errors'])) return implode('; ', array_map(function ($e) { return is_array($e) ? (string)($e['message'] ?? json_encode($e)) : (string)$e; }, (array)$j['errors'])); if (!empty($j['message'])) return (string)$j['message']; if (!empty($j['raw'])) return (string)$j['raw']; } return $raw; }
    /** @return array{0:int,1:string} */
    private static function http(string $method, string $url, array $headers, ?string $body): array {
        if (!function_exists('curl_init')) throw new HttpError(500, 'The server is missing PHP curl');
        $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => $headers, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $out = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $e = curl_error($ch); curl_close($ch);
        if ($out === false) return [0, 'Could not reach the service: ' . $e];
        return [$code, (string)$out];
    }
}
