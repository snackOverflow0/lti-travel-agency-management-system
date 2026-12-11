<?php
declare(strict_types=1);
namespace LTI;
use LTI\Controllers\{TripController, ItineraryController, DocumentController};
/** Itinerary PDF for the client (1.11.29): built from the trip's published itinerary with a small self-contained PDF writer
 *  (standard Helvetica fonts, no extra library). Client-facing content only: internal notes and prices are never included.
 *  The file is stored on the trip as a client document; sending again replaces the previous copy. */
final class ItineraryPdf {
    const W = 612.0, H = 792.0, M = 54.0; // US Letter, 0.75 in margins
    private array $pages = []; private string $cur = ''; private float $y = 0; private string $foot = '';
    private static function enc(string $s): string { $s = str_replace(["\u{2013}", "\u{2014}", "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{2022}", "\u{00A0}"], ['-', '-', "'", "'", '"', '"', '-', ' '], $s);
        $o = @iconv('UTF-8', 'CP1252//TRANSLIT//IGNORE', $s); return $o === false ? preg_replace('/[^\x20-\x7E]/', '', $s) : $o; }
    private static function esc(string $s): string { return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $s); }
    /** Approximate Helvetica width (points) — good enough for wrapping. */
    private static function width(string $s, float $size, bool $bold): float { $w = 0.0; $n = strlen($s);
        for ($i = 0; $i < $n; $i++) { $c = $s[$i]; $w += strpos('iljtfI.,:;|!\' ', $c) !== false ? 0.28 : (strpos('mwMW', $c) !== false ? 0.83 : (ctype_upper($c) || ctype_digit($c) && false ? 0.68 : (ctype_digit($c) ? 0.556 : 0.52))); }
        return $w * $size * ($bold ? 1.06 : 1.0); }
    private function wrap(string $text, float $size, bool $bold, float $maxW): array { $out = [];
        foreach (preg_split('/\n/', $text) as $para) { $words = preg_split('/\s+/', trim($para)); $line = '';
            foreach ($words as $w) { if ($w === '') continue; $try = $line === '' ? $w : $line . ' ' . $w; if (self::width($try, $size, $bold) <= $maxW || $line === '') $line = $try; else { $out[] = $line; $line = $w; } }
            $out[] = $line; }
        return $out; }
    private function newPage(): void { if ($this->cur !== '') $this->pages[] = $this->cur; $this->cur = ''; $this->y = self::H - self::M; }
    private function need(float $h): void { if ($this->y - $h < self::M + 24) $this->newPage(); }
    private function text(string $s, float $size = 10.5, bool $bold = false, array $rgb = [0.09, 0.13, 0.2], float $x = self::M, float $lead = 1.35): void {
        $s = self::enc($s); foreach ($this->wrap($s, $size, $bold, self::W - $x - self::M) as $ln) { $this->need($size * $lead);
            $this->cur .= sprintf("BT /%s %.1f Tf %.3f %.3f %.3f rg %.2f %.2f Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $rgb[0], $rgb[1], $rgb[2], $x, $this->y - $size, self::esc($ln)); $this->y -= $size * $lead; } }
    private function gap(float $h): void { $this->y -= $h; }
    private function rule(): void { $this->need(8); $this->cur .= sprintf("0.85 0.88 0.92 RG 0.6 w %.2f %.2f m %.2f %.2f l S\n", self::M, $this->y - 3, self::W - self::M, $this->y - 3); $this->y -= 10; }
    private function header(string $agency, string $title, string $sub): void {
        $this->cur .= sprintf("0.043 0.122 0.227 rg 0 %.2f %.2f 96 re f\n", self::H - 96, self::W); // navy band
        $this->cur .= sprintf("BT /F2 10 Tf 0.79 0.64 0.29 rg %.2f %.2f Td (%s) Tj ET\n", self::M, self::H - 34, self::esc(self::enc(strtoupper($agency))));
        $t = self::enc($title); $size = self::width($t, 20, true) > self::W - 2 * self::M ? 15 : 20;
        $this->cur .= sprintf("BT /F2 %d Tf 1 1 1 rg %.2f %.2f Td (%s) Tj ET\n", $size, self::M, self::H - 60, self::esc($t));
        $this->cur .= sprintf("BT /F1 10.5 Tf 0.85 0.88 0.92 rg %.2f %.2f Td (%s) Tj ET\n", self::M, self::H - 80, self::esc(self::enc($sub)));
        $this->y = self::H - 96 - 22; }
    private function render(): string { if ($this->cur !== '') { $this->pages[] = $this->cur; $this->cur = ''; }
        $n = count($this->pages); $objs = []; $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $kids = []; foreach ($this->pages as $i => $c) { $pid = 5 + $i * 2; $cid = $pid + 1; $kids[] = "$pid 0 R";
            $foot = sprintf("BT /F1 8.5 Tf 0.45 0.5 0.58 rg %.2f 30 Td (%s) Tj ET\nBT /F1 8.5 Tf 0.45 0.5 0.58 rg %.2f 30 Td (%s) Tj ET\n", self::M, self::esc(self::enc($this->foot)), self::W - self::M - 52, self::esc('Page ' . ($i + 1) . ' of ' . $n));
            $stream = $c . $foot; $objs[$pid] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 " . self::W . ' ' . self::H . "] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents $cid 0 R >>";
            $objs[$cid] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "endstream"; }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $n . ' >>'; ksort($objs);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $off = []; foreach ($objs as $id => $body) { $off[$id] = strlen($pdf); $pdf .= "$id 0 obj\n$body\nendobj\n"; }
        $x = strlen($pdf); $max = max(array_keys($objs)); $pdf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) $pdf .= isset($off[$i]) ? sprintf("%010d 00000 n \n", $off[$i]) : "0000000000 65535 f \n";
        return $pdf . "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n$x\n%%EOF\n"; }
    private static function day(?string $start, int $i): string { if (!$start) return ''; $t = strtotime($start . ' +' . $i . ' days'); return $t ? date('l, F j, Y', $t) : ''; }
    /** POST /trips/{id}/itinerary-pdf → stores the PDF on the trip and returns its document id. */
    public static function create(array $pa): array { $u = Auth::require('trips.view'); $t = TripController::findRow($u, (int)$pa['id']);
        $it = ItineraryController::get(['id' => (int)$t['id']]); $opts = $it['options'] ?? []; $sel = $it['selectedOptionId'] ?? null; $opt = $opts[0] ?? ['days' => []];
        foreach ($opts as $o) if ($sel && (string)$o['id'] === (string)$sel) $opt = $o;
        $b = Db::one("SELECT * FROM bookings WHERE trip_id=? AND status<>'cancelled' ORDER BY (booking_type='cruise') DESC, id DESC LIMIT 1", [(int)$t['id']]); $dj = $b ? (json_decode((string)($b['details_json'] ?? ''), true) ?: []) : [];
        $adv = ScheduleRules::advisor([$dj['advisorId'] ?? null, $b['agent_id'] ?? null, $t['owner_id'] ?? null]); $agency = (string)(Db::one("SELECT setting_value v FROM app_settings WHERE setting_key='agency_name'")['v'] ?? 'Luxury Travel Institute') ?: 'Luxury Travel Institute';
        $client = $t['primary_contact_id'] ? Db::one('SELECT first_name, last_name FROM contacts WHERE id=?', [(int)$t['primary_contact_id']]) : null;
        $p = new self(); $p->newPage(); $p->foot = $agency . ($adv['name'] ? '  |  ' . $adv['name'] : '') . ($adv['phone'] ? '  |  ' . $adv['phone'] : '');
        $dates = ($t['start_date'] ? date('F j, Y', strtotime($t['start_date'])) : '') . ($t['end_date'] ? ' - ' . date('F j, Y', strtotime($t['end_date'])) : '');
        $p->header($agency, (string)$t['name'], trim(($client ? 'Prepared for ' . trim($client['first_name'] . ' ' . $client['last_name']) . '   ' : '') . $dates));
        $facts = array_filter(['Ship' => $dj['ship'] ?? null, 'Cruise' => $dj['cruiseName'] ?? null, 'Stateroom' => trim(($dj['category'] ?? '') . (!empty($dj['stateroom']) ? ' ' . $dj['stateroom'] : '')) ?: null, 'Viking confirmation' => $b['confirmation_number'] ?? null, 'Embarkation' => !empty($dj['embarkPort']) ? $dj['embarkPort'] : null]);
        foreach ($facts as $k => $v) $p->text($k . ': ' . $v, 10.5);
        if ($facts) $p->gap(8);
        $days = $opt['days'] ?? []; if (!$days) $p->text('The day-by-day plan will appear here once your advisor has added it.', 11);
        foreach ($days as $i => $d) { $p->need(40); $p->rule(); $date = self::day($t['start_date'] ?? null, $i);
            $dt = trim((string)($d['t'] ?? '')); $p->text(($dt !== '' ? $dt : 'Day ' . ($i + 1)) . ($date ? '  -  ' . $date : ''), 13, true, [0.043, 0.122, 0.227]);
            foreach (($d['acts'] ?? []) as $a) { $line = trim((($a['time'] ?? '') !== '' ? $a['time'] . '  ' : '') . (string)($a['title'] ?? '')); if ($line === '') continue;
                $p->gap(2); $p->text($line, 11, true, [0.09, 0.13, 0.2], self::M + 10);
                foreach (['loc', 'desc', 'cnote'] as $k) if (trim((string)($a[$k] ?? '')) !== '') $p->text(strip_tags(html_entity_decode((string)$a[$k], ENT_QUOTES)), 10, false, [0.27, 0.33, 0.42], self::M + 10);
                if (trim((string)($a['conf'] ?? '')) !== '') $p->text('Confirmation: ' . $a['conf'], 10, false, [0.27, 0.33, 0.42], self::M + 10); }
            $p->gap(6); }
        $p->gap(10); $p->text('Questions or changes? Contact ' . ($adv['name'] ?: 'your advisor') . ($adv['phone'] ? ' at ' . $adv['phone'] : '') . ($adv['email'] ? ' or ' . $adv['email'] : '') . '.', 10, false, [0.27, 0.33, 0.42]);
        $bytes = $p->render();
        $stored = bin2hex(random_bytes(32)); $sub = gmdate('Y/m'); $dir = DocumentController::storageDir() . '/' . $sub; if (!is_dir($dir)) mkdir($dir, 0750, true);
        if (@file_put_contents("$dir/$stored.pdf", $bytes) === false) throw new HttpError(500, 'Could not store the PDF');
        $name = 'Itinerary - ' . preg_replace('/[^\w .,&()-]+/u', '', (string)$t['name']) . '.pdf';
        Db::exec("UPDATE documents SET deleted_at=UTC_TIMESTAMP() WHERE trip_id=? AND category='travel_documents' AND title LIKE 'Itinerary - %' AND deleted_at IS NULL", [(int)$t['id']]); // one current copy per trip
        $id = Db::insert("INSERT INTO documents (original_name, title, stored_name, mime_type, size_bytes, sha256, category, visibility, trip_id, uploaded_by, created_at, updated_at) VALUES (?,?,?,'application/pdf',?,?,'travel_documents','client',?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())",
            [mb_substr($name, 0, 255), mb_substr(substr($name, 0, -4), 0, 255), "$sub/$stored.pdf", strlen($bytes), hash('sha256', $bytes), (int)$t['id'], (int)$u['id']]);
        Audit::log((int)$u['id'], 'document.uploaded', 'document', $id, ['name' => $name, 'source' => 'itinerary pdf']);
        return ['documentId' => $id, 'name' => $name, 'pages' => count($p->pages), 'bytes' => strlen($bytes)]; }
}
