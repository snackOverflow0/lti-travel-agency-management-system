<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Db, FinAudit, Http, HttpError, Money, Validate};

/** Commission accounting laid out like Tern's Back office › Commission:
 *  Statements (money in from suppliers, line by line) · Unclaimed (statement lines not yet tied to a booking) ·
 *  Payouts (what each advisor is owed: their commission share plus adjustments) · Ready to pay · Payout statements. */
final class AccountingController {
    const KINDS = ['bonus', 'commission', 'credit', 'fee', 'group', 'override', 'recall', 'tax', 'tc_credit', 'coop', 'other'];
    private static function on(): void { if (!Db::hasTable('commission_statements')) throw new HttpError(409, 'Run Settings › System check › Apply database updates (025) first'); }
    private static function m($v): string { return number_format((float)$v, 2, '.', ''); }
    private static function users(): array { $o = []; foreach (Db::all('SELECT id, full_name FROM users') as $r) $o[(int)$r['id']] = $r['full_name']; return $o; }

    /* ---------------- Statements ---------------- */
    private static function stOut(array $r): array {
        $sum = Db::one("SELECT COUNT(*) n, COALESCE(SUM(amount),0) total, COALESCE(SUM(CASE WHEN status='claimed' THEN amount ELSE 0 END),0) claimed, SUM(status='claimed') nclaimed FROM commission_statement_lines WHERE statement_id=?", [(int)$r['id']]);
        return ['id' => (int)$r['id'], 'name' => $r['name'], 'kind' => $r['kind'], 'supplierId' => $r['supplier_id'] === null ? null : (int)$r['supplier_id'], 'supplierName' => $r['supplier_name'] ?? null, 'sender' => $r['sender'],
            'method' => $r['method'], 'receivedOn' => $r['received_on'], 'amount' => self::m($r['total_amount']), 'currency' => $r['currency'], 'status' => $r['status'], 'notes' => $r['notes'],
            'documentId' => isset($r['document_id']) && $r['document_id'] !== null ? (int)$r['document_id'] : null, 'lines' => (int)$sum['n'], 'linesTotal' => self::m($sum['total']), 'claimed' => self::m($sum['claimed']), 'reconciled' => (int)$sum['n'] > 0 && (int)$sum['nclaimed'] === (int)$sum['n'] && abs((float)$sum['claimed'] - (float)$r['total_amount']) < 0.01,
            'createdAt' => $r['created_at']];
    }
    public static function statements(): array { Auth::require('finance.view'); self::on(); $w = ['1=1']; $p = [];
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $w[] = '(cs.name LIKE ? OR cs.sender LIKE ? OR s.name LIKE ?)'; $l = '%' . addcslashes($q, '%_\\') . '%'; array_push($p, $l, $l, $l); }
        if (in_array($st = (string)($_GET['status'] ?? ''), ['open', 'closed', 'approved'], true)) { $w[] = 'cs.status=?'; $p[] = $st; }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) if (($v = (string)($_GET[$k] ?? '')) !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) { $w[] = "cs.received_on $op ?"; $p[] = $v; }
        foreach (['min' => '>=', 'max' => '<='] as $k => $op) if (isset($_GET[$k]) && is_numeric($_GET[$k])) { $w[] = "cs.total_amount $op ?"; $p[] = (string)(float)$_GET[$k]; }
        $items = array_map([self::class, 'stOut'], Db::all('SELECT cs.*, s.name supplier_name FROM commission_statements cs LEFT JOIN suppliers s ON s.id=cs.supplier_id WHERE ' . implode(' AND ', $w) . ' ORDER BY COALESCE(cs.received_on, DATE(cs.created_at)) DESC, cs.id DESC LIMIT 500', $p));
        if (isset($_GET['reconciled']) && $_GET['reconciled'] !== '') { $want = $_GET['reconciled'] === '1'; $items = array_values(array_filter($items, function ($x) use ($want) { return $x['reconciled'] === $want; })); }
        return ['items' => $items];
    }
    private static function stFields(array $d, ?array $cur): array { $err = [];
        $name = Validate::str($d, 'name', 190, $cur === null) ?? ($cur['name'] ?? '');
        $kind = Validate::enum($d, 'kind', ['single', 'multiple', 'host'], $cur['kind'] ?? 'single');
        $method = array_key_exists('method', $d) ? Validate::enum($d, 'method', ['ach', 'wire', 'check', 'mobile', 'credit_card', 'cash', 'other']) : ($cur['method'] ?? null);
        $sid = array_key_exists('supplierId', $d) ? ($d['supplierId'] ? (int)$d['supplierId'] : null) : ($cur['supplier_id'] ?? null);
        if ($sid && !Db::one('SELECT id FROM suppliers WHERE id=?', [$sid])) $err['supplierId'] = 'Choose a supplier from the list';
        $amt = array_key_exists('amount', $d) ? $d['amount'] : ($cur['total_amount'] ?? 0); if (!is_numeric($amt) || (float)$amt < 0 || (float)$amt > 100000000) $err['amount'] = 'Enter the total amount received';
        if ($err) throw new HttpError(422, 'Please check the highlighted fields', $err);
        return ['name' => $name, 'kind' => $kind, 'supplier_id' => $sid, 'sender' => array_key_exists('sender', $d) ? Validate::str($d, 'sender', 190) : ($cur['sender'] ?? null), 'method' => $method,
            'received_on' => array_key_exists('receivedOn', $d) ? Validate::date($d, 'receivedOn') : ($cur['received_on'] ?? null), 'total_amount' => self::m($amt),
            'currency' => array_key_exists('currency', $d) ? Money::currency($d['currency'] ?: 'USD') : ($cur['currency'] ?? 'USD'), 'notes' => array_key_exists('notes', $d) ? Validate::str($d, 'notes', 500) : ($cur['notes'] ?? null),
            'document_id' => array_key_exists('documentId', $d) ? (!empty($d['documentId']) && Db::one('SELECT id FROM documents WHERE id=?', [(int)$d['documentId']]) ? (int)$d['documentId'] : null) : ($cur['document_id'] ?? null)];
    }
    public static function createStatement(): array { $u = Auth::require('finance.reconcile'); self::on(); $d = Http::body(); $f = self::stFields($d, null);
        $id = Db::tx(function () use ($f, $u, $d) { $cols = array_keys($f);
            $id = Db::insert('INSERT INTO commission_statements (' . implode(',', $cols) . ',status,created_by,created_at,updated_at) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ",'open',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())", array_merge(array_values($f), [(int)$u['id']]));
            foreach (array_slice(is_array($d['lines'] ?? null) ? $d['lines'] : [], 0, 500) as $l) self::addLineRow($id, is_array($l) ? $l : []);
            FinAudit::log((int)$u['id'], 'statement.created', 'commission_statement', $id, null, ['name' => $f['name'], 'amount' => $f['total_amount']]); return $id; });
        return self::statement(['id' => $id]);
    }
    private static function findSt(int $id): array { $r = Db::one('SELECT cs.*, s.name supplier_name FROM commission_statements cs LEFT JOIN suppliers s ON s.id=cs.supplier_id WHERE cs.id=?', [$id]); if (!$r) throw new HttpError(404, 'Statement not found'); return $r; }
    private static function lineOut(array $r): array {
        return ['id' => (int)$r['id'], 'statementId' => (int)$r['statement_id'], 'statementName' => $r['statement_name'] ?? null, 'receivedOn' => $r['received_on'] ?? null, 'confirmationNumber' => $r['confirmation_number'], 'clientName' => $r['client_name'],
            'bookingName' => $r['booking_name'], 'startDate' => $r['start_date'], 'amount' => self::m($r['amount']), 'status' => $r['status'],
            'bookingId' => $r['booking_id'] === null ? null : (int)$r['booking_id'], 'suggestedBookingId' => $r['suggested_booking_id'] === null ? null : (int)$r['suggested_booking_id'],
            'booking' => !empty($r['b_id']) ? ['id' => (int)$r['b_id'], 'confirmationNumber' => $r['b_conf'], 'tripName' => $r['b_trip'], 'supplierName' => $r['b_supplier'], 'agentName' => $r['b_agent'], 'startDate' => $r['b_date'], 'bookedOn' => isset($r['b_booked']) ? substr((string)$r['b_booked'], 0, 10) : null, 'commissionExpected' => self::m($r['b_comm'])] : null,
            'claimedAt' => $r['claimed_at']];
    }
    private static function lineSql(string $where): string {
        return "SELECT l.*, cs.name statement_name, cs.received_on, b.id b_id, b.confirmation_number b_conf, t.name b_trip, s.name b_supplier, a.full_name b_agent, b.travel_date b_date, b.commission_expected b_comm, b.created_at b_booked
            FROM commission_statement_lines l JOIN commission_statements cs ON cs.id=l.statement_id LEFT JOIN bookings b ON b.id=COALESCE(l.booking_id, l.suggested_booking_id) LEFT JOIN trips t ON t.id=b.trip_id
            LEFT JOIN suppliers s ON s.id=b.supplier_id LEFT JOIN users a ON a.id=COALESCE(b.agent_id, t.owner_id) WHERE $where";
    }
    public static function statement(array $pa): array { Auth::require('finance.view'); self::on(); $r = self::findSt((int)$pa['id']);
        $o = self::stOut($r); $o['items'] = array_map([self::class, 'lineOut'], Db::all(self::lineSql('l.statement_id=?') . ' ORDER BY l.id', [(int)$r['id']])); return ['statement' => $o]; }
    public static function updateStatement(array $pa): array { $u = Auth::require('finance.reconcile'); self::on(); $cur = self::findSt((int)$pa['id']); $d = Http::body(); $f = self::stFields($d, $cur);
        if (array_key_exists('status', $d)) { $st = Validate::enum($d, 'status', ['open', 'closed', 'approved']); if (!$st) throw new HttpError(422, Validate::MSG, ['status' => 'Choose open, closed or approved']); $f['status'] = $st; }
        $sets = implode(',', array_map(function ($k) { return "$k=?"; }, array_keys($f)));
        Db::exec("UPDATE commission_statements SET $sets, updated_at=UTC_TIMESTAMP() WHERE id=?", array_merge(array_values($f), [(int)$cur['id']]));
        FinAudit::log((int)$u['id'], 'statement.updated', 'commission_statement', (int)$cur['id'], ['status' => $cur['status'], 'amount' => $cur['total_amount']], ['status' => $f['status'] ?? $cur['status'], 'amount' => $f['total_amount']]);
        return self::statement($pa);
    }
    /** A booking whose confirmation number matches the line (digits compared, so "9618518" matches "#9618518"). */
    private static function suggest(?string $conf, ?string $client): ?int { $n = preg_replace('/\D/', '', (string)$conf);
        // Confirmation numbers are compared with spaces, #, -, . and / removed and letters upper-cased on BOTH sides,
        // so "QA-12345", "qa12345" and "#QA 12345" all match; a digits-only match is the fallback (as before).
        $a = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$conf));
        $clean = "UPPER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(confirmation_number,'#',''),' ',''),'-',''),'.',''),'/',''))";
        if (strlen($a) >= 4) { $b = Db::one("SELECT id FROM bookings WHERE status<>'cancelled' AND $clean=? ORDER BY id DESC LIMIT 1", [$a]); if ($b) return (int)$b['id']; }
        if (strlen($n) >= 4) { $b = Db::one("SELECT id FROM bookings WHERE status<>'cancelled' AND $clean=? ORDER BY id DESC LIMIT 1", [$n]); if ($b) return (int)$b['id']; }
        $c = trim((string)$client); if ($c !== '') { $last = preg_split('/\s+/', $c); $last = end($last);
            $rows = Db::all("SELECT DISTINCT b.id FROM bookings b JOIN trips t ON t.id=b.trip_id JOIN contacts k ON k.id=t.primary_contact_id WHERE b.status<>'cancelled' AND k.last_name=? LIMIT 2", [$last]); if (count($rows) === 1) return (int)$rows[0]['id']; }
        return null; }
    private static function addLineRow(int $sid, array $l): int {
        $amt = $l['amount'] ?? 0; if (!is_numeric($amt)) throw new HttpError(422, Validate::MSG, ['amount' => 'Enter the commission amount on this line']);
        $conf = Validate::str($l, 'confirmationNumber', 60); $client = Validate::str($l, 'clientName', 190); $sug = self::suggest($conf, $client);
        return Db::insert("INSERT INTO commission_statement_lines (statement_id, confirmation_number, client_name, booking_name, start_date, amount, suggested_booking_id, status, created_at) VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP())",
            [$sid, $conf, $client, Validate::str($l, 'bookingName', 190), Validate::date($l, 'startDate'), self::m($amt), $sug, 'unmatched']);
    }
    public static function addLine(array $pa): array { $u = Auth::require('finance.reconcile'); self::on(); $st = self::findSt((int)$pa['id']); $id = self::addLineRow((int)$st['id'], Http::body());
        FinAudit::log((int)$u['id'], 'statement.line_added', 'commission_statement', (int)$st['id'], null, ['lineId' => $id]); return self::statement($pa); }
    public static function deleteLine(array $pa): array { $u = Auth::require('finance.reconcile'); self::on(); $l = Db::one('SELECT * FROM commission_statement_lines WHERE id=?', [(int)$pa['id']]); if (!$l) throw new HttpError(404, 'Line not found');
        if ($l['status'] === 'claimed') throw new HttpError(409, 'This line is claimed. Unclaim it first.');
        Db::exec('DELETE FROM commission_statement_lines WHERE id=?', [(int)$l['id']]); return self::statement(['id' => (int)$l['statement_id']]); }
    /** The commission record for a booking, created from the booking's expected commission when none exists yet. */
    public static function ensureCommission(int $bookingId, int $actor): array {
        $c = Db::one('SELECT * FROM commissions WHERE booking_id=? FOR UPDATE', [$bookingId]); if ($c) return $c;
        $b = Db::one('SELECT b.*, t.owner_id FROM bookings b LEFT JOIN trips t ON t.id=b.trip_id WHERE b.id=?', [$bookingId]); if (!$b) throw new HttpError(404, 'Booking not found');
        $rule = Db::one('SELECT * FROM commission_rules WHERE is_active=1 AND (supplier_id=? OR supplier_id IS NULL) AND (booking_category=? OR booking_category IS NULL) ORDER BY (supplier_id IS NULL), (booking_category IS NULL), id LIMIT 1', [$b['supplier_id'], $b['booking_type']]);
        $ov = BookingController::shareOverride((string)($b['details_json'] ?? '')); // 1.11.27: a share set on the booking wins
        $share = $ov !== null ? (string)$ov : ($rule ? (string)$rule['advisor_share_pct'] : SettingsController::advisorSharePct()); /* no rule: the agency's advisor payout (50%) */ $exp = (float)$b['commission_expected']; $adv = $b['agent_id'] ?: $b['owner_id'];
        $id = Db::insert("INSERT INTO commissions (rule_id, currency, basis, rate_value, base_amount, is_override, expected, advisor_id, advisor_share_pct, advisor_amount, booking_id, received, status, created_by, created_at, updated_at, version) VALUES (?,?,?,?,?,0,?,?,?,?,?,0,'expected',?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
            [$rule ? (int)$rule['id'] : null, $b['currency'] ?: 'USD', 'flat', self::m($exp), self::m($b['amount']), self::m($exp), $adv ?: null, $share, self::m(round($exp * (float)$share / 100, 2)), $bookingId, $actor]);
        return Db::one('SELECT * FROM commissions WHERE id=?', [$id]);
    }
    /** Tie a line to a booking and record the money as received on that booking's commission. */
    public static function claim(array $pa): array { $u = Auth::require('finance.reconcile'); self::on(); $d = Http::body();
        $sid = Db::tx(function () use ($pa, $d, $u) { $l = Db::one('SELECT l.*, cs.received_on, cs.name sname FROM commission_statement_lines l JOIN commission_statements cs ON cs.id=l.statement_id WHERE l.id=? FOR UPDATE', [(int)$pa['id']]); if (!$l) throw new HttpError(404, 'Line not found');
            if ($l['status'] === 'claimed') throw new HttpError(409, 'Already claimed');
            $bid = !empty($d['bookingId']) ? (int)$d['bookingId'] : (int)($l['booking_id'] ?: $l['suggested_booking_id']); if (!$bid || !Db::one("SELECT id FROM bookings WHERE id=? AND status<>'cancelled'", [$bid])) throw new HttpError(422, Validate::MSG, ['bookingId' => 'Choose the booking this commission is for']);
            $c = self::ensureCommission($bid, (int)$u['id']); if ($c['reversed_at']) throw new HttpError(409, 'The commission on this booking is reversed');
            $rid = Db::insert("INSERT INTO commission_receipts (commission_id, amount, received_on, reference, status, recorded_by, created_at) VALUES (?,?,?,?,'recorded',?,UTC_TIMESTAMP())", [(int)$c['id'], self::m($l['amount']), $l['received_on'] ?: gmdate('Y-m-d'), mb_substr('Statement: ' . $l['sname'], 0, 100), (int)$u['id']]);
            CommissionController::refresh((int)$c['id']);
            Db::exec("UPDATE commission_statement_lines SET booking_id=?, status='claimed', receipt_id=?, claimed_by=?, claimed_at=UTC_TIMESTAMP() WHERE id=?", [$bid, $rid, (int)$u['id'], (int)$l['id']]);
            FinAudit::log((int)$u['id'], 'statement.line_claimed', 'commission', (int)$c['id'], null, ['lineId' => (int)$l['id'], 'receiptId' => $rid, 'amount' => self::m($l['amount'])]); return (int)$l['statement_id']; });
        return self::statement(['id' => $sid]);
    }
    public static function unclaim(array $pa): array { $u = Auth::require('finance.reconcile'); self::on();
        $sid = Db::tx(function () use ($pa, $u) { $l = Db::one('SELECT * FROM commission_statement_lines WHERE id=? FOR UPDATE', [(int)$pa['id']]); if (!$l) throw new HttpError(404, 'Line not found'); if ($l['status'] !== 'claimed') throw new HttpError(409, 'This line is not claimed');
            $r = $l['receipt_id'] ? Db::one('SELECT * FROM commission_receipts WHERE id=?', [(int)$l['receipt_id']]) : null;
            if ($r && $r['status'] === 'recorded') { Db::exec("UPDATE commission_receipts SET status='reversed', reversed_at=UTC_TIMESTAMP(), reversal_reason='Statement line unclaimed' WHERE id=?", [(int)$r['id']]); CommissionController::refresh((int)$r['commission_id']); }
            Db::exec("UPDATE commission_statement_lines SET status='unmatched', receipt_id=NULL, claimed_by=NULL, claimed_at=NULL WHERE id=?", [(int)$l['id']]);
            FinAudit::log((int)$u['id'], 'statement.line_unclaimed', 'commission_statement', (int)$l['statement_id'], null, ['lineId' => (int)$l['id']]); return (int)$l['statement_id']; });
        return self::statement(['id' => $sid]);
    }
    /* ---------------- Unclaimed ---------------- */
    public static function unclaimed(): array { Auth::require('finance.view'); self::on(); $w = ['1=1']; $p = [];
        $cs = (string)($_GET['claim'] ?? ''); if ($cs === 'match') $w[] = "l.status<>'claimed' AND l.suggested_booking_id IS NOT NULL"; elseif ($cs === 'unmatched') $w[] = "l.status<>'claimed' AND l.suggested_booking_id IS NULL"; elseif ($cs === 'claimed') $w[] = "l.status='claimed'"; elseif ($cs !== 'all') $w[] = "l.status<>'claimed'";
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $l = '%' . addcslashes($q, '%_\\') . '%'; $w[] = '(l.confirmation_number LIKE ? OR l.client_name LIKE ? OR l.booking_name LIKE ? OR cs.name LIKE ?)'; array_push($p, $l, $l, $l, $l); }
        $items = array_map([self::class, 'lineOut'], Db::all(self::lineSql(implode(' AND ', $w)) . ' ORDER BY cs.received_on DESC, l.id DESC LIMIT 500', $p));
        $t = Db::one("SELECT COALESCE(SUM(CASE WHEN status<>'claimed' THEN amount ELSE 0 END),0) un, COALESCE(SUM(CASE WHEN status='claimed' THEN amount ELSE 0 END),0) cl FROM commission_statement_lines");
        $at = Db::hasTable('app_settings') ? Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='acc_suggested_at'") : null;
        return ['items' => $items, 'totals' => ['unclaimed' => self::m($t['un']), 'claimed' => self::m($t['cl'])], 'suggestedAt' => $at['v'] ?? null];
    }
    /** Tern's "Refresh": recalculate suggested bookings for every line that is not claimed yet. */
    public static function refreshSuggestions(): array { Auth::require('finance.reconcile'); self::on(); $n = 0;
        foreach (Db::all("SELECT id, confirmation_number, client_name, suggested_booking_id FROM commission_statement_lines WHERE status<>'claimed'") as $l) { $sug = self::suggest($l['confirmation_number'], $l['client_name']);
            if ($sug !== ($l['suggested_booking_id'] === null ? null : (int)$l['suggested_booking_id'])) { Db::exec('UPDATE commission_statement_lines SET suggested_booking_id=? WHERE id=?', [$sug, (int)$l['id']]); } if ($sug) $n++; }
        $now = gmdate('Y-m-d H:i:s'); if (Db::hasTable('app_settings')) { if (Db::one("SELECT setting_key FROM app_settings WHERE setting_key='acc_suggested_at'")) Db::exec("UPDATE app_settings SET setting_value=?, updated_at=UTC_TIMESTAMP() WHERE setting_key='acc_suggested_at'", [$now]); else Db::exec("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('acc_suggested_at', ?, UTC_TIMESTAMP())", [$now]); }
        return ['ok' => true, 'matches' => $n, 'suggestedAt' => $now];
    }
    /* ---------------- Payouts ---------------- */
    /** One row per advisor share (from commissions) and per adjustment. ready = the agency has received the supplier money; on hold = not yet. */
    private static function payoutRows(?int $user = null): array { $names = self::users(); $rows = [];
        $p = []; $w = 'cm.advisor_id IS NOT NULL AND cm.reversed_at IS NULL AND (cm.advisor_amount + cm.advisor_adjustments) > 0'; if ($user) { $w .= ' AND cm.advisor_id=?'; $p[] = $user; }
        foreach (Db::all("SELECT cm.*, b.confirmation_number, b.travel_date, t.name trip_name, s.name supplier_name, k.first_name, k.last_name FROM commissions cm JOIN bookings b ON b.id=cm.booking_id LEFT JOIN trips t ON t.id=b.trip_id LEFT JOIN suppliers s ON s.id=b.supplier_id LEFT JOIN contacts k ON k.id=t.primary_contact_id WHERE $w ORDER BY b.travel_date DESC LIMIT 1000", $p) as $c) {
            $due = round((float)$c['advisor_amount'] + (float)$c['advisor_adjustments'], 2); $paid = round((float)$c['advisor_paid'], 2);
            // 1.11.21: as in Tern, the advisor is paid their split of what was received (received × split), never more than their full share
            $rec = (float)$c['received']; $earned = min($due, round($rec * (float)$c['advisor_share_pct'] / 100 + (float)$c['advisor_adjustments'], 2)); if ($rec <= 0) $earned = 0.0;
            $left = round($earned - $paid, 2); $done = $paid >= $due && $due > 0;
            $last = Db::one("SELECT paid_on FROM advisor_payouts WHERE commission_id=? AND status='recorded' ORDER BY paid_on DESC LIMIT 1", [(int)$c['id']]);
            $rows[] = ['key' => 'c' . $c['id'], 'source' => 'commission', 'commissionId' => (int)$c['id'], 'type' => 'commission', 'name' => $c['trip_name'] ?: ('Booking ' . $c['confirmation_number']),
                'payableToId' => (int)$c['advisor_id'], 'payableTo' => $names[(int)$c['advisor_id']] ?? '', 'supplier' => $c['supplier_name'], 'client' => trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')),
                'confirmationNumber' => $c['confirmation_number'], 'amount' => self::m($due), 'earned' => self::m($earned), 'paid' => self::m($paid), 'left' => self::m(max(0, $left)), 'agencyRetained' => self::m(max(0, $rec - max($earned, $paid))),
                'status' => $done ? 'paid' : ($left > 0 ? 'ready' : ($paid > 0 && $rec <= 0 ? 'paid' : 'on_hold')), 'dateReady' => (float)$c['received'] > 0 ? substr((string)$c['updated_at'], 0, 10) : null, 'datePaid' => $last['paid_on'] ?? null, 'currency' => $c['currency']]; }
        $p = []; $w = '1=1'; if ($user) { $w = 'payable_to=?'; $p[] = $user; }
        foreach (Db::all("SELECT * FROM payout_adjustments WHERE $w ORDER BY id DESC LIMIT 1000", $p) as $a)
            $rows[] = ['key' => 'a' . $a['id'], 'source' => 'adjustment', 'adjustmentId' => (int)$a['id'], 'type' => $a['kind'], 'name' => $a['name'], 'payableToId' => (int)$a['payable_to'], 'payableTo' => $names[(int)$a['payable_to']] ?? '',
                'supplier' => null, 'client' => null, 'confirmationNumber' => null, 'amount' => self::m($a['amount']), 'paid' => $a['status'] === 'paid' ? self::m($a['amount']) : '0.00', 'left' => $a['status'] === 'paid' ? '0.00' : self::m($a['amount']), 'agencyRetained' => '0.00',
                'status' => ($a['status'] === 'ready' && $a['ready_on'] && $a['ready_on'] > gmdate('Y-m-d')) ? 'on_hold' : $a['status'], 'dateReady' => $a['ready_on'], 'datePaid' => $a['paid_on'], 'note' => $a['note'], 'currency' => $a['currency']];
        return $rows;
    }
    public static function payouts(): array { $u = Auth::require('finance.view'); self::on(); $mine = Auth::can('finance.reconcile') ? null : (int)$u['id'];
        $rows = self::payoutRows($mine ?: (!empty($_GET['payableTo']) ? (int)$_GET['payableTo'] : null));
        $st = (string)($_GET['status'] ?? ''); if (in_array($st, ['ready', 'on_hold', 'paid'], true)) $rows = array_values(array_filter($rows, function ($r) use ($st) { return $r['status'] === $st; }));
        $ty = (string)($_GET['type'] ?? ''); if (in_array($ty, self::KINDS, true)) $rows = array_values(array_filter($rows, function ($r) use ($ty) { return $r['type'] === $ty; }));
        if (($q = mb_strtolower(trim((string)($_GET['q'] ?? '')))) !== '') $rows = array_values(array_filter($rows, function ($r) use ($q) { return strpos(mb_strtolower(implode(' ', [$r['name'], $r['supplier'], $r['client'], $r['confirmationNumber'], $r['payableTo']])), $q) !== false; }));
        $tp = 0.0; $tr = 0.0; foreach ($rows as $r) { $tp += (float)$r['amount']; $tr += (float)$r['agencyRetained']; }
        return ['items' => $rows, 'totals' => ['payouts' => self::m($tp), 'retained' => self::m($tr)]];
    }
    public static function addAdjustment(): array { $u = Auth::require('finance.reconcile'); self::on(); $d = Http::body(); $err = [];
        $name = Validate::str($d, 'name', 190, true); $kind = Validate::enum($d, 'type', self::KINDS, 'other'); $to = (int)($d['payableTo'] ?? 0);
        if (!$to || !Db::one('SELECT id FROM users WHERE id=?', [$to])) $err['payableTo'] = 'Choose who this is payable to';
        if (!isset($d['amount']) || !is_numeric($d['amount']) || abs((float)$d['amount']) > 10000000) $err['amount'] = 'Enter an amount (negative for a deduction)';
        if ($err) throw new HttpError(422, 'Please check the highlighted fields', $err);
        $paid = Validate::date($d, 'paidOn');
        $id = Db::insert('INSERT INTO payout_adjustments (name, kind, amount, currency, payable_to, ready_on, paid_on, note, status, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
            [$name, $kind, self::m($d['amount']), Money::currency($d['currency'] ?? 'USD'), $to, Validate::date($d, 'readyOn'), $paid, Validate::str($d, 'note', 500), $paid ? 'paid' : (!empty($d['onHold']) ? 'on_hold' : 'ready'), (int)$u['id']]);
        FinAudit::log((int)$u['id'], 'payout.adjustment_added', 'payout_adjustment', $id, null, ['amount' => self::m($d['amount']), 'payableTo' => $to]);
        return ['ok' => true, 'id' => $id];
    }
    public static function setAdjustment(array $pa): array { $u = Auth::require('finance.reconcile'); self::on(); $a = Db::one('SELECT * FROM payout_adjustments WHERE id=?', [(int)$pa['id']]); if (!$a) throw new HttpError(404, 'Adjustment not found');
        $st = Validate::enum(Http::body(), 'status', ['ready', 'on_hold']); if (!$st || $a['status'] === 'paid') throw new HttpError(422, 'Only unpaid adjustments can be put on hold or released');
        Db::exec('UPDATE payout_adjustments SET status=? WHERE id=?', [$st, (int)$a['id']]); return ['ok' => true]; }
    /* ---------------- Ready to pay ---------------- */
    public static function ready(): array { Auth::require('finance.view'); self::on(); $by = [];
        foreach (self::payoutRows(!empty($_GET['payableTo']) ? (int)$_GET['payableTo'] : null) as $r) { if ($r['status'] !== 'ready') continue; $k = $r['payableToId'];
            $by[$k] = $by[$k] ?? ['payableToId' => $k, 'payableTo' => $r['payableTo'], 'payout' => 0.0, 'retained' => 0.0, 'lines' => 0];
            $by[$k]['payout'] += (float)$r['left']; $by[$k]['retained'] += (float)$r['agencyRetained']; $by[$k]['lines']++; }
        $items = array_values(array_map(function ($x) { $x['payout'] = self::m($x['payout']); $x['retained'] = self::m($x['retained']); return $x; }, $by));
        $tp = 0; $tr = 0; foreach ($items as $x) { $tp += (float)$x['payout']; $tr += (float)$x['retained']; }
        return ['items' => $items, 'totals' => ['payouts' => self::m($tp), 'retained' => self::m($tr)]];
    }
    /** Pay everything that is ready for one advisor (or everyone): records the payouts and makes one payout statement per advisor. */
    public static function pay(): array { $u = Auth::require('finance.payout'); self::on(); $d = Http::body(); $only = !empty($d['payableTo']) ? (int)$d['payableTo'] : null; $on = Validate::date($d, 'paidOn') ?: gmdate('Y-m-d');
        $made = Db::tx(function () use ($only, $on, $u, $d) { $groups = [];
            foreach (self::payoutRows($only) as $r) if ($r['status'] === 'ready' && (float)$r['left'] != 0.0) $groups[$r['payableToId']][] = $r;
            $out = [];
            foreach ($groups as $uid => $rows) { $total = 0.0; $lines = [];
                foreach ($rows as $r) { $amt = (float)$r['left']; $total += $amt; $lines[] = ['type' => $r['type'], 'name' => $r['name'], 'confirmationNumber' => $r['confirmationNumber'], 'amount' => self::m($amt)];
                    if ($r['source'] === 'commission') { Db::insert("INSERT INTO advisor_payouts (commission_id, advisor_id, amount, paid_on, reference, status, recorded_by, created_at) VALUES (?,?,?,?,?,'recorded',?,UTC_TIMESTAMP())", [$r['commissionId'], $uid, self::m($amt), $on, Validate::str($d, 'reference', 100) ?: 'Payout statement', (int)$u['id']]); CommissionController::refresh((int)$r['commissionId']); }
                    else Db::exec("UPDATE payout_adjustments SET status='paid', paid_on=? WHERE id=?", [$on, $r['adjustmentId']]); }
                $name = 'Payout ' . date('M j, Y', strtotime($on)) . ' · ' . ($rows[0]['payableTo'] ?? '');
                $sid = Db::insert('INSERT INTO payout_statements (name, payable_to, paid_on, total, currency, lines_json, created_by, created_at) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP())', [$name, $uid, $on, self::m($total), 'USD', json_encode($lines), (int)$u['id']]);
                foreach ($rows as $r) if ($r['source'] === 'adjustment') Db::exec('UPDATE payout_adjustments SET payout_statement_id=? WHERE id=?', [$sid, $r['adjustmentId']]);
                FinAudit::log((int)$u['id'], 'payout.statement_created', 'payout_statement', $sid, null, ['payableTo' => $uid, 'total' => self::m($total), 'lines' => count($lines)]); $out[] = $sid; }
            return $out; });
        return ['ok' => true, 'statements' => $made];
    }
    public static function payoutStatements(): array { $u = Auth::require('finance.view'); self::on(); $names = self::users(); $w = ['1=1']; $p = [];
        if (!Auth::can('finance.reconcile')) { $w[] = 'payable_to=?'; $p[] = (int)$u['id']; } elseif (!empty($_GET['payableTo'])) { $w[] = 'payable_to=?'; $p[] = (int)$_GET['payableTo']; }
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $w[] = 'name LIKE ?'; $p[] = '%' . addcslashes($q, '%_\\') . '%'; }
        return ['items' => array_map(function ($r) use ($names) { return ['id' => (int)$r['id'], 'name' => $r['name'], 'payableToId' => (int)$r['payable_to'], 'payableTo' => $names[(int)$r['payable_to']] ?? '', 'paidOn' => $r['paid_on'], 'total' => self::m($r['total']), 'currency' => $r['currency'], 'lines' => json_decode((string)$r['lines_json'], true) ?: []]; },
            Db::all('SELECT * FROM payout_statements WHERE ' . implode(' AND ', $w) . ' ORDER BY paid_on DESC, id DESC LIMIT 500', $p))];
    }
    /* ---------------- Commission (top bar): the signed-in advisor's own view, like Tern's ---------------- */
    /** The bookings that count as this advisor's, as in Tern: the booking's agent (Back office › Bookings › Agent); a booking with no agent counts for the trip owner. */
    private static function mineSql(): string { return "SELECT b.id FROM bookings b JOIN trips t ON t.id=b.trip_id WHERE t.deleted_at IS NULL AND (b.agent_id=? OR (b.agent_id IS NULL AND t.owner_id=?))"; }
    /** GET /accounting/my-bookings: Supplier, Client, Start date, Conf #, Est. commission, Status (Upcoming, Overdue, Partial, Received, Canceled). */
    public static function myBookings(): array { $u = Auth::require('trips.view'); $uid = (int)$u['id']; $cm = Db::hasTable('commissions');
        $rows = Db::all("SELECT b.id, b.trip_id, b.status, b.booking_type, b.confirmation_number, b.travel_date, b.end_date, b.created_at, b.commission_expected, b.amount, b.currency, b.details_json, t.name trip_name, s.name supplier_name,
                TRIM(CONCAT_WS(' ', k.first_name, k.last_name)) client" . ($cm ? ", c.id cm_id, c.expected cm_exp, c.adjustments_total cm_adj, c.reversed_at cm_rev" : '') . "
            FROM bookings b JOIN trips t ON t.id=b.trip_id AND t.deleted_at IS NULL LEFT JOIN suppliers s ON s.id=b.supplier_id LEFT JOIN contacts k ON k.id=t.primary_contact_id" . ($cm ? ' LEFT JOIN commissions c ON c.booking_id=b.id' : '') . "
            WHERE b.agent_id=? OR (b.agent_id IS NULL AND t.owner_id=?) ORDER BY (b.travel_date IS NULL), b.travel_date, b.id LIMIT 2000", [$uid, $uid]);
        $rec = [];
        if ($cm && $rows && Db::hasTable('commission_receipts')) { $ids = implode(',', array_map(function ($r) { return (int)$r['id']; }, $rows));
            foreach (Db::all("SELECT c.booking_id, SUM(r.amount) v FROM commission_receipts r JOIN commissions c ON c.id=r.commission_id WHERE r.status='recorded' AND c.reversed_at IS NULL AND c.booking_id IN ($ids) GROUP BY c.booking_id") as $r) $rec[(int)$r['booking_id']] = (float)$r['v']; }
        $today = \LTI\Workflow::agencyToday(); $items = [];
        foreach ($rows as $r) { $id = (int)$r['id'];
            $exp = $cm && !empty($r['cm_id']) && empty($r['cm_rev']) ? round((float)$r['cm_exp'] + (float)$r['cm_adj'], 2) : round((float)$r['commission_expected'], 2);
            $got = round($rec[$id] ?? 0.0, 2); $due = BookingController::ecd($r);   // Tern: Overdue only when an expected commission date is set and has passed
            if ($r['status'] === 'cancelled' || ($cm && !empty($r['cm_rev']))) $st = 'canceled';
            elseif ($got > 0 && $got + 0.005 >= $exp) $st = 'received';
            elseif ($got > 0) $st = 'partial';
            elseif ($due && $due < $today) $st = 'overdue';
            else $st = 'upcoming';
            $items[] = ['id' => $id, 'tripId' => (int)$r['trip_id'], 'bookingName' => $r['trip_name'], 'category' => $r['booking_type'], 'supplierName' => $r['supplier_name'], 'client' => $r['client'] !== '' ? $r['client'] : null,
                'startDate' => $r['travel_date'], 'endDate' => $r['end_date'], 'confirmationNumber' => $r['confirmation_number'], 'estCommission' => self::m($exp), 'received' => self::m($got),
                'expectedOn' => $due, 'bookedOn' => BookingController::bookedOn($r), 'currency' => $r['currency'] ?: 'USD', 'status' => $st]; }
        return ['items' => $items]; }
    /** GET /accounting/my-unclaimed: commission the agency has received (statement lines) that matches one of this advisor's bookings but is not claimed yet. */
    public static function myUnclaimed(): array { $u = Auth::require('trips.view'); if (!Db::hasTable('commission_statement_lines')) return ['items' => []];
        return ['items' => array_map([self::class, 'lineOut'], Db::all(self::lineSql("l.status<>'claimed' AND l.suggested_booking_id IN (" . self::mineSql() . ")") . ' ORDER BY cs.received_on DESC, l.id DESC LIMIT 500', [(int)$u['id'], (int)$u['id']]))]; }
    /* ---------------- Per-advisor numbers for the owner's dashboard ---------------- */
    /** GET /trips/{id}/summary — the trip overview figures, worked out with the same rules as the Dashboard and the Advisors table:
     *  value and paid from the bookings (Viking statement balance when imported), commission expected and received, tasks linked to the trip, and the client. */
    /** 1.11.17: the trip's Client payments: every client payment recorded for the trip, the automatic initial payment included. */
    public static function clientPayments(array $pa): array { $u = Auth::require('finance.view'); [$w, $p] = TripController::scope($u);
        $t = Db::one("SELECT t.id FROM trips t WHERE t.id=? AND t.deleted_at IS NULL AND $w", array_merge([(int)$pa['id']], $p)); if (!$t) throw new HttpError(404, 'Trip not found');
        $bc = Db::hasColumn('payments', 'booking_id');
        $rows = Db::all('SELECT p.id, p.amount, p.currency, p.method, p.reference, p.received_on, p.notes, p.status, p.verification, i.number invoice_number' . ($bc ? ', p.booking_id, b.confirmation_number' : '') . ' FROM payments p LEFT JOIN invoices i ON i.id=p.invoice_id' . ($bc ? ' LEFT JOIN bookings b ON b.id=p.booking_id' : '') . ' WHERE p.trip_id=? AND p.is_refund=0 ORDER BY p.received_on, p.id', [(int)$t['id']]);
        return ['items' => array_map(function ($r) { return ['id' => (int)$r['id'], 'receivedOn' => $r['received_on'], 'label' => $r['notes'] ?: ($r['invoice_number'] ? 'Payment on invoice ' . $r['invoice_number'] : 'Client payment'),
            'booking' => $r['confirmation_number'] ?? null, 'bookingId' => isset($r['booking_id']) ? (int)$r['booking_id'] : null, 'invoice' => $r['invoice_number'], 'method' => $r['method'], 'reference' => $r['reference'],
            'amount' => self::m($r['amount']), 'currency' => $r['currency'], 'status' => $r['status'], 'verification' => $r['verification'], 'auto' => $r['notes'] === 'Initial payment (auto)']; }, $rows), 'summary' => self::tripSummary($pa)]; }
    public static function tripSummary(array $pa): array { $u = Auth::require('contacts.view'); [$w, $p] = TripController::scope($u);
        $t = Db::one("SELECT t.id, t.primary_contact_id, CONCAT_WS(' ', c.first_name, c.last_name) client FROM trips t LEFT JOIN contacts c ON c.id=t.primary_contact_id WHERE t.id=? AND t.deleted_at IS NULL AND $w", array_merge([(int)$pa['id']], $p));
        if (!$t) throw new HttpError(404, 'Trip not found');
        $det = Db::hasColumn('bookings', 'details_json'); $value = 0.0; $paid = 0.0; $final = null; $bk = 0; $ccy = 'USD';
        foreach (Db::all("SELECT b.id, b.amount, b.currency, b.commission_expected" . ($det ? ', b.details_json' : '') . " FROM bookings b WHERE b.trip_id=? AND b.status<>'cancelled'", [(int)$t['id']]) as $b) {
            $bk++; $value += (float)$b['amount']; $ccy = $b['currency'] ?: $ccy; $dj = $det && $b['details_json'] ? (json_decode((string)$b['details_json'], true) ?: []) : [];
            $paid += BookingController::paidFor((int)$b['id'])['paid']; // 1.11.17: statement payments or recorded client payments (the $50 initial payment)
            foreach (['finalPaymentDate', 'finalPaymentDue', 'final_payment_date'] as $k) if (!empty($dj[$k]) && (!$final || $dj[$k] < $final)) $final = (string)$dj[$k]; }
        /* 1.11.54: a trip with several bookings: client payments on trip invoices not tied to a booking are added here (one booking: already in its Paid) */
        if ($bk > 1) foreach (BookingController::tripLevelPayments((int)$t['id']) as $tp0) $paid += (float)$tp0['amount'];
        $sched = Db::hasTable('payment_schedules') ? Db::one("SELECT COALESCE(SUM(CASE WHEN status='paid' THEN amount ELSE 0 END),0) paid, COUNT(*) n FROM payment_schedules WHERE trip_id=?", [(int)$t['id']]) : null;
        if ($sched && (int)$sched['n'] > 0 && (float)$sched['paid'] > $paid) $paid = (float)$sched['paid'];
        $cm = Db::one("SELECT COALESCE(SUM(cm.expected + cm.adjustments_total),0) e FROM commissions cm JOIN bookings b ON b.id=cm.booking_id WHERE b.trip_id=? AND cm.reversed_at IS NULL", [(int)$t['id']]);
        $exp = (float)$cm['e']; if ($exp <= 0) $exp = (float)(Db::one("SELECT COALESCE(SUM(commission_expected),0) e FROM bookings WHERE trip_id=? AND status<>'cancelled'", [(int)$t['id']])['e'] ?? 0);
        $rec = (float)(Db::one("SELECT COALESCE(SUM(r.amount),0) v FROM commission_receipts r JOIN commissions cm ON cm.id=r.commission_id JOIN bookings b ON b.id=cm.booking_id WHERE b.trip_id=? AND r.status='recorded' AND cm.reversed_at IS NULL", [(int)$t['id']])['v'] ?? 0);
        $advShare = 0.0; $advNames = []; $pcts = []; $expSum = 0.0; foreach (Db::all("SELECT b.id, b.commission_expected, u.full_name FROM bookings b LEFT JOIN users u ON u.id=b.agent_id WHERE b.trip_id=? AND b.status<>'cancelled'", [(int)$t['id']]) as $ab) { // 1.11.15
            $sp = BookingController::split(['id' => (int)$ab['id'], 'commissionExpected' => (float)$ab['commission_expected']]); $advShare += $sp['advisorShareAmount']; $pcts[] = (float)$sp['advisorSharePct']; $expSum += (float)$ab['commission_expected']; if ($ab['full_name'] && !in_array($ab['full_name'], $advNames, true)) $advNames[] = $ab['full_name']; }
        $today = \LTI\Workflow::agencyToday();
        $tk = Db::one("SELECT SUM(status NOT IN ('completed','archived')) open, SUM(status NOT IN ('completed','archived') AND due_date < ?) overdue FROM tasks WHERE trip_id=?" . (Db::hasColumn('tasks', 'archived_at') ? ' AND archived_at IS NULL' : ''), [$today, (int)$t['id']]);
        return ['tripId' => (int)$t['id'], 'currency' => $ccy, 'bookings' => $bk, 'value' => self::m($value), 'paid' => self::m(min($paid, $value)), 'balance' => self::m(max(0, $value - $paid)), 'finalPaymentDate' => $final,
            'advisorShare' => self::m($advShare), 'advisorSharePct' => count(array_unique($pcts)) === 1 ? $pcts[0] : ($expSum > 0 ? round($advShare / $expSum * 100, 1) : (float)SettingsController::advisorSharePct()), 'advisors' => $advNames, // 1.11.28: the booking's own share
            'commissionExpected' => self::m($exp), 'commissionReceived' => self::m($rec), 'openTasks' => (int)($tk['open'] ?? 0), 'overdueTasks' => (int)($tk['overdue'] ?? 0),
            'client' => $t['primary_contact_id'] ? ['id' => (int)$t['primary_contact_id'], 'name' => trim((string)$t['client'])] : null]; }
    public static function advisors(): array { $u = Auth::require('staff.manage'); if (($u['role'] ?? '') !== 'owner') throw new HttpError(403, 'Only the owner can see the numbers per advisor'); $out = [];
        foreach (Db::all("SELECT u.id, u.full_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.is_staff=1 ORDER BY u.full_name") as $s) $out[(int)$s['id']] = ['id' => (int)$s['id'], 'name' => $s['full_name'], 'activeTrips' => 0, 'bookings' => 0, 'totalSold' => 0.0, 'balance' => 0.0, 'revenue' => 0.0, 'received' => 0.0, 'payout' => 0.0];
        $arch = Db::hasColumn('trips', 'archived_at') ? ' AND t.archived_at IS NULL' : '';
        foreach (Db::all("SELECT t.owner_id uid, COUNT(*) n FROM trips t WHERE t.deleted_at IS NULL$arch AND t.owner_id IS NOT NULL AND LOWER(t.status) NOT IN ('traveled','cancelled','archived') GROUP BY t.owner_id") as $r) if (isset($out[(int)$r['uid']])) $out[(int)$r['uid']]['activeTrips'] = (int)$r['n'];
        $none = ['id' => 0, 'name' => 'Not assigned', 'activeTrips' => 0, 'bookings' => 0, 'totalSold' => 0.0, 'balance' => 0.0, 'revenue' => 0.0, 'received' => 0.0, 'payout' => 0.0]; // bookings and commission tied to no listed advisor, so totals match the dashboard
        $det = Db::hasColumn('bookings', 'details_json');
        foreach (Db::all("SELECT b.id, COALESCE(b.agent_id, t.owner_id) uid, b.amount, b.commission_expected" . ($det ? ', b.details_json' : '') . " FROM bookings b JOIN trips t ON t.id=b.trip_id WHERE b.status<>'cancelled' AND t.deleted_at IS NULL") as $r) { $k = (int)$r['uid']; if (!isset($out[$k])) { $k = 0; $out[0] = $out[0] ?? $none; }
            $out[$k]['bookings']++; $out[$k]['totalSold'] += (float)$r['amount']; $out[$k]['revenue'] += (float)$r['commission_expected'];
            $out[$k]['balance'] += BookingController::paidFor((int)$r['id'])['balanceDue']; } /* 1.11.53: the same balance as the booking (statement + client payments recorded since) */
        foreach (Db::all("SELECT COALESCE(cm.advisor_id, b.agent_id, t.owner_id) uid, SUM(r.amount) rec FROM commission_receipts r JOIN commissions cm ON cm.id=r.commission_id LEFT JOIN bookings b ON b.id=cm.booking_id LEFT JOIN trips t ON t.id=b.trip_id WHERE r.status='recorded' AND cm.reversed_at IS NULL AND (t.id IS NULL OR t.deleted_at IS NULL) GROUP BY uid") as $r) { $k = isset($out[(int)$r['uid']]) ? (int)$r['uid'] : 0; if ($k === 0) $out[0] = $out[0] ?? $none; $out[$k]['received'] += (float)$r['rec']; }
        // advisor payout still owed: their share (50% unless a rule says otherwise) of the commission received, less what was already paid to them
        $sh = (float)SettingsController::advisorSharePct();
        foreach (Db::all("SELECT COALESCE(cm.advisor_id, b.agent_id, t.owner_id) uid, SUM(COALESCE(rr.rec, 0) * (CASE WHEN cm.rule_id IS NULL AND cm.is_override=0 THEN ? ELSE cm.advisor_share_pct END) / 100) owed, SUM(cm.advisor_paid) paid FROM commissions cm LEFT JOIN (SELECT commission_id, SUM(amount) rec FROM commission_receipts WHERE status='recorded' GROUP BY commission_id) rr ON rr.commission_id=cm.id LEFT JOIN bookings b ON b.id=cm.booking_id LEFT JOIN trips t ON t.id=b.trip_id WHERE cm.reversed_at IS NULL GROUP BY uid", [$sh]) as $r) {
            $k = isset($out[(int)$r['uid']]) ? (int)$r['uid'] : 0; if ($k === 0) $out[0] = $out[0] ?? $none; $out[$k]['payout'] += max(0, (float)$r['owed'] - (float)$r['paid']); }
        $items = array_values(array_map(function ($x) { foreach (['totalSold', 'balance', 'revenue', 'received', 'payout'] as $k) $x[$k] = self::m($x[$k] ?? 0); return $x; }, $out));
        $tot = ['activeTrips' => 0, 'bookings' => 0, 'totalSold' => 0.0, 'balance' => 0.0, 'revenue' => 0.0, 'received' => 0.0, 'payout' => 0.0]; foreach ($items as $x) foreach ($tot as $k => $v) $tot[$k] += (float)$x[$k];
        foreach (['totalSold', 'balance', 'revenue', 'received', 'payout'] as $k) $tot[$k] = self::m($tot[$k]);
        return ['items' => $items, 'totals' => $tot, 'advisorSharePct' => $sh];
    }
}
