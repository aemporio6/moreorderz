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

    public static function check(?object $u, string $path, string $name, int $shopId, bool $apply, bool $make = false, bool $all = false): array
    {
        SkuCentre::check($u, []);      // the same door as the SKU centre (switched on, Owner / Manager)
        $ent = (int) Context::ent(); $shop = $shopId ? (DB::table('t_branches')->where('id', $shopId)->where('fk_id_ent', $ent)->where('f_active', 1)->first() ?? throw new \InvalidArgumentException('Shop not found or not active.')) : null;
        if ($apply && ! $make && ! $shop) throw new \InvalidArgumentException('Choose the shop these SKUs belong to first.');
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
        $central = []; $off = []; $vendorOf = [];
        foreach (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->whereRaw("TRIM(COALESCE(SKU_VENDOR,'')) <> ''")->get(['id', 'SKU_VENDOR as s', 'f_active', 'fk_id_vendor']) as $p) { $k = mb_strtolower(trim((string) $p->s)); if ((int) $p->f_active) { $central[$k][] = (int) $p->id; $vendorOf[(int) $p->id] = (int) $p->fk_id_vendor; } else $off[$k][] = (int) $p->id; }
        foreach ($off as $k => $ids) if (! isset($central[$k])) $central[$k] = $ids;      // a switched-off product counts only when no working product has the SKU (found on practice: 36 SKUs had an old switched-off twin)
        $listing = []; $inShop = [];
        foreach (DB::table('t_product_listings as l')->leftJoin('t_branches as b', 'b.id', '=', 'l.fk_id_branch')->where('l.fk_id_ent', $ent)->where('l.fk_id_product', '>', 0)->whereRaw("TRIM(COALESCE(l.marketplace_sku,'')) <> ''")->get(['l.fk_id_product as p', 'l.marketplace_sku as s', 'l.fk_id_branch as b', 'b.shop_no']) as $l) {
            $k = mb_strtolower(trim((string) $l->s)); $listing[$k][(int) $l->p] = (string) $l->shop_no; if ($shop && (int) $l->b === (int) $shop->id) $inShop[$k] = true; }
        $alias = DB::table('mo_sku_aliases')->where('fk_id_ent', $ent)->get(['alias_key', 'fk_id_product'])->mapWithKeys(fn ($a) => [mb_strtolower(trim((string) $a->alias_key)) => (int) $a->fk_id_product])->all();
        $stemOf = []; $foundIds = []; $new = [];
        $mp = (int) ($shop->fk_id_marketplace ?? 0); $times = array_count_values(array_column($lines, 'key')); $seen = []; $rows = []; $t = ['Lines in the file' => count($lines), 'Different SKUs' => count($times), 'Found in the tool' => 0, 'New – no product yet' => 0, 'Written more than once' => count(array_filter($times, fn ($n) => $n > 1)), 'One SKU, two products' => 0];
        if ($shop) $t['Found, not yet in this shop'] = 0; $todo = [];
        foreach ($lines as $l) { $k = $l['key']; if (isset($seen[$k])) { $seen[$k]['sheets'][$l['sheet']] = true; foreach (['name', 'price', 'qty', 'batch', 'supplier'] as $f) if (($seen[$k][$f] ?? '') === '' || $seen[$k][$f] === null) $seen[$k][$f] = $l[$f]; continue; } $seen[$k] = $l + ['sheets' => [$l['sheet'] => true]]; }
        foreach ($seen as $k => $l) { $ids = []; $where = '';
            if (isset($central[$k])) { $ids = $central[$k]; $where = 'warehouse SKU'; }
            if (isset($listing[$k])) { foreach (array_keys($listing[$k]) as $pid) $ids[] = $pid; $where = $where ?: 'listing SKU of shop ' . implode(', ', array_unique(array_values($listing[$k]))); }
            if (! $ids && isset($alias[$k])) { $ids = [$alias[$k]]; $where = 'another name of a product (decided before)'; }
            if (! $ids && ($r = SkuResolver::find($ent, $mp, $l['sku']))) { $ids = [$r[0]]; $where = 'found inside the SKU (' . $r[1] . ')'; }
            if (isset($central[$k])) $ids = array_values(array_intersect($ids, $central[$k])) ?: $ids;      // the warehouse SKU decides; a listing still tied to the old twin does not make it two products
            $ids = array_values(array_unique($ids)); if (count($ids) > 1) { $on = DB::table('t_product_vendors')->whereIn('id', $ids)->where('f_active', 1)->pluck('id')->map(fn ($x) => (int) $x)->all(); if (count($on) === 1) { $ids = $on; $where .= ' (an old switched-off product had the same SKU)'; } }      // a switched-off twin never makes it two products
            $ids = array_values(array_unique($ids)); $state = ! $ids ? 'NEW' : (count($ids) > 1 ? 'TWO_PRODUCTS' : 'FOUND');
            if ($state === 'FOUND') $t['Found in the tool']++; elseif ($state === 'NEW') $t['New – no product yet']++; else $t['One SKU, two products']++;
            $need = $shop && $state === 'FOUND' && ! isset($inShop[$k]); if ($need) { $t['Found, not yet in this shop']++; $todo[] = [$ids[0], $l['sku'], $l['name']]; }
            if ($state === 'FOUND' && isset($off[$k]) && ! in_array($ids[0], $off[$k], true)) $where .= ' (an old switched-off product has the same SKU)'; if ($state === 'FOUND' && isset($off[$k]) && in_array($ids[0], $off[$k], true)) $where .= ' – the product is switched off';
            if ($state === 'FOUND') { $stemOf[mb_strtolower(explode('-', $l['sku'])[0])][] = $ids[0]; $foundIds[] = $ids[0]; } if ($state === 'NEW') $new[] = $l;
            if ($state === 'TWO_PRODUCTS') $where = 'stands for: ' . implode('  |  ', DB::table('t_product_vendors')->whereIn('id', array_slice($ids, 0, 4))->get(['id', 'product_name_vendor as n', 'SKU_VENDOR as s', 'f_active'])->map(fn ($p) => '#' . $p->id . ' ' . mb_substr((string) $p->n, 0, 50) . ' [' . $p->s . ((int) $p->f_active ? '' : ', switched off') . ']')->all());
            $rows[] = ['sku' => $l['sku'], 'name' => $l['name'], 'price' => $l['price'], 'qty' => $l['qty'], 'batch' => $l['batch'], 'supplier' => $l['supplier'], 'sheets' => implode(', ', array_keys($l['sheets'])), 'times' => $times[$k], 'state' => $state, 'where' => $where, 'product' => $ids[0] ?? null, 'to_add' => $need]; }
        $names = DB::table('t_product_vendors')->whereIn('id', array_values(array_unique(array_filter(array_column($rows, 'product')))))->pluck('product_name_vendor', 'id'); foreach ($rows as &$r) $r['product_name'] = $r['product'] ? (string) ($names[$r['product']] ?? '') : ''; unset($r);
        $added = 0; $made = 0;
        // a new SKU that is almost another SKU (one letter more / less / different) is most likely typed wrongly in the sheet – it is shown, and no product is made for it unless asked
        $known = []; foreach (array_keys($central) as $k) $known[mb_substr($k, 0, 4)][] = $k; foreach ($rows as $r) if ($r['state'] !== 'NEW') $known[mb_substr(mb_strtolower($r['sku']), 0, 4)][mb_strtolower($r['sku'])] = mb_strtolower($r['sku']); $newKeys = array_map(fn ($r) => mb_strtolower($r['sku']), array_filter($rows, fn ($r) => $r['state'] === 'NEW'));
        $near = function (string $k, array $pool) { $kl = preg_replace('/\d/', '', $k);
            foreach ($pool as $c) { if ($c === $k || abs(strlen($c) - strlen($k)) > 2 || preg_replace('/\d/', '', $c) === $kl) continue;      // only the numbers differ = another size / shade / pack, not a typing mistake
                $d = levenshtein($k, $c); if ($d === 1 || ($d === 2 && strlen($k) >= 14) || str_starts_with($c, $k) || str_starts_with($k, $c)) return $c; } return null; };
        $t['New – looks typed wrongly'] = 0;
        foreach ($rows as &$r) { $r['like'] = null; if ($r['state'] !== 'NEW') continue; $k = mb_strtolower($r['sku']); if (strlen($k) > 60 || preg_match('/[^\x20-\x7e]/', $k)) continue;
            $hit = $near($k, array_values($known[mb_substr($k, 0, 4)] ?? [])) ?? $near($k, array_values(array_filter($newKeys, fn ($o) => mb_substr($o, 0, 4) === mb_substr($k, 0, 4) && strlen($o) > strlen($k))));      // against what the tool knows; among the new ones the shorter of a pair is the doubtful one
            if ($hit !== null) { $r['like'] = $hit; $t['New – looks typed wrongly']++; } } unset($r);
        // the new ones: a product each – the supplier of its own family (same first part of the SKU), else the supplier most of this sheet belongs to
        $count = fn (array $ids) => ($c = array_count_values(array_filter(array_map(fn ($i) => $vendorOf[$i] ?? 0, $ids)))) ? (arsort($c) ? array_key_first($c) : 0) : 0; $main = $count($foundIds);
        foreach ($rows as &$r) if ($r['state'] === 'NEW') { $v = $count($stemOf[mb_strtolower(explode('-', $r['sku'])[0])] ?? []) ?: $main; $r['would_vendor'] = $v ? (string) DB::table('t_vendors')->where('id', $v)->value('vendor_name') : ''; $r['_v'] = $v; $r['vendor_id'] = $v; } unset($r);
        if ($apply && $make) DB::transaction(function () use (&$rows, $ent, $u, &$made, $all) {
            foreach ($rows as &$r) { if ($r['state'] !== 'NEW' || mb_strlen($r['sku']) > 50 || ($r['like'] !== null && ! $all)) continue;
                $id = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', array_filter(['fk_id_ent' => $ent, 'fk_id_vendor' => $r['_v'] ?: null, 'SKU_VENDOR' => $r['sku'], 'product_name_vendor' => mb_substr($r['name'] !== '' ? $r['name'] : $r['sku'], 0, 250), 'raw_price' => $r['price'], 'e_product_type' => 'pool', 'created_by' => $u->id], fn ($x) => $x !== null) + ['f_active' => 1, 'stock' => 0]));
                Audit::log('t_product_vendors', $id, 'INSERT', ['SKU_VENDOR' => [null, $r['sku']], 'by' => 'SKU sheet'], 'SKU centre – sheet: a product for a new SKU', $ent); $r['state'] = 'FOUND'; $r['where'] = 'made now from the sheet'; $r['product'] = $id; $r['product_name'] = $r['name'] !== '' ? $r['name'] : $r['sku']; $made++; } unset($r); });
        foreach ($rows as &$r) unset($r['_v']); unset($r);
        if ($apply && ! $make) DB::transaction(function () use ($todo, $shop, $ent, $u, &$added) {
            foreach ($todo as [$pid, $sku, $nm]) { $id = (int) DB::table('t_product_listings')->insertGetId(RecordService::fillNotNull('t_product_listings', ['fk_id_ent' => $ent, 'fk_id_product' => $pid, 'fk_id_branch' => $shop->id, 'fk_id_marketplace' => $shop->fk_id_marketplace, 'marketplace_sku' => $sku, 'listing_title' => mb_substr($nm !== '' ? $nm : (string) DB::table('t_product_vendors')->where('id', $pid)->value('product_name_vendor'), 0, 250), 'status' => 'DRAFT', 'f_active' => 1, 'f_sku_by_system' => 0, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]));
                Audit::log('t_product_listings', $id, 'INSERT', ['marketplace_sku' => [null, $sku], 'by' => 'SKU sheet'], 'SKU centre – sheet', $ent); $added++; } });
        usort($rows, fn ($a, $b) => [array_search($a['state'], ['TWO_PRODUCTS', 'NEW', 'FOUND']), $a['sku']] <=> [array_search($b['state'], ['TWO_PRODUCTS', 'NEW', 'FOUND']), $b['sku']]);
        return ['tiles' => $t, 'sheets' => $sheets, 'skipped_sheets' => $skipped, 'rows' => array_slice($rows, 0, 1500), 'total_rows' => count($rows), 'shop' => $shop ? SalesImport::label($shop) : null, 'apply' => $apply, 'added' => $added, 'made' => $made,
            'message' => $apply && $make ? "$made product(s) made for the new SKUs – name, SKU, price and supplier from the sheet; stock 0 until goods are received." : ($apply ? "$added SKU(s) added to " . SalesImport::label($shop) . ' as draft listings.' : "{$t['Different SKUs']} different SKUs read: {$t['Found in the tool']} found, {$t['New – no product yet']} new, {$t['Written more than once']} written more than once in the file.")];
    }

    /** One doubtful SKU decided by the owner (22:49 "real or typed wrongly – keep the choice, waste nothing"): SAME = it means the product of the SKU it looks like (kept as its other name, so orders with it are found); REAL = its own product. */
    public static function decide(?object $u, array $in): array
    {
        SkuCentre::check($u, []); $ent = (int) Context::ent(); $sku = trim((string) ($in['sku'] ?? '')); $as = (string) ($in['as'] ?? '');
        if ($sku === '' || mb_strlen($sku) > 50) throw new \InvalidArgumentException('No SKU.');
        if (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->whereRaw('LOWER(TRIM(SKU_VENDOR)) = ?', [mb_strtolower($sku)])->exists()) throw new \InvalidArgumentException("$sku is already a product.");
        if ($as === 'SAME') { $like = trim((string) ($in['like'] ?? '')); $pid = (int) DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->whereRaw('LOWER(TRIM(SKU_VENDOR)) = ?', [mb_strtolower($like)])->value('id');
            if (! $pid) $pid = (int) DB::table('t_product_listings')->where('fk_id_ent', $ent)->whereRaw('LOWER(TRIM(marketplace_sku)) = ?', [mb_strtolower($like)])->value('fk_id_product');
            if (! $pid) throw new \InvalidArgumentException("No product has $like – make that one first.");
            DB::table('mo_sku_aliases')->updateOrInsert(['fk_id_ent' => $ent, 'fk_id_marketplace' => 0, 'kind' => 'SKU', 'alias_key' => mb_strtolower($sku)], ['fk_id_product' => $pid, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
            Audit::log('mo_sku_aliases', $pid, 'INSERT', ['alias' => [null, $sku], 'means' => $like], 'SKU centre – a SKU typed wrongly', $ent);
            return ['message' => "$sku is kept as another name of $like – orders and sheets with it now find that product."]; }
        if ($as === 'REAL') { $id = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', array_filter(['fk_id_ent' => $ent, 'fk_id_vendor' => (int) ($in['vendor'] ?? 0) ?: null, 'SKU_VENDOR' => $sku, 'product_name_vendor' => mb_substr(trim((string) ($in['name'] ?? '')) ?: $sku, 0, 250), 'raw_price' => is_numeric($in['price'] ?? null) ? (float) $in['price'] : null, 'e_product_type' => 'pool', 'created_by' => $u->id], fn ($x) => $x !== null) + ['f_active' => 1, 'stock' => 0]));
            Audit::log('t_product_vendors', $id, 'INSERT', ['SKU_VENDOR' => [null, $sku], 'by' => 'SKU sheet – owner said it is real'], 'SKU centre', $ent); return ['message' => "$sku made as its own product.", 'product' => $id]; }
        throw new \InvalidArgumentException('Choose: the same as the other SKU, or a real SKU of its own.');
    }

    /**
     * Owner 19-12: a stock sheet's QTY as opening stock. Only products the sheet FOUND that have never had stock (no lot at all) get one OPENING lot:
     * the sheet's QTY, at its price as the cost (to be checked – the lot says so), on the first sellable bin, dated the day before the product's first sale
     * (or today). A product that already has stock is never touched, so loading the same sheet twice adds nothing. Preview first ($apply false).
     */
    public static function opening(?object $u, string $path, string $name, bool $apply): array
    {
        $x = self::check($u, $path, $name, 0, false); $ent = (int) Context::ent();
        $sellable = fn () => DB::table('cat_inventory_locations as l')->where('l.f_sellable', 1)->where('l.f_active', 1)->where(fn ($w) => $w->where('l.fk_id_ent', $ent)->orWhereNull('l.fk_id_ent'))->where(fn ($w) => $w->whereNull('l.kind')->orWhereIn('l.kind', ['BIN', 'WAREHOUSE']));
        /* the bin that holds most of the company's stock now (where the stock really is), else a bin, else the warehouse */
        $bin = (int) ($sellable()->join('fin_lot_balances as b', 'b.fk_id_location', '=', 'l.id')->join('fin_lots as t', 't.id', '=', 'b.fk_id_lot')->where('t.company_id', $ent)->where('b.qty', '>', 0)->groupBy('l.id')->orderByRaw('SUM(b.qty) DESC')->value('l.id')
            ?: $sellable()->orderByRaw("l.kind = 'BIN' DESC")->orderBy('l.pick_seq')->orderBy('l.id')->value('l.id'));
        if (! $bin) throw new \InvalidArgumentException('No sellable bin yet – add one under Warehouse › Locations first.');
        $todo = []; $skip = ['has stock already' => 0, 'no quantity' => 0, 'not found / two products' => 0];
        foreach ($x['rows'] as $r) {
            if ($r['state'] !== 'FOUND' || empty($r['product'])) { $skip['not found / two products']++; continue; }
            $q = (int) round((float) ($r['qty'] ?? 0)); if ($q <= 0) { $skip['no quantity']++; continue; }
            if (isset($todo[$r['product']])) continue;
            if (DB::table('fin_lots')->where('fk_id_product', $r['product'])->exists()) { $skip['has stock already']++; continue; }
            $first = DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_product_id', $r['product'])->min('d_order');
            $todo[$r['product']] = ['product' => (int) $r['product'], 'sku' => $r['sku'], 'qty' => $q, 'unit_cost' => max(0, (float) ($r['price'] ?? 0)), 'location' => $bin, 'received_date' => $first ? date('Y-m-d', strtotime($first . ' -1 day')) : date('Y-m-d')];
        }
        $out = ['lots' => count($todo), 'units' => array_sum(array_column($todo, 'qty')), 'value' => round(array_sum(array_map(fn ($t) => $t['qty'] * $t['unit_cost'], $todo)), 2), 'skipped' => $skip, 'apply' => $apply, 'rows' => array_slice(array_values($todo), 0, 300)];
        if (! $apply || ! $todo) return $out + ['message' => count($todo) . ' product(s) would get opening stock (' . $out['units'] . ' units, ' . number_format($out['value'], 2) . ' at the sheet\'s prices).'];
        foreach ($todo as $t) { $line = $t; unset($line['sku']); StockService::receive($ent, [$line], 'OPENING', null, ['lot_source' => 'OPENING']); }
        Audit::log('fin_lots', 0, 'INSERT', ['opening_from_sheet' => $name, 'lots' => count($todo), 'units' => $out['units']], 'Opening stock from a stock sheet – cost = the sheet price, check it', $ent);
        return $out + ['message' => count($todo) . ' product(s) got opening stock (' . $out['units'] . ' units). Each lot\'s cost is the sheet price – correct a lot under Stock › Lots if it is a selling price.'];
    }
}
