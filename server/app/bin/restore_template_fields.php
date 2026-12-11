<?php
declare(strict_types=1);
/**
 * 1.11.30 — put back itinerary template content that the 1.11.29 import dropped (overview, videos, cover/background photos, pricing, notes).
 *
 * Needs a copy of the database from before the 1.11.29 upload, restored into a SEPARATE database (never over the live one).
 * Only fields that are missing now are copied back; days, locations and anything newer are left as they are. Run it once with --dry-run first.
 *
 *   LTI_RESTORE_PASS='backup-db-password' php bin/restore_template_fields.php --host=HOST --db=BACKUP_DB --user=BACKUP_USER [--dry-run]
 */
require dirname(__DIR__) . '/bootstrap.php';
use LTI\Db;
$o = getopt('', ['host:', 'db:', 'user:', 'dry-run']);
if (empty($o['db']) || empty($o['user'])) exit("Usage: LTI_RESTORE_PASS=... php bin/restore_template_fields.php --host=HOST --db=BACKUP_DB --user=BACKUP_USER [--dry-run]\n");
$dry = array_key_exists('dry-run', $o);
$src = new PDO('mysql:host=' . ($o['host'] ?? 'localhost') . ';dbname=' . $o['db'] . ';charset=utf8mb4', $o['user'], (string)getenv('LTI_RESTORE_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$skip = ['days', 'source', 'locations'];
$empty = function ($v) { return $v === null || $v === '' || $v === []; };
$old = []; foreach ($src->query("SELECT id, title, body_json FROM content_templates WHERE kind='itinerary'") as $r) $old[] = $r;
$byId = []; $byTitle = []; foreach ($old as $r) { $byId[(int)$r['id']] = $r; $byTitle[mb_strtolower(trim((string)$r['title']))] = $r; }
$fixed = 0; $fields = 0;
foreach (Db::all("SELECT id, title, body_json FROM content_templates WHERE kind='itinerary' AND status<>'archived'") as $t) {
    $was = $byId[(int)$t['id']] ?? $byTitle[mb_strtolower(trim((string)$t['title']))] ?? null; if (!$was) continue;
    $now = json_decode((string)$t['body_json'], true) ?: []; $then = json_decode((string)$was['body_json'], true) ?: []; $add = [];
    foreach ($then as $k => $v) if (!in_array($k, $skip, true) && !$empty($v) && $empty($now[$k] ?? null)) $add[$k] = $v;
    if (!$add) continue; $fixed++; $fields += count($add);
    echo ($dry ? '[dry run] ' : '') . $t['title'] . ': ' . implode(', ', array_keys($add)) . "\n";
    if (!$dry) Db::exec('UPDATE content_templates SET body_json=?, updated_at=UTC_TIMESTAMP(), version=version+1 WHERE id=?', [json_encode($now + $add, JSON_UNESCAPED_UNICODE), (int)$t['id']]);
}
echo ($dry ? 'Would restore ' : 'Restored ') . "$fields field(s) on $fixed itinerary template(s).\n";
