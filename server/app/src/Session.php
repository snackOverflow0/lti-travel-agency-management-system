<?php
declare(strict_types=1);
namespace LTI;
final class Session {
    public static function start(): void {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $c = $GLOBALS['LTI_CFG']['session'];
        $https = Http::isHttps(); // same proxy-aware check as the API (Render, load balancers)
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name($c['name'] ?? 'LTISESS');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
        // Private session folder (not the host's shared temp folder, whose clean-up can stall requests for a minute).
        // Clean-up runs in the scheduler (Session::gc), never during a staff request. Falls back to the default if not writable.
        $dir = LTI_APP . '/storage/sessions'; if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if (is_dir($dir) && is_writable($dir)) { session_save_path($dir); ini_set('session.gc_probability', '0'); session_set_save_handler(new SessionFiles($dir), true); }
        session_start();
        $now = time();
        if (!empty($_SESSION['uid'])) {
            $idle = self::idleMinutes() * 60; $abs = (int)($c['absolute_hours'] ?? 12) * 3600;
            if ($now - (int)($_SESSION['last'] ?? 0) > $idle || $now - (int)($_SESSION['born'] ?? 0) > $abs) { self::destroy(); session_start(); }
        }
        if ($now - (int)($_SESSION['last'] ?? 0) >= 60) $_SESSION['last'] = $now; // write the session at most once a minute, not on every request
    }
    /** 1.11.19: the owner can lengthen the idle sign-out in Back office › Agency details (30 min to 4 hours); otherwise config.php decides. */
    const IDLE_OPTIONS = [30, 60, 120, 240];
    public static function idleMinutes(): int { static $m = null; if ($m !== null) return $m; $m = (int)($GLOBALS['LTI_CFG']['session']['idle_minutes'] ?? 30);
        try { $r = Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='session_idle_minutes'"); if ($r && in_array((int)$r['v'], self::IDLE_OPTIONS, true)) $m = (int)$r['v']; } catch (\Throwable $x) { } return $m; }
    public static function login(int $uid): void { session_regenerate_id(true); $_SESSION = ['uid' => $uid, 'born' => time(), 'last' => time(), 'csrf' => bin2hex(random_bytes(32))]; }
    /** Remove expired session files at most once an hour (called by the scheduler). */
    public static function gc(): int { $dir = LTI_APP . '/storage/sessions'; if (!is_dir($dir)) return 0; $mark = $dir . '/.gc';
        if (is_file($mark) && filemtime($mark) > time() - 3600) return 0; @touch($mark);
        $max = ((int)($GLOBALS['LTI_CFG']['session']['absolute_hours'] ?? 12) + 1) * 3600; $n = 0;
        foreach (glob($dir . '/sess_*') ?: [] as $f) if (@filemtime($f) < time() - $max && @unlink($f)) $n++; return $n; }
    public static function destroy(): void {
        if (session_status() !== PHP_SESSION_ACTIVE) @session_start(); // the lock may already have been released
        $_SESSION = [];
        if (ini_get('session.use_cookies')) { $p = session_get_cookie_params(); setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']); }
        session_destroy();
    }
    public static function csrf(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
    public static function checkCsrf(): void {
        $t = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!is_string($t) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) throw new HttpError(403, 'Invalid or missing CSRF token');
    }
}
