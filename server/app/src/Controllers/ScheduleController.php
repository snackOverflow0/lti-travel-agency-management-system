<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Db, Http, HttpError, Audit};
/** Payment schedule per booking: In full, Deposit + Final, or Installments. Paid lines are kept when a plan is changed. */
final class ScheduleController {
    private static function booking(array $u, int $id): array { $b = Db::one('SELECT id, trip_id, amount, currency FROM bookings WHERE id=?', [$id]); if (!$b) throw new HttpError(404, 'Booking not found');
        TripController::findRow($u, (int)$b['trip_id']); return $b; } // access to the trip is required
    private static function out(int $bid): array { return array_map(fn($r) => ['id' => (int)$r['id'], 'label' => $r['label'], 'amount' => $r['amount'], 'dueDate' => $r['due_date'], 'status' => $r['status'], 'isDeposit' => (bool)$r['is_deposit']],
        Db::all('SELECT * FROM payment_schedules WHERE booking_id=? AND status<>\'void\' ORDER BY sort_order, due_date, id', [$bid])); }
    public static function get(array $pa): array { $u = Auth::require('trips.view'); $b = self::booking($u, (int)$pa['id']); return ['bookingId' => (int)$b['id'], 'amount' => $b['amount'], 'currency' => $b['currency'], 'lines' => self::out((int)$b['id'])]; }
    public static function set(array $pa): array { $u = Auth::require('bookings.manage'); $b = self::booking($u, (int)$pa['id']); $lines = Http::body()['lines'] ?? null;
        if (!is_array($lines) || count($lines) < 1 || count($lines) > 24) throw new HttpError(422, 'Add between 1 and 24 payments', ['lines' => 'Invalid']); $clean = [];
        foreach ($lines as $i => $l) { $label = trim((string)($l['label'] ?? '')); $amt = $l['amount'] ?? null; $due = (string)($l['dueDate'] ?? '');
            if ($label === '' || mb_strlen($label) > 80) throw new HttpError(422, 'Each payment needs a name (up to 80 characters)', ["lines.$i.label" => 'Required']);
            if (!is_numeric($amt) || (float)$amt <= 0) throw new HttpError(422, 'Each payment needs an amount above zero', ["lines.$i.amount" => 'Invalid']);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || !strtotime($due)) throw new HttpError(422, 'Each payment needs a due date', ["lines.$i.dueDate" => 'Invalid']);
            $clean[] = [$label, round((float)$amt, 2), $due, !empty($l['isDeposit']) ? 1 : 0]; }
        Db::tx(function () use ($b, $clean, $u) { Db::exec("DELETE FROM payment_schedules WHERE booking_id=? AND status='scheduled'", [$b['id']]);
            foreach ($clean as $i => [$label, $amt, $due, $dep]) Db::insert('INSERT INTO payment_schedules (booking_id, trip_id, label, amount, due_date, status, is_deposit, sort_order, created_by) VALUES (?,?,?,?,?,\'scheduled\',?,?,?)', [$b['id'], $b['trip_id'], $label, $amt, $due, $dep, $i, (int)$u['id']]); });
        Audit::log((int)$u['id'], 'booking.schedule_set', 'trip', (int)$b['trip_id'], ['bookingId' => (int)$b['id'], 'lines' => count($clean)]); return self::get($pa); }
    public static function paid(array $pa): array { $u = Auth::require('bookings.manage'); $l = Db::one('SELECT * FROM payment_schedules WHERE id=?', [(int)$pa['id']]); if (!$l || !$l['booking_id']) throw new HttpError(404, 'Payment not found');
        self::booking($u, (int)$l['booking_id']); $to = !empty(Http::body()['undo']) ? 'scheduled' : 'paid'; Db::exec('UPDATE payment_schedules SET status=? WHERE id=?', [$to, $l['id']]);
        Audit::log((int)$u['id'], $to === 'paid' ? 'booking.payment_logged' : 'booking.payment_unlogged', 'trip', (int)$l['trip_id'], ['line' => (int)$l['id'], 'label' => $l['label']]); return self::get(['id' => (int)$l['booking_id']]); }
    public static function upcoming(): array { $u = Auth::require('trips.view'); $tid = (int)($_GET['tripId'] ?? 0); TripController::findRow($u, $tid);
        return ['items' => array_map(fn($r) => ['id' => (int)$r['id'], 'bookingId' => (int)$r['booking_id'], 'booking' => $r['reference'], 'label' => $r['label'], 'amount' => $r['amount'], 'dueDate' => $r['due_date'], 'status' => $r['status']],
            Db::all("SELECT s.*, b.reference FROM payment_schedules s JOIN bookings b ON b.id=s.booking_id WHERE s.trip_id=? AND s.status<>'void' ORDER BY s.due_date, s.id", [$tid]))]; }
}
