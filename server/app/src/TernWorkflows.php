<?php
declare(strict_types=1);
namespace LTI;
/** Turns the agency's Tern automation templates (Library › Automations, imported from the sheet) into DRAFT LTI workflows.
 *  Each "Send Email" step gets its own email template; tasks are assigned to the trip owner. Nothing runs until a person switches a workflow on.
 *  Idempotent: workflows and email templates carry a source_key. */
final class TernWorkflows {
    private static function trigger(string $t, string $timing): array { $t = mb_strtolower(trim($t)); $n = preg_match('/(\d+)\s*days?\s*(before|after)/i', $timing, $m) ? (int)$m[1] : 0;
        if ($t === 'trip starts' || $t === 'trip start date') return ['trip.departure_approaching', ['daysBefore' => min(365, $n)], []];
        if ($t === 'trip ends' || $t === 'trip end date') return ['trip.return_passed', ['daysAfter' => min(365, $n)], []];
        if ($t === 'trip created') return ['trip.created', [], []];
        if ($t === 'automation added') return ['trip.status_changed', [], [['field' => 'event.to', 'op' => 'eq', 'value' => 'Booked']]];
        return [null, [], []]; }
    private static function email(array $ref, array $s, int $i, int $by): ?int { $subj = trim((string)($s['emailSubject'] ?? '')); $body = trim((string)($s['emailBody'] ?? ''));
        if ($subj === '' && $body === '') return null; $key = 'tern:email:' . sha1(($ref['source_key'] ?? $ref['id']) . '|' . $i);
        $x = Db::one('SELECT id FROM email_templates WHERE source_key=?', [$key]); if ($x) return (int)$x['id'];
        $html = strpos($body, '<') !== false ? $body : nl2br(htmlspecialchars($body, ENT_QUOTES));
        return Db::insert("INSERT INTO email_templates (name, category, subject, body, is_published, created_at, updated_at, status, created_by, updated_by, version, origin, source_key) VALUES (?,?,?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP(),'active',?,?,1,'tern',?)",
            [mb_substr($ref['title'] . ($i ? ' (email ' . ($i + 1) . ')' : ''), 0, 190), 'Automations', mb_substr($subj ?: $ref['title'], 0, 255), $body !== '' ? $html : '<p></p>', $by, $by, $key]); }
    public static function convert(int $by, bool $dry = false): array { $out = ['created' => 0, 'existing' => 0, 'skipped' => []];
        if (!Db::hasColumn('workflows', 'source_key') || !Db::hasColumn('email_templates', 'source_key')) return $out + ['waiting' => 'Apply database updates first'];
        foreach (Db::all("SELECT * FROM content_templates WHERE origin='tern' AND kind='workflow_reference' AND status='active' ORDER BY id") as $r) {
            $b = json_decode((string)$r['body_json'], true) ?: []; $folder = trim((string)($b['folder'] ?? '')); $folder = $folder === '(no folder)' ? '' : rtrim($folder, " -");
            $folder = preg_replace('/\s+-.*$/', '', $folder);
            // with migration 018 the folder has its own column; before that it was folded into the name
            $name = mb_substr((($folder !== '' && !Db::hasColumn('workflows', 'folder')) ? $folder . ': ' : '') . $r['title'], 0, 190);
            $key = 'tern:wf:' . sha1((string)($r['source_key'] ?? $r['id']));
            if (Db::one('SELECT id FROM workflows WHERE source_key=?', [$key])) { $out['existing']++; continue; }
            [$trig, $cfg, $conds] = self::trigger((string)($b['trigger'] ?? ''), (string)($b['timing'] ?? ''));
            if (!$trig) { $out['skipped'][] = ['name' => $name, 'reason' => 'No automatic trigger in Tern (a manual reminder)']; continue; }
            if ($dry) { $out['created']++; continue; }
            try { Db::tx(function () use ($r, $b, $by, $trig, $cfg, $conds, $name, $key, $folder, &$out) { $acts = [];
                foreach (array_values($b['steps'] ?? []) as $i => $s) { $t = mb_strtolower((string)($s['actionType'] ?? ''));
                    if (strpos($t, 'email') !== false) { $tid = self::email($r, $s, $i, $by); if ($tid) $acts[] = ['type' => 'queue_email', 'params' => ['templateId' => $tid]]; }
                    elseif (strpos($t, 'task') !== false) { $due = preg_match('/(\d+)\s*day/i', (string)($s['taskDue'] ?? ''), $m) ? min(365, (int)$m[1]) : 0;
                        $acts[] = ['type' => 'create_task', 'params' => ['title' => mb_substr(trim((string)($s['taskTitle'] ?: ($s['details'] ?: $r['title']))), 0, 255), 'dueInDays' => $due, 'priority' => 'normal', 'assignTo' => 'entity_owner']]; } }
                if (!$acts) { $out['skipped'][] = ['name' => $name, 'reason' => 'No email or task steps']; return; }
                $v = Workflow::validate(['triggerType' => $trig, 'triggerConfig' => $cfg, 'conditions' => $conds, 'actions' => $acts, 'delayMinutes' => 0]);
                Db::insert("INSERT INTO workflows (name, description, scope, status, trigger_type, trigger_config_json, conditions_json, actions_json, delay_minutes, definition_json, is_active, created_by, updated_by, created_at, updated_at, version, origin, source_key) VALUES (?,?,?,'draft',?,?,?,?,?,NULL,0,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,'tern',?)",
                    [$name, mb_substr('Converted from the Tern automation template "' . $r['title'] . '". Review the email and task, then switch it on.', 0, 500), $v['scope'], $v['trigger_type'], $v['trigger_config_json'], $v['conditions_json'], $v['actions_json'], $v['delay_minutes'], $by, $by, $key]);
                if ($folder !== '' && Db::hasColumn('workflows', 'folder')) Db::exec('UPDATE workflows SET folder=? WHERE source_key=?', [mb_substr($folder, 0, 80), $key]);
                $out['created']++; }); }
            catch (HttpError $e) { $out['skipped'][] = ['name' => $name, 'reason' => 'Not converted: ' . implode('; ', array_map(fn($k, $v) => "$k $v", array_keys($e->fields), $e->fields))]; } } // one template never blocks the others
        return $out; }
    /** Run once by the scheduler after the data import has finished. */
    public static function auto(): ?array { if (Db::one("SELECT 1 FROM app_settings WHERE setting_key='tern_workflows_v1'")) return null;
        $st = Db::one("SELECT setting_value FROM app_settings WHERE setting_key='data_import_state'"); $s = $st ? json_decode((string)$st['setting_value'], true) : null;
        if (!Db::one("SELECT 1 FROM content_templates WHERE origin='tern' AND kind='workflow_reference' LIMIT 1")) return null; if (is_dir(LTI_APP . '/data/import') && empty($s['finished'])) return null;
        $u = Db::one("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code='owner' AND u.is_active=1 ORDER BY u.id LIMIT 1"); if (!$u) return null;
        $r = self::convert((int)$u['id']); Db::exec("INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('tern_workflows_v1', ?, UTC_TIMESTAMP())", [json_encode($r)]); return $r; }
}
