<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Owner 03-12: the Seller Central reports are dropped on one screen and the tool does the rest – it knows each report by its own headings
 * (All Listings Report .txt, Category Listings Report .xlsm, Manage FBA Inventory .txt), puts them together per SKU and hands them to AmazonCatalog:
 * first a count of what would happen (nothing written), then one press loads it. Any one, two or all three reports; old listings are only closed
 * when the All Listings Report is among them (only that report is the whole list).
 */
class AmazonReports
{
    public const KINDS = ['ALL' => 'All Listings Report', 'CATEGORY' => 'Category Listings Report', 'FBA' => 'Manage FBA Inventory'];
    public const WHERE = ['ALL' => 'Seller Central › Reports › Inventory reports › All Listings Report', 'CATEGORY' => 'Seller Central › Reports › Inventory reports › Category Listings Report', 'FBA' => 'Seller Central › Reports › Fulfilment by Amazon › Inventory › Manage FBA Inventory'];

    /** One file → ['kind', 'rows' => [sku => fields]] or null when it is none of the three. */
    public static function read(string $path, string $name): ?array
    {
        $head = (string) @file_get_contents($path, false, null, 0, 4);
        if (str_starts_with($head, "PK\x03\x04")) return self::category($path);
        $rows = self::table($path); if (! $rows) return null; $h = array_keys($rows[0]); $out = [];
        if (in_array('seller-sku', $h, true) && in_array('asin1', $h, true)) {
            foreach ($rows as $r) { $sku = trim((string) ($r['seller-sku'] ?? '')); if ($sku === '') continue;
                $out[$sku] = array_filter(['asin' => trim((string) ($r['asin1'] ?? '')), 'title' => trim((string) ($r['item-name'] ?? '')), 'price' => trim((string) ($r['price'] ?? '')), 'status' => trim((string) ($r['status'] ?? '')),
                    'channel' => trim((string) ($r['fulfillment-channel'] ?? '')), 'open' => self::day((string) ($r['open-date'] ?? '')), 'ean' => (string) ($r['product-id-type'] ?? '') === '4' ? trim((string) ($r['product-id'] ?? '')) : '',
                    'cond' => ($c = trim((string) ($r['item-condition'] ?? ''))) === '' ? '' : ($c === '11' ? 'New' : 'Used')], fn ($v) => $v !== ''); }
            return ['kind' => 'ALL', 'rows' => $out];
        }
        if (in_array('sku', $h, true) && in_array('fnsku', $h, true) && in_array('afn-fulfillable-quantity', $h, true)) {
            foreach ($rows as $r) { $sku = trim((string) ($r['sku'] ?? '')); if ($sku === '') continue; $q = fn (string $k) => (string) (int) ($r[$k] ?? 0);
                $out[$sku] = array_filter(['asin' => trim((string) ($r['asin'] ?? '')), 'title' => trim((string) ($r['product-name'] ?? '')), 'price' => trim((string) ($r['your-price'] ?? '')), 'cond' => trim((string) ($r['condition'] ?? '')), 'fnsku' => trim((string) ($r['fnsku'] ?? '')), 'channel' => strcasecmp(trim((string) ($r['afn-listing-exists'] ?? 'Yes')), 'No') === 0 ? '' : 'AMAZON_EU'], fn ($v) => $v !== '')
                    + ['fba' => ['fulfillable' => $q('afn-fulfillable-quantity'), 'reserved' => $q('afn-reserved-quantity'), 'inbound_working' => $q('afn-inbound-working-quantity'), 'inbound_shipped' => $q('afn-inbound-shipped-quantity'),
                        'inbound_receiving' => $q('afn-inbound-receiving-quantity'), 'unsellable' => $q('afn-unsellable-quantity')]]; }
            return ['kind' => 'FBA', 'rows' => $out];
        }
        return null;
    }

    /** A tab-separated report as rows keyed by its headings. */
    private static function table(string $path): array
    {
        $txt = (string) @file_get_contents($path); if ($txt === '') return [];
        if (str_starts_with($txt, "\xEF\xBB\xBF")) $txt = substr($txt, 3); if (! mb_check_encoding($txt, 'UTF-8')) $txt = mb_convert_encoding($txt, 'UTF-8', 'Windows-1252');
        $lines = preg_split('/\r\n|\n|\r/', $txt); $h = array_map(fn ($x) => strtolower(trim($x)), explode("\t", (string) array_shift($lines))); if (count($h) < 5) return [];
        $rows = []; foreach ($lines as $l) { if (trim($l) === '') continue; $c = explode("\t", $l); $row = []; foreach ($h as $i => $k) $row[$k] = $c[$i] ?? ''; $rows[] = $row; }
        return $rows;
    }

    /** The Category Listings Report: sheet "Template", one row of attribute names, then the listings. */
    private static function category(string $path): ?array
    {
        try { $rd = new \PhpOffice\PhpSpreadsheet\Reader\Xlsx(); if (! in_array('Template', $rd->listWorksheetNames($path), true)) return null;
            $rd->setReadDataOnly(true); $rd->setLoadSheetsOnly(['Template']); $g = $rd->load($path)->getSheetByName('Template')->toArray(null, false, false, false); } catch (\Throwable $e) { return null; }
        $at = null; foreach ($g as $i => $r) { foreach ($r as $v) if (is_string($v) && str_starts_with($v, 'contribution_sku')) { $at = $i; break 2; } if ($i > 15) break; }
        if ($at === null) return null;
        $col = []; foreach ($g[$at] as $j => $a) { if (! is_string($a) || $a === '') continue; $k = preg_replace('/\[(marketplace_id|language_tag)=[^\]]*\]/', '', $a); $col[$k] ??= $j; }      // attribute → first column
        $get = fn (array $r, string $k) => isset($col[$k]) ? trim((string) ($r[$col[$k]] ?? '')) : '';
        $many = function (array $r, string $re) use ($col) { $v = []; foreach ($col as $k => $j) if (preg_match($re, $k) && ($x = trim((string) ($r[$j] ?? ''))) !== '') $v[] = $x; return $v; };
        $out = [];
        foreach (array_slice($g, $at + 1) as $r) {
            $sku = $get($r, 'contribution_sku#1.value'); if ($sku === '' || ($sku === 'ABC123' && $get($r, 'item_name#1.value') === 'Adidas Blue Sneakers')) continue;      // Amazon's own example line
            $cm = fn (string $d) => ($v = (float) $get($r, "item_package_dimensions#1.$d.value")) > 0 ? (int) round($v * (stripos($get($r, "item_package_dimensions#1.$d.unit"), 'milli') === 0 ? 1 : (stripos($get($r, "item_package_dimensions#1.$d.unit"), 'inch') === 0 ? 25.4 : 10))) : null;
            $w = (float) $get($r, 'item_package_weight#1.value'); $wu = strtolower($get($r, 'item_package_weight#1.unit')); $g2 = $w > 0 ? (int) round($w * (str_starts_with($wu, 'kilo') ? 1000 : (str_starts_with($wu, 'pound') ? 453.592 : (str_starts_with($wu, 'ounce') ? 28.3495 : 1)))) : null;
            $out[$sku] = array_filter(['title' => $get($r, 'item_name#1.value') ?: $get($r, '::title'), 'status' => $get($r, '::listing_status'), 'brand' => $get($r, 'brand#1.value'), 'parentage' => $get($r, 'parentage_level#1.value'),
                'parent_sku' => $get($r, 'child_parent_sku_relationship#1.parent_sku'), 'ean' => strtoupper($get($r, 'amzn1.volt.ca.product_id_type')) === 'EAN' ? $get($r, 'amzn1.volt.ca.product_id_value') : '',
                'imgs' => array_merge($many($r, '/^main_product_image_locator#1\.media_location$/'), $many($r, '/^other_product_image_locator_\d+#1\.media_location$/')),
                'bullets' => $many($r, '/^bullet_point#\d+\.value$/'), 'kw' => implode(' ', $many($r, '/^generic_keyword#\d+\.value$/')), 'colour' => $get($r, 'color#1.value'), 'size' => $get($r, 'size#1.value'),
                'n' => $get($r, 'number_of_items#1.value'), 'ptype' => $get($r, 'product_type#1.value'), 'price' => $get($r, 'purchasable_offer[audience=ALL]#1.our_price#1.schedule#1.value_with_tax'),
                'min_price' => $get($r, 'purchasable_offer[audience=ALL]#1.minimum_seller_allowed_price#1.schedule#1.value_with_tax'), 'channel_code' => $get($r, 'fulfillment_availability#1.fulfillment_channel_code'),
                'pack' => array_filter(['l' => $cm('length'), 'w' => $cm('width'), 'h' => $cm('height'), 'g' => $g2])], fn ($v) => $v !== '' && $v !== []);
        }
        return ['kind' => 'CATEGORY', 'rows' => $out];
    }

    private static function day(string $v): string
    {
        if (preg_match('~^(\d{2})/(\d{2})/(\d{4})~', $v, $m)) return "$m[3]-$m[2]-$m[1]"; if (preg_match('~^(\d{4})-(\d{2})-(\d{2})~', $v, $m)) return $m[0]; return '';
    }

    /** The reports put together, one line per SKU (the All Listings Report leads; the others add to it). */
    public static function merge(array $parts): array
    {
        $by = []; $order = ['ALL', 'CATEGORY', 'FBA'];
        foreach ($order as $k) foreach ($parts as $p) { if ($p['kind'] !== $k) continue;
            foreach ($p['rows'] as $sku => $r) { $cur = $by[$sku] ?? ['sku' => (string) $sku];
                foreach ($r as $f => $v) { if ($f === 'channel_code') { if (empty($cur['channel'])) $cur['channel'] = str_starts_with($v, 'AMAZON') ? 'AMAZON_EU' : 'DEFAULT'; continue; }
                    if (! isset($cur[$f]) || $cur[$f] === '' || $cur[$f] === []) $cur[$f] = $v; }
                $by[$sku] = $cur; } }
        return array_values($by);
    }

    /** Files read and kept for the next step (only the SKU lines, 1 day). */
    public static function hold(int $ent, array $files): array
    {
        $parts = []; $seen = []; $unknown = [];
        foreach ($files as [$path, $name]) { $p = self::read($path, $name); if (! $p || ! $p['rows']) { $unknown[] = $name; continue; } $parts[] = $p; $seen[$p['kind']] = ['file' => $name, 'rows' => count($p['rows'])]; }
        if (! $parts) throw new \InvalidArgumentException('None of these is a Seller Central report this screen knows (All Listings Report, Category Listings Report, Manage FBA Inventory).');
        $skus = self::merge($parts); $date = null; foreach ($files as [, $name]) if (preg_match('/(\d{2})-(\d{2})-(20\d{2})/', $name, $m) && checkdate((int) $m[1], (int) $m[2], (int) $m[3])) { $date = "$m[3]-$m[1]-$m[2]"; break; }
        $d = Storage::disk('local'); foreach ($d->files('amazon-reports') as $f) if ($d->lastModified($f) < time() - 86400) $d->delete($f);
        $token = bin2hex(random_bytes(12)); $d->put("amazon-reports/$ent-$token.json", json_encode(['skus' => $skus, 'kinds' => array_keys($seen), 'date' => $date]));
        $brands = []; foreach ($skus as $s) if (! empty($s['brand'])) $brands[$s['brand']] = ($brands[$s['brand']] ?? 0) + 1;
        return ['token' => $token, 'skus' => count($skus), 'date' => $date, 'reports' => array_map(fn ($k) => ['kind' => $k, 'name' => self::KINDS[$k], 'where' => self::WHERE[$k]] + ($seen[$k] ?? ['file' => null, 'rows' => 0]), array_keys(self::KINDS)),
            'unknown' => $unknown, 'brands' => array_map(fn ($n) => ['name' => $n, 'skus' => $brands[$n]], array_keys($brands))];
    }

    /** Our brand for a brand name on Amazon: the same name; of several (WE ART LEAVES 14 / 21) the one this shop's products already carry most. */
    public static function brandFor(int $ent, int $shop, string $name): ?int
    {
        $n = preg_replace('/[^a-z0-9]/', '', mb_strtolower($name)); if ($n === '') return null;
        foreach (Learn::suggest($ent, 'amazon.brand', $name, 1) as $l) if (DB::table('cat_brands')->where('id', (int) $l['value'])->where('fk_id_ent', $ent)->where('f_active', 1)->exists()) return (int) $l['value'];      // what the owner chose for this brand before
        $c = DB::table('cat_brands')->where('fk_id_ent', $ent)->where('f_active', 1)->get(['id', 'brand_name'])->filter(fn ($b) => str_starts_with(preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $b->brand_name)), $n))->pluck('id')->all();
        if (count($c) < 2) return $c ? (int) $c[0] : null;
        $use = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->whereIn('fk_id_brand', $c)->groupBy('fk_id_brand')->selectRaw('fk_id_brand b, COUNT(*) n')->orderByDesc('n')->first();
        return $use ? (int) $use->b : (int) $c[0];
    }

    /** Count (dry) or load. $brandMap: [brand on Amazon => our brand id]; a name left out takes brandFor(). */
    public static function load(int $ent, int $shop, string $token, array $brandMap, bool $dry): array
    {
        if (! preg_match('/^[a-f0-9]{24}$/', $token) || ! ($j = Storage::disk('local')->get("amazon-reports/$ent-$token.json"))) throw new \InvalidArgumentException('These files are no longer kept – choose them again.');
        $d = json_decode($j, true); $map = [];
        foreach ($d['skus'] as $s) if (! empty($s['brand']) && ! array_key_exists($s['brand'], $map)) { $b = (int) ($brandMap[$s['brand']] ?? 0) ?: self::brandFor($ent, $shop, $s['brand']); if ($b) $map[$s['brand']] = $b; }
        $r = AmazonCatalog::load($ent, $shop, $d['skus'], array_filter(['brand_name' => $map, 'date' => $d['date']]) + ['close_missing' => in_array('ALL', $d['kinds'], true)], $dry);
        if (! $dry) { Storage::disk('local')->delete("amazon-reports/$ent-$token.json"); foreach ($map as $nm => $b) Learn::note($ent, 'amazon.brand', (string) $nm, (string) $b); }
        return $r + ['brand_map' => $map, 'has_all' => in_array('ALL', $d['kinds'], true)];
    }

    /** What the screen needs: the Amazon shops, our brands. */
    public static function page(int $ent, object $u): array
    {
        $shops = Perm::mine(DB::table('t_branches as b'), 'b.id')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('b.fk_id_ent', $ent)
            ->where(fn ($w) => $w->where('m.marketplace_short', 'like', 'AMAZON%')->orWhere('b.shop_name', 'like', '%amazon%')->orWhereIn('b.id', DB::table('fin_fba_stock_snapshots')->select('branch_id')))->where(fn ($w) => $w->where('b.f_active', 1)->orWhereNull('b.f_active'))
            ->orderBy('b.shop_name')->get(['b.id', 'b.shop_name'])->map(fn ($s) => ['id' => (int) $s->id, 'name' => $s->shop_name, 'listings' => (int) DB::table('t_product_listings')->where('fk_id_branch', $s->id)->where('f_active', 1)->count(),
                'last' => DB::table('t_product_listings')->where('fk_id_branch', $s->id)->max('last_report_at')])->sortByDesc(fn ($s) => (string) $s['last'])->values()->all();      // the shop loaded last comes first
        return ['shops' => $shops, 'brands' => DB::table('cat_brands')->where('fk_id_ent', $ent)->where('f_active', 1)->orderByDesc('f_own')->orderBy('brand_name')->get(['id', 'brand_name'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => trim((string) $b->brand_name)])->all(),
            'reports' => array_map(fn ($k) => ['kind' => $k, 'name' => self::KINDS[$k], 'where' => self::WHERE[$k]], array_keys(self::KINDS))];
    }
}
