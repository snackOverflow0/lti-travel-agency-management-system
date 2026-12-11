<?php
declare(strict_types=1);
namespace LTI;
/** Calendar sync (Google / Outlook): one shared agency calendar, connected once via OAuth by whoever sets it up.
 *  Pushes upcoming trip dates and open task due dates as events. The agency supplies its own OAuth app's Client ID/Secret
 *  (created in Google Cloud Console or the Azure portal — no cost, just a few minutes of setup); LTI never bundles
 *  credentials of its own. Tokens are stored encrypted (Secret) in app_settings, never shown again once saved. */
final class CalendarSync {
    const KEY = 'calendar_settings'; const WINDOW_DAYS = 120;
    private static function setting(string $k, string $def = ''): string { $r = Db::one('SELECT setting_value v FROM app_settings WHERE setting_key=?', [$k]); return $r ? (string)$r['v'] : $def; }
    private static function store(array $patch, ?int $uid): void { $old = self::raw(); $new = array_merge($old, $patch);
        Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', [self::KEY, json_encode($new), $uid]); }
    private static function raw(): array { return json_decode(self::setting(self::KEY, '{}'), true) ?: []; }
    private static function redirectUri(): string { return rtrim((string)($GLOBALS['LTI_CFG']['app_url'] ?? ''), '/') . '/api/integrations/calendar/callback'; }
    public static function status(): array { $s = self::raw();
        return ['provider' => $s['provider'] ?? null, 'clientIdSet' => !empty($s['client_id']), 'clientSecretSet' => !empty($s['client_secret']), 'connected' => !empty($s['access_token']), 'accountEmail' => $s['account_email'] ?? null,
            'connectedAt' => $s['connected_at'] ?? null, 'redirectUri' => self::redirectUri(), 'lastSync' => json_decode(self::setting('calendar_last_sync', 'null'), true)]; }
    /** Settings > Calendar sync: save the OAuth app's Client ID/Secret (before connecting). */
    public static function saveApp(array $d, int $uid): array { $provider = (string)($d['provider'] ?? ''); if (!in_array($provider, ['google', 'outlook'], true)) throw new HttpError(422, Validate::MSG, ['provider' => 'Choose Google or Outlook']);
        $cid = trim((string)($d['clientId'] ?? '')); $sec = trim((string)($d['clientSecret'] ?? ''));
        if ($cid === '') throw new HttpError(422, Validate::MSG, ['clientId' => 'Enter the Client ID from your OAuth app']);
        $old = self::raw(); $patch = ['provider' => $provider, 'client_id' => $cid]; if ($sec !== '') $patch['client_secret'] = Secret::seal($sec); elseif (empty($old['client_secret'])) throw new HttpError(422, Validate::MSG, ['clientSecret' => 'Enter the Client secret from your OAuth app']);
        if (($old['provider'] ?? '') !== $provider) { unset($patch['access_token']); $patch['access_token'] = ''; $patch['refresh_token'] = ''; $patch['account_email'] = null; } // switching providers disconnects the old one
        self::store($patch, $uid); return self::status(); }
    public static function disconnect(int $uid): array { self::store(['access_token' => '', 'refresh_token' => '', 'account_email' => null, 'connected_at' => null], $uid); return self::status(); }
    /** Redirects the browser to Google/Outlook's consent screen. */
    public static function connectUrl(): string { $s = self::raw(); if (empty($s['client_id']) || empty($s['client_secret'])) throw new HttpError(409, 'Save the Client ID and Client secret first');
        $state = bin2hex(random_bytes(16)); Db::exec("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('calendar_oauth_state', ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=VALUES(updated_at)", [json_encode(['v' => $state, 't' => time()])]);
        $r = self::redirectUri();
        if ($s['provider'] === 'google') return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(['client_id' => $s['client_id'], 'redirect_uri' => $r, 'response_type' => 'code', 'access_type' => 'offline', 'prompt' => 'consent', 'scope' => 'openid email https://www.googleapis.com/auth/calendar.events', 'state' => $state]);
        return 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize?' . http_build_query(['client_id' => $s['client_id'], 'redirect_uri' => $r, 'response_type' => 'code', 'response_mode' => 'query', 'scope' => 'offline_access openid email Calendars.ReadWrite', 'state' => $state]); }
    private static function post(string $url, array $form): array { $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
        $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch); $j = json_decode((string)$body, true) ?: [];
        if ($code >= 400) throw new \RuntimeException('token request failed: ' . ($j['error_description'] ?? $j['error'] ?? $code)); return $j; }
    private static function jwtEmail(?string $idToken): ?string { if (!$idToken) return null; $parts = explode('.', $idToken); if (count($parts) < 2) return null;
        $p = json_decode(base64_decode(strtr($parts[1], '-_', '+/')) ?: '', true); return $p['email'] ?? $p['preferred_username'] ?? null; }
    /** The OAuth redirect lands here: exchanges the code for tokens, stores them, redirects back into the app. */
    public static function callback(): void { $code = (string)($_GET['code'] ?? ''); $state = (string)($_GET['state'] ?? '');
        $saved = json_decode(self::setting('calendar_oauth_state', '{}'), true) ?: []; $ok = $code !== '' && $state !== '' && hash_equals((string)($saved['v'] ?? ''), $state) && time() - (int)($saved['t'] ?? 0) < 600;
        $base = rtrim((string)($GLOBALS['LTI_CFG']['app_url'] ?? ''), '/');
        if (!$ok) { header('Location: ' . $base . '/#calsync'); exit; }
        $s = self::raw(); $secret = Secret::open((string)($s['client_secret'] ?? ''));
        try { $tok = $s['provider'] === 'google'
                ? self::post('https://oauth2.googleapis.com/token', ['code' => $code, 'client_id' => $s['client_id'], 'client_secret' => $secret, 'redirect_uri' => self::redirectUri(), 'grant_type' => 'authorization_code'])
                : self::post('https://login.microsoftonline.com/common/oauth2/v2.0/token', ['code' => $code, 'client_id' => $s['client_id'], 'client_secret' => $secret, 'redirect_uri' => self::redirectUri(), 'grant_type' => 'authorization_code', 'scope' => 'offline_access openid email Calendars.ReadWrite']);
            self::store(['access_token' => Secret::seal((string)$tok['access_token']), 'refresh_token' => Secret::seal((string)($tok['refresh_token'] ?? '')), 'expires_at' => time() + (int)($tok['expires_in'] ?? 3300),
                'account_email' => self::jwtEmail($tok['id_token'] ?? null), 'connected_at' => gmdate('c')], Auth::user() ? (int)Auth::user()['id'] : null);
            header('Location: ' . $base . '/#calsync'); } catch (\Throwable $e) { error_log('[LTI] calendar OAuth: ' . Jobs::redact($e->getMessage())); header('Location: ' . $base . '/#calsync'); } exit; }
    /** Returns a usable access token, refreshing it first if it has expired. */
    private static function token(): ?string { $s = self::raw(); if (empty($s['access_token'])) return null;
        if (!empty($s['expires_at']) && (int)$s['expires_at'] > time() + 60) return Secret::open((string)$s['access_token']);
        $refresh = Secret::open((string)($s['refresh_token'] ?? '')); if ($refresh === '') return null; $secret = Secret::open((string)($s['client_secret'] ?? ''));
        try { $tok = $s['provider'] === 'google'
                ? self::post('https://oauth2.googleapis.com/token', ['refresh_token' => $refresh, 'client_id' => $s['client_id'], 'client_secret' => $secret, 'grant_type' => 'refresh_token'])
                : self::post('https://login.microsoftonline.com/common/oauth2/v2.0/token', ['refresh_token' => $refresh, 'client_id' => $s['client_id'], 'client_secret' => $secret, 'grant_type' => 'refresh_token', 'scope' => 'offline_access openid email Calendars.ReadWrite']);
            self::store(['access_token' => Secret::seal((string)$tok['access_token']), 'expires_at' => time() + (int)($tok['expires_in'] ?? 3300)] + (!empty($tok['refresh_token']) ? ['refresh_token' => Secret::seal((string)$tok['refresh_token'])] : []), null);
            return (string)$tok['access_token']; } catch (\Throwable $e) { error_log('[LTI] calendar token refresh: ' . Jobs::redact($e->getMessage())); return null; } }
    private static function api(string $method, string $url, ?array $body, string $bearer): array { $ch = curl_init($url);
        $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $bearer, 'Content-Type: application/json']];
        if ($body !== null) $opt[CURLOPT_POSTFIELDS] = json_encode($body); curl_setopt_array($ch, $opt);
        $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch); return ['code' => $code, 'json' => json_decode((string)$r, true) ?: []]; }
    private static function upsert(string $provider, string $bearer, ?string $existingId, string $title, string $start, string $endExclusive): ?string {
        if ($provider === 'google') { $body = ['summary' => $title, 'start' => ['date' => $start], 'end' => ['date' => $endExclusive]];
            $base = 'https://www.googleapis.com/calendar/v3/calendars/primary/events'; $r = $existingId ? self::api('PUT', "$base/$existingId", $body, $bearer) : self::api('POST', $base, $body, $bearer);
            if ($r['code'] === 404 && $existingId) $r = self::api('POST', $base, $body, $bearer); // the event was removed on the calendar itself; recreate it
            return $r['code'] < 300 ? (string)($r['json']['id'] ?? $existingId) : null; }
        $body = ['subject' => $title, 'isAllDay' => true, 'start' => ['dateTime' => $start . 'T00:00:00', 'timeZone' => 'UTC'], 'end' => ['dateTime' => $endExclusive . 'T00:00:00', 'timeZone' => 'UTC']];
        $base = 'https://graph.microsoft.com/v1.0/me/events'; $r = $existingId ? self::api('PATCH', "$base/$existingId", $body, $bearer) : self::api('POST', $base, $body, $bearer);
        if ($r['code'] === 404 && $existingId) $r = self::api('POST', $base, $body, $bearer);
        return $r['code'] < 300 ? (string)($r['json']['id'] ?? $existingId) : null; }
    private static function remove(string $provider, string $bearer, string $id): void { $url = $provider === 'google' ? "https://www.googleapis.com/calendar/v3/calendars/primary/events/$id" : "https://graph.microsoft.com/v1.0/me/events/$id"; self::api('DELETE', $url, null, $bearer); }
    /** Pushes upcoming trips and open tasks as events; removes events for anything no longer eligible. Bounded per run — the rest catches up on the next tick, since synced items are skipped cheaply once their hash matches. */
    public static function tick(int $maxCalls = 20): array { $s = self::raw(); $out = ['calls' => 0, 'error' => null]; if (empty($s['access_token'])) return $out + ['skipped' => true];
        $last = json_decode(self::setting('calendar_last_sync', 'null'), true); if ($last && isset($last['at']) && strtotime($last['at']) > time() - 290) return $out + ['skipped' => 'recent']; 
        $bearer = self::token(); if (!$bearer) { $out['error'] = 'Not connected (token could not be refreshed) — reconnect in Settings › Calendar sync.'; return $out; }
        $provider = (string)$s['provider']; $today = Workflow::agencyToday(); $until = (new \DateTime($today))->modify('+' . self::WINDOW_DAYS . ' days')->format('Y-m-d');
        $trips = Db::all("SELECT id, name, destination, start_date, end_date FROM trips WHERE start_date BETWEEN ? AND ? AND status NOT IN ('Cancelled','Archived') AND deleted_at IS NULL AND (trip_type IS NULL OR trip_type<>'sub') LIMIT 150", [$today, $until]);
        $tasks = Db::all("SELECT id, title, due_date FROM tasks WHERE due_date BETWEEN ? AND ? AND completed_at IS NULL AND archived_at IS NULL LIMIT 150", [$today, $until]);
        $want = []; foreach ($trips as $t) { $end = $t['end_date'] ?: $t['start_date']; $endEx = (new \DateTime($end))->modify('+1 day')->format('Y-m-d');
            $want['trip:' . $t['id']] = ['type' => 'trip', 'id' => (int)$t['id'], 'title' => trim((string)$t['name']) . ($t['destination'] ? ' — ' . $t['destination'] : ''), 'start' => $t['start_date'], 'end' => $endEx]; }
        foreach ($tasks as $t) { $endEx = (new \DateTime($t['due_date']))->modify('+1 day')->format('Y-m-d'); $want['task:' . $t['id']] = ['type' => 'task', 'id' => (int)$t['id'], 'title' => 'Task due: ' . trim((string)$t['title']), 'start' => $t['due_date'], 'end' => $endEx]; }
        $links = Db::all('SELECT * FROM calendar_links'); $byKey = []; foreach ($links as $l) $byKey[$l['entity_type'] . ':' . $l['entity_id']] = $l;
        foreach ($byKey as $key => $l) if (!isset($want[$key]) && $out['calls'] < $maxCalls) { self::remove($provider, $bearer, $l['external_event_id']); Db::exec('DELETE FROM calendar_links WHERE id=?', [$l['id']]); $out['calls']++; }
        foreach ($want as $key => $w) { if ($out['calls'] >= $maxCalls) break; $hash = hash('sha256', $w['title'] . '|' . $w['start'] . '|' . $w['end']); $l = $byKey[$key] ?? null;
            if ($l && $l['content_hash'] === $hash) continue;
            $id = self::upsert($provider, $bearer, $l['external_event_id'] ?? null, $w['title'], $w['start'], $w['end']); $out['calls']++;
            if ($id) Db::exec('INSERT INTO calendar_links (entity_type, entity_id, external_event_id, content_hash, updated_at) VALUES (?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE external_event_id=VALUES(external_event_id), content_hash=VALUES(content_hash), updated_at=VALUES(updated_at)',
                [$w['type'], $w['id'], $id, $hash]); }
        Db::exec("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('calendar_last_sync', ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=VALUES(updated_at)", [json_encode(['at' => gmdate('c'), 'calls' => $out['calls']])]);
        return $out; }
}
