<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12 "eBay and TikTok listings are made FROM the tool's inventory": for the products a shop has not listed yet the tool makes the listing
 * file from what it already knows – title, bullet points and description, pictures in order, price of that marketplace, quantity it can really send,
 * EAN, brand, colour / size, and the parcel's weight and size from the product's packaging. For an eBay shop the file has eBay's upload columns
 * (Seller Hub › Reports › Uploads); for every other marketplace it is the same content as a plain listing sheet. Each line says what is still missing.
 * Nothing is written: the listing appears in the tool when the shop's listings report comes in.
 */
class ListingFile
{
    /** One line per product, ready for a listing. */
    public static function rows(int $ent, int $shopId, array $productIds): array
    {
        $shop = Perm::mine(DB::table('t_branches as b'), 'b.id')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('b.id', $shopId)->where('b.fk_id_ent', $ent)
            ->first(['b.id', 'b.shop_no', 'b.shop_name', 'b.fk_id_marketplace', DB::raw("COALESCE(NULLIF(m.marketplace_short,''), m.marketplace_descr) as marketplace")]) ?? throw new \InvalidArgumentException('Shop not found.');
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds)))); if (! $ids) return ['shop' => $shop, 'ebay' => false, 'rows' => []];
        $ps = DB::table('t_product_vendors as p')->leftJoin('cat_brands as br', 'br.id', '=', 'p.fk_id_brand')->where('p.fk_id_ent', $ent)->whereIn('p.id', $ids)->orderBy('p.SKU_VENDOR')
            ->get(['p.id', 'p.SKU_VENDOR as sku', 'p.product_name_vendor as name', 'p.product_description as descr', 'p.ean', 'p.upc', 'p.stock', 'p.sale_price', 'p.pack_weight_g', 'p.pack_l_mm', 'p.pack_w_mm', 'p.pack_h_mm', 'p.unit_gross_weight', 'p.f_id_parent', 'br.brand_name as brand']);
        $price = DB::table('t_product_marketplace_prices')->whereIn('fk_id_product', $ids)->where('fk_id_marketplace', $shop->fk_id_marketplace)->pluck('sale_price', 'fk_id_product');
        $vals = []; foreach (DB::table('t_product_marketplace_values as v')->join('cat_marketplace_fields as f', 'f.id', '=', 'v.fk_id_field')->whereIn('v.fk_id_product', $ids)->whereNotNull('v.field_value')->where('v.field_value', '<>', '')
            ->orderByRaw('v.fk_id_marketplace = ? DESC', [$shop->fk_id_marketplace])->get(['v.fk_id_product as p', 'f.field_name as k', 'v.field_value as v']) as $r) $vals[$r->p][$r->k] ??= $r->v;
        $imgs = []; foreach (DB::table('t_product_vendors_images')->whereIn('fk_id_product_vendors', $ids)->orderByRaw('fk_id_marketplace = ? DESC', [$shop->fk_id_marketplace])->orderByDesc('f_main')->orderBy('sort_no')->orderBy('id')->get(['fk_id_product_vendors as p', 'image_url']) as $i)
            if (($u = ProductVault::imageUrl($i->image_url)) && ! in_array($u, $imgs[$i->p] ?? [], true) && count($imgs[$i->p] ?? []) < 12) $imgs[$i->p][] = $u;
        $pic = ProductPhoto::map($ids); $titles = DB::table('t_product_listings')->whereIn('fk_id_product', $ids)->whereNotNull('listing_title')->where('listing_title', '<>', '')->orderByDesc('f_active')->pluck('listing_title', 'fk_id_product');
        $ebay = stripos((string) $shop->marketplace, 'ebay') !== false; $out = [];
        foreach ($ps as $p) {
            $v = $vals[$p->id] ?? []; $title = trim((string) ($titles[$p->id] ?? $p->name)); $bul = array_values(array_filter(array_map(fn ($i) => $v["bullet_$i"] ?? null, [1, 2, 3, 4, 5])));
            $pics = $imgs[$p->id] ?? (isset($pic[$p->id]) ? [$pic[$p->id]] : []); $pics = array_values(array_filter($pics, fn ($u) => preg_match('~^https?://~i', $u)));
            $pr = (float) ($price[$p->id] ?? 0) ?: (float) $p->sale_price; $g = (int) round((float) $p->pack_weight_g ?: (float) $p->unit_gross_weight * 1000);
            $short = mb_strlen($title) <= 80 ? $title : rtrim(mb_substr($title, 0, (int) (mb_strrpos(mb_substr($title, 0, 81), ' ') ?: 80)), ' ,-–');
            $need = array_values(array_filter([! $pics ? 'no picture' : null, $pr <= 0 ? 'no price for this marketplace' : null, (int) $p->stock <= 0 ? 'no stock' : null, $g <= 0 ? 'no parcel weight (product › Packaging)' : null,
                ! (float) $p->pack_l_mm ? 'no parcel size' : null, ! $bul && trim((string) $p->descr) === '' ? 'no description / bullet points' : null, $ebay && mb_strlen($title) > 80 ? 'title cut to 80 letters for eBay – check it' : null, ! $p->ean && ! $p->upc ? 'no EAN' : null]));
            $out[] = ['id' => (int) $p->id, 'sku' => $p->sku, 'title' => $ebay ? $short : $title, 'full_title' => $title, 'bullets' => $bul, 'description' => trim((string) $p->descr), 'pictures' => $pics, 'price' => $pr > 0 ? round($pr, 2) : null, 'qty' => max(0, (int) $p->stock),
                'ean' => $p->ean ?: $p->upc, 'brand' => trim((string) $p->brand) ?: null, 'colour' => $v['colour'] ?? null, 'size' => $v['size'] ?? null, 'words' => $v['search_words'] ?? null, 'weight_g' => $g ?: null,
                'l_cm' => (float) $p->pack_l_mm ? round($p->pack_l_mm / 10, 1) : null, 'w_cm' => (float) $p->pack_w_mm ? round($p->pack_w_mm / 10, 1) : null, 'h_cm' => (float) $p->pack_h_mm ? round($p->pack_h_mm / 10, 1) : null, 'need' => $need];
        }
        return ['shop' => $shop, 'ebay' => $ebay, 'rows' => $out];
    }

    public static function html(array $r): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return ($r['bullets'] ? '<ul>' . implode('', array_map(fn ($b) => '<li>' . $e($b) . '</li>', $r['bullets'])) . '</ul>' : '') . ($r['description'] !== '' ? '<p>' . nl2br($e($r['description'])) . '</p>' : '') ?: '<p>' . $e($r['full_title']) . '</p>';
    }

    /** [file name, csv text]. */
    public static function csv(int $ent, int $shopId, array $productIds): array
    {
        $d = self::rows($ent, $shopId, $productIds); if (! $d['rows']) throw new \InvalidArgumentException('Choose the products first.');
        $cell = fn ($v) => '"' . str_replace('"', '""', (string) ($v ?? '')) . '"'; $lines = [];
        if ($d['ebay']) {
            $lines[] = ['*Action(SiteID=UK|Country=GB|Currency=GBP|Version=1193|CC=UTF-8)', 'CustomLabel', '*Category', '*Title', '*ConditionID', 'C:Brand', 'C:Colour', 'C:Size', 'Product:EAN', 'PicURL', '*Description', '*Format', '*Duration', '*StartPrice', '*Quantity', '*Location',
                'WeightMajor', 'WeightMinor', 'PackageLength', 'PackageWidth', 'PackageDepth', 'ShippingProfileName', 'ReturnProfileName', 'PaymentProfileName', 'Still needed (delete this column before uploading)'];
            foreach ($d['rows'] as $r) $lines[] = ['Add', $r['sku'], '', $r['title'], '1000', $r['brand'] ?: 'Unbranded', $r['colour'], $r['size'], $r['ean'] ?: 'Does not apply', implode('|', $r['pictures']), self::html($r), 'FixedPrice', 'GTC', $r['price'], $r['qty'], 'United Kingdom',
                $r['weight_g'] ? intdiv($r['weight_g'], 1000) : '', $r['weight_g'] ? $r['weight_g'] % 1000 : '', $r['l_cm'], $r['w_cm'], $r['h_cm'], '', '', '', implode('; ', array_merge(['eBay category number', 'your business policy names'], $r['need']))];
        } else {
            $lines[] = ['SKU', 'Title', 'Brand', 'EAN', 'Price', 'Quantity', 'Colour', 'Size', 'Bullet 1', 'Bullet 2', 'Bullet 3', 'Bullet 4', 'Bullet 5', 'Description', 'Search words', 'Main picture', 'Other pictures', 'Parcel weight (g)', 'Length (cm)', 'Width (cm)', 'Height (cm)', 'Still needed'];
            foreach ($d['rows'] as $r) $lines[] = array_merge([$r['sku'], $r['title'], $r['brand'], $r['ean'], $r['price'], $r['qty'], $r['colour'], $r['size']], array_pad($r['bullets'], 5, ''), [$r['description'], $r['words'], $r['pictures'][0] ?? '', implode(' | ', array_slice($r['pictures'], 1)), $r['weight_g'], $r['l_cm'], $r['w_cm'], $r['h_cm'], implode('; ', $r['need'])]);
        }
        $csv = "\xEF\xBB\xBF" . implode("\r\n", array_map(fn ($l) => implode(',', array_map($cell, $l)), $lines)) . "\r\n";
        return ['listing_file_' . preg_replace('/[^A-Za-z0-9]+/', '_', trim($d['shop']->shop_no . ' ' . $d['shop']->shop_name)) . '_' . date('Ymd_Hi') . '.csv', $csv];
    }
}
