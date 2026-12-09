<?php

namespace App\Services;

use Illuminate\Support\Collection;

/** The Expenses screen's own filters (owner 09-12 23:41 / 23:46) – on the one filter engine (RowFilters). */
class ExpenseFilters
{
    public const STATUS = ['BOOKED' => 'Booked', 'ON_BANK' => 'On the bank', 'WAITING' => 'Waiting for approval', 'REJECTED' => 'Rejected', 'CANCELLED' => 'Cancelled'];

    public static function apply(Collection $rows, array $q): array
    {
        return RowFilters::apply($rows, $q, [
            'category' => ['Category', fn ($x) => $x->category_code, fn ($x) => $x->category ?: $x->category_code],
            'bank' => ['Paid from', fn ($x) => (int) $x->fk_id_paid_from, fn ($x) => $x->bank ?: 'Not given'],
            'shop' => ['Shop', fn ($x) => (int) $x->fk_id_branch, fn ($x) => $x->shop ?: 'No shop'],
            'status' => ['Status', fn ($x) => $x->status, fn ($x) => self::STATUS[$x->status] ?? $x->status],
            'by' => ['Entered by', fn ($x) => (int) $x->created_by, fn ($x) => $x->by ?: 'Not known'],
            'amount' => ['Amount', fn ($x) => $x->amount, null, 'amount'],
        ], ['note', 'category', 'bank', 'shop', 'by', 'amount']);
    }
}
