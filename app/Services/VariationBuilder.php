<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Phase 14.4 (owner 09-12 20:01) – make variations in one go: choose what varies (colour, size, pack, weight, material, style, flavour,
 * scent, capacity … – the central list VARIANT_AXIS, + Add), tick its values (each axis its own central list, + Add), and every combination
 * becomes a child card: SKU = parent SKU + the values' system codes (TB-BLK-P02), name, colour / size, weight worked out (a weight value,
 * or the parent's weight × the pack), so nothing is typed by hand. The cards go into the Variations grid and are saved through its one save path.
 */
class VariationBuilder
{
    public const MAX = 200;

    /** Every axis with its values (value, label, code, hex). */
    /** What the product itself says varies (its form's "What varies"), as axis codes. */
    public static function preset(int $productId): array
    {
        $v = (string) DB::table('t_product_vendors')->where('id', $productId)->value('var_axes');
        return array_values(array_filter(array_map(fn ($x) => strtoupper(trim($x)), explode(',', $v))));
    }

    public static function axes(): array
    {
        RefCodes::fill();
        $out = [];
        foreach (DB::table('sys_field_options')->where('list_code', 'VARIANT_AXIS')->where('f_active', 1)->orderBy('sort')->get(['value', 'label']) as $a) {
            $list = 'VARIANT_' . strtoupper((string) $a->value);
            $out[] = ['axis' => (string) $a->value, 'label' => (string) $a->label, 'list' => $list,
                'values' => DB::table('sys_field_options')->where('list_code', $list)->where('f_active', 1)->orderBy('sort')->orderBy('id')->get(['value', 'label', 'short_code', 'hex'])
                    ->map(fn ($v) => ['value' => (string) $v->value, 'label' => (string) $v->label, 'code' => (string) $v->short_code, 'hex' => $v->hex])->all()];
        }
        return $out;
    }

    /** + Add a value to an axis (or a new axis with $axis = 'AXIS'): saved in its central list, the code made by the system. */
    public static function addValue(?object $u, string $axis, string $label): array
    {
        Perm::need($u, 'stock.variations');
        $label = trim(preg_replace('/\s+/u', ' ', $label)); if ($label === '' || mb_strlen($label) > 60) throw new \InvalidArgumentException('Type the new value (up to 60 characters).');
        $list = strtoupper($axis) === 'AXIS' ? 'VARIANT_AXIS' : 'VARIANT_' . strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', $axis));
        if ($list !== 'VARIANT_AXIS' && ! DB::table('sys_field_options')->where('list_code', 'VARIANT_AXIS')->where('value', substr($list, 8))->exists()) throw new \InvalidArgumentException('Unknown kind of variation.');
        $value = $list === 'VARIANT_AXIS' ? strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $label)) : (in_array($list, ['VARIANT_COLOUR', 'VARIANT_SIZE'], true) ? strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $label)) ?: $label : $label);
        $have = DB::table('sys_field_options')->where('list_code', $list)->where(fn ($w) => $w->whereRaw('LOWER(label) = ?', [mb_strtolower($label)])->orWhere('value', $value))->first();
        if (! $have) {
            if (! DB::table('sys_field_lists')->where('list_code', $list)->exists()) DB::table('sys_field_lists')->insert(['list_code' => $list, 'title' => 'Variation: ' . $label, 'f_fixed' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('sys_field_options')->insert(['list_code' => $list, 'value' => mb_substr($value, 0, 120), 'label' => $label, 'sort' => (int) DB::table('sys_field_options')->where('list_code', $list)->max('sort') + 10, 'f_active' => 1, 'created_by' => \Illuminate\Support\Facades\Auth::id(), 'created_at' => now()]);
            RefCodes::fill($list); Audit::log('sys_field_options', 0, 'INSERT', ['list' => $list, 'value' => $value]);
        } elseif (! $have->f_active) DB::table('sys_field_options')->where('id', $have->id)->update(['f_active' => 1]);
        $r = DB::table('sys_field_options')->where('list_code', $list)->where(fn ($w) => $w->whereRaw('LOWER(label) = ?', [mb_strtolower($label)])->orWhere('value', $value))->first();
        return ['value' => (string) $r->value, 'label' => (string) $r->label, 'code' => (string) $r->short_code, 'message' => $have ? 'Already in the list – chosen' : 'Added to the list'];
    }

    /** A weight written as "500 g", "1.5kg", "2 lb" → [number, unit]. */
    public static function weightOf(string $label): ?array
    {
        return preg_match('/^\s*([\d.,]+)\s*(g|gr|gram|grams|kg|kgs|lb|lbs|oz)\b/i', $label, $m) ? [(float) str_replace(',', '.', $m[1]), ['g' => 'G', 'gr' => 'G', 'gram' => 'G', 'grams' => 'G', 'kg' => 'KG', 'kgs' => 'KG', 'lb' => 'LB', 'lbs' => 'LB', 'oz' => 'OZ'][strtolower($m[2])]] : null;
    }

    /** A pack written as "Pack of 3", "3 pack", "x3", "3" → 3. */
    public static function packOf(string $label): ?int
    {
        return preg_match('/(\d+)/', $label, $m) ? max(1, (int) $m[1]) : null;
    }

    /** Every combination of the ticked values as child cards (nothing saved). $picks = [axis => [value, …]] in the order chosen. */
    public static function preview(int $parentId, array $picks, ?object $u): array
    {
        Perm::need($u, 'stock.variations');
        $p = DB::table('t_product_vendors')->where('id', $parentId)->where('fk_id_ent', Context::ent())->first() ?? throw new \InvalidArgumentException('Product not found.');
        if ((int) $p->f_parent === 3) throw new \InvalidArgumentException('This product is a child product and child sku can not be added for this product');
        $axes = collect(self::axes())->keyBy('axis'); $lists = [];
        foreach ($picks as $axis => $vals) {
            $ax = $axes[$axis] ?? null; if (! $ax) continue; $by = collect($ax['values'])->keyBy('value');
            $chosen = array_values(array_filter(array_map(fn ($v) => $by[(string) $v] ?? null, (array) $vals))); if ($chosen) $lists[$axis] = $chosen;
        }
        if (! $lists) throw new \InvalidArgumentException('Tick at least one value.');
        $combos = [[]]; foreach ($lists as $axis => $vals) { $next = []; foreach ($combos as $c) foreach ($vals as $v) $next[] = $c + [$axis => $v]; $combos = $next; if (count($combos) > self::MAX) throw new \InvalidArgumentException('More than ' . self::MAX . ' combinations – tick fewer values.'); }
        $base = strtoupper(trim((string) $p->SKU_VENDOR)); $have = DB::table('t_product_vendors')->where('fk_id_ent', Context::ent())->where('SKU_VENDOR', 'like', $base . '-%')->pluck('id', 'SKU_VENDOR')->mapWithKeys(fn ($id, $s) => [strtoupper($s) => $id]);
        $kids = DB::table('t_product_vendors')->where('f_id_parent', $p->id)->where('f_parent', 3)->pluck('id', 'SKU_VENDOR')->mapWithKeys(fn ($id, $s) => [strtoupper($s) => $id]);
        // a child made earlier by hand ("TBR - Black - 2pcs", "Pack of 2 - Black - …") is found by its meaning, so it is updated, never made twice
        $kidRows = DB::table('t_product_vendors')->where('f_id_parent', $p->id)->where('f_parent', 3)->where('f_active', 1)->get(['id', 'SKU_VENDOR', 'product_name_vendor', 'variant', 'f_color', 'f_size']);
        $norm = fn ($t) => ' ' . preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $t)) . ' ';
        $sameAs = function (array $c) use ($kidRows, $norm) {
            foreach ($kidRows as $k) { $hay = $norm($k->SKU_VENDOR . ' ' . $k->product_name_vendor . ' ' . $k->variant . ' ' . $k->f_color . ' ' . $k->f_size); $ok = true;
                foreach ($c as $axis => $v) { $n = $axis === 'PACK' ? self::packOf($v['label']) : null;
                    $hit = str_contains($hay, $norm($v['label'])) || ($v['value'] !== '' && str_contains($hay, $norm($v['value'])))
                        || ($n !== null && (preg_match('/ ' . $n . ' ?(pc|pcs|pack|pk|x) /', $hay) || str_contains($hay, ' pack of ' . $n . ' ') || ($n === 1 && preg_match('/ (single|1 ?pc|1 ?pcs) /', $hay))));
                    if (! $hit) { $ok = false; break; } }
                if ($ok) return $k; }
            return null; };
        $cards = [];
        foreach ($combos as $c) {
            $sku = mb_substr($base . '-' . implode('-', array_map(fn ($v) => $v['code'] ?: strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $v['label']), 0, 3)), $c)), 0, 50);
            $label = implode(' · ', array_map(fn ($v) => $v['label'], $c));
            $w = null; $wu = $p->weight_unit ?? null;
            if (isset($c['WEIGHT']) && ($x = self::weightOf($c['WEIGHT']['label']))) [$w, $wu] = $x;
            elseif (isset($c['PACK']) && is_numeric($p->weight) && (float) $p->weight > 0 && ($n = self::packOf($c['PACK']['label']))) $w = round((float) $p->weight * $n, 3);
            $same = isset($kids[$sku]) ? null : $sameAs($c); if ($same) { $sku = (string) $same->SKU_VENDOR; $kids[$sku] = $same->id; $have[$sku] = $same->id; } /* its own SKU, exactly as it is */
            $cards[] = ['key' => isset($kids[$sku]) ? 'v' . $kids[$sku] : '', 'sku' => $sku, 'name' => $same ? (string) $same->product_name_vendor : trim(($p->product_name_vendor ?: $base) . ' – ' . $label), /* a hand-made child keeps its own name */ 'variant' => $label,
                'colour' => $c['COLOUR']['value'] ?? '', 'size' => $c['SIZE']['value'] ?? '', 'weight' => $w, 'weight_unit' => $w !== null ? ($wu ?: 'KG') : null,
                'exists' => isset($have[$sku]) ? (isset($kids[$sku]) ? 'child' : 'other') : null];
        }
        $other = count(array_filter($cards, fn ($c) => $c['exists'] === 'other'));
        return ['cards' => $cards, 'count' => count($cards), 'new' => count(array_filter($cards, fn ($c) => ! $c['exists'])), 'already' => count(array_filter($cards, fn ($c) => $c['exists'] === 'child')),
            'clash' => $other, 'message' => count($cards) . ' combination(s) – ' . count(array_filter($cards, fn ($c) => ! $c['exists'])) . ' new' . ($other ? " · $other SKU(s) already used by another product – change them" : '')];
    }
}
