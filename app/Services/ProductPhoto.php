<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12 19:23 "the listings show but without pictures": one rule for the picture of a product, used wherever a product is shown.
 * Its own first picture → its main picture → the picture of another SKU on the same ASIN (FBM twin, return SKU) → of its family
 * (a parent shows its first variation's, a variation its parent's or a sister's). Never empty when the family has one.
 */
class ProductPhoto
{
    /** [product id => picture address] for the ids that have one by the rule. */
    public static function map(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids)))); if (! $ids) return [];
        $out = self::own($ids); $left = array_values(array_diff($ids, array_keys($out))); if (! $left) return $out;
        // the same ASIN under another SKU
        $asin = DB::table('t_product_listings')->whereIn('fk_id_product', $left)->whereNotNull('asin')->where('asin', '<>', '')->pluck('asin', 'fk_id_product')->all();
        if ($asin) { $tw = DB::table('t_product_listings')->whereIn('asin', array_values($asin))->whereNotIn('fk_id_product', $left)->whereNotNull('fk_id_product')->get(['asin', 'fk_id_product']);
            $pic = self::own($tw->pluck('fk_id_product')->all()); foreach ($asin as $pid => $a) foreach ($tw as $t) if ($t->asin === $a && isset($pic[$t->fk_id_product])) { $out[$pid] = $pic[$t->fk_id_product]; break; } }
        $left = array_values(array_diff($ids, array_keys($out))); if (! $left) return $out;
        // the family
        $fam = DB::table('t_product_vendors')->whereIn('id', $left)->get(['id', 'f_id_parent']);
        $kids = DB::table('t_product_vendors')->whereIn('f_id_parent', $left)->where('f_active', 1)->orderBy('SKU_VENDOR')->get(['id', 'f_id_parent']);
        $par = $fam->pluck('f_id_parent')->filter()->unique()->values()->all(); $sis = $par ? DB::table('t_product_vendors')->whereIn('f_id_parent', $par)->where('f_active', 1)->orderBy('SKU_VENDOR')->get(['id', 'f_id_parent']) : collect();
        $pic = self::own(array_merge($kids->pluck('id')->all(), $par, $sis->pluck('id')->all()));
        foreach ($fam as $p) {
            foreach ($kids as $k) if ((int) $k->f_id_parent === (int) $p->id && isset($pic[$k->id])) { $out[$p->id] = $pic[$k->id]; continue 2; }
            if ($p->f_id_parent && isset($pic[$p->f_id_parent])) { $out[$p->id] = $pic[$p->f_id_parent]; continue; }
            foreach ($sis as $k) if ($p->f_id_parent && (int) $k->f_id_parent === (int) $p->f_id_parent && isset($pic[$k->id])) { $out[$p->id] = $pic[$k->id]; continue 2; }
        }
        return $out;
    }

    public static function of(int $id): ?string { return self::map([$id])[$id] ?? null; }

    /** The product's own picture: first of its picture list, else its main picture field. */
    private static function own(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids)))); if (! $ids) return []; $out = [];
        foreach (DB::table('t_product_vendors_images')->whereIn('fk_id_product_vendors', $ids)->orderByDesc('f_main')->orderBy('sort_no')->orderBy('id')->get(['fk_id_product_vendors as p', 'image_url', 'thumb_url']) as $i)
            if (! isset($out[$i->p]) && ($u = ProductVault::imageUrl($i->thumb_url ?: $i->image_url))) $out[$i->p] = $u;
        foreach (DB::table('t_product_vendors')->whereIn('id', array_diff($ids, array_keys($out)) ?: [0])->whereNotNull('product_img')->where('product_img', '<>', '')->pluck('product_img', 'id') as $id => $v) if ($u = ProductVault::imageUrl($v)) $out[$id] = $u;
        return $out;
    }
}
