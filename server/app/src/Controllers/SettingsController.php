<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Audit, Auth, CalendarSync, Db, Http, HttpError, ImapFetcher, Mailer, Phone, Secret, Validate};
/** Agency settings stored in app_settings. Reading is open to staff; changing requires staff.manage. Every change is audited. */
final class SettingsController {
    const DATE_FORMATS = ['MMM D, YYYY', 'D MMM YYYY', 'YYYY-MM-DD', 'MM/DD/YYYY', 'DD/MM/YYYY'];
    const BOOKING_FIELDS = ['confirmationNumber' => 'Confirmation number', 'supplier' => 'Supplier', 'travelers' => 'At least one traveler', 'amount' => 'Booking amount'];
    /** 1.11.9: the advisor's share of the agency commission when no commission rule says otherwise (the agency pays advisors 50%). */
    public static function advisorSharePct(): string { $v = self::get_('advisor_share_pct', '50'); return is_numeric($v) ? number_format(max(0, min(100, (float)$v)), 4, '.', '') : '50.0000'; }
    public static function advisorShare(): array { Auth::require('finance.view'); return ['pct' => (float)self::advisorSharePct()]; }
    public static function updateAdvisorShare(): array { $u = Auth::require('staff.manage'); if (($u['role'] ?? '') !== 'owner') throw new HttpError(403, 'Only an owner can change the advisor payout');
        $d = Http::body(); $v = $d['pct'] ?? null; if (!is_numeric($v) || (float)$v < 0 || (float)$v > 100) throw new HttpError(422, Validate::MSG, ['pct' => 'Enter a percentage from 0 to 100']);
        $pct = number_format((float)$v, 4, '.', '');
        Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', ['advisor_share_pct', $pct, (int)$u['id']]);
        // open commissions that follow the default (no rule, not reversed, nothing paid to the advisor yet) use the new share
        $n = 0; if (Db::hasColumn('commissions', 'advisor_share_pct')) { $n = Db::exec('UPDATE commissions SET advisor_share_pct=?, advisor_amount=ROUND((expected + adjustments_total) * ? / 100, 2), updated_at=UTC_TIMESTAMP() WHERE rule_id IS NULL AND is_override=0 AND reversed_at IS NULL AND advisor_paid=0', [$pct, $pct]); }
        Audit::log((int)$u['id'], 'settings.advisor_share_changed', 'settings', null, ['pct' => $pct]);
        return ['pct' => (float)$pct, 'updated' => (int)$n]; }
    public static function get_(string $k, string $def = ''): string { $r = Db::one('SELECT setting_value v FROM app_settings WHERE setting_key=?', [$k]); return $r ? (string)$r['v'] : $def; }
    private static function set(string $k, string $v, int $uid): void { Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', [$k, $v, $uid]); }
    /** Seller of Travel registrations, e.g. [{state: FL, number: ST12345}] (shown in emails as {{agency.seller_of_travel}}). */
    public static function sellerOfTravel(): array { $v = json_decode(self::get_('seller_of_travel', '[]'), true); return is_array($v) ? $v : []; }
    public static function sellerOfTravelText(): string { $n = ['CA' => 'CST', 'FL' => 'Florida Seller of Travel Reg. No.', 'WA' => 'Washington UBI', 'HI' => 'Hawaii TAR']; return implode(' · ', array_map(function ($x) use ($n) { return ($n[$x['state']] ?? $x['state'] . ' Seller of Travel') . ' ' . $x['number']; }, self::sellerOfTravel())); }
    public static function bookingRequired(): array { $v = json_decode(self::get_('booking_required_fields', '[]'), true); return is_array($v) ? array_values(array_intersect($v, array_keys(self::BOOKING_FIELDS))) : []; }
    public static function get(): array { $u = Auth::require('contacts.view');
        return ['agency' => ['name' => self::get_('agency_name', 'Luxury Travel Institute'), 'email' => self::get_('agency_email'), 'phone' => self::get_('agency_phone'), 'address' => self::get_('agency_address'), 'website' => self::get_('agency_website'), 'brandColor' => self::get_('brand_color', '#c19a3b'), 'sellerOfTravel' => self::sellerOfTravel()],
            'regional' => ['timezone' => self::get_('agency_timezone', 'UTC'), 'dateFormat' => self::get_('date_format', 'MMM D, YYYY'), 'weekStart' => self::get_('week_start', 'Sun'), 'defaultPhoneCountry' => self::get_('default_phone_country', 'US'), 'reportingCurrency' => self::get_('reporting_currency', 'USD')],
            'email' => ['signature' => self::get_('email_signature'), 'transport' => Mailer::status()],
            'bookingRequired' => self::bookingRequired(), 'bookingFieldOptions' => self::BOOKING_FIELDS,
            'terms' => ['text' => self::get_('terms_text'), 'publishedAt' => self::get_('terms_published_at') ?: null],
            'security' => ['idleMinutes' => \LTI\Session::idleMinutes(), 'options' => \LTI\Session::IDLE_OPTIONS], 'portalLogin' => self::get_('portal_login_enabled', '0') === '1', 'canEdit' => Auth::can('staff.manage'), 'options' => ['dateFormats' => self::DATE_FORMATS, 'phoneCountries' => array_keys(Phone::COUNTRIES)]]; }
    public static function update(array $pa): array { $u = Auth::require('staff.manage'); $d = Http::body(); $sec = (string)$pa['section']; $uid = (int)$u['id']; $before = self::get();
        switch ($sec) {
            case 'agency': $n = Validate::str($d, 'name', 120, true); $e = Validate::str($d, 'email', 190); if ($e && !filter_var($e, FILTER_VALIDATE_EMAIL)) throw new HttpError(422, Validate::MSG, ['email' => 'Enter a valid email']);
                $ph = Validate::str($d, 'phone', 40); if ($ph && Phone::normalize($ph)['error']) throw new HttpError(422, Validate::MSG, ['phone' => Phone::normalize($ph)['error']]);
                $web = Validate::str($d, 'website', 190); if ($web && !preg_match('#^https?://[^\s<>"]+$#i', $web)) throw new HttpError(422, Validate::MSG, ['website' => 'Start with http:// or https://']);
                $col = (string)($d['brandColor'] ?? '#c19a3b'); if (!preg_match('/^#[0-9a-fA-F]{6}$/', $col)) throw new HttpError(422, Validate::MSG, ['brandColor' => 'Use a colour like #c19a3b']);
                foreach (['agency_name' => $n, 'agency_email' => (string)$e, 'agency_phone' => (string)$ph, 'agency_address' => (string)Validate::str($d, 'address', 500), 'agency_website' => (string)$web, 'brand_color' => $col] as $k => $v) self::set($k, $v, $uid); break;
            case 'regional': try { new \DateTimeZone((string)($d['timezone'] ?? '')); } catch (\Throwable $x) { throw new HttpError(422, Validate::MSG, ['timezone' => 'Unknown time zone']); }
                $df = Validate::enum($d, 'dateFormat', self::DATE_FORMATS); $ws = Validate::enum($d, 'weekStart', ['Sun', 'Mon']); $pc = (string)($d['defaultPhoneCountry'] ?? ''); if (!$df || !$ws || !isset(Phone::COUNTRIES[$pc])) throw new HttpError(422, Validate::MSG, ['regional' => 'Choose valid regional options']);
                foreach (['agency_timezone' => (string)$d['timezone'], 'date_format' => $df, 'week_start' => $ws, 'default_phone_country' => $pc] as $k => $v) self::set($k, $v, $uid); break;
            case 'security': $m = (int)($d['idleMinutes'] ?? 0); if (!in_array($m, \LTI\Session::IDLE_OPTIONS, true)) throw new HttpError(422, Validate::MSG, ['idleMinutes' => 'Choose 30 minutes, 1, 2 or 4 hours']); self::set('session_idle_minutes', (string)$m, $uid); break;
            case 'portal': self::set('portal_login_enabled', !empty($d['enabled']) ? '1' : '0', $uid); break;
            case 'email': self::set('email_signature', (string)Validate::str($d, 'signature', 2000), $uid); break;
            case 'sot': $list = []; foreach (array_slice(is_array($d['sellerOfTravel'] ?? null) ? $d['sellerOfTravel'] : [], 0, 12) as $i => $x) { $st = strtoupper(trim((string)($x['state'] ?? ''))); $no = trim((string)($x['number'] ?? ''));
                    if ($st === '' && $no === '') continue; if (!preg_match('/^[A-Z]{2}$/', $st)) throw new HttpError(422, Validate::MSG, ["sellerOfTravel.$i.state" => 'Use the 2-letter state code, e.g. FL']); if ($no === '' || mb_strlen($no) > 40) throw new HttpError(422, Validate::MSG, ["sellerOfTravel.$i.number" => 'Enter the registration number']);
                    $list[] = ['state' => $st, 'number' => $no]; } self::set('seller_of_travel', json_encode($list), $uid); break;
            case 'booking': $req = is_array($d['required'] ?? null) ? $d['required'] : []; foreach ($req as $f) if (!isset(self::BOOKING_FIELDS[$f])) throw new HttpError(422, Validate::MSG, ['required' => 'Unknown field ' . $f]); self::set('booking_required_fields', json_encode(array_values(array_unique($req))), $uid); break;
            case 'terms': self::set('terms_text', (string)Validate::str($d, 'text', 50000), $uid); if (array_key_exists('publish', $d)) self::set('terms_published_at', !empty($d['publish']) ? gmdate('Y-m-d H:i:s') : '', $uid); break;
            default: throw new HttpError(404, 'Unknown settings section');
        }
        Audit::log($uid, 'settings.updated', 'settings', null, ['section' => $sec]); return self::get(); }
    /** Clients see the agency terms only after they are published. */
    public static function portalTerms(): array { Auth::require('portal.access'); $p = self::get_('terms_published_at'); return ['published' => $p !== '', 'text' => $p !== '' ? self::get_('terms_text') : null, 'publishedAt' => $p ?: null]; }

    /* ---------- Back office › Email setup (outgoing mail) ---------- */
    private static function mailOut(): array { $c = Mailer::cfg(); $r = Db::one('SELECT setting_value v, updated_at FROM app_settings WHERE setting_key=?', [Mailer::KEY]); $saved = $r ? (json_decode((string)$r['v'], true) ?: []) : [];
        $use = $saved ?: ($c['source'] === 'config' ? ['transport' => 'smtp', 'host' => $c['host'] ?? '', 'port' => $c['port'] ?? 587, 'encryption' => $c['encryption'] ?? 'tls', 'username' => $c['username'] ?? '', 'from_email' => $c['from_email'] ?? '', 'from_name' => $c['from_name'] ?? '', 'reply_to' => ''] : []);
        return ['configured' => Mailer::configured(), 'source' => $c['source'] ?? 'none', 'enabled' => ($use['transport'] ?? 'none') === 'smtp',
            'host' => (string)($use['host'] ?? ''), 'port' => (int)($use['port'] ?? 587), 'encryption' => (string)($use['encryption'] ?? 'tls'), 'username' => (string)($use['username'] ?? ''),
            'fromEmail' => (string)($use['from_email'] ?? ''), 'fromName' => (string)($use['from_name'] ?? 'Luxury Travel Institute'), 'replyTo' => (string)($use['reply_to'] ?? ''),
            'maxPerHour' => (int)($c['max_per_hour'] ?? 100), 'passwordSet' => $saved ? (($saved['password'] ?? '') !== '') : !empty($c['password']), 'passwordUnreadable' => !empty($c['password_unreadable']),
            'updatedAt' => $r ? $r['updated_at'] . ' UTC' : null, 'lastTest' => json_decode(self::get_('mail_last_test', 'null'), true)]; }
    public static function mail(): array { Auth::require('staff.manage'); return self::mailOut(); }
    public static function updateMail(): array { $u = Auth::require('staff.manage'); $d = Http::body(); $uid = (int)$u['id'];
        $r = Db::one('SELECT setting_value v FROM app_settings WHERE setting_key=?', [Mailer::KEY]); $old = $r ? (json_decode((string)$r['v'], true) ?: []) : [];
        if (empty($d['enabled'])) { $new = array_merge($old, ['transport' => 'none']); self::set(Mailer::KEY, json_encode($new), $uid); Mailer::reset(); Audit::log($uid, 'settings.updated', 'settings', null, ['section' => 'mail', 'enabled' => false]); return self::mailOut(); }
        $err = []; $host = trim((string)($d['host'] ?? '')); $port = (int)($d['port'] ?? 0); $enc = (string)($d['encryption'] ?? 'tls'); $user = trim((string)($d['username'] ?? ''));
        $from = trim((string)($d['fromEmail'] ?? '')); $name = trim((string)($d['fromName'] ?? '')); $reply = trim((string)($d['replyTo'] ?? ''));
        if ($host === '' || !preg_match('/^[a-z0-9.-]+$/i', $host)) $err['host'] = 'Enter the mail server name, e.g. mail.yourdomain.com';
        if ($port < 1 || $port > 65535) $err['port'] = 'Enter a port (587 or 465)';
        if (!in_array($enc, ['tls', 'ssl', 'none'], true)) $err['encryption'] = 'Choose TLS, SSL or none';
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) $err['fromEmail'] = 'Enter the address emails are sent from';
        if ($reply !== '' && !filter_var($reply, FILTER_VALIDATE_EMAIL)) $err['replyTo'] = 'Enter a valid reply-to address or leave it empty';
        if (mb_strlen($name) > 120) $err['fromName'] = 'Use 120 characters or fewer';
        $pw = array_key_exists('password', $d) && (string)$d['password'] !== '' ? (string)$d['password'] : null;
        if ($user !== '' && $pw === null && ($old['password'] ?? '') === '' && empty($GLOBALS['LTI_CFG']['mail']['password'])) $err['password'] = 'Enter the mailbox password';
        if ($err) throw new HttpError(422, Validate::MSG, $err);
        $sealed = $pw !== null ? Secret::seal($pw) : (string)($old['password'] ?? (empty($GLOBALS['LTI_CFG']['mail']['password']) ? '' : Secret::seal((string)$GLOBALS['LTI_CFG']['mail']['password'])));
        $new = ['transport' => 'smtp', 'host' => mb_strtolower($host), 'port' => $port, 'encryption' => $enc, 'username' => $user, 'password' => $sealed, 'from_email' => mb_strtolower($from), 'from_name' => $name ?: 'Luxury Travel Institute', 'reply_to' => $reply];
        self::set(Mailer::KEY, json_encode($new), $uid); Mailer::reset();
        Audit::log($uid, 'settings.updated', 'settings', null, ['section' => 'mail', 'host' => $new['host'], 'port' => $port, 'from' => $new['from_email'], 'passwordChanged' => $pw !== null]);
        return self::mailOut(); }
    /* ---------- Back office › Email setup › Inbound email (IMAP) ---------- */
    public static function imap(): array { Auth::require('staff.manage'); return ImapFetcher::status(); }
    public static function updateImap(): array { $u = Auth::require('staff.manage'); $r = ImapFetcher::save(Http::body(), (int)$u['id']); Audit::log((int)$u['id'], 'settings.updated', 'settings', null, ['section' => 'imap', 'enabled' => $r['enabled']]); return $r; }
    public static function testImap(): array { Auth::require('staff.manage'); return ImapFetcher::test(); }
    /* ---------- Back office › Calendar sync ---------- */
    public static function calendar(): array { Auth::require('staff.manage'); return CalendarSync::status(); }
    public static function updateCalendarApp(): array { $u = Auth::require('staff.manage'); $r = CalendarSync::saveApp(Http::body(), (int)$u['id']); Audit::log((int)$u['id'], 'settings.updated', 'settings', null, ['section' => 'calendar_app']); return $r; }
    public static function calendarConnect(): void { Auth::require('staff.manage'); header('Location: ' . CalendarSync::connectUrl()); exit; }
    public static function calendarDisconnect(): array { $u = Auth::require('staff.manage'); Audit::log((int)$u['id'], 'settings.updated', 'settings', null, ['section' => 'calendar_disconnect']); return CalendarSync::disconnect((int)$u['id']); }
    /** Sends one test message right away with the saved settings (not through the outbox). */
    public static function testMail(): array { $u = Auth::require('staff.manage'); $d = Http::body(); $to = trim((string)($d['to'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new HttpError(422, Validate::MSG, ['to' => 'Enter the address to send the test to']);
        if (!Mailer::configured()) throw new HttpError(409, 'Save the email settings first');
        $agency = self::get_('agency_name', 'Luxury Travel Institute');
        $res = Mailer::send(['id' => 0, 'to_addr' => $to, 'subject' => "Test email from $agency",
            'body' => "Hello,\n\nThis is a test email from $agency's back office (traveladvisor.pro).\n\nIf you can read this, outgoing email is working. Check that it arrived in the inbox, not the spam folder.\n\n" . gmdate('M j, Y H:i') . ' UTC']);
        $out = ['ok' => $res['result'] === 'accepted', 'result' => $res['result'], 'message' => $res['response'], 'to' => $to, 'at' => gmdate('Y-m-d H:i:s') . ' UTC'];
        self::set('mail_last_test', json_encode($out), (int)$u['id']); Audit::log((int)$u['id'], 'settings.mail_test', 'settings', null, ['result' => $res['result']]);
        return $out; }
}
