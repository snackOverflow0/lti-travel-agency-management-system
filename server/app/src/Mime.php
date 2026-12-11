<?php
declare(strict_types=1);
namespace LTI;

/** Small MIME reader for mail LTI reads over IMAP (1.11.11, tidy 1.11.12): splits a raw message into its text parts and turns it into readable text. */
final class Mime {
    /** @return array<int,array{0:string,1:string}> [content-type, decoded body], HTML parts first */
    public static function parts(string $raw): array {
        $raw = str_replace("\r\n", "\n", $raw);
        if (preg_match('/^(!doctype|html[\s>])/i', ltrim($raw))) $raw = '<' . ltrim($raw); // rows saved before 1.11.11 lost their first "<"
        $head = ''; $body = $raw;
        if (preg_match('/^[A-Za-z-]+:\s/', $raw) && ($p = strpos($raw, "\n\n")) !== false) { $head = substr($raw, 0, $p); $body = substr($raw, $p + 2); }
        $boundaries = [];
        if (preg_match_all('/boundary="?([^";\s]+)"?/i', $raw, $m)) $boundaries = array_unique($m[1]);
        if (!$boundaries && preg_match_all('/^-?--([A-Za-z0-9\'()+_,.\/:=?-]{8,70})\s*$/m', $body, $m2)) $boundaries = array_unique(array_map(function ($b) { return preg_replace('/--$/', '', $b); }, $m2[1]));
        $out = [];
        if ($boundaries) {
            $chunks = [$body];
            foreach ($boundaries as $b) { $next = []; foreach ($chunks as $c) foreach (explode('--' . $b, $c) as $piece) $next[] = $piece; $chunks = $next; }
            foreach ($chunks as $c) {
                $c = ltrim($c, "-\n"); if (($p = strpos($c, "\n\n")) === false) continue;
                $h = substr($c, 0, $p); $b = substr($c, $p + 2);
                if (!preg_match('/Content-Type:\s*([^;\s]+)/i', $h, $t)) continue; if (stripos($t[1], 'multipart') !== false || stripos($t[1], 'text') === false) continue;
                if (preg_match('/Content-Disposition:\s*attachment/i', $h)) continue;
                $cte = preg_match('/Content-Transfer-Encoding:\s*(\S+)/i', $h, $e) ? strtolower($e[1]) : '';
                $out[] = [strtolower($t[1]), self::decode($b, $cte, $h)];
            }
        }
        if (!$out) { $cte = preg_match('/Content-Transfer-Encoding:\s*(\S+)/i', $head, $e) ? strtolower($e[1]) : (preg_match('/=\n|=3D|=20\n/i', $body) ? 'quoted-printable' : '');
            $type = preg_match('/Content-Type:\s*([^;\s]+)/i', $head, $t) ? strtolower($t[1]) : (preg_match('/<(html|body|table|div|p|br)[\s>\/]/i', $body) ? 'text/html' : 'text/plain');
            $out[] = [$type, self::decode($body, $cte, $head)]; }
        usort($out, function ($a, $b) { return (stripos($b[0], 'html') !== false) <=> (stripos($a[0], 'html') !== false); });
        return $out;
    }
    public static function decode(string $b, string $cte, string $h): string {
        if ($cte === 'quoted-printable') $b = quoted_printable_decode(str_replace("\n", "\r\n", $b));
        elseif ($cte === 'base64') { $d = base64_decode(preg_replace('/\s+/', '', $b), true); if ($d !== false) $b = $d; }
        $b = str_replace("\r\n", "\n", $b);
        $cs = preg_match('/charset="?([A-Za-z0-9_-]+)/i', $h, $m) ? strtoupper($m[1]) : '';
        if ($cs && $cs !== 'UTF-8' && $cs !== 'US-ASCII') { $c = @mb_convert_encoding($b, 'UTF-8', $cs); if (is_string($c)) $b = $c; }
        elseif (!mb_check_encoding($b, 'UTF-8')) $b = mb_convert_encoding($b, 'UTF-8', 'ISO-8859-1');
        return $b;
    }
    /** HTML to plain text: table rows become "label: value" lines, paragraphs and line breaks are kept, code and styles are dropped. */
    public static function htmlToText(string $html): string {
        $t = preg_replace('#<(head|style|script|title)\b[^>]*>.*?</\1>#is', '', $html);
        $t = preg_replace('#<!--.*?-->#s', '', $t);
        $t = preg_replace_callback('#<tr[^>]*>(.*?)</tr>#is', function ($m) {               // table rows: "Label: value", header rows dropped
            if (!preg_match_all('#<t([dh])[^>]*>(.*?)</t[dh]>#is', $m[1], $c)) return $m[0];
            if (!in_array('d', array_map('strtolower', $c[1]), true)) return '';
            $cells = array_map(function ($x) { return trim(html_entity_decode(strip_tags(preg_replace('#<br\s*/?>#i', "\n", $x)), ENT_QUOTES | ENT_HTML5, 'UTF-8')); }, $c[2]);
            if (count($cells) === 2) { $l = $cells[0]; if (preg_match('/^[a-z_]+([A-Z][a-z]+)*$/', $l)) $l = ucfirst(strtolower(trim(preg_replace('/([A-Z])/', ' $1', str_replace('_', ' ', $l))))); return $l . ': ' . $cells[1] . "\n"; }
            return implode(' · ', $cells) . "\n"; }, $t);
        $t = preg_replace('#<br\s*/?>#i', "\n", $t);
        $t = preg_replace('#</(p|div|tr|li|h[1-6]|table|blockquote)>#i', "\n", $t);
        $t = preg_replace('#<li[^>]*>#i', '• ', $t);
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace("/[ \t\x{00A0}]+/u", ' ', $t);
        $t = preg_replace("/ *\n */", "\n", $t);
        return trim(preg_replace("/\n{3,}/", "\n\n", $t));
    }
    /** Readable text for a raw message or a stored body: the plain-text part when it says something, otherwise the HTML part as text. */
    /** Removes what isn't the message: IMAP protocol lines that 1.11.10 saved at the end, and FormSubmit's sponsor footer. */
    public static function tidy(string $t): string {
        $t = preg_replace('/(\n\s*\)\s*)?\n[a-z]\d+ OK [^\n]*\s*$/i', '', $t);
        $t = preg_replace('/\n\s*\)\s*$/', '', $t);
        $t = preg_replace('/\n\s*Sponsor\s*\n.*FormSubmit Team\s*$/is', '', $t);
        $t = preg_replace('/\n\s*Your friends from,?\s*\n\s*FormSubmit Team\s*$/is', '', $t);
        return trim($t);
    }
    public static function readable(string $raw): string {
        $parts = self::parts($raw); $plain = null; $html = null;
        foreach ($parts as [$type, $body]) { if (stripos($type, 'html') !== false) { $html = $html ?? $body; } else { $plain = $plain ?? $body; } }
        $plainT = $plain !== null ? trim(preg_replace("/\n{3,}/", "\n\n", $plain)) : '';
        if ($plainT !== '' && (mb_strlen($plainT) >= 40 || $html === null)) return self::tidy($plainT);
        if ($html !== null) return self::tidy(self::htmlToText($html));
        return self::tidy($plainT);
    }
    /** Does a stored body look like raw mail source (MIME parts, quoted-printable or HTML) rather than readable text? */
    public static function looksRaw(string $body): bool {
        return (bool)preg_match('/^-{2,3}[A-Za-z0-9_=.-]{8,}\s*$|Content-Type:|Content-Transfer-Encoding:|=3D|<\/?(html|body|table|div|td|p)[\s>]|^!doctype|^html[\s>]/im', $body);
    }
}
