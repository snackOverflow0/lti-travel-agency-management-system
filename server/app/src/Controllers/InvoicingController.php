<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Db, FinAudit, FinDoc, Http, HttpError, Money, Secret, Validate, Events};

/** 1.11.20: Tern's Back office › Accounting › Invoices set-up (payment instructions, invoice numbering) and Back office › Commission invoices.
 *  Payment instructions: Bank transfer (ACH to your account) and Other (free text). Bank numbers are sealed at rest and shown masked in LTI;
 *  the full details print only on the invoice the payer receives. Numbering: prefix + starting number, the year added automatically
 *  (INV-2026-0001); it can't be changed once the first invoice is issued. Commission invoicing is a switch; once on, staff invoice a
 *  supplier for a booking's commission still owed, with the details filled in from the booking. */
final class InvoicingController {
    const K_PAY = 'invoice_payment_instructions', K_PREFIX = 'invoice_prefix', K_START = 'invoice_start', K_COMM = 'commission_invoicing';

    private static function ready(): void { if (!Db::hasColumn('invoices', 'recipient_type')) throw new HttpError(409, 'Run Back office › Settings › System check › Apply database updates (029) first'); }
    private static function get(string $k, string $def = ''): string { return SettingsController::get_($k, $def); }
    private static function set(string $k, string $v, int $uid): void { Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', [$k, $v, $uid]); }
    private static function open(?string $sealed): string { if (!$sealed) return ''; try { return Secret::open($sealed); } catch (\Throwable $x) { return ''; } }
    private static function last4(string $s): string { $d = preg_replace('/\D/', '', $s); return $d === '' ? '' : substr($d, -4); }

    /** Raw payment instructions (bank numbers opened). For the printed invoice only. */
    public static function instructions(): array { $p = json_decode(self::get(self::K_PAY, '{}'), true); $p = is_array($p) ? $p : [];
        $b = is_array($p['bank'] ?? null) ? $p['bank'] : []; $o = is_array($p['other'] ?? null) ? $p['other'] : [];
        return ['bank' => ['on' => !empty($b['on']), 'accountName' => (string)($b['accountName'] ?? ''), 'bankName' => (string)($b['bankName'] ?? ''), 'accountType' => (string)($b['accountType'] ?? ''),
                'routing' => self::open($b['routing'] ?? null), 'account' => self::open($b['account'] ?? null)],
            'other' => ['on' => !empty($o['on']), 'text' => (string)($o['text'] ?? '')]]; }
    public static function hasInstructions(): bool { $i = self::instructions(); return ($i['bank']['on'] && $i['bank']['account'] !== '') || ($i['other']['on'] && trim($i['other']['text']) !== ''); }
    private static function issuedAny(): bool { return Db::hasTable('invoices') && (bool)Db::one("SELECT id FROM invoices WHERE status<>'draft' AND number NOT LIKE 'DRAFT-%' LIMIT 1"); }
    public static function prefix(): string { return self::get(self::K_PREFIX, 'INV'); }
    public static function start(): int { return max(1, (int)self::get(self::K_START, '1')); }
    public static function numberingSet(): bool { return self::get(self::K_PREFIX, '') !== ''; }
    /** The next invoice number, from one locked counter (no duplicates, even when two people issue at once). Call inside a transaction. */
    public static function nextNumber(string $issueDate): string { $start = self::start();
        Db::exec('INSERT IGNORE INTO invoice_sequences (seq_year, next_value) VALUES (0, ?)', [$start]);
        $n = (int)Db::one('SELECT next_value FROM invoice_sequences WHERE seq_year=0 FOR UPDATE')['next_value']; if ($n < $start) $n = $start;
        Db::exec('UPDATE invoice_sequences SET next_value=? WHERE seq_year=0', [$n + 1]);
        $w = max(4, strlen(self::get(self::K_START, '0001'))); return sprintf('%s-%s-%0' . $w . 'd', self::prefix(), substr($issueDate, 0, 4), $n); }
    public static function commissionOn(): bool { return self::get(self::K_COMM, '0') === '1'; }

    public static function settings(): array { Auth::require('finance.view'); $i = self::instructions(); $locked = self::issuedAny(); $start = self::get(self::K_START, '0001');
        return ['paymentInstructions' => ['bank' => ['on' => $i['bank']['on'], 'accountName' => $i['bank']['accountName'], 'bankName' => $i['bank']['bankName'], 'accountType' => $i['bank']['accountType'],
                'routingLast4' => self::last4($i['bank']['routing']), 'accountLast4' => self::last4($i['bank']['account'])], 'other' => $i['other']],
            'hasPaymentInstructions' => self::hasInstructions(),
            'numbering' => ['set' => self::numberingSet(), 'prefix' => self::prefix(), 'start' => $start, 'locked' => $locked, 'preview' => sprintf('%s-%s-%0' . max(4, strlen($start)) . 'd', self::prefix(), gmdate('Y'), max(1, (int)$start))],
            'commissionInvoicing' => self::commissionOn(), 'canEdit' => Auth::can('staff.manage'), 'ready' => Db::hasColumn('invoices', 'recipient_type')]; }

    public static function savePaymentInstructions(): array { $u = Auth::require('staff.manage'); $d = Http::body(); $cur = json_decode(self::get(self::K_PAY, '{}'), true) ?: []; $err = [];
        $b = is_array($d['bank'] ?? null) ? $d['bank'] : []; $o = is_array($d['other'] ?? null) ? $d['other'] : []; $cb = is_array($cur['bank'] ?? null) ? $cur['bank'] : [];
        $bank = ['on' => !empty($b['on']), 'accountName' => mb_substr(trim((string)($b['accountName'] ?? ($cb['accountName'] ?? ''))), 0, 120), 'bankName' => mb_substr(trim((string)($b['bankName'] ?? ($cb['bankName'] ?? ''))), 0, 120),
            'accountType' => in_array($b['accountType'] ?? ($cb['accountType'] ?? 'checking'), ['checking', 'savings'], true) ? ($b['accountType'] ?? ($cb['accountType'] ?? 'checking')) : 'checking', 'routing' => $cb['routing'] ?? null, 'account' => $cb['account'] ?? null];
        // numbers are only replaced when new ones are typed (the form never receives the saved numbers back)
        if (isset($b['routing']) && trim((string)$b['routing']) !== '') { $r = preg_replace('/\D/', '', (string)$b['routing']); if (strlen($r) !== 9) $err['bank.routing'] = 'A US routing number has 9 digits'; else $bank['routing'] = Secret::seal($r); }
        if (isset($b['account']) && trim((string)$b['account']) !== '') { $a = preg_replace('/[\s-]/', '', (string)$b['account']); if (!preg_match('/^\d{4,17}$/', $a)) $err['bank.account'] = 'Enter 4 to 17 digits'; else $bank['account'] = Secret::seal($a); }
        if ($bank['on']) { if ($bank['accountName'] === '') $err['bank.accountName'] = 'Required'; if ($bank['bankName'] === '') $err['bank.bankName'] = 'Required'; if (empty($bank['routing']) && !isset($err['bank.routing'])) $err['bank.routing'] = 'Required'; if (empty($bank['account']) && !isset($err['bank.account'])) $err['bank.account'] = 'Required'; }
        $other = ['on' => !empty($o['on']), 'text' => mb_substr(trim((string)($o['text'] ?? '')), 0, 2000)]; if ($other['on'] && $other['text'] === '') $err['other.text'] = 'Write how clients and suppliers should pay you';
        if ($err) throw new HttpError(422, 'Please check the highlighted fields', $err);
        self::set(self::K_PAY, json_encode(['bank' => $bank, 'other' => $other]), (int)$u['id']);
        FinAudit::log((int)$u['id'], 'invoicing.payment_instructions_saved', 'settings', 0, null, ['bank' => $bank['on'], 'other' => $other['on']]);
        return self::settings(); }

    public static function saveNumbering(): array { $u = Auth::require('staff.manage'); $d = Http::body();
        if (self::issuedAny()) throw new HttpError(409, 'Invoice numbering can\'t be changed once your first invoice is issued');
        $p = strtoupper(trim((string)($d['prefix'] ?? ''))); $s = trim((string)($d['start'] ?? '')); $err = [];
        if (!preg_match('/^[A-Z0-9]{1,10}$/', $p)) $err['prefix'] = 'Use 1 to 10 letters or digits, e.g. INV';
        if (!preg_match('/^\d{1,8}$/', $s) || (int)$s < 1) $err['start'] = 'Use a number like 0001';
        if ($err) throw new HttpError(422, 'Please check the highlighted fields', $err);
        self::set(self::K_PREFIX, $p, (int)$u['id']); self::set(self::K_START, $s, (int)$u['id']); Db::exec('DELETE FROM invoice_sequences WHERE seq_year=0');
        FinAudit::log((int)$u['id'], 'invoicing.numbering_saved', 'settings', 0, null, ['prefix' => $p, 'start' => $s]); return self::settings(); }

    public static function setCommissionInvoicing(): array { $u = Auth::require('staff.manage'); self::ready(); $on = !empty(Http::body()['enabled']);
        self::set(self::K_COMM, $on ? '1' : '0', (int)$u['id']); FinAudit::log((int)$u['id'], $on ? 'invoicing.commission_enabled' : 'invoicing.commission_disabled', 'settings', 0); return self::settings(); }

    /* ---------------- Commission invoices ---------------- */
    /** Received commission on a booking (recorded receipts). */
    private static function received(int $bid): float { if (!Db::hasTable('commissions')) return 0.0; $r = Db::one('SELECT received FROM commissions WHERE booking_id=?', [$bid]); return $r ? (float)$r['received'] : 0.0; }
    /** Commission still being invoiced (issued, unpaid) on a booking. */
    private static function invoicedOpen(int $bid): float { $r = Db::one("SELECT COALESCE(SUM(balance),0) b FROM invoices WHERE kind='commission' AND booking_id=? AND status IN ('draft','issued','partially_paid')", [$bid]); return (float)$r['b']; } // 1.11.55: a draft counts too
    private static function bookingRow(int $bid): array { $b = Db::one("SELECT b.*, s.name supplier_name, t.name trip_name, t.primary_contact_id, CONCAT_WS(' ', c.first_name, c.last_name) client_name, a.full_name agent_name
            FROM bookings b LEFT JOIN suppliers s ON s.id=b.supplier_id LEFT JOIN trips t ON t.id=b.trip_id LEFT JOIN contacts c ON c.id=t.primary_contact_id AND c.deleted_at IS NULL LEFT JOIN users a ON a.id=COALESCE(b.agent_id, t.owner_id) WHERE b.id=?", [$bid]);
        if (!$b) throw new HttpError(404, 'Booking not found'); return $b; }
    /** Bookings that can be invoiced: not cancelled, with a supplier, and commission expected beyond what was received or already invoiced. */
    public static function bookings(): array { Auth::require('finance.view'); self::ready(); $out = [];
        foreach (Db::all("SELECT b.id FROM bookings b WHERE b.status<>'cancelled' AND b.supplier_id IS NOT NULL ORDER BY b.travel_date, b.id") as $r) { $b = self::bookingRow((int)$r['id']);
            $exp = (float)$b['commission_expected']; $rec = self::received((int)$b['id']); $open = self::invoicedOpen((int)$b['id']); $due = round($exp - $rec - $open, 2);
            $out[] = ['id' => (int)$b['id'], 'confirmationNumber' => $b['confirmation_number'], 'reference' => $b['reference'], 'supplierId' => (int)$b['supplier_id'], 'supplierName' => $b['supplier_name'], 'tripId' => $b['trip_id'] === null ? null : (int)$b['trip_id'], 'tripName' => $b['trip_name'],
                'clientName' => $b['client_name'], 'agentName' => $b['agent_name'], 'startDate' => $b['travel_date'], 'endDate' => $b['end_date'], 'currency' => $b['currency'] ?: 'USD',
                'expected' => number_format($exp, 2, '.', ''), 'received' => number_format($rec, 2, '.', ''), 'invoiced' => number_format($open, 2, '.', ''), 'due' => number_format(max(0, $due), 2, '.', ''), 'canInvoice' => $due > 0.004]; }
        return ['items' => $out]; }

    public static function createCommissionInvoice(): array { $u = Auth::require('finance.invoice'); self::ready(); $d = Http::body();
        if (!self::commissionOn()) throw new HttpError(409, 'Commission invoicing is off. The owner can turn it on in Back office › Commission invoices.');
        if (!self::hasInstructions()) throw new HttpError(409, 'Add payment instructions first (Back office › Invoices › Actions › Manage payment instructions)');
        $b = self::bookingRow((int)($d['bookingId'] ?? 0)); if ($b['status'] === 'cancelled') throw new HttpError(422, Validate::MSG, ['bookingId' => 'This booking is cancelled']);
        if (!$b['supplier_id']) throw new HttpError(422, Validate::MSG, ['bookingId' => 'Add the supplier to this booking first']);
        $ccy = Money::currency($b['currency'] ?: 'USD'); $exp = (float)$b['commission_expected']; $left = round($exp - self::received((int)$b['id']) - self::invoicedOpen((int)$b['id']), 2);
        $amt = isset($d['amount']) && $d['amount'] !== '' ? $d['amount'] : number_format(max(0, $left), 2, '.', '');
        if (!is_numeric($amt) || (float)$amt <= 0) throw new HttpError(422, Validate::MSG, ['amount' => $left > 0 ? 'Enter the commission amount' : 'Nothing is owed on this booking: the expected commission is already received or invoiced']);
        if ((float)$amt > max(0.0, $left) + 0.005) throw new HttpError(422, Validate::MSG, ['amount' => $left > 0 ? 'Only ' . number_format($left, 2) . ' is still owed on this booking (expected ' . number_format($exp, 2) . ', received or already invoiced ' . number_format($exp - $left, 2) . '). Change the expected commission first if it is higher.' : 'Nothing is owed on this booking: the expected commission is already received or invoiced']); /* 1.11.53: no invoicing more commission than is owed */
        $desc = trim('Commission · ' . ($b['supplier_name'] ?: 'Supplier') . ' booking ' . ($b['confirmation_number'] ?: $b['reference']) . ($b['client_name'] ? ' · ' . $b['client_name'] : '') . ($b['travel_date'] ? ' · travel ' . $b['travel_date'] . ($b['end_date'] ? ' to ' . $b['end_date'] : '') : ''));
        $due = Validate::date($d, 'dueDate') ?: gmdate('Y-m-d', time() + 30 * 86400); $issue = array_key_exists('issue', $d) ? !empty($d['issue']) : true;
        $id = Db::tx(function () use ($u, $b, $ccy, $amt, $desc, $due, $d, $issue) {
            // 1.11.55: checked again with the booking locked, so two invoices sent at the same moment can't both pass
            Db::one('SELECT id FROM bookings WHERE id=? FOR UPDATE', [(int)$b['id']]); $left2 = round((float)$b['commission_expected'] - self::received((int)$b['id']) - self::invoicedOpen((int)$b['id']), 2);
            if ((float)$amt > max(0.0, $left2) + 0.005) throw new HttpError(422, Validate::MSG, ['amount' => $left2 > 0 ? 'Only ' . number_format($left2, 2) . ' is still owed on this booking' : 'Nothing is owed on this booking']);
            $id = InvoiceController::insertDraft($u, ['tripId' => $b['trip_id'], 'currency' => $ccy, 'bookingId' => (int)$b['id'], 'dueDate' => $due, 'notes' => Validate::str($d, 'notes', 5000), 'paymentTerms' => 'Commission due on booking ' . ($b['confirmation_number'] ?: $b['reference']),
                'recipientType' => 'supplier', 'supplierId' => (int)$b['supplier_id'], 'kind' => 'commission', 'lines' => [['description' => mb_substr($desc, 0, 255), 'quantity' => '1', 'unitPrice' => (string)$amt, 'taxable' => false, 'bookingId' => (int)$b['id'], 'supplierId' => (int)$b['supplier_id']]]]);
            if ($issue) InvoiceController::issueRow($u, $id, gmdate('Y-m-d'), $due);
            return $id; });
        return InvoiceController::get(['id' => $id]); }

    /** A payment on a commission invoice is commission received: a statement with one line claimed on the booking. Call inside the payment's transaction. */
    public static function onPayment(array $inv, int $paymentId, string $amount, string $on, string $method, int $uid): void {
        if (($inv['kind'] ?? 'standard') !== 'commission' || !$inv['booking_id'] || !Db::hasTable('commission_statements')) return;
        $m = ['bank_transfer' => 'ach', 'check' => 'check', 'cash' => 'cash', 'card_external' => 'credit_card'][$method] ?? 'other';
        $b = self::bookingRow((int)$inv['booking_id']); $name = mb_substr('Commission invoice ' . $inv['number'], 0, 190);
        $sid = Db::insert("INSERT INTO commission_statements (name, kind, supplier_id, method, received_on, total_amount, currency, notes, status, created_by, created_at, updated_at) VALUES (?, 'single', ?, ?, ?, ?, ?, ?, 'closed', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            [$name, $inv['supplier_id'] ?: $b['supplier_id'], $m, $on, $amount, $inv['currency'], 'Paid against ' . $inv['number'], $uid]);
        $lid = Db::insert("INSERT INTO commission_statement_lines (statement_id, confirmation_number, client_name, booking_name, start_date, amount, booking_id, suggested_booking_id, status, created_at) VALUES (?,?,?,?,?,?,?,?,'unmatched',UTC_TIMESTAMP())",
            [$sid, $b['confirmation_number'], $b['client_name'], $b['trip_name'], $b['travel_date'], $amount, (int)$b['id'], (int)$b['id']]);
        $c = AccountingController::ensureCommission((int)$b['id'], $uid);
        $rid = Db::insert("INSERT INTO commission_receipts (commission_id, amount, received_on, reference, status, recorded_by, created_at) VALUES (?,?,?,?,'recorded',?,UTC_TIMESTAMP())", [(int)$c['id'], $amount, $on, mb_substr('Invoice ' . $inv['number'], 0, 100), $uid]);
        CommissionController::refresh((int)$c['id']);
        Db::exec("UPDATE commission_statement_lines SET status='claimed', receipt_id=?, claimed_by=?, claimed_at=UTC_TIMESTAMP() WHERE id=?", [$rid, $uid, $lid]);
        Db::exec('UPDATE payments SET commission_line_id=? WHERE id=?', [$lid, $paymentId]);
        FinAudit::log($uid, 'commission.received_by_invoice', 'commission', (int)$c['id'], null, ['invoice' => $inv['number'], 'amount' => $amount, 'lineId' => $lid]); }
    /** Reversing that payment reverses the commission received and removes its statement. */
    public static function onPaymentReversed(array $p, int $uid): void { if (empty($p['commission_line_id'])) return;
        $l = Db::one('SELECT * FROM commission_statement_lines WHERE id=?', [(int)$p['commission_line_id']]); if (!$l) return;
        if ($l['receipt_id'] && ($r = Db::one('SELECT * FROM commission_receipts WHERE id=?', [(int)$l['receipt_id']])) && $r['status'] === 'recorded') {
            Db::exec("UPDATE commission_receipts SET status='reversed', reversed_at=UTC_TIMESTAMP(), reversal_reason='Commission invoice payment reversed' WHERE id=?", [(int)$r['id']]); CommissionController::refresh((int)$r['commission_id']); }
        Db::exec('DELETE FROM commission_statement_lines WHERE id=?', [(int)$l['id']]);
        if (!Db::one('SELECT id FROM commission_statement_lines WHERE statement_id=? LIMIT 1', [(int)$l['statement_id']])) Db::exec('DELETE FROM commission_statements WHERE id=?', [(int)$l['statement_id']]);
        Db::exec('UPDATE payments SET commission_line_id=NULL WHERE id=?', [(int)$p['id']]); }
}
