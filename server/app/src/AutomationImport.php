<?php
declare(strict_types=1);
namespace LTI;
/** Rebuild the Revision 27 automations as DRAFT workflows (never active). Idempotent by source_key; anything that cannot be
 *  represented faithfully is skipped with a reason. Email templates the automations need are created on demand, with the same
 *  [Fill in: …] conversion as the library import (the server refuses to send any email that still contains a marker). */
final class AutomationImport {
    private bool $dry; private ?int $by; private array $d; private array $out = ['created' => [], 'skipped' => [], 'templatesCreated' => 0, 'alreadyImported' => 0];
    public static function run(bool $dry, ?int $by): array { $i = new self(); $i->dry = $dry; $i->by = $by; $i->d = json_decode((string)file_get_contents(LibraryImport::file()), true)['data']; return $i->go(); }
    private function conv(string $t): string { return (string)preg_replace_callback('/\{\{\s*([^{}]+?)\s*\}\}/', function ($m) { return isset(LibraryImport::UNSUPPORTED[$m[1]]) ? '[Fill in: ' . LibraryImport::UNSUPPORTED[$m[1]] . ']' : $m[0]; }, $t); }
    private function plain(string $t): string { return (string)preg_replace_callback('/\{\{\s*([^{}]+?)\s*\}\}/', function ($m) { return isset(LibraryImport::UNSUPPORTED[$m[1]]) ? '(' . LibraryImport::UNSUPPORTED[$m[1]] . ')' : $m[0]; }, $t); }
    private function template(string $key, string $name, ?string $cat, string $subj, string $body): ?int {
        if ($r = Db::one('SELECT id FROM email_templates WHERE source_key=?', [$key])) return (int)$r['id'];
        $s = $this->conv($subj); $b = $this->conv($body); if (array_merge(Template::validate($s), Template::validate($b))) return null;
        $this->out['templatesCreated']++; if ($this->dry) return -1;
        return Db::insert("INSERT INTO email_templates (name, category, subject, body, is_published, status, created_by, updated_by, created_at, updated_at, version, origin, source_key) VALUES (?,?,?,?,1,'active',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,?,?)",
            [mb_substr($name, 0, 190), $cat, str_replace(["\r", "\n"], ' ', $s), $b, $this->by, $this->by, LibraryImport::ORIGIN, $key]);
    }
    /** Map a prototype workflow's own "apply automatically" trigger. */
    private function parentTrigger(?array $wf): ?array { if (!$wf || empty($wf['auto']['on'])) return null; $t = $wf['auto']['trig'] ?? ''; $c = $wf['auto']['cond'] ?? ['rules' => []];
        $rules = $c['rules'] ?? []; if (count($rules) > 1 && ($c['logic'] ?? 'AND') === 'OR') return ['skip' => 'its start condition uses OR, which workflows cannot express'];
        if ($t === 'trip_created' && !$rules) return ['triggerType' => 'trip.created', 'conditions' => []];
        if ($t === 'contact_created' && !$rules) return ['triggerType' => 'contact.created', 'conditions' => []];
        if ($t === 'trip_status_changed' && count($rules) === 1 && ($rules[0]['f'] ?? '') === 'trip.status' && ($rules[0]['op'] ?? '') === 'is') return ['triggerType' => 'trip.status_changed', 'conditions' => [['field' => 'event.to', 'op' => 'eq', 'value' => $rules[0]['v']]]];
        return ['skip' => 'its start condition is not supported']; }
    private function trigger(array $a, ?array $wf): array { $t = $a['trig']; $tm = $a['timing'] ?? ['mode' => 'immediate']; $m = $tm['mode'] ?? 'immediate'; $days = (int)($tm['days'] ?? 0);
        switch ($t) {
            case 'trip_starts': return $m === 'before' || $m === 'on' ? ['triggerType' => 'trip.departure_approaching', 'triggerConfig' => ['daysBefore' => $m === 'on' ? 0 : $days]] : ['skip' => 'timing after departure is not supported'];
            case 'payment_due': return $m === 'before' || $m === 'on' ? ['triggerType' => 'invoice.due_approaching', 'triggerConfig' => ['daysBefore' => $m === 'on' ? 0 : $days], 'note' => 'uses the invoice due date (not each instalment)'] : ['skip' => 'timing after the due date is not supported'];
            case 'trip_ends': return ['triggerType' => 'trip.return_passed', 'triggerConfig' => ['daysAfter' => max(0, $days)]];
            case 'birthday': return ['triggerType' => 'contact.birthday', 'triggerConfig' => ['daysBefore' => $m === 'before' ? min(30, $days) : 0]];
            case 'anniversary': return ['triggerType' => 'contact.anniversary', 'triggerConfig' => ['daysBefore' => $m === 'before' ? min(30, $days) : 0]];
            case 'passport_expiration': return ['triggerType' => 'passport.expiring', 'triggerConfig' => ['daysBefore' => $days]];
            case 'client_approves': return ['triggerType' => 'portal.approved'];
            case 'client_requests_edits': return ['triggerType' => 'portal.changes_requested'];
            case 'group_registration': return ['triggerType' => 'group.registration'];
            case 'booking_cancelled': return ['triggerType' => 'booking.status_changed', 'conditions' => [['field' => 'event.to', 'op' => 'eq', 'value' => 'cancelled']]];
            case 'automation_added': $p = $this->parentTrigger($wf); if (!$p || isset($p['skip'])) return ['skip' => 'it runs when added to a trip by hand, and ' . ($p['skip'] ?? 'its workflow has no automatic start')];
                if ($m === 'after') $p['delayMinutes'] = $days * 1440; return $p;
            default: return ['skip' => "the trigger \"$t\" is not available in LTI"];
        } }
    private function actions(array $acts, string $name, string &$notes): array { $out = []; $skipped = [];
        $pri = ['High' => 'high', 'Medium' => 'normal', 'Low' => 'low'];
        foreach ($acts as $x) { switch ($x['type']) {
            case 'email': $tplDef = null; foreach ($this->d['emailTemplates'] as $e) if (($x['tpl'] ?? '') === $e['id']) $tplDef = $e;
                $id = $tplDef ? $this->template('r27:etpl:' . $tplDef['id'], $tplDef['n'], $tplDef['cat'] ?? null, $tplDef['subj'], $tplDef['body'])
                    : $this->template('r27:auto-email:' . substr(sha1($name . '|' . ($x['subj'] ?? '')), 0, 16), $name . ' (email)', 'Automation', (string)($x['subj'] ?? ''), (string)($x['body'] ?? ''));
                if ($id === null) { $skipped[] = 'an email (unsupported placeholder)'; break; }
                if (($x['send'] ?? 'now') === 'schedule' && (int)($x['delay'] ?? 0) > 0) $notes .= ' The original sent this email ' . (int)$x['delay'] . ' days later; here it is sent with the other actions.';
                $out[] = ['type' => 'queue_email', 'params' => ['templateId' => $id]]; break;
            case 'notify': case 'notify_agent': $out[] = ['type' => 'notify', 'params' => ['to' => 'entity_owner', 'message' => mb_substr($this->plain((string)$x['txt']), 0, 255)]]; break;
            case 'task': case 'followup_task': $out[] = ['type' => 'create_task', 'params' => ['title' => mb_substr($this->plain((string)$x['title']), 0, 255), 'dueInDays' => max(0, (int)($x['days'] ?? 1)), 'priority' => $pri[$x['pri'] ?? ''] ?? 'normal', 'assignTo' => 'entity_owner']]; break;
            case 'reminder': $out[] = ['type' => 'schedule_followup', 'params' => ['inDays' => max(0, (int)($x['days'] ?? 1)), 'action' => 'create_task', 'text' => mb_substr($this->plain((string)$x['txt']), 0, 255), 'assignTo' => 'entity_owner']]; break;
            case 'status': $out[] = ['type' => 'update_status', 'params' => ['target' => 'trip.status', 'value' => $x['to']]]; break;
            case 'lead_status': $out[] = ['type' => 'update_status', 'params' => ['target' => 'contact.lead_status', 'value' => $x['to'] ?? '']]; break;
            case 'crm_activity': $out[] = ['type' => 'timeline', 'params' => ['text' => mb_substr($this->plain((string)($x['txt'] ?? $name)), 0, 255)]]; break;
            default: $skipped[] = ['tag' => 'add a tag', 'pause_autos' => 'pause other automations', 'unpublish' => 'unpublish the itinerary', 'close_tasks' => 'close open tasks', 'ai' => 'an AI summary'][$x['type']] ?? $x['type'];
        } }
        if ($skipped) $notes .= ' Not rebuilt: ' . implode(', ', $skipped) . '.'; return $out; }
    private function create(string $key, string $name, array $trig, array $acts, string $notes): void {
        if (isset($trig['skip'])) { $this->out['skipped'][] = "$name — " . $trig['skip']; return; }
        if (!$acts) { $this->out['skipped'][] = "$name — none of its actions can run in LTI"; return; }
        if (Db::one('SELECT id FROM workflows WHERE source_key=?', [$key])) { $this->out['alreadyImported']++; return; }
        $def = ['triggerType' => $trig['triggerType'], 'triggerConfig' => $trig['triggerConfig'] ?? [], 'conditions' => $trig['conditions'] ?? [], 'actions' => $acts, 'delayMinutes' => $trig['delayMinutes'] ?? 0];
        if ($this->dry && array_filter($acts, function ($a) { return ($a['params']['templateId'] ?? 0) === -1; })) { $this->out['created'][] = $name; return; }
        try { $v = Workflow::validate($def); } catch (HttpError $e) { $this->out['skipped'][] = "$name — " . $e->getMessage() . ($e->fields ? ': ' . implode('; ', $e->fields) : ''); return; }
        $this->out['created'][] = $name; if ($this->dry) return;
        $desc = mb_substr(trim('Imported from Tern. Draft: review the wording and turn it on when ready.' . (isset($trig['note']) ? ' Note: ' . $trig['note'] . '.' : '') . $notes), 0, 500);
        Db::exec("INSERT INTO workflows (name, description, scope, status, trigger_type, trigger_config_json, conditions_json, actions_json, delay_minutes, definition_json, is_active, created_by, updated_by, created_at, updated_at, version, origin, source_key) VALUES (?,?,?,'draft',?,?,?,?,?,NULL,0,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,?,?)",
            [mb_substr($name, 0, 190), $desc, $v['scope'], $v['trigger_type'], $v['trigger_config_json'], $v['conditions_json'], $v['actions_json'], $v['delay_minutes'], $this->by, $this->by, LibraryImport::ORIGIN, $key]);
    }
    private function go(): array {
        $wfs = []; foreach ($this->d['workflows'] as $w) $wfs[$w['n']] = $w;
        $run = function () use ($wfs) {
            foreach ($this->d['automationTemplates'] as $a) { $notes = ''; $acts = $this->actions($a['acts'], $a['name'], $notes);
                $this->create('r27:auto:' . substr(sha1($a['tplOf'] . '|' . $a['name']), 0, 20), $a['name'] . ' (' . $a['tplOf'] . ')', $this->trigger($a, $wfs[$a['tplOf']] ?? null), $acts, $notes); }
            $pri = ['High' => 'high', 'Medium' => 'normal', 'Low' => 'low'];
            foreach ($this->d['workflows'] as $w) { $apply = []; $byAnchor = [];
                foreach ($w['steps'] as $s) { if (($s['k'] ?? '') !== 'task') continue; $task = ['type' => 'create_task', 'params' => ['title' => mb_substr($this->plain((string)$s['title']), 0, 255), 'priority' => $pri[$s['pri'] ?? ''] ?? 'normal', 'assignTo' => 'entity_owner']];
                    if (($s['anchor'] ?? 'apply') === 'apply') { $task['params']['dueInDays'] = max(0, (int)$s['days']); $apply[] = $task; }
                    else { $task['params']['dueInDays'] = 0; $byAnchor[] = [$s, $task]; } }
                if ($apply) $this->create('r27:wftasks:' . $w['id'], 'Tasks: ' . $w['n'], $this->parentTrigger($w) ?? ['skip' => 'it is applied to trips by hand'], $apply, '');
                foreach ($byAnchor as [$s, $task]) { $d = (int)$s['days'];
                    $trig = $s['anchor'] === 'start' && $d <= 0 ? ['triggerType' => 'trip.departure_approaching', 'triggerConfig' => ['daysBefore' => -$d]] : ($s['anchor'] === 'end' && $d >= 0 ? ['triggerType' => 'trip.return_passed', 'triggerConfig' => ['daysAfter' => $d]] : ['skip' => 'its timing is not supported']);
                    $this->create('r27:wftask:' . $w['id'] . ':' . $s['id'], $s['title'] . ' (' . $w['n'] . ')', $trig, [$task], ''); }
            }
        };
        if ($this->dry) $run(); else Db::tx($run);
        return ['dryRun' => $this->dry, 'created' => count($this->out['created']), 'createdNames' => $this->out['created'], 'alreadyImported' => $this->out['alreadyImported'], 'emailTemplatesCreated' => $this->out['templatesCreated'], 'skipped' => $this->out['skipped'], 'note' => 'All rebuilt workflows are drafts. Nothing runs until someone turns it on.'];
    }
}
