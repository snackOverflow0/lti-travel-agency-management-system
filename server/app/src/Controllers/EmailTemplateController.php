<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Audit, Db, Http, HttpError, Template, Validate};
final class EmailTemplateController {
    private static function find(int $id): array { $r = Db::one('SELECT * FROM email_templates WHERE id=?', [$id]); if (!$r) throw new HttpError(404, 'Template not found'); return $r; }
    private static function out(array $r): array { return ['id' => (int)$r['id'], 'name' => $r['name'], 'category' => $r['category'], 'subject' => $r['subject'], 'body' => $r['body'], 'status' => $r['status'], 'version' => (int)$r['version'], 'updatedAt' => $r['updated_at'],
        'variables' => array_values(array_unique(array_merge(Template::tokens($r['subject']), Template::tokens($r['body']))))]; }
    public static function variables(): array { Auth::require('email.send'); return ['variables' => array_map(function ($k, $v) { return ['key' => $k, 'label' => $v, 'token' => '{{' . $k . '}}']; }, array_keys(Template::VARS), Template::VARS)]; }
    public static function list(): array { Auth::require('tasks.manage'); try { self::cleanupOnce(); self::fixKnownBlanksOnce(); } catch (\Throwable $e) { error_log('[LTI tpl cleanup] ' . $e->getMessage()); } $w = []; $p = []; $st = (string)($_GET['status'] ?? 'active'); if ($st !== 'all') { Validate::enum(['s' => $st], 's', ['active', 'archived']); $w[] = 'status=?'; $p[] = $st; }
        if (($c = (string)($_GET['category'] ?? '')) !== '') { $w[] = 'category=?'; $p[] = $c; } if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $l = '%' . addcslashes($q, '%_\\') . '%'; $w[] = '(name LIKE ? OR subject LIKE ?)'; array_push($p, $l, $l); }
        $rows = array_map([self::class, 'out'], Db::all('SELECT * FROM email_templates ' . ($w ? 'WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY category, name', $p));
        // ?list=1 (the Email templates page): a short plain-text preview instead of every full body; the editor still loads the whole template.
        $used = self::usedMap(); $fold = self::folderMap(); foreach ($rows as &$r0) { $r0['usedBy'] = $used[(int)$r0['id']] ?? []; $r0['folder'] = $fold[(int)$r0['id']] ?? null; } unset($r0);
        if (!empty($_GET['list'])) foreach ($rows as &$r) { $r['body'] = mb_substr(preg_replace('/\s+/', ' ', \LTI\Template::plain((string)$r['body'])), 0, 240); $r['summaryOnly'] = true; } unset($r);
        return ['items' => $rows]; }
    /** 1.11.48: once: every stored template is cleaned (no HTML or &#039; codes, no repeated "Subject:" line, bracket blanks turned into fields),
     *  and duplicate copies are archived (the one an automation uses is kept). */
    public static function cleanBody(string $b): string { $b = str_replace(["\r\n", "\r"], "\n", $b);
        $b = (string)preg_replace(['#<(b|strong)>(.*?)</\1>#is', '#<(i|em)>(.*?)</\1>#is', '#<a\s[^>]*href="(https?://[^"]+)"[^>]*>(.*?)</a>#is', '#<li[^>]*>#i'], ['**$2**', '*$2*', '[$2]($1)', "\n- "], $b);
        $b = Template::plain($b); $b = html_entity_decode($b, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $b = (string)preg_replace('/^\s*Subject:[^\n]*\n+/i', '', $b); $b = Template::fromTern($b);
        $b = (string)preg_replace("/[ \t]+\n/", "\n", $b); return trim((string)preg_replace("/\n{3,}/", "\n\n", $b)); }
    public static function cleanupOnce(): void { if (Db::one("SELECT 1 FROM app_settings WHERE setting_key='tpl_clean_1148'")) return; $n = 0; $arch = 0;
        foreach (Db::all('SELECT id, subject, body FROM email_templates') as $t) { $b = self::cleanBody((string)$t['body']); $sj = Template::fromTern(trim(html_entity_decode(strip_tags((string)$t['subject']), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($b !== (string)$t['body'] || $sj !== (string)$t['subject']) { Db::exec('UPDATE email_templates SET subject=?, body=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [mb_substr($sj, 0, 255), $b, (int)$t['id']]); $n++; } }
        $used = self::usedMap(); $groups = [];
        foreach (Db::all("SELECT id, name, subject, source_key, updated_at FROM email_templates WHERE status='active' ORDER BY id") as $t) { $k = self::dupKey((string)$t['name']); if ($k !== '') $groups[$k][] = $t; }
        foreach ($groups as $g) { if (count($g) < 2) continue; usort($g, function ($a, $b) use ($used) { return (isset($used[(int)$b['id']]) <=> isset($used[(int)$a['id']])) ?: strcmp((string)$b['updated_at'], (string)$a['updated_at']); });
            foreach (array_slice($g, 1) as $x) if (!isset($used[(int)$x['id']])) { Db::exec("UPDATE email_templates SET status='archived', updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?", [(int)$x['id']]); $arch++; } }
        Db::exec("INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('tpl_clean_1148', ?, UTC_TIMESTAMP())", [json_encode(['cleaned' => $n, 'archived' => $arch])]);
        Audit::log(null, 'email_template.cleanup_1148', 'settings', null, ['cleaned' => $n, 'archivedDuplicates' => $arch]); }
    /** "1. BOOKING CONFIRMATION", "Booking confirmed", "Booking Confirmed (copy)" → one group. */
    private static function dupKey(string $name): string { $k = mb_strtolower(trim($name)); $k = (string)preg_replace(['/^\s*\d+\s*[.)-]\s*/', '/\(copy\)|\bcopy\b/', '/^viking:\s*/', '/[^a-z0-9 ]+/', '/\bconfirm(ed|ation)?\b/', '/\s+/'], ['', '', '', ' ', 'confirm', ' '], $k); return trim($k); }
    /** template id => the automations (workflow names) that use it. */
    public static function usedMap(): array { $m = []; if (!Db::hasColumn('email_templates', 'source_key')) return $m; $keys = [];
        foreach (Db::all("SELECT id, title, source_key, body_json FROM content_templates WHERE origin='tern' AND kind='workflow_reference' AND status='active'") as $r) { $b = json_decode((string)$r['body_json'], true) ?: [];
            foreach ((array)($b['steps'] ?? []) as $i => $st) $keys['tern:email:' . sha1((string)$r['source_key'] . '|' . $i)][] = (string)$r['title']; }
        if (!$keys) return $m;
        foreach (Db::all('SELECT id, source_key FROM email_templates WHERE source_key IS NOT NULL') as $t) if (isset($keys[(string)$t['source_key']])) $m[(int)$t['id']] = array_values(array_unique($keys[(string)$t['source_key']]));
        return $m; }
    /** 1.11.49: GET /email-templates/preview-default: the most recent trip that has a real booking (ship, confirmation, stateroom) and its primary contact. */
    /** 1.11.48/1.11.49: what would stop a template from being saved or sent: code, &…; codes, blanks that would go out as text, a repeated "Subject:" line. */
    public static function problems(string $subject, string $body): array { $out = [];
        foreach (['subject' => [$subject, 'subject'], 'body' => [$body, 'message']] as $k => [$v, $where]) {
            if (preg_match('#</?[a-z][a-z0-9]*(\s[^>]*)?/?>#i', $v, $mm)) $out[] = ['field' => $k, 'short' => 'Remove the code', 'message' => 'The ' . $where . ' still contains code (' . $mm[0] . '). Remove it; use the Bold, Italic, List and Link buttons for formatting.'];
            if (preg_match('/&(#\d+|#x[0-9a-f]+|[a-z]+);/i', $v, $mm)) $out[] = ['field' => $k, 'short' => 'Replace the code', 'message' => 'The ' . $where . ' still contains a code like ' . $mm[0] . ' instead of a character. Type the character itself (for example an apostrophe).'];
            $bl = array_values(array_filter(Template::blanks(Template::fromTern($v)), function ($x) { return !preg_match('/^[\[(]\s*(\d+\s*days?\b.*|Port|Date|Time|Number|Amount|Balance Amount|Phone|Destination)\s*[\])]$/i', $x); }));
            if (preg_match_all('/\b([A-Z][A-Za-z #]{2,30}):\s*,/', $v, $em)) foreach ($em[0] as $x) $bl[] = trim($x); // "Stateroom Category: ," — a label with no value
            if ($bl) $out[] = ['field' => $k, 'short' => 'Replace the blank', 'blanks' => array_values(array_unique($bl)), 'message' => 'The ' . $where . ' has a blank that would go out to clients as text: ' . implode(', ', array_unique($bl)) . '. Replace it with “Insert field” (for example First name, Ship, Departure date) or with real text.']; }
        if (preg_match('/^\s*Subject:/i', $body)) $out[] = ['field' => 'body', 'short' => 'Delete the Subject line', 'message' => 'The message starts with “Subject: …”. The subject has its own box; delete that first line from the message.'];
        return $out; }
    /** 1.11.49: GET /email-templates/check: every active template that would fail, so it can be fixed before an automation sends it. */
    public static function check(): array { Auth::require('email.send'); $used = self::usedMap(); $fold = self::folderMap(); $out = [];
        foreach (Db::all("SELECT id, name, subject, body FROM email_templates WHERE status='active' ORDER BY name, id") as $t) if ($p = self::problems((string)$t['subject'], self::cleanBody((string)$t['body'])))
            $out[] = ['id' => (int)$t['id'], 'name' => $t['name'], 'folder' => $fold[(int)$t['id']] ?? null, 'usedBy' => $used[(int)$t['id']] ?? [], 'problems' => array_column($p, 'message')];
        return ['templates' => $out]; }
    /** 1.11.49: once: known blanks in the Viking templates get their field (all copies). */
    public static function fixKnownBlanksOnce(): void { if (Db::one("SELECT 1 FROM app_settings WHERE setting_key='tpl_fix_1149'")) return; $n = 0;
        foreach (Db::all('SELECT id, body FROM email_templates') as $t) { $b = (string)$t['body'];
            $b = str_replace('Stateroom Category: ,', 'Stateroom Category: {{booking.category}},', $b);
            $b = (string)preg_replace('/journey through \(Port 1\),\s*\(Port 2\),\s*\(Port 3\),?\s*and\s*\(Port 4\)/i', 'journey from {{booking.embark_port}} to {{booking.disembark_port}}', $b);
            $b = str_ireplace('(River/Region)', '{{trip.destination}}', $b);
            if ($b !== (string)$t['body']) { Db::exec('UPDATE email_templates SET body=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$b, (int)$t['id']]); $n++; } }
        Db::exec("INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('tpl_fix_1149', ?, UTC_TIMESTAMP())", [(string)$n]); Audit::log(null, 'email_template.fix_blanks_1149', 'settings', null, ['fixed' => $n]); }
    /** template id => automation folder (RIVERS / OCEANS / EXPEDITIONS), for labels such as "1. BOOKING CONFIRMATION (RIVERS)". */
    public static function folderMap(): array { $m = []; if (!Db::hasColumn('email_templates', 'source_key')) return $m; $keys = [];
        foreach (Db::all("SELECT source_key, body_json FROM content_templates WHERE origin='tern' AND kind='workflow_reference' AND status='active'") as $r) { $b = json_decode((string)$r['body_json'], true) ?: []; $f = \LTI\AutomationSchedule::folderKey((string)($b['folder'] ?? ''));
            foreach ((array)($b['steps'] ?? []) as $i => $st) if ($f !== '') $keys['tern:email:' . sha1((string)$r['source_key'] . '|' . $i)] = $f; }
        foreach (Db::all('SELECT id, source_key FROM email_templates WHERE source_key IS NOT NULL') as $t) if (isset($keys[(string)$t['source_key']])) $m[(int)$t['id']] = $keys[(string)$t['source_key']];
        return $m; }
    public static function previewDefault(): array { Auth::require('email.send');
        $r = Db::one("SELECT t.id, t.name, t.primary_contact_id, CONCAT_WS(' ', c.first_name, c.last_name) contact FROM bookings b JOIN trips t ON t.id=b.trip_id LEFT JOIN contacts c ON c.id=t.primary_contact_id AND c.deleted_at IS NULL
            WHERE t.deleted_at IS NULL AND b.status<>'cancelled' AND b.confirmation_number IS NOT NULL AND b.confirmation_number<>'' AND b.details_json LIKE '%\"ship\"%' AND b.details_json LIKE '%\"stateroom\"%' AND t.primary_contact_id IS NOT NULL
            ORDER BY b.id DESC LIMIT 1");
        return $r ? ['tripId' => (int)$r['id'], 'tripName' => $r['name'], 'contactId' => (int)$r['primary_contact_id'], 'contactName' => trim((string)$r['contact'])] : ['tripId' => null]; }
    public static function get(array $pa): array { Auth::require('tasks.manage'); return ['template' => self::out(self::find((int)$pa['id']))]; }
    private static function fields(array $d, ?array $cur): array {
        $f = ['name' => Validate::str($d, 'name', 190, $cur === null) ?? $cur['name'], 'category' => array_key_exists('category', $d) ? Validate::str($d, 'category', 60) : ($cur['category'] ?? null),
            'subject' => Validate::str($d, 'subject', 255, $cur === null) ?? $cur['subject'], 'body' => Validate::str($d, 'body', 20000, $cur === null) ?? $cur['body']];
        if (preg_match('/[\r\n]/', $f['subject'])) throw new HttpError(422, Validate::MSG, ['subject' => 'The subject must be a single line']);
        $f['subject'] = Template::fromTern((string)$f['subject']); $f['body'] = Template::fromTern((string)$f['body']); // 1.11.48: (First Name), (Ship), (Departure Date)… become fields
        $bad = array_values(array_unique(array_merge(Template::validate($f['subject']), Template::validate($f['body']))));
        if ($bad) throw new HttpError(422, 'Unknown or unsafe placeholders: ' . implode(', ', $bad), ['body' => 'Use only the listed variables']);
        if ($pr = self::problems((string)$f['subject'], (string)$f['body'])) throw new HttpError(422, $pr[0]['message'], [$pr[0]['field'] => $pr[0]['short'], 'blanks' => $pr[0]['blanks'] ?? []]);
        return $f;
    }
    public static function create(): array { $u = Auth::require('email.templates'); $f = self::fields(Http::body(), null);
        $id = Db::insert("INSERT INTO email_templates (name, category, subject, body, is_published, status, created_by, updated_by, created_at, updated_at, version) VALUES (?,?,?,?,1,'active',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)", [$f['name'], $f['category'], $f['subject'], $f['body'], (int)$u['id'], (int)$u['id']]);
        Audit::log((int)$u['id'], 'email_template.created', 'email_template', $id); return ['template' => self::out(self::find($id))]; }
    public static function update(array $pa): array { $u = Auth::require('email.templates'); $cur = self::find((int)$pa['id']); $d = Http::body();
        if ($cur['status'] === 'archived') throw new HttpError(409, 'Archived templates cannot be edited'); if (isset($d['version']) && (int)$d['version'] !== (int)$cur['version']) throw new HttpError(409, 'This template was changed by someone else. Reload and try again.');
        $f = self::fields($d, $cur); Db::exec('UPDATE email_templates SET name=?, category=?, subject=?, body=?, updated_by=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$f['name'], $f['category'], $f['subject'], $f['body'], (int)$u['id'], $cur['id']]);
        Audit::log((int)$u['id'], 'email_template.updated', 'email_template', $cur['id']); return ['template' => self::out(self::find((int)$cur['id']))]; }
    public static function duplicate(array $pa): array { $u = Auth::require('email.templates'); $c = self::find((int)$pa['id']);
        $id = Db::insert("INSERT INTO email_templates (name, category, subject, body, is_published, status, created_by, updated_by, duplicated_from, created_at, updated_at, version) VALUES (?,?,?,?,1,'active',?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)", [mb_substr($c['name'] . ' (copy)', 0, 190), $c['category'], $c['subject'], $c['body'], (int)$u['id'], (int)$u['id'], $c['id']]);
        Audit::log((int)$u['id'], 'email_template.duplicated', 'email_template', $id); return ['template' => self::out(self::find($id))]; }
    /** 1.11.57: DELETE /email-templates/{id}: only a template no automation uses (no workflow sends it, not part of an email set). Emails already sent keep their text. */
    public static function delete(array $pa): array { $u = Auth::require('email.templates'); $c = self::find((int)$pa['id']); $id = (int)$c['id'];
        foreach (Db::all('SELECT id, name, actions_json FROM workflows' . (Db::hasColumn('workflows', 'deleted_at') ? ' WHERE deleted_at IS NULL' : '')) as $w)
            foreach ((array)(json_decode((string)$w['actions_json'], true) ?: []) as $a) if (($a['type'] ?? '') === 'queue_email' && (int)($a['params']['templateId'] ?? 0) === $id)
                throw new HttpError(409, 'The automation “' . $w['name'] . '” sends this template. Change that automation first, or archive the template instead.');
        if (Db::hasColumn('email_templates', 'source_key') && strpos((string)(Db::one('SELECT source_key FROM email_templates WHERE id=?', [$id])['source_key'] ?? ''), 'tern:email:') === 0)
            throw new HttpError(409, 'This template is part of an email set (Rivers, Oceans or Expeditions). Archive it instead.');
        Db::tx(function () use ($id) { Db::exec('UPDATE emails SET template_id=NULL WHERE template_id=?', [$id]); Db::exec('DELETE FROM email_templates WHERE id=?', [$id]); });
        Audit::log((int)$u['id'], 'email_template.deleted', 'email_template', $id, ['name' => $c['name'] ?? null]); return ['deleted' => true]; }
    public static function archive(array $pa): array { $u = Auth::require('email.templates'); $c = self::find((int)$pa['id']); Db::exec("UPDATE email_templates SET status='archived', updated_by=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?", [(int)$u['id'], $c['id']]);
        Audit::log((int)$u['id'], 'email_template.archived', 'email_template', $c['id']); return ['template' => self::out(self::find((int)$c['id']))]; }
    public static function preview(array $pa): array { $u = Auth::require('email.send'); $t = self::find((int)$pa['id']); $d = Http::body(); $ids = EmailController::linkIds($u, $d);
        if (!$ids['contact_id'] && $ids['trip_id']) $ids['contact_id'] = ($c = Db::one('SELECT primary_contact_id FROM trips WHERE id=?', [$ids['trip_id']])) && $c['primary_contact_id'] ? (int)$c['primary_contact_id'] : null; // 1.11.48
        $ctx = Template::context($ids['contact_id'], $ids['trip_id'], $ids['booking_id'], $ids['invoice_id']); [$s, $m1] = Template::render(Template::fromTern((string)$t['subject']), $ctx); [$b, $m2] = Template::render(self::cleanBody((string)$t['body']), $ctx);
        return ['subject' => $s, 'body' => $b, 'missing' => array_values(array_unique(array_merge($m1, $m2))), 'note' => 'Preview only. Missing values must be filled before the message can be queued.']; }
}
