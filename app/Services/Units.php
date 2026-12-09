<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14.3 (owner 09-12 20:01) – units from the centre: a weight is typed with its unit (g / kg / lb / oz), a size as L × W × H with its unit
 * (mm / cm / m / in). The lists live in the back end (WEIGHT_UNIT, LENGTH_UNIT); every row also keeps grams and millimetres so reports add up right.
 */
class Units
{
    public const TO_G = ['G' => 1, 'KG' => 1000, 'LB' => 453.59237, 'OZ' => 28.349523125];
    public const TO_MM = ['MM' => 1, 'CM' => 10, 'M' => 1000, 'IN' => 25.4];

    public static function grams($v, ?string $unit): ?float
    {
        if ($v === null || $v === '' || ! is_numeric(str_replace(',', '.', (string) $v))) return null;
        $f = self::TO_G[strtoupper((string) $unit)] ?? null; return $f === null ? null : round((float) str_replace(',', '.', (string) $v) * $f, 2);
    }

    public static function mm($v, ?string $unit): ?float
    {
        if ($v === null || $v === '' || ! is_numeric(str_replace(',', '.', (string) $v))) return null;
        $f = self::TO_MM[strtoupper((string) $unit)] ?? null; return $f === null ? null : round((float) str_replace(',', '.', (string) $v) * $f, 1);
    }

    /** Before a product is saved: grams, millimetres and the old "Dimensions" text are worked out from what was typed. */
    public static function beforeSave(string $table, array $data, ?array $old): array
    {
        if ($table !== 't_product_vendors' || ! Schema::hasColumn($table, 'weight_g')) return $data;
        $get = fn ($k) => array_key_exists($k, $data) ? $data[$k] : ($old[$k] ?? null);
        if (array_key_exists('weight', $data) || array_key_exists('weight_unit', $data)) $data['weight_g'] = self::grams($get('weight'), $get('weight_unit') ?: null);
        if (array_intersect(['dim_l', 'dim_w', 'dim_h', 'dim_unit'], array_keys($data))) {
            $u = $get('dim_unit') ?: null;
            foreach (['l', 'w', 'h'] as $k) $data["item_{$k}_mm"] = self::mm($get("dim_$k"), $u);      // the size in mm the packing and carrier rules already read
            $n = fn ($x) => rtrim(rtrim(number_format((float) $x, 2, '.', ''), '0'), '.');
            if ($get('dim_l') !== null && $get('dim_l') !== '' && $u) $data['dimensions'] = mb_substr($n($get('dim_l')) . '×' . $n($get('dim_w')) . '×' . $n($get('dim_h')) . strtolower($u), 0, 15);
        }
        return $data;
    }
}
