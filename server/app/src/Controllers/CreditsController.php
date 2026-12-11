<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Audit, Auth, Credits, Db, Http, HttpError};
/** 1.11.45: the LTI credit rules (Settings) and updating a booking's credits from a Pre-Purchased Items PDF uploaded on its own. */
final class CreditsController {
    public static function rules(): array { Auth::require('bookings.manage'); return ['rules' => Credits::rules()]; }
    public static function saveRules(): array { $u = Auth::require('staff.manage'); return ['rules' => Credits::saveRules((array)(Http::body()['rules'] ?? []), (int)$u['id'])]; }

    private static function booking(array $pp): array { $n = preg_replace('/\D/', '', (string)($pp['bookingNumber'] ?? ''));
        if (($pp['type'] ?? '') !== 'prepurchased' || $n === '') throw new HttpError(422, 'This is not a Viking shipboard credits (Pre-Purchased Items) page');
        $b = Db::one("SELECT b.id, b.trip_id, b.reference, b.details_json, b.currency, t.name trip_name FROM bookings b LEFT JOIN trips t ON t.id=b.trip_id WHERE b.confirmation_number=? ORDER BY (b.status='cancelled'), b.id LIMIT 1", [$n]);
        if (!$b) throw new HttpError(404, 'Booking ' . $n . ' is not in LTI yet. Import its guest statement first.');
        return [$n, $b]; }
    private static function values(array $dj): array { $s = (array)($dj['sbc'] ?? []); $c = (array)($dj['credits'] ?? []);
        return ['sbcViking' => $s['viking'] ?? null, 'sbcCode' => (string)($s['vikingCode'] ?? ''), 'sbcApplied' => $c['sbcApplied'] ?? null, 'sbcRemaining' => $c['sbcRemaining'] ?? null, 'sbcPurchased' => $c['sbcPurchased'] ?? null,
            'statusAsOf' => $c['statusAsOf'] ?? null, 'promo' => isset($c['promo']['description']) ? trim(($c['promo']['code'] ?? '') . ' ' . $c['promo']['description']) : ''] ; }
    /** POST /statements/credits/preview {doc}: old → new values, nothing saved. */
    public static function preview(): array { Auth::require('bookings.manage'); $pp = (array)(Http::body()['doc'] ?? []); [$n, $b] = self::booking($pp);
        $dj = json_decode((string)($b['details_json'] ?? ''), true) ?: []; [, , $det] = Credits::fromDocs(null, $pp, null, [], []);
        $new = ['sbcViking' => is_numeric($pp['sbcViking'] ?? null) ? round((float)$pp['sbcViking'], 2) : null, 'sbcCode' => (string)($pp['sbcCode'] ?? ''), 'sbcApplied' => $det['sbcApplied'], 'sbcRemaining' => $det['sbcRemaining'], 'sbcPurchased' => $det['sbcPurchased'],
            'statusAsOf' => $det['statusAsOf'], 'promo' => $det['promo'] ? trim($det['promo']['code'] . ' ' . $det['promo']['description']) : ''];
        return ['bookingNumber' => $n, 'booking' => ['id' => (int)$b['id'], 'reference' => $b['reference'], 'tripId' => $b['trip_id'] ? (int)$b['trip_id'] : null, 'tripName' => $b['trip_name'], 'currency' => $b['currency']],
            'old' => self::values($dj), 'new' => $new, 'guests' => $det['sbcGuests'], 'promo' => $det['promo']]; }
    /** POST /statements/credits/apply {doc}: only the shipboard credit and promo fields change. */
    public static function apply(): array { $u = Auth::require('bookings.manage'); $pp = (array)(Http::body()['doc'] ?? []); [$n, $b] = self::booking($pp);
        $dj = json_decode((string)($b['details_json'] ?? ''), true) ?: []; $was = self::values($dj); [$v, $src, $det] = Credits::fromDocs(null, $pp, null, [], []);
        $dj['sbc'] = array_merge(['viking' => null, 'vikingCode' => '', 'lti' => null, 'onboard' => null, 'fcv' => null, 'silver' => null], (array)($dj['sbc'] ?? []));
        if ($v['sbcViking'] !== null) $dj['sbc']['viking'] = $v['sbcViking']; if ($v['sbcCode'] !== '') $dj['sbc']['vikingCode'] = $v['sbcCode'];
        $c = (array)($dj['credits'] ?? []); foreach (['promo', 'sbcApplied', 'sbcRemaining', 'sbcPurchased', 'statusAsOf', 'sbcGuests'] as $k) if ($det[$k] !== null && $det[$k] !== []) $c[$k] = $det[$k]; $dj['credits'] = $c;
        $cs = (array)($dj['creditSrc'] ?? []); if ($v['sbcViking'] !== null) $cs['sbcViking'] = 'Pre-Purchased Items PDF'; if ($v['sbcCode'] !== '') $cs['sbcCode'] = 'Pre-Purchased Items PDF'; $dj['creditSrc'] = $cs;
        Db::exec('UPDATE bookings SET details_json=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [json_encode($dj, JSON_UNESCAPED_UNICODE), (int)$b['id']]);
        $now = self::values($dj); $ch = []; foreach ($now as $k => $x) if (json_encode($x) !== json_encode($was[$k] ?? null)) $ch[$k] = [is_scalar($was[$k] ?? null) ? $was[$k] : json_encode($was[$k] ?? null), is_scalar($x) ? $x : json_encode($x)];
        BookingController::logChanges((int)$b['id'], (int)$u['id'], $ch);
        Audit::log((int)$u['id'], 'booking.credits_updated', 'booking', (int)$b['id'], ['bookingNumber' => $n, 'from' => 'Pre-Purchased Items PDF', 'changed' => array_keys($ch)]);
        try { \LTI\AutomationSchedule::reconcileBooking((int)$b['id'], (int)$u['id']); } catch (\Throwable $e0) { } /* 1.11.60: reminders no longer needed are skipped */ 
        return ['bookingId' => (int)$b['id'], 'tripId' => $b['trip_id'] ? (int)$b['trip_id'] : null, 'changed' => array_keys($ch), 'old' => $was, 'new' => $now]; }
}
