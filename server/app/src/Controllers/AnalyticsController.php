<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Db, Workflow};
/**
 * Dashboard analytics calculated from recorded data only (no sample figures).
 * Every query is limited to what the signed-in user may see:
 *  - trips / bookings: TripController::scope (trips.view)
 *  - commission: finance.view (own commissions only unless finance.reconcile)
 *  - receivables: finance.view, FinDoc scope
 * Money is reported in the agency reporting currency; amounts in other currencies are counted separately, never mixed.
 */
final class AnalyticsController {
    private static function d(string $date, string $mod): string { return (new \DateTime($date))->modify($mod)->format('Y-m-d'); }
    private static function money($v): float { return round((float)($v ?? 0), 2); }

    public static function dashboard(): array {
        $u = Auth::require('trips.view'); $uid = (int)$u['id'];
        $today = Workflow::agencyToday();
        $period = (string)($_GET['period'] ?? 'ytd'); if (!in_array($period, ['mtd', 'qtd', 'ytd', '12m'], true)) $period = 'ytd';
        $y = (int)substr($today, 0, 4); $m = (int)substr($today, 5, 2);
        if ($period === 'mtd') $from = sprintf('%04d-%02d-01', $y, $m);
        elseif ($period === 'qtd') $from = sprintf('%04d-%02d-01', $y, intdiv($m - 1, 3) * 3 + 1);
        elseif ($period === 'ytd') $from = sprintf('%04d-01-01', $y);
        else $from = self::d(sprintf('%04d-%02d-01', $y, $m), '-11 months');
        $days = (int)(new \DateTime($from))->diff(new \DateTime($today))->days;
        $prevTo = self::d($from, '-1 day'); $prevFrom = self::d($prevTo, '-' . $days . ' days');
        $ccy = Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='reporting_currency'")['v'] ?? 'USD';
        [$tw, $tp] = TripController::scope($u);
        $finance = Auth::can('finance.view');
        $bk = "FROM bookings b JOIN trips t ON t.id=b.trip_id LEFT JOIN suppliers s ON s.id=b.supplier_id WHERE b.status<>'cancelled' AND t.deleted_at IS NULL AND $tw";
        $inCcy = ' AND b.currency=?';

        // Booked sales: bookings booked in the period, in the reporting currency. The booking date is the one copied from Tern or the
        // supplier statement (details_json bookedOn / bookingDate) when there is one, else the day the booking was added to LTI.
        $det = Db::hasColumn('bookings', 'details_json');
        $rows = Db::all("SELECT b.id, b.amount, b.commission_expected, b.currency, DATE(b.created_at) cd" . ($det ? ', b.details_json' : '') . " $bk", $tp);
        $bookedOn = function (array $r): string { if (!empty($r['details_json'])) { $d = json_decode((string)$r['details_json'], true) ?: []; foreach (['bookedOn', 'bookingDate'] as $k) if (!empty($d[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d[$k])) return (string)$d[$k]; } return (string)$r['cd']; };
        foreach ($rows as &$r) $r['bd'] = $bookedOn($r); unset($r);
        $sales = function (string $a, string $b) use ($rows, $ccy) { $o = ['n' => 0, 'v' => 0.0, 'c' => 0.0]; foreach ($rows as $r) if ($r['currency'] === $ccy && $r['bd'] >= $a && $r['bd'] <= $b) { $o['n']++; $o['v'] += (float)$r['amount']; $o['c'] += (float)$r['commission_expected']; } return $o; };
        $cur = $sales($from, $today); $prev = $sales($prevFrom, $prevTo);
        // bookings booked in the current period (any currency): mix, top suppliers and the advisor leaderboard use the same booking date
        $inPeriod = []; foreach ($rows as $r) if ($r['bd'] >= $from && $r['bd'] <= $today) $inPeriod[] = (int)$r['id'];
        $pIds = $inPeriod ? ' AND b.id IN (' . implode(',', $inPeriod) . ')' : ' AND 1=0';
        $other = 0; foreach ($rows as $r) if ($r['currency'] !== $ccy && $r['bd'] >= $from && $r['bd'] <= $today) $other++;

        // 12-month trend (booked month), always the trailing 12 months so the chart is comparable across periods.
        $start = self::d(sprintf('%04d-%02d-01', $y, $m), '-11 months'); $months = [];
        for ($i = 0; $i < 12; $i++) { $k = substr(self::d($start, "+$i months"), 0, 7); $months[$k] = ['month' => $k, 'sales' => 0.0, 'bookings' => 0, 'commission' => 0.0, 'received' => 0.0]; }
        foreach ($rows as $r) { $mo = substr($r['bd'], 0, 7); if ($r['currency'] === $ccy && isset($months[$mo])) { $months[$mo]['sales'] += (float)$r['amount']; $months[$mo]['bookings']++; $months[$mo]['commission'] += (float)$r['commission_expected']; } }
        foreach ($months as &$mm) { $mm['sales'] = self::money($mm['sales']); $mm['commission'] = self::money($mm['commission']); } unset($mm);

        // Commission (finance only): expected on bookings travelling in the period, receipts recorded in the period.
        $commission = null;
        if ($finance && Db::hasTable('commission_receipts') && Db::hasColumn('commissions', 'reversed_at')) {
            $cmw = Auth::can('finance.reconcile') ? '1=1' : 'cm.advisor_id=' . $uid;
            // expected: the commission record when there is one, else the estimate on the booking (most bookings have no record until money comes in)
            $bw = Auth::can('finance.reconcile') ? '1=1' : 'COALESCE(cm.advisor_id, b.agent_id, t.owner_id)=' . $uid;
            /* 1.11.54: expected commission on the same bookings as Sales volume (booked in the period), Viking or not. Before, it used the travel date
               (this year to a year from now), so a booking travelling later (e.g. a Micato safari) was in Sales but not in Commission. */
            $exp = Db::one("SELECT COALESCE(SUM(CASE WHEN cm.id IS NOT NULL THEN cm.expected + cm.adjustments_total ELSE b.commission_expected END),0) v FROM bookings b JOIN trips t ON t.id=b.trip_id AND t.deleted_at IS NULL LEFT JOIN commissions cm ON cm.booking_id=b.id
                WHERE $bw AND b.status<>'cancelled' AND (cm.id IS NULL OR cm.reversed_at IS NULL) AND b.currency=?" . $pIds, [$ccy]);
            $rec = Db::one("SELECT COALESCE(SUM(r.amount),0) v FROM commission_receipts r JOIN commissions cm ON cm.id=r.commission_id JOIN bookings b ON b.id=cm.booking_id JOIN trips t ON t.id=b.trip_id AND t.deleted_at IS NULL WHERE $cmw AND r.status='recorded' AND cm.reversed_at IS NULL AND b.status<>'cancelled' AND cm.currency=? AND r.received_on BETWEEN ? AND ?", [$ccy, $from, gmdate('Y-m-d', time() + 14 * 3600)]); /* 1.11.54: today in any time zone */
            $open = Db::one("SELECT COALESCE(SUM(GREATEST(CASE WHEN cm.id IS NOT NULL THEN cm.expected + cm.adjustments_total - cm.received ELSE b.commission_expected END,0)),0) v FROM bookings b JOIN trips t ON t.id=b.trip_id AND t.deleted_at IS NULL LEFT JOIN commissions cm ON cm.booking_id=b.id
                WHERE $bw AND b.status<>'cancelled' AND (cm.id IS NULL OR cm.reversed_at IS NULL) AND COALESCE(cm.currency, b.currency)=?", [$ccy]);
            foreach (Db::all("SELECT DATE_FORMAT(r.received_on,'%Y-%m') mo, SUM(r.amount) v FROM commission_receipts r JOIN commissions cm ON cm.id=r.commission_id JOIN bookings b ON b.id=cm.booking_id JOIN trips t ON t.id=b.trip_id AND t.deleted_at IS NULL WHERE $cmw AND r.status='recorded' AND cm.reversed_at IS NULL AND b.status<>'cancelled' AND cm.currency=? AND r.received_on >= ? GROUP BY mo", [$ccy, $start]) as $r)
                if (isset($months[$r['mo']])) $months[$r['mo']]['received'] = self::money($r['v']);
            $commission = ['expected' => self::money($exp['v']), 'received' => self::money($rec['v']), 'outstanding' => self::money($open['v'])];
        }

        // Receivables (finance only): open invoice balances today.
        $receivables = null;
        if ($finance && Db::hasColumn('invoices', 'balance')) {
            [$iw, $ip] = \LTI\FinDoc::scopeSql($u, 'i');
            $r = Db::one("SELECT COUNT(*) n, COALESCE(SUM(i.balance),0) v, COALESCE(SUM(CASE WHEN i.due_date < ? THEN i.balance ELSE 0 END),0) overdue, SUM(i.due_date BETWEEN ? AND ?) due30
                FROM invoices i LEFT JOIN trips t ON t.id=i.trip_id LEFT JOIN contacts c ON c.id=i.contact_id WHERE $iw AND (t.id IS NULL OR t.deleted_at IS NULL) AND i.status IN ('issued','partially_paid') AND i.balance > 0 AND i.currency=?", array_merge([$today, $today, self::d($today, '+30 days')], $ip, [$ccy]));
            $paid = Db::one("SELECT COALESCE(SUM(p.amount),0) v FROM payments p JOIN invoices i ON i.id=p.invoice_id LEFT JOIN trips t ON t.id=i.trip_id LEFT JOIN contacts c ON c.id=i.contact_id WHERE $iw AND (t.id IS NULL OR t.deleted_at IS NULL) AND p.status='recorded' AND i.currency=? AND p.received_on BETWEEN ? AND ?", array_merge($ip, [$ccy, $from, gmdate('Y-m-d', time() + 14 * 3600)]));
            $receivables = ['open' => self::money($r['v']), 'overdue' => self::money($r['overdue']), 'invoices' => (int)$r['n'], 'dueIn30Days' => (int)$r['due30'], 'collected' => self::money($paid['v'])];
        }

        // Pipeline: open trips by stage.
        $tbase = "FROM trips t WHERE t.deleted_at IS NULL AND t.archived_at IS NULL AND t.trip_type IN ('standard','group') AND $tw";
        $stages = ['Inquiry' => 0, 'Planning' => 0, 'Proposal' => 0, 'Approved' => 0, 'Booked' => 0, 'Traveling' => 0];
        foreach (Db::all("SELECT t.status, COUNT(*) n $tbase GROUP BY t.status", $tp) as $r) if (isset($stages[$r['status']])) $stages[$r['status']] = (int)$r['n'];
        $tr = Db::one("SELECT SUM(t.status='Traveling') traveling, SUM(t.start_date BETWEEN ? AND ? AND t.status NOT IN ('Cancelled','Archived','Traveled')) departing,
            SUM(DATE(t.created_at) BETWEEN ? AND ?) created, SUM(DATE(t.created_at) BETWEEN ? AND ? AND t.status IN ('Booked','Traveling','Traveled')) won $tbase", array_merge([$today, self::d($today, '+30 days'), $from, $today, $from, $today], $tp));

        // Mix by supplier category and top suppliers (period, reporting currency).
        $mix = array_map(function ($r) { return ['category' => $r['cat'] ?: 'Uncategorised', 'bookings' => (int)$r['n'], 'sales' => self::money($r['v'])]; },
            Db::all("SELECT COALESCE(NULLIF(s.category,''), b.booking_type) cat, COUNT(*) n, SUM(b.amount) v $bk$inCcy$pIds GROUP BY cat ORDER BY v DESC LIMIT 6", array_merge($tp, [$ccy])));
        $suppliers = array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name'], 'preferred' => (bool)$r['is_preferred'], 'bookings' => (int)$r['n'], 'sales' => self::money($r['v'])]; },
            Db::all("SELECT s.id, s.name, s.is_preferred, COUNT(*) n, SUM(b.amount) v $bk$inCcy AND s.id IS NOT NULL$pIds GROUP BY s.id, s.name, s.is_preferred ORDER BY v DESC LIMIT 5", array_merge($tp, [$ccy])));

        // Advisor leaderboard: only for people who may see everyone's trips.
        $advisors = [];
        if (Auth::can('trips.view_all')) $advisors = array_map(function ($r) { return ['name' => $r['full_name'] ?: 'Unassigned', 'bookings' => (int)$r['n'], 'sales' => self::money($r['v'])]; },
            Db::all("SELECT u.full_name, COUNT(*) n, SUM(b.amount) v FROM bookings b JOIN trips t ON t.id=b.trip_id LEFT JOIN users u ON u.id=COALESCE(b.agent_id, t.owner_id)
                WHERE b.status<>'cancelled' AND t.deleted_at IS NULL AND b.currency=?$pIds GROUP BY u.full_name ORDER BY v DESC LIMIT 5", [$ccy]));

        // Upcoming departures with client and booked value.
        $upcoming = array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => $r['name'], 'client' => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')), 'startDate' => $r['start_date'], 'endDate' => $r['end_date'], 'status' => $r['status'], 'value' => self::money($r['v'])]; },
            Db::all("SELECT t.id, t.name, t.start_date, t.end_date, t.status, c.first_name, c.last_name, (SELECT COALESCE(SUM(b.amount),0) FROM bookings b WHERE b.trip_id=t.id AND b.status<>'cancelled') v
                FROM trips t LEFT JOIN contacts c ON c.id=t.primary_contact_id WHERE t.deleted_at IS NULL AND t.archived_at IS NULL AND t.trip_type IN ('standard','group') AND $tw
                AND (t.status='Traveling' OR (t.start_date >= ? AND t.status NOT IN ('Cancelled','Archived','Traveled'))) ORDER BY (t.status='Traveling') DESC, t.start_date LIMIT 20", array_merge($tp, [$today])));

        // My open tasks (everyone's for tasks.view_all).
        $tw2 = Auth::can('tasks.view_all') ? '1=1' : 'k.assigned_to=' . $uid;
        $tasks = array_map(function ($r) use ($today) { return ['id' => (int)$r['id'], 'title' => $r['title'], 'dueDate' => $r['due_date'], 'priority' => $r['priority'], 'assignee' => $r['full_name'], 'trip' => $r['trip'], 'overdue' => $r['due_date'] !== null && $r['due_date'] < $today]; },
            Db::all("SELECT k.id, k.title, k.due_date, k.priority, u.full_name, t.name trip FROM tasks k LEFT JOIN users u ON u.id=k.assigned_to LEFT JOIN trips t ON t.id=k.trip_id
                WHERE $tw2 AND k.status IN ('todo','in_progress','blocked') ORDER BY (k.due_date IS NULL), k.due_date, FIELD(k.priority,'urgent','high','normal','low') LIMIT 20"));
        $taskCounts = Db::one("SELECT COUNT(*) n, SUM(k.due_date < ?) overdue FROM tasks k WHERE $tw2 AND k.status IN ('todo','in_progress','blocked')", [$today]);
        $leads = (int)Db::one("SELECT COUNT(*) n FROM contacts c WHERE c.deleted_at IS NULL AND c.contact_type='lead' AND DATE(c.created_at) BETWEEN ? AND ?", [$from, $today])['n'];

        // Payments due: final payment dates read from supplier statements (bookings.details_json), next 120 days and up to 14 days late.
        $due = [];
        if (Db::hasColumn('bookings', 'details_json')) foreach (Db::all("SELECT b.id, b.trip_id, b.confirmation_number, b.currency, b.details_json, t.name trip, c.first_name, c.last_name FROM bookings b JOIN trips t ON t.id=b.trip_id LEFT JOIN contacts c ON c.id=t.primary_contact_id
                WHERE b.details_json IS NOT NULL AND b.status<>'cancelled' AND t.deleted_at IS NULL AND t.status NOT IN ('Archived','Cancelled')" . (Db::hasColumn('trips', 'archived_at') ? ' AND t.archived_at IS NULL' : '') . " AND $tw", $tp) as $r) { $d = json_decode((string)$r['details_json'], true) ?: []; $fd = (string)($d['finalPaymentDate'] ?? '');
            if ($fd === '' || $fd < self::d($today, '-14 days') || $fd > self::d($today, '+120 days') || (isset($d['balance']) && (float)$d['balance'] <= 0)) continue;
            $due[] = ['tripId' => (int)$r['trip_id'], 'trip' => $r['trip'], 'client' => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')), 'dueDate' => $fd, 'amount' => isset($d['balance']) ? (float)$d['balance'] : null, 'currency' => $r['currency'], 'confirmation' => $r['confirmation_number'], 'overdue' => $fd < $today]; }
        usort($due, function ($a, $b) { return strcmp($a['dueDate'], $b['dueDate']); });
        // This week (Sunday to Saturday): departures, returns, tasks due and scheduled emails per day.
        $ws = date('Y-m-d', strtotime($today . ' -' . (int)date('w', strtotime($today)) . ' days')); $we = self::d($ws, '+6 days'); $week = [];
        for ($i = 0; $i < 7; $i++) { $dd = self::d($ws, "+$i days"); $week[$dd] = ['date' => $dd, 'departures' => [], 'returns' => [], 'tasks' => 0, 'emails' => 0]; }
        foreach (Db::all("SELECT t.name, t.start_date, t.end_date FROM trips t WHERE t.deleted_at IS NULL AND t.status NOT IN ('Cancelled','Archived') AND $tw AND (t.start_date BETWEEN ? AND ? OR t.end_date BETWEEN ? AND ?)", array_merge($tp, [$ws, $we, $ws, $we])) as $r) {
            if (isset($week[$r['start_date']])) $week[$r['start_date']]['departures'][] = $r['name']; if ($r['end_date'] && isset($week[$r['end_date']])) $week[$r['end_date']]['returns'][] = $r['name']; }
        foreach (Db::all("SELECT k.due_date d, COUNT(*) n FROM tasks k WHERE $tw2 AND k.status IN ('todo','in_progress','blocked') AND k.due_date BETWEEN ? AND ? GROUP BY k.due_date", [$ws, $we]) as $r) if (isset($week[$r['d']])) $week[$r['d']]['tasks'] = (int)$r['n'];
        if (Db::hasColumn('emails', 'scheduled_at')) foreach (Db::all("SELECT DATE(e.scheduled_at) d, COUNT(*) n FROM emails e WHERE e.status='queued' AND e.scheduled_at BETWEEN ? AND ? GROUP BY DATE(e.scheduled_at)", [$ws . ' 00:00:00', $we . ' 23:59:59']) as $r) if (isset($week[$r['d']])) $week[$r['d']]['emails'] = (int)$r['n'];

        $n = (int)$cur['n']; $created = (int)$tr['created'];
        return ['asOf' => $today, 'period' => $period, 'from' => $from, 'to' => $today, 'currency' => $ccy, 'otherCurrencyBookings' => $other,
            'kpis' => ['bookedSales' => self::money($cur['v']), 'bookedSalesPrev' => self::money($prev['v']), 'bookings' => $n, 'bookingsPrev' => (int)$prev['n'],
                'avgBooking' => $n ? self::money($cur['v'] / $n) : 0.0, 'commissionOnSales' => self::money($cur['c']),
                'traveling' => (int)$tr['traveling'], 'departingIn30Days' => (int)$tr['departing'], 'openTrips' => array_sum($stages),
                'tripsCreated' => $created, 'tripsWon' => (int)$tr['won'], 'conversion' => $created ? round((int)$tr['won'] / $created * 100, 1) : null, 'newLeads' => $leads],
            'commission' => $commission, 'receivables' => $receivables, 'trend' => array_values($months),
            'pipeline' => array_map(function ($k, $v) { return ['stage' => $k, 'trips' => $v]; }, array_keys($stages), $stages),
            'mix' => $mix, 'topSuppliers' => $suppliers, 'advisors' => $advisors, 'upcoming' => $upcoming, 'paymentsDue' => array_slice($due, 0, 20), 'week' => array_values($week), 'user' => ['name' => (string)$u['full_name']],
            'tasks' => ['open' => (int)$taskCounts['n'], 'overdue' => (int)$taskCounts['overdue'], 'items' => $tasks]];
    }
}
