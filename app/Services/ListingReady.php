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
        $ps = self::base($ent, $f)->orderBy('p.SKU_VENDOR')->limit(1500)->get(['p.id', 'p.SKU_VENDOR as sku', 'p.product_name_vendor as name', 'p.ean', 'p.upc', 'p.sale_price', 'p.stock', 'p.pack_weight_g', 'p.pack_l_mm', 'p.pack_w_mm', 'p.pack_h_mm', 'p.product_description as descr', 'p.f_id_parent', 'p.fk_id_brand', 'p.fk_id_product_type', 'p.fk_id_default_supplier']);
        $ids = $ps->pluck('id')->all(); $pic = ProductPhoto::map($ids);
        $bul = DB::table('t_product_marketplace_values as v')->join('cat_marketplace_fields as fl', 'fl.id', '=', 'v.fk_id_field')->whereIn('v.fk_id_product', $ids ?: [0])->where('fl.field_name', 'like', 'bullet_%')->where('v.field_value', '<>', '')->groupBy('v.fk_id_product')->selectRaw('v.fk_id_product p, COUNT(*) n')->pluck('n', 'p');
        $size = DB::table('t_product_marketplace_values as v')->join('cat_marketplace_fields as fl', 'fl.id', '=', 'v.fk_id_field')->whereIn('v.fk_id_product', $ids ?: [0])->where('fl.field_name', 'size')->pluck('v.field_value', 'v.fk_id_product');
        $out = [];
        foreach ($ps as $p) {
            $need = array_values(array_filter([! isset($pic[$p->id]) ? 'picture' : null, ! $p->ean && ! $p->upc ? 'ean' : null, (float) $p->sale_price <= 0 ? 'price' : null, (float) $p->pack_weight_g <= 0 ? 'weight' : null,
                ! (float) $p->pack_l_mm || ! (float) $p->pack_w_mm || ! (float) $p->pack_h_mm ? 'size' : null, trim((string) $p->descr) === '' && ! ($bul[$p->id] ?? 0) ? 'text' : null]));
            $out[] = ['id' => (int) $p->id, 'sku' => $p->sku, 'name' => $p->name, 'picture' => $pic[$p->id] ?? null, 'ean' => $p->ean ?: $p->upc, 'price' => (float) $p->sale_price ?: null, 'stock' => (int) $p->stock, 'weight_g' => (float) $p->pack_weight_g ? (int) $p->pack_weight_g : null,
                'l_mm' => (float) $p->pack_l_mm ? (int) $p->pack_l_mm : null, 'w_mm' => (float) $p->pack_w_mm ? (int) $p->pack_w_mm : null, 'h_mm' => (float) $p->pack_h_mm ? (int) $p->pack_h_mm : null, 'text' => trim((string) $p->descr) !== '' || ($bul[$p->id] ?? 0) > 0,
                'parent' => (int) $p->f_id_parent ?: null, 'variant' => $size[$p->id] ?? null, 'need' => $need, 'cat' => (int) $p->fk_id_product_type, 'sup' => (int) $p->fk_id_default_supplier];
        }
        return $out;
    }

    public static function page(int $ent, array $f = []): array
    {
        $rows = self::rows($ent, $f); $tot = array_fill_keys(array_keys(self::NEEDS), 0); foreach ($rows as $r) foreach ($r['need'] as $n) $tot[$n]++;
        $ready = count(array_filter($rows, fn ($r) => ! $r['need'])); $all = count($rows);
        if (! empty($f['need']) && isset(self::NEEDS[$f['need']])) $rows = array_values(array_filter($rows, fn ($r) => in_array($f['need'], $r['need'], true)));
        elseif (($f['need'] ?? '') === 'ready') $rows = array_values(array_filter($rows, fn ($r) => ! $r['need']));
        /* owner 09-12 23:46: more filters from the back end (RowFilters) – category, supplier, stock, single / variation, how much is missing */
        $cats = DB::table('cat_product_type')->pluck(Registry::labelColumn('cat_product_type') ?: 'id', 'id')->all(); $sups = DB::table('t_src_suppliers')->where('fk_id_ent', $ent)->pluck('supplier_name', 'id')->all();
        [$objs, $filters, $ff] = RowFilters::apply(collect($rows)->map(fn ($r) => (object) $r), $f, [
            'cat' => ['Category', fn ($r) => $r->cat, fn ($r) => $cats[$r->cat] ?? 'No category'],
            'sup' => ['Supplier', fn ($r) => $r->sup, fn ($r) => $sups[$r->sup] ?? 'No supplier'],
            'stock' => ['Stock', fn ($r) => $r->stock > 0 ? 'in' : 'out', fn ($r) => $r->stock > 0 ? 'In stock' : 'Out of stock'],
            'kind' => ['Single / variation', fn ($r) => $r->parent ? 'child' : 'single', fn ($r) => $r->parent ? 'A variation' : 'Single product'],
            'missing' => ['Missing', fn ($r) => (string) min(3, count($r->need)), fn ($r) => [0 => 'Nothing – ready', 1 => '1 thing', 2 => '2 things', 3 => '3 or more'][min(3, count($r->need))], 'value'],
        ]);
        $rows = $objs->map(fn ($o) => (array) $o)->all();
        usort($rows, fn ($a, $b) => ($b['stock'] > 0) <=> ($a['stock'] > 0) ?: count($b['need']) <=> count($a['need']) ?: strcmp((string) $a['sku'], (string) $b['sku']));      // what we can sell today first
        return ['filters' => $filters, 'f' => $ff, 'rows' => array_slice($rows, 0, 300), 'count' => count($rows), 'all' => $all, 'ready' => $ready, 'totals' => $tot, 'needs' => self::NEEDS,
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

    /** The marketplace the product's bullet points are kept under: where it already has some, else the one that has bullet fields, else the first active one. */
    private static function textMarket(int $ent, int $id): int
    {
        $have = DB::table('t_product_marketplace_values as v')->join('cat_marketplace_fields as f', 'f.id', '=', 'v.fk_id_field')->where('v.fk_id_product', $id)->where('f.field_name', 'like', 'bullet_%')->value('v.fk_id_marketplace'); if ($have) return (int) $have;
        $any = DB::table('cat_marketplace_fields as f')->join('cat_marketplaces as m', 'm.id', '=', 'f.fk_id_marketplace')->whereIn('m.fk_id_ent', [0, $ent])->where('f.field_name', 'bullet_1')->orderBy('f.fk_id_marketplace')->value('f.fk_id_marketplace'); if ($any) return (int) $any;
        return (int) (DB::table('cat_marketplaces')->whereIn('fk_id_ent', [0, $ent])->where('f_active', 1)->orderBy('id')->value('id') ?: DB::table('t_product_marketplace_values')->where('fk_id_product', $id)->value('fk_id_marketplace') ?: DB::table('cat_marketplaces')->orderBy('id')->value('id') ?: DB::table('t_branches')->where('fk_id_ent', $ent)->orderBy('id')->value('fk_id_marketplace'));
    }

    /** Description and bullet points of one product, as the listing file will use them. */
    public static function text(int $ent, int $id): array
    {
        $p = DB::table('t_product_vendors')->where('id', $id)->where('fk_id_ent', $ent)->first(['id', 'SKU_VENDOR', 'product_name_vendor', 'product_description']) ?? throw new \InvalidArgumentException('Product not found.');
        $v = DB::table('t_product_marketplace_values as v')->join('cat_marketplace_fields as f', 'f.id', '=', 'v.fk_id_field')->where('v.fk_id_product', $id)->where('f.field_name', 'like', 'bullet_%')->orderByRaw('v.fk_id_marketplace = ? DESC', [self::textMarket($ent, $id)])->get(['f.field_name', 'v.field_value']);
        $b = []; foreach ($v as $r) $b[$r->field_name] ??= (string) $r->field_value;
        return ['id' => (int) $p->id, 'sku' => $p->SKU_VENDOR, 'name' => $p->product_name_vendor, 'description' => (string) $p->product_description, 'bullets' => array_map(fn ($i) => $b["bullet_$i"] ?? '', [1, 2, 3, 4, 5])];
    }

    public static function saveText(int $ent, int $id, array $in): array
    {
        $p = DB::table('t_product_vendors')->where('id', $id)->where('fk_id_ent', $ent)->first(['id', 'product_description', 'fk_id_brand', 'SKU_VENDOR']) ?? throw new \InvalidArgumentException('Product not found.');
        $desc = mb_substr(trim((string) ($in['description'] ?? '')), 0, 8000); $bul = array_map(fn ($x) => mb_substr(trim((string) $x), 0, 500), array_pad(array_slice(array_values((array) ($in['bullets'] ?? [])), 0, 5), 5, ''));
        $mp = self::textMarket($ent, $id); if (! $mp) throw new \InvalidArgumentException('Add a marketplace first.');
        DB::transaction(function () use ($ent, $id, $p, $desc, $bul, $mp) {
            if ((string) $p->product_description !== $desc) { DB::table('t_product_vendors')->where('id', $id)->update(['product_description' => $desc ?: null]); Audit::log('t_product_vendors', $id, 'UPDATE', ['product_description' => [mb_substr((string) $p->product_description, 0, 80), mb_substr($desc, 0, 80)]], 'Listing readiness', $ent); }
            foreach ($bul as $i => $t) { $k = 'bullet_' . ($i + 1);
                $fid = (int) (DB::table('cat_marketplace_fields')->where('fk_id_marketplace', $mp)->where('field_name', $k)->value('id') ?: DB::table('cat_marketplace_fields')->insertGetId(RecordService::fillNotNull('cat_marketplace_fields', ['fk_id_marketplace' => $mp, 'field_label' => AmazonCatalog::FIELDS[$k], 'field_name' => $k, 'field_type' => 'text', 'f_active' => 1, 'sort_order' => 100 + $i, 'created_at' => now()])));
                if ($t === '') DB::table('t_product_marketplace_values')->where(['fk_id_product' => $id, 'fk_id_marketplace' => $mp, 'fk_id_field' => $fid])->delete();
                else DB::table('t_product_marketplace_values')->updateOrInsert(['fk_id_product' => $id, 'fk_id_marketplace' => $mp, 'fk_id_field' => $fid], ['field_value' => $t, 'updated_at' => now()]); }
        });
        return ['message' => 'Saved – the listing file uses it from now on.', 'row' => collect(self::rows($ent, ['brand' => $p->fk_id_brand, 'q' => $p->SKU_VENDOR]))->firstWhere('id', $id)];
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
