<?php
declare(strict_types=1);
namespace LTI;
use LTI\Controllers\SettingsController;
/**
 * 1.11.45: "Protection, discounts and credits". Every field is filled from the uploaded Viking PDFs (guest or agency statement, Pre-Purchased
 * Items / shipboard credits page, Viking invoice) or, for the LTI credits, from the LTI rules in Settings, and remembers where its value came
 * from. A value typed on the review screen or in Edit booking always wins ("Typed here").
 */
final class Credits {
    /* 1.11.62: sbcSilver is the "Silver beverage package and gratuities" line printed on the Viking invoice or statement. It is read from the
     * PDFs only and stays null when they do not print it (it has no LTI rule). */
    const FIELDS = ['tripMate', 'achPct', 'sbcViking', 'sbcSilver', 'sbcCode', 'sbcLti', 'sbcOnboard', 'sbcFcv'];
    const RULES = ['sbcLti' => 'lti_rule_sbc', 'sbcOnboard' => 'lti_rule_onboard', 'sbcFcv' => 'lti_rule_fcv'];
    const RULE_LABELS = ['sbcLti' => 'LTI shipboard credit', 'sbcOnboard' => 'New onboard booking credit', 'sbcFcv' => 'LTI FCV (Luxury Travel Institute Feature Cruise Venture)'];
    const NOT_FOUND = 'Not found in the uploaded PDFs';

    /** A rule from Settings, with every key present. Off and 0 until someone turns it on. */
    public static function rule(string $field): array {
        $d = ['enabled' => false, 'amount' => 0.0, 'per' => 'booking', 'folders' => [], 'minFare' => 0.0, 'cruise' => '', 'sailFrom' => '', 'sailTo' => ''];
        $v = json_decode(SettingsController::get_(self::RULES[$field] ?? '', ''), true); if (!is_array($v)) return $d;
        return ['enabled' => !empty($v['enabled']), 'amount' => is_numeric($v['amount'] ?? null) ? max(0.0, round((float)$v['amount'], 2)) : 0.0,
            'per' => in_array($v['per'] ?? '', ['booking', 'guest', 'stateroom'], true) ? $v['per'] : 'booking',
            'folders' => array_values(array_intersect((array)($v['folders'] ?? []), ['RIVERS', 'OCEANS', 'EXPEDITIONS'])),
            'minFare' => is_numeric($v['minFare'] ?? null) ? max(0.0, (float)$v['minFare']) : 0.0, 'cruise' => mb_substr(trim((string)($v['cruise'] ?? '')), 0, 120),
            'sailFrom' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($v['sailFrom'] ?? '')) ? $v['sailFrom'] : '', 'sailTo' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($v['sailTo'] ?? '')) ? $v['sailTo'] : ''];
    }
    public static function rules(): array { $o = []; foreach (self::RULES as $f => $k) $o[$f] = self::rule($f) + ['label' => self::RULE_LABELS[$f]]; return $o; }
    public static function saveRules(array $in, int $uid): array {
        foreach (self::RULES as $f => $k) { if (!isset($in[$f]) || !is_array($in[$f])) continue; $x = $in[$f];
            $v = ['enabled' => !empty($x['enabled']), 'amount' => is_numeric($x['amount'] ?? null) ? max(0, round((float)$x['amount'], 2)) : 0, 'per' => in_array($x['per'] ?? '', ['booking', 'guest', 'stateroom'], true) ? $x['per'] : 'booking',
                'folders' => array_values(array_intersect((array)($x['folders'] ?? []), ['RIVERS', 'OCEANS', 'EXPEDITIONS'])), 'minFare' => is_numeric($x['minFare'] ?? null) ? max(0, (float)$x['minFare']) : 0,
                'cruise' => mb_substr(trim((string)($x['cruise'] ?? '')), 0, 120), 'sailFrom' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($x['sailFrom'] ?? '')) ? $x['sailFrom'] : '', 'sailTo' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($x['sailTo'] ?? '')) ? $x['sailTo'] : ''];
            Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_by=VALUES(updated_by), updated_at=VALUES(updated_at)', [$k, json_encode($v), $uid]);
            Audit::log($uid, 'settings.credit_rule_changed', 'settings', null, ['rule' => $k] + $v); }
        return self::rules(); }
    /** What a rule gives this booking, or null when it is off or a condition does not match. ctx: folder, guests, fare, cruise, sail. */
    public static function ruleAmount(string $field, array $ctx): ?float { $r = self::rule($field); if (!$r['enabled'] || $r['amount'] <= 0) return null;
        if ($r['folders'] && !in_array((string)($ctx['folder'] ?? ''), $r['folders'], true)) return null;
        if ($r['minFare'] > 0 && (float)($ctx['fare'] ?? 0) < $r['minFare']) return null;
        if ($r['cruise'] !== '' && mb_stripos((string)($ctx['cruise'] ?? ''), $r['cruise']) === false) return null;
        $sail = (string)($ctx['sail'] ?? ''); if (($r['sailFrom'] !== '' && ($sail === '' || $sail < $r['sailFrom'])) || ($r['sailTo'] !== '' && ($sail === '' || $sail > $r['sailTo']))) return null;
        $n = $r['per'] === 'guest' ? max(1, (int)($ctx['guests'] ?? 1)) : 1; return round($r['amount'] * $n, 2); }
    private static function num($v): ?float { return is_numeric($v) && (float)$v > 0 ? round((float)$v, 2) : null; }

    /**
     * The fields from the uploaded documents. $st = statement, $pp = Pre-Purchased Items, $inv = Viking invoice credits.
     * Returns [values, src, detail]; detail holds the per-guest breakdown, applied/remaining, the promo and the fare codes.
     */
    public static function fromDocs(?array $st, ?array $pp, ?array $inv, array $edits, array $ctx): array {
        $v = array_fill_keys(self::FIELDS, null); $src = array_fill_keys(self::FIELDS, null); $v['sbcCode'] = '';
        $stName = $st ? (($st['copy'] ?? '') === 'agency' ? 'agency statement' : 'guest statement') : '';
        // TripMate: the statement only
        if ($st && in_array($st['tripMate'] ?? null, ['bought', 'declined'], true)) { $v['tripMate'] = $st['tripMate']; $src['tripMate'] = $stName; }
        if ($st && self::num($st['achPct'] ?? null) !== null) { $v['achPct'] = min(10.0, (float)$st['achPct']); $src['achPct'] = $stName; }
        // Viking shipboard credit and promo: Pre-Purchased Items first, then the statement, then the invoice
        foreach ([[$pp, 'Pre-Purchased Items PDF'], [$st, $stName], [$inv, 'Viking invoice']] as [$d, $name]) { if (!$d) continue;
            if ($v['sbcViking'] === null && self::num($d['sbcViking'] ?? null) !== null) { $v['sbcViking'] = self::num($d['sbcViking']); $src['sbcViking'] = $name; }
            if ($v['sbcCode'] === '' && trim((string)($d['sbcCode'] ?? '')) !== '') { $v['sbcCode'] = mb_substr(preg_replace('/[^A-Z0-9-]/', '', strtoupper((string)$d['sbcCode'])), 0, 40); $src['sbcCode'] = $name; } }
        // 1.11.62: the Silver beverage package and gratuities line: the statement first, then the Viking invoice
        foreach ([[$st, $stName], [$inv, 'Viking invoice'], [$pp, 'Pre-Purchased Items PDF']] as [$d, $name]) { if (!$d) continue;
            if ($v['sbcSilver'] === null && self::num($d['sbcSilver'] ?? null) !== null) { $v['sbcSilver'] = self::num($d['sbcSilver']); $src['sbcSilver'] = $name; } }
        // LTI credits: a line on the PDFs, else the LTI rule
        foreach (['sbcLti', 'sbcOnboard', 'sbcFcv'] as $k) { foreach ([[$st, $stName], [$inv, 'Viking invoice'], [$pp, 'Pre-Purchased Items PDF']] as [$d, $name])
                if ($d && $v[$k] === null && self::num($d[$k] ?? null) !== null) { $v[$k] = self::num($d[$k]); $src[$k] = $name; }
            if ($v[$k] === null && ($a = self::ruleAmount($k, $ctx)) !== null) { $v[$k] = $a; $src[$k] = 'LTI rule'; } }
        // typed on the review screen
        $map = ['tripMate' => 'tripMate', 'achPct' => 'achPct', 'sbcViking' => 'sbcViking', 'sbcSilver' => 'sbcSilver', 'sbcCode' => 'sbcCode', 'sbcLti' => 'sbcLti', 'sbcOnboard' => 'sbcOnboard', 'sbcFcv' => 'sbcFcv'];
        foreach ($map as $ek => $k) if (array_key_exists($ek, $edits)) { $x = $edits[$ek];
            $v[$k] = $k === 'tripMate' ? (in_array($x, ['bought', 'declined'], true) ? $x : null) : ($k === 'sbcCode' ? mb_substr(trim((string)$x), 0, 40) : ($k === 'achPct' ? (self::num($x) !== null ? min(10.0, self::num($x)) : null) : self::num($x))); $src[$k] = 'Typed here'; }
        $promo = $pp['sbcPromo'] ?? ($st['sbcPromo'] ?? ($inv['sbcPromo'] ?? null));
        $detail = ['tripMateGuests' => array_values(array_map(function ($g) { return ['name' => mb_substr((string)($g['name'] ?? ''), 0, 120), 'status' => in_array($g['status'] ?? null, ['bought', 'declined'], true) ? $g['status'] : null, 'amount' => self::num($g['amount'] ?? null)]; }, array_slice((array)($st['tripMateGuests'] ?? []), 0, 12))),
            'promo' => is_array($promo) ? ['code' => mb_substr((string)($promo['code'] ?? ''), 0, 40), 'description' => mb_substr((string)($promo['description'] ?? ''), 0, 160), 'shared' => isset($promo['shared']) ? (bool)$promo['shared'] : null, 'complimentary' => isset($promo['complimentary']) ? (bool)$promo['complimentary'] : null] : null,
            'fareCodes' => array_values(array_slice(array_map(function ($x) { return mb_substr((string)$x, 0, 60); }, (array)($st['fareCodes'] ?? [])), 0, 10)),
            'sbcApplied' => $pp ? (is_numeric($pp['sbcApplied'] ?? null) ? round((float)$pp['sbcApplied'], 2) : null) : null, 'sbcRemaining' => $pp ? (is_numeric($pp['sbcRemaining'] ?? null) ? round((float)$pp['sbcRemaining'], 2) : null) : null,
            'sbcPurchased' => $pp ? (is_numeric($pp['sbcPurchased'] ?? null) ? round((float)$pp['sbcPurchased'], 2) : null) : null, 'statusAsOf' => $pp && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($pp['statusAsOf'] ?? '')) ? $pp['statusAsOf'] : null,
            'sbcGuests' => $pp ? array_values(array_map(function ($g) { return ['name' => mb_substr((string)($g['name'] ?? ''), 0, 120), 'eligible' => is_numeric($g['eligible'] ?? null) ? (float)$g['eligible'] : null, 'applied' => is_numeric($g['applied'] ?? null) ? (float)$g['applied'] : null, 'remaining' => is_numeric($g['remaining'] ?? null) ? (float)$g['remaining'] : null, 'purchased' => is_numeric($g['purchased'] ?? null) ? (float)$g['purchased'] : null]; }, array_slice((array)($pp['guests'] ?? []), 0, 12))) : []];
        foreach (self::FIELDS as $k) if ($src[$k] === null && ($v[$k] === null || $v[$k] === '')) $src[$k] = self::NOT_FOUND;
        return [$v, $src, $detail]; }
}
