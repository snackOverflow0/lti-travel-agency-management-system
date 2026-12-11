<?php
declare(strict_types=1);
namespace LTI;
use PDO;
final class Db {
    private static ?PDO $pdo = null;
    private static ?array $schema = null; private static bool $schemaDirty = false;
    /** Does a column / table exist? Lets pages fall back safely before "Apply database updates" is clicked.
     *  information_schema lookups are slow on shared MySQL hosts, so answers are kept in storage/cache/schema.json for 10 minutes
     *  (cleared whenever database updates are applied). */
    private static function schemaFile(): string { return LTI_APP . '/storage/cache/schema.json'; }
    private static function schemaGet(string $k, string $sql, array $p): bool {
        if (self::$schema === null) { $f = self::schemaFile(); $d = is_file($f) && filemtime($f) > time() - 600 ? json_decode((string)@file_get_contents($f), true) : null; self::$schema = is_array($d) ? $d : []; }
        if (!array_key_exists($k, self::$schema)) { self::$schema[$k] = self::one($sql, $p) !== null; if (!self::$schemaDirty) { self::$schemaDirty = true; register_shutdown_function([self::class, 'schemaSave']); } }
        return self::$schema[$k]; }
    public static function schemaSave(): void { $f = self::schemaFile(); $dir = dirname($f); if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if (is_dir($dir) && is_writable($dir)) { $tmp = $f . '.' . getmypid(); if (@file_put_contents($tmp, json_encode(self::$schema)) !== false) @rename($tmp, $f); } }
    public static function clearSchemaCache(): void { self::$schema = []; @unlink(self::schemaFile()); }
    public static function hasColumn(string $t, string $c): bool { return self::schemaGet("c:$t.$c", 'SELECT 1 x FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?', [$t, $c]); }
    public static function hasTable(string $t): bool { return self::schemaGet("t:$t", 'SELECT 1 x FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', [$t]); }
    public static float $ms = 0.0; public static int $n = 0; // time spent in the database during this request (for Server-Timing)
    public static function pdo(): PDO {
        if (self::$pdo === null) {
            $c = $GLOBALS['LTI_CFG']['db'];
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], (int)($c['port'] ?? 3306), $c['name']);
            self::$pdo = new PDO($dsn, $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false] + (!empty($c['persistent']) ? [PDO::ATTR_PERSISTENT => true] : []));
            self::$pdo->exec("SET time_zone = '+00:00'");
        }
        return self::$pdo;
    }
    /** After a write, the shared host's database proxy may send the next SELECT to a replica that has not caught up, so a row
     *  saved a moment ago reads as "not found" (the save itself worked). Reads after a write in the same request therefore run
     *  inside a short transaction, which such proxies always send to the primary server. */
    private static bool $wrote = false;
    private static function fresh(callable $fn) { $pdo = self::pdo(); if (!self::$wrote || $pdo->inTransaction()) return $fn();
        $pdo->beginTransaction(); try { $r = $fn(); $pdo->commit(); return $r; } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; } }
    public static function one(string $sql, array $p = []): ?array { if (self::$wrote) return self::fresh(function () use ($sql, $p) { return self::oneRaw($sql, $p); }); return self::oneRaw($sql, $p); }
    public static function all(string $sql, array $p = []): array { if (self::$wrote) return self::fresh(function () use ($sql, $p) { return self::allRaw($sql, $p); }); return self::allRaw($sql, $p); }
    private static function oneRaw(string $sql, array $p = []): ?array { $t = microtime(true); $s = self::pdo()->prepare($sql); $s->execute($p); $r = $s->fetch(); self::$ms += (microtime(true) - $t) * 1000; self::$n++; return $r === false ? null : $r; }
    private static function allRaw(string $sql, array $p = []): array { $t = microtime(true); $s = self::pdo()->prepare($sql); $s->execute($p); $r = $s->fetchAll(); self::$ms += (microtime(true) - $t) * 1000; self::$n++; return $r; }
    public static function exec(string $sql, array $p = []): int { if (!preg_match('/^\s*(SELECT|SET|SHOW)\b/i', $sql)) self::$wrote = true; $t = microtime(true); $s = self::pdo()->prepare($sql); $s->execute($p); $c = $s->rowCount(); self::$ms += (microtime(true) - $t) * 1000; self::$n++; return $c; }
    public static function insert(string $sql, array $p = []): int { self::exec($sql, $p); return (int)self::pdo()->lastInsertId(); }
    public static function tx(callable $fn) { $pdo = self::pdo(); $pdo->beginTransaction(); try { $r = $fn(); $pdo->commit(); return $r; } catch (\Throwable $e) { $pdo->rollBack(); throw $e; } }
}
