<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Audit, Db, Http, HttpError, Jobs, Validate, Workflow};
final class WorkflowController {
    private static function find(int $id): array { $r = Db::one('SELECT w.*, u.full_name creator FROM workflows w LEFT JOIN users u ON u.id=w.created_by WHERE w.id=?', [$id]); if (!$r) throw new HttpError(404, 'Workflow not found'); return $r; }
    private static ?array $stats = null;
    private static function stats(int $id): array { if (self::$stats !== null) return self::$stats[$id] ?? ['completed' => 0, 'failed' => 0, 'skipped' => 0, 'pending' => 0];
        return Db::one("SELECT SUM(status='completed') completed, SUM(status='failed') failed, SUM(status='skipped') skipped, SUM(status IN ('pending','running')) pending FROM workflow_executions WHERE workflow_id=?", [$id]); }
    private static function hasFolder(): bool { return Db::hasColumn('workflows', 'folder'); }
    /** Folder names: letters, digits, spaces and & . - only, up to 80 characters; '' means no folder. */
    private static function folderName($v): ?string { $v = trim(preg_replace('/\s+/', ' ', (string)$v)); if ($v === '') return null; if (!preg_match('/^[\p{L}\p{N} &.\-]{1,80}$/u', $v)) throw new HttpError(422, Validate::MSG, ['folder' => 'Use letters, numbers, spaces, & . or -']); return $v; }
    /** Imported names carry their Tern folder as a prefix ("OCEANS: Final payment reminder"); move it into the folder column once. */
    private static function splitPrefixes(): void { if (!self::hasFolder()) return;
        foreach (Db::all("SELECT id, name FROM workflows WHERE folder IS NULL AND name REGEXP '^[A-Z][A-Z0-9 &.-]{1,40}: '") as $r)
            if (preg_match('/^([A-Z][A-Z0-9 &.\-]{1,40}):\s+(.+)$/u', $r['name'], $m)) Db::exec('UPDATE workflows SET folder=?, name=? WHERE id=? AND folder IS NULL', [trim($m[1]), mb_substr(trim($m[2]), 0, 190), $r['id']]); }
    private static function out(array $r, bool $full = false): array {
        $o = ['id' => (int)$r['id'], 'name' => $r['name'], 'folder' => $r['folder'] ?? null, 'description' => $r['description'], 'status' => $r['status'], 'triggerType' => $r['trigger_type'], 'triggerConfig' => json_decode((string)$r['trigger_config_json'], true) ?: (object)[],
            'conditions' => json_decode((string)$r['conditions_json'], true) ?: [], 'actions' => json_decode((string)$r['actions_json'], true) ?: [], 'delayMinutes' => (int)$r['delay_minutes'], 'version' => (int)$r['version'], 'createdBy' => $r['creator'] ?? null, 'updatedAt' => $r['updated_at'],
            'stats' => self::stats((int)$r['id'])];
        if ($full) $o['recentExecutions'] = self::execs((int)$r['id'], 20);
        return $o;
    }
    private static function execs(int $wid, int $n): array { return array_map(function ($x) { return ['id' => (int)$x['id'], 'status' => $x['status'], 'triggerType' => $x['trigger_type'], 'entityType' => $x['entity_type'], 'entityId' => $x['entity_id'] === null ? null : (int)$x['entity_id'],
        'scheduledFor' => $x['scheduled_for'], 'startedAt' => $x['started_at'], 'finishedAt' => $x['finished_at'], 'attempts' => (int)$x['attempts'], 'result' => json_decode((string)$x['result_json'], true), 'error' => $x['error'], 'workflowVersion' => (int)$x['workflow_version']]; },
        Db::all('SELECT * FROM workflow_executions WHERE workflow_id=? ORDER BY id DESC LIMIT ' . $n, [$wid])); }
    /** GET /trips/{id}/automation — what the automations have done and will do for one trip:
     *  the scheduled client emails (statement import plan and workflow emails) and the workflow runs on the trip and its bookings. */
    public static function tripRuns(array $pa): array { $u = Auth::require('trips.view'); $t = TripController::findRow($u, (int)$pa['id']); $tid = (int)$t['id'];
        $bids = array_map('intval', array_column(Db::all('SELECT id FROM bookings WHERE trip_id=?', [$tid]), 'id'));
        $w = "(x.entity_type='trip' AND x.entity_id=?)"; $p = [$tid]; if ($bids) { $w .= " OR (x.entity_type='booking' AND x.entity_id IN (" . implode(',', $bids) . '))'; }
        $runs = array_map(function ($x) { return ['id' => (int)$x['id'], 'workflowId' => (int)$x['workflow_id'], 'workflow' => $x['wname'] ?: ('Workflow #' . $x['workflow_id']), 'status' => $x['status'], 'trigger' => $x['trigger_type'],
            'entityType' => $x['entity_type'], 'scheduledFor' => $x['scheduled_for'], 'finishedAt' => $x['finished_at'], 'error' => $x['error']]; },
            Db::all("SELECT x.*, wf.name wname FROM workflow_executions x LEFT JOIN workflows wf ON wf.id=x.workflow_id WHERE ($w) AND NOT (x.status='skipped' AND COALESCE(x.error,'') LIKE 'Condition not met%') ORDER BY x.scheduled_for DESC, x.id DESC LIMIT 200", $p)); // 1.11.56: a run whose trigger condition didn't match (e.g. status Proposal for a "Booked" workflow) is not shown
        $hasPlan = Db::hasColumn('emails', 'plan_key');
        $mail = array_map(function ($e) use ($hasPlan) { return ['id' => (int)$e['id'], 'subject' => $e['subject'], 'to' => $e['to_addr'], 'status' => $e['status'],
            'scheduledAt' => $hasPlan ? $e['scheduled_at'] : null, 'sentAt' => $e['sent_at'] ?? null, 'error' => $e['status'] === 'cancelled' ? ($e['error'] ?? null) : null, 'fromPlan' => $hasPlan && !empty($e['plan_key']), /* 1.11.61a: SOP rows are keyed "sop:<step>", not "r<run>:<step>" */ 'step' => $hasPlan && preg_match('/^plan:t\d+:((?:r\d+|sop):[\w-]+)$/', (string)($e['plan_key'] ?? ''), $pm) ? $pm[1] : null]; },
            Db::all('SELECT * FROM emails WHERE trip_id=? AND (status<>\'cancelled\' OR error LIKE \'Skipped:%\') ORDER BY ' . ($hasPlan ? 'COALESCE(scheduled_at, created_at)' : 'created_at') . ', id LIMIT 300', [$tid]));
        $wfs = array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name'], 'trigger' => $r['trigger_type'], 'folder' => $r['folder'] ?? null]; },
            Db::all("SELECT * FROM workflows WHERE status='active' ORDER BY name LIMIT 200"));
        /* 1.11.54: the steps of the trip's email set that are not scheduled, each with the reason (no date yet, date passed, no final payment date…) */
        $folder = \LTI\AutomationSchedule::tripFolder($t); $skipped = [];
        if ($folder !== '') { try { $dp = \LTI\AutomationSchedule::planTrip($tid, 0, true); foreach ((array)($dp['plan'] ?? []) as $p0) if (($p0['status'] ?? '') === 'skip') $skipped[] = ['name' => (string)($p0['subject'] ?: $p0['name']), 'type' => $p0['type'], 'reason' => (string)$p0['reason'], 'key' => (string)($p0['key'] ?? ''), 'offAll' => ($p0['reason'] ?? '') === 'Turned off for every booking']; } catch (\Throwable $x) { } }
        /* 1.11.54: workflows that react to this trip but are handled by the email set (e.g. "1. BOOKING CONFIRMATION" on status Booked) */
        $handled = [];
        foreach (Db::all("SELECT id, name, trigger_type, folder FROM workflows WHERE status='active' AND trigger_type IN ('trip.status_changed','trip.created','booking.created','booking.status_changed')") as $w0) { $f0 = strtoupper(trim((string)($w0['folder'] ?? '')));
            if (!in_array($f0, \LTI\AutomationSchedule::FOLDERS, true) && $folder !== '' && \LTI\AutomationSchedule::isSetStep($folder, (string)$w0['name'])) { $handled[] = ['name' => $w0['name'], 'folder' => $folder, 'note' => 'Skipped on purpose: the ' . $folder . ' email set above already sends this email at the right date, even when that step is turned off there.']; continue; } // 1.11.55
            if (in_array($f0, \LTI\AutomationSchedule::FOLDERS, true)) $handled[] = ['name' => $w0['name'], 'folder' => $f0, 'note' => $folder === '' ? 'Not run: choose Rivers, Oceans or Expeditions for this trip; its emails then come from that email set.' : ($folder === $f0 ? 'Not run as a workflow on purpose: the ' . $f0 . ' email set above already sends this email at the right date.' : 'Not run: this trip uses the ' . $folder . ' email set.')]; }
        $stoppedCount = $hasPlan ? (int)(Db::one("SELECT COUNT(*) n FROM emails WHERE trip_id=? AND status='cancelled' AND plan_key LIKE 'plan:%' AND error LIKE 'Stopped:%'", [$tid])['n'] ?? 0) : 0; // 1.11.55: header after Stop all
        return ['tripId' => $tid, 'folder' => $folder, 'scheduled' => \LTI\AutomationSchedule::hasPlan($tid), 'stoppedCount' => $stoppedCount, 'emails' => $mail, 'runs' => $runs, 'activeWorkflows' => $wfs, 'notScheduled' => $skipped, 'handledBySchedule' => array_values(array_filter($handled, function ($h) use ($runs) { foreach ($runs as $r0) if ($r0['status'] === 'skipped' && \LTI\AutomationSchedule::normName($r0['workflow']) === \LTI\AutomationSchedule::normName((string)$h['name'])) return true; return false; }))]; } // 1.11.58: the "Skipped on purpose" note only next to a run that was skipped
    /** 1.11.33: POST /trips/{id}/automation/stop {emailId?}: the advisor stops one scheduled automation email, or (no emailId) every unsent one on the trip. */
    public static function tripStop(array $pa): array { $u = Auth::require('trips.edit'); $t = TripController::findRow($u, (int)$pa['id']); $d = \LTI\Http::body(); $eid = (int)($d['emailId'] ?? 0);
        $n = $eid > 0 ? \LTI\AutomationSchedule::stopWhere('e.id=? AND e.trip_id=?', [$eid, (int)$t['id']], 'by the advisor') : \LTI\AutomationSchedule::stopWhere("e.trip_id=? AND (e.plan_key LIKE 'plan:%' OR e.workflow_execution_id IS NOT NULL)", [(int)$t['id']], 'automation stopped for this trip by the advisor');
        Audit::log((int)$u['id'], 'trip.automation_stopped', 'trip', $t['id'], ['emailId' => $eid ?: null, 'stopped' => $n]); return ['stopped' => $n]; }
    /** POST /trips/{id}/automation/schedule — schedule the trip's cruise emails now (otherwise the hourly scan does it). */
    public static function tripSchedule(array $pa): array { $u = Auth::require('trips.edit'); $t = TripController::findRow($u, (int)$pa['id']);
        /* 1.11.61c: a step turned off for this booking alone is stored on the trip's booking and honoured by every later schedule. */
        $d = Http::body(); if (array_key_exists('skipKeys', $d)) {
            $skip = array_values(array_filter(array_map('strval', (array)$d['skipKeys']), function ($k) { return (bool)preg_match('/^(?:r\d+|sop):[\w-]+$/', $k); }));
            $bk = Db::one("SELECT id, details_json FROM bookings WHERE trip_id=? AND status<>'cancelled' ORDER BY id DESC LIMIT 1", [(int)$t['id']]);
            if ($bk) { $dj = json_decode((string)($bk['details_json'] ?? ''), true) ?: []; $dj['skipKeys'] = $skip;
                Db::exec('UPDATE bookings SET details_json=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [json_encode($dj, JSON_UNESCAPED_UNICODE), (int)$bk['id']]); } }
        $r = \LTI\AutomationSchedule::planTrip((int)$t['id'], (int)$u['id'], false, true); if (empty($r['ok'])) throw new HttpError(422, $r['reason'] ?? 'Could not schedule');
        /* 1.11.61c: a step turned off for this booking must not send the email already sitting in the queue. The plan only marks it
           skipped; stop the queued row too, or the scheduler still fires it. */
        $bkRow = Db::one("SELECT details_json FROM bookings WHERE trip_id=? AND status<>'cancelled' ORDER BY id DESC LIMIT 1", [(int)$t['id']]);
        $keepOff = json_decode((string)($bkRow['details_json'] ?? ''), true) ?: [];
        foreach (array_values((array)($keepOff['skipKeys'] ?? [])) as $kk) if (is_string($kk) && preg_match('/^(?:r\d+|sop):[\w-]+$/', $kk))
            \LTI\AutomationSchedule::stopWhere('e.trip_id=? AND e.plan_key=?', [(int)$t['id'], 'plan:t' . (int)$t['id'] . ':' . $kk], 'Turned off for this booking');
        Audit::log((int)$u['id'], 'trip.automation_scheduled', 'trip', $t['id'], ['folder' => $r['folder']]); return $r; }
    /** 1.11.45: POST /trips/{id}/automation/fill-recipients: automation drafts waiting for an email address get the travellers' emails and are
     *  scheduled. Only for a trip whose automation was already started; a trip without one is not started here. */
    public static function tripFillRecipients(array $pa): array { $u = Auth::require('trips.edit'); $t = TripController::findRow($u, (int)$pa['id']); $tid = (int)$t['id'];
        $w = \LTI\AutomationSchedule::waitingForRecipients($tid); if (!$w) return ['filled' => 0, 'reason' => 'No drafts are waiting for a recipient'];
        $r = \LTI\AutomationSchedule::planTrip($tid, (int)$u['id']); if (empty($r['ok'])) throw new HttpError(422, $r['reason'] ?? 'Could not schedule');
        $left = \LTI\AutomationSchedule::waitingForRecipients($tid); Audit::log((int)$u['id'], 'trip.recipients_filled', 'trip', $tid, ['before' => $w, 'after' => $left]);
        return ['filled' => max(0, $w - $left), 'waiting' => $left, 'reason' => $left ? 'Some drafts still have no recipient: add an email to the traveller\'s contact' : null]; }
    public static function meta(): array { Auth::require('workflows.manage'); return Workflow::meta(); }
    /** GET /workflows?status=&folder=<name>|none&q= — folder filter needs migration 018. */
    public static function list(): array { Auth::require('workflows.manage'); self::splitPrefixes(); $st = (string)($_GET['status'] ?? ''); $p = []; $w = ["w.status<>'archived'"];
        if ($st !== '') { Validate::enum(['s' => $st], 's', ['draft', 'active', 'disabled', 'archived']); $w = ['w.status=?']; $p[] = $st; }
        if (self::hasFolder() && isset($_GET['folder'])) { if ($_GET['folder'] === 'none') $w[] = 'w.folder IS NULL'; else { $w[] = 'w.folder=?'; $p[] = (string)$_GET['folder']; } }
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $w[] = 'w.name LIKE ?'; $p[] = '%' . addcslashes($q, '%_\\') . '%'; }
        $rows = Db::all('SELECT w.*, u.full_name creator FROM workflows w LEFT JOIN users u ON u.id=w.created_by WHERE ' . implode(' AND ', $w) . ' ORDER BY ' . (self::hasFolder() ? 'w.folder IS NULL, w.folder, ' : '') . 'w.name', $p);
        self::$stats = []; if ($rows) foreach (Db::all("SELECT workflow_id, SUM(status='completed') completed, SUM(status='failed') failed, SUM(status='skipped') skipped, SUM(status IN ('pending','running')) pending FROM workflow_executions WHERE workflow_id IN (" . implode(',', array_map(function ($r) { return (int)$r['id']; }, $rows)) . ') GROUP BY workflow_id') as $s) self::$stats[(int)$s['workflow_id']] = $s;
        $items = array_map([self::class, 'out'], $rows); self::$stats = null; return ['items' => $items]; }
    /** GET /workflows/folders — folder names with counts (not archived). */
    public static function folders(): array { Auth::require('workflows.manage'); self::splitPrefixes(); if (!self::hasFolder()) return ['items' => [], 'unfiled' => (int)Db::one("SELECT COUNT(*) n FROM workflows WHERE status<>'archived'")['n']];
        return ['items' => array_map(function ($r) { return ['name' => $r['folder'], 'count' => (int)$r['n'], 'active' => (int)$r['a']]; }, Db::all("SELECT folder, COUNT(*) n, SUM(status='active') a FROM workflows WHERE status<>'archived' AND folder IS NOT NULL GROUP BY folder ORDER BY folder")),
            'unfiled' => (int)Db::one("SELECT COUNT(*) n FROM workflows WHERE status<>'archived' AND folder IS NULL")['n']]; }
    /** PUT /workflows/folders {from, to} — rename a folder (to='' empties it: its workflows become unfiled). */
    public static function renameFolder(): array { $u = Auth::require('workflows.manage'); if (!self::hasFolder()) throw new HttpError(409, 'Apply database updates first (Settings › System check)');
        $d = Http::body(); $from = self::folderName($d['from'] ?? ''); if ($from === null) throw new HttpError(422, Validate::MSG, ['from' => 'Required']); $to = self::folderName($d['to'] ?? '');
        $n = Db::exec('UPDATE workflows SET folder=?, updated_at=UTC_TIMESTAMP() WHERE folder=?', [$to, $from]); Audit::log((int)$u['id'], 'workflow.folder_renamed', 'workflow', null, ['from' => $from, 'to' => $to]); return ['ok' => true, 'moved' => $n]; }
    public static function get(array $pa): array { Auth::require('workflows.manage'); return ['workflow' => self::out(self::find((int)$pa['id']), true)]; }
    public static function executions(array $pa): array { Auth::require('workflows.manage'); self::find((int)$pa['id']); return ['items' => self::execs((int)$pa['id'], 200)]; }
    public static function create(): array { $u = Auth::require('workflows.manage'); $d = Http::body(); $v = Workflow::validate($d);
        $id = Db::insert("INSERT INTO workflows (name, description, scope, status, trigger_type, trigger_config_json, conditions_json, actions_json, delay_minutes, definition_json, is_active, created_by, updated_by, created_at, updated_at, version) VALUES (?,?,?,'draft',?,?,?,?,?,NULL,0,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
            [Validate::str($d, 'name', 190, true), Validate::str($d, 'description', 500), $v['scope'], $v['trigger_type'], $v['trigger_config_json'], $v['conditions_json'], $v['actions_json'], $v['delay_minutes'], (int)$u['id'], (int)$u['id']]);
        if (self::hasFolder() && array_key_exists('folder', $d)) Db::exec('UPDATE workflows SET folder=? WHERE id=?', [self::folderName($d['folder']), $id]);
        Audit::log((int)$u['id'], 'workflow.created', 'workflow', $id); return ['workflow' => self::out(self::find($id), true)]; }
    public static function update(array $pa): array { $u = Auth::require('workflows.manage'); $cur = self::find((int)$pa['id']); $d = Http::body(); if ($cur['status'] === 'archived') throw new HttpError(409, 'Archived workflows cannot be edited');
        if (isset($d['version']) && (int)$d['version'] !== (int)$cur['version']) throw new HttpError(409, 'This workflow was changed by someone else. Reload and try again.');
        $d = array_merge(['triggerType' => $cur['trigger_type'], 'triggerConfig' => json_decode((string)$cur['trigger_config_json'], true), 'conditions' => json_decode((string)$cur['conditions_json'], true), 'actions' => json_decode((string)$cur['actions_json'], true), 'delayMinutes' => $cur['delay_minutes'], 'name' => $cur['name'], 'description' => $cur['description']], $d);
        $v = Workflow::validate($d);
        Db::exec('UPDATE workflows SET name=?, description=?, scope=?, trigger_type=?, trigger_config_json=?, conditions_json=?, actions_json=?, delay_minutes=?, updated_by=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?',
            [Validate::str($d, 'name', 190, true), Validate::str($d, 'description', 500), $v['scope'], $v['trigger_type'], $v['trigger_config_json'], $v['conditions_json'], $v['actions_json'], $v['delay_minutes'], (int)$u['id'], $cur['id']]);
        if (self::hasFolder() && array_key_exists('folder', Http::body())) Db::exec('UPDATE workflows SET folder=? WHERE id=?', [self::folderName(Http::body()['folder']), $cur['id']]);
        Audit::log((int)$u['id'], 'workflow.updated', 'workflow', $cur['id']); return ['workflow' => self::out(self::find((int)$cur['id']), true)]; }
    public static function setStatus(array $pa, string $to): array { $u = Auth::require('workflows.manage'); $cur = self::find((int)$pa['id']); if ($cur['status'] === 'archived' && $to !== 'archived') throw new HttpError(409, 'Archived workflows cannot be re-enabled; duplicate it instead');
        Db::exec('UPDATE workflows SET status=?, is_active=?, updated_by=?, updated_at=UTC_TIMESTAMP(), version=version+1' . ($to === 'active' ? ', activated_at=UTC_TIMESTAMP()' : '') . ' WHERE id=?', [$to, $to === 'active' ? 1 : 0, (int)$u['id'], $cur['id']]); // a workflow reacts only to events after it was switched on
        if ($to !== 'active') Db::exec("UPDATE scheduled_jobs j JOIN workflow_executions x ON j.dedupe_key=CONCAT('wx:', x.id) SET j.status='cancelled', j.updated_at=UTC_TIMESTAMP() WHERE x.workflow_id=? AND x.status='pending' AND j.status='pending'", [$cur['id']]);
        if ($to !== 'active') Db::exec("UPDATE workflow_executions SET status='skipped', error='Workflow disabled before it ran', finished_at=UTC_TIMESTAMP() WHERE workflow_id=? AND status='pending'", [$cur['id']]);
        Audit::log((int)$u['id'], 'workflow.' . $to, 'workflow', $cur['id']); return ['workflow' => self::out(self::find((int)$cur['id']), true)]; }
    public static function duplicate(array $pa): array { $u = Auth::require('workflows.manage'); $c = self::find((int)$pa['id']);
        $id = Db::insert("INSERT INTO workflows (name, description, scope, status, trigger_type, trigger_config_json, conditions_json, actions_json, delay_minutes, is_active, duplicated_from, created_by, updated_by, created_at, updated_at, version) VALUES (?,?,?,'draft',?,?,?,?,?,0,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
            [mb_substr($c['name'] . ' (copy)', 0, 190), $c['description'], $c['scope'], $c['trigger_type'], $c['trigger_config_json'], $c['conditions_json'], $c['actions_json'], $c['delay_minutes'], $c['id'], (int)$u['id'], (int)$u['id']]);
        if (self::hasFolder()) Db::exec('UPDATE workflows SET folder=? WHERE id=?', [$c['folder'] ?? null, $id]);
        Audit::log((int)$u['id'], 'workflow.duplicated', 'workflow', $id); return ['workflow' => self::out(self::find($id), true)]; }
    public static function test(array $pa): array { Auth::require('workflows.manage'); $w = self::find((int)$pa['id']); $d = Http::body(); $et = Workflow::TRIGGERS[$w['trigger_type']] ?? null; $id = $et ? (int)($d['entityId'] ?? 0) : null;
        if ($et && !Workflow::entity($et, $id)) throw new HttpError(422, Validate::MSG, ['entityId' => "Choose an existing $et to test with"]); return ['preview' => Workflow::preview($w, $et, $id)]; }
    public static function retryExecution(array $pa): array { $u = Auth::require('workflows.manage'); $x = Db::one('SELECT * FROM workflow_executions WHERE id=?', [(int)$pa['id']]); if (!$x) throw new HttpError(404, 'Execution not found');
        if ($x['status'] !== 'failed') throw new HttpError(409, 'Only failed executions can be retried'); Db::exec("UPDATE workflow_executions SET status='pending', error=NULL WHERE id=?", [$x['id']]);
        Jobs::enqueue('workflow.run', ['executionId' => (int)$x['id']], null, 'wx:' . $x['id'] . ':retry' . ((int)$x['attempts'] + 1), 3); Audit::log((int)$u['id'], 'workflow.execution_retried', 'workflow', $x['workflow_id']); return ['ok' => true]; }
}
