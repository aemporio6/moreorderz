<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Found on live 27-11: sale lines whose SKU "was not found" are mostly marketplace SKUs that carry the product inside them –
 * a shop prefix and number ("MON-109-B095…", "ALX-101C-1005008666351859"), an ASIN glued to the shop number ("MON-109B07KVQY61C109"),
 * or an AliExpress / eBay item id. After the exact SKU and the remembered aliases, the resolver tries, in order:
 *   1. a listing of the same marketplace with this marketplace SKU;
 *   2. the SKU without its shop prefix (letters-number-) as a product SKU or a listing SKU;
 *   3. an ASIN inside the SKU (B0 + 8) → the listing with that ASIN;
 *   4. a long item number inside the SKU (10+ digits) → the listing with that item id.
 * Two products joined with "+" are a bundle and are never guessed. Each answer says how it was found.
 */
class SkuResolver
{
    /** A long list is looked up in memory (audit 24-12: 1,600 queries for 400 SKUs): preload(company) before it, preload(null) after it. The answers are the same. */
    private static ?array $idx = null;

    private static function key(?string $v): string { return mb_strtolower(\Illuminate\Support\Str::ascii(trim((string) $v, ' '))); }

    public static function preload(?int $ent): void
    {
        self::$idx = null; if (! $ent) return; $x = ['ent' => $ent, 'listing' => [], 'product' => [], 'alias' => []];
        foreach (DB::table('t_product_listings as l')->join('t_branches as b', 'b.id', '=', 'l.fk_id_branch')->where('b.fk_id_ent', $ent)->where('l.fk_id_product', '>', 0)->orderBy('l.id')->get(['b.fk_id_marketplace as mp', 'l.fk_id_product as p', 'l.marketplace_sku', 'l.asin', 'l.item_id']) as $r)
            foreach (['marketplace_sku', 'asin', 'item_id'] as $c) if ($r->$c !== null) foreach ([0, (int) $r->mp] as $m) $x['listing'][$c][$m][self::key($r->$c)][(int) $r->p] = true;      // 0 = every marketplace
        foreach (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->whereNotNull('SKU_VENDOR')->pluck('SKU_VENDOR', 'id') as $id => $v) $x['product'][self::key($v)][] = (int) $id;
        if (\Illuminate\Support\Facades\Schema::hasTable('mo_sku_aliases')) foreach (DB::table('mo_sku_aliases')->where('fk_id_ent', $ent)->where('kind', 'SKU')->orderBy('fk_id_marketplace')->get(['fk_id_marketplace as mp', 'alias_key', 'fk_id_product as p']) as $r) $x['alias'][(int) $r->mp][self::key($r->alias_key)] ??= (int) $r->p;
        self::$idx = $x;
    }

    /** [product id, how] or null */
    public static function find(int $ent, int $marketplaceId, string $sku): ?array
    {
        $raw = trim($sku); if ($raw === '' || str_contains($raw, '+')) return null;
        $low = mb_strtolower($raw);
        $listing = fn (string $col, string $v) => DB::table('t_product_listings as l')->join('t_branches as b', 'b.id', '=', 'l.fk_id_branch')->where('b.fk_id_ent', $ent)
            ->when($marketplaceId, fn ($q) => $q->where('b.fk_id_marketplace', $marketplaceId))->whereRaw("LOWER(TRIM(l.$col)) = ?", [mb_strtolower($v)])->where('l.fk_id_product', '>', 0)->distinct()->pluck('l.fk_id_product');
        $product = fn (string $v) => DB::table('t_product_vendors')->where('fk_id_ent', $ent)->whereRaw('LOWER(TRIM(SKU_VENDOR)) = ?', [mb_strtolower($v)])->pluck('id');
        $ix = self::$idx && self::$idx['ent'] === $ent ? self::$idx : null;
        if ($ix) { $listing = fn (string $col, string $v) => array_keys($ix['listing'][$col][$marketplaceId][self::key($v)] ?? []); $product = fn (string $v) => $ix['product'][self::key($v)] ?? []; }
        $one = fn ($ids, string $how) => count($ids) === 1 ? [(int) $ids[0], $how] : null;
        if ($r = $one($listing('marketplace_sku', $raw), 'listing SKU')) return $r;
        if ($ix) { if ($al = $ix['alias'][0][self::key($low)] ?? $ix['alias'][$marketplaceId][self::key($low)] ?? 0) return [(int) $al, 'another name taught before']; }
        elseif (\Illuminate\Support\Facades\Schema::hasTable('mo_sku_aliases') && ($al = DB::table('mo_sku_aliases')->where('fk_id_ent', $ent)->whereIn('fk_id_marketplace', [0, $marketplaceId])->where('kind', 'SKU')->where('alias_key', $low)->value('fk_id_product'))) return [(int) $al, 'another name taught before'];      // owner 19-12: a SKU confirmed once is found everywhere
        if (preg_match('/^[A-Za-z]{2,5}-[0-9]{2,4}[A-Za-z]?-(.+)$/', $raw, $m)) {
            $rest = trim($m[1], " -");
            if ($rest !== '' && ($r = $one($product($rest), 'SKU without the shop prefix') ?? $one($listing('marketplace_sku', $rest), 'listing SKU without the shop prefix'))) return $r;
        }
        if (preg_match('/B0[A-Z0-9]{8}/', strtoupper($raw), $m) && ($r = $one($listing('asin', $m[0]), 'ASIN ' . $m[0]))) return $r;
        if (preg_match('/\d{10,}/', $raw, $m) && ($r = $one($listing('item_id', $m[0]), 'item id ' . $m[0]))) return $r;
        unset($low);
        return null;
    }
}
