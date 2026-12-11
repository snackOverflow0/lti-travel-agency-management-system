<?php
declare(strict_types=1);
namespace LTI;
/** Encrypts small secrets (the mailbox password) before they are stored in the database.
 *  Key: config.php 'app_key' (base64, 32 bytes) when set, otherwise derived from the database credentials in config.php.
 *  config.php never leaves the server, so a database dump alone does not reveal the password.
 *  If the key changes (new app_key or database password), saved secrets can't be read and must be entered again. */
final class Secret {
    private static function key(): string {
        $cfg = $GLOBALS['LTI_CFG'] ?? []; $k = (string)($cfg['app_key'] ?? '');
        if ($k !== '') { $raw = base64_decode($k, true); if ($raw !== false && strlen($raw) >= 32) return substr($raw, 0, 32); return hash('sha256', $k, true); }
        $db = $cfg['db'] ?? []; return hash('sha256', 'lti-secret-v1|' . ($db['host'] ?? '') . '|' . ($db['name'] ?? '') . '|' . ($db['user'] ?? '') . '|' . ($db['pass'] ?? ''), true);
    }
    public static function seal(string $plain): string {
        if ($plain === '') return '';
        if (function_exists('sodium_crypto_secretbox')) { $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); return 's1:' . base64_encode($n . sodium_crypto_secretbox($plain, $n, self::key())); }
        $iv = random_bytes(12); $tag = ''; $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) throw new \RuntimeException('Encryption is not available on this server');
        return 'o1:' . base64_encode($iv . $tag . $ct);
    }
    /** Returns '' when the value can't be decrypted. */
    public static function open(string $sealed): string {
        if ($sealed === '') return '';
        $p = substr($sealed, 0, 3); $raw = base64_decode(substr($sealed, 3), true); if ($raw === false) return '';
        if ($p === 's1:' && function_exists('sodium_crypto_secretbox_open')) { $n = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); $r = @sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $n, self::key()); return $r === false ? '' : $r; }
        if ($p === 'o1:') { $r = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16)); return $r === false ? '' : $r; }
        return '';
    }
}
