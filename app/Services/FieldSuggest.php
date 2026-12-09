<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 10-12 02:34 / 02:47: a text box that is really a choice (status, type, reason, colour, material, size, department …) becomes
 * "pick or type": it offers the values of its central list – seeded from what people already typed – and a new value typed and saved
 * joins that list by itself (into Setup, with the add-grace of AddLock). Found by itself from the field's name, the same rule as the
 * dropdown audit, so a new such box needs nothing from a developer. Variation words use the variation lists (one place for colours …).
 */
class FieldSuggest
{
    public const RX = '/\b(status|type|kind|category|unit|method|mode|channel|carrier|courier|incoterm|reason|grade|condition|priority|stage|role|department|colou?r|size|material)\b/i';
    public const NOT = '/(note|text|comment|_ref|_no$|number|code|_id$|name|symbol|column|rule|msku|url|email|phone)/i';
    public const SHARED = ['material' => 'VARIANT_MATERIAL', 'color' => 'VARIANT_COLOUR', 'colour' => 'VARIANT_COLOUR', 'size' => 'VARIANT_SIZE'];

    /** The central list of a text box, or null when it is not a choice. */
    public static function listOf(array $f): ?string
    {
        if (($f['type'] ?? '') !== 'text' || ! empty($f['secret'])) return null;
        $n = (string) ($f['field_name'] ?? ''); $l = (string) ($f['label'] ?? '');
        if (! preg_match(self::RX, $n . ' ' . $l) || preg_match(self::NOT, $n)) return null;
        foreach (self::SHARED as $w => $code) if (preg_match('/(^|_)' . $w . '$/i', $n)) return $code;
        return 'SUG_' . strtoupper(preg_replace('/[^A-Za-z0-9]+/', '_', $n));
    }

    /** What the box offers: its list, then what was typed before in that column (most used first). */
    public static function values(array $f, ?string $table): array
    {
        $code = self::listOf($f); if (! $code) return [];
        $out = DB::table('sys_field_options')->where('list_code', $code)->where('f_active', 1)->orderBy('sort')->limit(300)->pluck('label')->map(fn ($x) => (string) $x)->all();
        $col = (string) ($f['column_name'] ?? '');
        if ($col && $table && Registry::hasColumn($table, $col)) foreach (DB::table($table)->whereNotNull($col)->where($col, '<>', '')->groupBy($col)->orderByRaw('COUNT(*) DESC')->limit(200)->pluck($col) as $v) {
            $v = trim((string) $v); if ($v !== '' && mb_strlen($v) <= 60 && ! in_array(mb_strtolower($v), array_map('mb_strtolower', $out), true)) $out[] = $v; }
        return array_slice($out, 0, 300);
    }

    /** After a save: a value typed in such a box that its list does not have yet joins the list (who and when kept – AddLock). */
    public static function learn(string $formKey, array $data): void
    {
        foreach (Registry::fields($formKey) as $f) {
            $code = self::listOf($f); $v = trim((string) ($data[$f['column_name']] ?? ''));
            if (! $code || $v === '' || mb_strlen($v) > 60) continue;
            if (DB::table('sys_field_options')->where('list_code', $code)->where(fn ($w) => $w->whereRaw('LOWER(label) = ?', [mb_strtolower($v)])->orWhere('value', $v))->exists()) continue;
            if (! DB::table('sys_field_lists')->where('list_code', $code)->exists()) DB::table('sys_field_lists')->insert(['list_code' => $code, 'title' => (string) $f['label'], 'f_fixed' => 0, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('sys_field_options')->insert(['list_code' => $code, 'value' => mb_substr($v, 0, 120), 'label' => $v, 'sort' => (int) DB::table('sys_field_options')->where('list_code', $code)->max('sort') + 10, 'f_active' => 1, 'created_by' => \Illuminate\Support\Facades\Auth::id(), 'created_at' => now()]);
            try { RefCodes::fill($code); } catch (\Throwable $e) {}
        }
    }
}
