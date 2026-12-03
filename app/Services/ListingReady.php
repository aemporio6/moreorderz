<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12 (listings are made from the tool): what each product still needs before it can be listed anywhere – picture, EAN, price,
 * parcel weight and size, description / bullet points – on one screen, filled right there. What the family already knows is offered:
 * a variation of the same parent and the same size (only the colour differs) takes the parcel weight, size and description of its sister – only where empty.
 */
class ListingReady
{
    public const NEEDS = ['picture' => 'Picture', 'ean' => 'EAN', 'price' => 'Price', 'weight' => 'Parcel weight', 'size' => 'Parcel size', 'text' => 'Description / bullets'];
    public const EDIT = ['ean' => 'ean', 'price' => 'sale_price', 'weight_g' => 'pack_weight_g', 'l_mm' => 'pack_l_mm', 'w_mm' => 'pack_w_mm', 'h_mm' => 'pack_h_mm'];

    private static function base(int $ent, array $f)
    {
        $parents = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_id_parent', '>', 0)->where('f_active', 1)->distinct()->pluck('f_id_parent')->all();
        $q = DB::table('t_product_vendors as p')->where('p.fk_id_ent', $ent)->where('p.f_active', 1)->where(fn ($w) => $w->whereNull('p.f_parent')->orWhere('p.f_parent', '<>', 2))->whereNotIn('p.id', $parents ?: [0]);
        if (! empty($f['brand'])) $q->where('p.fk_id_brand', (int) $f['brand']); else $q->whereIn('p.fk_id_brand', DB::table('cat_brands')->where('fk_id_ent', $ent)->where('f_own', 1)->select('id'));      // our own brands first: these are the ones we list
        if (($s = trim((string) ($f['q'] ?? ''))) !== '') $q->where(function ($w) use ($s, $ent) { $w->where('p.SKU_VENDOR', 'like', "%$s%")->orWhere('p.product_name_vendor', 'like', "%$s%"); ProductFind::orListing($w, 'p.id', $ent, $s, 'p'); });
        return $q;
    }

    private static function rows(int $ent, array $f): array
    {
        $ps = self::base($ent, $f)->orderBy('p.SKU_VENDOR')->limit(1500)->get(['p.id', 'p.SKU_VENDOR as sku', 'p.product_name_vendor as name', 'p.ean', 'p.upc', 'p.sale_price', 'p.stock', 'p.pack_weight_g', 'p.pack_l_mm', 'p.pack_w_mm', 'p.pack_h_mm', 'p.product_description as descr', 'p.f_id_parent', 'p.fk_id_brand']);
        $ids = $ps->pluck('id')->all(); $pic = ProductPhoto::map($ids);
        $bul = DB::table('t_product_marketplace_values as v')->join('cat_marketplace_fields as fl', 'fl.id', '=', 'v.fk_id_field')->whereIn('v.fk_id_product', $ids ?: [0])->where('fl.field_name', 'like', 'bullet_%')->where('v.field_value', '<>', '')->groupBy('v.fk_id_product')->selectRaw('v.fk_id_product p, COUNT(*) n')->pluck('n', 'p');
        $size = DB::table('t_product_marketplace_values as v')->join('cat_marketplace_fields as fl', 'fl.id', '=', 'v.fk_id_field')->whereIn('v.fk_id_product', $ids ?: [0])->where('fl.field_name', 'size')->pluck('v.field_value', 'v.fk_id_product');
        $out = [];
        foreach ($ps as $p) {
            $need = array_values(array_filter([! isset($pic[$p->id]) ? 'picture' : null, ! $p->ean && ! $p->upc ? 'ean' : null, (float) $p->sale_price <= 0 ? 'price' : null, (float) $p->pack_weight_g <= 0 ? 'weight' : null,
                ! (float) $p->pack_l_mm || ! (float) $p->pack_w_mm || ! (float) $p->pack_h_mm ? 'size' : null, trim((string) $p->descr) === '' && ! ($bul[$p->id] ?? 0) ? 'text' : null]));
            $out[] = ['id' => (int) $p->id, 'sku' => $p->sku, 'name' => $p->name, 'picture' => $pic[$p->id] ?? null, 'ean' => $p->ean ?: $p->upc, 'price' => (float) $p->sale_price ?: null, 'stock' => (int) $p->stock, 'weight_g' => (float) $p->pack_weight_g ? (int) $p->pack_weight_g : null,
                'l_mm' => (float) $p->pack_l_mm ? (int) $p->pack_l_mm : null, 'w_mm' => (float) $p->pack_w_mm ? (int) $p->pack_w_mm : null, 'h_mm' => (float) $p->pack_h_mm ? (int) $p->pack_h_mm : null, 'text' => trim((string) $p->descr) !== '' || ($bul[$p->id] ?? 0) > 0,
                'parent' => (int) $p->f_id_parent ?: null, 'variant' => $size[$p->id] ?? null, 'need' => $need];
        }
        return $out;
    }

    public static function page(int $ent, array $f = []): array
    {
        $rows = self::rows($ent, $f); $tot = array_fill_keys(array_keys(self::NEEDS), 0); foreach ($rows as $r) foreach ($r['need'] as $n) $tot[$n]++;
        $ready = count(array_filter($rows, fn ($r) => ! $r['need'])); $all = count($rows);
        if (! empty($f['need']) && isset(self::NEEDS[$f['need']])) $rows = array_values(array_filter($rows, fn ($r) => in_array($f['need'], $r['need'], true)));
        elseif (($f['need'] ?? '') === 'ready') $rows = array_values(array_filter($rows, fn ($r) => ! $r['need']));
        usort($rows, fn ($a, $b) => ($b['stock'] > 0) <=> ($a['stock'] > 0) ?: count($b['need']) <=> count($a['need']) ?: strcmp((string) $a['sku'], (string) $b['sku']));      // what we can sell today first
        return ['rows' => array_slice($rows, 0, 300), 'count' => count($rows), 'all' => $all, 'ready' => $ready, 'totals' => $tot, 'needs' => self::NEEDS,
            'brands' => DB::table('cat_brands')->where('fk_id_ent', $ent)->where('f_active', 1)->whereIn('id', DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->whereNotNull('fk_id_brand')->select('fk_id_brand'))->orderByDesc('f_own')->orderBy('brand_name')->get(['id', 'brand_name', 'f_own'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => trim((string) $b->brand_name), 'own' => (bool) $b->f_own])->all(),
            'family' => count(self::familyFill($ent, true, $f)['rows'])];
    }

    /** One box filled on the screen. */
    public static function save(int $ent, int $id, array $in): array
    {
        $p = DB::table('t_product_vendors')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Product not found.'); $set = []; $chg = [];
        foreach (self::EDIT as $k => $col) { if (! array_key_exists($k, $in)) continue; $v = trim((string) $in[$k]);
            if ($k === 'ean') { if ($v !== '' && ! preg_match('/^\d{8,14}$/', $v)) throw new \InvalidArgumentException('An EAN / UPC is 8 to 14 digits.'); if ($v !== '' && DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('ean', $v)->where('id', '<>', $id)->where('f_active', 1)->exists()) throw new \InvalidArgumentException('Another product already has this EAN.'); $val = $v === '' ? null : $v; }
            else { if ($v !== '' && (! is_numeric($v) || (float) $v < 0)) throw new \InvalidArgumentException('Give a number, 0 or more.'); $val = $v === '' ? null : ($k === 'price' ? round((float) $v, 2) : (int) round((float) $v)); if ($k !== 'price' && $val !== null && $val > 100000) throw new \InvalidArgumentException('That is too large – weight in grams, size in millimetres.'); }
            if ((string) $p->$col !== (string) $val) { $set[$col] = $val ?? ($k === 'price' ? 0 : null); $chg[$col] = [$p->$col, $val]; } }
        if ($set) { DB::table('t_product_vendors')->where('id', $id)->update($set); Audit::log('t_product_vendors', $id, 'UPDATE', $chg, 'Listing readiness', $ent); }
        return ['saved' => count($set), 'row' => collect(self::rows($ent, ['brand' => $p->fk_id_brand, 'q' => $p->SKU_VENDOR]))->firstWhere('id', $id)];
    }

    /** Sisters of one parent with the same size (only the colour differs) share parcel weight, size and description – filled only where empty. */
    public static function familyFill(int $ent, bool $dry, array $f = []): array
    {
        $rows = self::rows($ent, array_diff_key($f, ['need' => 1, 'q' => 1])); $by = []; foreach ($rows as $r) if ($r['parent'] && $r['variant']) $by[$r['parent'] . '|' . mb_strtolower(trim($r['variant']))][] = $r;
        $out = []; $cols = ['weight_g' => 'pack_weight_g', 'l_mm' => 'pack_l_mm', 'w_mm' => 'pack_w_mm', 'h_mm' => 'pack_h_mm'];
        foreach ($by as $grp) { if (count($grp) < 2) continue;
            foreach ($grp as $r) { $set = []; $from = null;
                foreach ($cols as $k => $col) if (! $r[$k]) foreach ($grp as $o) if ($o['id'] !== $r['id'] && $o[$k]) { $set[$col] = $o[$k]; $from = $o['sku']; break; }
                if ($set) $out[] = ['id' => $r['id'], 'sku' => $r['sku'], 'from' => $from, 'set' => $set]; } }
        if (! $dry) foreach ($out as $o) { DB::table('t_product_vendors')->where('id', $o['id'])->update($o['set']); Audit::log('t_product_vendors', $o['id'], 'UPDATE', array_map(fn ($v) => [null, $v], $o['set']), 'Listing readiness: taken from its sister ' . $o['from'], $ent); }
        return ['rows' => $out, 'dry' => $dry, 'message' => $dry ? count($out) . ' product(s) can take the parcel weight / size of a sister.' : count($out) . ' product(s) filled from their sisters.'];
    }
}
