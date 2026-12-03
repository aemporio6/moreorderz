<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12: "bring my Amazon listings in – ASIN, SKU, images, price – as they are on Amazon, in order (parent, child), under the right brand".
 * Takes the three Seller Central reports put together (All Listings + Category Listings + Manage FBA Inventory) as one list of SKUs and:
 *   product  – found by SKU (then by EAN), made when it is not there; name / EAN / picture filled only where empty; brand set; parent → children;
 *   pictures – the listing's pictures in Amazon's order (main first) for that marketplace – replaced, so a second run does not double them;
 *   listing  – one per ASIN in the shop (Amazon's rule here): SKU, FNSKU, title, price, status, FBA / own dispatch, link to the Amazon page;
 *              other SKUs on the same ASIN (returns "amzn.gr…", an FBM twin) are kept as a note on it;
 *   words    – bullet points, search words, colour, size as marketplace fields of the product;
 *   FBA      – today's FBA stock per SKU;
 *   listings of that shop that are no longer in the report are switched off (not deleted).
 * $dry = only count what would happen; nothing is written.
 */
class AmazonCatalog
{
    public const FIELDS = ['bullet_1' => 'Bullet point 1', 'bullet_2' => 'Bullet point 2', 'bullet_3' => 'Bullet point 3', 'bullet_4' => 'Bullet point 4', 'bullet_5' => 'Bullet point 5',
        'search_words' => 'Search words', 'colour' => 'Colour', 'size' => 'Size', 'product_type' => 'Amazon product type', 'other_skus' => 'Other SKUs on this ASIN'];

    /** $opt: brand_name ([brand on Amazon => brand id]), brand_prefix ([sku prefix => brand id]), brand (default brand id), date (report day). */
    public static function load(int $ent, int $shopId, array $skus, array $opt = [], bool $dry = true): array
    {
        $shop = DB::table('t_branches')->where('id', $shopId)->where('fk_id_ent', $ent)->first(['id', 'shop_name', 'fk_id_marketplace']) ?? throw new \InvalidArgumentException('Shop not found.');
        $mp = (int) $shop->fk_id_marketplace; $day = $opt['date'] ?? now()->toDateString(); $now = now();
        $out = ['shop' => $shop->shop_name, 'skus' => count($skus), 'products_new' => 0, 'products_found' => 0, 'listings_new' => 0, 'listings_updated' => 0, 'listings_off' => 0, 'pictures' => 0, 'fba_rows' => 0, 'brands' => [], 'notes' => []];
        $brandOf = function (array $r) use ($opt) { foreach (($opt['brand_name'] ?? []) as $nm => $b) if (strcasecmp(trim((string) ($r['brand'] ?? '')), (string) $nm) === 0) return (int) $b; foreach (($opt['brand_prefix'] ?? []) as $pre => $b) if (stripos((string) $r['sku'], (string) $pre) === 0) return (int) $b; return isset($opt['brand']) ? (int) $opt['brand'] : null; };
        $isReturn = fn (array $r) => str_starts_with((string) $r['sku'], 'amzn.gr.') || stripos((string) ($r['cond'] ?? 'New'), 'used') !== false;
        // main SKU of each ASIN: new condition, then active, then FBA
        $rank = fn (array $r) => ($isReturn($r) ? 100 : 0) + (strcasecmp((string) ($r['status'] ?? ''), 'Active') === 0 ? 0 : 10) + (stripos((string) ($r['channel'] ?? ''), 'AMAZON') === 0 ? 0 : 1);
        $byAsin = []; foreach ($skus as $r) { $a = (string) ($r['asin'] ?? ''); if ($a === '') continue; if (! isset($byAsin[$a]) || $rank($r) < $rank($byAsin[$a])) $byAsin[$a] = $r; }
        $fieldId = [];
        if (! $dry) foreach (self::FIELDS as $k => $label) {
            $fieldId[$k] = (int) (DB::table('cat_marketplace_fields')->where('fk_id_marketplace', $mp)->where('field_name', $k)->value('id')
                ?: DB::table('cat_marketplace_fields')->insertGetId(RecordService::fillNotNull('cat_marketplace_fields', ['fk_id_marketplace' => $mp, 'field_label' => $label, 'field_name' => $k, 'field_type' => 'text', 'f_active' => 1, 'sort_order' => 100 + count($fieldId), 'created_at' => $now])));
        }
        $run = function () use ($skus, $ent, $shop, $mp, $day, $now, $dry, &$out, $brandOf, $isReturn, $byAsin, $fieldId, $opt) {
            $pid = [];      // sku => product id
            $order = $skus; usort($order, fn ($a, $b) => (strcasecmp((string) ($b['parentage'] ?? ''), 'Parent') === 0) <=> (strcasecmp((string) ($a['parentage'] ?? ''), 'Parent') === 0));      // parents first
            $asinImgs = []; foreach ($skus as $o) if (! empty($o['imgs']) && ! empty($o['asin'])) $asinImgs[$o['asin']] ??= $o['imgs'];      // a SKU without pictures takes those of another SKU on its ASIN
            foreach ($order as $r) {
                if ($isReturn($r)) continue; if (empty($r['imgs']) && ! empty($r['asin']) && isset($asinImgs[$r['asin']])) $r['imgs'] = $asinImgs[$r['asin']]; $sku = trim((string) $r['sku']); if ($sku === '') continue;
                $p = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('SKU_VENDOR', $sku)->first(['id', 'product_name_vendor', 'ean', 'product_img', 'fk_id_brand', 'sale_price', 'f_active']);
                if (! $p && ! empty($r['ean'])) $p = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('ean', $r['ean'])->first(['id', 'product_name_vendor', 'ean', 'product_img', 'fk_id_brand', 'sale_price', 'f_active']);
                $brand = $brandOf($r); $isParent = strcasecmp((string) ($r['parentage'] ?? ''), 'Parent') === 0; $parent = ! empty($r['parent_sku']) ? ($pid[$r['parent_sku']] ?? null) : null;
                if ($brand) $out['brands'][$brand] = ($out['brands'][$brand] ?? 0) + 1;
                if ($p) { $out['products_found']++; $pid[$sku] = (int) $p->id;
                    $set = array_filter(['product_name_vendor' => trim((string) $p->product_name_vendor) === '' ? mb_substr((string) ($r['title'] ?? ''), 0, 250) : null, 'ean' => ! $p->ean && ! empty($r['ean']) ? $r['ean'] : null,
                        'product_img' => ! $p->product_img && ! empty($r['imgs'][0]) ? $r['imgs'][0] : null, 'sale_price' => ! (float) $p->sale_price && ! empty($r['price']) ? (float) $r['price'] : null], fn ($v) => $v !== null);
                    if ($brand) $set['fk_id_brand'] = $brand; if ($isParent) $set['f_parent'] = 2; if ($parent) { $set['f_parent'] = 3; $set['f_id_parent'] = $parent; }
                    if (! $dry && $set) DB::table('t_product_vendors')->where('id', $p->id)->update($set);
                } else { $out['products_new']++;
                    if ($dry) { $pid[$sku] = -1; continue; }
                    $pid[$sku] = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', array_filter(['fk_id_ent' => $ent, 'SKU_VENDOR' => $sku, 'product_name_vendor' => mb_substr((string) ($r['title'] ?? $sku), 0, 250),
                        'ean' => $r['ean'] ?? null, 'fk_id_brand' => $brand, 'sale_price' => isset($r['price']) && $r['price'] !== '' ? (float) $r['price'] : null, 'product_img' => $r['imgs'][0] ?? null,
                        'f_parent' => $isParent ? 2 : ($parent ? 3 : 1), 'f_id_parent' => $parent, 'f_active' => 1], fn ($v) => $v !== null)));
                }
                $id = $pid[$sku]; if ($dry || $id < 1) { $out['pictures'] += count($r['imgs'] ?? []); continue; }
                if (! empty($r['pack'])) { $pk = DB::table('t_product_vendors')->where('id', $id)->first(['pack_l_mm', 'pack_w_mm', 'pack_h_mm', 'pack_weight_g']);      // the retail pack as Amazon has it – only where ours is empty
                    $ps = array_filter(['pack_l_mm' => ! (float) $pk->pack_l_mm ? ($r['pack']['l'] ?? null) : null, 'pack_w_mm' => ! (float) $pk->pack_w_mm ? ($r['pack']['w'] ?? null) : null, 'pack_h_mm' => ! (float) $pk->pack_h_mm ? ($r['pack']['h'] ?? null) : null, 'pack_weight_g' => ! (float) $pk->pack_weight_g ? ($r['pack']['g'] ?? null) : null]);
                    if ($ps) DB::table('t_product_vendors')->where('id', $id)->update($ps); }
                if (! empty($r['imgs'])) { DB::table('t_product_vendors_images')->where('fk_id_product_vendors', $id)->where('fk_id_marketplace', $mp)->delete();
                    foreach (array_values($r['imgs']) as $i => $u) { DB::table('t_product_vendors_images')->insert(RecordService::fillNotNull('t_product_vendors_images', ['fk_id_product_vendors' => $id, 'fk_id_marketplace' => $mp, 'image_url' => $u, 'thumb_url' => $u, 'f_main' => $i === 0 ? 1 : 0, 'sort_no' => $i + 1, 'created_at' => $now])); $out['pictures']++; } }
                $vals = ['search_words' => $r['kw'] ?? null, 'colour' => $r['colour'] ?? null, 'size' => $r['size'] ?? null, 'product_type' => $r['ptype'] ?? null];
                foreach (array_values($r['bullets'] ?? []) as $i => $b) if ($i < 5) $vals['bullet_' . ($i + 1)] = $b;
                $others = array_values(array_filter(array_map(fn ($o) => ($o['asin'] ?? '') === ($r['asin'] ?? '-') && $o['sku'] !== $sku ? $o['sku'] : null, $skus))); if ($others && ($byAsin[$r['asin']]['sku'] ?? '') === $sku) $vals['other_skus'] = implode(', ', $others);
                foreach ($vals as $k => $v) { if ($v === null || $v === '') continue;
                    DB::table('t_product_marketplace_values')->updateOrInsert(['fk_id_product' => $id, 'fk_id_marketplace' => $mp, 'fk_id_field' => $fieldId[$k]], ['field_value' => (string) $v, 'updated_at' => $now]); }
            }
            // listings: one per ASIN
            $seen = [];
            foreach ($byAsin as $asin => $r) {
                $sku = (string) $r['sku']; $prod = $pid[$sku] ?? null;
                if (! $prod) { foreach ($skus as $o) if (($o['asin'] ?? '') === $asin && isset($pid[$o['sku']])) { $prod = $pid[$o['sku']]; break; } }
                $st = empty($r['status']) ? null : (['ACTIVE' => 'ACTIVE', 'INACTIVE' => 'INACTIVE', 'INCOMPLETE' => 'DRAFT'][strtoupper((string) $r['status'])] ?? 'INACTIVE'); $fba = stripos((string) ($r['channel'] ?? ''), 'AMAZON') === 0;      // a report without status / channel (FBA stock alone) changes neither
                $row = ['fk_id_product' => $prod && $prod > 0 ? $prod : null, 'fk_id_marketplace' => $mp, 'marketplace_sku' => $sku, 'fnsku' => $r['fnsku'] ?? null, 'listing_title' => mb_substr((string) ($r['title'] ?? ''), 0, 500) ?: null,
                    'status' => $st, 'fulfilment' => empty($r['channel']) ? null : ($fba ? 'FBA' : 'FBM'), 'fulfilment_channel' => isset($r['channel']) ? mb_substr((string) $r['channel'], 0, 16) : null, 'price' => isset($r['price']) && $r['price'] !== '' ? (float) $r['price'] : null,
                    'min_price' => isset($r['min_price']) && $r['min_price'] !== '' ? (float) $r['min_price'] : null, 'd_listed' => $r['open'] ?? null, 'listing_url' => 'https://www.amazon.co.uk/dp/' . $asin,
                    'pack_qty' => ! empty($r['n']) ? (int) $r['n'] : null, 'last_report_at' => $now, 'f_active' => 1, 'updated_at' => $now];
                $have = DB::table('t_product_listings')->where('fk_id_branch', $shop->id)->where('asin', $asin)->first(['id', 'fk_id_product']);
                if ($have) { $out['listings_updated']++; $seen[] = (int) $have->id; if (! $row['fk_id_product']) unset($row['fk_id_product']);
                    if (! $dry) DB::table('t_product_listings')->where('id', $have->id)->update(array_filter($row, fn ($v) => $v !== null)); }
                else { $out['listings_new']++;
                    if (! $dry) $seen[] = (int) DB::table('t_product_listings')->insertGetId(RecordService::fillNotNull('t_product_listings', array_filter(array_merge(['status' => 'ACTIVE', 'fulfilment' => 'FBM'], array_filter($row, fn ($v) => $v !== null), ['fk_id_ent' => $ent, 'fk_id_branch' => $shop->id, 'asin' => $asin, 'created_at' => $now]), fn ($v) => $v !== null))); }
            }
            $old = DB::table('t_product_listings')->where('fk_id_branch', $shop->id)->where('f_active', 1)->when($seen || ! $dry, fn ($q) => $q->whereNotIn('id', $seen ?: [0]))->when($dry, fn ($q) => $q->whereNotIn('asin', array_keys($byAsin)));
            $out['listings_off'] = ($opt['close_missing'] ?? true) ? (int) (clone $old)->count() : 0; if (! $dry && $out['listings_off']) $old->update(['f_active' => 0, 'status' => 'CLOSED', 'updated_at' => $now]);      // no longer in Amazon's report
            // FBA stock of the day
            $fba = array_filter($skus, fn ($r) => isset($r['fba'])); $out['fba_rows'] = count($fba);
            if (! $dry && $fba) {
                $batch = (int) DB::table('fin_import_batches')->insertGetId(RecordService::fillNotNull('fin_import_batches', ['report_type' => 'AMZ_FBA_INVENTORY', 'company_id' => $ent, 'branch_id' => $shop->id, 'file_name' => 'Manage FBA Inventory ' . $day,
                    'file_hash' => sha1('fba' . $shop->id . $day . microtime()), 'rows_total' => count($fba), 'rows_new' => count($fba), 'rows_duplicate' => 0, 'rows_error' => 0, 'period_from' => $day, 'period_to' => $day, 'imported_at' => $now]));
                foreach ($fba as $r) { $f = $r['fba'];
                    DB::table('fin_fba_stock_snapshots')->where('branch_id', $shop->id)->where('snapshot_date', $day)->where('sku', $r['sku'])->delete();
                    DB::table('fin_fba_stock_snapshots')->insert(['batch_id' => $batch, 'branch_id' => $shop->id, 'snapshot_date' => $day, 'sku' => $r['sku'], 'fulfillable' => (int) ($f['fulfillable'] ?? 0), 'reserved' => (int) ($f['reserved'] ?? 0),
                        'inbound_working' => (int) ($f['inbound_working'] ?? 0), 'inbound_shipped' => (int) ($f['inbound_shipped'] ?? 0), 'inbound_receiving' => (int) ($f['inbound_receiving'] ?? 0), 'unfulfillable' => (int) ($f['unsellable'] ?? 0)]); }
            }
        };
        $dry ? $run() : DB::transaction($run);
        $extra = count($skus) - count($byAsin); if ($extra > 0) $out['notes'][] = "$extra SKU(s) share an ASIN with another SKU (returns, FBM twin) – kept as a note on the main listing.";
        if (! $dry && ($fk = RecordService::formOfTable('t_product_vendors'))) foreach (DB::table('t_product_listings')->where('fk_id_branch', $shop->id)->whereNotNull('fk_id_product')->where('last_report_at', '>=', $now)->pluck('fk_id_product')->unique() as $ip) { try { SearchIndex::put($fk, 't_product_vendors', (int) $ip, $ent); } catch (\Throwable $e) { } }      // found in the search by ASIN / FNSKU at once
        if (! $dry) Audit::log('t_product_listings', 0, 'UPDATE', ['amazon_catalog' => [null, json_encode(array_diff_key($out, ['notes' => 1, 'brands' => 1]))]], 'Amazon listings loaded for ' . $shop->shop_name, $ent);
        return $out + ['dry' => $dry];
    }
}
