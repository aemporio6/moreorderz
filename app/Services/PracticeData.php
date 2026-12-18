<?php

namespace App\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Owner 18-12 02:01: real files (marketplace reports, sheets) are put into the PRACTICE copy so every screen can be tried with real figures. Only on the practice copy.
 * drop() keeps an uploaded file (a zip is unpacked, also a zip inside it); files() says what each file looks like; loadEbayOrders() puts every eBay orders report into
 * Sales import – the shop is found from the order numbers the tool already knows, the file is cut into its months, each month goes through the normal import with all its checks.
 */
class PracticeData
{
    public static function dir(): string { $d = storage_path('app/practice_in'); if (! is_dir($d)) mkdir($d, 0775, true); return $d; }

    /** True when the last load stopped at its time budget and there is more to do (the page asks again with what is done). */
    public static bool $more = false;

    private static function need(?object $u): void
    {
        if (! Sandbox::site()) throw new \InvalidArgumentException('Files for trying are taken only on the practice copy – this is the real tool.');
        if (($u->role_code ?? '') !== 'OWNER') throw new \InvalidArgumentException('Only the Owner puts files into the practice copy.');
    }

    /** Keep one uploaded file; a zip is unpacked into its own folder (no path of the zip is trusted). */
    public static function drop(string $tmp, string $name, ?object $u): array
    {
        self::need($u); $safe = preg_replace('/[^A-Za-z0-9 ._()+\-]/', '_', basename($name)) ?: 'file'; $n = 0;
        if (strtolower(pathinfo($safe, PATHINFO_EXTENSION)) === 'zip') { $n = self::unzip($tmp, self::dir() . '/' . pathinfo($safe, PATHINFO_FILENAME)); if (! $n) throw new \InvalidArgumentException("\"$safe\" is an empty zip – nothing in it."); }
        else { copy($tmp, self::dir() . '/' . $safe); $n = 1; }
        return ['message' => "$n file(s) kept from \"$safe\".", 'files' => $n] + ['list' => self::files($u)];
    }

    private static function unzip(string $zip, string $to, int $depth = 0): int
    {
        $z = new \ZipArchive(); if ($z->open($zip) !== true) return 0; if (! is_dir($to)) mkdir($to, 0775, true); $n = 0;
        for ($i = 0; $i < $z->numFiles; $i++) {
            $e = (string) $z->getNameIndex($i); if (str_ends_with($e, '/') || str_contains($e, '__MACOSX') || str_starts_with(basename($e), '._')) continue;
            $safe = preg_replace('/[^A-Za-z0-9 ._()+\-]/', '_', basename($e)); if ($safe === '' || $safe === '.' || $safe === '..') continue;
            $data = $z->getFromIndex($i); if ($data === false) continue; $out = $to . '/' . $safe; file_put_contents($out, $data);
            if ($depth < 2 && strtolower(pathinfo($safe, PATHINFO_EXTENSION)) === 'zip') { $n += self::unzip($out, $to . '/' . pathinfo($safe, PATHINFO_FILENAME), $depth + 1); @unlink($out); } else $n++;
        }
        $z->close(); return $n;
    }

    /** Every kept file with what it looks like (read from its heading only). */
    public static function files(?object $u): array
    {
        self::need($u); $out = []; $base = self::dir();
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) { if (! $f->isFile() || in_array($f->getFilename(), ['report.json', 'report_audit.json', 'report_money.json', 'report_supplier.json', 'shops.json'], true)) continue; $p = $f->getPathname();
            $out[] = ['file' => ltrim(str_replace($base, '', $p), '/'), 'size' => $f->getSize(), 'kind' => self::kind($p)]; }
        usort($out, fn ($a, $b) => strcmp($a['file'], $b['file'])); return $out;
    }

    public static function kind(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)); if ($ext === 'xlsx' && self::aliCsv($path) !== null) return 'AliExpress orders export'; if (! in_array($ext, ['csv', 'txt'], true)) return strtoupper($ext) . ' file';
        $head = mb_strtolower((string) file_get_contents($path, false, null, 0, 6000));
        return match (true) {
            str_contains($head, 'sales record number') && str_contains($head, 'order number') => 'eBay orders report',
            str_contains($head, 'my item note') => 'eBay profit sheet',
            str_contains($head, 'transaction creation date') || str_contains($head, 'payout id') => 'eBay transaction report',
            str_contains($head, 'settlement id') || str_contains($head, 'numéro de versement') => 'Amazon transactions',
            str_contains($head, 'starting warehouse balance') => 'Amazon inventory ledger',
            str_contains($head, 'removal-order-type') || str_contains($head, 'requested-quantity') => 'Amazon removals',
            str_contains($head, 'reimbursement-id') => 'Amazon reimbursements',
            str_contains($head, 'opening balance') => 'OnBuy balance report',
            str_contains($head, 'transaction status') => 'Amazon transactions (seller view)',
            default => 'Other sheet' };
    }

    /** The last result of a check or a load (kept beside the files). */
    public static function report(?object $u): ?array { self::need($u); $f = self::dir() . '/report.json'; return is_file($f) ? json_decode((string) file_get_contents($f), true) : null; }

    /** The eBay shops, for the files whose shop the tool cannot tell by itself. */
    public static function ebayShops(): array
    {
        return DB::table('t_branches as b')->join('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('m.marketplace_short', 'like', '%bay%')->where('b.f_active', 1)->orderBy('b.shop_no')->get(['b.id', 'b.shop_no', 'b.shop_name'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => SalesImport::label($b)])->all();
    }

    /** Rows of an eBay orders report: [header, rows] – the heading is the first line that names the order number; lines without an order number (totals, notes) are left out. */
    public static function ebayRows(string $path): array
    {
        $h = fopen($path, 'r'); $head = null; $rows = []; $io = null;
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            if ($head === null) { $l = array_map(fn ($c) => mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c))), $r); $io = array_search('order number', $l, true); if ($io !== false && in_array('sales record number', $l, true)) $head = $r; continue; }
            if (trim((string) ($r[$io] ?? '')) === '') continue; $rows[] = $r;
        }
        fclose($h); return [$head, $rows, $io];
    }

    /** "30-Nov-26", "Nov-13-26", "1-Jan-26" → 2026-11 (null when it is not a date). */
    public static function ym(string $v): ?string
    {
        $v = trim($v); $mon = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
        if (preg_match('/^(\d{1,2})-([A-Za-z]{3})-(\d{2,4})/', $v, $m) || (preg_match('/^([A-Za-z]{3})-(\d{1,2})-(\d{2,4})/', $v, $x) && ($m = [$x[0], $x[2], $x[1], $x[3]]))) {
            $mm = $mon[strtolower($m[2])] ?? 0; if (! $mm) return null; $y = (int) $m[3]; if ($y < 100) $y += 2000; return sprintf('%04d-%02d', $y, $mm); }
        return null;
    }

    /** The shop a report belongs to: the shop that already holds most of its order numbers (at least 20 of a sample of 400). */
    public static function shopOf(array $orderNos, int $min = 20): ?object
    {
        $s = array_values(array_unique(array_filter(array_map('trim', $orderNos)))); if (! $s) return null; if (count($s) > 400) { $step = (int) floor(count($s) / 400); $s = array_values(array_filter($s, fn ($k) => $k % $step === 0, ARRAY_FILTER_USE_KEY)); }
        $best = DB::table('t_sales')->whereIn('order_no', $s)->whereNotNull('fk_id_branch')->groupBy('fk_id_branch')->orderByDesc('n')->limit(2)->get(['fk_id_branch', DB::raw('COUNT(DISTINCT order_no) as n')]);
        if ($best->isEmpty() || (int) $best[0]->n < $min || (isset($best[1]) && (int) $best[1]->n * 3 > (int) $best[0]->n)) return null;
        return DB::table('t_branches')->where('id', $best[0]->fk_id_branch)->first();
    }

    /**
     * The order numbers are new to the tool – the file may still say whose it is: (1) its listing numbers / listing SKUs are listings of one shop in the tool;
     * (2) the SKUs carry one shop's number (ALX-101B-…). One shop must clearly lead (three times the next one). Returns [shop or null, how it was found, a hint for the person].
     */
    public static function shopByClues(array $itemIds, array $skus, string $market = ''): array
    {
        // only shops of the file's own marketplace count: the same SKU is listed on several marketplaces, and an Amazon file is never an eBay shop's
        $own = $market === '' ? null : DB::table('t_branches as b')->join('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('b.f_active', 1)->whereRaw('UPPER(m.marketplace_short) LIKE ?', [strtoupper($market) . '%'])->pluck('b.id')->all();
        if ($own === []) return [null, null, ' The tool has no ' . $market . ' shop yet.'];
        $pick = fn (array $v) => array_slice(array_values(array_unique(array_filter(array_map(fn ($x) => trim((string) $x), $v)))), 0, 600); $ids = $pick($itemIds); $sk = $pick($skus);
        $lead = function ($q) use ($own) { if ($own !== null) $q->whereIn('fk_id_branch', $own); $b = $q->whereNotNull('fk_id_branch')->groupBy('fk_id_branch')->orderByDesc('n')->limit(2)->get(); return $b->isNotEmpty() && (int) $b[0]->n >= 3 && (! isset($b[1]) || (int) $b[1]->n * 3 <= (int) $b[0]->n) ? (int) $b[0]->fk_id_branch : 0; };
        $id = $ids ? $lead(DB::table('t_product_listings')->whereIn('item_id', $ids)->select('fk_id_branch', DB::raw('COUNT(DISTINCT item_id) as n'))) : 0; $how = 'its listings are listings of this shop';
        if (! $id && $sk) $id = $lead(DB::table('t_product_listings')->whereIn('marketplace_sku', $sk)->select('fk_id_branch', DB::raw('COUNT(DISTINCT marketplace_sku) as n')));
        $clue = '';
        if (! $id && $skus) { $nos = DB::table('t_branches')->where('f_active', 1)->when($own !== null, fn ($q) => $q->whereIn('id', $own))->pluck('id', 'shop_no')->all(); $n = []; $with = 0;
            foreach ($skus as $c) { $c = strtoupper(trim((string) $c)); if ($c === '') continue; $with++; if (preg_match_all('/(?<![A-Z0-9])(\d{3}[A-Z]?)(?![A-Z0-9])/', $c, $m)) foreach (array_unique($m[1]) as $t) if (isset($nos[$t])) $n[$t] = ($n[$t] ?? 0) + 1; }
            arsort($n); $k = array_keys($n);
            if ($k && $n[$k[0]] >= 20 && $n[$k[0]] * 4 >= $with && (! isset($k[1]) || $n[$k[1]] * 3 <= $n[$k[0]])) { $id = (int) $nos[$k[0]]; $how = 'the SKUs carry this shop number'; }
            elseif ($k) $clue = ' Shop numbers seen in its SKUs: ' . implode(', ', array_map(fn ($t) => $t . ' (' . $n[$t] . ' lines)', array_slice($k, 0, 3))) . '.'; }
        return [$id ? DB::table('t_branches')->where('id', $id)->first() : null, $id ? $how : null, $clue];
    }

    /** Every eBay orders report cut into [shop id][month] => the fullest file's lines of that shop and month; what is left out is written to $out. */
    private static function ebayParts(?object $u, array $shops, array &$out): array
    {
        $seen = []; $parts = [];
        foreach (self::files($u) as $f) {
            if ($f['kind'] !== 'eBay orders report') continue; $path = self::dir() . '/' . $f['file']; $hash = md5_file($path);
            if (isset($seen[$hash])) { $out[] = ['file' => $f['file'], 'state' => 'SAME', 'message' => 'The same file as ' . $seen[$hash] . ' – taken once.']; continue; } $seen[$hash] = $f['file'];
            [$head, $rows, $io] = self::ebayRows($path); if (! $head || ! $rows) { $out[] = ['file' => $f['file'], 'state' => 'UNREADABLE', 'message' => 'No order lines read.']; continue; }
            $l = array_map(fn ($c) => mb_strtolower(trim((string) $c)), $head); $id = array_search('sale date', $l, true);
            $seller = self::sellerId($path); $shop = self::chosen($f['file'], $shops, 'EBAY', $u, 'EBAY ' . pathinfo($f['file'], PATHINFO_FILENAME)) ?? self::shopFromPath($f['file'], 'EBAY', $u) ?? self::shopBySeller($seller) ?? self::shopOf(array_column($rows, $io));
            $how = null; $clue = $seller ? ' The file says Seller ID: ' . $seller . ' – no shop or account record has this name yet; write it as the store name of the right account in the Accounts register, or choose the shop here.' : null; if (! $shop) { $ii = array_search('item number', $l, true); $ic = array_search('custom label', $l, true);
                [$shop, $how, $c2] = self::shopByClues($ii === false ? [] : array_column($rows, $ii), $ic === false ? [] : array_column($rows, $ic), 'EBAY'); $clue = trim(($clue ?? '') . ' ' . ($c2 ?? '')); }
            if (! $shop) { $out[] = ['file' => $f['file'], 'state' => 'NO_SHOP', 'rows' => count($rows), 'message' => 'The tool does not know these order numbers – say which shop this file is.' . ($clue ?? '')]; continue; }
            $by = []; foreach ($rows as $r) { $ym = $id !== false ? self::ym((string) ($r[$id] ?? '')) : null; if ($ym) $by[$ym][] = $r; } ksort($by);
            foreach ($by as $ym => $part) {
                $have = $parts[(int) $shop->id][$ym] ?? null;
                if ($have && count($have['rows']) >= count($part)) { $out[] = ['file' => $f['file'], 'shop' => SalesImport::label($shop), 'month' => $ym, 'rows' => count($part), 'state' => 'FULLER_ELSEWHERE', 'message' => 'A fuller file of the same shop and month is taken: ' . $have['file'] . ' (' . count($have['rows']) . ' lines).']; continue; }
                if ($have) $out[] = ['file' => $have['file'], 'shop' => SalesImport::label($shop), 'month' => $ym, 'rows' => count($have['rows']), 'state' => 'FULLER_ELSEWHERE', 'message' => 'A fuller file of the same shop and month is taken: ' . $f['file'] . ' (' . count($part) . ' lines).'];
                $parts[(int) $shop->id][$ym] = ['file' => $f['file'], 'shop' => $shop, 'head' => $head, 'rows' => $part, 'how' => $how];
            }
        }
        return $parts;
    }

    /**
     * The same reports → Purchase audit (R-A_SALES-60 / 61): one audit run per shop and month, every line with its buy note read ("VENDOR:ref:dd-mm-yy:qty:rate", [sku], {reason};
     * a SKU that starts with B or VAL = local stock). This is how the drop-shipping lines get their supplier, order ref, buy date, quantity and rate. $apply false = only count.
     */
    public static function loadEbayAudit(?object $u, bool $apply, array $shops = []): array
    {
        self::need($u); Auth::login($u); $shops = self::remember($shops); $out = []; $skip = []; $parts = self::ebayParts($u, $shops, $skip); $vendors = PurchaseAudit::vendorsByIso();
        foreach ($parts as $months) { ksort($months);
            foreach ($months as $ym => $p) {
                $shop = $p['shop']; $head = $p['head']; Context::set((int) $shop->fk_id_ent, (int) $u->id); $l = array_map(fn ($c) => mb_strtolower(trim((string) $c)), $head);
                $in = array_search('my item note', $l, true); $ic = array_search('custom label', $l, true); $iq = array_search('quantity', $l, true); $it = array_search('transaction id', $l, true);
                $line = ['shop' => SalesImport::label($shop), 'month' => $ym, 'file' => $p['file'], 'rows' => count($p['rows']), 'supplier' => 0, 'local' => 0, 'no_note' => 0, 'not_read' => 0, 'mistake' => 0, 'buy' => 0.0];
                foreach ($p['rows'] as $r) { if ($it !== false && trim((string) ($r[$it] ?? '')) === '') continue;      // the master line of an order with several items
                    [$f, $err] = PurchaseAudit::parseNote((string) ($in !== false ? ($r[$in] ?? '') : ''), (string) ($ic !== false ? ($r[$ic] ?? '') : ''), $ym . '-01', (int) ($iq !== false ? ($r[$iq] ?? 1) : 1), $vendors);
                    if ($err) $line['mistake']++; elseif ($f['f_local']) $line['local']++; elseif ($f['fk_id_vendor']) { $line['supplier']++; $line['buy'] += (float) $f['tot_pur_amount']; } elseif (trim((string) $f['item_note']) === '') $line['no_note']++; else $line['not_read']++; }
                $line['buy'] = round($line['buy'], 2);
                if ($apply) {
                    try { $h = fopen('php://temp', 'w+'); fputcsv($h, $head, ',', '"', ''); foreach ($p['rows'] as $r) fputcsv($h, $r, ',', '"', ''); rewind($h); $text = stream_get_contents($h); fclose($h);
                        $run = PurchaseAudit::createRun((int) $shop->id, $ym, $u); $res = PurchaseAudit::importEbay($run, $shop->shop_no . '_' . $ym . '.csv', $text, $u);
                        $line += ['state' => 'LOADED', 'run' => $run, 'message' => mb_substr((string) ($res['message'] ?? ''), 0, 200)];
                    } catch (\Throwable $e) { $line += ['state' => 'REFUSED', 'message' => mb_substr($e->getMessage(), 0, 240)]; }
                } else $line['state'] = 'WOULD_LOAD';
                $out[] = $line;
            }
        }
        file_put_contents(self::dir() . '/report_audit.json', json_encode(['at' => now()->toDateTimeString(), 'apply' => $apply, 'lines' => $out], JSON_PRETTY_PRINT));
        return $out;
    }

    /**
     * The buy note as the drop-shipping VAs really write it (seen in the owner's files): "<supplier order number> <cost>" (spaces, a comma or a dash between), or
     * "CODE:<order number>:<qty>:<rate>"; the supplier is the letters the SKU starts with (ALX…) or the CODE. Returns [code, ref, qty|null, total|null] or null.
     */
    public static function shortNote(string $note, string $sku, int $qty): ?array
    {
        $note = trim($note); $code = strtoupper((string) preg_replace('/[^A-Za-z].*$/s', '', trim($sku)));
        if (preg_match('/^([A-Za-z]{2,6})\s*:\s*([0-9][0-9\-]{7,24})\s*:\s*(\d{1,4})\s*:\s*(\d+(?:\.\d{1,2})?)$/', $note, $m)) return [strtoupper($m[1]), $m[2], (int) $m[3], round((int) $m[3] * (float) $m[4], 2)];
        if (preg_match('/^(\d{10,20})[\s,;\-]+(\d{1,5}(?:\.\d{1,2})?)$/', $note, $m)) return $code !== '' ? [$code, $m[1], $qty, round((float) $m[2], 2)] : null;
        return null;
    }

    /**
     * The sale lines loaded here that found no product (drop shipping): their "Bought from" record is filled from the buy note – supplier, supplier order number, quantity, cost –
     * the same fields the tool fills for a full note (R-A_SALES-61). The supplier must be a vendor with that code; ALX (AliExpress) is made in the practice copy when it is missing.
     * Money is kept as written (the currency of the cost is not in the note); the line's profit is not changed. $apply false = only count.
     */
    public static function readBuyNotes(?object $u, bool $apply): array
    {
        self::need($u); Auth::login($u); $ent = (int) ($u->fk_id_ent ?? 1);
        if ($apply && ! DB::table('t_vendors')->whereRaw('UPPER(iso_vendor) = ?', ['ALX'])->exists()) DB::table('t_vendors')->insert(RecordService::fillNotNull('t_vendors', ['fk_id_ent' => $ent, 'vendor_name' => 'AliExpress', 'iso_vendor' => 'ALX', 'f_local' => 0, 'f_use_same_sku' => 0, 'f_active' => 1]));
        $vendors = PurchaseAudit::vendorsByIso(); $st = ['lines' => 0, 'filled' => 0, 'supplier_only' => 0, 'no_note' => 0, 'not_read' => 0, 'unknown_supplier' => 0, 'cost' => 0.0, 'by_supplier' => [], 'unknown_codes' => []];
        DB::table('t_sales')->where('sale_source', 'unmatched')->whereNull('bought_ref')->where('raw_csv', 'like', '%My item note%')->orderBy('id')->chunkById(500, function ($rows) use (&$st, $vendors, $apply) {
            foreach ($rows as $s) { $st['lines']++; $raw = (array) json_decode((string) $s->raw_csv, true); $note = ''; $label = '';
                foreach ($raw as $k => $v) { $kk = mb_strtolower(trim((string) $k)); if ($kk === 'my item note') $note = (string) $v; if ($kk === 'custom label') $label = (string) $v; }
                $n = trim($note) === '' ? null : self::shortNote($note, $label, (int) $s->qty);
                if (! $n) {      // no cost to read – the SKU still says who the supplier is (ALX-…): the line gets its supplier, the cost stays open
                    $code = strtoupper((string) preg_replace('/[^A-Za-z].*$/s', '', trim($label !== '' ? $label : (string) $s->sku))); $v = $code !== '' ? ($vendors[$code] ?? ($apply || $code !== 'ALX' ? null : (object) ['id' => 0])) : null;
                    if (! $v) { $st[trim($note) === '' ? 'no_note' : 'not_read']++; if ($code !== '') $st['unknown_codes'][$code] = ($st['unknown_codes'][$code] ?? 0) + 1; continue; }
                    $st['supplier_only']++; $st['by_supplier'][$code] = ($st['by_supplier'][$code] ?? 0) + 1;
                    if ($apply && ! $s->bought_vendor_id) DB::table('t_sales')->where('id', $s->id)->update(['bought_vendor_id' => (int) $v->id, 'bought_local' => 0, 'ds_note' => mb_substr('Supplier ' . $code . ' from the SKU · ' . (trim($note) === '' ? 'no buy note' : 'buy note not readable: ' . trim($note)), 0, 250)]);
                    continue; }
                $v = $vendors[$n[0]] ?? ($apply ? null : ($n[0] === 'ALX' ? (object) ['id' => 0] : null));
                if (! $v) { $st['unknown_supplier']++; $st['unknown_codes'][$n[0]] = ($st['unknown_codes'][$n[0]] ?? 0) + 1; continue; }
                $st['filled']++; $st['cost'] += (float) $n[3]; $st['by_supplier'][$n[0]] = ($st['by_supplier'][$n[0]] ?? 0) + 1;
                if ($apply) DB::table('t_sales')->where('id', $s->id)->update(['bought_vendor_id' => (int) $v->id, 'bought_ref' => mb_substr((string) $n[1], 0, 50), 'bought_date' => $s->d_order, 'bought_qty' => $n[2] ?: (int) $s->qty,
                    'bought_rate' => ($n[2] ?: (int) $s->qty) > 0 ? round($n[3] / ($n[2] ?: (int) $s->qty), 2) : null, 'bought_total' => $n[3], 'bought_local' => 0, 'ds_note' => mb_substr('Bought ' . $n[0] . ' · order ' . $n[1] . ' · cost ' . number_format((float) $n[3], 2) . ' (from the buy note)', 0, 250)]);
            }
        });
        $st['cost'] = round($st['cost'], 2); arsort($st['unknown_codes']); $st['unknown_codes'] = array_slice($st['unknown_codes'], 0, 12, true); $st['apply'] = $apply;
        return $st;
    }

    /**
     * Lines that must not go into the month: (1) the order line is already in the sales history of this shop (the old years the tool holds) – loading it again would be the same sale twice;
     * (2) the price is in another currency than most of the file (a $ sale in a £ report) – the tool would read the number as pounds. Both are counted and said, never dropped silently.
     */
    private static function setAside(array $rows, array $head, int $shop): array
    {
        $l = array_map(fn ($c) => mb_strtolower(trim((string) $c)), $head); $io = array_search('order number', $l, true); $ic = array_search('custom label', $l, true); $ip = array_search('sold for', $l, true);
        $cur = fn ($r) => $ip === false ? '' : mb_strtoupper((string) preg_replace('/[\d.,\s\-]/u', '', (string) ($r[$ip] ?? ''))); $n = []; foreach ($rows as $r) { $c = $cur($r); if ($c !== '') $n[$c] = ($n[$c] ?? 0) + 1; } arsort($n); $main = (string) array_key_first($n);
        $hist = []; if ($io !== false) foreach (array_chunk(array_values(array_unique(array_map(fn ($r) => (string) $r[$io], $rows))), 500) as $ch)
            foreach (DB::table('t_sales')->where('fk_id_branch', $shop)->where('sale_source', 'history')->whereIn('order_no', $ch)->get(['order_no', 'sku']) as $h) $hist[mb_strtolower($h->order_no . '|' . $h->sku)] = 1;
        $keep = []; $st = ['in_history' => 0, 'other_currency' => 0];
        foreach ($rows as $r) { $c = $cur($r);
            if ($c !== '' && $main !== '' && $c !== $main) { $st['other_currency']++; continue; }
            if ($io !== false && $ic !== false && isset($hist[mb_strtolower((string) $r[$io] . '|' . trim((string) ($r[$ic] ?? '')))])) { $st['in_history']++; continue; }
            $keep[] = $r; }
        return [$keep, $st];
    }

    /**
     * Every eBay orders report kept → Sales import, month by month. $apply false = only say what would happen. Returns one line per file and month.
     * $shops: ['file name' => shop id] for the files whose shop the tool could not find by itself.
     */
    public static function loadEbayOrders(?object $u, bool $apply, array $shops = [], array $done = [], int $budget = 0): array
    {
        self::need($u); Auth::login($u); $shops = self::remember($shops); $out = []; $parts = self::ebayParts($u, $shops, $out); $t0 = microtime(true); self::$more = false; if ($done) $out = [];
        foreach ($parts as $months) { ksort($months);
            foreach ($months as $ym => $p) {
                $shop = $p['shop']; $part = $p['rows']; $head = $p['head']; $key = $shop->id . '|' . $ym; if (in_array($key, $done, true)) continue;
                if ($budget && microtime(true) - $t0 > $budget) { self::$more = true; break 2; }      // a long load goes in slices: the page asks again for the rest
                Context::set((int) $shop->fk_id_ent, (int) $u->id);
                $line = ['key' => $key, 'file' => $p['file'], 'shop' => SalesImport::label($shop), 'month' => $ym, 'rows' => count($part)] + (! empty($p['how']) ? ['shop_by' => $p['how']] : []);
                [$part, $aside] = self::setAside($part, $head, (int) $shop->id); $line += $aside;
                if (! $part) { $out[] = $line + ['state' => 'NOTHING_NEW', 'message' => 'Every line of this month is already in the sales history of the shop, or is in another currency.']; continue; }
                $tmp = tempnam(sys_get_temp_dir(), 'mopd'); $name = preg_replace('/[^A-Za-z0-9\-]/', '', (string) $shop->shop_no) . '_' . strtolower(date('M', strtotime($ym . '-01'))) . substr($ym, 2, 2) . '.csv';
                $h = fopen($tmp, 'w'); fputcsv($h, $head, ',', '"', ''); foreach ($part as $r) fputcsv($h, $r, ',', '"', ''); fclose($h);
                try {
                    $res = SalesImport::run($tmp, $name, filesize($tmp), ['nature' => 'Normal', 'marketplace' => (int) $shop->fk_id_marketplace, 'shop' => (int) $shop->id, 'month' => (int) substr($ym, 5, 2), 'year' => (int) substr($ym, 0, 4), 'fee' => '0', 'replace' => true, 'sure' => true, 'out_mode' => 'keep'], $u, $apply);
                    $st = $res['stats'] ?? [];
                    $out[] = $line + ['state' => isset($res['stats']) ? ($apply ? 'LOADED' : 'WOULD_LOAD') : 'ASKS', 'saved' => $st['saved'] ?? null, 'errors' => $st['errors'] ?? null, 'unmatched' => $st['unmatched'] ?? null, 'sale' => isset($st['sale']) ? round((float) $st['sale'], 2) : null, 'message' => mb_substr((string) ($res['message'] ?? '') . (! empty($res['errors'][0]['reason']) ? ' First mistake: ' . $res['errors'][0]['reason'] : ''), 0, 300)];
                } catch (\Throwable $e) { $out[] = $line + ['state' => 'REFUSED', 'message' => mb_substr($e->getMessage(), 0, 240)]; }
                @unlink($tmp);
            }
        }
        $all = $done ? array_merge((array) (self::report($u)['lines'] ?? []), $out) : $out;
        usort($all, fn ($a, $b) => [$a['shop'] ?? 'zz', $a['month'] ?? '', $a['file']] <=> [$b['shop'] ?? 'zz', $b['month'] ?? '', $b['file']]);
        file_put_contents(self::dir() . '/report.json', json_encode(['at' => now()->toDateTimeString(), 'apply' => $apply, 'lines' => $all], JSON_PRETTY_PRINT));
        return $done || self::$more ? $out : $all;
    }
    /**
     * The owner files his papers in one folder per shop, named "BAY-<shop number>…": a file under such a folder is that shop's – his own filing beats any guess.
     * A shop number the tool does not have as a shop of that marketplace gets a shop for trying (practice copy only), named after the number.
     */
    /** eBay writes "Seller ID : <name>" at the end of its order report (owner 22:49: "the file has the account's name in it – look there"). */
    public static function sellerId(string $path): ?string
    {
        $h = @fopen($path, 'r'); if (! $h) return null; $size = filesize($path); fseek($h, max(0, $size - 2048)); $tail = (string) fread($h, 2048); fclose($h);
        return preg_match('/Seller\s*ID\s*:\s*([A-Za-z0-9._\-]{2,64})/i', $tail, $m) ? $m[1] : null;
    }

    /** The shop whose account carries this eBay seller name: in the Accounts register (store name / any line) or in the shop's own name – only when exactly one shop fits. */
    public static function shopBySeller(?string $seller): ?object
    {
        if (! $seller) return null; $low = mb_strtolower($seller); $ids = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('mo_acct_register')) {
            foreach (DB::table('mo_acct_register')->where('status', '<>', 'MERGED')->whereNotNull('fk_id_branch')->whereRaw('LOWER(TRIM(store_name)) = ?', [$low])->pluck('fk_id_branch') as $b) $ids[(int) $b] = true;
            foreach (DB::table('mo_acct_items as i')->join('mo_acct_register as r', 'r.id', '=', 'i.fk_id_register')->whereNotNull('r.fk_id_branch')->whereIn('i.kind', ['LOGIN', 'NOTE'])->whereRaw('LOWER(TRIM(i.value)) = ?', [$low])->pluck('r.fk_id_branch') as $b) $ids[(int) $b] = true; }
        foreach (DB::table('t_branches')->where('f_active', 1)->whereRaw('LOWER(shop_name) LIKE ?', ['%' . $low . '%'])->pluck('id') as $b) $ids[(int) $b] = true;
        return count($ids) === 1 ? DB::table('t_branches')->where('id', array_key_first($ids))->first() : null;
    }

    public static function shopFromPath(string $file, string $market, ?object $u): ?object
    {
        if (! preg_match('~(?:^|/)BAY-(\d{3}[A-Z]?)(?![A-Za-z0-9])~i', str_replace('\\', '/', $file), $m)) return null; $no = strtoupper($m[1]);
        $shop = DB::table('t_branches as b')->join('cat_marketplaces as k', 'k.id', '=', 'b.fk_id_marketplace')->where('b.f_active', 1)->where('b.shop_no', $no)->whereRaw('UPPER(k.marketplace_short) LIKE ?', [strtoupper($market) . '%'])->select('b.*')->first();
        if ($shop) return $shop;
        // the shop for trying made for this folder number is remembered – whatever it is called later, the same one is taken again (a renamed one was once made a second time)
        $f = self::dir() . '/shops.json'; $all = is_file($f) ? (array) json_decode((string) file_get_contents($f), true) : []; $key = 'BAY-' . $no . '@' . strtoupper($market);
        if (! empty($all[$key]) && ($have = DB::table('t_branches')->where('id', (int) $all[$key])->first())) return $have;
        $new = self::practiceShop($market, (int) ($u->fk_id_ent ?? 1), $market . ' ' . $no); $all[$key] = (int) $new->id; file_put_contents($f, json_encode($all, JSON_PRETTY_PRINT)); return $new;
    }

    /** The shop chosen for a file: a shop of the tool, or (choice -1) a new shop for trying, made once and then remembered for that file. */
    private static function chosen(string $file, array $shops, string $market, ?object $u, ?string $label = null): ?object
    {
        $v = (int) ($shops[basename($file)] ?? 0); if (! $v) return null; if ($v > 0) return DB::table('t_branches')->where('id', $v)->first();
        $shop = self::practiceShop($market, (int) ($u->fk_id_ent ?? 1), $label); $f = self::dir() . '/shops.json'; $all = is_file($f) ? (array) json_decode((string) file_get_contents($f), true) : [];
        $all[basename($file)] = (int) $shop->id; file_put_contents($f, json_encode($all, JSON_PRETTY_PRINT)); return $shop;
    }

    /**
     * A file of a marketplace account the tool has no shop for yet (there is no Amazon shop in the tool): a shop FOR TRYING is made in the practice copy – numbered P01, P02 …
     * and named "Practice shop – …" so nobody takes it for a real one. Only on the practice copy; the real tool gets its shops from the owner.
     */
    public static function practiceShop(string $market, int $ent, ?string $label = null): object
    {
        $name = 'Practice shop – ' . ($label ?: $market) . ' (made for trying)'; if (Sandbox::site() && ($have = DB::table('t_branches')->where('shop_name', $name)->first())) return $have;      // one practice shop per account: the files of one marketplace account share it
        if (! Sandbox::site()) throw new \InvalidArgumentException('A shop for trying is made only on the practice copy.');
        $mp = DB::table('cat_marketplaces')->whereRaw('UPPER(marketplace_short) = ?', [strtoupper($market)])->first();
        $mpId = $mp ? (int) $mp->id : (int) DB::table('cat_marketplaces')->insertGetId(RecordService::fillNotNull('cat_marketplaces', ['fk_id_ent' => $ent, 'marketplace_short' => $market, 'marketplace_descr' => $market, 'f_active' => 1]));
        $n = 1; while (DB::table('t_branches')->where('shop_no', $no = 'P' . str_pad((string) $n, 2, '0', STR_PAD_LEFT))->exists()) $n++;
        $id = DB::table('t_branches')->insertGetId(RecordService::fillNotNull('t_branches', ['fk_id_ent' => $ent, 'fk_id_marketplace' => $mpId, 'shop_no' => $no, 'iso_branch' => $no, 'shop_name' => $name, 'f_active' => 1]));
        return DB::table('t_branches')->where('id', $id)->first();
    }

    /** The shop a person chose for a file is kept (beside the files), so Check and then Load need the choice once. */
    private static function remember(array $shops): array
    {
        $f = self::dir() . '/shops.json'; $old = is_file($f) ? (array) json_decode((string) file_get_contents($f), true) : []; $all = array_filter(array_map('intval', $shops)) + array_map('intval', $old);
        if ($all != $old) file_put_contents($f, json_encode($all, JSON_PRETTY_PRINT)); return $all;
    }

    /** Every active shop, for the money files whose shop the tool cannot tell by itself. */
    public static function allShops(): array
    {
        return DB::table('t_branches')->where('f_active', 1)->orderBy('shop_no')->get(['id', 'shop_no', 'shop_name'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => SalesImport::label($b)])->all();
    }

    public static function moneyReport(?object $u): ?array { self::need($u); $f = self::dir() . '/report_money.json'; return is_file($f) ? json_decode((string) file_get_contents($f), true) : null; }

    /**
     * The marketplace money files kept here (TikTok settlement workbook, Amazon date range report, Amazon settlement V2, eBay transaction report) → Money › Settlements,
     * through the same reader and the same checks as the Settlements screen (MarketplaceFiles::import). The shop is found from the order numbers the tool already knows,
     * or given in $shops ['file name' => shop id]. $apply false = everything is done and then undone, so the count is the true count and nothing is kept.
     */
    public static function loadMoney(?object $u, bool $apply, array $shops = [], array $done = [], int $budget = 0): array
    {
        self::need($u); Auth::login($u); $shops = self::remember($shops); $out = []; $seen = []; $t0 = microtime(true); self::$more = false;
        foreach (self::files($u) as $f) {
            $path = self::dir() . '/' . $f['file']; $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)); if (! in_array($ext, ['csv', 'txt', 'xlsx'], true) || $f['kind'] === 'eBay orders report') continue;
            if (in_array($f['file'], $done, true)) { $seen[md5_file($path)] = $f['file']; continue; }
            if ($budget && microtime(true) - $t0 > $budget) { self::$more = true; break; }
            try { $x = MarketplaceFiles::read($path, $ext, []); } catch (\Throwable $e) { continue; }      // not a money file the tool reads
            if (! isset(MarketplaceFiles::FORMATS[$x['format']]) || $x['format'] === 'MAPPED') continue;
            $line = ['key' => $f['file'], 'file' => $f['file'], 'format' => MarketplaceFiles::FORMATS[$x['format']]]; $hash = md5_file($path); $x_format = $x['format']; $x_cur = (string) ($x['currency'] ?? '');
            if (isset($seen[$hash])) { $out[] = $line + ['state' => 'SAME', 'message' => 'The same file as ' . $seen[$hash] . ' – taken once.']; continue; } $seen[$hash] = $f['file'];
            try { $tk = $x['format'] === 'TIKTOK' ? SettlementService::readTikTok($path)['rows'] : null; $orders = array_column($tk ?? $x['lines'] ?? [], 'order_id'); $ids = $tk ? array_column($tk, 'sku_id') : []; $skus = $tk ? [] : array_column($x['lines'] ?? [], 'sku'); unset($tk); } catch (\Throwable $e) { $out[] = $line + ['state' => 'REFUSED', 'message' => mb_substr($e->getMessage(), 0, 240)]; continue; }
            $orders = array_values(array_unique(array_filter(array_map(fn ($o) => trim((string) $o), $orders)))); $line['orders'] = count($orders); unset($x);
            $shop = self::chosen($f['file'], $shops, ['TIKTOK' => 'TIKTOK', 'EBAY' => 'EBAY'][$x_format] ?? 'Amazon', $u, isset(['TIKTOK' => 1, 'EBAY' => 1][$x_format]) ? null : trim('Amazon ' . $x_cur)) ?? ($x_format === 'EBAY' ? self::shopFromPath($f['file'], 'EBAY', $u) : null) ?? self::shopOf($orders, max(2, min(20, intdiv(count($orders), 2))));
            if (! $shop) { [$shop, $how, $clue] = self::shopByClues($ids, $skus, ['TIKTOK' => 'TIKTOK', 'EBAY' => 'EBAY'][$x_format] ?? 'AMAZON'); if ($shop) $line['shop_by'] = $how; }
            if (! $shop) { $out[] = $line + ['state' => 'NO_SHOP', 'message' => 'The tool does not know these order numbers – say which shop this file is.' . ($clue ?? '')]; continue; }
            $line['shop'] = SalesImport::label($shop); Context::set((int) $shop->fk_id_ent, (int) $u->id); DB::beginTransaction();
            try { $r = MarketplaceFiles::import((int) $shop->fk_id_ent, (int) $shop->id, $path, basename($f['file'])); $apply ? DB::commit() : DB::rollBack();
                $out[] = $line + ['state' => $apply ? 'LOADED' : 'WOULD_LOAD', 'statements' => (int) ($r['statements_new'] ?? 0), 'statements_already' => (int) ($r['statements_already'] ?? 0), 'lines' => (int) ($r['lines_new'] ?? 0), 'lines_already' => (int) ($r['lines_already'] ?? 0),
                    'refund_proposals' => (int) ($r['refund_proposals'] ?? 0), 'period' => isset($r['period']) ? implode(' → ', array_filter((array) $r['period'])) : null];
            } catch (\Throwable $e) { DB::rollBack(); $out[] = $line + ['state' => 'REFUSED', 'message' => mb_substr($e->getMessage(), 0, 240)]; }
        }
        $all = $done ? array_merge((array) (self::moneyReport($u)['lines'] ?? []), $out) : $out;
        file_put_contents(self::dir() . '/report_money.json', json_encode(['at' => now()->toDateTimeString(), 'apply' => $apply, 'lines' => $all], JSON_PRETTY_PRINT));
        return $out;
    }
    /**
     * One supplier file filed under several shops: whose is it? The staff write the supplier's order number in the buy note of the sale line – the shop whose notes
     * hold this file's order numbers is its owner (a clear lead: at least 5, and three times the next shop). [md5 => ['shop' => id or 0, 'n' => shops it is filed under]]
     */
    private static function sharedOwners(?object $u): array
    {
        $by = [];
        foreach (self::files($u) as $f) { $path = self::dir() . '/' . $f['file']; if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'csv' || ! preg_match('~(?:^|/)BAY-\d{3}~i', $f['file'])) continue;
            $h = fopen($path, 'r'); $first = (string) fgets($h); fclose($h); if (stripos($first, 'Order Id') === false || stripos($first, 'Buyer Full Name') === false) continue;
            $shop = self::shopFromPath($f['file'], 'EBAY', $u); if ($shop) $by[md5_file($path)][(int) $shop->id] = $path; }
        $out = []; $notes = [];
        foreach ($by as $hash => $shops) { if (count($shops) < 2) continue; $ids = [];
            $h = fopen(reset($shops), 'r'); if (fread($h, 3) !== "\xEF\xBB\xBF") rewind($h); $head = array_map(fn ($c) => trim((string) $c), (array) fgetcsv($h, null, ',', '"', '')); $io = array_search('Order Id', $head, true);
            while ($io !== false && ($r = fgetcsv($h, null, ',', '"', '')) !== false) if (isset($r[$io]) && trim((string) $r[$io]) !== '') $ids[trim((string) $r[$io])] = 1; fclose($h);
            $n = [];
            foreach (array_keys($shops) as $sid) { if (! isset($notes[$sid])) { $notes[$sid] = [];
                    DB::table('t_sales')->where('fk_id_branch', $sid)->where('raw_csv', 'like', '%item note%')->orderBy('id')->chunkById(1000, function ($rows) use (&$notes, $sid) { foreach ($rows as $s) foreach ((array) json_decode((string) $s->raw_csv, true) as $k => $v) if (mb_strtolower(trim((string) $k)) === 'my item note' && preg_match_all('/(?<!\d)\d{12,20}(?!\d)/', (string) $v, $m)) foreach ($m[0] as $x) $notes[$sid][$x] = 1; }, 'id'); }
                $n[$sid] = count(array_intersect_key($ids, $notes[$sid])); }
            arsort($n); $k = array_keys($n); $out[$hash] = ['shop' => $n[$k[0]] >= 5 && (! isset($k[1]) || $n[$k[1]] * 3 <= $n[$k[0]]) ? (int) $k[0] : 0, 'n' => count($shops)]; }
        return $out;
    }

    public static function supplierReport(?object $u): ?array { self::need($u); $f = self::dir() . '/report_supplier.json'; return is_file($f) ? json_decode((string) file_get_contents($f), true) : null; }

    /** The columns of AliExpress' own order export, by the field the supplier-orders upload keeps (its guess takes "Total discount" for the total – here the map is given). */
    /**
     * AliExpress' own order export, as csv or xlsx, with its headings written either way ("Order Status" / "Order status", "Buyer address" / "Buyer address line 1" …)
     * → a csv with the headings this reader knows. Null when the file is not such an export. (Found with Audit Desk's test files, 19-12.)
     */
    public static function aliCsv(string $path): ?string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)); if (! in_array($ext, ['csv', 'xlsx'], true)) return null;
        if ($ext === 'xlsx') { try { $rows = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path)->setReadDataOnly(true)->load($path)->getSheet(0)->toArray(null, true, false, false); } catch (\Throwable $e) { return null; } }
        else { $h = fopen($path, 'r'); if (fread($h, 3) !== "\xEF\xBB\xBF") rewind($h); $rows = []; while (($r = fgetcsv($h, null, ',', '"', '')) !== false) { $rows[] = $r; if (count($rows) > 20000) break; } fclose($h); }
        $head = array_map(fn ($c) => trim((string) $c), (array) ($rows[0] ?? [])); $canon = []; $alias = ['buyer address line 1' => 'Buyer address', 'buyer postcode' => 'Buyer ZIP', 'buyer county' => 'Buyer region', 'buyer phone' => 'Buyer Phone Number', 'shipping cost' => 'Total Shipping'];
        foreach (array_merge(array_values(self::ALI_EXPORT), ['Order Status', 'Buyer Full Name']) as $c) $canon[mb_strtolower($c)] = $c;
        $new = array_map(fn ($c) => $canon[mb_strtolower($c)] ?? ($alias[mb_strtolower($c)] ?? $c), $head);
        if (array_diff(['Order Id', 'Order date', 'Order Status', 'Item title', 'Total price', 'Buyer Full Name'], $new)) return null;
        if ($ext === 'csv' && $new === $head) return $path;
        $tmp = sys_get_temp_dir() . '/mo_ali_' . md5($path . filemtime($path)) . '.csv'; $t = fopen($tmp, 'w'); fputcsv($t, $new, ',', '"', ''); foreach (array_slice($rows, 1) as $r) if (array_filter($r, fn ($x) => $x !== null && $x !== '')) fputcsv($t, array_map(fn ($x) => $x === null ? '' : (string) $x, $r), ',', '"', ''); fclose($t);
        return $tmp;
    }

    private const ALI_EXPORT = ['order_no' => 'Order Id', 'd_order' => 'Order date', 'item_title' => 'Item title', 'variant' => 'Item attributes', 'qty' => 'Item quantity', 'unit_price' => 'Item price', 'shipping_cost' => 'Total Shipping', 'total_cost' => 'Total price',
        'currency' => 'Currency', 'order_status' => 'Order Status', 'tracking_no' => 'Tracking number', 'ship_name' => 'Buyer Full Name', 'ship_full_address' => 'Buyer address', 'ship_city' => 'Buyer city', 'ship_county' => 'Buyer region', 'ship_postcode' => 'Buyer ZIP', 'ship_country' => 'Buyer country', 'ship_phone' => 'Buyer Phone Number'];

    /**
     * The supplier's order exports kept here (AliExpress "My orders" export, filed by the owner under the shop's folder) → Orders › Drop-shipping supplier orders, through the
     * same upload as the screen (DsUpload: repeated lines ignored, lines of one order joined, undo in its history). One upload per shop and order month; after each the
     * sale lines of that shop and month that found no product are matched with them again by the tool itself. Orders never paid or cancelled (Expired, To pay, Canceled) are
     * no purchases and are left out, counted. The same file filed under several shops is one supplier account used for several shops: it is loaded for each of them –
     * the match takes only that shop's buyers; said in the line.
     */
    public static function loadSupplier(?object $u, bool $apply): array
    {
        self::need($u); Auth::login($u); $out = []; $filed = [];
        $plat = (int) DB::table('drp_platforms')->where('f_active', 1)->where('platform_name', 'like', 'Ali%')->value('id'); if (! $plat) $plat = (int) DB::table('drp_platforms')->insertGetId(RecordService::fillNotNull('drp_platforms', ['platform_name' => 'AliExpress', 'f_active' => 1]));
        $owners = self::sharedOwners($u);
        foreach (self::files($u) as $f) { $path = self::aliCsv(self::dir() . '/' . $f['file']); if ($path === null) continue;
            $h = fopen($path, 'r'); if (fread($h, 3) !== "\xEF\xBB\xBF") rewind($h); $head = fgetcsv($h, null, ',', '"', ''); if (! $head) { fclose($h); continue; } $head = array_map(fn ($c) => trim((string) $c), $head);
            if (array_diff(['Order Id', 'Order date', 'Order Status', 'Item title', 'Total price', 'Buyer Full Name'], $head)) { fclose($h); continue; }
            $shop = self::shopFromPath($f['file'], 'EBAY', $u); $hash = md5_file($path); $line = ['file' => $f['file']];
            if (! $shop) { fclose($h); $out[] = $line + ['state' => 'NO_SHOP', 'message' => 'This supplier file is not under a shop folder (BAY-<shop number>) – the tool cannot say whose buys these are.']; continue; }
            if (isset($filed[$hash][(int) $shop->id])) { fclose($h); continue; } $filed[$hash][(int) $shop->id] = 1; $shared = isset($owners[$hash]) ? $owners[$hash]['n'] : 1;
            if (isset($owners[$hash]) && $owners[$hash]['shop'] !== (int) $shop->id) { fclose($h); $o = $owners[$hash]['shop'] ? DB::table('t_branches')->where('id', $owners[$hash]['shop'])->first() : null;
                $out[] = $line + ['shop' => SalesImport::label($shop), 'shared' => $shared, 'state' => 'SHARED', 'message' => $o ? 'The same file is in the folder of ' . SalesImport::label($o) . ' and its order numbers are written in that shop\'s buy notes – it is that shop\'s. This shop\'s own buying report is not in the files.' : 'The same file is filed under ' . $shared . ' shops and no shop\'s buy notes hold its order numbers – the tool cannot say whose it is. Not loaded.']; continue; }
            $ix = array_flip($head); $by = []; $gone = 0;
            while (($r = fgetcsv($h, null, ',', '"', '')) !== false) { if (count($r) < count($head)) continue; if (preg_match('/^(expired|to pay|cancel|closed)/i', trim((string) $r[$ix['Order Status']]))) { $gone++; continue; }
                $dv = trim((string) $r[$ix['Order date']]); $d = \DateTime::createFromFormat('!M j, Y', $dv) ?: (\DateTime::createFromFormat('!Y-m-d', substr($dv, 0, 10)) ?: (\DateTime::createFromFormat('!d/m/Y', $dv) ?: null)); if (! $d) continue; $by[$d->format('Y-m')][] = $r; } fclose($h); ksort($by);      // owner 19-12: AliExpress writes the date in more than one way
            Context::set((int) $shop->fk_id_ent, (int) $u->id);
            foreach ($by as $ym => $rows) { [$y, $m] = array_map('intval', explode('-', $ym)); $l = $line + ['shop' => SalesImport::label($shop), 'month' => $ym, 'rows' => count($rows), 'not_paid' => $gone, 'shared' => $shared > 1 ? $shared : null]; $gone = 0;
                $tmp = tempnam(sys_get_temp_dir(), 'pds') . '.csv'; $t = fopen($tmp, 'w'); fputcsv($t, $head, ',', '"', ''); $iq = $ix['Item quantity'] ?? null; foreach ($rows as $r) { if ($iq !== null && preg_match('/^\d+\.0+$/', trim((string) $r[$iq]))) $r[$iq] = (string) (int) $r[$iq]; fputcsv($t, $r, ',', '"', ''); } fclose($t);      // the export writes 4.00 for 4
                try { $st = DsUpload::stage($tmp, $shop->shop_no . '_' . $ym . '_supplier.csv', (int) filesize($tmp), ['marketplace' => (int) $shop->fk_id_marketplace, 'shop' => (int) $shop->id, 'month' => $m, 'year' => $y, 'platform' => $plat, 'mode' => 'skip'], $u);
                    $res = DsUpload::run($st['token'], ['mapping' => array_intersect(self::ALI_EXPORT, $head), 'default_currency' => 'GBP', 'date_order' => 'AUTO', 'mode' => 'skip'], $u, $apply);
                    $s = (array) ($res['stats'] ?? []); $out[] = $l + ['state' => $apply ? 'LOADED' : 'WOULD_LOAD', 'new' => (int) ($s['new'] ?? 0), 'already' => (int) ($s['ignored'] ?? 0) + (int) ($s['replaced'] ?? 0), 'joined' => (int) ($s['joined'] ?? 0), 'mistakes' => (int) ($s['errors'] ?? 0), 'message' => mb_substr((string) ($res['message'] ?? '') . (! empty($res['errors'][0]['reason']) ? ' First mistake: ' . $res['errors'][0]['reason'] : ''), 0, 300)];
                } catch (\Throwable $e) { $out[] = $l + ['state' => 'REFUSED', 'message' => mb_substr($e->getMessage(), 0, 240)]; }
                @unlink($tmp); @unlink(substr($tmp, 0, -4)); }
        }
        file_put_contents(self::dir() . '/report_supplier.json', json_encode(['at' => now()->toDateTimeString(), 'apply' => $apply, 'lines' => $out], JSON_PRETTY_PRINT));
        return $out;
    }
    /**
     * AliExpress' export leaves the buyer's name and address EMPTY on almost every completed order, so the tool's match by buyer cannot find them. The sure link is the
     * supplier's order number: the staff write it in the buy note of the sale line (read by readBuyNotes into "bought ref") and the supplier file carries the same number.
     * A sale line without a product whose bought ref is the order number of a supplier order of the SAME shop is linked to it with the tool's own link (history kept,
     * cost from the supplier order). One supplier order links to one sale line. $apply false = only count.
     */
    public static function linkBuys(?object $u, bool $apply): array
    {
        self::need($u); Auth::login($u); $st = ['with_ref' => 0, 'found' => 0, 'linked' => 0, 'taken' => 0, 'refused' => 0, 'by_shop' => [], 'apply' => $apply];
        DB::table('t_sales')->where('sale_source', 'unmatched')->whereNotNull('bought_ref')->where('bought_ref', '<>', '')->orderBy('id')->chunkById(500, function ($rows) use (&$st, $apply, $u) {
            foreach ($rows as $s) { $st['with_ref']++; $it = DB::table('drp_items')->where('fk_id_branch', $s->fk_id_branch)->where('order_no', trim((string) $s->bought_ref))->orderBy('id')->first(); if (! $it) continue; $st['found']++;
                if (DB::table('t_sales')->where('fk_drp_item', $it->id)->exists()) { $st['taken']++; continue; }
                if (! $apply) { $st['linked']++; continue; }
                try { Context::set((int) $s->fk_id_ent, (int) $u->id); DsMatch::link((int) $s->id, (int) $it->id, 'Supplier order number ' . $it->order_no . ' is written in the buy note', $u); $st['linked']++; $st['by_shop'][(int) $s->fk_id_branch] = ($st['by_shop'][(int) $s->fk_id_branch] ?? 0) + 1; }
                catch (\Throwable $e) { $st['refused']++; $st['first_refusal'] ??= mb_substr($e->getMessage(), 0, 160); } }
        });
        // the note holds the supplier's order number but no cost the reader knows (or the SKU names no supplier): the bare number is looked up in that shop's supplier orders
        $shops = DB::table('drp_items')->distinct()->pluck('fk_id_branch')->all(); $st['by_note'] = 0;
        if ($shops) DB::table('t_sales')->where('sale_source', 'unmatched')->whereIn('fk_id_branch', $shops)->where(fn ($w) => $w->whereNull('bought_ref')->orWhere('bought_ref', ''))->where('raw_csv', 'like', '%item note%')->orderBy('id')->chunkById(500, function ($rows) use (&$st, $apply, $u) {
            foreach ($rows as $s) { $note = ''; foreach ((array) json_decode((string) $s->raw_csv, true) as $h => $v) if (mb_strtolower(trim((string) $h)) === 'my item note') $note = (string) $v;
                if (! preg_match_all('/(?<!\d)\d{12,20}(?!\d)/', $note, $m)) continue;
                $it = DB::table('drp_items')->where('fk_id_branch', $s->fk_id_branch)->whereIn('order_no', array_unique($m[0]))->whereNotIn('id', DB::table('t_sales')->whereNotNull('fk_drp_item')->select('fk_drp_item'))->orderBy('id')->first(); if (! $it) continue; $st['found']++;
                if (! $apply) { $st['linked']++; $st['by_note']++; continue; }
                try { Context::set((int) $s->fk_id_ent, (int) $u->id); DsMatch::link((int) $s->id, (int) $it->id, 'Supplier order number ' . $it->order_no . ' is written in the buy note', $u); DB::table('t_sales')->where('id', $s->id)->update(['bought_ref' => mb_substr((string) $it->order_no, 0, 50)]);
                    $st['linked']++; $st['by_note']++; $st['by_shop'][(int) $s->fk_id_branch] = ($st['by_shop'][(int) $s->fk_id_branch] ?? 0) + 1; }
                catch (\Throwable $e) { $st['refused']++; $st['first_refusal'] ??= mb_substr($e->getMessage(), 0, 160); } }
        });
        return $st;
    }
}
