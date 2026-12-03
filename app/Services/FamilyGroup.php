<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12 "parent ASIN, child ASIN, child SKU in order": products that are one family but stand alone (a marketplace report gives no parent for them)
 * are found by their SKU and put under one parent with one press – and taken apart again the same way.
 * The rule is the SKU only, never a guess from the name: the SKU is cut at " - " (or "-"); the parts at its end that are a colour or a pack / number are the variation,
 * what is left is the family code (TB - Black - 3pcs → TB; FBA-TOILET-BRUSH-BLK-2 → FBA-TOILET-BRUSH-BLK). A family needs two or more products of the same brand.
 * The parent is the one whose SKU is "<code> parent …" when there is one; otherwise a new parent "<code>-Parent" is made (no stock, no price of its own).
 */
class FamilyGroup
{
    private const COLOURS = ['black', 'white', 'grey', 'gray', 'beige', 'green', 'blue', 'sky blue', 'navy', 'red', 'pink', 'purple', 'yellow', 'orange', 'brown', 'gold', 'silver', 'cream', 'ivory', 'clear', 'transparent', 'rose gold', 'khaki', 'teal', 'multi', 'multicolour'];

    /** SKU → [family code, variation words] or null when the SKU shows no variation. */
    public static function key(string $sku): ?array
    {
        $sku = trim($sku); if ($sku === '') return null;
        $parts = preg_split(str_contains($sku, ' - ') ? '/\s+-\s+/' : '/-/', $sku); $keep = []; $var = [];
        $keep = array_values(array_filter(array_map('trim', $parts), fn ($p) => $p !== ''));
        while (count($keep) > 1 && (preg_match('/^\d{1,4}\s*(pcs?|pk|pack|x|ml|g)?$/i', $p = end($keep)) || in_array(mb_strtolower($p), self::COLOURS, true))) array_unshift($var, array_pop($keep));      // only the END of the SKU is the variation (105-1014-A stays one product)
        $code = implode(str_contains($sku, ' - ') ? ' - ' : '-', $keep);
        return $var && $keep && preg_match('/[A-Za-z]/', $code) && mb_strlen($code) >= 2 ? [$code, $var] : null;
    }

    private static function norm(string $s): string { return preg_replace('/[^a-z0-9]/', '', mb_strtolower($s)); }

    /** Families that can be put together: products standing alone, same code, same brand. */
    public static function suggest(int $ent, ?string $only = null): array
    {
        $rows = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->where(fn ($w) => $w->whereNull('f_id_parent')->orWhere('f_id_parent', 0))->where(fn ($w) => $w->whereNull('f_parent')->orWhereIn('f_parent', [0, 1]))->where(fn ($w) => $w->whereNull('fk_id_merged_into')->orWhere('fk_id_merged_into', 0))
            ->orderBy('SKU_VENDOR')->get(['id', 'SKU_VENDOR', 'product_name_vendor', 'fk_id_brand', 'stock', 'product_img']);
        $fam = [];
        foreach ($rows as $p) { if (! ($k = self::key((string) $p->SKU_VENDOR))) continue; $fam[self::norm($k[0]) . '|' . (int) $p->fk_id_brand][] = ['p' => $p, 'code' => $k[0], 'var' => $k[1]]; }
        $parents = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_active', 1)->where('f_parent', 2)->get(['id', 'SKU_VENDOR', 'product_name_vendor', 'fk_id_brand']);
        $brands = DB::table('cat_brands')->where('fk_id_ent', $ent)->pluck('brand_name', 'id'); $asin = DB::table('t_product_listings')->where('fk_id_ent', $ent)->whereNotNull('asin')->pluck('asin', 'fk_id_product');
        $out = []; $pics = ProductPhoto::map($rows->pluck('id')->all());
        foreach ($fam as $fk => $m) {
            if (count($m) < 2 || count($m) > 60) continue;
            $code = $m[0]['code']; if ($only !== null && self::norm($only) !== self::norm($code)) continue; $brand = (int) $m[0]['p']->fk_id_brand; $nc = self::norm($code);
            $par = $parents->first(fn ($x) => (int) $x->fk_id_brand === $brand && (self::norm((string) $x->SKU_VENDOR) === $nc || str_starts_with(self::norm((string) $x->SKU_VENDOR), $nc . 'parent')));
            $out[] = ['code' => $code, 'brand' => $brand ?: null, 'brand_name' => $brand ? trim((string) ($brands[$brand] ?? '')) : null,
                'parent' => $par ? ['id' => (int) $par->id, 'sku' => $par->SKU_VENDOR, 'name' => $par->product_name_vendor, 'children' => (int) DB::table('t_product_vendors')->where('f_id_parent', $par->id)->where('f_active', 1)->count()] : null,
                'new_parent_sku' => $par ? null : $code . '-Parent', 'name' => self::commonName(array_map(fn ($x) => (string) $x['p']->product_name_vendor, $m)),
                'members' => array_map(fn ($x) => ['id' => (int) $x['p']->id, 'sku' => $x['p']->SKU_VENDOR, 'name' => $x['p']->product_name_vendor, 'variation' => implode(' · ', $x['var']), 'stock' => (int) $x['p']->stock,
                    'asin' => $asin[$x['p']->id] ?? null, 'image' => $pics[$x['p']->id] ?? null], $m)];
        }
        usort($out, fn ($a, $b) => count($b['members']) <=> count($a['members']) ?: strcmp($a['code'], $b['code']));
        return $out;
    }

    /** The words every name starts with; the first name when they share nothing. */
    private static function commonName(array $names): string
    {
        $w = preg_split('/\s+/', trim($names[0] ?? '')); $n = count($w);
        foreach ($names as $x) { $v = preg_split('/\s+/', trim($x)); $i = 0; while ($i < $n && isset($v[$i]) && mb_strtolower($v[$i]) === mb_strtolower($w[$i])) $i++; $n = $i; }
        $c = trim(implode(' ', array_slice($w, 0, $n)), " -–,·");
        return mb_strlen($c) >= 8 ? $c : trim($names[0] ?? '');
    }

    /** Put one family together. $dry shows what would happen. */
    public static function group(int $ent, string $code, ?object $u, bool $dry = false): array
    {
        if ($u) Perm::need($u, 'stock.variations');
        $f = self::suggest($ent, $code)[0] ?? throw new \InvalidArgumentException("No family \"$code\" to put together – it needs two or more products standing alone with this SKU code.");
        $ids = array_column($f['members'], 'id');
        if ($dry) return ['dry_run' => true, 'code' => $f['code'], 'parent' => $f['parent']['sku'] ?? $f['new_parent_sku'] . ' (new)', 'children' => array_column($f['members'], 'sku')];
        return DB::transaction(function () use ($ent, $f, $ids) {
            $made = false;
            if ($f['parent']) $pid = $f['parent']['id'];
            else {
                $sku = $f['new_parent_sku']; $i = 1; while (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('SKU_VENDOR', $sku)->exists()) $sku = $f['new_parent_sku'] . '-' . (++$i);
                $first = DB::table('t_product_vendors')->where('id', $ids[0])->first();
                $pid = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', array_filter(['fk_id_ent' => $ent, 'SKU_VENDOR' => $sku, 'product_name_vendor' => $f['name'], 'fk_id_brand' => $f['brand'], 'fk_id_vendor' => $first->fk_id_vendor, 'fk_id_product_type' => $first->fk_id_product_type,
                    'fk_id_product_condition' => $first->fk_id_product_condition, 'product_img' => $first->product_img, 'f_parent' => 2, 'fk_id_product_vendor_self' => 1, 'f_group_name' => $f['code'], 'f_active' => 1, 'stock' => 0, 'd_created' => now()->toDateString(),
                    'created_by' => (int) (Context::userId() ?? 0)], fn ($v) => $v !== null)));
                Audit::log('t_product_vendors', $pid, 'INSERT', ['family group' => $f['code'], 'sku' => $sku], 'Parent made to hold the family', $ent); $made = true;
            }
            DB::table('t_product_vendors')->whereIn('id', $ids)->update(['f_parent' => 3, 'f_id_parent' => $pid]);
            foreach ($ids as $id) Audit::log('t_product_vendors', $id, 'UPDATE', ['family group' => $f['code'], 'f_id_parent' => [null, $pid]], 'Put under its parent', $ent);
            $sku = DB::table('t_product_vendors')->where('id', $pid)->value('SKU_VENDOR'); Learn::note($ent, 'family', $f['code'], (string) $sku);
            return ['parent' => $pid, 'parent_sku' => $sku, 'made_parent' => $made, 'children' => $ids, 'message' => count($ids) . " products are now variations of $sku" . ($made ? ' (new parent)' : '') . '.'];
        });
    }

    /** Take them apart again: the given children stand alone; a parent this made, left empty, is switched off. */
    public static function ungroup(int $ent, int $parentId, array $ids, ?object $u): array
    {
        if ($u) Perm::need($u, 'stock.variations');
        $ids = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_id_parent', $parentId)->whereIn('id', array_map('intval', $ids))->pluck('id')->all();
        if (! $ids) throw new \InvalidArgumentException('None of these is a variation of that parent.');
        return DB::transaction(function () use ($ent, $parentId, $ids) {
            DB::table('t_product_vendors')->whereIn('id', $ids)->update(['f_parent' => 1, 'f_id_parent' => 0]);
            foreach ($ids as $id) Audit::log('t_product_vendors', $id, 'UPDATE', ['family ungroup' => true, 'f_id_parent' => [$parentId, null]], 'Stands alone again', $ent);
            $off = false;
            if (! DB::table('t_product_vendors')->where('f_id_parent', $parentId)->where('f_active', 1)->exists()
                && DB::table('sys_audit_log')->where('table_name', 't_product_vendors')->where('record_id', $parentId)->where('action', 'INSERT')->where('changes_json', 'like', '%family group%')->exists()
                && ! DB::table('t_product_listings')->where('fk_id_product', $parentId)->exists()) { DB::table('t_product_vendors')->where('id', $parentId)->update(['f_active' => 0]); $off = true; }
            return ['children' => $ids, 'parent_off' => $off, 'message' => count($ids) . ' products stand alone again' . ($off ? '; the empty parent is switched off.' : '.')];
        });
    }
}
