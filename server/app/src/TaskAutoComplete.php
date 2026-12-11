<?php
declare(strict_types=1);
namespace LTI;

/**
 * Ticks off tasks that are already done (1.11.11). Runs from the scheduler at most every 15 minutes.
 *  1. "Review and send" tasks whose email has been queued or sent (also when the same email went out another way).
 *  2. Automation tasks for a trip that already took place (not the after-trip ones: welcome home, feedback, anniversary...), or for a cancelled or archived trip.
 *  4. An automation's task once that automation's email for the same trip has been sent.
 *  3. "Reply to planningourcruise inquiry" tasks once an email has gone to that person or a call with them was logged.
 * Each one is recorded in the task's history as done by the system, so it can be reopened from the task if needed.
 * Tasks people created by hand are never touched by rule 2.
 */
final class TaskAutoComplete {
    const DONE_EMAIL = "('queued','scheduled','sending','sent','accepted','delivered','opened')";

    public static function tick(): void {
        $r = Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='task_autocomplete_at'");
        if ($r && strtotime((string)$r['v']) > time() - 870) return;
        Db::exec("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('task_autocomplete_at',?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=VALUES(updated_at)", [gmdate('c')]);
        try { self::run(); } catch (\Throwable $e) { error_log('[LTI] task auto-complete: ' . $e->getMessage()); }
    }

    /** @return array{review:int,trip:int,automation:int,inquiry:int} */
    public static function run(): array {
        $today = (new \DateTime('now', Workflow::agencyTz()))->format('Y-m-d'); $n = ['review' => 0, 'trip' => 0, 'automation' => 0, 'inquiry' => 0];
        $open = "t.status NOT IN ('completed','archived') AND t.completed_at IS NULL";

        // 1. Review and send: the email it asks for has been queued or sent
        foreach (Db::all("SELECT t.id, t.title, t.trip_id, t.contact_id, t.dedupe_key FROM tasks t WHERE $open AND t.title LIKE 'Review and send:%' LIMIT 1000") as $t) {
            $done = false; $dk = (string)$t['dedupe_key'];
            if (substr($dk, -7) === ':review') { $key = substr($dk, 0, -7);
                $e = strpos($key, 'email:') === 0 ? Db::one('SELECT status FROM emails WHERE id=?', [(int)substr($key, 6)]) : (Db::hasColumn('emails', 'plan_key') ? Db::one('SELECT status FROM emails WHERE plan_key=?', [$key]) : null);
                if ($e && !in_array($e['status'], ['draft', 'failed', 'unknown'], true)) $done = true; }
            if (!$done && ($t['trip_id'] || $t['contact_id'])) { $subj = trim(substr((string)$t['title'], strlen('Review and send:')));
                $done = (bool)Db::one("SELECT id FROM emails WHERE direction='outbound' AND status IN " . self::DONE_EMAIL . " AND TRIM(subject)=? AND " . ($t['trip_id'] ? 'trip_id=?' : 'contact_id=?') . ' LIMIT 1', [$subj, (int)($t['trip_id'] ?: $t['contact_id'])]); }
            if ($done) { self::complete((int)$t['id'], 'email already queued or sent'); $n['review']++; }
        }

        // 2. Automation tasks for trips that already took place, or were cancelled or archived
        foreach (Db::all("SELECT t.id, t.due_date, t.title, t.source, tr.status trip_status, COALESCE(tr.end_date, tr.start_date) trip_end FROM tasks t JOIN trips tr ON tr.id=t.trip_id
                WHERE $open AND (t.source LIKE 'Automation%' OR t.title LIKE 'Review and send:%') AND (tr.status IN ('Cancelled','Archived','Traveled') OR tr.deleted_at IS NOT NULL OR (COALESCE(tr.end_date, tr.start_date) IS NOT NULL AND COALESCE(tr.end_date, tr.start_date) < ?)) LIMIT 2000", [$today]) as $t) {
            $gone = in_array($t['trip_status'], ['Cancelled', 'Archived'], true);
            // after-trip automations (welcome home, feedback, anniversary, next voyage...) stay. Judged by the automation's name, because
            // schedules applied after a trip ended moved every due date to the day they were applied.
            if (!$gone && self::afterTrip((string)$t['source'] . ' ' . (string)$t['title'])) continue;
            self::complete((int)$t['id'], $gone ? 'trip ' . strtolower((string)$t['trip_status']) : 'trip already took place'); $n['trip']++;
        }

        // 4. (1.11.14) an automation's task once that automation's email for the same trip has gone out
        if (Db::hasColumn('emails', 'plan_key')) foreach (Db::all("SELECT t.id, t.dedupe_key FROM tasks t WHERE $open AND t.dedupe_key LIKE 'plan:t%:r%:task' LIMIT 2000") as $t) {
            if (!preg_match('/^(plan:t\d+:r\d+):\d+:task$/', (string)$t['dedupe_key'], $m)) continue;
            if (Db::one("SELECT id FROM emails WHERE direction='outbound' AND plan_key LIKE ? AND status IN ('sent','accepted','delivered','opened') LIMIT 1", [$m[1] . ':%'])) { self::complete((int)$t['id'], "the automation's email was sent"); $n['automation']++; }
        }

        // 3. planningourcruise inquiry: someone replied (email) or called
        foreach (Db::all("SELECT t.id, t.contact_id, t.created_at FROM tasks t WHERE $open AND t.source='Inquiry' AND t.contact_id IS NOT NULL LIMIT 500") as $t) {
            $mail = Db::one("SELECT id FROM emails WHERE direction='outbound' AND contact_id=? AND status IN " . self::DONE_EMAIL . ' AND created_at >= ? LIMIT 1', [(int)$t['contact_id'], $t['created_at']]);
            $call = $mail ? null : (Db::hasTable('calls') ? Db::one('SELECT id FROM calls WHERE contact_id=? AND started_at >= ? LIMIT 1', [(int)$t['contact_id'], $t['created_at']]) : null);
            if ($mail || $call) { self::complete((int)$t['id'], $mail ? 'reply emailed' : 'call logged'); $n['inquiry']++; }
        }
        return $n;
    }

    public static function afterTrip(string $name): bool {
        return (bool)preg_match('/anniversar|after (the )?(departure|return|trip|cruise|voyage|the \d+-day)|welcome home|return date|post[- ]?(return|trip|cruise)|next voyage|feedback|survey|thank[- ]you|(days?|weeks?|months?|years?) after (the )?(return|departure|trip|cruise|voyage|travel)/i', $name);
    }
    private static function complete(int $id, string $why): void {
        $c = Db::exec("UPDATE tasks SET status='completed', completed_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=? AND status NOT IN ('completed','archived')", [$id]);
        if ($c) Db::exec("INSERT INTO task_history (task_id, user_id, field, old_value, new_value, created_at) VALUES (?,NULL,'status',NULL,?,UTC_TIMESTAMP())", [$id, mb_substr('completed automatically: ' . $why, 0, 190)]);
    }
}
