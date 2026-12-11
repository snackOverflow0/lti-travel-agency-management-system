<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Audit, Db, Events, Http, HttpError, Jobs, Mailer, Template, Validate};
/** Outbound email records. Status meanings: draft, queued, sending, accepted (by the SMTP server — not proof of delivery),
 *  failed, unknown (outcome unclear; needs review, never resent automatically), cancelled. There is no simulated inbox. */
final class EmailController {
    private static function scope(array $u): array { if (in_array('contacts.view_all', $u['permissions'] ?? [], true) && in_array('trips.view_all', $u['permissions'] ?? [], true)) return ['1=1', []]; // owners also see replies from unknown senders
        [$cw, $cp] = ContactController::scope($u); [$tw, $tp] = TripController::scope($u);
        return ["(e.created_by=? OR (e.contact_id IS NOT NULL AND EXISTS (SELECT 1 FROM contacts c WHERE c.id=e.contact_id AND $cw)) OR (e.trip_id IS NOT NULL AND EXISTS (SELECT 1 FROM trips t WHERE t.id=e.trip_id AND $tw)))", array_merge([(int)$u['id']], $cp, $tp)]; }
    private static function find(array $u, int $id): array { [$w, $p] = self::scope($u); $r = Db::one("SELECT e.*, u.full_name creator FROM emails e LEFT JOIN users u ON u.id=e.created_by WHERE e.id=? AND $w" . self::live(), array_merge([$id], $p)); if (!$r) throw new HttpError(404, 'Email not found'); return $r; }
    private static function out(array $r, bool $full = false): array {
        if ($full && ($fr = \LTI\AutomationSchedule::freshContent($r))) { $r['subject'] = $fr['subject']; $r['body'] = $fr['body']; $r['__fresh'] = true; } /* 1.11.49 */ if ($full && !empty($r['trip_id'])) $r['body'] = NextVoyageController::fill((int)$r['trip_id'], (string)$r['body']); /* 1.11.53 */
        $label = ['draft' => 'Draft', 'queued' => 'Queued', 'sending' => 'Sending', 'accepted' => 'Accepted by mail server', 'failed' => 'Failed', 'unknown' => 'Outcome unknown — needs review', 'cancelled' => 'Cancelled'];
        $o = ['id' => (int)$r['id'], 'status' => $r['status'], 'statusLabel' => $label[$r['status']] ?? $r['status'], 'to' => $r['to_addr'], 'subject' => $r['subject'], 'contactId' => $r['contact_id'] === null ? null : (int)$r['contact_id'],
            'tripId' => $r['trip_id'] === null ? null : (int)$r['trip_id'], 'bookingId' => $r['booking_id'] === null ? null : (int)$r['booking_id'], 'invoiceId' => $r['invoice_id'] === null ? null : (int)$r['invoice_id'], 'templateId' => $r['template_id'] === null ? null : (int)$r['template_id'],
            'fromWorkflow' => $r['workflow_execution_id'] !== null, 'attempts' => (int)$r['attempts'], 'acceptedAt' => $r['accepted_at'], 'error' => $r['error'], 'createdBy' => $r['creator'] ?? null, 'createdAt' => $r['created_at'], 'version' => (int)$r['version'],
            'direction' => $r['direction'] ?? 'outbound', 'from' => $r['from_addr'] ?? null, 'contactName' => $r['contact_name'] ?? null,
            'deliveryEvidence' => 'Not tracked: “accepted” means the SMTP server took the message; delivery and inbox placement are not verified.'];
        // 1.11.48: an email without a To shows the address that will really be used (the contact's email / the trip's travellers), and says so
        $o['toMissing'] = trim((string)$r['to_addr']) === ''; $o['toFromContact'] = false;
        if ($o['toMissing'] && ($r['direction'] ?? 'outbound') === 'outbound' && in_array($r['status'], ['draft', 'queued', 'failed'], true)) {
            $ce = $r['contact_id'] ? (string)(Db::one('SELECT email FROM contacts WHERE id=? AND deleted_at IS NULL', [(int)$r['contact_id']])['email'] ?? '') : '';
            $res = $r['trip_id'] ? \LTI\AutomationSchedule::recipients((int)$r['trip_id'], $ce !== '' ? $ce : null, true) : ($ce !== '' ? $ce : null);
            if ($res) { $o['to'] = $res; $o['toFromContact'] = true; } }
        if ($full) { $o['body'] = ($o['direction'] === 'inbound' && $r['body'] !== null && \LTI\Mime::looksRaw((string)$r['body'])) ? \LTI\Mime::readable((string)$r['body']) : str_replace(\LTI\ScheduleRules::IDEAS, \LTI\ScheduleRules::ideasLabel(!empty($r['trip_id']) && strpos((string)$r['body'], \LTI\ScheduleRules::IDEAS) !== false && \LTI\ScheduleRules::isLandTrip((int)$r['trip_id'])), (string)$r['body']); /* 1.11.58: "Next Trip Ideas" on a trip that isn't a cruise */ /* 1.11.48: no raw §IDEAS§ */ /* 1.11.11: mail saved before showed raw source */ $o['attemptsLog'] = array_map(function ($a) { return ['attempt' => (int)$a['attempt_no'], 'startedAt' => $a['started_at'], 'finishedAt' => $a['finished_at'], 'result' => $a['result'], 'response' => $a['response']]; }, Db::all('SELECT * FROM email_send_attempts WHERE email_id=? ORDER BY attempt_no', [$r['id']])); }
        return $o;
    }
    public static function linkIds(array $u, array $d): array {
        $o = ['contact_id' => null, 'trip_id' => null, 'booking_id' => null, 'invoice_id' => null];
        if (!empty($d['contactId'])) $o['contact_id'] = (int)ContactController::find($u, (int)$d['contactId'])['id'];
        if (!empty($d['tripId'])) $o['trip_id'] = (int)TripController::findRow($u, (int)$d['tripId'])['id'];
        if (!empty($d['bookingId'])) { $b = Db::one('SELECT id, trip_id FROM bookings WHERE id=?', [(int)$d['bookingId']]); if (!$b) throw new HttpError(422, Validate::MSG, ['bookingId' => 'Unknown booking']); TripController::findRow($u, (int)$b['trip_id']); $o['booking_id'] = (int)$b['id']; }
        if (!empty($d['invoiceId'])) { Auth::require('finance.view'); $o['invoice_id'] = (int)InvoiceController::find($u, (int)$d['invoiceId'])['id']; }
        return $o;
    }
    public static function list(): array {
        $u = Auth::require('email.send'); [$w, $p] = self::scope($u); $where = [$w]; if (self::live() !== '') $where[] = 'e.deleted_at IS NULL';
        if (($s = (string)($_GET['status'] ?? '')) !== '') { Validate::enum(['s' => $s], 's', ['draft', 'queued', 'sending', 'accepted', 'failed', 'unknown', 'cancelled']); $where[] = 'e.status=?'; $p[] = $s; }
        if (($dir = (string)($_GET['direction'] ?? '')) === 'inbound' || $dir === 'outbound') { $where[] = 'e.direction=?'; $p[] = $dir; }
        foreach (['contactId' => 'e.contact_id', 'tripId' => 'e.trip_id', 'bookingId' => 'e.booking_id'] as $k => $c) if (($v = (int)($_GET[$k] ?? 0)) > 0) { $where[] = "$c=?"; $p[] = $v; }
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $l = '%' . addcslashes($q, '%_\\') . '%'; $where[] = '(e.subject LIKE ? OR e.to_addr LIKE ? OR e.from_addr LIKE ?)'; array_push($p, $l, $l, $l); }
        /* 1.11.11: the Emails tab (inbox=1) shows only mail from traveladvisor.pro and planningourcruise.com inquiries; client replies stay on the contact and trip */
        if (!empty($_GET['inbox'])) $where[] = "(e.direction='outbound' OR e.from_addr LIKE '%@traveladvisor.pro' OR e.from_addr LIKE '%.traveladvisor.pro' OR e.from_addr LIKE '%formsubmit.co' OR e.subject LIKE '%PlanningOurCruise%' OR e.subject LIKE '%Consultation Request from%' OR e.from_addr LIKE '%planningourcruise.com' OR e.from_addr LIKE '%viking.com' OR e.from_addr LIKE '%vikingcruises.com' OR e.from_addr LIKE '%vikingrivercruises.com')";
        $page = max(1, (int)($_GET['page'] ?? 1)); $per = min(200, max(1, (int)($_GET['perPage'] ?? 50))); $sql = implode(' AND ', $where);
        return ['transport' => Mailer::status() + ['password' => null], 'total' => (int)Db::one("SELECT COUNT(*) n FROM emails e WHERE $sql", $p)['n'],
            'items' => array_map([self::class, 'out'], Db::all("SELECT e.*, u.full_name creator, CONCAT_WS(' ', c.first_name, c.last_name) contact_name FROM emails e LEFT JOIN users u ON u.id=e.created_by LEFT JOIN contacts c ON c.id=e.contact_id WHERE $sql ORDER BY e.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $p))];
    }
    public static function get(array $pa): array { $u = Auth::require('email.send'); $o = self::out(self::find($u, (int)$pa['id']), true);
        if (preg_match('/^\s*(###\s|!\[)/m', (string)($o['body'] ?? ''))) $o['bodyHtml'] = \LTI\Template::html((string)$o['body']); // 1.11.55: Next Voyage ideas (photos, headings) shown as the client sees them
        return ['email' => $o]; }
    private static function fields(array $u, array $d, ?array $cur): array {
        if ($cur) $d = array_merge(['contactId' => $cur['contact_id'], 'tripId' => $cur['trip_id'], 'bookingId' => $cur['booking_id'], 'invoiceId' => $cur['invoice_id'], 'to' => $cur['to_addr'], 'subject' => $cur['subject'], 'body' => $cur['body'], 'templateId' => $cur['template_id']], $d);
        $ids = self::linkIds($u, $d); $to = Validate::str($d, 'to', 500);
        if (!$to && $ids['contact_id']) $to = (string)(Db::one('SELECT email FROM contacts WHERE id=?', [$ids['contact_id']])['email'] ?? '');
        if ($to) foreach (explode(',', $to) as $a) if (!filter_var(trim($a), FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $a)) throw new HttpError(422, Validate::MSG, ['to' => 'Enter valid email addresses separated by commas']);
        if ($to && count(explode(',', $to)) > 10) throw new HttpError(422, Validate::MSG, ['to' => 'At most 10 recipients']);
        $tpl = null; $subject = Validate::str($d, 'subject', 255); $body = Validate::str($d, 'body', 20000); if ($body !== null) $body = str_replace(\LTI\ScheduleRules::IDEAS_LABEL, \LTI\ScheduleRules::IDEAS, $body); /* the friendly line goes back to the token the Next Voyage picker fills */
        if (!empty($d['templateId'])) { $tpl = Db::one("SELECT * FROM email_templates WHERE id=? AND status='active'", [(int)$d['templateId']]); if (!$tpl) throw new HttpError(422, Validate::MSG, ['templateId' => 'Unknown or archived template']); $subject = $subject ?? $tpl['subject']; $body = $body ?? $tpl['body']; }
        if ($subject !== null && preg_match('/[\r\n]/', $subject)) throw new HttpError(422, Validate::MSG, ['subject' => 'The subject must be a single line']);
        foreach (['subject' => $subject, 'body' => $body] as $k => $v) if ($v !== null && ($bad = Template::validate($v))) throw new HttpError(422, 'Unknown or unsafe placeholders: ' . implode(', ', $bad), [$k => 'Use only the listed variables']);
        return $ids + ['to_addr' => $to ?: null, 'subject' => $subject, 'body' => $body, 'template_id' => $tpl ? (int)$tpl['id'] : null];
    }
    public static function create(): array { $u = Auth::require('email.send'); $f = self::fields($u, Http::body(), null);
        $id = Db::insert("INSERT INTO emails (direction, status, to_addr, subject, body, contact_id, trip_id, booking_id, invoice_id, template_id, created_by, created_at, updated_at, version) VALUES ('outbound','draft',?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
            [$f['to_addr'], $f['subject'], $f['body'], $f['contact_id'], $f['trip_id'], $f['booking_id'], $f['invoice_id'], $f['template_id'], (int)$u['id']]); /* the draft was just created by this user: read it back by id (a scope check here returned 404 for some new drafts) */
        $row = $id ? Db::one('SELECT e.*, u.full_name creator FROM emails e LEFT JOIN users u ON u.id=e.created_by WHERE e.id=? AND e.created_by=?', [$id, (int)$u['id']]) : null; return ['email' => self::out($row ?: self::find($u, $id), true)]; }
    /** 1.11.48: POST /emails/{id}/duplicate: a new draft with the same recipient, subject, text and attachments (for "Resend" and "Duplicate & edit"). */
    public static function duplicate(array $pa): array { $u = Auth::require('email.send'); $e = self::find($u, (int)$pa['id']);
        if (($e['direction'] ?? 'outbound') !== 'outbound') throw new HttpError(422, 'Only emails you sent can be duplicated');
        $o = self::out($e); $to = trim((string)$e['to_addr']) !== '' ? $e['to_addr'] : ($o['toFromContact'] ? $o['to'] : null);
        if ($fr = \LTI\AutomationSchedule::freshContent($e)) { $e['subject'] = $fr['subject']; $e['body'] = $fr['body']; } /* 1.11.49: a resend carries the current text */ $e['body'] = NextVoyageController::fill($e['trip_id'] ? (int)$e['trip_id'] : null, (string)$e['body']); /* 1.11.53 */
        $id = Db::insert("INSERT INTO emails (direction, status, to_addr, subject, body, contact_id, trip_id, booking_id, invoice_id, template_id, created_by, created_at, updated_at, version) VALUES ('outbound','draft',?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
            [$to, $e['subject'], $e['body'], $e['contact_id'], $e['trip_id'], $e['booking_id'], $e['invoice_id'], $e['template_id'], (int)$u['id']]);
        if (\LTI\Attachments::enabled()) Db::exec('INSERT IGNORE INTO email_attachments (email_id, document_id, created_at) SELECT ?, document_id, UTC_TIMESTAMP() FROM email_attachments WHERE email_id=?', [$id, (int)$e['id']]);
        Audit::log((int)$u['id'], 'email.duplicated', 'email', $id, ['from' => (int)$e['id']]);
        return ['email' => self::out(Db::one('SELECT e.*, u.full_name creator FROM emails e LEFT JOIN users u ON u.id=e.created_by WHERE e.id=?', [$id]), true)]; }
    public static function update(array $pa): array { $u = Auth::require('email.send'); $cur = self::find($u, (int)$pa['id']); $d = Http::body();
        if ($cur['status'] === 'queued') return self::updateQueued($u, $cur, $d); /* 1.11.60: a scheduled email can be edited until it is sent */
        if ($cur['status'] !== 'draft') throw new HttpError(409, 'Only drafts and scheduled emails that have not gone out can be edited');
        if (isset($d['version']) && (int)$d['version'] !== (int)$cur['version']) throw new HttpError(409, 'This draft was changed elsewhere. Reload and try again.'); $f = self::fields($u, $d, $cur);
        if ((string)$f['subject'] !== (string)$cur['subject'] || (string)$f['body'] !== (string)$cur['body']) Audit::log((int)$u['id'], 'email.edited', 'email', (int)$cur['id']); /* 1.11.49: an edited email keeps its text */
        Db::exec('UPDATE emails SET to_addr=?, subject=?, body=?, contact_id=?, trip_id=?, booking_id=?, invoice_id=?, template_id=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$f['to_addr'], $f['subject'], $f['body'], $f['contact_id'], $f['trip_id'], $f['booking_id'], $f['invoice_id'], $f['template_id'], $cur['id']]);
        return ['email' => self::out(self::find($u, (int)$cur['id']), true)]; }
    /** 1.11.60: PUT on a scheduled (queued) email: only the subject and the message change; it stays scheduled for the same date.
     *  The edited text is kept as written (the automation no longer rebuilds it), and it is refused if it would go out with a blank. */
    private static function updateQueued(array $u, array $cur, array $d): array {
        if (isset($d['version']) && (int)$d['version'] !== (int)$cur['version']) throw new HttpError(409, 'This email was changed elsewhere. Reload and try again.');
        $subject = trim((string)($d['subject'] ?? $cur['subject'])); $body = (string)($d['body'] ?? $cur['body']); $body = str_replace(\LTI\ScheduleRules::IDEAS_LABEL, \LTI\ScheduleRules::IDEAS, $body);
        if ($subject === '' || trim($body) === '') throw new HttpError(422, 'Add a subject and a message', ['body' => 'Required']);
        if (mb_strlen($subject) > 255 || mb_strlen($body) > 20000) throw new HttpError(422, 'The subject or message is too long', ['body' => 'Too long']);
        $tid = $cur['trip_id'] ? (int)$cur['trip_id'] : null; $cid = $cur['contact_id'] ? (int)$cur['contact_id'] : null;
        $sb = \LTI\Template::fromTern($subject . "\n" . $body);
        if (strpos($sb, \LTI\ScheduleRules::IDEAS) === false && ($bl = \LTI\Template::blanks(\LTI\Template::knownOut(preg_replace('/\{\{[^}]*\}\}/', '', $sb), $tid, $cid)))) throw new HttpError(422, 'Replace ' . implode(', ', array_slice($bl, 0, 4)) . ' with real text first', ['body' => 'Unfilled placeholder']);
        $ctx = Template::context($cid, $tid, $cur['booking_id'] ? (int)$cur['booking_id'] : null, $cur['invoice_id'] ? (int)$cur['invoice_id'] : null);
        [$s2, $m1] = Template::render(Template::fromTern($subject), $ctx); [$b2, $m2] = Template::render(Template::fromTern($body), $ctx);
        if ($m = array_values(array_unique(array_merge($m1, $m2)))) throw new HttpError(422, 'This trip has no value for: ' . implode(', ', array_map(function ($k) { return Template::VARS[$k] ?? $k; }, $m)) . '. Take it out of the text, or add it to the trip first.', ['body' => 'Missing variable values']);
        if (!Db::exec("UPDATE emails SET subject=?, body=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=? AND status='queued'", [str_replace(["\r", "\n"], ' ', $s2), $b2, (int)$cur['id']])) throw new HttpError(409, 'This email has just been sent or stopped, so it can no longer be edited');
        if ((string)$s2 !== (string)$cur['subject'] || (string)$b2 !== (string)$cur['body']) Audit::log((int)$u['id'], 'email.edited', 'email', (int)$cur['id'], ['while' => 'scheduled']);
        if ($cur['contact_id']) Events::activity('contact', (int)$cur['contact_id'], 'email.edited', (int)$u['id'], 'Scheduled email edited: ' . mb_substr($s2, 0, 160), ['emailId' => (int)$cur['id']]);
        return ['email' => self::out(self::find($u, (int)$cur['id']), true)]; }
    /** Render placeholders, freeze the final text and queue a single send job (dedupe per message). */
    public static function queue(array $pa): array {
        $u = Auth::require('email.send');
        Db::tx(function () use ($u, $pa) { $e = self::find($u, (int)$pa['id']); if ($e['status'] !== 'draft') throw new HttpError(409, 'Only drafts can be queued');
            if ($fr = \LTI\AutomationSchedule::freshContent($e)) { Db::exec('UPDATE emails SET subject=?, body=? WHERE id=?', [$fr['subject'], $fr['body'], (int)$e['id']]); $e['subject'] = $fr['subject']; $e['body'] = $fr['body']; } /* 1.11.49: the current text */
            if (($nb = NextVoyageController::fill($e['trip_id'] ? (int)$e['trip_id'] : null, (string)$e['body'])) !== (string)$e['body']) { Db::exec('UPDATE emails SET body=? WHERE id=?', [$nb, (int)$e['id']]); $e['body'] = $nb; } /* 1.11.53: picked ideas, also in a Resend copy */
            if (!$e['to_addr']) { $o = self::out($e); if (!empty($o['toFromContact'])) { Db::exec('UPDATE emails SET to_addr=? WHERE id=?', [$o['to'], (int)$e['id']]); $e['to_addr'] = $o['to']; } } /* 1.11.48: the address shown is the one used */
            if (!$e['to_addr']) throw new HttpError(422, Validate::MSG, ['to' => 'Add a recipient']); if (!$e['subject'] || !$e['body']) throw new HttpError(422, 'Add a subject and a message');
            if (preg_match('/\[Fill in:[^\]]*\]/', $e['subject'] . ' ' . $e['body'], $mm)) throw new HttpError(422, 'Replace ' . $mm[0] . ' with real text before sending', ['body' => 'Unfilled placeholder']);
            $sb = \LTI\Template::fromTern($e['subject'] . "\n" . $e['body']); if ($bl = \LTI\Template::blanks(\LTI\Template::knownOut(preg_replace('/\{\{[^}]*\}\}/', '', $sb), $e['trip_id'] ? (int)$e['trip_id'] : null, $e['contact_id'] ? (int)$e['contact_id'] : null))) throw new HttpError(422, 'Replace ' . implode(', ', array_slice($bl, 0, 4)) . ' with real text before sending', ['body' => 'Unfilled placeholder']);
            $ctx = Template::context($e['contact_id'] ? (int)$e['contact_id'] : null, $e['trip_id'] ? (int)$e['trip_id'] : null, $e['booking_id'] ? (int)$e['booking_id'] : null, $e['invoice_id'] ? (int)$e['invoice_id'] : null);
            [$s, $m1] = Template::render($e['subject'], $ctx); [$b, $m2] = Template::render($e['body'], $ctx); if ($m = array_values(array_unique(array_merge($m1, $m2)))) throw new HttpError(422, 'Missing values for: ' . implode(', ', $m) . '. Link the related record or edit the text.', ['body' => 'Missing variable values']);
            if (!Db::exec("UPDATE emails SET status='queued', subject=?, body=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=? AND status='draft'", [str_replace(["\r", "\n"], ' ', $s), $b, $e['id']])) throw new HttpError(409, 'Already queued');
            Jobs::enqueue('email.send', ['emailId' => (int)$e['id']], null, 'email:' . $e['id'], 3);
            if ($e['contact_id']) Events::activity('contact', (int)$e['contact_id'], 'email.queued', (int)$u['id'], 'Email queued: ' . mb_substr($s, 0, 160), ['emailId' => (int)$e['id']]);
            \LTI\AutomationSchedule::completeReview((int)$e['id']);
            Audit::log((int)$u['id'], 'email.queued', 'email', $e['id']); });
        return self::get($pa);
    }
    public static function cancel(array $pa): array { $u = Auth::require('email.send'); $e = self::find($u, (int)$pa['id']);
        if (!Db::exec("UPDATE emails SET status='cancelled', updated_at=UTC_TIMESTAMP() WHERE id=? AND status IN ('draft','queued')", [$e['id']])) throw new HttpError(409, 'Only drafts and queued messages can be cancelled');
        Db::exec("UPDATE scheduled_jobs SET status='cancelled', updated_at=UTC_TIMESTAMP() WHERE dedupe_key=? AND status='pending'", ['email:' . $e['id']]); Audit::log((int)$u['id'], 'email.cancelled', 'email', $e['id']); return self::get($pa); }
    /* ---- 1.11.14: delete emails (kept in the database with a deleted date; hidden everywhere in LTI) ---- */
    private static function live(): string { return Db::hasColumn('emails', 'deleted_at') ? ' AND e.deleted_at IS NULL' : ''; }
    private static function softDelete(array $u, array $e): void {
        if ($e['status'] === 'sending') throw new HttpError(409, 'This email is being sent right now. Try again in a minute.');
        Db::exec('UPDATE emails SET deleted_at=UTC_TIMESTAMP(), deleted_by=?, status=IF(status IN (\'draft\',\'queued\',\'scheduled\'), \'cancelled\', status), updated_at=UTC_TIMESTAMP() WHERE id=? AND deleted_at IS NULL', [(int)$u['id'], $e['id']]);
        Db::exec("UPDATE scheduled_jobs SET status='cancelled', updated_at=UTC_TIMESTAMP() WHERE dedupe_key=? AND status='pending'", ['email:' . $e['id']]);
        if (!empty($e['plan_key'])) Db::exec("UPDATE tasks SET status='archived', updated_at=UTC_TIMESTAMP(), version=version+1 WHERE dedupe_key=? AND status NOT IN ('completed','archived')", [mb_substr($e['plan_key'] . ':review', 0, 190)]);
        Audit::log((int)$u['id'], 'email.deleted', 'email', (int)$e['id'], ['subject' => mb_substr((string)$e['subject'], 0, 120)]);
    }
    public static function delete(array $pa): array { $u = Auth::require('email.send'); if (self::live() === '') throw new HttpError(409, 'Apply the database updates first (Back office › Settings › System check) to delete emails');
        self::softDelete($u, self::find($u, (int)$pa['id'])); return ['ok' => true, 'deleted' => 1]; }
    public static function deleteMany(): array { $u = Auth::require('email.send'); if (self::live() === '') throw new HttpError(409, 'Apply the database updates first (Back office › Settings › System check) to delete emails');
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)(Http::body()['ids'] ?? []))))); if (!$ids) throw new HttpError(422, 'Choose at least one email'); if (count($ids) > 500) throw new HttpError(422, 'Delete at most 500 emails at a time');
        $n = 0; $skipped = 0; foreach ($ids as $id) { try { self::softDelete($u, self::find($u, $id)); $n++; } catch (HttpError $e) { $skipped++; } }
        return ['ok' => true, 'deleted' => $n, 'skipped' => $skipped]; }
    /** A person who has checked the outcome of an "unknown" send records it; there is no automatic resend. */
    public static function resolve(array $pa): array { $u = Auth::require('email.send'); $e = self::find($u, (int)$pa['id']); $d = Http::body(); $o = Validate::enum($d, 'outcome', ['accepted', 'failed']); $note = Validate::str($d, 'note', 255, true);
        if ($e['status'] !== 'unknown' || !$o) throw new HttpError(409, 'Only messages with an unknown outcome can be resolved');
        Db::exec('UPDATE emails SET status=?, error=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [$o, 'Resolved by ' . $u['full_name'] . ': ' . $note, $e['id']]); Audit::log((int)$u['id'], 'email.resolved', 'email', $e['id'], ['outcome' => $o]); return self::get($pa); }
}
