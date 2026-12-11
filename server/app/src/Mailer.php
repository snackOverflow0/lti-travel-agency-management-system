<?php
declare(strict_types=1);
namespace LTI;
require_once LTI_APP . '/vendor/phpmailer/Exception.php'; require_once LTI_APP . '/vendor/phpmailer/PHPMailer.php'; require_once LTI_APP . '/vendor/phpmailer/SMTP.php';
use PHPMailer\PHPMailer\PHPMailer;
/** SMTP transport (PHPMailer, LGPL). "accepted" means the configured SMTP server accepted the message (250 after DATA);
 *  it is not proof of delivery or inbox placement.
 *  Settings come from Back office › Email setup (stored in app_settings, password encrypted) and fall back to the
 *  'mail' block of config.php when nothing has been saved there. */
final class Mailer {
    const KEY = 'mail_settings';
    private static ?array $cfg = null;
    /** Effective settings: saved settings win over config.php. */
    public static function cfg(): array {
        if (self::$cfg !== null) return self::$cfg;
        $c = $GLOBALS['LTI_CFG']['mail'] ?? []; $c['source'] = (($c['transport'] ?? 'none') === 'smtp' && !empty($c['host'])) ? 'config' : 'none';
        try { $r = Db::one('SELECT setting_value v FROM app_settings WHERE setting_key=?', [self::KEY]); } catch (\Throwable $e) { $r = null; }
        $s = $r ? (json_decode((string)$r['v'], true) ?: []) : [];
        if (($s['transport'] ?? '') === 'smtp') {
            $c = array_merge($c, ['transport' => 'smtp', 'host' => (string)($s['host'] ?? ''), 'port' => (int)($s['port'] ?? 587), 'encryption' => (string)($s['encryption'] ?? 'tls'),
                'username' => (string)($s['username'] ?? ''), 'password' => Secret::open((string)($s['password'] ?? '')), 'from_email' => (string)($s['from_email'] ?? ''),
                'from_name' => (string)($s['from_name'] ?? 'Luxury Travel Institute'), 'reply_to' => (string)($s['reply_to'] ?? ''), 'source' => 'settings',
                'password_unreadable' => ($s['password'] ?? '') !== '' && Secret::open((string)$s['password']) === '']);
            if (!empty($s['max_per_hour'])) $c['max_per_hour'] = (int)$s['max_per_hour'];
        } elseif (($s['transport'] ?? '') === 'none') { $c['transport'] = 'none'; $c['source'] = 'none'; }
        return self::$cfg = $c;
    }
    public static function reset(): void { self::$cfg = null; }
    public static function configured(): bool { $c = self::cfg(); return ($c['transport'] ?? 'none') === 'smtp' && !empty($c['host']) && !empty($c['from_email']); }
    public static function status(): array { $c = self::cfg(); $ok = self::configured();
        return ['configured' => $ok, 'transport' => $ok ? 'smtp' : 'none', 'host' => $ok ? $c['host'] : null, 'fromEmail' => $c['from_email'] ?? null, 'maxPerHour' => (int)($c['max_per_hour'] ?? 100), 'source' => $c['source'] ?? 'none']; }
    /** @return array{result:string, response:string, messageId:?string} result: accepted | failed | unknown */
    public static function send(array $email): array {
        $c = self::cfg();
        if (!self::configured()) return ['result' => 'failed', 'response' => 'Email sending is not set up (Back office › Email setup)', 'messageId' => null];
        if (!empty($c['password_unreadable'])) return ['result' => 'failed', 'response' => 'The saved mailbox password can no longer be read. Enter it again in Back office › Email setup.', 'messageId' => null];
        foreach (explode(',', (string)$email['to_addr']) as $to) if (!filter_var(trim($to), FILTER_VALIDATE_EMAIL)) return ['result' => 'failed', 'response' => 'Invalid recipient address', 'messageId' => null];
        $m = new PHPMailer(true); $m->isSMTP(); $m->Host = $c['host']; $m->Port = (int)($c['port'] ?? 587); $m->Timeout = (int)($c['timeout'] ?? 20); $m->CharSet = 'UTF-8';
        $enc = $c['encryption'] ?? 'tls'; $m->SMTPSecure = $enc === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : ($enc === 'tls' ? PHPMailer::ENCRYPTION_STARTTLS : ''); $m->SMTPAutoTLS = $enc !== 'none';
        if (!empty($c['username'])) { $m->SMTPAuth = true; $m->Username = $c['username']; $m->Password = (string)($c['password'] ?? ''); }
        try {
            $m->setFrom($c['from_email'], $c['from_name'] ?? 'Luxury Travel Institute', false);
            $reply = trim((string)($email['reply_to'] ?? '')) ?: trim((string)($c['reply_to'] ?? ''));
            if ($reply !== '' && filter_var($reply, FILTER_VALIDATE_EMAIL)) $m->addReplyTo($reply);
            foreach (explode(',', (string)$email['to_addr']) as $to) $m->addAddress(trim($to));
            $m->Subject = str_replace(["\r", "\n"], ' ', (string)$email['subject']);   // header injection guard
            // Seller of Travel registration numbers, when set in Back office › Agency details, go at the foot of every email.
            $body = (string)$email['body']; $sot = class_exists(\LTI\Controllers\SettingsController::class) ? \LTI\Controllers\SettingsController::sellerOfTravelText() : '';
            if ($sot !== '' && strpos($body, $sot) === false) $body .= "\n\n—\n" . \LTI\Controllers\SettingsController::get_('agency_name', 'Luxury Travel Institute') . ' · ' . $sot;
            $qr = Attachments::pocQr(); $m->isHTML(true); $m->Body = Template::html($body, (bool)$qr); $m->AltBody = Template::plainText($body) . "\n\nPlanning your next cruise? Visit https://planningourcruise.com";
            if ($qr) { $mt = (function_exists('mime_content_type') ? (string)@mime_content_type($qr) : '') ?: 'image/jpeg'; $m->addEmbeddedImage($qr, 'poc-qr', 'planningourcruise-qr.' . (['image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'][$mt] ?? 'jpg'), PHPMailer::ENCODING_BASE64, $mt); }
            foreach (Attachments::files((int)($email['id'] ?? 0)) as [$fp, $fn]) $m->addAttachment($fp, $fn);
            $m->MessageID = sprintf('<lti-%d-%s@%s>', (int)($email['id'] ?? 0), bin2hex(random_bytes(6)), preg_replace('/^.*@/', '', $c['from_email']));
            $m->send();
            $last = $m->getSMTPInstance() ? trim((string)$m->getSMTPInstance()->getLastReply()) : '';
            return ['result' => 'accepted', 'response' => Jobs::redact('Accepted by SMTP server: ' . mb_substr($last, 0, 150)), 'messageId' => $m->MessageID];
        } catch (\Throwable $e) {
            $msg = Jobs::redact($e->getMessage());
            // Failures before the message data was handed over are definite (safe to retry); anything else is uncertain.
            $definite = preg_match('/connect\(\) failed|Could not connect|authenticate|Invalid address|data not accepted|recipients failed|from address failed|Called (MAIL|RCPT)/i', $msg);
            return ['result' => $definite ? 'failed' : 'unknown', 'response' => $msg, 'messageId' => null];
        }
    }
}
