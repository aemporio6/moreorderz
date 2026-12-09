<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Phase 14.5 (owner 09-12 20:01: "galat ho raha ho to khud suggest kare, ungli pakad ke le jaye, click kare to wahin chali jaye").
 * While a form is filled, the back end looks at what is typed and says, on that box, what looks wrong – with the fix as one click.
 * Nothing is changed by itself; every hint is a suggestion. Rules live here, in one place, for every form that has these boxes.
 * A hint: [field, text, level (warn / info), fix: [field => value] | null, fix_label].
 */
class FormHints
{
    public static function check(string $formKey, array $v, ?int $id = null): array
    {
        $out = []; $has = fn ($k) => isset($v[$k]) && $v[$k] !== '' && $v[$k] !== null; $num = fn ($k) => $has($k) && is_numeric(str_replace(',', '.', (string) $v[$k])) ? (float) str_replace(',', '.', (string) $v[$k]) : null;
        $add = function (string $f, string $text, ?array $fix = null, string $label = 'Use this', string $level = 'warn') use (&$out) { $out[] = ['field' => $f, 'text' => $text, 'fix' => $fix, 'fix_label' => $label, 'level' => $level]; };

        // weight and its unit
        if (($w = $num('weight')) !== null) {
            $u = strtoupper((string) ($v['weight_unit'] ?? ''));
            if (array_key_exists('weight_unit', $v) && $u === '') $add('weight_unit', 'The weight has no unit.', ['weight_unit' => 'KG'], 'Kilograms (kg)');
            elseif ($u === 'KG' && $w >= 50) $add('weight', "$w kg is very heavy for one item – did you mean $w g?", ['weight_unit' => 'G'], "Make it $w g");
            elseif ($u === 'G' && $w > 0 && $w < 1) $add('weight', "$w g is very light – did you mean $w kg?", ['weight_unit' => 'KG'], "Make it $w kg");
            elseif ($u === 'LB' && $w >= 100) $add('weight', "$w lb is very heavy – did you mean $w oz?", ['weight_unit' => 'OZ'], "Make it $w oz");
        }
        // size and its unit
        $dims = array_filter(['dim_l' => $num('dim_l'), 'dim_w' => $num('dim_w'), 'dim_h' => $num('dim_h')], fn ($x) => $x !== null);
        if ($dims) {
            $u = strtoupper((string) ($v['dim_unit'] ?? ''));
            if (array_key_exists('dim_unit', $v) && $u === '') $add('dim_unit', 'The size has no unit.', ['dim_unit' => 'CM'], 'Centimetres (cm)');
            elseif ($u === 'MM' && max($dims) < 5) $add('dim_l', 'Under 5 mm on every side is very small – did you mean centimetres?', ['dim_unit' => 'CM'], 'Make it cm');
            elseif ($u === 'CM' && max($dims) > 300) $add('dim_l', 'Over 3 metres on a side – did you mean millimetres?', ['dim_unit' => 'MM'], 'Make it mm');
            elseif ($u === 'M' && max($dims) > 10) $add('dim_l', 'Over 10 metres – did you mean centimetres?', ['dim_unit' => 'CM'], 'Make it cm');
            if (count($dims) < 3 && count($dims) > 0) $add(array_key_first(array_diff_key(['dim_l' => 1, 'dim_w' => 1, 'dim_h' => 1], $dims)), 'Length, width and height go together – one of them is empty.', null, '', 'info');
        }
        // SKU: capitals, no spaces; already used
        foreach (['sku_vendor', 'sku'] as $sf) if ($has($sf)) {
            $s = (string) $v[$sf]; $clean = strtoupper(preg_replace('/\s+/', '-', trim($s)));
            if ($clean !== $s) $add($sf, 'A SKU is kept in capitals without spaces.', [$sf => $clean], "Make it $clean", 'info');
            if (in_array($formKey, ['product', 't_product_vendor'], true) && ($o = DB::table('t_product_vendors')->where('fk_id_ent', Context::ent())->where('SKU_VENDOR', $clean)->when($id, fn ($q) => $q->where('id', '<>', $id))->first(['id', 'product_name_vendor'])))
                $add($sf, "$clean is already used by \"" . $o->product_name_vendor . '"', [$sf => self::nextSku($clean)], 'Use ' . self::nextSku($clean));
        }
        // a product name typed all in capitals
        foreach (['product_name_vendor', 'product_name'] as $nf) if ($has($nf)) { $n = (string) $v[$nf]; if (mb_strlen($n) > 8 && $n === mb_strtoupper($n) && preg_match('/[A-Z]{4}/', $n)) $add($nf, 'Written all in capitals – marketplaces show names in normal case.', [$nf => mb_convert_case(mb_strtolower($n), MB_CASE_TITLE)], 'Normal case', 'info'); }
        // selling under cost
        $cost = $num('cost') ?? $num('landing_price') ?? $num('expected_unit_cost'); $price = $num('price') ?? $num('sale_price');
        if ($cost !== null && $price !== null && $price > 0 && $price < $cost) $add(isset($v['price']) ? 'price' : 'sale_price', "The sale price is under the cost ($cost) – every sale loses money.", null, '', 'warn');
        if ($cost !== null && $cost > 0 && ($price === null || $price == 0) && (array_key_exists('price', $v) || array_key_exists('sale_price', $v))) { $sug = round($cost * (float) Settings::get('PRICE_SUGGEST_MARKUP', Context::ent(), 2.5), 2) - 0.01; $add(isset($v['price']) ? 'price' : 'sale_price', 'No sale price yet – a usual starting price is cost × 2.5.', [isset($v['price']) ? 'price' : 'sale_price' => number_format(max(0.99, $sug), 2, '.', '')], 'Use ' . number_format(max(0.99, $sug), 2)); }
        // EAN / barcode check digit
        foreach (['ean', 'upc', 'barcode'] as $bf) if ($has($bf)) { $b = preg_replace('/\D/', '', (string) $v[$bf]); if (in_array(strlen($b), [8, 12, 13, 14], true) && ! self::gtinOk($b)) $add($bf, 'The last digit of this barcode does not check out – a typing mistake?', null, '', 'warn'); elseif (! in_array(strlen($b), [8, 12, 13, 14], true)) $add($bf, 'A barcode has 8, 12, 13 or 14 digits.', null, '', 'warn'); }
        return $out;
    }

    public static function nextSku(string $sku): string
    {
        $n = 2; while (DB::table('t_product_vendors')->where('fk_id_ent', Context::ent())->where('SKU_VENDOR', "$sku-$n")->exists() && $n < 999) $n++; return "$sku-$n";
    }

    public static function gtinOk(string $d): bool
    {
        $sum = 0; $digits = array_map('intval', str_split($d)); $check = array_pop($digits);
        foreach (array_reverse($digits) as $i => $x) $sum += $x * ($i % 2 === 0 ? 3 : 1);
        return (10 - $sum % 10) % 10 === $check;
    }
}
