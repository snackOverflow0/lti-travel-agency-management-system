<?php
declare(strict_types=1);
namespace LTI;
/**
 * Lock-free file session storage.
 * PHP's built-in file handler holds an exclusive lock on the session file for the whole request, so a slow or stalled
 * request makes every other request from the same browser wait (the audit measured ~30 s waits). This handler never
 * locks: reads are plain file reads and writes are atomic (temp file + rename), so concurrent requests never block.
 * It uses the same file names (sess_<id>) and format as PHP's handler, so existing sign-ins keep working.
 */
final class SessionFiles implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface {
    private string $dir;
    public function __construct(string $dir) { $this->dir = rtrim($dir, '/\\'); }
    private function path(string $id): ?string { return preg_match('/^[A-Za-z0-9,\-]{22,256}$/', $id) ? $this->dir . '/sess_' . $id : null; }
    public function open($path, $name): bool { return is_dir($this->dir); }
    public function close(): bool { return true; }
    #[\ReturnTypeWillChange]
    public function read($id) { $p = $this->path((string)$id); if ($p === null || !is_file($p)) return ''; $d = @file_get_contents($p); return $d === false ? '' : $d; }
    public function write($id, $data): bool {
        $p = $this->path((string)$id); if ($p === null) return false;
        $tmp = $p . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, (string)$data) === false) return false;
        @chmod($tmp, 0600);
        if (!@rename($tmp, $p)) { @unlink($tmp); return false; }
        return true;
    }
    public function destroy($id): bool { $p = $this->path((string)$id); if ($p !== null && is_file($p)) @unlink($p); return true; }
    #[\ReturnTypeWillChange]
    public function gc($max) { return 0; } // expired files are removed by Session::gc() from the scheduler
    public function validateId($id): bool { $p = $this->path((string)$id); return $p !== null && is_file($p); }
    public function updateTimestamp($id, $data): bool { $p = $this->path((string)$id); return $p !== null && is_file($p) && @touch($p); }
}
