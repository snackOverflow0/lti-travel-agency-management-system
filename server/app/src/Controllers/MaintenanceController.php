<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Audit, Auth, Db, Http, HttpError, AutomationSchedule};
/**
 * 1.11.47: Settings › Maintenance › Remove test data (owner only).
 * Test data = bookings whose number starts with 9999 (also VK-9999…, VOID-9999…), trips whose name starts with "TEST" or contains "Testrosa",
 * the trips of those bookings, and contacts whose name starts with "TEST" or contains "Testrosa". The trip "TEST – Empires of the
 * Mediterranean (Lane)" is never included. The list is shown first; removal takes only ids that are still on that list.
 * 1.11.57: "TEST" anywhere in a trip name, as a word and in any case ("QA TEST Trip", "TEST – Empires of the Mediterranean (Lane)"), whatever its status;
 * the Empires of the Mediterranean exception is gone (those TEST trips were showing in Upcoming departures and Sales volume).
 */
final class MaintenanceController {
    const KEEP_TRIP = '\x01none\x01'; // 1.11.57: no trip is kept by name any more
    const TEST_RX = '(^|[^[:alpha:]])test([^[:alpha:]]|$)';
    private static function owner(): array { $u = Auth::require('staff.manage'); if (($u['role'] ?? '') !== 'owner') throw new HttpError(403, 'Only an owner can remove test data'); return $u; }
    private static function ids(array $rows): array { return array_values(array_unique(array_map(function ($r) { return (int)$r['id']; }, $rows))); }
    public static function testInvoices(): array { if (!Db::hasTable('invoices')) return []; $rx = self::TEST_RX; $hasN = Db::hasColumn('invoices', 'notes'); $hasB = Db::hasColumn('invoices', 'bill_to_name');
        $w = ["LOWER(i.number) REGEXP '$rx'"]; if ($hasN) $w[] = "LOWER(COALESCE(i.notes,'')) REGEXP '$rx'"; if ($hasB) $w[] = "LOWER(COALESCE(i.bill_to_name,'')) REGEXP '$rx'";
        if (Db::hasTable('document_lines') && Db::hasColumn('document_lines', 'invoice_id')) $w[] = "EXISTS (SELECT 1 FROM document_lines dl WHERE dl.invoice_id=i.id AND LOWER(COALESCE(dl.description,'')) REGEXP '$rx')";
        if (Db::hasTable('payments')) $w[] = "EXISTS (SELECT 1 FROM payments p WHERE p.invoice_id=i.id AND (LOWER(COALESCE(p.reference,'')) REGEXP '$rx' OR LOWER(COALESCE(p.notes,'')) REGEXP '$rx'))";
        if (Db::hasColumn('invoices', 'booking_id')) $w[] = "EXISTS (SELECT 1 FROM bookings b WHERE b.id=i.booking_id AND (b.confirmation_number LIKE '9999%' OR b.confirmation_number LIKE 'TEST-%' OR b.confirmation_number LIKE '%-TEST-%'))";
        return array_map(function ($r) { return ['id' => (int)$r['id'], 'number' => $r['number'], 'status' => $r['status'], 'kind' => $r['kind'] ?? 'standard', 'total' => $r['total'], 'currency' => $r['currency'] ?? 'USD', 'billTo' => $r['bill_to_name'] ?? null, 'tripId' => $r['trip_id'] ? (int)$r['trip_id'] : null, 'suggested' => true]; },
            Db::all('SELECT i.* FROM invoices i WHERE ' . implode(' OR ', $w) . ' ORDER BY i.id LIMIT 200')); }
    /** 1.11.57: "TEST" as a word anywhere, any case ("TEST Micato", "QA TEST Trip", "Test Bailey"), or "Testrosa". Not "Testa" or "Testimonial". */
    public static function isTestName(string $n): bool { return (bool)preg_match('/(^|[^a-z])test([^a-z]|$)/i', $n) || stripos($n, 'Testrosa') !== false; }
    private static function in(array $ids): string { return $ids ? implode(',', array_map('intval', $ids)) : '0'; }
    /** Everything that counts as test data now. */
    public static function find(): array {
        $bk = Db::all("SELECT b.id, b.reference, b.confirmation_number, b.status, b.trip_id FROM bookings b LEFT JOIN trips t ON t.id=b.trip_id
            WHERE (b.confirmation_number LIKE '9999%' OR b.confirmation_number LIKE 'VOID-9999%' OR b.reference LIKE 'VK-9999%' OR b.confirmation_number LIKE 'TEST-%' OR b.confirmation_number LIKE '%-TEST-%') AND (t.id IS NULL OR t.name NOT LIKE ?)", [self::KEEP_TRIP]);
        $tids = array_filter(array_map(function ($b) { return (int)$b['trip_id']; }, $bk));
        // a trip is test data when its name says so, or when every booking on it is a 9999 test booking (a real trip with one test booking is never removed)
        $tr = Db::all("SELECT id, name, status, deleted_at FROM trips t WHERE name NOT LIKE ? AND (LOWER(name) REGEXP '" . self::TEST_RX . "' OR name LIKE '%Testrosa%' OR (id IN (" . self::in($tids) . ")
            AND NOT EXISTS (SELECT 1 FROM bookings o WHERE o.trip_id=t.id AND COALESCE(o.confirmation_number,'') NOT LIKE '9999%' AND COALESCE(o.confirmation_number,'') NOT LIKE 'VOID-9999%' AND COALESCE(o.confirmation_number,'') NOT LIKE 'TEST-%' AND COALESCE(o.confirmation_number,'') NOT LIKE '%-TEST-%' AND COALESCE(o.reference,'') NOT LIKE 'VK-9999%')))", [self::KEEP_TRIP]);
        $trIds = self::ids($tr);
        // bookings on a trip named TEST… / …Testrosa are test data too
        $named = self::ids(array_filter($tr, function ($t) { return self::isTestName((string)$t['name']); }));
        $bk2 = Db::all('SELECT id, reference, confirmation_number, status, trip_id FROM bookings WHERE trip_id IN (' . self::in($named) . ')'); $byId = []; foreach (array_merge($bk, $bk2) as $b) $byId[(int)$b['id']] = $b;
        $ct = Db::all("SELECT id, first_name, last_name, email, deleted_at FROM contacts WHERE (first_name LIKE 'TEST%' OR last_name LIKE 'TEST%' OR CONCAT(first_name,' ',COALESCE(last_name,'')) LIKE '%Testrosa%')");
        // a contact who also travels on a trip that is NOT test data is kept, so nothing outside the list changes
        $keep = []; foreach ($ct as $c) { $other = Db::one('SELECT 1 FROM trip_travelers tt JOIN trips t ON t.id=tt.trip_id WHERE tt.contact_id=? AND t.id NOT IN (' . self::in($trIds) . ') LIMIT 1', [(int)$c['id']])
            ?: Db::one('SELECT 1 FROM trips t WHERE t.primary_contact_id=? AND t.id NOT IN (' . self::in($trIds) . ') AND t.deleted_at IS NULL LIMIT 1', [(int)$c['id']]); if ($other) $keep[] = (int)$c['id']; }
        // 1.11.49: only the obvious test items are ticked for you (Testrosa, booking 99992105-style 9999… numbers); a Booked trip or a confirmed booking
        // is ticked only when it is a Testrosa / 9999… one. Everything else is listed unticked.
        // 1.11.55: also ticked: names starting with "TEST" and confirmation numbers starting with "TEST-" (and what is linked to them)
        $sug = function (string $name) { return self::isTestName($name); };
        $isTestNo = function ($no) { return (bool)preg_match('/^((VOID-)?9999|TEST-)|-TEST-/', (string)$no); };
        $sugTrips = []; foreach ($tr as $t0) { $mine0 = array_filter($byId, function ($b) use ($t0) { return (int)$b['trip_id'] === (int)$t0['id']; });
            if ($sug((string)$t0['name']) || ($mine0 && !array_filter($mine0, function ($b) use ($isTestNo) { return !$isTestNo($b['confirmation_number']); }))) $sugTrips[] = (int)$t0['id']; }
        $out = ['trips' => array_map(function ($t) use ($sug, $byId) { $mine = array_filter($byId, function ($b) use ($t) { return (int)$b['trip_id'] === (int)$t['id']; }); $only9999 = $mine && !array_filter($mine, function ($b) { return !preg_match('/^((VOID-)?9999|TEST-)|-TEST-/', (string)$b['confirmation_number']); });
                return ['id' => (int)$t['id'], 'name' => $t['name'], 'status' => $t['status'], 'deleted' => $t['deleted_at'] !== null, 'suggested' => $sug((string)$t['name']) || $only9999]; }, $tr),
            'bookings' => array_values(array_map(function ($b) use ($isTestNo, $sugTrips) { return ['id' => (int)$b['id'], 'reference' => $b['reference'], 'number' => $b['confirmation_number'], 'status' => $b['status'], 'tripId' => $b['trip_id'] ? (int)$b['trip_id'] : null, 'suggested' => $isTestNo($b['confirmation_number']) || in_array((int)$b['trip_id'], $sugTrips, true)]; }, $byId)),
            /* 1.11.58: invoices (client and commission) with TEST in the memo, bill-to name, a line or a payment reference, also with no trip (e.g. INV-2026-0001) */
            'invoices' => self::testInvoices(),
            'contacts' => array_values(array_map(function ($c) use ($keep, $sug, $sugTrips) { $n = trim($c['first_name'] . ' ' . (string)$c['last_name']); $k = in_array((int)$c['id'], $keep, true);
                /* 1.11.56: also ticked: a name starting with "Test" in any case ("Test Bailey"), and a contact whose trips are all ticked test trips ("Michael Testa") */
                $mine = array_map('intval', array_column(Db::all('SELECT tt.trip_id FROM trip_travelers tt WHERE tt.contact_id=? UNION SELECT t.id FROM trips t WHERE t.primary_contact_id=? AND t.deleted_at IS NULL', [(int)$c['id'], (int)$c['id']]), 'trip_id'));
                $onlyTest = $mine && !array_diff($mine, $sugTrips);
                return ['id' => (int)$c['id'], 'name' => $n, 'email' => $c['email'], 'keptBecause' => $k ? 'also on a trip that is not test data' : null, 'suggested' => !$k && ($sug($n) || (bool)preg_match('/^test\b/i', $n) || $onlyTest)]; }, $ct))];
        return self::possible($out, $trIds); }
    /** 1.11.59: "Possible test data", listed but never ticked for you (the owner ticks them by hand): contacts with "test" inside a word
     *  ("2Test Smith", "Testing"), bookings over $500,000 or numbered 1234567890, and trips whose bookings are all cancelled and look like that.
     *  The auto-tick rules above are unchanged ("Testa", "Testimonial" are never ticked). */
    const POSSIBLE_AMOUNT = 500000;
    public static function looksLikeTestWord(string $n): bool { return !self::isTestName($n) && (bool)preg_match('/[a-z0-9]test|test[a-z]/i', $n); } /* "2Test Smith", "Testing" (never ticked for you) */
    private static function possible(array $out, array $trIds): array {
        $haveT = array_column($out['trips'], 'id'); $haveB = array_column($out['bookings'], 'id'); $haveC = array_column($out['contacts'], 'id');
        $pb = Db::all("SELECT b.id, b.reference, b.confirmation_number, b.status, b.trip_id, b.amount FROM bookings b WHERE (b.amount > ? OR b.confirmation_number='1234567890') AND b.id NOT IN (" . self::in($haveB) . ')', [self::POSSIBLE_AMOUNT]);
        foreach ($pb as $b) $out['bookings'][] = ['id' => (int)$b['id'], 'reference' => $b['reference'], 'number' => $b['confirmation_number'], 'status' => $b['status'], 'tripId' => $b['trip_id'] ? (int)$b['trip_id'] : null, 'suggested' => false, 'possible' => true, 'why' => (string)$b['confirmation_number'] === '1234567890' ? 'booking number 1234567890' : 'amount over $' . number_format(self::POSSIBLE_AMOUNT)];
        $pbIds = array_map('intval', array_column($pb, 'id'));
        if ($pbIds) foreach (Db::all('SELECT t.id, t.name, t.status, t.deleted_at FROM trips t WHERE t.id IN (SELECT trip_id FROM bookings WHERE id IN (' . self::in($pbIds) . ')) AND t.id NOT IN (' . self::in($haveT) . ")
                AND NOT EXISTS (SELECT 1 FROM bookings o WHERE o.trip_id=t.id AND (o.status<>'cancelled' OR o.id NOT IN (" . self::in($pbIds) . ')))') as $t)
            $out['trips'][] = ['id' => (int)$t['id'], 'name' => $t['name'], 'status' => $t['status'], 'deleted' => $t['deleted_at'] !== null, 'suggested' => false, 'possible' => true, 'why' => 'only cancelled bookings that look like test data'];
        $allT = array_merge($trIds, array_map(function ($x) { return (int)$x['id']; }, array_filter($out['trips'], function ($x) { return !empty($x['possible']); })));
        foreach (Db::all("SELECT id, first_name, last_name, email FROM contacts WHERE deleted_at IS NULL AND id NOT IN (" . self::in($haveC) . ") AND LOWER(CONCAT_WS(' ', first_name, last_name)) LIKE '%test%'") as $c) { $n = trim($c['first_name'] . ' ' . (string)$c['last_name']); if (!self::looksLikeTestWord($n) && !self::isTestName($n)) continue; /* e.g. "2Test Smith": "test" after a digit */
            $other = Db::one('SELECT 1 FROM trip_travelers tt JOIN trips t ON t.id=tt.trip_id AND t.deleted_at IS NULL WHERE tt.contact_id=? AND t.id NOT IN (' . self::in($allT) . ') LIMIT 1', [(int)$c['id']]) ?: Db::one('SELECT 1 FROM trips t WHERE t.primary_contact_id=? AND t.id NOT IN (' . self::in($allT) . ') AND t.deleted_at IS NULL LIMIT 1', [(int)$c['id']]);
            $out['contacts'][] = ['id' => (int)$c['id'], 'name' => $n, 'email' => $c['email'], 'keptBecause' => $other ? 'also on a trip that is not test data' : null, 'suggested' => false, 'possible' => true, 'why' => '“test” inside a word']; }
        return $out; }
    /** POST /admin/test-data/count {trips, bookings, contacts}: what goes with the ticked items (only ids on the list count). */
    public static function count(): array { self::owner(); $d = Http::body(); $f = self::find();
        $pick = function (string $k, array $allowed) use ($d) { return array_values(array_intersect(array_map('intval', (array)($d[$k] ?? [])), $allowed)); };
        $t = self::in($pick('trips', array_column($f['trips'], 'id'))); $b = self::in($pick('bookings', array_column($f['bookings'], 'id'))); $c = self::in($pick('contacts', array_column(array_filter($f['contacts'], function ($x) { return !$x['keptBecause']; }), 'id')));
        return ['counts' => self::countsFor($t, $b, $c)]; }
    private static function countsFor(string $t, string $b, string $c): array {
        return ['emails' => (int)(Db::one("SELECT COUNT(*) n FROM emails WHERE trip_id IN ($t) OR booking_id IN ($b) OR contact_id IN ($c)")['n'] ?? 0),
            'documents' => (int)(Db::one("SELECT COUNT(*) n FROM documents WHERE trip_id IN ($t) OR booking_id IN ($b) OR contact_id IN ($c)")['n'] ?? 0),
            'tasks' => (int)(Db::one("SELECT COUNT(*) n FROM tasks WHERE trip_id IN ($t) OR booking_id IN ($b) OR contact_id IN ($c)")['n'] ?? 0),
            'payments' => Db::hasTable('payments') ? (int)(Db::one('SELECT COUNT(*) n FROM payments WHERE trip_id IN (' . $t . ') OR contact_id IN (' . $c . ')' . (Db::hasColumn('payments', 'booking_id') ? " OR booking_id IN ($b)" : ''))['n'] ?? 0) : 0]; }
    /** GET /admin/test-data: the list, with counts of what goes with it. Nothing changes. */
    public static function list(): array { self::owner(); $f = self::find(); $on = function ($x) { return !empty($x['suggested']); };
        $f['counts'] = self::countsFor(self::in(array_column(array_filter($f['trips'], $on), 'id')), self::in(array_column(array_filter($f['bookings'], $on), 'id')), self::in(array_column(array_filter($f['contacts'], $on), 'id'))); return $f; }
    private static function listAllCounts(array $f): array { $t = self::in(array_column($f['trips'], 'id')); $b = self::in(array_column($f['bookings'], 'id'));
        $c = self::in(array_column(array_filter($f['contacts'], function ($x) { return !$x['keptBecause']; }), 'id'));
        $f['counts'] = ['emails' => (int)(Db::one("SELECT COUNT(*) n FROM emails WHERE trip_id IN ($t) OR booking_id IN ($b) OR contact_id IN ($c)")['n'] ?? 0),
            'documents' => (int)(Db::one("SELECT COUNT(*) n FROM documents WHERE trip_id IN ($t) OR booking_id IN ($b) OR contact_id IN ($c)")['n'] ?? 0),
            'tasks' => (int)(Db::one("SELECT COUNT(*) n FROM tasks WHERE trip_id IN ($t) OR booking_id IN ($b) OR contact_id IN ($c)")['n'] ?? 0),
            'payments' => Db::hasTable('payments') ? (int)(Db::one('SELECT COUNT(*) n FROM payments WHERE trip_id IN (' . $t . ') OR contact_id IN (' . $c . ')' . (Db::hasColumn('payments', 'booking_id') ? " OR booking_id IN ($b)" : ''))['n'] ?? 0) : 0];
        return $f; }
    /** POST /admin/test-data/remove {confirm:"DELETE", trips:[], bookings:[], contacts:[]}: only ids that are on the list right now are removed. */
    public static function remove(): array { $u = self::owner(); $d = Http::body(); if (($d['confirm'] ?? '') !== 'DELETE') throw new HttpError(422, 'Type DELETE to confirm');
        $f = self::find(); $pick = function (string $k, array $allowed) use ($d) { $want = array_map('intval', (array)($d[$k] ?? [])); return array_values(array_intersect($want, $allowed)); };
        $T = $pick('trips', array_column($f['trips'], 'id')); $B = $pick('bookings', array_column($f['bookings'], 'id'));
        $C = $pick('contacts', array_column(array_filter($f['contacts'], function ($x) { return !$x['keptBecause']; }), 'id'));
        $V = $pick('invoices', array_column($f['invoices'] ?? [], 'id')); // 1.11.58
        if (!$T && !$B && !$C && !$V) throw new HttpError(422, 'Nothing selected from the test data list');
        foreach ($T as $tid) try { AutomationSchedule::stopTrip($tid, 'test data removed'); } catch (\Throwable $e) { }
        $t = self::in($T); $b = self::in($B); $c = self::in($C); $n = [];
        $files = [];
        $n = Db::tx(function () use ($t, $b, $c, $V, &$files) { $n = []; $has = function ($tb, $col = null) { return Db::hasTable($tb) && (!$col || Db::hasColumn($tb, $col)); };
            $del = function (string $sql, array $p = []) { return (int)Db::exec($sql, $p); };
            // emails (and their send jobs; attachments and attempts follow)
            $E = self::ids(Db::all("SELECT id FROM emails WHERE trip_id IN ($t) OR booking_id IN ($b) OR contact_id IN ($c)")); $e = self::in($E);
            if ($E && $has('scheduled_jobs')) foreach ($E as $id) $del("DELETE FROM scheduled_jobs WHERE dedupe_key=? OR dedupe_key LIKE ?", ['email:' . $id, 'email:' . $id . ':%']);
            $n['emails'] = $E ? $del("DELETE FROM emails WHERE id IN ($e)") : 0;
            // documents (files on disk removed after the transaction)
            $D = Db::all("SELECT id, stored_name FROM documents WHERE trip_id IN ($t) OR booking_id IN ($b) OR contact_id IN ($c)"); foreach ($D as $x) if (!empty($x['stored_name'])) $files[] = (string)$x['stored_name'];
            $n['documents'] = $D ? $del('DELETE FROM documents WHERE id IN (' . self::in(self::ids($D)) . ')') : 0;
            // invoices and payments
            $I = $has('invoices') ? array_values(array_unique(array_merge(self::ids(Db::all("SELECT id FROM invoices WHERE trip_id IN ($t) OR booking_id IN ($b) OR contact_id IN ($c)")), $V))) : []; $i = self::in($I);
            if ($I && $has('document_lines', 'invoice_id')) $del("DELETE FROM document_lines WHERE invoice_id IN ($i)");
            $P = $has('payments') ? self::ids(Db::all("SELECT id FROM payments WHERE trip_id IN ($t) OR contact_id IN ($c) OR invoice_id IN ($i)" . ($has('payments', 'booking_id') ? " OR booking_id IN ($b)" : ''))) : []; $p = self::in($P);
            foreach ([['payment_allocations', 'payment_id', $p], ['refunds', 'payment_id', $p], ['invoice_adjustments', 'invoice_id', $i], ['payment_schedules', 'invoice_id', $i]] as [$tb, $col, $ids]) if ($has($tb, $col)) $del("DELETE FROM $tb WHERE $col IN ($ids)");
            if ($has('payment_allocations', 'invoice_id')) $del("DELETE FROM payment_allocations WHERE invoice_id IN ($i)");
            $n['payments'] = $P ? $del("DELETE FROM payments WHERE id IN ($p)") : 0; $n['invoices'] = $I ? $del("DELETE FROM invoices WHERE id IN ($i)") : 0;
            // commissions of the bookings
            $K = $has('commissions') ? self::ids(Db::all("SELECT id FROM commissions WHERE booking_id IN ($b)")) : []; $k = self::in($K);
            foreach (['advisor_payouts', 'commission_adjustments', 'commission_receipts'] as $tb) if ($has($tb, 'commission_id')) $del("DELETE FROM $tb WHERE commission_id IN ($k)");
            if ($K) $del("DELETE FROM commissions WHERE id IN ($k)");
            /* 1.11.53: commission-invoice payments left a commission statement line on the booking: it goes too (and the statement when it is empty) */
            if ($has('commission_statement_lines', 'booking_id')) { $S = self::ids(Db::all("SELECT DISTINCT statement_id id FROM commission_statement_lines WHERE booking_id IN ($b)")); $del("DELETE FROM commission_statement_lines WHERE booking_id IN ($b)");
                if ($S && $has('commission_statements')) $del('DELETE FROM commission_statements WHERE id IN (' . self::in($S) . ') AND NOT EXISTS (SELECT 1 FROM commission_statement_lines l WHERE l.statement_id=commission_statements.id)'); }
            if ($has('supplier_payables', 'booking_id')) $del("DELETE FROM supplier_payables WHERE booking_id IN ($b)");
            // tasks, workflow runs, follow-ups
            $n['tasks'] = $del("DELETE FROM tasks WHERE trip_id IN ($t) OR booking_id IN ($b) OR contact_id IN ($c)");
            foreach (['workflow_executions', 'scheduled_followups'] as $tb) if ($has($tb, 'entity_type')) { $del("DELETE FROM $tb WHERE entity_type='trip' AND entity_id IN ($t)"); $del("DELETE FROM $tb WHERE entity_type='booking' AND entity_id IN ($b)"); $del("DELETE FROM $tb WHERE entity_type='contact' AND entity_id IN ($c)"); }
            if ($has('statement_imports', 'booking_id')) $del("DELETE FROM statement_imports WHERE booking_id IN ($b) OR trip_id IN ($t)");
            $n['bookings'] = $del("DELETE FROM bookings WHERE id IN ($b)");
            $n['trips'] = $del("DELETE FROM trips WHERE id IN ($t)");
            /* 1.11.58: nothing keyed by a removed id is left behind (it could clash with a new record that gets the same id after a database restart) */
            foreach ([['activity_events', 'entity_type', 'entity_id'], ['domain_events', 'entity_type', 'entity_id'], ['notifications', 'ref_type', 'ref_id'], ['automation_runs', 'record_type', 'record_id']] as [$tb, $ty, $col])
                if ($has($tb, $col)) foreach (['contact' => $c, 'trip' => $t, 'booking' => $b] as $kind => $ids) $del("DELETE FROM $tb WHERE $ty='$kind' AND $col IN ($ids)");
            if ($has('calendar_links', 'entity_id')) $del("DELETE FROM calendar_links WHERE entity_type='trip' AND entity_id IN ($t)");
            if ($has('contact_phones', 'contact_id')) $del("DELETE FROM contact_phones WHERE contact_id IN ($c)");
            if ($has('trip_travelers', 'contact_id')) $del("DELETE FROM trip_travelers WHERE contact_id IN ($c) OR trip_id IN ($t)");
            if ($has('contacts', 'referred_by_contact_id')) $del("UPDATE contacts SET referred_by_contact_id=NULL WHERE referred_by_contact_id IN ($c)");
            $n['contacts'] = $del("DELETE FROM contacts WHERE id IN ($c)");
            return $n; });
        // a stored file is removed only when no other document still uses it (files are shared by content)
        $gone = 0; foreach (array_unique($files) as $sn) { if (!preg_match('#^\d{4}/\d{2}/[a-f0-9]{64}(\.[a-z]{3,4})?$#', $sn) || Db::one('SELECT 1 FROM documents WHERE stored_name=? LIMIT 1', [$sn])) continue;
            $fp = DocumentController::storageDir() . '/' . $sn; if (is_file($fp) && @unlink($fp)) $gone++; }
        $n['files'] = $gone;
        Audit::log((int)$u['id'], 'maintenance.test_data_removed', 'settings', null, ['trips' => $T, 'bookings' => $B, 'contacts' => $C, 'invoices' => $V, 'removed' => $n]);
        return ['removed' => $n, 'trips' => $T, 'bookings' => $B, 'contacts' => $C]; }
}
