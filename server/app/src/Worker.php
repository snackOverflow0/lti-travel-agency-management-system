<?php
declare(strict_types=1);
namespace LTI;
/** One scheduler tick: recover abandoned jobs, turn new events into workflow executions, scan date triggers hourly, then run due jobs. */
final class Worker {
    public static function tick(string $source, int $maxJobs = 50, int $maxSeconds = 50): array {
        try { \LTI\Controllers\AdminController::autoTernImport(); \LTI\Controllers\AdminController::shareImportedLibrary(); \LTI\AutoImport::tick(); \LTI\AutoImport::extras(); \LTI\AutomationSchedule::regenerateOnce(); \LTI\VikingSop::migrateOnce(); \LTI\DataImport::mergeDuplicateItineraries(); \LTI\Controllers\BookingController::estimateMissing(); \LTI\DataImport::placeInFolders(); \LTI\TernWorkflows::auto(); \LTI\ImapFetcher::tick(); \LTI\CalendarSync::tick(); \LTI\Controllers\IntegrationController::phonecomTick(); \LTI\TaskAutoComplete::tick(); \LTI\Controllers\AdminController::convertPlaceholderBookings(); Session::gc();
              Db::exec('DELETE FROM idempotency_keys WHERE created_at < UTC_TIMESTAMP() - INTERVAL 2 DAY'); } catch (\Throwable $e) { error_log('[LTI] auto setup: ' . $e->getMessage()); }
        $worker = substr(gethostname() ?: 'host', 0, 30) . ':' . getmypid() . ':' . bin2hex(random_bytes(3)); $start = time();
        $rid = Db::insert('INSERT INTO scheduler_runs (source, worker, started_at) VALUES (?,?,UTC_TIMESTAMP())', [$source, $worker]);
        $out = ['recovered' => 0, 'events' => 0, 'jobs' => 0, 'errors' => 0];
        try {
            $out['recovered'] = Jobs::recoverAbandoned() + self::requeueOrphanEmails(); try { $out['detached'] = Attachments::cleanupNotAllowed(); } catch (\Throwable $x) { error_log('[LTI] attachment cleanup: ' . $x->getMessage()); } $out['events'] = Workflow::processEvents();
            try { if ((int)gmdate('i') % 15 < 5) TaskReminders::run(); } catch (\Throwable $e) { error_log('[LTI] task reminders: ' . $e->getMessage()); }
            Jobs::enqueue('workflow.scan', [], null, 'scan:' . gmdate('YmdH'), 2);
            while ($out['jobs'] < $maxJobs && time() - $start < $maxSeconds && ($j = Jobs::claim($worker))) {
                $out['jobs']++;
                try { $msg = self::handle($j); if ($msg !== '__handled__') Jobs::complete($j, $msg); }
                catch (\Throwable $e) { $out['errors']++; error_log('[LTI worker] job ' . $j['id'] . ' ' . $j['job_type'] . ': ' . Jobs::redact($e->getMessage())); Jobs::fail($j, $e->getMessage(), true); }
            }
        } catch (\Throwable $e) { Db::exec('UPDATE scheduler_runs SET error=? WHERE id=?', [mb_substr(Jobs::redact($e->getMessage()), 0, 255), $rid]); throw $e; }
        finally { Db::exec('UPDATE scheduler_runs SET finished_at=UTC_TIMESTAMP(), events_processed=?, jobs_processed=?, recovered=? WHERE id=?', [$out['events'], $out['jobs'], $out['recovered'], $rid]); }
        return $out;
    }
    private static function handle(array $j): ?string {
        $p = json_decode($j['payload_json'], true) ?: [];
        switch ($j['job_type']) {
            case 'workflow.run': $r = Workflow::run((int)$p['executionId']); return 'Execution ' . $p['executionId'] . ': ' . $r['status'];
            case 'workflow.scan': $n = Workflow::scanDates(); $p = AutomationSchedule::scanTrips(); return $n . ' date-based executions scheduled, ' . $p . ' cruise trips scheduled';
            case 'followup.run': return self::followup((int)$p['followupId']);
            case 'email.send': return self::sendEmail($j, (int)$p['emailId']);
            case 'callback.remind': return \LTI\Controllers\CallbackController::runReminder((int)$p['callbackId'], (int)$p['rev']);
            default: throw new \RuntimeException('Unknown job type ' . $j['job_type']);
        }
    }
    private static function followup(int $id): string {
        $f = Db::one('SELECT * FROM scheduled_followups WHERE id=?', [$id]); if (!$f || $f['status'] !== 'pending') return 'Follow-up not pending';
        $p = json_decode($f['payload_json'], true) ?: []; $links = Workflow::links($f['entity_type'], Workflow::entity($f['entity_type'], (int)$f['entity_id']));
        if ($f['action'] === 'create_task') { Db::exec("INSERT IGNORE INTO tasks (title, due_date, priority, status, assigned_to, trip_id, contact_id, booking_id, invoice_id, source, dedupe_key, created_by, created_at, updated_at, version) VALUES (?,?,'normal','todo',?,?,?,?,?,'Scheduled follow-up',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
                [mb_substr((string)$p['text'], 0, 255), Workflow::agencyToday(), $f['assigned_to'], $links['trip_id'], $links['contact_id'], $links['booking_id'], $links['invoice_id'], 'fu:' . $id, $f['created_by']]);
            if ($f['assigned_to']) Events::notify((int)$f['assigned_to'], 'task_assignment', 'Follow-up due: ' . mb_substr((string)$p['text'], 0, 200), 'task', (int)(Db::one('SELECT id FROM tasks WHERE dedupe_key=?', ['fu:' . $id])['id']), 'followup', 'fu:' . $id . ':n'); }
        elseif ($f['action'] === 'notify' && $f['assigned_to']) Events::notify((int)$f['assigned_to'], 'workflow', mb_substr((string)$p['text'], 0, 255), $f['entity_type'], (int)$f['entity_id'], 'followup', 'fu:' . $id . ':n');
        elseif ($f['action'] === 'queue_email') throw new \RuntimeException('Email follow-ups are created through workflows with a template');
        Db::exec("UPDATE scheduled_followups SET status='completed', executed_at=UTC_TIMESTAMP(), result='Done' WHERE id=?", [$id]);
        Events::activity($f['entity_type'], (int)$f['entity_id'], 'followup.executed', null, 'Scheduled follow-up ran: ' . mb_substr((string)$p['text'], 0, 180));
        return 'Follow-up ' . $id . ' done';
    }
    /** Sends at most once per message: the message is moved to "sending" before contacting SMTP; an unclear outcome becomes "unknown" for review. */
    private static function sendEmail(array $j, int $id): string {
        $e = Db::one('SELECT * FROM emails WHERE id=?', [$id]); if (!$e) return 'Email no longer exists';
        if ($e['status'] === 'sending') { Db::exec("UPDATE emails SET status='unknown', error='A previous attempt did not finish; delivery outcome unknown. Review before resending.', updated_at=UTC_TIMESTAMP() WHERE id=? AND status='sending'", [$id]); return 'Previous attempt unfinished; marked unknown (not resent)'; }
        if ($e['status'] !== 'queued') return 'Email is ' . $e['status'] . '; nothing to send';
        // 1.11.41: automation emails of an archived, cancelled or deleted trip never go out
        if ($e['trip_id'] && (!empty($e['plan_key']) || !empty($e['workflow_execution_id']))) { $tr = Db::one('SELECT status, archived_at, deleted_at FROM trips WHERE id=?', [(int)$e['trip_id']]);
            if (!$tr || $tr['deleted_at'] || $tr['archived_at'] || in_array($tr['status'], ['Archived', 'Cancelled'], true)) { AutomationSchedule::stopTrip((int)$e['trip_id'], 'the trip is archived or cancelled'); return 'Trip archived or cancelled; automation stopped'; } }
        if (VikingSop::annivBlocked($e)) { Db::exec("UPDATE emails SET status='cancelled', error='Skipped: The client has a new trip: no anniversary email', updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=? AND status='queued'", [$id]); return 'Anniversary skipped: the client has a new trip'; } // 1.11.61
        if ($fr = AutomationSchedule::freshContent($e)) { Db::exec('UPDATE emails SET subject=?, body=? WHERE id=?', [$fr['subject'], $fr['body'], $id]); $e['subject'] = $fr['subject']; $e['body'] = $fr['body']; } // 1.11.49: sent with the current text
        if (!empty($e['trip_id']) && ($nb = \LTI\Controllers\NextVoyageController::fill((int)$e['trip_id'], (string)$e['body'])) !== (string)$e['body']) { Db::exec('UPDATE emails SET body=? WHERE id=?', [$nb, $id]); $e['body'] = $nb; } /* 1.11.53: picked Next Voyage ideas */
        // Last check before anything leaves: fill any placeholder still in the text from the linked records; if a blank remains,
        // hold the email as a draft with a "Review and send" task instead of sending "[Departure Date]" to a client.
        $ctx = Template::context($e['contact_id'] ? (int)$e['contact_id'] : null, $e['trip_id'] ? (int)$e['trip_id'] : null, $e['booking_id'] ? (int)$e['booking_id'] : null, $e['invoice_id'] ? (int)$e['invoice_id'] : null);
        [$fs, $m1] = Template::render((string)$e['subject'], $ctx); [$fb, $m2] = Template::render((string)$e['body'], $ctx); $fs = str_replace(["\r", "\n"], ' ', $fs);
        $gaps = array_values(array_unique(array_merge(array_map(function ($k) { return Template::VARS[$k] ?? $k; }, array_merge($m1, $m2)), Template::blanks(Template::knownOut($fs . "\n" . $fb, $e['trip_id'] ? (int)$e['trip_id'] : null, $e['contact_id'] ? (int)$e['contact_id'] : null)))));
        if ($gaps) { $why = 'Needs ' . implode(', ', array_slice($gaps, 0, 5)) . ' filled in before it can be sent';
            Db::exec("UPDATE emails SET status='draft', error=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=? AND status='queued'", [mb_substr($why, 0, 255), $id]);
            $owner = $e['trip_id'] ? (int)(Db::one('SELECT owner_id FROM trips WHERE id=?', [(int)$e['trip_id']])['owner_id'] ?? 0) : 0; $owner = $owner ?: (int)$e['created_by'];
            $dk = mb_substr((!empty($e['plan_key']) ? $e['plan_key'] : 'email:' . $id) . ':review', 0, 190);
            Db::exec("INSERT IGNORE INTO tasks (title, description, due_date, priority, status, assigned_to, trip_id, contact_id, booking_id, source, dedupe_key, created_by, created_at, updated_at, version) VALUES (?,?,?,'normal','todo',?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
                [mb_substr('Review and send: ' . $fs, 0, 255), $why . '. Open it in Emails, fill in the blanks, then queue it.', gmdate('Y-m-d'), $owner ?: null, $e['trip_id'], $e['contact_id'], $e['booking_id'], 'Automation check', $dk, $e['created_by']]);
            if ($owner) Events::notify($owner, 'automation', 'Held for review (blanks): ' . mb_substr($fs, 0, 150), 'email', $id, 'automation', 'email-held:' . $id);
            return 'Held as draft: ' . $why; }
        if ($fs !== (string)$e['subject'] || $fb !== (string)$e['body']) { Db::exec('UPDATE emails SET subject=?, body=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [$fs, $fb, $id]); $e['subject'] = $fs; $e['body'] = $fb; }
        // Emails from an approved automation schedule wait for Back office › Email setup instead of failing; checked again every hour.
        if (!Mailer::configured() && !empty($e['plan_key'])) { Db::exec("UPDATE scheduled_jobs SET status='pending', run_at=UTC_TIMESTAMP() + INTERVAL 60 MINUTE, attempts=GREATEST(attempts-1,0), locked_by=NULL, locked_until=NULL, last_error='Waiting for Back office › Email setup', updated_at=UTC_TIMESTAMP() WHERE id=?", [$j['id']]); return '__handled__'; }
        if (!Mailer::configured()) { Db::exec("UPDATE emails SET status='failed', error='Email transport is not configured on this server. The message was not sent.', updated_at=UTC_TIMESTAMP() WHERE id=? AND status='queued'", [$id]);
            Events::activity('contact', (int)$e['contact_id'], 'email.failed', null, 'Email not sent (no email transport configured): ' . mb_substr((string)$e['subject'], 0, 120)); return 'Transport not configured; marked failed'; }
        $max = (int)(Mailer::status()['maxPerHour']); $sent = (int)Db::one("SELECT COUNT(*) n FROM email_send_attempts WHERE started_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR", [])['n'];
        if ($sent >= $max) { Db::exec("UPDATE scheduled_jobs SET status='pending', run_at=UTC_TIMESTAMP() + INTERVAL 10 MINUTE, attempts=GREATEST(attempts-1,0), locked_by=NULL, locked_until=NULL, last_error='Hourly send limit reached; deferred', updated_at=UTC_TIMESTAMP() WHERE id=?", [$j['id']]); return '__handled__'; }
        if (!Db::exec("UPDATE emails SET status='sending', attempts=attempts+1, updated_at=UTC_TIMESTAMP() WHERE id=? AND status='queued'", [$id])) return 'Another worker took this email';
        $n = (int)Db::one('SELECT attempts FROM emails WHERE id=?', [$id])['attempts']; $aid = Db::insert("INSERT INTO email_send_attempts (email_id, attempt_no, job_id, transport, started_at) VALUES (?,?,?,'smtp',UTC_TIMESTAMP())", [$id, $n, $j['id']]);
        // 1.11.33: automation emails go to every traveller on the trip with an email (unless turned off on the booking)
        try { if (!empty($e['plan_key']) && strpos((string)$e['plan_key'], 'plan:') === 0 && !empty($e['trip_id'])) { $all = true;
                if (!empty($e['booking_id']) && ($bk = Db::one('SELECT details_json FROM bookings WHERE id=?', [(int)$e['booking_id']]))) { $bj = json_decode((string)($bk['details_json'] ?? ''), true) ?: []; $all = ($bj['emailAll'] ?? true) !== false; }
                $first = trim(explode(',', (string)$e['to_addr'])[0]); $to2 = AutomationSchedule::recipients((int)$e['trip_id'], $first !== '' ? $first : null, $all);
                if ($to2 && $to2 !== (string)$e['to_addr']) { Db::exec('UPDATE emails SET to_addr=? WHERE id=?', [$to2, $id]); $e['to_addr'] = $to2; } } } catch (\Throwable $x) { error_log('[LTI] recipients: ' . $x->getMessage()); }
        try { Attachments::auto($e); } catch (\Throwable $x) { error_log('[LTI] attachments: ' . $x->getMessage()); }
        $r = Mailer::send($e);
        Db::exec('UPDATE email_send_attempts SET finished_at=UTC_TIMESTAMP(), result=?, response=? WHERE id=?', [$r['result'], mb_substr($r['response'], 0, 255), $aid]);
        $cid = (int)$e['contact_id'];
        if ($r['result'] === 'accepted') { Db::exec("UPDATE emails SET status='accepted', accepted_at=UTC_TIMESTAMP(), sent_at=UTC_TIMESTAMP(), transport_message_id=?, error=NULL, updated_at=UTC_TIMESTAMP() WHERE id=?", [$r['messageId'], $id]);
            AutomationSchedule::completeReview($id); try { AutomationSchedule::emailSent($id); } catch (\Throwable $x) { error_log('[LTI notify] ' . $x->getMessage()); }
            if ($cid) Events::activity('contact', $cid, 'email.accepted', null, 'Email accepted by the mail server: ' . mb_substr((string)$e['subject'], 0, 140), ['emailId' => $id]); return 'Accepted by SMTP server'; }
        if ($r['result'] === 'failed' && (int)$j['attempts'] < (int)$j['max_attempts']) { Db::exec("UPDATE emails SET status='queued', error=?, updated_at=UTC_TIMESTAMP() WHERE id=?", [mb_substr($r['response'], 0, 255), $id]); Jobs::fail($j, 'Send failed (will retry): ' . $r['response'], true); return '__handled__'; }
        Db::exec('UPDATE emails SET status=?, error=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [$r['result'], mb_substr($r['response'], 0, 255), $id]);
        if ($cid) Events::activity('contact', $cid, 'email.' . $r['result'], null, ($r['result'] === 'unknown' ? 'Email outcome unknown (needs review): ' : 'Email failed: ') . mb_substr((string)$e['subject'], 0, 120), ['emailId' => $id]);
        Jobs::fail($j, 'Send ' . $r['result'] . ': ' . $r['response'], false, true); return '__handled__';
    }
    /** Queued emails whose send job was lost (for example after a worker was cut off) get a new send job, so none stays "queued" forever. */
    private static function requeueOrphanEmails(): int { $n = 0; $due = Db::hasColumn('emails', 'scheduled_at') ? ' AND (e.scheduled_at IS NULL OR e.scheduled_at <= UTC_TIMESTAMP())' : '';
        foreach (Db::all("SELECT e.id FROM emails e WHERE e.status='queued' AND e.updated_at < UTC_TIMESTAMP() - INTERVAL 10 MINUTE$due AND NOT EXISTS (SELECT 1 FROM scheduled_jobs j WHERE j.job_type='email.send' AND j.status IN ('pending','running') AND j.payload_json LIKE CONCAT('%\"emailId\":', e.id, '}%')) ORDER BY e.id LIMIT 20") as $e) {
            if (Jobs::enqueue('email.send', ['emailId' => (int)$e['id']], null, 'email:' . $e['id'] . ':re' . gmdate('YmdHi'), 3)) $n++; }
        return $n; }
}
