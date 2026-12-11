<?php
declare(strict_types=1);
namespace LTI;
use LTI\Controllers\{BookingController, SettingsController};
/** 1.11.41 (first live as a hotfix): each advisor's default share of the agency commission (users.advisor_share_pct; NULL = agency default).
 * Order used for a booking: share set on the booking itself > advisor's default > commission rule / agency default. */
final class AdvisorShares {
  public static function ready(): bool { return Db::hasColumn('users', 'advisor_share_pct'); }
  public static function forUser(?int $uid): ?float {
    if (!$uid || !self::ready()) return null;
    $r = Db::one('SELECT advisor_share_pct v FROM users WHERE id=?', [$uid]);
    return ($r && $r['v'] !== null) ? (float)$r['v'] : null; }
  /** Advisor default for a booking that has no commission record yet (used for the split shown on the booking). */
  public static function forBooking(int $bookingId): ?float {
    $r = Db::one('SELECT agent_id FROM bookings WHERE id=?', [$bookingId]);
    return self::forUser($r && $r['agent_id'] ? (int)$r['agent_id'] : null); }
  /** Share to use when a commission is calculated from a rule: booking's own share, else the advisor's default, else null (keep the rule's). */
  public static function forCalculation(array $b, array $d, ?array $ex): ?float {
    $ov = isset($b['details_json']) ? BookingController::shareOverride((string)$b['details_json']) : null;
    if ($ov !== null) return $ov;
    $adv = !empty($d['advisorId']) ? (int)$d['advisorId'] : (($ex && $ex['advisor_id']) ? (int)$ex['advisor_id'] : (!empty($b['agent_id']) ? (int)$b['agent_id'] : null));
    return self::forUser($adv); }
  public static function list(): array {
    Auth::require('finance.view');
    $col = self::ready() ? 'u.advisor_share_pct' : 'NULL';
    $rows = Db::all("SELECT u.id, u.full_name, $col advisor_share_pct FROM users u JOIN roles r ON r.id=u.role_id WHERE r.is_staff=1 ORDER BY u.full_name");
    return ['agencyDefault' => (float)SettingsController::advisorSharePct(), 'canEdit' => Auth::can('finance.reconcile'),
      'items' => array_map(function ($r) { return ['id' => (int)$r['id'], 'name' => $r['full_name'], 'advisorSharePct' => $r['advisor_share_pct'] === null ? null : (float)$r['advisor_share_pct']]; }, $rows)]; }
  public static function update(array $pa): array {
    $u = Auth::require('finance.reconcile'); $d = Http::body(); $v = $d['advisorSharePct'] ?? null;
    if ($v === '' || $v === null) $val = null;
    else { if (!is_numeric($v) || (float)$v < 0 || (float)$v > 100) throw new HttpError(422, 'Enter a share between 0 and 100', ['advisorSharePct' => 'Enter 0 to 100']); $val = round((float)$v, 4); }
    if (!self::ready()) { Db::exec('ALTER TABLE users ADD COLUMN advisor_share_pct DECIMAL(7,4) NULL DEFAULT NULL'); Db::clearSchemaCache(); } // first use on a server without the column
    $t = Db::one('SELECT u.id, u.advisor_share_pct FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND r.is_staff=1', [(int)$pa['id']]);
    if (!$t) throw new HttpError(404, 'Staff member not found');
    Db::exec('UPDATE users SET advisor_share_pct=? WHERE id=?', [$val, (int)$t['id']]);
    FinAudit::log((int)$u['id'], 'advisor_share.updated', 'user', (int)$t['id'], ['advisorSharePct' => $t['advisor_share_pct']], ['advisorSharePct' => $val]);
    return self::list(); }
}
