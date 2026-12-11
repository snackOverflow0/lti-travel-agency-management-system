<?php
declare(strict_types=1);
namespace LTI;
/** One-time automatic import of the agency's "LTI import" sheets (lti_app/data/import/*.csv), run by the scheduler in batches.
 *  Order: contacts, suppliers, trips, bookings, itinerary days, automations. Resumes where it stopped; duplicates are skipped by DataImport.
 *  Itinerary templates and automation templates are always imported whole (grouped), never split across batches. */
final class AutoImport {
    const TYPES = ['contacts', 'suppliers', 'trips', 'bookings', 'itinerary_days', 'automations'];
    const KEY = 'data_import_state';
    private static function state(): array { $r = Db::one('SELECT setting_value FROM app_settings WHERE setting_key=?', [self::KEY]); return $r ? (json_decode((string)$r['setting_value'], true) ?: []) : []; }
    private static function save(array $s): void { Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=UTC_TIMESTAMP()', [self::KEY, json_encode($s)]); }
    public static function csv(string $file): array { return self::rows($file); }
    private static function rows(string $file): array { $out = []; $h = @fopen($file, 'r'); if (!$h) return [];
        $head = fgetcsv($h, 0, ',', '"', ''); if (!$head) return []; $head = array_map(fn($x) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$x)), $head); $n = 1;
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) { $n++; if (!array_filter($r, fn($c) => trim((string)$c) !== '')) continue; $o = ['_row' => $n]; foreach ($head as $i => $k) $o[$k] = $r[$i] ?? ''; $out[] = $o; }
        fclose($h); return $out; }
    private static function units(string $type, array $rows): array { if (!in_array($type, ['itinerary_days', 'automations'], true)) return $rows; $g = [];
        foreach ($rows as $r) { $k = ($type === 'automations' ? ($r['Folder'] ?? '') . '|' : '') . (trim((string)($r['Template ID'] ?? '')) !== '' ? 'tern#' . trim((string)$r['Template ID']) : ($r['Template name'] ?? '')); if (!isset($g[$k])) $g[$k] = ['Template name' => $r['Template name'] ?? '', 'Folder' => $r['Folder'] ?? '', 'Previous name' => $r['Previous name'] ?? '', 'Template ID' => trim((string)($r['Template ID'] ?? '')), '_row' => $r['_row'], 'items' => []]; $g[$k]['items'][] = $r; }
        return array_values($g); }
    public static function owner(): ?int { $u = Db::one("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE LOWER(TRIM(u.full_name))='chloe sy' AND r.is_staff=1 AND u.is_active=1 ORDER BY u.id LIMIT 1")
            ?: Db::one("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code='owner' AND u.is_active=1 ORDER BY u.id LIMIT 1"); return $u ? (int)$u['id'] : null; }
    /** Process up to $budget rows (counting every itinerary or automation row inside a template). Returns the state. */
    public static function tick(int $budget = 1500): array { $dir = LTI_APP . '/data/import'; if (array_key_exists('auto_import', $GLOBALS['LTI_CFG'] ?? []) && !$GLOBALS['LTI_CFG']['auto_import']) return ['skipped' => 'disabled in config']; if (!is_dir($dir) || !Db::hasColumn('bookings', 'source_key')) return ['skipped' => true];
        $s = self::state(); if (!empty($s['finished'])) return $s; $owner = self::owner(); if (!$owner) return ['waiting' => 'no staff account yet'];
        $used = 0; $t0 = microtime(true);
        foreach (self::TYPES as $type) { $file = "$dir/$type.csv"; $st = $s[$type] ?? ['done' => 0, 'total' => null, 'added' => 0, 'existing' => 0, 'problems' => 0];
            if (!is_file($file)) { $st['total'] = 0; $s[$type] = $st; continue; }
            $units = self::units($type, self::rows($file)); $st['total'] = count($units); if ($st['done'] >= $st['total']) { $s[$type] = $st; continue; }
            while ($st['done'] < $st['total'] && $used < $budget && microtime(true) - $t0 < 15) { $batch = []; $size = 0;
                for ($i = $st['done']; $i < $st['total'] && $size < 300; $i++) { $batch[] = $units[$i]; $size += isset($units[$i]['items']) ? count($units[$i]['items']) : 1; }
                $r = DataImport::run($type, $batch, $owner, $owner, false); $st['done'] += count($batch); $used += $size;
                $st['added'] += $r['added']; $st['existing'] += $r['existing']; $st['problems'] += count($r['problems']);
                if ($r['problems']) error_log('[LTI] data import ' . $type . ': ' . json_encode(array_slice($r['problems'], 0, 3))); }
            $s[$type] = $st; self::save($s); if ($st['done'] < $st['total']) return $s; }
        $s['finished'] = gmdate('c'); self::save($s); return $s; }
    /** 1.11.29: one-time import of the itinerary files in data/import/extra/ (Ocean, River, Expedition and American Cruise Lines templates).
     *  Runs a batch per scheduler tick, keeps its own progress per file, and never repeats a finished file. Existing templates are refreshed, never duplicated. */
    public static function extras(int $budget = 1500): array { $dir = LTI_APP . '/data/import/extra'; if (!is_dir($dir)) return ['skipped' => true];
        if (array_key_exists('auto_import', $GLOBALS['LTI_CFG'] ?? []) && !$GLOBALS['LTI_CFG']['auto_import']) return ['skipped' => 'disabled in config'];
        $key = 'data_import_extra'; $r = Db::one('SELECT setting_value FROM app_settings WHERE setting_key=?', [$key]); $s = $r ? (json_decode((string)$r['setting_value'], true) ?: []) : [];
        $owner = self::owner(); if (!$owner) return ['waiting' => 'no staff account yet']; $used = 0; $t0 = microtime(true);
        foreach (glob($dir . '/itinerary_days_*.csv') ?: [] as $file) { $name = basename($file); $st = $s[$name] ?? ['done' => 0, 'total' => null, 'added' => 0, 'existing' => 0, 'problems' => 0];
            if (!empty($st['finished'])) continue; $units = self::units('itinerary_days', self::rows($file)); $st['total'] = count($units);
            while ($st['done'] < $st['total'] && $used < $budget && microtime(true) - $t0 < 15) { $batch = []; $size = 0;
                for ($i = $st['done']; $i < $st['total'] && $size < 300; $i++) { $batch[] = $units[$i]; $size += count($units[$i]['items'] ?? [1]); }
                $res = DataImport::run('itinerary_days', $batch, $owner, $owner, false); $st['done'] += count($batch); $used += $size;
                $st['added'] += $res['added']; $st['existing'] += $res['existing']; $st['problems'] += count($res['problems']); if ($res['problems']) error_log('[LTI] extra import ' . $name . ': ' . json_encode(array_slice($res['problems'], 0, 3))); }
            if ($st['done'] >= $st['total']) $st['finished'] = gmdate('c'); $s[$name] = $st;
            Db::exec('INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=UTC_TIMESTAMP()', [$key, json_encode($s)]);
            if (empty($st['finished'])) break; }
        return $s; }
}
