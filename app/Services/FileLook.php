<?php

namespace App\Services;

/**
 * Owner 24-12: a table file (orders, sales, bank, marketplace money, listings, stock…) is shown beside what was understood of it BEFORE its own importer gets it.
 * This only looks: nothing is saved and nothing is changed. Every importer keeps its own calculation, checks, saving and undo – it receives the very same file afterwards.
 */
class FileLook
{
    /** The place a file was chosen in (the id of its file box in the screen) → what belongs there. null = the place knows its own columns, only the file itself is checked. */
    public const PLACES = [
        'siFile' => ['SALES', 'ORDERS', 'MONEY'], 'oFileIn' => ['ORDERS', 'SALES'], 'duFile' => ['DS', 'ORDERS', 'SALES', 'SUPPLIER_ORDERS'], 'bkFile' => ['BANK'], 'stFile' => ['MONEY'], 'frF' => ['MONEY', 'AMAZON', 'ORDERS', 'SALES', 'LISTINGS', 'BANK'],
        'arF' => ['AMAZON'], 'liF' => ['LISTINGS'], 'soF' => ['SUPPLIER_ORDERS'], 'tiF' => ['TASKS'], 'oeCsv' => ['HISTORICAL'], 'paEb' => ['ORDERS', 'SALES'], 'paSf' => ['DS', 'SUPPLIER_ORDERS', 'ORDERS', 'SALES'],
        'pfFile' => ['PRODUCTS', 'LISTINGS'], 'psFile' => ['PRODUCTS', 'LISTINGS'], 'obFile' => ['PRODUCTS', 'LISTINGS'], 'whf' => ['WH', 'PRODUCTS'], 'rpFile' => null, 'shF' => null, 'inCf' => null, 'bCyFile' => null, 'g1File' => null, 'g1sFile' => null, 'skSheet' => null, 'cqFile' => null,
    ];
    private const BIG_XLSX = 20000000;      // letters of its tables, unpacked (photos in it do not count)
    private const SHOWN = 200;

    public static function of(string $path, string $name, string $place): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)); $c = []; $n = fn ($x) => number_format((float) $x);
        if ($ext === 'xlsm') $ext = 'xlsx';
        if (! in_array($ext, ['csv', 'txt', 'tsv', 'xlsx', 'xls'], true)) return ['skip' => true];
        if (in_array($ext, ['xlsx', 'xls'], true) && self::weight($path, $ext) > self::BIG_XLSX) return ['skip' => true];      // a very big workbook goes straight to its importer
        try { $sheets = in_array($ext, ['xlsx', 'xls'], true) ? PaperRead::sheets($path) : [['', self::csv($path)]]; } catch (\Throwable $e) { return ['skip' => true]; }
        if (! $sheets || ! array_filter($sheets, fn ($s) => $s[1])) return ['name' => $name, 'is' => null, 'sheets' => [], 'facts' => [], 'checks' => [['ok' => false, 'text' => 'The file is empty.']], 'go' => null];
        $paper = null; $is = self::what($path, $ext, $name, $place, $c, $paper); $goods = null; $main = 0; $best = -1;
        foreach ($sheets as $i => [$t, $g]) { $h = self::head($g); $k = $h === null ? 0 : count($g) - $h; if ($k > $best) { $best = $k; $main = $i; $goods = $h; } }
        $facts = []; if ($paper) {      // a supplier's paper: the sheet and the total that were really read
            foreach ($sheets as $i => [$t]) if ($t === $paper['sheet']) { $main = $i; $goods = $paper['head']; } $c = array_values($c); $facts = array_values(array_filter([$paper['seller'] ? ['Supplier', $paper['seller']] : null, $paper['no'] ? ['Number', $paper['no']] : null, $paper['date'] ? ['Date', $paper['date']] : null, ['Goods lines', $n(count($paper['lines']))], $paper['total'] !== null ? ['Total', trim($paper['cur'] . ' ' . number_format($paper['total'], 2))] : null]));
        } elseif ($goods !== null) self::columns($sheets[$main][1], $goods, $facts, $c); else $c[] = ['ok' => null, 'text' => 'No line with column names was found.'];
        if (in_array($ext, ['xlsx', 'xls'], true) && $best >= 1100) $c[] = ['ok' => null, 'text' => 'Only the first 1,200 rows were looked at here; the importer reads all of them.'];
        if ($b = self::before($name)) $c[] = ['ok' => null, 'text' => 'A file with this name was already loaded on ' . substr($b['at'], 0, 10) . ' (' . $b['kind'] . ($b['shop'] ? ', ' . $b['shop'] : '') . ').'];
        usort($c, fn ($a, $b) => [$a['ok'] === false ? 0 : ($a['ok'] === null ? 1 : 2)] <=> [$b['ok'] === false ? 0 : ($b['ok'] === null ? 1 : 2)]);
        $cut = fn ($v) => is_string($v) ? mb_substr($v, 0, 160) : (is_float($v) ? round($v, 4) : $v);
        return ['name' => $name, 'is' => $is, 'main' => $main, 'facts' => $paper ? $facts : array_merge([['Rows', $n(max(0, $best - 1))]], $facts), 'checks' => $c,
            'sheets' => array_map(fn ($s, $i) => ['name' => $s[0], 'count' => count($s[1]), 'head' => $i === $main ? $goods : null, 'rows' => array_map(fn ($r) => array_map($cut, array_slice($r, 0, 60)), array_slice($s[1], 0, self::SHOWN))], $sheets, array_keys($sheets))];
    }

    /** What kind of file it is, and whether it belongs where it was chosen. */
    private static function what(string $path, string $ext, string $name, string $place, array &$c, ?array &$paper): ?array
    {
        $fits = self::PLACES[$place] ?? null; $b = null;
        try { if ($a = AmazonReports::read($path, $name)) $b = ['target' => 'AMAZON', 'title' => 'Amazon: ' . AmazonReports::KINDS[$a['kind']], 'screen' => '#/amazon-reports', 'score' => 99, 'why' => 'the headings of that Amazon report']; } catch (\Throwable $e) { }
        if (! $b && $ext === 'xlsx' && ($p = $paper = PaperRead::of($path, $ext, ''))) $b = ['target' => 'PAPER', 'title' => 'A supplier\'s paper: ' . $p['kind'], 'screen' => null, 'score' => 95, 'why' => 'its heading and its goods table'];
        $all = $b ? [$b] : []; if (! $b) { try { $r = Importer::recommend($path, $name); $all = array_merge([$r['best']], $r['others']); $b = $all[0]; } catch (\Throwable $e) { } }
        if (! $b) return null;
        if ($fits) foreach ($all as $o) if (in_array($o['target'], $fits, true)) return ['title' => $o['title'], 'why' => $o['why'], 'fits' => true];
        // another place is only named when that is really sure: a paper always, a table when its own layout was recognised
        if ($b['target'] === 'PAPER' || ($fits && $b['score'] >= 90)) { $c[] = ['ok' => false, 'text' => 'This looks like something else: ' . $b['title'] . ' (' . $b['why'] . '). Is it the right file for this place?']; return ['title' => $b['title'], 'why' => $b['why'], 'fits' => false, 'screen' => $b['screen'], 'paper' => $b['target'] === 'PAPER']; }
        return $b['score'] >= 90 ? ['title' => $b['title'], 'why' => $b['why'], 'fits' => null] : null;
    }

    private static function weight(string $path, string $ext): int
    {
        if ($ext === 'xls') return filesize($path) * 3; $z = new \ZipArchive; if ($z->open($path) !== true) return 0; $n = 0;
        for ($i = 0; $i < $z->numFiles; $i++) if (($s = $z->statIndex($i)) && preg_match('~^xl/(worksheets/|sharedStrings)~', $s['name'])) $n += $s['size'];
        $z->close(); return $n;
    }

    private static function before(string $name): ?array
    {
        try { foreach (ImportBook::rows((int) Context::ent()) as $r) if ($r['file'] === $name && $r['status'] !== 'UNDONE') return $r; } catch (\Throwable $e) { }
        return null;
    }

    /** A CSV / text table with its own separator, in readable letters. */
    private static function csv(string $path): array
    {
        $t = (string) file_get_contents($path); if (str_starts_with($t, "\xFF\xFE")) $t = mb_convert_encoding(substr($t, 2), 'UTF-8', 'UTF-16LE'); elseif (str_starts_with($t, "\xEF\xBB\xBF")) $t = substr($t, 3);
        if (! mb_check_encoding($t, 'UTF-8')) $t = mb_convert_encoding($t, 'UTF-8', 'Windows-1252');
        $top = implode("\n", array_slice(preg_split('/\R/', substr($t, 0, 20000)), 0, 15)); $sep = ','; $m = -1; foreach ([',', "\t", ';', '|'] as $s) if (($k = substr_count($top, $s)) > $m) { $m = $k; $sep = $s; }
        $fh = fopen('php://temp', 'r+'); fwrite($fh, $t); rewind($fh); unset($t); $g = [];
        while (count($g) < 200000 && ($r = fgetcsv($fh, 0, $sep, '"', '')) !== false) $g[] = $r === [null] ? [] : array_map(fn ($v) => $v === null || trim($v) === '' ? null : $v, $r);
        fclose($fh); while ($g && ! array_filter(end($g), fn ($v) => $v !== null)) array_pop($g);
        return $g;
    }

    /** The line with the column names: the first of the fullest text lines near the top. */
    private static function head(array $g): ?int
    {
        $s = []; foreach (array_slice($g, 0, 25) as $i => $r) $s[$i] = count(array_filter($r, fn ($v) => is_string($v) && preg_match('/\p{L}/u', $v) && mb_strlen($v) < 60 && ! preg_match('/^\d{4}-\d\d/', $v)));
        if (! $s || ($m = max($s)) < 2) return null; foreach ($s as $i => $k) if ($k >= $m * 0.8) return $i;
        return null;
    }

    /** Dates, amounts, order numbers: what can be counted, and what Excel has spoilt. */
    private static function columns(array $g, int $h, array &$facts, array &$c): void
    {
        $rows = array_values(array_filter(array_slice($g, $h + 1), fn ($r) => count(array_filter($r, fn ($v) => $v !== null)) >= 2)); $N = count($rows); if (! $N) { $c[] = ['ok' => false, 'text' => 'There are column names but no lines under them.']; return; }
        $n = fn ($x) => number_format((float) $x); $bad = $err = $odd = 0; $badIn = []; $money = []; $dates = null; $order = null;
        foreach ($g[$h] as $j => $name) { $k = trim(preg_replace('/[\s_]+/u', ' ', mb_strtolower((string) $name))); if ($k === '') continue; $v = array_values(array_filter(array_map(fn ($r) => $r[$j] ?? null, $rows), fn ($x) => $x !== null)); if (! $v) continue;
            $id = preg_match('/order|sku|track|item (number|id)|asin|ean|upc|barcode|transaction id|reference|phone/u', $k) && ! preg_match('/date|total|amount|qty|quantity|status/u', $k);
            foreach ($v as $x) { if (! is_string($x)) continue; if ($id && preg_match('/^\s*\d(?:[.,]\d+)?E\+?\d{1,2}\s*$/i', $x)) { $bad++; $badIn[(string) $name] = true; } elseif (preg_match('/^#(REF|N\/A|VALUE|NAME|DIV\/0)[!?]?/', $x)) $err++; elseif (str_contains($x, "\u{FFFD}")) $odd++; }
            if ($order === null && preg_match('/^order[- ]?(number|id|no\.?|ref(erence)?)$/u', $k)) $order = count(array_unique(array_map('strval', $v)));
            if ($dates === null && preg_match('/date|^time$|^posted/u', $k) && ! preg_match('/up ?date|by|estimated|expected|due/u', $k)) $dates = self::dates($v, (string) $name, $c);
            if (count($money) < 4 && preg_match('/total|amount|net|gross|paid (in|out)|debit|credit|sold for/u', $k) && ! preg_match('/balance|rate|%|currency|unit|per |number|id$|type|network|internet/u', $k)) { $x = array_map(fn ($y) => self::money($y), $v); $ok = array_filter($x, fn ($y) => $y !== null); if (count($ok) >= count($v) * 0.9) $money[] = [trim((string) $name), number_format(array_sum($ok), 2)]; } }
        if ($order !== null) $facts[] = ['Different orders', $n($order)]; if ($dates) $facts[] = ['Dates', $dates]; foreach ($money as $m) $facts[] = ['Sum of “' . $m[0] . '”', $m[1]];
        if ($bad) $c[] = ['ok' => false, 'text' => $n($bad) . ' long number(s) are spoilt by Excel (like 1.23E+11) in ' . implode(', ', array_slice(array_keys($badIn), 0, 3)) . '. Download the file again and do not open it in Excel before loading it.'];
        if ($err) $c[] = ['ok' => false, 'text' => $n($err) . ' cell(s) hold an Excel error (#N/A, #REF! …).']; if ($odd) $c[] = ['ok' => null, 'text' => $n($odd) . ' cell(s) have letters that cannot be read (�).'];
        $seen = []; $dup = 0; foreach ($rows as $r) { $k = md5(json_encode($r)); if (isset($seen[$k])) $dup++; $seen[$k] = 1; } if ($dup) $c[] = ['ok' => null, 'text' => $n($dup) . ' line(s) are exactly the same as another line.'];
        if (! $bad && ! $err && ! $dup && ! $odd) $c[] = ['ok' => true, 'text' => 'No spoilt numbers, no line twice.'];
    }

    private static function money(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) return (float) $v; $v = trim((string) $v); if ($v === '--' || $v === '-') return 0.0;
        if (! preg_match('/^\(?-?\s*(?:GBP|USD|EUR|CNY|[£$€¥])?\s*-?\s*\d[\d,]*(?:\.\d+)?\s*(?:GBP|USD|EUR|CNY)?\)?$/u', $v)) return null;
        $x = (float) preg_replace('/[^\d.]/', '', $v); return str_contains($v, '-') || str_starts_with($v, '(') ? -$x : $x;
    }

    /** From – to of a date column. Day and month are only told apart when the file proves which is which. */
    private static function dates(array $v, string $name, array &$c): ?string
    {
        $d = []; $a = $b = 0; $two = [];
        foreach ($v as $x) { $x = trim((string) $x); if (preg_match('/^(20\d\d)[-\/](\d\d)[-\/](\d\d)/', $x, $m)) $d[] = "$m[1]-$m[2]-$m[3]";
            elseif (preg_match('/^(\d{1,2})[-\/. ]([A-Za-z]{3})[a-z]*[-\/. ,]+(\d{4}|\d{2})\b/', $x, $m) && ($t = strtotime("$m[1] $m[2] " . (strlen($m[3]) === 2 ? '20' . $m[3] : $m[3])))) $d[] = date('Y-m-d', $t);
            elseif (preg_match('/^([A-Za-z]{3})[a-z]*\.? (\d{1,2}),? (\d{4})/', $x, $m) && ($t = strtotime("$m[2] $m[1] $m[3]"))) $d[] = date('Y-m-d', $t);
            elseif (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4}|\d{2})\b/', $x, $m)) { if ($m[1] > 12) $a++; if ($m[2] > 12) $b++; $two[] = [(int) $m[1], (int) $m[2], strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3]]; } }
        if ($two) { if ($a && $b) { $c[] = ['ok' => false, 'text' => 'The dates in “' . $name . '” are mixed: some are day/month, some month/day.']; return null; }
            if (! $a && ! $b) { $c[] = ['ok' => null, 'text' => 'In “' . $name . '” it cannot be seen whether the day or the month stands first – check it in the next step.']; return null; }
            foreach ($two as [$p, $q, $y]) { [$day, $mo] = $a ? [$p, $q] : [$q, $p]; if (checkdate($mo, $day, $y)) $d[] = sprintf('%04d-%02d-%02d', $y, $mo, $day); } }
        if (count($d) < count($v) * 0.6) return null; if (max($d) > date('Y-m-d', strtotime('+2 days'))) $c[] = ['ok' => null, 'text' => 'There are dates in the future in “' . $name . '” (up to ' . max($d) . ').'];
        return min($d) === max($d) ? min($d) : min($d) . ' to ' . max($d);
    }
}
