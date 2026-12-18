<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * A SKU sheet checked against the SKU centre (owner 18-12 16:22: "all our SKUs are in these sheets – look, match, alert the duplicates").
 * Any workbook / csv: every sheet that has a "SKU" heading is read, whatever its other columns are. Each SKU is one of:
 *   FOUND – the tool knows it (warehouse SKU, a shop's listing SKU, a remembered old name, or found inside the SKU by the resolver);
 *   NEW   – the tool has no product for it;
 * and the sheet's own double entries (the same SKU written more than once) are counted and shown.
 * With a shop chosen, the found SKUs that shop does not have yet are added as its listing SKUs (drafts – nothing goes to the marketplace).
 */
class SkuSheet
{
    /** Sheets as [title => rows]. Reads xlsx / xls / csv, and a text file of several sheets ("## Sheet name: X" before each). */
    private static function read(string $path, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (in_array($ext, ['xlsx', 'xls'], true)) { $wb = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path)->setReadDataOnly(true)->load($path); $out = [];
            foreach ($wb->getAllSheets() as $s) $out[$s->getTitle()] = $s->toArray(null, true, false, false); return $out; }
        $out = []; $cur = 'Sheet'; $f = fopen($path, 'r'); $first = true;
        while (($line = fgets($f)) !== false) { if ($first) { $line = preg_replace('/^\xEF\xBB\xBF/', '', $line); $first = false; }
            if (preg_match('/^##\s*Sheet name:\s*(.+?)\s*$/', $line, $m)) { $cur = $m[1]; continue; }
            if (trim($line) === '') continue; $out[$cur][] = str_getcsv($line); }
        fclose($f); return $out;
    }

    /** The columns of one sheet: [header row index, ['sku' => col, 'name' => col, 'price' => col, 'qty' => col, 'batch' => col, 'supplier' => col]] or null when it has no SKU heading. */
    public static function columns(array $rows): ?array
    {
        foreach (array_slice($rows, 0, 4, true) as $i => $r) { $c = [];
            foreach ((array) $r as $k => $h) { $h = mb_strtolower(trim((string) $h)); if ($h === '') continue;
                if (! isset($c['sku']) && preg_match('/^(skus?|custom label|sku code|seller sku)$/', $h)) $c['sku'] = $k;
                elseif (! isset($c['name']) && preg_match('/^(product name|product|name|title|item)$/', $h)) $c['name'] = $k;
                elseif (! isset($c['price']) && preg_match('/^(unit price|price|raw price|cost|listed price)$/', $h)) $c['price'] = $k;
                elseif (! isset($c['qty']) && preg_match('/^(qty|quantity|total qunatity|total quantity|stock)$/', $h)) $c['qty'] = $k;
                elseif (! isset($c['batch']) && str_contains($h, 'batch')) $c['batch'] = $k;
                elseif (! isset($c['supplier']) && str_contains($h, 'supplier')) $c['supplier'] = $k; }
            if (isset($c['sku'])) return [$i, $c]; }
        return null;
    }

    public static function check(?object $u, string $path, string $name, int $shopId, bool $apply): array
    {
        SkuCentre::check($u, []);      // the same door as the SKU centre (switched on, Owner / Manager)
        $ent = (int) Context::ent(); $shop = $shopId ? (DB::table('t_branches')->where('id', $shopId)->where('fk_id_ent', $ent)->where('f_active', 1)->first() ?? throw new \InvalidArgumentException('Shop not found or not active.')) : null;
        if ($apply && ! $shop) throw new \InvalidArgumentException('Choose the shop these SKUs belong to first.');
        $lines = []; $sheets = []; $skipped = [];
        foreach (self::read($path, $name) as $title => $rows) { $cols = self::columns($rows); if (! $cols) { $skipped[] = (string) $title; continue; } [$hi, $c] = $cols; $n = 0; $lastName = ''; $lastStem = '';
            foreach (array_slice($rows, $hi + 1) as $r) { $sku = trim(preg_replace('/\s+/', ' ', (string) ($r[$c['sku']] ?? ''))); if ($sku === '' || mb_strlen($sku) < 3 || mb_strlen($sku) > 80 || ! preg_match('/[A-Za-z0-9]/', $sku) || preg_match('/^(skus?|total)$/i', $sku)) continue;
                $nm = isset($c['name']) ? trim((string) ($r[$c['name']] ?? '')) : ''; $stem = mb_strtolower(explode('-', $sku)[0]);
                if ($nm !== '') { $lastName = $nm; $lastStem = $stem; } elseif ($stem === $lastStem) $nm = $lastName;      // the lines of one product: its name is written on the first only
                $num = fn (string $k) => isset($c[$k]) && is_numeric($v = trim((string) ($r[$c[$k]] ?? ''))) ? (float) $v : null; $txt = fn (string $k) => isset($c[$k]) ? mb_substr(trim((string) ($r[$c[$k]] ?? '')), 0, 60) : '';
                $lines[] = ['sku' => $sku, 'key' => mb_strtolower($sku), 'name' => mb_substr($nm, 0, 120), 'price' => $num('price'), 'qty' => $num('qty'), 'batch' => $txt('batch'), 'supplier' => $txt('supplier'), 'sheet' => (string) $title]; $n++; }
            $sheets[] = ['sheet' => (string) $title, 'lines' => $n]; }
        if (! $lines) throw new \InvalidArgumentException('No sheet of this file has a "SKU" heading' . ($skipped ? ' (sheets seen: ' . implode(', ', array_slice($skipped, 0, 8)) . ')' : '') . '.');
        // what the tool knows – read once
        $central = []; foreach (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->whereRaw("TRIM(COALESCE(SKU_VENDOR,'')) <> ''")->get(['id', 'SKU_VENDOR as s']) as $p) $central[mb_strtolower(trim((string) $p->s))][] = (int) $p->id;
        $listing = []; $inShop = [];
        foreach (DB::table('t_product_listings as l')->leftJoin('t_branches as b', 'b.id', '=', 'l.fk_id_branch')->where('l.fk_id_ent', $ent)->where('l.fk_id_product', '>', 0)->whereRaw("TRIM(COALESCE(l.marketplace_sku,'')) <> ''")->get(['l.fk_id_product as p', 'l.marketplace_sku as s', 'l.fk_id_branch as b', 'b.shop_no']) as $l) {
            $k = mb_strtolower(trim((string) $l->s)); $listing[$k][(int) $l->p] = (string) $l->shop_no; if ($shop && (int) $l->b === (int) $shop->id) $inShop[$k] = true; }
        $alias = DB::table('mo_sku_aliases')->where('fk_id_ent', $ent)->get(['alias_key', 'fk_id_product'])->mapWithKeys(fn ($a) => [mb_strtolower(trim((string) $a->alias_key)) => (int) $a->fk_id_product])->all();
        $mp = (int) ($shop->fk_id_marketplace ?? 0); $times = array_count_values(array_column($lines, 'key')); $seen = []; $rows = []; $t = ['Lines in the file' => count($lines), 'Different SKUs' => count($times), 'Found in the tool' => 0, 'New – no product yet' => 0, 'Written more than once' => count(array_filter($times, fn ($n) => $n > 1)), 'One SKU, two products' => 0];
        if ($shop) $t['Found, not yet in this shop'] = 0; $todo = [];
        foreach ($lines as $l) { $k = $l['key']; if (isset($seen[$k])) { $seen[$k]['sheets'][$l['sheet']] = true; foreach (['name', 'price', 'qty', 'batch', 'supplier'] as $f) if (($seen[$k][$f] ?? '') === '' || $seen[$k][$f] === null) $seen[$k][$f] = $l[$f]; continue; } $seen[$k] = $l + ['sheets' => [$l['sheet'] => true]]; }
        foreach ($seen as $k => $l) { $ids = []; $where = '';
            if (isset($central[$k])) { $ids = $central[$k]; $where = 'warehouse SKU'; }
            if (isset($listing[$k])) { foreach (array_keys($listing[$k]) as $pid) $ids[] = $pid; $where = $where ?: 'listing SKU of shop ' . implode(', ', array_unique(array_values($listing[$k]))); }
            if (! $ids && isset($alias[$k])) { $ids = [$alias[$k]]; $where = 'a remembered old name'; }
            if (! $ids && ($r = SkuResolver::find($ent, $mp, $l['sku']))) { $ids = [$r[0]]; $where = 'found inside the SKU (' . $r[1] . ')'; }
            $ids = array_values(array_unique($ids)); $state = ! $ids ? 'NEW' : (count($ids) > 1 ? 'TWO_PRODUCTS' : 'FOUND');
            if ($state === 'FOUND') $t['Found in the tool']++; elseif ($state === 'NEW') $t['New – no product yet']++; else $t['One SKU, two products']++;
            $need = $shop && $state === 'FOUND' && ! isset($inShop[$k]); if ($need) { $t['Found, not yet in this shop']++; $todo[] = [$ids[0], $l['sku'], $l['name']]; }
            $rows[] = ['sku' => $l['sku'], 'name' => $l['name'], 'price' => $l['price'], 'qty' => $l['qty'], 'batch' => $l['batch'], 'supplier' => $l['supplier'], 'sheets' => implode(', ', array_keys($l['sheets'])), 'times' => $times[$k], 'state' => $state, 'where' => $where, 'product' => $ids[0] ?? null, 'to_add' => $need]; }
        $names = DB::table('t_product_vendors')->whereIn('id', array_values(array_unique(array_filter(array_column($rows, 'product')))))->pluck('product_name_vendor', 'id'); foreach ($rows as &$r) $r['product_name'] = $r['product'] ? (string) ($names[$r['product']] ?? '') : ''; unset($r);
        $added = 0;
        if ($apply) DB::transaction(function () use ($todo, $shop, $ent, $u, &$added) {
            foreach ($todo as [$pid, $sku, $nm]) { $id = (int) DB::table('t_product_listings')->insertGetId(RecordService::fillNotNull('t_product_listings', ['fk_id_ent' => $ent, 'fk_id_product' => $pid, 'fk_id_branch' => $shop->id, 'fk_id_marketplace' => $shop->fk_id_marketplace, 'marketplace_sku' => $sku, 'listing_title' => mb_substr($nm !== '' ? $nm : (string) DB::table('t_product_vendors')->where('id', $pid)->value('product_name_vendor'), 0, 250), 'status' => 'DRAFT', 'f_active' => 1, 'f_sku_by_system' => 0, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]));
                Audit::log('t_product_listings', $id, 'INSERT', ['marketplace_sku' => [null, $sku], 'by' => 'SKU sheet'], 'SKU centre – sheet', $ent); $added++; } });
        usort($rows, fn ($a, $b) => [array_search($a['state'], ['TWO_PRODUCTS', 'NEW', 'FOUND']), $a['sku']] <=> [array_search($b['state'], ['TWO_PRODUCTS', 'NEW', 'FOUND']), $b['sku']]);
        return ['tiles' => $t, 'sheets' => $sheets, 'skipped_sheets' => $skipped, 'rows' => array_slice($rows, 0, 1500), 'total_rows' => count($rows), 'shop' => $shop ? SalesImport::label($shop) : null, 'apply' => $apply, 'added' => $added,
            'message' => $apply ? "$added SKU(s) added to " . SalesImport::label($shop) . ' as draft listings.' : "{$t['Different SKUs']} different SKUs read: {$t['Found in the tool']} found, {$t['New – no product yet']} new, {$t['Written more than once']} written more than once in the file."];
    }
}
