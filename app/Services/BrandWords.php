<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12: "batana, bee venom, honey cream go to BYMO; window handles to LAMNOON; brushes and plungers to WE ART LEAVES".
 * Sets a brand on every product whose name or SKU has one of the words. $dry = only shows what would change.
 * $only = 'empty' touches only products without a brand; 'all' also moves products that have another brand.
 */
class BrandWords
{
    public static function apply(int $ent, int $brandId, array $words, bool $dry = true, string $only = 'all', array $notWords = []): array
    {
        $brand = DB::table('cat_brands')->where('id', $brandId)->where('fk_id_ent', $ent)->value('brand_name') ?? throw new \InvalidArgumentException('Brand not found.');
        $words = array_values(array_filter(array_map('trim', $words), fn ($w) => mb_strlen($w) >= 3)); if (! $words) throw new \InvalidArgumentException('Give at least one word of 3 letters or more.');
        $q = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where(function ($w) use ($words) { foreach ($words as $x) { $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $x) . '%'; $w->orWhere('product_name_vendor', 'like', $like)->orWhere('SKU_VENDOR', 'like', $like); } })
            ->where(fn ($w) => $w->whereNull('fk_id_brand')->orWhere('fk_id_brand', '<>', $brandId))->when($only === 'empty', fn ($x) => $x->where(fn ($w) => $w->whereNull('fk_id_brand')->orWhere('fk_id_brand', 0)));
        foreach (array_filter(array_map('trim', $notWords)) as $x) { $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $x) . '%'; $q->where('product_name_vendor', 'not like', $like)->where('SKU_VENDOR', 'not like', $like); }
        $rows = (clone $q)->orderBy('SKU_VENDOR')->limit(2000)->get(['id', 'SKU_VENDOR', 'product_name_vendor', 'fk_id_brand', 'f_active']);
        $names = DB::table('cat_brands')->pluck('brand_name', 'id');
        if (! $dry && count($rows)) { DB::table('t_product_vendors')->whereIn('id', $rows->pluck('id'))->update(['fk_id_brand' => $brandId]);
            Audit::log('t_product_vendors', 0, 'UPDATE', ['brand_by_words' => [null, count($rows) . ' product(s) → ' . $brand . ' (' . implode(', ', $words) . ')']], 'Brand set by words', $ent); }
        return ['brand' => $brand, 'words' => $words, 'count' => count($rows), 'active' => $rows->where('f_active', 1)->count(), 'dry' => $dry,
            'from' => $rows->groupBy(fn ($r) => $names[$r->fk_id_brand] ?? 'no brand')->map->count()->all(), 'sample' => $rows->take(40)->map(fn ($r) => $r->SKU_VENDOR . ' · ' . mb_substr((string) $r->product_name_vendor, 0, 50))->all()];
    }
}
