<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Audit, Db, Http, HttpError, Validate, Events};
/** Bookings record supplier reservations for a trip. Amounts are stored for Phase 5; no payment processing happens here. */
final class BookingController {
    const CATEGORIES = ['accommodation', 'flight', 'cruise', 'transfer', 'activity', 'tour', 'dining', 'insurance', 'other'];
    const STATUSES = ['pending', 'confirmed', 'cancelled'];
    private static function find(array $u, int $id): array {
        [$w, $p] = TripController::scope($u);
        $r = Db::one("SELECT b.*, t.name trip_name, t.trip_type, s.name supplier_name, s.status supplier_status, a.full_name agent_name FROM bookings b JOIN trips t ON t.id=b.trip_id LEFT JOIN suppliers s ON s.id=b.supplier_id LEFT JOIN users a ON a.id=b.agent_id WHERE b.id=? AND $w", array_merge([$id], $p));
        if (!$r) throw new HttpError(404, 'Booking not found');
        return $r;
    }
    private static function out(array $r): array {
        return ['id' => (int)$r['id'], 'reference' => $r['reference'], 'tripId' => (int)$r['trip_id'], 'tripName' => $r['trip_name'], 'tripType' => $r['trip_type'] ?? null, 'supplierId' => $r['supplier_id'] === null ? null : (int)$r['supplier_id'],
            'supplierName' => $r['supplier_name'], 'supplierArchived' => ($r['supplier_status'] ?? '') === 'archived', 'category' => $r['booking_type'], 'status' => $r['status'], 'confirmationNumber' => $r['confirmation_number'], 'confirmationDetails' => $r['confirmation_details'],
            'startDate' => $r['travel_date'], 'endDate' => $r['end_date'], 'amount' => (float)$r['amount'], 'supplierCost' => $r['supplier_cost'] === null ? null : (float)$r['supplier_cost'], 'commissionRate' => $r['commission_rate'] === null ? null : (float)$r['commission_rate'],
            'commissionExpected' => (float)$r['commission_expected'], 'agentId' => $r['agent_id'] === null ? null : (int)$r['agent_id'], 'agentName' => $r['agent_name'] ?? null, 'notes' => $r['notes'], 'cancelledAt' => $r['cancelled_at'], 'cancelReason' => $r['cancel_reason'],
            'version' => (int)$r['version'], 'createdAt' => $r['created_at'], 'updatedAt' => $r['updated_at'], 'expectedCommissionDate' => self::ecd($r), 'bookedOn' => self::bookedOn($r), 'finalPaymentDate' => self::fpd($r), 'extras' => self::extras($r)];
    }
    /** Expected commission date, as in Tern: set per booking (kept in details_json). Empty = not set, so the booking stays Upcoming. */
    /** Booking date as in Tern (the day it was booked with the supplier): kept in details_json; falls back to the statement's booking date, then the day it was added to LTI. */
    /** 1.11.55: the final payment date: from the statement, or typed on the booking (a booking entered by hand). Y-m-d or null. */
    public static function fpd(array $r): ?string { $v = !empty($r['details_json']) ? ((json_decode((string)$r['details_json'], true) ?: [])['finalPaymentDate'] ?? null) : null; return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null; }
    private static function saveFpd(int $id, ?string $v, int $uid): void { $dj = json_decode((string)(Db::one('SELECT details_json FROM bookings WHERE id=?', [$id])['details_json'] ?? ''), true) ?: []; $old = $dj['finalPaymentDate'] ?? null;
        if ($old === $v) return; if ($v) $dj['finalPaymentDate'] = $v; else unset($dj['finalPaymentDate']);
        Db::exec('UPDATE bookings SET details_json=? WHERE id=?', [json_encode($dj, JSON_UNESCAPED_UNICODE), $id]); self::logChanges($id, $uid, ['final_payment_date' => [$old, $v]]); }
    public static function bookedOn(array $r): string { $d = !empty($r['details_json']) ? (json_decode((string)$r['details_json'], true) ?: []) : []; foreach (['bookedOn', 'bookingDate'] as $k) if (!empty($d[$k]) && is_string($d[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d[$k])) return $d[$k]; return substr((string)($r['created_at'] ?? ''), 0, 10); }
    /** 1.11.33: Viking TripMate, eCheck/ACH discount, shipboard credits and who gets the emails (kept in details_json). */
    public static function extras(array $r): array { $d = !empty($r['details_json']) ? (json_decode((string)$r['details_json'], true) ?: []) : []; $s = (array)($d['sbc'] ?? []);
        return ['tripMate' => $d['tripMate'] ?? null, 'achPct' => $d['achPct'] ?? null, 'achTaken' => !empty($d['achTaken']), 'sbcViking' => $s['viking'] ?? null, 'sbcSilver' => $s['silver'] ?? null, 'sbcCode' => $s['vikingCode'] ?? '', 'sbcLti' => $s['lti'] ?? null, 'sbcOnboard' => $s['onboard'] ?? null, 'sbcFcv' => $s['fcv'] ?? null, 'emailAll' => ($d['emailAll'] ?? true) !== false, 'total' => $d['total'] ?? null, 'creditSrc' => $d['creditSrc'] ?? null, 'credits' => $d['credits'] ?? null]; } // 1.11.45: where each value came from
    public static function ecd(array $r): ?string { if (empty($r['details_json'])) return null; $v = (json_decode((string)$r['details_json'], true) ?: [])['expectedCommissionDate'] ?? null; return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null; }
    /** 1.11.15: the commission split shown on a booking: the commission record's share when there is one, else the agency's advisor payout (50%). */
    /** 1.11.27: an advisor share set for this one booking (import review or booking edit), else null. */
    public static function shareOverride(?string $detailsJson): ?float { $v = $detailsJson ? ((json_decode($detailsJson, true) ?: [])['advisorSharePct'] ?? null) : null; return is_numeric($v) ? max(0.0, min(100.0, (float)$v)) : null; }
    public static function split(array $b): array { $c = Db::one('SELECT advisor_share_pct, advisor_amount, expected, advisor_id FROM commissions WHERE booking_id=? AND reversed_at IS NULL LIMIT 1', [(int)$b['id']]);
        $ov = null; if (!$c) { try { $ov = Db::hasColumn('bookings', 'details_json') ? self::shareOverride((string)(Db::one('SELECT details_json FROM bookings WHERE id=?', [(int)$b['id']])['details_json'] ?? '')) : null; } catch (\Throwable $e) { $ov = null; } }
        $pct = $c ? (float)$c['advisor_share_pct'] : ($ov ?? \LTI\AdvisorShares::forBooking((int)$b['id']) ?? (float)SettingsController::advisorSharePct()); $exp = $c ? (float)$c['expected'] : (float)$b['commissionExpected'];
        $adv = $c ? (float)$c['advisor_amount'] : round($exp * $pct / 100, 2);
        return ['advisorSharePct' => $pct, 'advisorShareAmount' => $adv, 'agencyShareAmount' => round($exp - $adv, 2)]; }
    /** 1.11.17: what the client has paid on a booking and what is still due: the larger of the statement's payments and the client payments
     *  recorded on the booking (the automatic $50 initial payment is the same deposit the statement shows, so it is not counted twice). */
    public static function paidFor(int $id): array { $det = Db::hasColumn('bookings', 'details_json'); $b = Db::one('SELECT amount' . ($det ? ', details_json' : '') . ' FROM bookings WHERE id=?', [$id]);
        if (!$b) return ['paid' => 0.0, 'balanceDue' => 0.0, 'paidSource' => 'none']; $dj = $det && !empty($b['details_json']) ? (json_decode((string)$b['details_json'], true) ?: []) : [];
        $st = isset($dj['paid']) && is_numeric($dj['paid']) ? (float)$dj['paid'] : (isset($dj['balance']) && is_numeric($dj['balance']) ? max(0, (float)$b['amount'] - (float)$dj['balance']) : 0.0);
        /* 1.11.53: what the client paid = the statement's payments (or the automatic initial payment, which is the same deposit) PLUS client payments
           recorded in LTI after that statement (on a booking or on a client invoice for it). Before, the larger of the two was used, so a payment
           recorded on an invoice did not change Paid, the balance or [Balance due] when the statement already showed payments. */
        $since = !empty($dj['statementAt']) ? ['p.created_at >= ?', (string)$dj['statementAt']] : (!empty($dj['issueDate']) ? ['p.received_on > ?', (string)$dj['issueDate']] : null);
        $ref = Db::hasColumn('payments', 'is_refund') ? ' AND p.is_refund=0' : ''; $auto = 0.0; $later = 0.0; $all = 0.0;
        $rows = [];
        if (Db::hasColumn('payments', 'booking_id')) $rows = Db::all("SELECT p.amount, p.created_at, p.received_on, p.idempotency_key FROM payments p WHERE p.booking_id=? AND p.status='recorded'" . $ref, [$id]);
        if (Db::hasTable('invoices')) { $ik = Db::hasColumn('invoices', 'kind') ? " AND COALESCE(i.kind,'client')<>'commission'" : ''; $ir = Db::hasColumn('invoices', 'recipient_type') ? " AND COALESCE(i.recipient_type,'client')='client'" : ''; // never a commission invoice paid by the supplier
            $rows = array_merge($rows, Db::all("SELECT p.amount, p.created_at, p.received_on, p.idempotency_key FROM payments p JOIN invoices i ON i.id=p.invoice_id WHERE i.booking_id=? AND i.status<>'void' AND p.status='recorded'" . $ref . (Db::hasColumn('payments', 'booking_id') ? ' AND p.booking_id IS NULL' : '') . $ik . $ir, [$id]));
            /* 1.11.54: an invoice made on the trip without picking a booking counts for the booking when it is the trip's only booking */
            $bt = Db::one('SELECT trip_id FROM bookings WHERE id=?', [$id]);
            if ($bt && $bt['trip_id'] && (int)(Db::one("SELECT COUNT(*) n FROM bookings WHERE trip_id=? AND status<>'cancelled'", [(int)$bt['trip_id']])['n'] ?? 0) === 1)
                $rows = array_merge($rows, self::tripLevelPayments((int)$bt['trip_id'])); }
        foreach ($rows as $r) { $a = (float)$r['amount']; $all += $a;
            if (strpos((string)$r['idempotency_key'], 'auto-initial:') === 0) { $auto += $a; continue; }
            if ($since === null) { $later += $a; continue; } $v = strpos($since[0], 'created_at') !== false ? (string)$r['created_at'] : (string)$r['received_on']; if ($v > $since[1] || ($v === $since[1] && strpos($since[0], '>=') !== false)) $later += $a; }
        $base = $since === null && $st > 0 ? max($st, $all) : max($st, $auto) + $later; /* no statement date (very old imports): as before */
        if ($since === null && $st > 0) $later = 0.0;
        $paid = round(min(max(0.0, $base), max((float)$b['amount'], 0.0) ?: $base), 2);
        return ['paid' => $paid, 'balanceDue' => round(max(0, (float)$b['amount'] - $paid), 2), 'paidSource' => $later > 0 || ($st <= 0 && $all > 0) ? ($st > 0 ? 'statement + payments' : 'payments') : ($st > 0 ? 'statement' : 'none')]; }
    /** 1.11.54: client payments on invoices of the trip that are not tied to a booking (never a commission invoice). */
    public static function tripLevelPayments(int $tripId): array { if (!Db::hasTable('invoices')) return [];
        $ik = Db::hasColumn('invoices', 'kind') ? " AND COALESCE(i.kind,'standard')<>'commission'" : ''; $ir = Db::hasColumn('invoices', 'recipient_type') ? " AND COALESCE(i.recipient_type,'client')='client'" : '';
        return Db::all("SELECT p.amount, p.created_at, p.received_on, p.idempotency_key FROM payments p JOIN invoices i ON i.id=p.invoice_id WHERE i.trip_id=? AND i.booking_id IS NULL AND i.status<>'void' AND p.status='recorded'" . (Db::hasColumn('payments', 'is_refund') ? ' AND p.is_refund=0' : '') . (Db::hasColumn('payments', 'booking_id') ? ' AND p.booking_id IS NULL' : '') . $ik . $ir, [$tripId]); }
    private static function detail(array $u, int $id): array {
        $b = self::out(self::find($u, $id));
        $b['travelers'] = array_map(function ($r) { return ['contactId' => (int)$r['contact_id'], 'firstName' => $r['first_name'], 'lastName' => $r['last_name']]; }, Db::all('SELECT bt.contact_id, c.first_name, c.last_name FROM booking_travelers bt JOIN contacts c ON c.id=bt.contact_id AND c.deleted_at IS NULL WHERE bt.booking_id=?', [$id]));
        $b += self::split($b); // 1.11.15
        $b += self::paidFor($id); // 1.11.17
        $b['history'] = array_map(function ($r) { return ['action' => $r['action'], 'by' => $r['full_name'], 'at' => $r['created_at'], 'detail' => $r['detail'] ? json_decode($r['detail'], true) : null]; }, Db::all("SELECT a.action, a.detail, a.created_at, u.full_name FROM audit_log a LEFT JOIN users u ON u.id=a.user_id WHERE a.entity_type='booking' AND a.entity_id=? ORDER BY a.id", [(string)$id]));
        return $b;
    }
    const FIELD_LABELS = ['status' => 'Status', 'confirmation_number' => 'Confirmation #', 'travel_date' => 'Start date', 'end_date' => 'End date', 'amount' => 'Amount', 'supplier_cost' => 'Supplier cost', 'commission_rate' => 'Commission rate', 'commission_expected' => 'Expected commission',
        'agent_id' => 'Advisor', 'supplier_id' => 'Supplier', 'trip_id' => 'Trip', 'booking_type' => 'Category', 'notes' => 'Notes', 'confirmation_details' => 'Confirmation details', 'currency' => 'Currency', 'expected_commission_date' => 'Expected commission date', 'booked_on' => 'Booking date'];
    /** Every field change on a booking, with who changed it and when (Back office › Bookings › History). */
    public static function logChanges(int $bid, ?int $uid, array $changes): void { if (!$changes || !Db::hasTable('booking_changes')) return;
        foreach ($changes as $field => [$old, $new]) Db::exec('INSERT INTO booking_changes (booking_id, user_id, field, old_value, new_value, created_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP())', [$bid, $uid, mb_substr((string)$field, 0, 60), $old === null ? null : mb_substr((string)$old, 0, 500), $new === null ? null : mb_substr((string)$new, 0, 500)]); }
    public static function changes(array $pa): array { $u = Auth::require('trips.view'); $b = self::find($u, (int)$pa['id']); $names = []; foreach (Db::all('SELECT id, full_name FROM users') as $x) $names[(int)$x['id']] = $x['full_name'];
        $sup = function ($id) { if (!$id) return ''; $r = Db::one('SELECT name FROM suppliers WHERE id=?', [(int)$id]); return $r ? $r['name'] : '#' . $id; };
        $show = function ($f, $v) use ($names, $sup) { if ($v === null || $v === '') return '—'; if ($f === 'agent_id') return $names[(int)$v] ?? '#' . $v; if ($f === 'supplier_id') return $sup($v); return (string)$v; };
        $items = Db::hasTable('booking_changes') ? array_map(function ($r) use ($names, $show) { return ['field' => self::FIELD_LABELS[$r['field']] ?? ucfirst(str_replace('_', ' ', $r['field'])), 'from' => $show($r['field'], $r['old_value']), 'to' => $show($r['field'], $r['new_value']), 'by' => $r['user_id'] ? ($names[(int)$r['user_id']] ?? 'Staff') : 'LTI (automatic)', 'at' => $r['created_at']]; },
            Db::all('SELECT * FROM booking_changes WHERE booking_id=? ORDER BY id DESC LIMIT 500', [(int)$b['id']])) : [];
        $ev = array_map(function ($r) { return ['action' => $r['action'], 'by' => $r['full_name'] ?: 'LTI (automatic)', 'at' => $r['created_at']]; }, Db::all("SELECT a.action, a.created_at, u.full_name FROM audit_log a LEFT JOIN users u ON u.id=a.user_id WHERE a.entity_type='booking' AND a.entity_id=? ORDER BY a.id DESC LIMIT 200", [(string)$b['id']]));
        return ['bookingId' => (int)$b['id'], 'reference' => $b['reference'], 'changes' => $items, 'events' => $ev, 'createdAt' => $b['created_at'], 'updatedAt' => $b['updated_at']]; }
    public static function list(): array {
        $u = Auth::require('trips.view'); [$w, $p] = TripController::scope($u); $where = [$w];
        foreach (['status' => [self::STATUSES, 'b.status'], 'category' => [self::CATEGORIES, 'b.booking_type']] as $k => [$allowed, $col]) if (($v = (string)($_GET[$k] ?? '')) !== '') { Validate::enum([$k => $v], $k, $allowed); $where[] = "$col=?"; $p[] = $v; }
        foreach (['supplierId' => 'b.supplier_id', 'tripId' => 'b.trip_id'] as $k => $col) if (($v = (int)($_GET[$k] ?? 0)) > 0) { $where[] = "$col=?"; $p[] = $v; }
        if (($g = (int)($_GET['groupId'] ?? 0)) > 0) { $where[] = '(b.trip_id=? OR t.parent_trip_id=?)'; array_push($p, $g, $g); }
        if (($fr = (string)($_GET['from'] ?? '')) !== '') { Validate::date(['f' => $fr], 'f'); $where[] = 'b.travel_date>=?'; $p[] = $fr; }
        if (($to = (string)($_GET['to'] ?? '')) !== '') { Validate::date(['t' => $to], 't'); $where[] = 'b.travel_date<=?'; $p[] = $to; }
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $like = '%' . addcslashes($q, '%_\\') . '%'; $where[] = '(b.reference LIKE ? OR b.confirmation_number LIKE ? OR s.name LIKE ? OR t.name LIKE ?)'; array_push($p, $like, $like, $like, $like); }
        $from = 'FROM bookings b JOIN trips t ON t.id=b.trip_id LEFT JOIN suppliers s ON s.id=b.supplier_id LEFT JOIN users a ON a.id=b.agent_id WHERE ' . implode(' AND ', $where);
        $page = max(1, (int)($_GET['page'] ?? 1)); $per = min(200, max(1, (int)($_GET['perPage'] ?? 100)));
        $total = (int)Db::one("SELECT COUNT(*) n $from", $p)['n'];
        $rows = Db::all("SELECT b.*, t.name trip_name, t.trip_type, s.name supplier_name, s.status supplier_status, a.full_name agent_name $from ORDER BY (b.travel_date IS NULL), b.travel_date, b.id LIMIT $per OFFSET " . (($page - 1) * $per), $p);
        $items = array_map([self::class, 'out'], $rows);
        if ($items && Db::hasTable('booking_changes')) { $ids = implode(',', array_map('intval', array_column($items, 'id'))); $last = [];
            foreach (Db::all("SELECT c.booking_id, c.created_at, u.full_name FROM booking_changes c LEFT JOIN users u ON u.id=c.user_id WHERE c.id IN (SELECT MAX(id) FROM booking_changes WHERE booking_id IN ($ids) GROUP BY booking_id)") as $r) $last[(int)$r['booking_id']] = ['by' => $r['full_name'] ?: 'LTI', 'at' => $r['created_at']];
            foreach ($items as &$it) $it['lastChange'] = $last[$it['id']] ?? null; unset($it); }
        if ($items) { $ids = implode(',', array_column($items, 'id')); $tv = []; foreach (Db::all("SELECT booking_id, contact_id FROM booking_travelers WHERE booking_id IN ($ids)") as $r) $tv[(int)$r['booking_id']][] = (int)$r['contact_id']; foreach ($items as &$i) $i['travelerIds'] = $tv[$i['id']] ?? []; unset($i); }
        return ['items' => $items, 'total' => $total, 'page' => $page, 'perPage' => $per];
    }
    public static function get(array $pa): array { $u = Auth::require('trips.view'); return ['booking' => self::detail($u, (int)$pa['id'])]; }
    private static function fields(array $u, array $d, ?array $cur): array {
        if ($cur) $d = array_merge(['category' => $cur['booking_type'], 'confirmationNumber' => $cur['confirmation_number'], 'confirmationDetails' => $cur['confirmation_details'], 'startDate' => $cur['travel_date'], 'endDate' => $cur['end_date'], 'notes' => $cur['notes']], $d);
        $tripId = array_key_exists('tripId', $d) ? (int)$d['tripId'] : ($cur ? (int)$cur['trip_id'] : 0);
        if ($tripId <= 0) throw new HttpError(422, Validate::MSG, ['tripId' => 'Choose a trip']);
        $trip = TripController::findRow($u, $tripId);   // 404 for missing or out-of-scope trips
        $supId = array_key_exists('supplierId', $d) ? ($d['supplierId'] === null || $d['supplierId'] === '' ? null : (int)$d['supplierId']) : ($cur && $cur['supplier_id'] !== null ? (int)$cur['supplier_id'] : null);
        if ($supId !== null) { $s = Db::one('SELECT id, status FROM suppliers WHERE id=?', [$supId]); if (!$s) throw new HttpError(422, Validate::MSG, ['supplierId' => 'Unknown supplier']);
            if ($s['status'] === 'archived' && (!$cur || (int)$cur['supplier_id'] !== $supId)) throw new HttpError(422, Validate::MSG, ['supplierId' => 'This supplier is archived']); }
        $f = ['trip_id' => (int)$trip['id'], 'currency' => $cur ? $cur['currency'] : ($trip['currency'] ?? 'USD'), 'supplier_id' => $supId, 'booking_type' => Validate::enum($d, 'category', self::CATEGORIES, $cur ? $cur['booking_type'] : null),
            'status' => Validate::enum($d, 'status', ['pending', 'confirmed'], $cur ? ($cur['status'] === 'cancelled' ? 'cancelled' : $cur['status']) : 'pending'),
            'confirmation_number' => Validate::str($d, 'confirmationNumber', 60), 'confirmation_details' => Validate::str($d, 'confirmationDetails', 5000), 'travel_date' => Validate::date($d, 'startDate'), 'end_date' => Validate::date($d, 'endDate'),
            'notes' => Validate::str($d, 'notes', 5000)];
        if ($f['booking_type'] === null) throw new HttpError(422, Validate::MSG, ['category' => 'Required']);
        if ($f['travel_date'] && $f['end_date'] && $f['end_date'] < $f['travel_date']) throw new HttpError(422, Validate::MSG, ['endDate' => 'End date is before the start date']);
        foreach (['amount' => 'amount', 'supplierCost' => 'supplier_cost', 'commissionRate' => 'commission_rate'] as $k => $col) if (array_key_exists($k, $d)) {
            $v = $d[$k]; if ($v === null || $v === '') { $f[$col] = $col === 'amount' ? 0 : null; continue; }
            if (!is_numeric($v) || $v < 0 || ($col === 'commission_rate' && $v > 100)) throw new HttpError(422, Validate::MSG, [$k => 'Enter a valid non-negative number']);
            $f[$col] = round((float)$v, 2);
        }
        $amt = $f['amount'] ?? ($cur ? (float)$cur['amount'] : 0); $rate = array_key_exists('commission_rate', $f) ? $f['commission_rate'] : ($cur ? $cur['commission_rate'] : null);
        $f['commission_expected'] = $rate === null ? ($cur && !array_key_exists('commissionRate', $d) ? (float)$cur['commission_expected'] : 0) : round($amt * (float)$rate / 100, 2);
        // a commission typed straight in (e.g. from a Viking statement) wins over a rate; editing other fields never resets it
        if (array_key_exists('commissionExpected', $d) && $d['commissionExpected'] !== '' && $d['commissionExpected'] !== null) { if (!is_numeric($d['commissionExpected']) || $d['commissionExpected'] < 0) throw new HttpError(422, Validate::MSG, ['commissionExpected' => 'Enter a valid amount']); $f['commission_expected'] = round((float)$d['commissionExpected'], 2); }
        // 1.11.37: only an owner can change a booking's commission (rate or amount)
        if ($cur && ($u['role'] ?? '') !== 'owner') { $was = (float)$cur['commission_expected']; $wasRate = $cur['commission_rate'] === null ? null : (float)$cur['commission_rate'];
            if (abs((float)$f['commission_expected'] - $was) > 0.004 && (array_key_exists('commissionRate', $d) && (($f['commission_rate'] ?? null) === null ? null : (float)$f['commission_rate']) !== $wasRate || array_key_exists('commissionExpected', $d))) throw new HttpError(403, 'Only an owner can change the commission'); }
        if (array_key_exists('agentId', $d)) { $a = $d['agentId'] === null || $d['agentId'] === '' ? null : (int)$d['agentId']; if ($a !== null && !Db::one('SELECT id FROM users WHERE id=? AND is_active=1', [$a])) throw new HttpError(422, Validate::MSG, ['agentId' => 'Unknown staff member']); $f['agent_id'] = $a; }
        return $f;
    }
    private static function setTravelersFor(int $bid, int $tripId, array $ids): void {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids) { $on = array_map('intval', array_column(Db::all('SELECT contact_id FROM trip_travelers WHERE trip_id=? AND contact_id IN (' . implode(',', $ids) . ')', [$tripId]), 'contact_id'));
            if (count($on) !== count($ids)) throw new HttpError(422, Validate::MSG, ['travelers' => 'Travelers must already be on the booking’s trip']); }
        Db::exec('DELETE FROM booking_travelers WHERE booking_id=?', [$bid]);
        foreach ($ids as $c) Db::exec('INSERT INTO booking_travelers (booking_id, contact_id) VALUES (?,?)', [$bid, $c]);
    }
    /** Agency booking controls (Settings): required fields are enforced when a booking is confirmed. */
    private static function enforceRequired(array $f, array $d, ?array $cur): void { $req = SettingsController::bookingRequired(); if (!$req || ($f['status'] ?? ($cur['status'] ?? '')) !== 'confirmed') return; $miss = [];
        if (in_array('confirmationNumber', $req, true) && trim((string)($f['confirmation_number'] ?? '')) === '') $miss['confirmationNumber'] = 'Required by agency booking controls';
        if (in_array('supplier', $req, true) && empty($f['supplier_id'])) $miss['supplierId'] = 'Required by agency booking controls';
        if (in_array('amount', $req, true) && (string)($f['amount'] ?? '') === '') $miss['amount'] = 'Required by agency booking controls';
        if (in_array('travelers', $req, true)) { $ids = isset($d['travelerIds']) && is_array($d['travelerIds']) ? $d['travelerIds'] : ($cur ? array_column(Db::all('SELECT contact_id FROM booking_travelers WHERE booking_id=?', [$cur['id']]), 'contact_id') : []); if (!$ids) $miss['travelerIds'] = 'Required by agency booking controls'; }
        if ($miss) throw new HttpError(422, 'Agency booking controls require more details before confirming', $miss); }
    public static function create(): array {
        $u = Auth::require('bookings.manage'); $d = Http::body(); $f = self::fields($u, $d, null); if (!isset($f['agent_id'])) $f['agent_id'] = (int)$u['id']; self::enforceRequired($f, $d, null);
        $id = Db::tx(function () use ($f, $d, $u) {
            $cols = array_keys($f);
            $id = Db::insert('INSERT INTO bookings (' . implode(',', $cols) . ', reference, created_by, created_at, updated_at, version) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)', array_merge(array_values($f), ['TMP-' . bin2hex(random_bytes(8)), (int)$u['id']]));
            Db::exec('UPDATE bookings SET reference=? WHERE id=?', ['B-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT), $id]);
            if (isset($d['travelerIds']) && is_array($d['travelerIds'])) self::setTravelersFor($id, $f['trip_id'], $d['travelerIds']);
            if (!empty($d['finalPaymentDate']) && Db::hasColumn('bookings', 'details_json')) self::saveFpd($id, Validate::date($d, 'finalPaymentDate'), (int)$u['id']); // 1.11.55
            Audit::log((int)$u['id'], 'booking.created', 'booking', $id, ['trip' => $f['trip_id'], 'supplier' => $f['supplier_id']]);
            Events::emit('booking.created', 'booking', $id, (int)$u['id'], 'Booking created'); Events::activity('trip', (int)$f['trip_id'], 'booking.created', (int)$u['id'], 'Booking created');
            return $id;
        });
        return ['booking' => self::detail($u, $id)];
    }
    /** 1.11.27: change the advisor's share for one booking. Kept on the booking and applied to its commission record (when not reversed).
     *  null goes back to the agency's default share. */
    /** 1.11.29: a booking with expected commission gets its commission record, so the commission and advisor reports include it
     *  (imported Viking bookings had none). Advisor: the booking's advisor, else the trip owner. Returns the record id or null. */
    /** 1.11.30: a booking with no commission figure gets an estimate from its supplier's commission rate (Suppliers › commission %),
     *  so Bookings, the trip and the reports don't show $0 when the rate is known. Runs every scheduler tick; touches only $0 bookings. */
    public static function estimateMissing(): int { if (!Db::hasColumn('suppliers', 'commission_rate')) return 0;
        return Db::exec("UPDATE bookings b JOIN suppliers s ON s.id=b.supplier_id SET b.commission_expected=ROUND(b.amount * s.commission_rate / 100, 2), b.updated_at=UTC_TIMESTAMP()
            WHERE (b.commission_expected IS NULL OR b.commission_expected=0) AND s.commission_rate > 0 AND b.amount > 0 AND b.status<>'cancelled'"); }
    /** 1.11.37: PUT /bookings/{id}/commission {rate?, amount?}: owners only. A rate works out the commission from the booking amount; an amount is typed straight in.
     *  The booking and its commission record (expected, advisor's share) are updated together. */
    public static function setCommission(array $pa): array { $u = Auth::require('bookings.manage'); if (($u['role'] ?? '') !== 'owner') throw new HttpError(403, 'Only an owner can change the commission');
        $b = self::find($u, (int)$pa['id']); $d = Http::body(); $amt = (float)$b['amount'];
        $rate = array_key_exists('rate', $d) && $d['rate'] !== '' && $d['rate'] !== null ? $d['rate'] : null; $typed = array_key_exists('amount', $d) && $d['amount'] !== '' && $d['amount'] !== null ? $d['amount'] : null;
        if ($rate !== null && (!is_numeric($rate) || $rate < 0 || $rate > 100)) throw new HttpError(422, Validate::MSG, ['rate' => 'Enter a percentage between 0 and 100']);
        if ($typed !== null && (!is_numeric($typed) || $typed < 0)) throw new HttpError(422, Validate::MSG, ['amount' => 'Enter a valid amount']);
        $rate = $rate === null ? null : round((float)$rate, 2); $exp = $typed !== null ? round((float)$typed, 2) : ($rate !== null ? round($amt * $rate / 100, 2) : 0.0);
        if ($typed !== null && $rate === null && $amt > 0) $rate = round($exp / $amt * 100, 2);
        $old = ['commission_rate' => $b['commission_rate'] === null ? null : (float)$b['commission_rate'], 'commission_expected' => (float)$b['commission_expected']];
        Db::tx(function () use ($b, $rate, $exp, $amt, $u, $old) {
            Db::exec('UPDATE bookings SET commission_rate=?, commission_expected=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$rate, $exp, (int)$b['id']]);
            $ch = []; if ($old['commission_rate'] !== $rate) $ch['commission_rate'] = [$old['commission_rate'], $rate]; if (abs($old['commission_expected'] - $exp) > 0.004) $ch['commission_expected'] = [$old['commission_expected'], $exp]; if ($ch) self::logChanges((int)$b['id'], (int)$u['id'], $ch);
            if (Db::hasTable('commissions')) { if ($c = Db::one('SELECT id FROM commissions WHERE booking_id=? AND reversed_at IS NULL LIMIT 1', [(int)$b['id']]))
                    Db::exec("UPDATE commissions SET basis=?, rate_value=?, base_amount=?, expected=?, advisor_amount=ROUND((? + adjustments_total) * advisor_share_pct / 100, 2), updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?", [$rate !== null ? 'percent' : 'flat', $rate !== null ? $rate : $exp, round($amt, 2), $exp, $exp, (int)$c['id']]);
                elseif ($exp > 0) self::ensureCommission((int)$b['id'], (int)$u['id']); } });
        Audit::log((int)$u['id'], 'booking.commission_changed', 'booking', (int)$b['id'], ['rate' => $rate, 'expected' => $exp]);
        return ['booking' => self::out(self::find($u, (int)$b['id'])), 'rate' => $rate, 'expected' => $exp]; }
    public static function ensureCommission(int $bookingId, ?int $uid): ?int { if (!Db::hasTable('commissions')) return null;
        if ($c = Db::one('SELECT id FROM commissions WHERE booking_id=? AND reversed_at IS NULL LIMIT 1', [$bookingId])) return (int)$c['id'];
        $b = Db::one("SELECT b.id, b.amount, b.currency, b.commission_expected, b.agent_id, b.details_json, t.owner_id FROM bookings b LEFT JOIN trips t ON t.id=b.trip_id WHERE b.id=? AND b.status<>'cancelled'", [$bookingId]);
        if (!$b || (float)$b['commission_expected'] <= 0) return null; $exp = round((float)$b['commission_expected'], 2);
        $share = self::shareOverride($b['details_json'] ?? null) ?? (float)SettingsController::advisorSharePct(); $adv = $b['agent_id'] ?: $b['owner_id'];
        return Db::insert("INSERT INTO commissions (rule_id, currency, basis, rate_value, base_amount, is_override, expected, advisor_id, advisor_share_pct, advisor_amount, booking_id, received, status, created_by, created_at, updated_at, version) VALUES (NULL,?,'flat',?,?,0,?,?,?,?,?,0,'expected',?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),1)",
            [$b['currency'] ?: 'USD', $exp, round((float)$b['amount'], 2), $exp, $adv ?: null, $share, round($exp * $share / 100, 2), $bookingId, $uid]); }
    public static function setShare(int $id, ?float $pct, int $uid): void {
        $dj = json_decode((string)(Db::one('SELECT details_json FROM bookings WHERE id=?', [$id])['details_json'] ?? ''), true) ?: []; $old = isset($dj['advisorSharePct']) ? (float)$dj['advisorSharePct'] : null;
        if ($pct === null) unset($dj['advisorSharePct']); else $dj['advisorSharePct'] = $pct;
        Db::exec('UPDATE bookings SET details_json=? WHERE id=?', [json_encode($dj, JSON_UNESCAPED_UNICODE), $id]);
        $eff = $pct ?? (float)SettingsController::advisorSharePct();
        self::ensureCommission($id, $uid); // so the new split shows in the commission and advisor reports
        if (Db::hasTable('commissions') && ($c = Db::one('SELECT id, expected FROM commissions WHERE booking_id=? AND reversed_at IS NULL LIMIT 1', [$id]))) { Db::exec('UPDATE commissions SET advisor_share_pct=?, advisor_amount=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [$eff, round((float)$c['expected'] * $eff / 100, 2), (int)$c['id']]); if (method_exists(CommissionController::class, 'refresh')) CommissionController::refresh((int)$c['id']); }
        if ($old !== $pct) self::logChanges($id, $uid, ['advisor_share_pct' => [$old, $pct]]);
    }
    public static function update(array $pa): array {
        $u = Auth::require('bookings.manage'); $cur = self::find($u, (int)$pa['id']); $d = Http::body();
        if ($cur['status'] === 'cancelled') throw new HttpError(409, 'Cancelled bookings cannot be edited');
        if (isset($d['version']) && (int)$d['version'] !== (int)$cur['version']) throw new HttpError(409, 'This booking was changed by someone else. Reload and try again.');
        $f = self::fields($u, $d, $cur); self::enforceRequired($f, $d, $cur); $sets = implode(',', array_map(function ($c) { return "$c=?"; }, array_keys($f)));
        $ecdSet = array_key_exists('expectedCommissionDate', $d) && Db::hasColumn('bookings', 'details_json'); $ecd = $ecdSet ? Validate::date($d, 'expectedCommissionDate') : null;
        $bonSet = array_key_exists('bookedOn', $d) && Db::hasColumn('bookings', 'details_json'); $bon = $bonSet ? Validate::date($d, 'bookedOn') : null;
        $fpdSet = array_key_exists('finalPaymentDate', $d) && Db::hasColumn('bookings', 'details_json'); $fpd = $fpdSet && $d['finalPaymentDate'] !== null && $d['finalPaymentDate'] !== '' ? Validate::date($d, 'finalPaymentDate') : null; // 1.11.55
        $shSet = array_key_exists('advisorSharePct', $d) && Db::hasColumn('bookings', 'details_json'); $sh = null;
        if ($shSet && $d['advisorSharePct'] !== null && $d['advisorSharePct'] !== '') { if (!is_numeric($d['advisorSharePct']) || (float)$d['advisorSharePct'] < 0 || (float)$d['advisorSharePct'] > 100) throw new HttpError(422, Validate::MSG, ['advisorSharePct' => 'Enter a share from 0 to 100%']); $sh = round((float)$d['advisorSharePct'], 2); }
        Db::tx(function () use ($sets, $f, $cur, $d, $u, $ecdSet, $ecd, $bonSet, $bon, $shSet, $sh, $fpdSet, $fpd) {
            if ($shSet) self::setShare((int)$cur['id'], $sh, (int)$u['id']);
            if ($fpdSet) self::saveFpd((int)$cur['id'], $fpd, (int)$u['id']);
            if ($bonSet) { $dj = json_decode((string)(Db::one('SELECT details_json FROM bookings WHERE id=?', [(int)$cur['id']])['details_json'] ?? ''), true) ?: []; $old = $dj['bookedOn'] ?? null;
                if ($old !== $bon) { if ($bon) $dj['bookedOn'] = $bon; else unset($dj['bookedOn']); Db::exec('UPDATE bookings SET details_json=? WHERE id=?', [json_encode($dj, JSON_UNESCAPED_UNICODE), (int)$cur['id']]); self::logChanges((int)$cur['id'], (int)$u['id'], ['booked_on' => [$old, $bon]]); $cur['details_json'] = json_encode($dj); } }
            if ($ecdSet) { $dj = json_decode((string)($cur['details_json'] ?? ''), true) ?: []; $old = self::ecd($cur);
                if ($old !== $ecd) { if ($ecd) $dj['expectedCommissionDate'] = $ecd; else unset($dj['expectedCommissionDate']);
                    Db::exec('UPDATE bookings SET details_json=? WHERE id=?', [json_encode($dj, JSON_UNESCAPED_UNICODE), (int)$cur['id']]); self::logChanges((int)$cur['id'], (int)$u['id'], ['expected_commission_date' => [$old, $ecd]]); } }
            if (isset($d['extras']) && is_array($d['extras']) && Db::hasColumn('bookings', 'details_json')) { $x = $d['extras']; $num = function ($v) { return is_numeric($v) && (float)$v > 0 ? round((float)$v, 2) : null; };
                $dj = json_decode((string)(Db::one('SELECT details_json FROM bookings WHERE id=?', [(int)$cur['id']])['details_json'] ?? ''), true) ?: []; $was = BookingController::extras(['details_json' => json_encode($dj)]);
                $dj['tripMate'] = in_array($x['tripMate'] ?? null, ['bought', 'declined'], true) ? $x['tripMate'] : null; $dj['achPct'] = $num($x['achPct'] ?? null) !== null ? min(10.0, $num($x['achPct'])) : null;
                /* 1.11.62: the Silver beverage package and gratuities amount comes from the Viking PDFs; the booking form does not send it, so
                   the stored value is kept unless the form sends one (otherwise every booking save would clear it). */
                $dj['sbc'] = ['viking' => $num($x['sbcViking'] ?? null), 'vikingCode' => mb_substr(trim((string)($x['sbcCode'] ?? '')), 0, 40), 'lti' => $num($x['sbcLti'] ?? null), 'onboard' => $num($x['sbcOnboard'] ?? null), 'fcv' => $num($x['sbcFcv'] ?? null),
                    'silver' => array_key_exists('sbcSilver', $x) ? $num($x['sbcSilver']) : $num($was['sbcSilver'] ?? null)]; $dj['emailAll'] = !array_key_exists('emailAll', $x) || !empty($x['emailAll']);
                Db::exec('UPDATE bookings SET details_json=? WHERE id=?', [json_encode($dj, JSON_UNESCAPED_UNICODE), (int)$cur['id']]); $now = BookingController::extras(['details_json' => json_encode($dj)]);
                $ch = []; foreach ($now as $k => $v) { if (in_array($k, ['creditSrc', 'credits'], true)) continue; if ((string)json_encode($v) !== (string)json_encode($was[$k] ?? null)) $ch[$k] = [is_scalar($was[$k] ?? null) ? $was[$k] : json_encode($was[$k] ?? null), is_scalar($v) ? $v : json_encode($v)]; } if ($ch) self::logChanges((int)$cur['id'], (int)$u['id'], $ch);
                // 1.11.45: a field changed here is marked "Typed here"; a field emptied here goes back to "Not found"
                if ($ch) { $cs = (array)($dj['creditSrc'] ?? []); foreach (array_keys($ch) as $k) if (in_array($k, \LTI\Credits::FIELDS, true)) $cs[$k] = ($now[$k] === null || $now[$k] === '') ? \LTI\Credits::NOT_FOUND : 'Typed here';
                    $dj['creditSrc'] = $cs; Db::exec('UPDATE bookings SET details_json=? WHERE id=?', [json_encode($dj, JSON_UNESCAPED_UNICODE), (int)$cur['id']]); }
                // TripMate bought after the emails were scheduled: the travel insurance emails still waiting are stopped
                /* 1.11.60: the insurance reminders are skipped by reconcile() after the save (shown as "Skipped", and "Schedule again" no longer restarts them) */ }
            Db::exec("UPDATE bookings SET $sets, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?", array_merge(array_values($f), [(int)$cur['id']]));
            if (isset($d['travelerIds']) && is_array($d['travelerIds'])) self::setTravelersFor((int)$cur['id'], $f['trip_id'], $d['travelerIds']);
            elseif ($f['trip_id'] !== (int)$cur['trip_id']) Db::exec('DELETE FROM booking_travelers WHERE booking_id=?', [$cur['id']]);
            $changed = array_keys(array_filter($f, function ($v, $k) use ($cur) { $o = $cur[$k] ?? null; if (is_numeric($v) && is_numeric($o)) return abs((float)$v - (float)$o) > 0.004; return (string)$v !== (string)($o ?? ''); }, ARRAY_FILTER_USE_BOTH)); // 0.00 and 0 are the same amount
            Audit::log((int)$u['id'], $f['status'] === 'confirmed' && $cur['status'] !== 'confirmed' ? 'booking.confirmed' : 'booking.updated', 'booking', $cur['id'], ['fields' => $changed]);
            self::logChanges((int)$cur['id'], (int)$u['id'], array_combine($changed, array_map(function ($k) use ($cur, $f) { return [$cur[$k] ?? null, $f[$k]]; }, $changed)) ?: []);
            if ($f['status'] !== $cur['status']) Events::emit('booking.status_changed', 'booking', (int)$cur['id'], (int)$u['id'], 'Booking ' . $cur['reference'] . ' status changed from ' . $cur['status'] . ' to ' . $f['status'], ['from' => $cur['status'], 'to' => $f['status']]);
        });
        try { \LTI\AutomationSchedule::reconcileBooking((int)$cur['id'], (int)$u['id']); } catch (\Throwable $e0) { } /* 1.11.60: reminders no longer needed are skipped */ 
        return ['booking' => self::detail($u, (int)$cur['id'])];
    }
    public static function setTravelers(array $pa): array {
        $u = Auth::require('bookings.manage'); $cur = self::find($u, (int)$pa['id']); $d = Http::body();
        self::setTravelersFor((int)$cur['id'], (int)$cur['trip_id'], is_array($d['travelerIds'] ?? null) ? $d['travelerIds'] : []);
        Audit::log((int)$u['id'], 'booking.travelers_updated', 'booking', $cur['id']);
        return ['booking' => self::detail($u, (int)$cur['id'])];
    }
    /** 1.11.45: owner only. POST /bookings/{id}/void {confirm:"VOID", reason}: a test or duplicate booking is cancelled, its confirmation number
     *  is freed (VOID-…) so a real import is never matched to it, its open commission is cancelled and the audit log keeps it. */
    public static function void(array $pa): array { $u = Auth::require('bookings.manage'); if (($u['role'] ?? '') !== 'owner') throw new HttpError(403, 'Only an owner can void a booking');
        $d = Http::body(); if (($d['confirm'] ?? '') !== 'VOID') throw new HttpError(422, 'Type VOID to confirm'); $cur = self::find($u, (int)$pa['id']);
        self::voidRow((int)$cur['id'], (int)$u['id'], mb_substr((string)($d['reason'] ?? ''), 0, 200)); return ['booking' => self::detail($u, (int)$cur['id'])]; }
    public static function voidRow(int $id, int $uid, string $reason): void { $cur = Db::one('SELECT id, status, reference, confirmation_number FROM bookings WHERE id=?', [$id]); if (!$cur) return;
        $num = (string)$cur['confirmation_number']; $new = $num === '' || strpos($num, 'VOID-') === 0 ? $num : mb_substr('VOID-' . $num . '-' . $id, 0, 60);
        Db::exec("UPDATE bookings SET status='cancelled', cancelled_at=COALESCE(cancelled_at, UTC_TIMESTAMP()), cancel_reason=?, confirmation_number=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?", [mb_substr('Voided' . ($reason !== '' ? ': ' . $reason : ''), 0, 255), $new, $id]);
        if ($cur['status'] !== 'cancelled') try { CommissionController::onBookingCancelled($id, $uid); } catch (\Throwable $e) { error_log('[LTI void] ' . $e->getMessage()); }
        Audit::log($uid, 'booking.voided', 'booking', $id, ['reference' => $cur['reference'], 'confirmationNumber' => $num, 'reason' => $reason]);
        self::logChanges($id, $uid, ['status' => [$cur['status'], 'cancelled'], 'confirmation_number' => [$num, $new]]); }
    public static function cancel(array $pa): array {
        $u = Auth::require('bookings.manage'); $cur = self::find($u, (int)$pa['id']); if ($cur['status'] === 'cancelled') throw new HttpError(409, 'Already cancelled');
        $d = Http::body(); Db::tx(function () use ($d, $cur, $u) { Db::exec("UPDATE bookings SET status='cancelled', cancelled_at=UTC_TIMESTAMP(), cancel_reason=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?", [Validate::str($d, 'reason', 255), $cur['id']]);
            CommissionController::onBookingCancelled((int)$cur['id'], (int)$u['id']);
            Events::emit('booking.status_changed', 'booking', (int)$cur['id'], (int)$u['id'], 'Booking ' . $cur['reference'] . ' cancelled', ['from' => $cur['status'], 'to' => 'cancelled']); });
        Audit::log((int)$u['id'], 'booking.cancelled', 'booking', $cur['id'], ['reason' => $d['reason'] ?? null]); self::logChanges((int)$cur['id'], (int)$u['id'], ['status' => [$cur['status'], 'cancelled']]);
        return ['booking' => self::detail($u, (int)$cur['id'])];
    }
}
