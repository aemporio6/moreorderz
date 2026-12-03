<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12 "these SKUs / ASINs in every dropdown": wherever a product is looked for, what the marketplaces call it finds it too –
 * ASIN, FNSKU, the marketplace's own SKU, item id, EAN / UPC. One rule, used by every product search.
 */
class ProductFind
{
    /** The products (ids, as a sub-query) whose listing or barcode carries what was typed. */
    public static function ids(?int $ent, string $q)
    {
        $q = trim($q); $like = '%' . addcslashes($q, '%_\\') . '%';
        return DB::table('t_product_listings')->when($ent, fn ($x) => $x->where('fk_id_ent', $ent))->whereNotNull('fk_id_product')
            ->where(fn ($w) => $w->where('asin', 'like', $q . '%')->orWhere('fnsku', $q)->orWhere('item_id', $q)->orWhere('marketplace_sku', 'like', $like))->select('fk_id_product');
    }

    /** Adds "…or known to a marketplace by this" to a where-group of a product query ($id = the product id column). */
    public static function orListing($w, string $id, ?int $ent, ?string $q, ?string $alias = null): void
    {
        $q = trim((string) $q); if (mb_strlen($q) < 3) return;
        $w->orWhereIn($id, self::ids($ent, $q)); $a = (string) $alias !== '' ? $alias . '.' : '';
        if (preg_match('/^\d{8,14}$/', $q)) $w->orWhere($a . 'ean', $q)->orWhere($a . 'upc', $q);
    }

    /** What the marketplaces call a product – for the search index. */
    public static function words(int $productId): array
    {
        $o = [];
        foreach (DB::table('t_product_listings')->where('fk_id_product', $productId)->get(['asin', 'fnsku', 'marketplace_sku', 'item_id']) as $l) foreach ((array) $l as $v) if ($v !== null && $v !== '') $o[] = (string) $v;
        return array_values(array_unique($o));
    }
}
