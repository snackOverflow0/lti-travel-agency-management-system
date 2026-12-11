<?php
declare(strict_types=1);
namespace LTI;
/** Works out when every step of an automation folder (EXPEDITIONS / OCEANS / RIVERS) happens for one booking, from the agency's
 *  Tern automation templates (Library › Automations), and turns an approved schedule into queued emails and tasks.
 *
 *  Timing comes from each template: "Automation Added" (now), "Trip Created" (+N days), "Trip Starts" (−N days), "Trip Ends" (+N days),
 *  at the time and time zone written on the template (8:00 AM New York). Final payment notices use the real final payment date from
 *  the Viking statement (30 / 14 / 7 days before it) instead of the estimate written in Tern.
 *  No client gets more than $perDay emails on one day: extra emails move to the next day. Steps whose date has already passed are skipped.
 *  An email that still has blanks only a person can fill (e.g. "(Hotel Name)") is saved as a draft with a review task, never sent as is. */
final class AutomationSchedule {
    const FOLDERS = ['EXPEDITIONS', 'OCEANS', 'RIVERS'];
    public static function folderKey(string $f): string { $f = strtoupper(trim((string)preg_replace('/[^A-Za-z].*$/', '', trim($f)))); return $f; }
    /** The automation templates of one folder, in their numbered order. */
    public static function templates(string $folder): array {
        $out = [];
        foreach (Db::all("SELECT id, title, source_key, body_json FROM content_templates WHERE origin='tern' AND kind='workflow_reference' AND status='active' ORDER BY id") as $r) {
            $b = json_decode((string)$r['body_json'], true) ?: []; if (self::folderKey((string)($b['folder'] ?? '')) !== $folder) continue;
            $r['body'] = $b; $r['n'] = preg_match('/^\s*(\d+)/', $r['title'], $m) ? (int)$m[1] : 99; $out[] = $r; }
        usort($out, function ($a, $b) { return $a['n'] <=> $b['n'] ?: $a['id'] <=> $b['id']; });
        return $out;
    }
    /** 1.11.55: true when $name is the name of a step in the $folder email set (numbers and punctuation ignored: "1. BOOKING CONFIRMATION"). */
    public static function normName(string $x): string { return trim((string)preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower((string)preg_replace('/^\s*\d+\s*[.)]\s*/', '', $x)))); }
    public static function isSetStep(string $folder, string $name): bool { $want = self::normName($name); if ($want === '') return false; foreach (self::templates($folder) as $t) if (self::normName((string)$t['title']) === $want) return true; return false; }
    /** 1.11.57: emails a workflow already sent on this trip, by the workflow's name ("1. BOOKING CONFIRMATION"): the matching email-set step is not sent again. */
    public static function sentByWorkflow(int $tripId): array { if (!Db::hasColumn('emails', 'workflow_execution_id')) return []; $out = [];
        foreach (Db::all("SELECT wf.name, MIN(COALESCE(e.accepted_at, e.created_at)) at FROM emails e JOIN workflow_executions x ON x.id=e.workflow_execution_id JOIN workflows wf ON wf.id=x.workflow_id
            WHERE e.trip_id=? AND e.status IN ('accepted','sending','unknown') GROUP BY wf.name", [$tripId]) as $r) { $k = self::normName((string)$r['name']); if ($k !== '' && !isset($out[$k])) $out[$k] = [(string)$r['name'], (string)$r['at']]; }
        return $out; }
    public static function folders(): array { $f = []; foreach (Db::all("SELECT body_json FROM content_templates WHERE origin='tern' AND kind='workflow_reference' AND status='active'") as $r) { $k = self::folderKey((string)((json_decode((string)$r['body_json'], true) ?: [])['folder'] ?? '')); if (in_array($k, self::FOLDERS, true)) $f[$k] = ($f[$k] ?? 0) + 1; } return $f; }
    private static function tz(string $timing, string $agencyTz): string {
        if (preg_match('#America\s*-\s*New York|\bE[SD]T\b#i', $timing)) return 'America/New_York';
        if (preg_match('#America\s*-\s*(Chicago|Denver|Los Angeles|Phoenix)#i', $timing, $m)) return 'America/' . str_replace(' ', '_', $m[1]);
        return $agencyTz ?: 'America/New_York';
    }
    /**
     * @param array $ctx trip dates and merge values: start, end, created (Y-m-d), finalPaymentDate, now (DateTimeImmutable UTC), perDay, vars (merge values), agencyTz
     * @return array list of steps: key, n, name, type (email|task), at (local ISO), atUtc, tz, rule, status (send|draft|skip|task), reason, subject, preview, blanks
     */
    public static function build(string $folder, array $ctx): array {
        $now = $ctx['now'] ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')); $perDay = max(1, min(20, (int)($ctx['perDay'] ?? 4))); $steps = [];
        $d = (array)($ctx['data'] ?? []); $vars = (array)($ctx['vars'] ?? []);
        $booked = (string)($ctx['booked'] ?? ($ctx['created'] ?? $now->format('Y-m-d')));
        $fp = !empty($ctx['finalPaymentDate']) ? ScheduleRules::fridayYmd((string)$ctx['finalPaymentDate']) : null; // a weekend due date is shown as the Friday before
        $decision = ScheduleRules::fridayYmd(date('Y-m-d', strtotime($booked . ' +14 days')));
        $d += ['decisionBy' => ScheduleRules::label($decision), 'fp' => ScheduleRules::label($fp)];
        if ($fp) { $vars['booking.final_payment_date'] = ScheduleRules::label($fp); }
        foreach (self::templates($folder) as $t) { $b = $t['body']; $trigger = mb_strtolower(trim((string)($b['trigger'] ?? ''))); $timing = (string)($b['timing'] ?? '');
            $kind = ScheduleRules::kind((string)$t['title']);
            $tz = new \DateTimeZone(self::tz($timing, (string)($ctx['agencyTz'] ?? ''))); $n = preg_match('/(\d+)\s*days?\s*(before|after)/i', $timing, $m) ? (int)$m[1] * (strtolower($m[2]) === 'before' ? -1 : 1) : 0;
            [$hh, $mm] = preg_match('/at\s+(\d{1,2}):(\d{2})/i', $timing, $tm) ? [(int)$tm[1], (int)$tm[2]] : [8, 0];
            $base = null; $rule = ''; $skip = ''; $nodate = false;
            if ($kind === 'ins1') $trigger = 'automation added';
            if (in_array($kind, ['ins2', 'ins3'], true)) { $base = $booked; $n = $kind === 'ins2' ? 6 : 14; $rule = $n . ' days after booking'; $hh = 8; $mm = 0; }
            elseif ($kind === 'thanks' && !empty($ctx['end'])) { $base = $ctx['end']; $n = 3; $rule = '3 days after return'; }
            elseif (preg_match('/final payment\s+(\d+)-day/i', $t['title'], $fpm) || in_array($kind, ['fp30', 'fp14', 'fp7'], true)) { $days = isset($fpm[1]) ? (int)$fpm[1] : (int)substr($kind, 2);
                if ($fp) { $base = $fp; $n = -$days; $rule = $days . ' days before the final payment date (from the statement)'; } else { $skip = !empty($ctx['manual']) ? 'No final payment date on the booking (add it under Booking › Final payment due)' : 'No final payment date on the statement'; $rule = $days . ' days before the final payment date'; } }
            elseif ($trigger === 'trip starts' && !empty($ctx['start'])) { $base = $ctx['start']; $rule = abs($n) . ' days ' . ($n <= 0 ? 'before departure' : 'after departure'); }
            elseif ($trigger === 'trip ends' && !empty($ctx['end'])) { $base = $ctx['end']; $rule = $n ? abs($n) . ' days after return' : 'on the return date'; }
            elseif ($trigger === 'trip created') { $base = $ctx['created'] ?? $now->format('Y-m-d'); $rule = $n ? abs($n) . ' days after the trip was created' : 'when the trip is created'; }
            if ($base) { $at = (new \DateTimeImmutable($base . ' 00:00:00', $tz))->modify(($n >= 0 ? '+' : '') . $n . ' days')->setTime($hh, $mm); $immediate = false;
                $fri = ScheduleRules::friday($at); if ($fri != $at) { $at = $fri < $now ? ScheduleRules::monday($at) : $fri; $rule .= ' (moved off the weekend)'; }
                $rule .= ', ' . $at->format('g:i A') . ' ' . str_replace(['America/', '_'], ['', ' '], $tz->getName()) . ' time'; }
            elseif ($skip !== '') { $at = $now->setTimezone($tz); $immediate = false; }
            elseif (in_array($trigger, ['trip starts', 'trip ends'], true)) { $at = $now->setTimezone($tz); $rule = 'needs the trip ' . ($trigger === 'trip starts' ? 'departure' : 'return') . ' date'; $immediate = false; $nodate = true; }
            else { $at = $now->setTimezone($tz); $rule = 'right away'; $immediate = true;
                // 1.11.30: "right away" never lands on a Saturday or Sunday (agency time zone): it waits for Monday 8:00 AM
                if ((int)$at->format('N') >= 6) { $at = $at->modify('next monday')->setTime(8, 0); $rule = 'right away (moved to Monday, after the weekend)'; } }
            $hasEmail = false; foreach ($b['steps'] ?? [] as $s) if (stripos((string)($s['actionType'] ?? ''), 'email') !== false) $hasEmail = true;
            foreach ($b['steps'] ?? [] as $i => $s) { $type = stripos((string)($s['actionType'] ?? ''), 'email') !== false ? 'email' : (stripos((string)($s['actionType'] ?? ''), 'task') !== false ? 'task' : null); if (!$type) continue;
                if ($type === 'task' && $hasEmail) continue; // the task beside an email is the same email again with AI instructions: never a separate task
                $row = ['key' => 'r' . $t['id'] . ':' . $i, 'refId' => (int)$t['id'], 'refKey' => (string)($t['source_key'] ?? $t['id']), 'stepIndex' => $i, 'n' => $t['n'], 'name' => preg_replace('/\s+/', ' ', $t['title']), 'kind' => $kind, 'type' => $type, 'atObj' => $at, 'immediate' => $immediate, 'nodate' => $nodate, 'skip' => $skip, 'rule' => $rule, 'step' => $s];
                $steps[] = $row;
                if ($kind === 'ins1' && $type === 'email') { // "Travel insurance reminder": the day after booking
                    $ra = (new \DateTimeImmutable(max($booked, (string)($ctx['created'] ?? $booked)) . ' 00:00:00', $tz))->modify('+1 day')->setTime(8, 0); $rr = 'the day after booking';
                    $fri = ScheduleRules::friday($ra); if ($fri != $ra) { $ra = $fri < $now ? ScheduleRules::monday($ra) : $fri; $rr .= ' (moved off the weekend)'; }
                    $steps[] = ['key' => 'r' . $t['id'] . ':insR', 'refId' => (int)$t['id'], 'refKey' => '', 'stepIndex' => -1, 'n' => $t['n'], 'name' => 'Travel insurance reminder', 'kind' => 'insR', 'type' => 'email', 'atObj' => $ra, 'immediate' => false, 'nodate' => false, 'skip' => '', 'rule' => $rr . ', 8:00 AM ' . str_replace(['America/', '_'], ['', ' '], $tz->getName()) . ' time', 'step' => []];
                    // 1.11.29: "Travel Insurance – Final Reminder", 10 days after booking (between the second and the last reminder)
                    $fa = (new \DateTimeImmutable($booked . ' 00:00:00', $tz))->modify('+10 days')->setTime(8, 0); $fr = '10 days after booking';
                    $ff = ScheduleRules::friday($fa); if ($ff != $fa) { $fa = $ff < $now ? ScheduleRules::monday($fa) : $ff; $fr .= ' (moved off the weekend)'; }
                    $steps[] = ['key' => 'r' . $t['id'] . ':insF', 'refId' => (int)$t['id'], 'refKey' => '', 'stepIndex' => -1, 'n' => $t['n'], 'name' => 'Travel Insurance – Final Reminder', 'kind' => 'insF', 'type' => 'email', 'atObj' => $fa, 'immediate' => false, 'nodate' => false, 'skip' => '', 'rule' => $fr . ', 8:00 AM ' . str_replace(['America/', '_'], ['', ' '], $tz->getName()) . ' time', 'step' => []]; } } }
        usort($steps, function ($a, $b) { return $a['atObj'] <=> $b['atObj'] ?: $a['n'] <=> $b['n']; });
        // 1.11.33: steps turned off for every booking (Settings) or for this booking, and no insurance emails once Viking TripMate is bought
        $sentW = (array)($ctx['sentByWorkflow'] ?? []); $offAll = self::offKeys(); $offHere = (array)($ctx['skipKeys'] ?? []); $tripMate = ($d['tripMate'] ?? null) === 'bought'; $paidFull = !empty($d['fullyPaid']);
        foreach ($steps as &$st1) { if ($st1['skip'] !== '') continue; $k = (string)$st1['key'];
            if ($tripMate && (in_array($st1['kind'], ['ins1', 'ins2', 'ins3', 'insR', 'insF'], true) || preg_match('/insurance|travel protection/i', (string)$st1['name']))) $st1['skip'] = (($ctx['supplier'] ?? '') !== '' ? 'Travel protection was bought' : 'Viking TripMate travel protection was bought') . ': no insurance reminder needed'; // 1.11.60: also steps named "…Insurance…"
            elseif ($paidFull && (in_array($st1['kind'], ['fp30', 'fp14', 'fp7'], true) || preg_match('/final payment/i', (string)$st1['name']))) $st1['skip'] = 'Paid in full (balance $0): no final payment reminder needed'; // 1.11.41; 1.11.60: also when payments recorded in LTI bring the balance to $0
            elseif (($sw = $sentW[self::normName((string)$st1['name'])] ?? null) && $st1['type'] === 'email') $st1['skip'] = 'Already sent on ' . date('M j, Y', strtotime($sw[1] . ' UTC')) . ' by the workflow "' . $sw[0] . '": not sent again'; // 1.11.57
            elseif (in_array($k, $offHere, true)) $st1['skip'] = 'Turned off for this booking';
            elseif (in_array($k, $offAll, true)) $st1['skip'] = 'Turned off for every booking'; }
        unset($st1);
        $perDate = []; $out = []; $hannah = null;
        foreach ($steps as $s) { $at = $s['atObj']; $o = ['key' => $s['key'], 'refId' => $s['refId'], 'n' => $s['n'], 'name' => $s['name'], 'kind' => $s['kind'], 'type' => $s['type'], 'rule' => $s['rule'], 'status' => $s['type'] === 'task' ? 'task' : 'send', 'reason' => '', 'subject' => '', 'preview' => '', 'blanks' => []];
            if ($s['skip'] !== '') { $o['status'] = 'skip'; $o['reason'] = $s['skip']; }
            elseif ($s['nodate']) { $o['status'] = 'skip'; $o['reason'] = 'The trip has no ' . (strpos($s['rule'], 'return') !== false ? 'return' : 'departure') . ' date yet'; }
            elseif (!$s['immediate'] && $at < $now->modify('-1 hour')) { $o['status'] = 'skip'; $o['reason'] = 'This date has already passed'; }
            if ($s['type'] === 'email' && $o['status'] === 'send') { // daily limit per client; a day pushed onto a weekend goes to Monday
                $moved = false; while (($perDate[$at->format('Y-m-d')] ?? 0) >= $perDay) { $at = ScheduleRules::monday($at->modify('+1 day'))->setTime($s['immediate'] ? 8 : (int)$at->format('G'), $s['immediate'] ? 0 : (int)$at->format('i')); $moved = true; }
                $perDate[$at->format('Y-m-d')] = ($perDate[$at->format('Y-m-d')] ?? 0) + 1; if ($moved) $o['reason'] = 'Moved to the next weekday: no more than ' . $perDay . ' emails a day'; }
            if ($s['type'] === 'email') {
                $dd = $d; if (!empty($ctx['start'])) $dd['daysUntil'] = (int)floor((strtotime($ctx['start']) - strtotime($at->format('Y-m-d'))) / 86400);
                $fromTpl = false; if ($s['kind'] === 'insR') { $subj = ''; $body = ScheduleRules::insuranceReminder($dd); }
                elseif ($s['kind'] === 'insF') { $subj = ''; $body = ScheduleRules::insuranceFinal($dd); }
                elseif ($s['kind'] === 'booking') { [$subj, , $fromTpl] = self::content($s['refKey'], $s['stepIndex'], $s['step']); $body = ScheduleRules::bookingConfirmation($dd); } // the template's subject, a body written from this booking
                elseif ($s['kind'] === 'nextvoyage') { $subj = ''; $body = ScheduleRules::nextVoyage($dd); }
                else [$subj, $body, $fromTpl] = self::content($s['refKey'], $s['stepIndex'], $s['step']);
                $subj = ScheduleRules::money1((string)$subj); $body = ScheduleRules::money1((string)$body);
                $raw = $body;
                [$body, $flags] = ScheduleRules::fillBody($s['kind'], $body, $dd); $subj = ScheduleRules::fillLine($subj, $dd);
                if (($ns = (string)($ctx['supplier'] ?? '')) !== '') { /* 1.11.53: a non-Viking trip: no Viking text, and no sentence about a field it has no value for (ship, stateroom…) */
                    $vv = (array)($ctx['vars'] ?? []); $body = ScheduleRules::pruneMissing(ScheduleRules::neutral(Template::fromTern($body), $ns), $vv);
                    $subj = (string)preg_replace_callback('/\{\{\s*([^{}]*?)\s*\}\}/', function ($m) use ($vv) { $k = Template::ALIASES[$m[1]] ?? $m[1]; return isset($vv[$k]) && $vv[$k] !== '' ? $m[0] : ''; }, ScheduleRules::neutral(Template::fromTern($subj), $ns));
                    $subj = trim((string)preg_replace(['/\s+([,.!?])/', '/\s{2,}/', '/[,\s—–-]+$/u'], ['$1', ' ', ''], $subj)); }
                [$subjT, $body, $missing] = self::fill($subj, $body, $vars);
                if (($ns = (string)($ctx['supplier'] ?? '')) !== '') { $subjT = ScheduleRules::dedupeSup($subjT, $ns); $body = ScheduleRules::dedupeSup($body, $ns); }
                $tplS = ScheduleRules::SUBJECTS[$s['kind']] ?? null;
                // 1.11.48: an LTI email template's own subject is used as written (e.g. "VIKING: You're Officially Booked …"); the built-in subjects only when there is none
                if ($fromTpl && trim($subjT) !== '' && !ScheduleRules::hasBlank($subjT)) $subj = trim((string)preg_replace('/\s+/', ' ', $subjT));
                else $subj = $tplS !== null ? strtr($tplS, ['{cruise}' => (string)($dd['cruise'] ?? ''), '{fp}' => (string)($dd['fp'] ?? ''), '{decisionBy}' => (string)($dd['decisionBy'] ?? '')]) : ScheduleRules::cleanSubject($subjT);
                $subj = trim((string)preg_replace('/\s*[-–—]?\s*$/u', '', (string)preg_replace('/\s*\b(for|on)\s*$/i', '', $subj))); if ($subj === '' || ScheduleRules::hasBlank($subj)) $subj = ScheduleRules::cleanSubject((string)$s['name']);
                if (($ns = (string)($ctx['supplier'] ?? '')) !== '') $subj = ScheduleRules::dedupeSup($subj, $ns);
                if (!empty($ctx['land'])) { $subj = ScheduleRules::landWords($subj); $body = ScheduleRules::landWords($body); } // 1.11.57: no "voyage" / "Before You Sail" for a safari or tour
                $o['subject'] = $subj; $o['body'] = $body; $o['preview'] = mb_substr(preg_replace('/\s+/', ' ', $body), 0, 220);
                $o['blanks'] = array_values(array_unique(array_merge(ScheduleRules::hasBlank($subj . "\n" . $body) ? Template::blanks($subj . "\n" . $body) : [], array_map(function ($k) { return Template::VARS[$k] ?? $k; }, $missing))));
                if (!empty($flags['phone'])) array_unshift($o['blanks'], 'the advisor phone (add it to ' . (($dd['advisorName'] ?? '') !== '' ? $dd['advisorName'] . '’s' : 'the advisor’s') . ' staff profile)');
                // A template that was filled in by hand for one client ("Dear Thomas,") must never go to other clients automatically.
                // A template that was filled in by hand for one client ("Dear Thomas,") must never go to other clients automatically.
                if (preg_match('/^\s*(?:Dear|Hi|Hello)\s+([A-Z][a-z]+)\b(?!\s*\{)/u', $raw, $hn) && strpos($raw, 'First Name') === false && strpos($raw, '{{') === false && $s['kind'] !== 'insR' && $s['kind'] !== 'insF' && $s['kind'] !== 'booking' && $s['kind'] !== 'nextvoyage') array_unshift($o['blanks'], 'the client name (the template says “' . $hn[0] . '”)');
                if ($o['status'] === 'send' && $s['kind'] === 'nextvoyage') { $o['status'] = 'hold'; $o['reason'] = 'Waits for the advisor to pick Library itineraries; the advisor gets a task and a reminder on the send date'; }
                elseif ($o['status'] === 'send' && $o['blanks']) { $o['status'] = 'draft'; $o['reason'] = 'Needs ' . implode(', ', array_slice($o['blanks'], 0, 4)) . (count($o['blanks']) > 4 ? '…' : '') . ' first'; } }
            else { $tt = trim((string)($s['step']['taskTitle'] ?? '')); $o['subject'] = ($tt === '' || preg_match('/^new task$/i', $tt)) ? ScheduleRules::cleanSubject((string)$s['name']) : $tt;
                $o['preview'] = mb_substr(ScheduleRules::cleanTask((string)($s['step']['details'] ?? '')), 0, 400);
                if (in_array($s['kind'], ['welcome', 'thanks'], true)) { $hannah = $hannah ?? ScheduleRules::hannah(); $o['assignTo'] = 'hannah'; $o['assigneeName'] = $hannah['name']; $o['notify'] = $hannah['email'];
                    $who = (string)($d['guests'] ?? ''); $conf = (string)($d['confirmation'] ?? '');
                    if ($s['kind'] === 'welcome') { $o['subject'] = 'Welcome Package — ' . implode(', ', array_filter([(string)($d['cruise'] ?? ''), $who, $conf !== '' ? 'confirmation ' . $conf : '']));
                        $o['preview'] = ($ctx['supplier'] ?? '') !== '' ? 'Prepare and mail the Welcome Package.' : 'Prepare and mail the Welcome Package. The agency statement and guest information form are attached to the notice email and saved on the trip.'; }
                    else { $o['subject'] = 'Thank you card' . ($who !== '' ? ' — ' . $who : ''); if ($o['preview'] === '') $o['preview'] = 'Print out a Thank you card along with the best picture of the client/s during the trip. A handwritten card by the ADVISOR.'; } } }
            $o['at'] = $at->format('Y-m-d\TH:i'); $o['atUtc'] = $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'); $o['tz'] = $at->getTimezone()->getName(); $o['dateLabel'] = $at->format('D, M j, Y · g:i A T'); $o['dateText'] = $at->format('F j, Y');
            $out[] = $o; }
        return $out;
    }
    /** Subject and plain-text body: the LTI copy of the email template when it exists (it may have been edited), else the Tern text. */
    private static function content(string $refKey, int $i, array $s): array {
        $tpl = Db::hasColumn('email_templates', 'source_key') ? Db::one("SELECT subject, body FROM email_templates WHERE source_key=? AND status='active'", ['tern:email:' . sha1($refKey . '|' . $i)]) : null;
        $subj = $tpl ? (string)$tpl['subject'] : trim((string)($s['emailSubject'] ?? '')); $body = $tpl ? Template::plain((string)$tpl['body']) : trim((string)($s['emailBody'] ?? ''));
        $body = (string)preg_replace('/^Subject:.*\R+/', '', $body); // Tern bodies repeat the subject on the first line
        return [$subj, $body, (bool)$tpl];
    }
    private static function fill(string $subj, string $body, array $vars): array { [$s, $m1] = Template::render(Template::fromTern($subj), $vars); [$b, $m2] = Template::render(Template::fromTern($body), $vars); return [str_replace(["\r", "\n"], ' ', $s), $b, array_values(array_unique(array_merge($m1, $m2)))]; }

    /** Saves an approved schedule: emails are queued for their send time (drafts when blanks remain), tasks are created with that due date.
     *  Running it again for the same trip updates emails and tasks that have not gone out yet; sent ones are never touched. */
    public static function apply(array $plan, array $links, ?string $to, int $assignee, int $by): array {
        $res = ['queued' => 0, 'drafts' => 0, 'tasks' => 0, 'skipped' => 0, 'updated' => 0, 'kept' => 0]; $hasPlan = Db::hasColumn('emails', 'plan_key');
        $seen = []; foreach ($plan as $p) { $key = 'plan:t' . $links['trip_id'] . ':' . $p['key']; $seen[] = $key;
            if ($p['status'] === 'skip' && self::isAutoSkip((string)($p['reason'] ?? ''))) $res['autoSkipped'] = ($res['autoSkipped'] ?? 0) + self::skipKey($key, (string)$p['reason']); /* 1.11.60 */
            if ($p['status'] === 'skip') { $res['skipped']++; if (($p['reason'] ?? '') === 'Turned off for every booking') $res['offAll'] = ($res['offAll'] ?? 0) + 1; continue; }
            if ($p['type'] === 'task') { $dk = mb_substr($key . ':task', 0, 190);
                if ($x = Db::one('SELECT id, completed_at FROM tasks WHERE dedupe_key=?', [$dk])) { if (!$x['completed_at']) { Db::exec('UPDATE tasks SET due_date=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [substr($p['at'], 0, 10), $x['id']]); $res['updated']++; } else $res['kept']++; continue; }
                $who = ($p['assignTo'] ?? '') === 'hannah' ? ((ScheduleRules::hannah()['id'] ?? null) ?: $assignee) : (Workflow::named($p['subject'] . ' ' . ($p['preview'] ?? '')) ?: $assignee);
                $tk = Db::insert("INSERT INTO tasks (title, description, due_date, priority, status, assigned_to, trip_id, contact_id, booking_id, source, dedupe_key, created_by, created_at, updated_at, version) VALUES (?,?,?,'normal','todo',?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
                    [mb_substr($p['subject'], 0, 255), $p['preview'] ?: null, substr($p['at'], 0, 10), $who, $links['trip_id'], $links['contact_id'], $links['booking_id'], mb_substr('Automation: ' . $p['name'], 0, 120), $dk, $by]); $res['tasks']++;
                if (!empty($p['notify'])) { $res['notices'] = ($res['notices'] ?? 0) + self::notice($p, $links, $by); }
                continue; }
            $status = ($p['status'] === 'send' && $to) ? 'queued' : 'draft'; $hold = $p['status'] === 'hold';
            $ex = $hasPlan ? Db::one('SELECT id, status, error, scheduled_at FROM emails WHERE plan_key=?', [$key]) : null;
            /* 1.11.56: a Next Voyage Ideas email whose ideas were picked keeps its ideas, status and date on Schedule again (it is built from the picked
               itineraries, not from the plan); one stopped by Stop all is restarted as it was */
            if ($ex && ($p['kind'] ?? '') === 'nextvoyage' && \LTI\Controllers\NextVoyageController::picked((int)$links['trip_id'], (int)$ex['id'])) {
                if ($ex['status'] === 'queued') { $res['kept']++; continue; }
                if ($ex['status'] === 'cancelled' && !empty($links['restart']) && strpos((string)$ex['error'], 'Stopped:') === 0 && trim((string)$ex['error']) !== 'Stopped: by the advisor' && $to) {
                    $at = max((string)$ex['scheduled_at'], gmdate('Y-m-d H:i:s')); Db::exec("UPDATE emails SET status='queued', error=NULL, to_addr=?, scheduled_at=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?", [$to, $at, (int)$ex['id']]);
                    Db::exec("DELETE FROM scheduled_jobs WHERE dedupe_key=? AND status IN ('cancelled','completed','failed')", ['email:' . (int)$ex['id']]); Jobs::enqueue('email.send', ['emailId' => (int)$ex['id']], $at, 'email:' . (int)$ex['id'], 3);
                    $res['restarted'] = ($res['restarted'] ?? 0) + 1; $res['updated']++; continue; } }
            /* 1.11.54: pressing Schedule again restarts emails that were stopped for the whole trip ("Stop all", archived / cancelled trip) and never sent.
               One email stopped on its own stays stopped; a step turned off ("Never send this step") is skipped above. */
            $restarted = false; if ($ex && !empty($links['restart']) && $ex['status'] === 'cancelled' && strpos((string)$ex['error'], 'Stopped:') === 0 && trim((string)$ex['error']) !== 'Stopped: by the advisor') { $restarted = true; $res['restarted'] = ($res['restarted'] ?? 0) + 1; }
            /* 1.11.60: a reminder skipped because the balance was $0 (or travel protection was bought) comes back when that is no longer true (e.g. a payment reversed) */
            if (!$restarted && $ex && $ex['status'] === 'cancelled' && strpos((string)$ex['error'], 'Skipped: ') === 0 && self::isAutoSkip(substr((string)$ex['error'], 9)) && (!empty($links['unskip']) || !empty($links['restart']))) { $restarted = true; $res['unskipped'] = ($res['unskipped'] ?? 0) + 1; }
            if ($ex) { if (!$restarted && !in_array($ex['status'], ['queued', 'draft', 'failed'], true)) { $res['kept']++; if ($ex['status'] === 'cancelled') $res['stoppedKept'] = ($res['stoppedKept'] ?? 0) + 1; continue; }
                if (Db::one("SELECT 1 FROM audit_log WHERE entity_type='email' AND entity_id=? AND action='email.edited' LIMIT 1", [(string)$ex['id']])) Db::exec('UPDATE emails SET status=?, to_addr=?, scheduled_at=?, error=NULL, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$status, $to, $p['atUtc'], $ex['id']]); /* 1.11.60: an email edited by hand keeps its text */
                else Db::exec('UPDATE emails SET status=?, to_addr=?, subject=?, body=?, scheduled_at=?, error=NULL, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$status, $to, mb_substr($p['subject'], 0, 255), $p['body'], $p['atUtc'], $ex['id']]); $eid = (int)$ex['id']; $res['updated']++;
                Db::exec("UPDATE scheduled_jobs SET status='cancelled', updated_at=UTC_TIMESTAMP() WHERE dedupe_key=? AND status='pending'", ['email:' . $eid]); Db::exec("DELETE FROM scheduled_jobs WHERE dedupe_key=? AND status='cancelled'", ['email:' . $eid]); }
            else { $eid = Db::insert("INSERT INTO emails (direction, status, to_addr, subject, body, contact_id, trip_id, booking_id, created_by, created_at, updated_at, version" . ($hasPlan ? ', scheduled_at, plan_key' : '') . ") VALUES ('outbound',?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1" . ($hasPlan ? ',?,?' : '') . ")",
                array_merge([$status, $to, mb_substr($p['subject'], 0, 255), $p['body'], $links['contact_id'], $links['trip_id'], $links['booking_id'], $by], $hasPlan ? [$p['atUtc'], $key] : [])); if (!$hold) $res[$status === 'queued' ? 'queued' : 'drafts']++; }
            if ($status === 'queued') { Jobs::enqueue('email.send', ['emailId' => $eid], $p['atUtc'], 'email:' . $eid, 3);
                // the email no longer needs review (e.g. the advisor phone was added): close its open "Review and send" task
                Db::exec("UPDATE tasks SET status='completed', completed_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE dedupe_key=? AND completed_at IS NULL", [mb_substr($key . ':review', 0, 190)]); }
            elseif ($hold) { $res['held'] = ($res['held'] ?? 0) + 1; $dk = mb_substr($key . ':pick', 0, 190); $due = max(gmdate('Y-m-d'), date('Y-m-d', strtotime(substr($p['at'], 0, 10) . ' -3 days')));
                if (!Db::one('SELECT id FROM tasks WHERE dedupe_key=?', [$dk])) Db::exec("INSERT INTO tasks (title, description, due_date, priority, status, assigned_to, trip_id, contact_id, booking_id, source, dedupe_key, created_by, created_at, updated_at, version) VALUES (?,?,?,'normal','todo',?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
                    ['Pick Next Voyage Ideas for this client', 'Open the trip and choose one or more Library itineraries under Next Voyage Ideas. The email goes out on ' . $p['dateLabel'] . ' once ideas are picked; until then it waits.', $due, $assignee, $links['trip_id'], $links['contact_id'], $links['booking_id'], mb_substr('Automation: ' . $p['name'], 0, 120), $dk, $by]); }
            elseif ($p['status'] === 'send' && !$to) { $res['waitEmail'] = ($res['waitEmail'] ?? 0) + 1; } // 1.11.58: ready but no client email yet: one task for the trip (below), not one per email
            else { $dk = mb_substr($key . ':review', 0, 190); if (!Db::one('SELECT id FROM tasks WHERE dedupe_key=?', [$dk]))
                Db::exec("INSERT INTO tasks (title, description, due_date, priority, status, assigned_to, trip_id, contact_id, booking_id, source, dedupe_key, created_by, created_at, updated_at, version) VALUES (?,?,?,'normal','todo',?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
                    [mb_substr('Review and send: ' . $p['subject'], 0, 255), ($p['reason'] ?: 'Fill in the blanks, then send it from Emails › Drafts.'), substr($p['at'], 0, 10), $assignee, $links['trip_id'], $links['contact_id'], $links['booking_id'], mb_substr('Automation: ' . $p['name'], 0, 120), $dk, $by]); }
            if ($links['contact_id']) Events::activity('contact', (int)$links['contact_id'], 'email.scheduled', $by, ($status === 'queued' ? 'Email scheduled for ' : 'Draft email for ') . $p['dateLabel'] . ': ' . mb_substr($p['subject'], 0, 140)); }
        $res['removed'] = self::cleanTrip((int)$links['trip_id'], $seen);
        /* 1.11.58: one "Add the client's email" task while the emails wait for an address; it closes by itself once the email is added and they are queued */
        $nk = 'plan:t' . (int)$links['trip_id'] . ':needEmail';
        if (!empty($res['waitEmail'])) { if (!Db::one('SELECT id FROM tasks WHERE dedupe_key=? AND completed_at IS NULL', [$nk])) { Db::exec('DELETE FROM tasks WHERE dedupe_key=? AND completed_at IS NOT NULL', [$nk]);
                $fold = self::tripFolder((array)Db::one('SELECT tags_json FROM trips WHERE id=?', [(int)$links['trip_id']]));
                Db::exec("INSERT INTO tasks (title, description, due_date, priority, status, assigned_to, trip_id, contact_id, booking_id, source, dedupe_key, created_by, created_at, updated_at, version) VALUES (?,?,?,'high','todo',?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
                    ['Add the client\'s email to send the ' . ($fold ?: 'automation') . ' emails', $res['waitEmail'] . ' email' . ($res['waitEmail'] === 1 ? ' is' : 's are') . ' saved as drafts until the client\'s email is added to the contact. Once it is, they are scheduled and this task closes.', gmdate('Y-m-d'), $assignee, $links['trip_id'], $links['contact_id'], $links['booking_id'], 'Automation', $nk, $by]); } }
        elseif ($to) Db::exec("UPDATE tasks SET status='completed', completed_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE dedupe_key=? AND completed_at IS NULL", [$nk]);
        return $res;
    }
    /** Hannah V gets an email when a Welcome Package or Thank you card task is created for her. Test trips ("TEST" anywhere in the name) only get a draft, never sent.
     *  The Welcome Package notice carries the agency statement and guest information form once they are saved on the trip (see attachImport). */
    public static function notice(array $p, array $links, int $by): int {
        $to = (string)($p['notify'] ?? ''); if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !Db::hasColumn('emails', 'plan_key')) return 0;
        $key = mb_substr('note:t' . $links['trip_id'] . ':' . $p['key'], 0, 190); if (Db::one('SELECT id FROM emails WHERE plan_key=?', [$key])) return 0;
        $trip = Db::one('SELECT name FROM trips WHERE id=?', [$links['trip_id']]); $test = $trip && \LTI\Controllers\MaintenanceController::isTestName((string)$trip['name']); // 1.11.57: "TEST" anywhere ("QA TEST Trip"), like Remove test data
        /* 1.11.61a: the preview can still hold unfilled placeholders such as "(Ship)" or "(Mailing Address)";
           a staff notice must not show them as if they were content. */
        $prev = trim((string)preg_replace('/\s*\((?:[A-Z][A-Za-z ]{1,40})\)/u', '', (string)($p['preview'] ?? '')));
        $body = 'Hi ' . preg_replace('/\s.*$/', '', (string)($p['assigneeName'] ?? 'Hannah')) . ",\n\nA new task is waiting for you in LTI.\n\n• Task: " . $p['subject'] . "\n• Trip: " . ($trip['name'] ?? '') . "\n• Due: " . ($p['dateText'] ?? substr((string)$p['at'], 0, 10))
            . ($prev !== '' ? "\n\n" . $prev : '') . "\n\nThank you,\nLTI Advisor";
        $at = gmdate('Y-m-d H:i:s', time() + 900); // 15 minutes: time for the import screen to save the statement PDFs on the trip
        $eid = Db::insert("INSERT INTO emails (direction, status, to_addr, subject, body, trip_id, booking_id, created_by, created_at, updated_at, version, scheduled_at, plan_key) VALUES ('outbound',?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,?,?)",
            [$test ? 'draft' : 'queued', $to, mb_substr('New task: ' . $p['subject'], 0, 255), $body, $links['trip_id'], $links['booking_id'], $by, $at, $key]);
        /* 1.11.61a: the staff notice carries the agency statement and the guest information form again, as the old Welcome
           Package notice did. Both stay off client email (see Attachments::NOT_FOR_CLIENT_SQL); staff notices are exempt from
           the client strip, so these survive dropNotAllowed/cleanupNotAllowed. */
        if (Attachments::enabled()) { $tid0 = (int)$links['trip_id'];
            $ag = Db::one("SELECT id FROM documents WHERE trip_id=? AND deleted_at IS NULL AND (title LIKE 'Viking agency statement%' OR LOWER(original_name) LIKE '%agency%statement%' OR LOWER(original_name) LIKE 'travel\\_agent%') ORDER BY id DESC LIMIT 1", [$tid0]);
            $gf = Db::one("SELECT id FROM documents WHERE trip_id=? AND deleted_at IS NULL AND (category='guest_form' OR title LIKE 'Viking guest information form%') ORDER BY id DESC LIMIT 1", [$tid0]);
            foreach ([$ag, $gf] as $sd) if ($sd) Db::exec('INSERT IGNORE INTO email_attachments (email_id, document_id, created_at) VALUES (?,?,UTC_TIMESTAMP())', [(int)$eid, (int)$sd['id']]); }
        if (!$test) Jobs::enqueue('email.send', ['emailId' => $eid], $at, 'email:' . $eid, 3);
        return 1;
    }
    /** A plan email that needed review was queued or sent: tick off its "Review and send" task automatically. */
    public static function completeReview(int $emailId): void {
        if (!Db::hasColumn('emails', 'plan_key')) return; $e = Db::one('SELECT plan_key FROM emails WHERE id=?', [$emailId]); if (!$e || !$e['plan_key']) return;
        Db::exec("UPDATE tasks SET status='completed', completed_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP(), version=version+1 WHERE dedupe_key=? AND status NOT IN ('completed','archived')", [mb_substr($e['plan_key'] . ':review', 0, 190)]);
    }
    /** The cruise folder a trip belongs to, from its tags (RIVERS / OCEANS / EXPEDITIONS), or '' if none. */
    public static function tripFolder(array $trip): string {
        foreach (json_decode((string)($trip['tags_json'] ?? '[]'), true) ?: [] as $tg) { $k = strtoupper(trim((string)$tg)); if (in_array($k, self::FOLDERS, true)) return $k; }
        return '';
    }
    /** 1.11.33: automation steps (r<template>:<step>) that are never sent. */
    /** 1.11.55: the steps turned off for every booking, with the email set and step name, for Automations › Turned off for every booking. */
    public static function offList(): array { $out = [];
        foreach (self::offKeys() as $k) { if (strpos($k, 'sop:') === 0) { foreach (VikingSop::steps() as $st) if ($st[0] === $k) $out[] = ['key' => $k, 'name' => $st[1], 'folder' => 'VIKING', 'exists' => true]; continue; } /* 1.11.61 */
            if (!preg_match('/^r(\d+):([\w-]+)$/', $k, $m)) continue;
            $t = Db::one("SELECT title, body_json FROM content_templates WHERE id=?", [(int)$m[1]]); $b = $t ? (json_decode((string)$t['body_json'], true) ?: []) : [];
            $name = $m[2] === 'insR' ? 'Travel insurance reminder' : ($m[2] === 'insF' ? 'Travel Insurance – Final Reminder' : ($t ? preg_replace('/\s+/', ' ', (string)$t['title']) : 'Step ' . $k));
            $out[] = ['key' => $k, 'name' => $name, 'folder' => $t ? self::folderKey((string)($b['folder'] ?? '')) : '', 'exists' => (bool)$t]; }
        usort($out, function ($a, $b) { return [$a['folder'], $a['name']] <=> [$b['folder'], $b['name']]; }); return $out; }
    public static function offKeys(): array { $r = Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='schedule_off'"); $a = $r ? json_decode((string)$r['v'], true) : [];
        return array_values(array_filter(array_map('strval', is_array($a) ? $a : []))); }
    /** 1.11.33: To for a trip's client emails: the primary traveller first, then (when $all) every other traveller on the trip with an email. */
    public static function recipients(int $tripId, ?string $primary, bool $all = true): ?string { $list = [];
        if ($primary && filter_var($primary, FILTER_VALIDATE_EMAIL)) $list[] = mb_strtolower($primary);
        if ($all && $tripId) foreach (Db::all("SELECT c.email FROM trip_travelers tt JOIN contacts c ON c.id=tt.contact_id AND c.deleted_at IS NULL WHERE tt.trip_id=? AND c.email IS NOT NULL AND c.email<>'' ORDER BY (tt.permission='primary') DESC, c.id LIMIT 8", [$tripId]) as $r)
            if (filter_var((string)$r['email'], FILTER_VALIDATE_EMAIL) && !in_array(mb_strtolower((string)$r['email']), $list, true)) $list[] = mb_strtolower((string)$r['email']);
        return $list ? implode(', ', $list) : null; }
    /** 1.11.33: stop unsent automation emails (and their open tasks). Returns how many emails were stopped. */
    public static function stopWhere(string $where, array $params, string $why): int { if (!Db::hasColumn('emails', 'plan_key')) return 0; $n = 0;
        foreach (Db::all("SELECT e.id, e.plan_key FROM emails e WHERE e.direction='outbound' AND e.status IN ('draft','queued','failed') AND $where", $params) as $r) { $id = (int)$r['id'];
            $n += Db::exec("UPDATE emails SET status='cancelled', error=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=? AND status IN ('draft','queued','failed')", [mb_substr('Stopped: ' . $why, 0, 255), $id]);
            Db::exec("UPDATE scheduled_jobs SET status='cancelled', updated_at=UTC_TIMESTAMP() WHERE dedupe_key=? AND status='pending'", ['email:' . $id]);
            if ($r['plan_key']) Db::exec("UPDATE tasks SET status='archived', archived_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE dedupe_key IN (?, ?) AND completed_at IS NULL", [mb_substr($r['plan_key'] . ':review', 0, 190), mb_substr($r['plan_key'] . ':pick', 0, 190)]); }
        return $n; }
    /** 1.11.41: a trip that is archived (removed) or cancelled keeps no automation: every unsent automation email on it is stopped
     *  (scheduled plan emails, emails from workflows, staff notices) and their open tasks are closed. Sent emails stay in the history.
     *  Restoring the trip does not restart anything: press Schedule on the trip to start again. Returns how many emails were stopped. */
    public static function stopTrip(int $tripId, string $why): int { if (!$tripId) return 0; $n = 0;
        $hasPlan = Db::hasColumn('emails', 'plan_key'); $hasWf = Db::hasColumn('emails', 'workflow_execution_id');
        $auto = array_filter([$hasPlan ? 'e.plan_key IS NOT NULL' : '', $hasWf ? 'e.workflow_execution_id IS NOT NULL' : '']);
        if (!$auto) return 0;
        foreach (Db::all("SELECT e.id FROM emails e WHERE e.trip_id=? AND e.direction='outbound' AND e.status IN ('draft','queued','failed') AND (" . implode(' OR ', $auto) . ')', [$tripId]) as $r) { $id = (int)$r['id'];
            $n += Db::exec("UPDATE emails SET status='cancelled', error=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=? AND status IN ('draft','queued','failed')", [mb_substr('Stopped: ' . $why, 0, 255), $id]);
            Db::exec("UPDATE scheduled_jobs SET status='cancelled', updated_at=UTC_TIMESTAMP() WHERE dedupe_key LIKE ? AND status='pending'", ['email:' . $id . '%']); }
        Db::exec("UPDATE tasks SET status='archived', archived_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE trip_id=? AND completed_at IS NULL AND archived_at IS NULL AND (source IN ('workflow','Automation check') OR dedupe_key LIKE ? OR dedupe_key LIKE ? OR dedupe_key LIKE 'email:%:review')", [$tripId, 'plan:t' . $tripId . ':%', 'note:t' . $tripId . ':%']);
        // workflow runs still waiting on this trip are skipped, and their follow-ups cancelled
        try { if (Db::hasTable('workflow_executions')) Db::exec("UPDATE workflow_executions SET status='skipped' WHERE entity_type='trip' AND entity_id=? AND status='pending'", [$tripId]);
            if (Db::hasTable('scheduled_followups')) Db::exec("UPDATE scheduled_followups SET status='cancelled' WHERE entity_type='trip' AND entity_id=? AND status='pending'", [$tripId]); } catch (\Throwable $e) { error_log('[LTI stopTrip] ' . $e->getMessage()); }
        return $n; }
    /** 1.11.60: reasons that skip a step by themselves once the booking changes: paid in full (balance $0) and travel protection bought. */
    /* 1.11.61a: a step the new plan skips because it is too old, already sent, or no longer applicable also cancels its stale
       unsent email. Before, only TripMate / paid-in-full did, so an older schedule's queued reminder survived a re-schedule and
       could be sent even though the plan said "Already sent" or "This date has already passed". */
    public static function isAutoSkip(string $why): bool { return (bool)preg_match('/^(Paid in full|Viking TripMate travel protection was bought|Travel protection was bought|This date has already passed|Already sent|Booked more than 13 days ago)/', $why); }
    /** Stops the unsent email of one plan step (and closes its open tasks) as "Skipped: <why>". Returns 1 when an email was stopped. */
    public static function skipKey(string $planKey, string $why): int { if (!Db::hasColumn('emails', 'plan_key')) return 0; $n = 0;
        foreach (Db::all("SELECT id FROM emails WHERE plan_key=? AND status IN ('draft','queued','failed')", [$planKey]) as $r) { $id = (int)$r['id'];
            $n += Db::exec("UPDATE emails SET status='cancelled', error=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=? AND status IN ('draft','queued','failed')", [mb_substr('Skipped: ' . $why, 0, 255), $id]);
            Db::exec("UPDATE scheduled_jobs SET status='cancelled', updated_at=UTC_TIMESTAMP() WHERE dedupe_key=? AND status='pending'", ['email:' . $id]); }
        foreach ([':task', ':review', ':pick'] as $sfx) Db::exec("UPDATE tasks SET status='archived', archived_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE dedupe_key=? AND completed_at IS NULL AND status NOT IN ('completed','archived')", [mb_substr($planKey . $sfx, 0, 190)]);
        return $n > 0 ? 1 : 0; }
    /** 1.11.60: after a payment, a booking edit (TripMate) or a statement import: the final payment reminders stop once the balance is $0, and the
     *  insurance reminders once travel protection is bought. They show as "Skipped" with the reason; nothing else on the trip changes. */
    public static function reconcile(int $tripId, ?int $by = null): int { if (!$tripId || !self::hasPlan($tripId)) return 0;
        try { $r = self::planTrip($tripId, 0, true); } catch (\Throwable $e) { return 0; } if (empty($r['ok'])) return 0; $n = 0; $why = [];
        foreach ((array)$r['plan'] as $p) if (($p['status'] ?? '') === 'skip' && self::isAutoSkip((string)($p['reason'] ?? '')) && ($k = self::skipKey('plan:t' . $tripId . ':' . $p['key'], (string)$p['reason']))) { $n += $k; $why[(string)preg_replace('/:.*$/', '', (string)$p['reason'])] = 1; }
        /* the other way round: a skipped reminder whose reason no longer holds (payment reversed, refund) is scheduled again */
        $back = false; foreach ((array)$r['plan'] as $p) if (in_array($p['status'] ?? '', ['send', 'draft'], true) && $p['type'] === 'email' && Db::one("SELECT id FROM emails WHERE plan_key=? AND status='cancelled' AND error LIKE 'Skipped: %'", ['plan:t' . $tripId . ':' . $p['key']])) $back = true;
        if ($back) { try { $rr = self::planTrip($tripId, (int)($by ?: 0), false, false, true); if (!empty($rr['result']['unskipped'])) Events::activity('trip', $tripId, 'automation.unskipped', $by, $rr['result']['unskipped'] . ' reminder(s) scheduled again: the balance is no longer $0 / travel protection changed'); } catch (\Throwable $e) { } }
        if ($n) Events::activity('trip', $tripId, 'automation.skipped', $by, $n . ' reminder' . ($n === 1 ? '' : 's') . ' skipped: ' . implode('; ', array_keys($why)));
        return $n; }
    public static function reconcileBooking(int $bookingId, ?int $by = null): int { $b = Db::one('SELECT trip_id FROM bookings WHERE id=?', [$bookingId]); return $b && $b['trip_id'] ? self::reconcile((int)$b['trip_id'], $by) : 0; }
    public static function reconcileInvoice(int $invoiceId, ?int $by = null): int { $i = Db::one('SELECT trip_id FROM invoices WHERE id=?', [$invoiceId]); return $i && $i['trip_id'] ? self::reconcile((int)$i['trip_id'], $by) : 0; }
    public static function hasPlan(int $tripId): bool {
        if (Db::hasColumn('emails', 'plan_key') && Db::one('SELECT id FROM emails WHERE plan_key LIKE ? LIMIT 1', ['plan:t' . $tripId . ':%'])) return true;
        return (bool)Db::one('SELECT id FROM tasks WHERE dedupe_key LIKE ? LIMIT 1', ['plan:t' . $tripId . ':%']);
    }
    /** Schedule a tagged trip's cruise emails with the same timing engine as the Viking statement import
     *  (days before departure / after return / before the final payment, at most 4 emails a day). Safe to call again:
     *  steps are keyed per trip, so nothing is queued twice. */
    /** 1.11.30: one schedule per trip. Removes the trip's UNSENT leftovers: emails made by the converted Tern workflows (or from a Tern-converted
     *  template outside the plan), rows from an older version of the plan, and the open tasks those created. Sent emails are never touched;
     *  removed emails are soft-deleted (deleted_at), so they can be restored. Returns how many emails were removed. */
    public static function cleanTrip(int $tripId, array $keep): int { $p = 'plan:t' . $tripId . ':%'; $hasT = Db::hasColumn('email_templates', 'origin');
        $rows = Db::all("SELECT e.id FROM emails e" . ($hasT ? " LEFT JOIN email_templates et ON et.id=e.template_id" : '') . " WHERE e.trip_id=? AND e.direction='outbound' AND e.status IN ('draft','queued','failed') AND e.deleted_at IS NULL
            AND (e.workflow_execution_id IS NOT NULL OR (e.plan_key LIKE ? AND e.plan_key NOT IN ('" . implode("','", array_map(function ($k) { return str_replace("'", '', $k); }, $keep ?: ['-'])) . "'))" . ($hasT ? " OR (e.plan_key IS NULL AND et.origin='tern')" : '') . ")", [$tripId, $p]);
        foreach ($rows as $r) { $id = (int)$r['id'];
            Db::exec("UPDATE emails SET status='cancelled', deleted_at=UTC_TIMESTAMP(), error='Replaced by the trip''s email schedule', updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?", [$id]);
            Db::exec("UPDATE scheduled_jobs SET status='cancelled', updated_at=UTC_TIMESTAMP() WHERE dedupe_key LIKE ? AND status='pending'", ['email:' . $id . '%']);
            Db::exec("UPDATE tasks SET status='archived', archived_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE dedupe_key=? AND completed_at IS NULL", ['email:' . $id . ':review']); }
        // open tasks made by the old workflows on this trip, and review tasks of plan rows that no longer exist
        Db::exec("UPDATE tasks SET status='archived', archived_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE trip_id=? AND completed_at IS NULL AND archived_at IS NULL AND source='workflow'", [$tripId]);
        foreach (Db::all("SELECT id, dedupe_key FROM tasks WHERE trip_id=? AND completed_at IS NULL AND archived_at IS NULL AND dedupe_key LIKE ?", [$tripId, $p . ':review']) as $t)
            if (!in_array(substr((string)$t['dedupe_key'], 0, -7), $keep, true)) Db::exec("UPDATE tasks SET status='archived', archived_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP() WHERE id=?", [(int)$t['id']]);
        return count($rows); }
    /** 1.11.30: after the upgrade, rebuild every statement trip's schedule once (a few trips per scheduler tick), so the leftovers go without anyone pressing Schedule. */
    public static function regenerateOnce(): void { if (Db::one("SELECT 1 FROM app_settings WHERE setting_key='regen_1130_done'")) return;
        // 1.11.42: an automation never starts without the owner's OK, so the one-time rebuild is switched off (marked done, nothing planned)
        Db::exec("INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('regen_1130_done', '1', UTC_TIMESTAMP())"); return;
        $by = (int)(Db::one("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code='owner' AND u.is_active=1 ORDER BY u.id LIMIT 1")['id'] ?? 0); if (!$by) return;
        $last = (int)(Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='regen_1130_last'")['v'] ?? 0); $n = 0;
        foreach (Db::all("SELECT DISTINCT t.id FROM trips t JOIN bookings b ON b.trip_id=t.id WHERE t.id>? AND t.deleted_at IS NULL AND t.status NOT IN ('Cancelled','Archived') AND (b.source_key LIKE 'viking:%' OR b.details_json LIKE '%\"bookingNumber\"%' OR EXISTS (SELECT 1 FROM emails e WHERE e.trip_id=t.id AND e.plan_key IS NOT NULL)) ORDER BY t.id LIMIT 5", [$last]) as $t) {
            try { self::planTrip((int)$t['id'], $by); } catch (\Throwable $e) { error_log('[LTI] regenerate trip ' . $t['id'] . ': ' . $e->getMessage()); }
            $last = (int)$t['id']; $n++; }
        Db::exec("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('regen_1130_last', ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=UTC_TIMESTAMP()", [(string)$last]);
        if ($n < 5) Db::exec("INSERT IGNORE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('regen_1130_done', '1', UTC_TIMESTAMP())"); }
    /** 1.11.45: drafts that were waiting only for an email address. When a traveller's contact gets an email, the trips they travel on whose
     *  automation was already started (someone said Yes) are re-applied: the drafts get the recipients and become scheduled emails. Nothing new
     *  starts here: a trip without an automation stays without one. Returns the number of trips refreshed. */
    public static function refillRecipients(int $contactId, int $by): int { $n = 0;
        foreach (Db::all("SELECT DISTINCT t.id FROM trips t LEFT JOIN trip_travelers tt ON tt.trip_id=t.id WHERE (tt.contact_id=? OR t.primary_contact_id=?) AND t.deleted_at IS NULL AND t.status NOT IN ('Archived','Cancelled')", [$contactId, $contactId]) as $t)
            if (self::waitingForRecipients((int)$t['id'])) { $r = self::planTrip((int)$t['id'], $by); if (!empty($r['ok'])) $n++; }
        return $n; }
    public static function waitingForRecipients(int $tripId): int { if (!Db::hasColumn('emails', 'plan_key')) return 0;
        return (int)(Db::one("SELECT COUNT(*) n FROM emails WHERE trip_id=? AND deleted_at IS NULL AND status='draft' AND plan_key IS NOT NULL AND (to_addr IS NULL OR to_addr='')", [$tripId])['n'] ?? 0); }
    /** 1.11.49: an automation email not edited by a person is shown, resent and sent with its text built again from the template and the
     *  booking as they are now (so fixes such as the ship dates reach emails scheduled before). Edited emails are left as they are. */
    private static $dryPlans = [];
    public static function freshContent(array $e): ?array {
        if (empty($e['plan_key']) || empty($e['trip_id']) || !preg_match('/^plan:t(\d+):(.+)$/', (string)$e['plan_key'], $m)) return null;
        if (!in_array($e['status'], ['draft', 'queued', 'failed', 'cancelled'], true)) return null;
        if (Db::one("SELECT 1 FROM audit_log WHERE entity_type='email' AND entity_id=? AND action='email.edited' LIMIT 1", [(string)$e['id']])) return null;
        $tid = (int)$m[1]; if (!array_key_exists($tid, self::$dryPlans)) { try { $r = self::planTrip($tid, 0, true); self::$dryPlans[$tid] = !empty($r['ok']) ? $r['plan'] : null; } catch (\Throwable $x) { self::$dryPlans[$tid] = null; } }
        foreach ((array)self::$dryPlans[$tid] as $p) if (($p['key'] ?? '') === $m[2] && ($p['type'] ?? '') === 'email' && trim((string)($p['body'] ?? '')) !== '') return ['subject' => mb_substr((string)$p['subject'], 0, 255), 'body' => \LTI\Controllers\NextVoyageController::fill($tid, (string)$p['body'])]; /* 1.11.53: with the picked Next Voyage ideas, never the placeholder again */
        return null; }
    public static function planTrip(int $tripId, int $by, bool $dry = false, bool $restart = false, bool $unskip = false): array { // $dry (1.11.49): build the plan only, nothing saved
        $t = Db::one('SELECT * FROM trips WHERE id=? AND deleted_at IS NULL', [$tripId]); if (!$t) return ['ok' => false, 'reason' => 'Trip not found'];
        /* 1.11.54: a trip entered by hand without dates uses its bookings' dates (otherwise every dated email was skipped) */
        if (empty($t['start_date']) || empty($t['end_date'])) { $bd = Db::one("SELECT MIN(travel_date) s, MAX(COALESCE(end_date, travel_date)) e FROM bookings WHERE trip_id=? AND status<>'cancelled'", [$tripId]);
            if ($bd) { if (empty($t['start_date']) && $bd['s']) $t['start_date'] = $bd['s']; if (empty($t['end_date']) && $bd['e']) $t['end_date'] = $bd['e']; } }
        $folder = self::tripFolder($t); if ($folder === '') return ['ok' => false, 'reason' => 'Choose the automation emails first: Rivers, Oceans or Expeditions (trip › Automation, or the RIVERS / OCEANS / EXPEDITIONS tag)'];
        if (!$dry && in_array($t['status'], ['Cancelled', 'Archived'], true)) return ['ok' => false, 'reason' => 'The trip is ' . strtolower($t['status'])];
        // 1.11.61: Viking trips use the Viking SOP set (VikingSop), not the Tern templates of the folder
        $cid = $t['primary_contact_id'] ? (int)$t['primary_contact_id'] : null;
        $c = $cid ? Db::one('SELECT email FROM contacts WHERE id=? AND deleted_at IS NULL', [$cid]) : null; $to0 = $c && filter_var((string)$c['email'], FILTER_VALIDATE_EMAIL) ? (string)$c['email'] : null;
        $b = Db::one("SELECT * FROM bookings WHERE trip_id=? AND status<>'cancelled' ORDER BY (booking_type='cruise') DESC, id DESC LIMIT 1", [$tripId]);
        $fp = null; if ($b) { $d = json_decode((string)($b['details_json'] ?? ''), true) ?: []; $fp = $d['finalPaymentDate'] ?? null; }
        if (!$fp) { $r = Db::one("SELECT MAX(due_date) d FROM payment_schedules WHERE trip_id=? AND status IN ('scheduled','partially_paid')", [$tripId]); $fp = $r['d'] ?? null; }
        $vars = Template::context($cid, $tripId, $b ? (int)$b['id'] : null, null); if ($b) $vars = $vars + Template::bookingVars($b);
        $dj = $b ? (json_decode((string)($b['details_json'] ?? ''), true) ?: []) : []; $to = self::recipients($tripId, $to0, ($dj['emailAll'] ?? true) !== false); $adv = ScheduleRules::advisor([$dj['advisorId'] ?? null, $b['agent_id'] ?? null, $t['owner_id'] ?? null]); // the trip's advisor (from the statement), the booking's advisor, the trip owner; no one else — a missing phone is flagged
        $names = array_map(function ($r) { return trim($r['first_name'] . ' ' . $r['last_name']); }, Db::all('SELECT c.first_name, c.last_name FROM trip_travelers tt JOIN contacts c ON c.id=tt.contact_id AND c.deleted_at IS NULL WHERE tt.trip_id=? ORDER BY (tt.permission=\'primary\') DESC, c.id LIMIT 6', [$tripId]));
        /* 1.11.58: every traveller is greeted ("Dear Test Anna and Test Maria,"), as every traveller gets the email */
        $firsts = array_column(Db::all('SELECT c.first_name FROM trip_travelers tt JOIN contacts c ON c.id=tt.contact_id AND c.deleted_at IS NULL WHERE tt.trip_id=? ORDER BY (tt.permission=\'primary\') DESC, c.id LIMIT 8', [$tripId]), 'first_name');
        $greet = ScheduleRules::greet($firsts); if ($greet !== '' && count($firsts) > 1) $vars['contact.first_name'] = $greet;
        $data = ScheduleRules::data(['first' => (string)($vars['contact.first_name'] ?? ''), 'guests' => implode(' & ', $names), 'cruise' => (string)($dj['cruiseName'] ?? ($vars['booking.cruise_name'] ?? $t['name'])), 'ship' => (string)($dj['ship'] ?? ''), 'start' => $t['start_date'], 'end' => $dj['disembarkDate'] ?? $t['end_date'],
            'category' => $dj['category'] ?? null, 'cabin' => $dj['stateroom'] ?? '', 'confirmation' => $b['confirmation_number'] ?? '', 'balance' => $dj['balance'] ?? null, 'currency' => $b['currency'] ?? 'USD', 'embarkPort' => $dj['embarkPort'] ?? '', 'disembarkPort' => $dj['disembarkPort'] ?? '',
            'embarkDate' => $dj['embarkDate'] ?? $t['start_date'], 'disembarkDate' => $dj['disembarkDate'] ?? null, 'tripEnd' => $t['end_date'], 'embarkTime' => $dj['embarkTime'] ?? '', 'itinerary' => [], 'addOns' => $dj['addOns'] ?? [], 'advisor' => $adv, 'agency' => (string)($vars['agency.name'] ?? 'Luxury Travel Institute'),
            'total' => $dj['total'] ?? null, 'paid' => $dj['paid'] ?? null, 'tripMate' => $dj['tripMate'] ?? null, 'achPct' => $dj['achPct'] ?? null, 'achTaken' => !empty($dj['achTaken']), 'sbc' => $dj['sbc'] ?? null]);
        $bd = $dj['bookingDate'] ?? null; $booked = ($bd && $bd <= gmdate('Y-m-d') && $bd >= gmdate('Y-m-d', strtotime('-13 days'))) ? $bd : gmdate('Y-m-d');
        /* 1.11.53: a trip whose booking is with another supplier gets the same emails without Viking text */
        $supName = $b && $b['supplier_id'] ? (string)(Db::one('SELECT name FROM suppliers WHERE id=?', [(int)$b['supplier_id']])['name'] ?? '') : '';
        $nonViking = $supName !== '' && !preg_match('/viking/i', $supName) && empty($dj['bookingNumber']);
        $land = $nonViking && $b && (string)$b['booking_type'] !== 'cruise' && !preg_match('/cruise|voyage|river|ocean|yacht|expedition ship/i', $supName); // 1.11.57: a safari, tour, hotel…
        /* 1.11.60: paid in full also when the payments recorded in LTI bring every booking's balance to $0 (not only when the statement says so) */
        if (empty($data['fullyPaid'])) { $bal = 0.0; $paidAny = 0.0; $nb = 0; foreach (Db::all("SELECT id FROM bookings WHERE trip_id=? AND status<>'cancelled'", [$tripId]) as $bb) { $pf = \LTI\Controllers\BookingController::paidFor((int)$bb['id']); $bal += (float)$pf['balanceDue']; $paidAny += (float)$pf['paid']; $nb++; }
            if ($nb && $paidAny > 0 && $bal <= 0.005) $data['fullyPaid'] = true; }
        if (!$nonViking) { $sopVals = VikingSop::values($tripId, $t, $b ?: null, $dj, $data, $adv, $fp, $booked, $cid, $vars);
            $plan = VikingSop::build(['start' => $t['start_date'], 'end' => $dj['disembarkDate'] ?? $t['end_date'], 'booked' => $booked, 'finalPaymentDate' => $fp, 'sentByWorkflow' => self::sentByWorkflow((int)$t['id']), /* 1.11.61c: steps turned off for this booking */ 'skipKeys' => array_values(array_filter(array_map('strval', (array)($dj['skipKeys'] ?? [])), function ($k) { return (bool)preg_match('/^(?:r\d+|sop):[\w-]+$/', $k); })), 'data' => $data, 'sop' => $sopVals]); }
        else { if (!self::templates($folder)) return ['ok' => false, 'reason' => "No automations found in the $folder folder"];
        $plan = self::build($folder, ['supplier' => $nonViking ? ScheduleRules::supplierShort($supName) : '', 'land' => $land, 'start' => $t['start_date'], 'end' => $t['end_date'], 'created' => substr((string)$t['created_at'], 0, 10), 'booked' => $booked, 'sentByWorkflow' => self::sentByWorkflow((int)$t['id']), 'finalPaymentDate' => $fp, 'manual' => empty($dj['bookingNumber']), 'perDay' => 4,
            'agencyTz' => (string)(Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='agency_timezone'")['v'] ?? 'America/New_York'), 'vars' => $vars, 'data' => $data]); }
        if (!$plan) return ['ok' => false, 'reason' => "No steps found in the $folder folder"];
        if ($dry) return ['ok' => true, 'plan' => $plan];
        $owner = (int)($adv['id'] ?: $t['owner_id'] ?: $by);
        $res = Db::tx(function () use ($plan, $tripId, $cid, $b, $to, $owner, $by, $restart, $unskip) { return self::apply($plan, ['trip_id' => $tripId, 'contact_id' => $cid, 'booking_id' => $b ? (int)$b['id'] : null, 'restart' => $restart, 'unskip' => $unskip], $to, $owner, $by); });
        Events::activity('trip', $tripId, 'automation.scheduled', $by, "$folder emails scheduled: {$res['queued']} queued, {$res['drafts']} drafts for review, {$res['tasks']} tasks");
        return ['ok' => true, 'folder' => $folder, 'to' => $to, 'result' => $res];
    }
    /** Hourly: trips tagged RIVERS / OCEANS / EXPEDITIONS without a schedule. 1.11.41: asks the owner to start it (permission first); never schedules by itself. */
    public static function scanTrips(): int { $n = 0;
        try { \LTI\Controllers\NextVoyageController::remind(); } catch (\Throwable $e) { error_log('[LTI next voyage] ' . $e->getMessage()); }
        foreach (Db::all("SELECT id, owner_id, created_by, tags_json FROM trips WHERE deleted_at IS NULL AND status NOT IN ('Cancelled','Archived','Traveled','Closed') AND (tags_json LIKE '%RIVERS%' OR tags_json LIKE '%OCEANS%' OR tags_json LIKE '%EXPEDITIONS%' OR tags_json LIKE '%rivers%' OR tags_json LIKE '%oceans%' OR tags_json LIKE '%expeditions%') ORDER BY id LIMIT 50") as $t) {
            if (self::tripFolder($t) === '' || self::hasPlan((int)$t['id'])) continue;
            // 1.11.41: an automation never starts on its own. The trip owner is asked (once) to start it: Trip › Automation › Schedule.
            $who = (int)($t['owner_id'] ?: $t['created_by'] ?: 0); $nm = Db::one('SELECT name FROM trips WHERE id=?', [(int)$t['id']]);
            if ($who) try { Events::notify($who, 'automation', 'Ready to start the ' . self::tripFolder($t) . ' automation for "' . mb_substr((string)($nm['name'] ?? 'this trip'), 0, 120) . '". Nothing is sent until you open the trip and press Schedule.', 'trip', (int)$t['id'], 'automation', 'plan-ask:' . (int)$t['id']); $n++; } catch (\Throwable $e) { error_log('[LTI plan ask] trip ' . $t['id'] . ': ' . $e->getMessage()); }
            if ($n >= 10) break; }
        return $n; }
    /** An automation email was accepted by the mail server: tick off the open tasks of the same automation step
     *  ("Review and send" and the step's own task) and tell the trip owner and the assignee. */
    public static function emailSent(int $emailId): void {
        $e = Db::one('SELECT * FROM emails WHERE id=?', [$emailId]); if (!$e) return;
        $key = Db::hasColumn('emails', 'plan_key') ? (string)($e['plan_key'] ?? '') : ''; $auto = $key !== '' || !empty($e['workflow_execution_id']); if (!$auto) return;
        $done = 0; $tid = $e['trip_id'] ? (int)$e['trip_id'] : null;
        if ($key !== '' && preg_match('/^(plan:t\d+:r\d+):/', $key, $m)) {
            foreach (Db::all("SELECT id, assigned_to FROM tasks WHERE dedupe_key LIKE ? AND status NOT IN ('completed','archived')", [$m[1] . ':%']) as $k) {
                $done += Db::exec("UPDATE tasks SET status='completed', completed_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=? AND status NOT IN ('completed','archived')", [$k['id']]); }
        }
        if (!empty($e['workflow_execution_id']) && Db::hasColumn('tasks', 'workflow_execution_id')) $done += Db::exec("UPDATE tasks SET status='completed', completed_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP(), version=version+1 WHERE workflow_execution_id=? AND status NOT IN ('completed','archived')", [$e['workflow_execution_id']]);
        $users = [];
        if ($tid && ($t = Db::one('SELECT owner_id, name FROM trips WHERE id=?', [$tid])) && $t['owner_id']) $users[(int)$t['owner_id']] = 1;
        if ($e['created_by']) $users[(int)$e['created_by']] = 1;
        $msg = 'Automation email sent to ' . ($e['to_addr'] ?: 'the client') . ': ' . mb_substr((string)$e['subject'], 0, 120) . ($done ? ' · ' . $done . ' task' . ($done === 1 ? '' : 's') . ' checked off' : '');
        foreach (array_keys($users) as $uid) Events::notify($uid, 'automation', $msg, $tid ? 'trip' : 'email', $tid ?: $emailId, 'automation', 'email-sent:' . $emailId . ':' . $uid);
        if ($tid) Events::activity('trip', $tid, 'email.sent', null, mb_substr('Sent: ' . (string)$e['subject'] . ' → ' . (string)$e['to_addr'], 0, 250));
    }
}
