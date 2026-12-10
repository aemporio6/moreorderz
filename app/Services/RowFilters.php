<?php

namespace App\Services;

use Illuminate\Support\Collection;

/**
 * One filter engine for every hand-built screen (owner 09-12 23:41 / 23:46 – "har screen, har module, seedha markaz se").
 * A screen gives its rows and says which fields filter; the engine gives back the rows left and every filter with its values
 * and counts. A filter counts under the OTHER filters, so its numbers always match what one click shows. One value or several
 * (comma list or array); words: every word, any order. Amount bands are the same everywhere.
 */
class RowFilters
{
    public const AMOUNTS = ['0-10' => 'Under 10', '10-50' => '10 – 50', '50-250' => '50 – 250', '250-1000' => '250 – 1,000', '1000-' => '1,000 and more'];

    /**
     * @param array<string, array{0: string, 1: callable, 2?: callable, 3?: string}> $spec key => [label, value of a row, label of a row, 'amount'|'month'|'value' (keep the values' own order)|null]
     * @param string[] $words the row fields the search box reads
     * @return array{0: Collection, 1: array, 2: array}
     */
    public static function apply(Collection $rows, array $q, array $spec, array $words = []): array
    {
        $spec = self::withMarketplace($spec);
        $list = fn ($v) => array_values(array_filter(array_map('strval', is_array($v) ? $v : explode(',', (string) $v)), fn ($x) => $x !== ''));
        $val = []; foreach ($spec as $k => $s) $val[$k] = match ($s[3] ?? null) { 'amount' => fn ($x) => self::band((float) $s[1]($x)), 'month' => fn ($x) => substr((string) $s[1]($x), 0, 7), default => fn ($x) => (string) $s[1]($x) };
        $lab = []; foreach ($spec as $k => $s) $lab[$k] = match ($s[3] ?? null) { 'amount' => fn ($x) => self::AMOUNTS[self::band((float) $s[1]($x))], 'month' => fn ($x) => ($m = substr((string) $s[1]($x), 0, 7)) ? date('M Y', strtotime($m . '-01')) : 'No date', default => $s[2] ?? fn ($x) => (string) $s[1]($x) };
        $f = []; foreach (array_keys($spec) as $k) if ($v = $list($q[$k] ?? '')) $f[$k] = $v;
        if (($w = trim((string) ($q['q'] ?? ''))) !== '') $f['q'] = $w;
        $hit = function ($x) use ($f, $words) { if (! isset($f['q']) || ! $words) return true; $hay = mb_strtolower(implode(' ', array_map(fn ($c) => (string) ($x->$c ?? ''), $words))); foreach (preg_split('/\s+/', mb_strtolower($f['q'])) as $t) if ($t !== '' && ! str_contains($hay, $t)) return false; return true; };
        $pass = function ($x, ?string $skip = null) use ($f, $val, $hit) { foreach ($val as $k => $fn) if ($k !== $skip && isset($f[$k]) && ! in_array($fn($x), $f[$k], true)) return false; return $hit($x); };
        $filters = [];
        foreach ($spec as $k => $s) {
            $o = [];
            foreach ($rows as $x) if ($pass($x, $k)) { $v = $val[$k]($x); $o['k' . $v] ??= [$v, (string) ($lab[$k]($x) ?: '–'), 0]; $o['k' . $v][2]++; }
            foreach ($f[$k] ?? [] as $v) $o['k' . $v] ??= [$v, $v, 0];
            $o = array_values($o);
            match ($s[3] ?? null) { 'amount' => usort($o, fn ($a, $b) => array_search($a[0], array_map('strval', array_keys(self::AMOUNTS))) <=> array_search($b[0], array_map('strval', array_keys(self::AMOUNTS)))), 'month' => usort($o, fn ($a, $b) => strcmp($b[0], $a[0])), 'value' => usort($o, fn ($a, $b) => strnatcmp($a[0], $b[0])), default => usort($o, fn ($a, $b) => strnatcasecmp($a[1], $b[1])) };
            if (count($o) || isset($f[$k])) $filters[] = ['key' => $k, 'label' => $s[0], 'options' => $o];
        }
        return [$rows->filter(fn ($x) => $pass($x))->values(), $filters, $f];
    }

    /** 13.4 (owner: "a marketplace filter everywhere"): a screen that filters by shop but not by marketplace gets Marketplace beside Shop by itself –
     *  worked out from the shop (its id or its name). Nothing to write per screen. */
    private static ?array $mpOf = null;
    public static function withMarketplace(array $spec): array
    {
        $shopKey = null; foreach ($spec as $k => $s) { $l = strtolower((string) $s[0]); if (str_contains($l, 'marketplace') || str_contains((string) $k, 'market') || $k === 'mp') return $spec; if ($shopKey === null && ($l === 'shop' || $l === 'shops' || in_array($k, ['shop', 'shop_in', 'branch'], true))) $shopKey = $k; }
        if ($shopKey === null) return $spec;
        if (self::$mpOf === null) { self::$mpOf = ['id' => [], 'name' => []]; try { foreach (\Illuminate\Support\Facades\DB::table('t_branches as b')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->get(['b.id', 'b.shop_name', 'b.shop_no', \Illuminate\Support\Facades\DB::raw("COALESCE(NULLIF(m.marketplace_short, ''), m.marketplace_descr, '') as mp")]) as $b) { $mp = trim((string) $b->mp) ?: 'No marketplace'; self::$mpOf['id'][(int) $b->id] = $mp; foreach ([$b->shop_name, $b->shop_no, trim($b->shop_no . ' ' . $b->shop_name)] as $n) if (trim((string) $n) !== '') self::$mpOf['name'][mb_strtolower(trim((string) $n))] = $mp; } } catch (\Throwable $e) { } }
        $get = $spec[$shopKey][1]; $map = self::$mpOf;
        $mp = function ($x) use ($get, $map) { $v = $get($x); if (is_int($v) || ctype_digit((string) $v)) return $map['id'][(int) $v] ?? ''; return $map['name'][mb_strtolower(trim((string) $v))] ?? ''; };
        $out = []; foreach ($spec as $k => $s) { $out[$k] = $s; if ($k === $shopKey) $out['marketplace'] = ['Marketplace', $mp, fn ($x) => $mp($x) ?: 'Not known']; }
        return $out;
    }

    /** For tests: forget the shop → marketplace map. */
    public static function reset(): void { self::$mpOf = null; }

    public static function band(float $a): string
    {
        $a = abs($a);
        foreach (array_keys(self::AMOUNTS) as $b) { [$lo, $hi] = explode('-', (string) $b); if ($a >= (float) $lo && ($hi === '' || $a < (float) $hi)) return (string) $b; }
        return '1000-';
    }
}
