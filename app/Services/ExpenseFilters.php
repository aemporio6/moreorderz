<?php

namespace App\Services;

use Illuminate\Support\Collection;

/**
 * The Expenses screen's own filters (owner 09-12 23:41 / 23:46): every filter and its values come from the back end,
 * worked out from the month's own expenses – category, paid from, shop, status, who entered it, amount, words.
 * Each option carries how many expenses it has; one value or several (comma list or array).
 */
class ExpenseFilters
{
    public const STATUS = ['BOOKED' => 'Booked', 'ON_BANK' => 'On the bank', 'WAITING' => 'Waiting for approval', 'REJECTED' => 'Rejected', 'CANCELLED' => 'Cancelled'];
    public const AMOUNTS = ['-10' => 'Under 10', '10-50' => '10 – 50', '50-250' => '50 – 250', '250-1000' => '250 – 1,000', '1000-' => '1,000 and more'];

    /** @return array{0: Collection, 1: array, 2: array} the rows left, the filters with their options, the filters in force */
    public static function apply(Collection $rows, array $q): array
    {
        $list = fn ($v) => array_values(array_filter(array_map('strval', is_array($v) ? $v : explode(',', (string) $v)), fn ($x) => $x !== ''));
        $f = []; foreach (['category', 'bank', 'shop', 'status', 'by', 'amount'] as $k) if ($v = $list($q[$k] ?? '')) $f[$k] = $v;
        if (($w = trim((string) ($q['q'] ?? ''))) !== '') $f['q'] = $w;
        $key = [
            'category' => fn ($x) => (string) $x->category_code,
            'bank' => fn ($x) => (string) (int) $x->fk_id_paid_from,
            'shop' => fn ($x) => (string) (int) $x->fk_id_branch,
            'status' => fn ($x) => (string) $x->status,
            'by' => fn ($x) => (string) (int) $x->created_by,
            'amount' => fn ($x) => self::band((float) $x->amount),
        ];
        $label = [
            'category' => fn ($x) => $x->category ?: $x->category_code,
            'bank' => fn ($x) => $x->bank ?: 'Not given',
            'shop' => fn ($x) => $x->shop ?: 'No shop',
            'status' => fn ($x) => self::STATUS[$x->status] ?? $x->status,
            'by' => fn ($x) => $x->by ?: 'Not known',
            'amount' => fn ($x) => self::AMOUNTS[self::band((float) $x->amount)],
        ];
        $names = ['category' => 'Category', 'bank' => 'Paid from', 'shop' => 'Shop', 'status' => 'Status', 'by' => 'Entered by', 'amount' => 'Amount'];
        $words = function ($x) use ($f) { if (! isset($f['q'])) return true; $hay = mb_strtolower(implode(' ', [$x->note, $x->category, $x->bank, $x->shop, $x->by, $x->amount])); foreach (preg_split('/\s+/', mb_strtolower($f['q'])) as $t) if ($t !== '' && ! str_contains($hay, $t)) return false; return true; };
        $pass = function ($x, ?string $skip = null) use ($f, $key, $words) { foreach ($key as $k => $fn) if ($k !== $skip && isset($f[$k]) && ! in_array($fn($x), $f[$k], true)) return false; return $words($x); };
        $filters = [];
        foreach ($key as $k => $fn) {      // each filter counts under the other filters, so its numbers always add up to what one click shows
            $opts = [];
            foreach ($rows as $x) if ($pass($x, $k)) { $v = $fn($x); $opts[$v] ??= [$v, $label[$k]($x), 0]; $opts[$v][2]++; }
            if ($k === 'amount') uksort($opts, fn ($a, $b) => array_search($a, array_keys(self::AMOUNTS)) <=> array_search($b, array_keys(self::AMOUNTS))); else uasort($opts, fn ($a, $b) => strnatcasecmp($a[1], $b[1]));
            foreach ($f[$k] ?? [] as $v) $opts[$v] ??= [$v, $v, 0];
            $filters[] = ['key' => $k, 'label' => $names[$k], 'options' => array_values($opts)];
        }
        return [$rows->filter(fn ($x) => $pass($x))->values(), $filters, $f];
    }

    public static function band(float $a): string
    {
        foreach (array_keys(self::AMOUNTS) as $b) { [$lo, $hi] = explode('-', $b); if (($lo === '' || $a >= (float) $lo) && ($hi === '' || $a < (float) $hi)) return $b; }
        return '1000-';
    }
}
