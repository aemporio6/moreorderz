<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Shared\Date as XDate;

/**
 * Reading a supplier's paper (owner 24-12): right, or empty – never a wrong amount.
 * Excel is read as a grid of cells, not as text. The header row is found by the words of its columns (English, Chinese, one or two rows).
 * An amount is taken as sure only when the paper itself proves it: quantity × price = amount on the lines and the lines add up to the total
 * (or the total is the goods plus the fee written under them). An amount that only stands behind its label is "check"; anything else stays empty.
 * A PDF comes as text laid out in columns (app.js ixPdfText) and is turned into the same grid; a payment receipt is read by its labels.
 */
class PaperRead
{
    /** Goes up when the reading gets better: a paper still waiting is read again when it is opened. */
    public const VERSION = 5;      // 5: the final total may stand far right of its label – else the fee was missed

    /** Where the last value was found: [row, column] of the sheet, from 0. */
    private static ?array $hit = null;

    /** The columns of a goods table, by the words suppliers use. The order matters: the first that fits takes the column. */
    private const COLS = [
        'desc' => '^product$|^products$|^article|product\s*name|product title|full description|description of goods|goods details|item name|品名|产品名|货物|名称|^description|^goods$|title',
        'sku' => 'seller sku|^sku|货号|型号', 'asin' => '^asin', 'colour' => 'colou?r|颜色',
        'ctns' => '^cartons?$|^ctns?$|^box\b|(?<!每)箱数|no\.? of (ctn|carton)|total ctn|total carton|cartons$|^carton qty',
        'per' => 'units per (master )?carton|qt/ctn|units?\s*/\s*carton|pcs\s*/\s*ctn|qty\s*/\s*ctn|装箱数|每箱|per carton|pcs/carton',
        'qty' => 'total units|required qty|total qt\b|t\.qty|quantity|^qty|数量|^units$|^pcs$|total qty|total pcs|billing weight',
        'price' => 'unite? price|unit value|单价|^price|^rate$', 'amount' => '^\W*amount|extend(ed)? price|^total$|total prices?|line total|金额|总价|total amount|total value',
        'gw' => 'g\.?w|gross|毛重', 'nw' => 'n\.?w|net w|净重', 'dim' => 'carton size|dimension|箱规|尺寸|外箱|size', 'ctnno' => '箱号|carton no|ctns? no',
    ];

    private const NUM = '-?\d{1,3}(?:,\d{3})+(?:\.\d+)?|-?\d+(?:\.\d+)?';

    /** One paper: what is read, or null when it is not a supplier's paper this reader understands. */
    public static function of(string $path, string $ext, string $text): ?array
    {
        try {
            if (in_array($ext, ['xlsx', 'xls'], true)) {
                $best = null; $n = 0;
                foreach (self::sheets($path) as [$title, $g]) { $o = self::table($g, $title); if (! $o || (! $o['lines'] && $o['total'] === null)) continue; $n++;
                    $sc = ($o['proved'] ? 1000 : 0) + ($o['total'] !== null ? 500 : 0) + ($o['kind'] ? 300 : 0) + min(200, count($o['lines'])); if (! $best || $sc > $best[0]) $best = [$sc, $o]; }
                if (! $best || ! $best[1]['kind']) return null;
                return $best[1] + ['sheets' => $n];
            }
            if (trim($text) === '') return null;
            if ($p = self::receipt($text)) return $p;
            $g = self::layout($text); $o = $g ? self::table($g, '') : null;
            return $o && $o['kind'] && ($o['lines'] || $o['total'] !== null) ? $o + ['sheets' => 1] : null;
        } catch (\Throwable $e) { report($e); return null; }
    }

    /** The text of the sheet that was read (an Excel text is "## name" and its rows), else the whole text. */
    public static function part(string $text, ?array $paper): string
    {
        $n = (string) ($paper['sheet'] ?? ''); if ($n === '' || ($i = strpos("\n" . $text, "\n## " . $n . "\n")) === false) return $text;
        $end = strpos($text, "\n## ", $i + 3); return $end === false ? substr($text, $i) : substr($text, $i, $end - $i);
    }

    /** Every visible sheet as rows of plain values (a date cell as yyyy-mm-dd, a formula as the number the supplier saw). */
    public static function sheets(string $path): array
    {
        $rd = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path); $rd->setIncludeCharts(false); $book = $rd->load($path); $out = [];
        foreach ($book->getAllSheets() as $sh) {
            if ($sh->getSheetState() !== 'visible') continue;
            $R = min(1200, $sh->getHighestDataRow()); $C = min(40, \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sh->getHighestDataColumn())); $g = [];
            for ($r = 1; $r <= $R; $r++) { $row = [];
                for ($c = 1; $c <= $C; $c++) { $k = [$c, $r]; if (! $sh->cellExists($k)) { $row[] = null; continue; } $cell = $sh->getCell($k); $v = $cell->getValue();
                    if ($cell->isFormula()) { $v = $cell->getOldCalculatedValue(); if ($v === null || $v === '') { try { $v = $cell->getCalculatedValue(); } catch (\Throwable $e) { $v = null; } } }
                    if ($v instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) $v = $v->getPlainText();
                    if (is_numeric($v) && ! is_string($v) && $v > 20000 && XDate::isDateTime($cell)) $v = XDate::excelToDateTimeObject($v)->format('Y-m-d');
                    $row[] = is_string($v) && trim($v) === '' ? null : $v; }
                $g[] = $row; }
            while ($g && ! array_filter(end($g), fn ($v) => $v !== null)) array_pop($g);
            if ($g) $out[] = [(string) $sh->getTitle(), $g];
        }
        $book->disconnectWorksheets();
        return $out;
    }

    /** A number that is the whole cell ("¥1,250.00", "$1200", "$500(reduce $20)"), else null – "20 KG" is not an amount. */
    public static function num(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) return (float) $v; if (! is_string($v)) return null;
        return preg_match('/^\s*(?:RMB|USD|GBP|CNY|EUR|HKD|US|HK)?\s*[\$¥￥£€]?\s*(' . self::NUM . ')\s*[\$¥￥£€]?\s*(?:RMB|USD|GBP|CNY|EUR|HKD|元)?\.?(?:\s*\(.*)?\s*$/isu', $v, $m) ? (float) str_replace(',', '', $m[1]) : null;
    }

    private static function flat(mixed $v): string { return trim(preg_replace('/\s+/u', ' ', (string) $v)); }

    /** The header row: [row index, column → place]. A second row under it (L / W / H, or the names themselves) is read together with it. */
    private static function header(array $g): ?array
    {
        $best = null; $cand = [];
        foreach (array_slice($g, 0, 80) as $i => $r) { $cand[] = [$i, $r]; if (isset($g[$i + 1])) { $n = $g[$i + 1]; $m = []; for ($j = 0, $w = max(count($r), count($n)); $j < $w; $j++) $m[] = is_string($n[$j] ?? null) ? $n[$j] : (is_string($r[$j] ?? null) ? $r[$j] : ''); $cand[] = [$i + 1, $m]; } }
        foreach ($cand as [$i, $r]) { $m = [];
            foreach (self::COLS as $k => $re) foreach ($r as $j => $c) {
                if (! is_string($c) || mb_strlen($c) >= 60 || in_array($j, $m, true)) continue; $t = self::flat($c);
                if (($k === 'amount' && preg_match('/weight|kgs?\b|cbm|重|体积/iu', $t)) || ($k === 'price' && preg_match('/weight|cbm|重|体积/iu', $t))) continue;      // a weight is never money
                if (preg_match('~' . $re . '~iu', $t)) { $m[$k] = $j; break; } }
            $s = count($m) + (isset($m['amount']) || isset($m['per']) ? 2 : 0);
            if ((count($m) >= 3 || (isset($m['amount'], $m['desc']))) && (! $best || $s > $best[0])) $best = [$s, $i, $m]; }
        return $best ? [$best[1], $best[2]] : null;
    }

    /** The value right of a label (or behind it in the same cell). */
    private static function right(array $g, string $re, callable $as, int $far = 5): mixed
    {
        self::$hit = null;
        foreach ($g as $i => $r) foreach ($r as $j => $c) { if (! is_string($c) || mb_strlen($c) >= 90) continue; $t = trim($c); if (! preg_match('~' . $re . '~iu', $t, $m)) continue;
            $in = trim(mb_substr($t, mb_strlen($m[0])), " \t:：#"); if ($in !== '' && preg_match('/[:：]/u', $t) && ($v = $as($in)) !== null) { self::$hit = [$i, $j]; return $v; }
            foreach (array_slice($r, $j + 1, $far) as $z => $d) { if ($d === null) continue; if (($v = $as($d)) !== null) { self::$hit = [$i, $j + 1 + $z]; return $v; } if (is_string($d) && mb_strlen($d) > 1) break; } }
        return null;
    }

    /** The company under a "Buyer" / "Seller" heading. */
    private static function party(array $g, string $re): ?string
    {
        foreach (array_slice($g, 0, 40, true) as $i => $r) foreach ($r as $j => $c) if (is_string($c) && mb_strlen($c) < 70 && preg_match('~^\s*(?:' . $re . ')~iu', $c))
            for ($k = $i; $k < min($i + 7, count($g)); $k++) for ($x = max(0, $j - 1); $x <= $j + 1; $x++) if (is_string($g[$k][$x] ?? null) && preg_match('/^\s*company(\s*name)?\s*[:：]?\s*$/iu', $g[$k][$x]))
                foreach (array_slice($g[$k], $x + 1, 4) as $z => $v) if (is_string($v) && mb_strlen(trim($v)) > 2 && (self::$hit = [$k, $x + 1 + $z])) return mb_substr(self::flat($v), 0, 160);
        return null;
    }

    private static function near(float $a, float $b): bool { return abs($a - $b) <= 0.05; }

    /** A grid → kind, number, date, currency, lines, totals. 'proved' says why the total is sure. */
    public static function table(array $g, string $title): ?array
    {
        $str = fn (array $rows) => implode(' ', array_map(fn ($r) => implode(' ', array_filter($r, 'is_string')), $rows)); $all = $str($g); $head = mb_strtolower($str(array_slice($g, 0, 14)));
        $kind = preg_match('/packing\s*list|装箱单/u', $head) ? 'Packing list' : (preg_match('/shipping\s*way|shipping\s*fee|billing\s*weight|freight/u', $head . ' ' . mb_strtolower(mb_substr($all, 0, 1500))) && ! preg_match('/unit price|pro\s*forma/iu', $head) ? 'Freight invoice'
            : (preg_match('/pro\s*-?\s*forma|quotation|形式发票|报价/u', $head) ? 'Proforma invoice (PI)' : (preg_match('/invoice|发票/u', $head) ? 'Commercial invoice' : (preg_match('/product\s*info|货物信息/u', mb_strtolower($title) . ' ' . $head) ? 'Product information' : null))));
        $h = self::header($g); $L = []; $goods = null; $tr = []; $stop = count($g); $m = $h[1] ?? []; $last = -1; $cb = $h ? self::cartonCols($g, $h[0]) : [];
        if ($h) for ($i = $h[0] + 1; $i < count($g); $i++) {
            $r = $g[$i]; $txt = self::flat(implode(' ', array_filter($r, 'is_string'))); $first = ''; foreach ($r as $c) if ($c !== null) { $first = self::flat($c); break; }
            $v = fn ($k) => isset($m[$k]) ? ($r[$m[$k]] ?? null) : null;
            if (preg_match('/^(goods\s+)?(sub\s*)?total|^合计|^总计|^grand total/iu', $first) || preg_match('/^total|total value|合计|总计/iu', $txt)) {
                $goods = self::num($v('amount')); foreach ($m as $k => $j) if (($x = self::num($r[$j] ?? null)) !== null) $tr[$k] = $x;
                if ($goods === null && isset($m['amount'])) { $xs = array_values(array_filter(array_map([self::class, 'num'], $r), fn ($x) => $x !== null)); $goods = $xs ? end($xs) : null; if ($goods === null && isset($g[$i + 1]) && count($n = array_values(array_filter($g[$i + 1], fn ($x) => $x !== null))) <= 2) foreach ($n as $x) if (self::num($x) !== null) { $goods = self::num($x); break; } }
                $stop = $i; break; }
            [$q, $p, $a, $ct, $per] = [self::num($v('qty')), self::num($v('price')), self::num($v('amount')), self::num($v('ctns')), self::num($v('per'))];
            if ($a === null && $q === null && $ct === null && $per === null) { if ($L && $last === $i - 1 && $txt !== '' && is_string($v('desc')) && ! array_filter($r, 'is_numeric') && count(array_filter($r, fn ($x) => $x !== null)) === 1 && $kind !== 'Packing list') $L[count($L) - 1]['desc'] = mb_substr($L[count($L) - 1]['desc'] . ' ' . self::flat($v('desc')), 0, 160); continue; }
            $last = $i;
            if (count($L) >= 2 && $txt === '' && ($same = array_filter(['qty' => $q, 'amount' => $a, 'ctns' => $ct], fn ($x) => $x !== null && $x > 0)) && ! array_filter($same, fn ($x, $k) => abs($x - array_sum(array_column($L, $k))) > 0.05, ARRAY_FILTER_USE_BOTH)) {      // a total row without the word
                $goods = $a; $tr = $same; $stop = $i; break; }
            $d = self::flat($v('desc') ?? ''); if ($d === '' || is_numeric($d)) $d = $txt; if ($kind === 'Packing list' && $d === '' && $L) $d = $L[count($L) - 1]['desc'];
            $ok = $q !== null && $p !== null && $a !== null ? abs($q * $p - $a) <= max(0.02, abs($a) * 0.001) : null; $fee = false; $prev = array_sum(array_map(fn ($x) => (float) $x['amount'], $L));
            if (! $ok && $p !== null && $p > 0 && $p < 1 && $a) foreach (array_merge([0.0], array_map(fn ($x) => (float) $x['amount'], $L)) as $w) if (abs($p * ($prev - $w) - $a) < 0.05) { $ok = true; $fee = true; break; }      // "4 % cost" on the lines above it
            if (! $fee && in_array($q, [null, 1.0], true) && preg_match('/cost|fee|freight|shipping|费|charge/iu', $txt)) $fee = true;
            $L[] = ['row' => $i, 'desc' => mb_substr($d, 0, 160), 'code' => trim(self::flat($v('sku') ?? '') . ' ' . self::flat($v('asin') ?? '')) ?: null, 'colour' => is_string($v('colour')) ? mb_substr(self::flat($v('colour')), 0, 60) : null, 'qty' => $q, 'rate' => $p, 'amount' => $a !== null ? round($a, 2) : null, 'raw' => $a, 'ctns' => $ct, 'per' => $per, 'ok' => $ok, 'fee' => $fee] + self::carton($r, $cb);
            if (count($L) >= 1000) break;
        }
        // is the last column money at all? (qty × price holds on a line, or the cells carry a currency)
        $col = []; if (isset($m['amount'])) foreach ($g as $r) if (($r[$m['amount']] ?? null) !== null) $col[] = (string) $r[$m['amount']];
        $money = (bool) array_filter($L, fn ($l) => $l['ok']) || (bool) preg_grep('/[\$¥￥£€]|RMB|USD|GBP|CNY|EUR|元/u', $col); $bad = (bool) array_filter($L, fn ($l) => $l['ok'] === false);
        $sum = array_sum(array_map(fn ($l) => (float) $l['raw'], $L)); $total = null; $why = null; $level = 'NONE';
        $num = fn ($x) => self::num($x); $final = self::right($g, '^(total invoice value|grand total|invoice total|total amount (?:due|payable)|amount due)[^:：]*[:：]?', $num, 40); $atFinal = self::$hit; $at = [];
        if ($goods !== null && $L && $money && ! $bad && self::near($sum, $goods)) { $total = $goods; $why = 'the lines add up to it'; }
        if ($total !== null && $final !== null && ! self::near($final, $total)) { $fee = false; foreach (array_slice($g, $stop + 1) as $r) foreach ($r as $c) if (($x = self::num($c)) !== null && self::near($total + $x, $final)) $fee = true; if ($fee) { $total = $final; $why = 'the lines add up to the goods, and the goods plus the fee are the total'; } else { $total = null; $why = null; } }
        if ($total !== null) $level = 'SURE';
        if ($total === null) { [$total, $why] = self::labelled($g, $L, $m, $money, $goods, $sum, $final); if ($total !== null) $level = $why === 'quantity × price gives it' ? 'SURE' : 'LIKELY'; }
        // cartons and pieces against the TOTAL row
        $C = array_filter($L, fn ($l) => $l['ctns'] !== null); $ct = array_sum(array_column($C, 'ctns')); $pc = array_sum(array_map(fn ($l) => $l['fee'] ? 0 : ($l['qty'] ?? (float) $l['ctns'] * (float) $l['per']), $L)); $tp = $tr['qty'] ?? ($tr['per'] ?? null);
        $pack = $C ? ['ctns' => $ct, 'pcs' => $pc, 'total_ctns' => $tr['ctns'] ?? null, 'total_pcs' => $tp, 'ok' => ! isset($tr['ctns']) && $tp === null ? null : ((! isset($tr['ctns']) || $tr['ctns'] == $ct) && ($tp === null || abs($tp - $pc) < 0.01))] : null;
        if ($kind === 'Packing list' || $kind === 'Product information') { $total = null; $level = 'NONE'; $why = null; }
        $paid = fn (string $re) => (function () use ($g, $re, $total, $num) { self::$hit = null; foreach ($g as $i => $r) foreach (array_slice($r, 0, 10) as $j => $c) if (is_string($c) && mb_strlen($c) < 90 && preg_match($re, trim($c))) { foreach (array_slice($r, $j + 1, 6) as $z => $d) if (($x = $num($d)) !== null && (self::$hit = [$i, $j + 1 + $z])) return $x > 1 && ($total === null || $x <= $total + 0.05) ? round($x, 2) : null; return null; } return null; })();
        $dep = $paid('/^(?:\d+\s*%\s*)?(?:TT\s*)?deposit/iu'); if ($dep !== null) $at['deposit'] = self::$hit; $bal = $paid('/^(?:\d+\s*%\s*)?(?:TT\s*)?balance/iu'); if ($bal !== null) $at['balance'] = self::$hit;
        $no = self::right($g, '^(?:pro\s*forma\s*)?(?:PI|invoice|CI)\s*(?:No\.?|number|#)\s*[:：]?', fn ($x) => is_scalar($x) && preg_match('/\d/', (string) $x) && ! preg_match('/^date|日期/iu', (string) $x) && mb_strlen((string) $x) <= 40 ? preg_replace('/\s*[\r\n]+\s*/', '', trim((string) $x)) : null);
        if ($no) $at['invoice_no'] = self::$hit;
        $date = self::right($g, '^(?:invoice\s*|quotation\s*)?date\s*(?:\([^)]*\))?\s*[:：]?', fn ($x) => DocDesk::date((string) $x)) ; if ($date) $at['date'] = self::$hit; else $date = self::rightAny($g);
        if ($total !== null) { if ($atFinal && $final !== null && self::near($final, $total)) $at['total'] = $atFinal; elseif (isset($g[$stop])) foreach ($g[$stop] as $j => $c) if (($x = self::num($c)) !== null && self::near($x, $total)) $at['total'] = [$stop, $j]; }
        self::$hit = null; $buyer = self::party($g, 'buyer|bill to'); if ($buyer && self::$hit) $at['buyer'] = self::$hit; self::$hit = null; $seller = self::party($g, 'supplier|seller|from \('); if ($seller && self::$hit) $at['seller'] = self::$hit;
        return ['kind' => $kind, 'at' => $at, 'head' => $h[0] ?? null, 'no' => $no, 'date' => $date, 'cur' => self::currency($g, $h[0] ?? 12, $all), 'total' => $total !== null ? round($total, 2) : null, 'level' => $level, 'why' => $why, 'proved' => $level === 'SURE', 'deposit' => $dep, 'balance' => $bal,
            'buyer' => $buyer, 'seller' => $seller, 'pack' => $pack,
            'lines' => array_map(function ($l) { unset($l['raw']); return $l; }, $L), 'sheet' => $title];
    }

    /** Where one carton's own size and weight stand: only under a heading that says "carton" (never the product's or the pack's size). */
    private static function cartonCols(array $g, int $h): array
    {
        $o = []; $top = $h > 0 ? $g[$h - 1] : []; $w = max(count($top), count($g[$h])); $t = fn (array $r, int $j) => is_string($r[$j] ?? null) ? self::flat($r[$j]) : '';
        for ($j = 0; $j < $w; $j++) { $a = $t($g[$h], $j); $b = $t($top, $j); $box = '/(master\s*)?(carton|ctn)\s*(size|dimension)|外箱|箱规/iu'; $kg = '/(?<![a-z.])(g\.?\s?w\.?|gross(\s*weight)?|weight)\s*(\/|per)\s*(carton|ctn)/iu'; $three = preg_match('/^L/i', $a) && preg_match('/^W/i', $t($g[$h], $j + 1)) && preg_match('/^H/i', $t($g[$h], $j + 2));
            if (preg_match('/inch|"/iu', "$a $b")) continue;
            if (! isset($o['box']) && (preg_match($box, $a) || (preg_match($box, $b) && ($a === '' || $three)))) { $o['box'] = $j; $o['three'] = $three; }
            if (! isset($o['kg']) && (preg_match($kg, $a) || (preg_match($kg, $b) && preg_match('/^(kgs?)?$/iu', $a)))) $o['kg'] = $j; }
        return $o;
    }

    /** One carton: its size in cm (mm are turned into cm) and its gross weight – or nothing. */
    private static function carton(array $r, array $o): array
    {
        $box = $kg = null;
        if (isset($o['box'])) { $j = $o['box']; if ($o['three']) $box = [self::num($r[$j] ?? null), self::num($r[$j + 1] ?? null), self::num($r[$j + 2] ?? null)];
            elseif (is_string($r[$j] ?? null) && ! preg_match('/inch|"/iu', $r[$j]) && preg_match('/^\D{0,3}(\d+(?:\.\d+)?)\s*(?:cm|mm)?\s*[x×*]\s*(\d+(?:\.\d+)?)\s*(?:cm|mm)?\s*[x×*]\s*(\d+(?:\.\d+)?)\s*(cm|mm)?\s*$/iu', trim($r[$j]), $m)) $box = [(float) $m[1], (float) $m[2], (float) $m[3]];
            if ($box && in_array(null, $box, true)) $box = null; if ($box && max($box) > 200) $box = array_map(fn ($x) => round($x / 10, 1), $box); if ($box && (min($box) < 3 || max($box) > 200)) $box = null; }
        if (isset($o['kg'])) { $v = $r[$o['kg']] ?? null; if (is_string($v) && preg_match('/^\s*(\d+(?:\.\d+)?)\s*kgs?\s*$/iu', $v, $m)) $v = (float) $m[1]; $kg = self::num($v); if ($kg !== null && ($kg <= 0 || $kg > 100)) $kg = null; }
        return ['box' => $box, 'gwc' => $kg];
    }

    /** "… Date(日期)： Jan/5th/2026" anywhere in a cell. */
    private static function rightAny(array $g): ?string
    {
        foreach ($g as $r) foreach ($r as $c) if (is_string($c) && preg_match('/date\s*(?:\([^)]*\)|（[^）]*）)?\s*[:：]\s*(.{6,30})/iu', self::flat($c), $m) && ($d = DocDesk::date($m[1]))) return $d;
        return null;
    }

    private static function currency(array $g, int $till, string $all): ?string
    {
        $top = ''; foreach (array_slice($g, 0, $till + 3) as $r) $top .= ' ' . implode(' ', array_filter($r, 'is_string'));
        foreach ([$top, $all] as $t) if (preg_match('/\b(RMB|CNY|CNH|USD|GBP|HKD|EUR)\b|HK\$|[￥¥\$£€]|元/u', $t, $m)) return ['RMB' => 'CNY', 'CNH' => 'CNY', '￥' => 'CNY', '¥' => 'CNY', '元' => 'CNY', '$' => 'USD', 'HK$' => 'HKD', '£' => 'GBP', '€' => 'EUR'][$m[0]] ?? $m[0];
        return null;
    }

    /** No column of amounts that proves itself: quantity × price on one line, a final label, or the only amount on the paper – else nothing. */
    private static function labelled(array $g, array $L, array $m, bool $money, ?float $goods, float $sum, ?float $final): array
    {
        if ($final !== null && $final > 0) { $n = 0; foreach ($g as $r) foreach ($r as $c) if (($x = self::num($c)) !== null && self::near($x, $final)) $n++; if ($n >= 2) return [$final, 'it stands behind the final total and once more on the paper']; }
        if (count($L) === 1 && $L[0]['amount'] && $goods === null && $money && isset($m['amount'])) return [$L[0]['amount'], 'the only line of the paper'];
        if (count($L) === 1 && $L[0]['amount'] && $goods === null && isset($m['price'])) { foreach ($g as $r) { $xs = array_values(array_filter(array_map([self::class, 'num'], $r), fn ($x) => $x !== null && $x > 1)); foreach ($xs as $a => $x) foreach ($xs as $b => $y) if ($a < $b && abs($x * $y - $L[0]['amount']) <= 1 && $L[0]['amount'] > 20) return [$L[0]['amount'], 'weight × rate gives it (rounded)']; } }
        $signed = []; foreach ($g as $r) foreach ($r as $c) if (is_string($c) && preg_match_all('/(?:HK\$|US\$|[\$¥￥£€])\s*(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)/u', $c, $x)) foreach ($x[1] as $y) $signed[(string) (float) str_replace(',', '', $y)] = true;
        if (count($signed) === 1 && (float) array_key_first($signed) > 1) { $v = (float) array_key_first($signed); foreach ($g as $r) foreach ($r as $c) if (is_string($c) && preg_match('/total|amount|合计|总/iu', $c)) return [$v, 'the only amount on the paper']; }
        return [null, null];
    }

    /** A text laid out in columns (PDF) → the same grid. Words stand in the column of the header above them. */
    public static function layout(string $text): array
    {
        $rows = []; foreach (array_slice(preg_split('/\R/u', $text), 0, 800) as $l) { if (trim($l) === '') continue; $cells = []; $l = str_replace("\t", '    ', $l);
            if (preg_match_all('/\S+(?: \S+)*/u', $l, $x, PREG_OFFSET_CAPTURE)) foreach ($x[0] as [$t, $o]) { $s = mb_strlen(substr($l, 0, $o)); $cells[] = [$t, $s, $s + mb_strwidth($t)]; }
            $rows[] = $cells; }
        // the header may be written over up to three lines: the lines whose joined columns name the most
        $best = null; $N = count($rows);
        for ($i = 0; $i < $N; $i++) for ($n = 1; $n <= 3 && $i + $n <= $N; $n++) {
            $cols = []; for ($k = $i; $k < $i + $n; $k++) foreach ($rows[$k] as [$t, $a, $b]) { if (is_numeric(str_replace(',', '', $t))) { continue 3; } $hit = null; $ov = -1; foreach ($cols as $z => $c) { $o = min($b, $c[2]) - max($a, $c[1]); if ($o > $ov) { $ov = $o; $hit = $z; } }
                if ($hit === null) $cols[] = [$t, $a, $b]; else { $cols[$hit][0] .= ' ' . $t; $cols[$hit][1] = min($cols[$hit][1], $a); $cols[$hit][2] = max($cols[$hit][2], $b); } }
            usort($cols, fn ($a, $b) => $a[1] <=> $b[1]); if (count($cols) < 3) continue; $f = self::header([array_column($cols, 0)]); if (! $f) continue; $sc = count($f[1]) * 10; for ($k = $i + 1; $k < $i + $n; $k++) $sc += count($rows[$k]) >= 3 ? 1 : -1;
            if (! $best || $sc > $best[0]) $best = [$sc, $i, $n, $cols]; }
        if (! $best) return array_map(fn ($c) => array_column($c, 0), $rows);
        [, $i0, $n0, $cols] = $best; $g = []; $as = fn (string $t) => preg_match('/^(?:' . self::NUM . ')$/', $t) ? (float) str_replace(',', '', $t) : $t;
        foreach ($rows as $i => $cells) { if ($i < $i0) { $g[] = array_map(fn ($c) => $c[0], $cells); continue; } if ($i === $i0) { $g[] = array_column($cols, 0); continue; } if ($i < $i0 + $n0) continue;
            $r = array_fill(0, count($cols), null);
            foreach ($cells as [$t, $a, $b]) { $bz = 0; $bd = PHP_INT_MAX; foreach ($cols as $z => $c) { $d = max(0, max($a, $c[1]) - min($b, $c[2])) * 100 + abs(($a + $b) / 2 - ($c[1] + $c[2]) / 2); if ($d < $bd) { $bd = $d; $bz = $z; } } $r[$bz] = $r[$bz] === null ? $as($t) : $r[$bz] . ' ' . $t; }
            $g[] = $r; }
        return $g;
    }

    /** A payment receipt (WorldFirst, Alibaba, Alipay, Apron, a bank): the amount behind its own label, else nothing. */
    public static function receipt(string $text): ?array
    {
        $text = preg_replace('/(?<=\p{Han})[ \t]+(?=\p{Han})/u', '', $text);      // the picture reader puts a space between Chinese signs
        if (! preg_match('/payment\s*(booked|successful|confirmation|details)|you\s*transferred|payee\s*receives|交易成功|付款成功|转账成功|回单|贷记业务|bill\s*details|payment\s*summary|transaction\s*details/iu', $text)) return null;
        $text = preg_replace(['/((?:CNY|RMB|USD|GBP|HKD|EUR|[¥￥£\$€])\s?\d{1,3}),\s+(\d{3})/u', '/(\d)\.\s+(\d{2})(?!\d)/u'], ['$1,$2', '$1.$2'], $text);      // "CNY1, 250. 00"
        $unpaid = (bool) preg_match('/\bpay\s*now\b/iu', $text) && ! preg_match('/payment\s*(successful|booked)/iu', $text);
        $L = array_values(array_filter(preg_split('/\R/u', $text), fn ($l) => trim($l) !== '')); $N = '/(?<![\d.,])-?(\d{1,3}(?:,\d{3})+\.\d{2}|\d+\.\d{2})(?!\d)/'; $amt = null; $why = null; $two = false;
        foreach (['you\s*send|payee\s*rece[il1]ves' => 'You send / Payee receives', '^\s*pay\s*in\b' => 'Pay in', '(?:transaction|billing)\s*amount' => 'Transaction amount', '^\s*amount\b' => 'Amount', '实付|付款金额|订单金额|^\s*金额' => '付款金额'] as $re => $name) { $v = [];
            foreach ($L as $i => $l) if (preg_match('~' . $re . '~iu', $l) && (preg_match_all($N, $l, $m) || ($name === 'Transaction amount' && preg_match_all($N, $L[$i + 1] ?? '', $m)))) foreach ($m[1] as $x) $v[] = (float) str_replace(',', '', $x);
            if ($name === '付款金额') foreach ($L as $i => $l) if (preg_match('/交易成功|付款成功/u', preg_replace('/\s+/u', '', $l))) for ($k = $i - 1; $k >= max(0, $i - 2); $k--) if (preg_match($N, $L[$k], $m)) { $v = [(float) str_replace(',', '', $m[1])]; break; }
            if ($v && count(array_unique($v)) === 1) { $amt = $v[0]; $why = 'behind “' . $name . '”'; $two = count($v) >= 2; break; } }
        if ($amt === null || $unpaid) {      // the paper adds up by itself: order + fee = to pay; or the pence of a big headline are lost but subtotal + fee give it
            preg_match_all('/(£|\$|€|USD|GBP|EUR)\s?(\d{1,3}(?:,\d{3})+\.\d{2}|\d+\.\d{2})(?!\d)/u', $text, $m); $xs = array_values(array_unique(array_map(fn ($x) => (float) str_replace(',', '', $x), $m[2])));
            $head = $amt === null && preg_match('/(£|\$|€)\s?(\d{1,3}(?:,\d{3})+|\d+)(?![\d,.])[^\n]{0,4}\n\s*total\s*amount/iu', $text, $h) ? (float) str_replace(',', '', $h[2]) : null;
            foreach ($xs as $a => $x) foreach ($xs as $b => $y) if ($a < $b) { if ($amt !== null && self::near($x + $y, $amt)) $two = true; if ($head && floor(round($x + $y, 2)) === $head) { $amt = round($x + $y, 2); $why = 'subtotal + fee give the amount at the top'; $two = true; break 2; } } }
        $flat = preg_replace('/\s+/u', ' ', $text); $cur = null;
        foreach ($L as $l) if ($amt !== null && preg_match('/' . preg_quote(number_format($amt, 2), '/') . '|' . preg_quote(number_format($amt, 2, '.', ''), '/') . '/', $l) && preg_match('/(?<![A-Z])(?:CNH|CNY|RMB|USD|GBP|EUR|HKD)(?![A-Z])|HK\$|[£€¥￥\$]/u', $l, $m)) { $cur = $m[0]; break; }
        if (! $cur && $amt !== null && isset($h[1])) $cur = $h[1];
        if (! $cur && preg_match('/交易成功|付款成功|支付宝/u', $flat)) $cur = 'CNY';
        $cur = ['CNH' => 'CNY', 'RMB' => 'CNY', '¥' => 'CNY', '￥' => 'CNY', '$' => 'USD', 'HK$' => 'HKD', '£' => 'GBP', '€' => 'EUR'][$cur] ?? $cur; $date = null; $ref = null;
        if (preg_match('/pay\s*time[^\d]{0,12}(\d{2})\/(\d{2})\/(20\d{2})/iu', $flat, $m) && checkdate((int) $m[1], (int) $m[2], (int) $m[3])) $date = "$m[3]-$m[1]-$m[2]";      // Alibaba writes month / day
        elseif (preg_match('/transaction\s*number\s*(20\d{2})(\d{2})(\d{2})\d{10,}/iu', $flat, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) $date = "$m[1]-$m[2]-$m[3]";      // WorldFirst: the number starts with the day
        elseif (preg_match('/(?:execution\s*date|transaction\s*date|(?<!due )date|支付时间|付款时间)\s*[:：]?\s*(.{8,20})/iu', $flat, $m)) $date = DocDesk::date($m[1]);
        if (preg_match('/(?i:bill\s*reference).{0,40}?\b([A-Z][A-Z0-9\-]{8,40})/u', $flat, $m) || preg_match('/(?:payee\s*reference|invoice\s*number)\s*[:：#]?\s*([A-Z0-9][A-Z0-9\-]{5,40})/iu', $flat, $m) || preg_match('/(?:transaction\s*(?:number|id)|order\s*no\.?|invoice\s*number|订单号)\s*[:：#]?\s*#?\s*([A-Z0-9][A-Z0-9\-]{5,40})/iu', $flat, $m)) $ref = $m[1];
        $to = preg_match('/(?:pay\s*to|beneficiary information\s*name|transferred\s*to|收款方全称)\s*[:：]?\s*(.{3,80}?)(?=\s+(?:account|amount|[\d,]+\.\d{2}|服务|订单)|\s{2}|$)/iu', $flat, $m) ? trim($m[1]) : null;
        return ['kind' => 'Payment receipt', 'no' => $ref, 'date' => $date, 'cur' => $cur, 'total' => $amt, 'level' => $amt === null ? 'NONE' : ($two ? 'SURE' : 'LIKELY'), 'why' => $why, 'proved' => $two, 'unpaid' => $unpaid, 'deposit' => null, 'balance' => null, 'buyer' => null, 'seller' => $to, 'pack' => null, 'lines' => [], 'sheet' => '', 'sheets' => 1];
    }
}
