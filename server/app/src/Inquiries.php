<?php
declare(strict_types=1);
namespace LTI;

/**
 * planningourcruise.com inquiries -> contacts (1.11.10).
 * The website's "Send an Inquiry" and "Talk to a Cruise Expert" forms post to FormSubmit, which emails the advisor
 * (subject "PlanningOurCruise inquiry from <name>" or "New Consultation Request from <name>", table template).
 * When that email reaches the mailbox LTI reads (Settings > Email & Scheduling > Inbound email), this turns it into a
 * lead contact (or finds the existing one), links the email, adds a reply task for the advisor and rings the bell.
 */
final class Inquiries {
    const SOURCE = 'planningourcruise.com';
    private const KEYS = ['name' => 'name', 'full name' => 'name', 'fullname' => 'name', 'email' => 'email', 'email address' => 'email', '_replyto' => 'email',
        'phone' => 'phone', 'phone number' => 'phone', 'cruisetype' => 'cruiseType', 'cruise type' => 'cruiseType', 'departure' => 'departure',
        'preferred departure' => 'departure', 'message' => 'message', 'consultation_date' => 'date', 'consultation date' => 'date',
        'consultation_time' => 'time', 'consultation time' => 'time'];

    /** 'inquiry' | 'consultation' | null */
    public static function kind(string $subject, string $from = ''): ?string {
        if (preg_match('/PlanningOurCruise\s+inquiry\s+from/i', $subject)) return 'inquiry';
        if (preg_match('/New\s+Consultation\s+Request\s+from/i', $subject)) return 'consultation';
        if (stripos($from, 'formsubmit.co') !== false && preg_match('/planning\s*our\s*cruise|inquiry|consultation/i', $subject)) return 'inquiry';
        return null;
    }

    /** Pull the form fields out of a raw message (headers + MIME body), a MIME body, an HTML table or plain "label: value" text. */
    public static function parse(string $raw, string $subject = ''): array {
        $f = [];
        foreach (Mime::parts($raw) as [$type, $body]) {
            if (stripos($type, 'html') !== false || preg_match('/<t[dh][\s>]/i', $body)) $f += self::fromHtml($body);
            else $f += self::fromText($body);
            if (!empty($f['email']) && !empty($f['name'])) break;
        }
        if (empty($f['name']) && preg_match('/(?:inquiry|request)\s+from\s+(.+)$/i', trim($subject), $m)) $f['name'] = trim($m[1]);
        foreach ($f as $k => $v) $f[$k] = trim(preg_replace("/[ \t]+/", ' ', str_replace("\r", '', (string)$v)));
        if (!empty($f['email'])) { $f['email'] = mb_strtolower($f['email']); if (!filter_var($f['email'], FILTER_VALIDATE_EMAIL)) unset($f['email']); }
        if (isset($f['phone']) && preg_match('/^(not provided|n\/?a|none|-)$/i', $f['phone'])) unset($f['phone']);
        return array_filter($f, function ($v) { return $v !== ''; });
    }

    private static function clean(string $html): string {
        $t = preg_replace('#<br\s*/?>#i', "\n", $html); $t = preg_replace('#</(p|div|li)>#i', "\n", $t);
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace("/\n{3,}/", "\n\n", preg_replace("/[ \t\x{00A0}]+/u", ' ', $t)));
    }
    private static function key(string $label): ?string { $k = mb_strtolower(trim(rtrim(trim($label), ':'))); return self::KEYS[$k] ?? self::KEYS[str_replace([' ', '_'], '', $k)] ?? null; }
    private static function fromHtml(string $html): array { $f = [];
        if (preg_match_all('#<tr[^>]*>(.*?)</tr>#is', $html, $rows)) foreach ($rows[1] as $row) {
            if (!preg_match_all('#<t[hd][^>]*>(.*?)</t[hd]>#is', $row, $cells) || count($cells[1]) < 2) continue;
            if (preg_match_all('#<th[\s>]#i', $row) >= count($cells[1]) || preg_match('/^(value|values|answer)$/i', self::clean($cells[1][1]))) continue; // header row
            $k = self::key(self::clean($cells[1][0])); if ($k && !isset($f[$k])) $f[$k] = self::clean($cells[1][1]); }
        if (!$f) $f = self::fromText(self::clean($html));
        return $f; }
    private static function fromText(string $t): array { $f = []; $cur = null;
        foreach (preg_split('/\n/', str_replace("\r", '', $t)) as $line) {
            if (preg_match('/^\s*([A-Za-z_][A-Za-z_ ]{1,28})\s*[:\t]\s*(.*)$/', $line, $m) && ($k = self::key($m[1]))) { $cur = $k; if (!isset($f[$k])) $f[$k] = $m[2]; else $cur = null; continue; }
            if ($cur === 'message' && trim($line) !== '') $f['message'] .= "\n" . trim($line);
        }
        return $f; }

    public static function dedupeKey(string $key): string { return 'inquiry:' . substr(hash('sha256', $key), 0, 40); }
    public static function seen(string $key): bool { return (bool)Db::one('SELECT id FROM tasks WHERE dedupe_key=?', [self::dedupeKey($key)]); }
    /**
     * Record one inquiry: find or create the contact, link the email, add the reply task, notify.
     * $key is a stable id (the email's Message-ID) so the same inquiry is never recorded twice.
     */
    public static function record(array $f, string $kind, string $key, ?int $emailId = null, string $mailbox = '', string $forwardedBy = ''): array {
        $email = $f['email'] ?? null; $phone = $f['phone'] ?? null; $name = trim((string)($f['name'] ?? ''));
        if (!$email && !$phone) return ['recorded' => false, 'reason' => 'no email or phone'];
        $dedupe = self::dedupeKey($key);
        if (Db::one('SELECT id FROM tasks WHERE dedupe_key=?', [$dedupe])) return ['recorded' => false, 'reason' => 'already recorded'];
        $assignee = null; // an advisor who forwards their own inquiry keeps it; otherwise the owner of the mailbox LTI reads
        if ($forwardedBy !== '' && $forwardedBy !== mb_strtolower($mailbox)) { $r = Db::one('SELECT id FROM users WHERE LOWER(email)=? AND is_active=1', [mb_strtolower($forwardedBy)]); $assignee = $r ? (int)$r['id'] : null; }
        if (!$assignee && $mailbox !== '') { $r = Db::one('SELECT id FROM users WHERE LOWER(email)=? AND is_active=1', [mb_strtolower($mailbox)]); $assignee = $r ? (int)$r['id'] : null; }
        if (!$assignee) { $r = Db::one("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.code='owner' ORDER BY u.id LIMIT 1"); $assignee = $r ? (int)$r['id'] : null; }
        $contact = $email ? Db::one('SELECT id, first_name, last_name FROM contacts WHERE email=? AND deleted_at IS NULL ORDER BY id LIMIT 1', [$email]) : null;
        if (!$contact && $phone) { $n = Phone::normalize($phone); if ($n['e164']) $contact = Db::one('SELECT k.id, k.first_name, k.last_name FROM contact_phones cp JOIN contacts k ON k.id=cp.contact_id AND k.deleted_at IS NULL WHERE cp.phone_e164=? ORDER BY cp.is_preferred DESC LIMIT 1', [$n['e164']]); }
        $label = $kind === 'consultation' ? 'Consultation request' : 'Inquiry';
        $lines = array_filter([$label . ' from ' . self::SOURCE . ' (' . gmdate('Y-m-d') . ')',
            !empty($f['cruiseType']) ? 'Cruise type: ' . $f['cruiseType'] : null, !empty($f['departure']) ? 'Preferred departure: ' . $f['departure'] : null,
            !empty($f['date']) ? 'Consultation: ' . $f['date'] . (!empty($f['time']) ? ' at ' . $f['time'] : '') : null,
            $phone ? 'Phone: ' . $phone : null, $email ? 'Email: ' . $email : null, !empty($f['message']) ? "Message:\n" . $f['message'] : null]);
        $summary = mb_substr(implode("\n", $lines), 0, 4000);
        $created = false;
        if (!$contact) {
            $parts = preg_split('/\s+/', $name !== '' ? $name : ($email ? strstr($email, '@', true) : 'Website inquiry'), 2);
            $first = mb_substr(ucfirst((string)$parts[0]), 0, 100); $last = isset($parts[1]) ? mb_substr((string)$parts[1], 0, 100) : null;
            $id = Db::insert("INSERT INTO contacts (first_name, last_name, email, phone, contact_type, lead_status, source, notes, assigned_to, created_by, created_at, updated_at, version) VALUES (?,?,?,?,'lead','" . \LTI\Controllers\ContactController::leadActive() . "',?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
                [$first, $last, $email, $phone ? mb_substr($phone, 0, 40) : null, self::SOURCE, $summary, $assignee, $assignee]);
            if ($phone) { try { Phone::syncContactField($id, mb_substr($phone, 0, 40)); } catch (\Throwable $e) { } }
            Events::emit('contact.created', 'contact', $id, null, 'Contact created from a ' . self::SOURCE . ' ' . strtolower($label));
            $contact = ['id' => $id, 'first_name' => $first, 'last_name' => $last]; $created = true;
        }
        $cid = (int)$contact['id']; $who = trim($contact['first_name'] . ' ' . ($contact['last_name'] ?? '')) ?: ($name ?: (string)$email);
        Events::activity('contact', $cid, 'inquiry.received', null, $label . ' from ' . self::SOURCE . (!empty($f['cruiseType']) ? ' · ' . $f['cruiseType'] : '') . (!empty($f['departure']) ? ' · ' . $f['departure'] : ''), ['emailId' => $emailId]);
        if ($emailId) Db::exec('UPDATE emails SET contact_id=? WHERE id=? AND contact_id IS NULL', [$cid, $emailId]);
        $due = (new \DateTime('now', Workflow::agencyTz()))->format('Y-m-d');
        $title = $kind === 'consultation' ? 'Consultation request: ' . $who . (!empty($f['date']) ? ' (' . $f['date'] . (!empty($f['time']) ? ' ' . $f['time'] : '') . ')' : '') : 'Reply to planningourcruise inquiry: ' . $who;
        $task = Db::insert("INSERT INTO tasks (title, description, due_date, priority, status, assigned_to, contact_id, source, dedupe_key, created_by, created_at, updated_at, version) VALUES (?,?,?,'high','todo',?,?,'Inquiry',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
            [mb_substr($title, 0, 255), $summary, $due, $assignee, $cid, $dedupe, $assignee]);
        $notify = array_map('intval', array_column(Db::all("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.code IN ('owner','admin')"), 'id'));
        if ($assignee) $notify[] = $assignee;
        foreach (array_unique($notify) as $uid) Events::notify($uid, 'task_assignment', 'New ' . ($kind === 'consultation' ? 'consultation request' : 'inquiry') . ' from ' . self::SOURCE . ': ' . mb_substr($who, 0, 120), 'contact', $cid, 'event', $dedupe . ':' . $uid);
        return ['recorded' => true, 'contactId' => $cid, 'created' => $created, 'taskId' => $task];
    }
}
