<?php
declare(strict_types=1);
namespace LTI;
final class Http {
    private static ?array $bodyCache = null;
    const MAX_BODY = 4194304;   // 4 MB: world-voyage itineraries (170 days, 1,100 items) are over 1 MB
    public static function body(): array {
        if (self::$bodyCache !== null) return self::$bodyCache;
        $raw = file_get_contents('php://input') ?: '';
        return self::$bodyCache = self::decodeBody($raw, (string)($_SERVER['HTTP_X_LTI_BODY_ENCODING'] ?? ''));
    }
    /** The web host refuses request bodies over about 1 MB before PHP sees them, so the app sends big saves gzip-compressed
     *  (header X-LTI-Body-Encoding: gzip; a 1.7 MB itinerary becomes about 250 KB). The unpacked size is capped as well. */
    public static function decodeBody(string $raw, string $enc = ''): array {
        if ($raw === '') return [];
        if (strlen($raw) > self::MAX_BODY) throw new HttpError(413, 'Request too large');
        if (strtolower(trim($enc)) === 'gzip') {
            if (!function_exists('gzdecode')) throw new HttpError(415, 'This server cannot read compressed requests');
            $out = @gzdecode($raw, self::MAX_BODY + 1);
            if ($out === false) throw new HttpError(413, 'Compressed request is invalid or too large');
            if (strlen($out) > self::MAX_BODY) throw new HttpError(413, 'Request too large');
            $raw = $out;
        }
        $d = json_decode($raw, true);
        if (!is_array($d)) throw new HttpError(400, 'Invalid JSON body');
        return $d;
    }
    public static function json($data, int $status = 200): void {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        self::securityHeaders();
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    public static function ip(): string {
        if (!empty($GLOBALS['LTI_CFG']['security']['trust_proxy']) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }
    /** Security headers for every API response (JSON, downloads, CSV). */
    public static function securityHeaders(): void {
        if (headers_sent()) return; header_remove('X-Powered-By');
        header('X-Content-Type-Options: nosniff'); header('X-Frame-Options: DENY'); header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; sandbox"); header('Cross-Origin-Resource-Policy: same-origin');
        if (self::isHttps()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
    public static function isHttps(): bool { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' && !empty($GLOBALS['LTI_CFG']['trust_proxy_https'])) || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443; }
}
