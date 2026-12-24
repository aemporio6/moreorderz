<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Audit 24-12: a figure that is in the books or in the stock is never changed on the plain form behind their back.
 *  - stock movements, lots, partner ledger, withdrawals, matched bank lines: their own screen does it (it writes the books / the lots too) – the plain form says which one;
 *  - an expense and the opening balance of a bank account may be typed or corrected on the form: the books follow by themselves (the old booking is reversed, the right one written).
 */
class BookedRecords
{
    private const OWN_SCREEN = [
        't_stock_movements' => [['qty_change', 'fk_id_product', 'fk_id_location', 'fk_id_lot', 'movement_type'], 'Stock changes with "Adjust stock" or "Move stock" (Inventory › Stock ledger) – then the lots and the books follow. A line of the ledger is never changed.'],
        'fin_lots' => [['qty', 'qty_left', 'unit_cost_gbp', 'fk_id_product', 'company_id'], 'The quantity and the cost of a lot change on Stock › Lots (Change cost / Void) or with "Adjust stock" – then the books follow.'],
        'fin_investor_ledger' => [['amount', 'type', 'investor_id', 'entry_date', 'company_id'], 'A partner\'s account is written on Partners (Capital in, Withdrawal, Adjust) – then the books follow. A written line is never changed: add an adjustment.'],
        'fin_withdrawals' => [['amount', 'currency', 'investor_id', 'status', 'fk_id_pay_to_bank'], 'A withdrawal is asked for on Partners › the partner › Withdrawal – there his balance is checked and the payment is booked.'],
    ];
    private const BANK_LINE = ['amount', 'amount_gbp', 'currency', 'txn_date', 'bank_account_id'];
    private const EXPENSE = ['amount', 'amount_gbp', 'exchange_rate', 'fk_id_currency', 'd_expense', 'category_code', 'fk_id_branch', 'fk_id_payee', 'fk_id_paid_from', 'vat_amount', 'f_active'];

    private static function changed(array $data, array $old, array $cols): array
    {
        return array_values(array_filter($cols, function ($c) use ($data, $old) { if (! array_key_exists($c, $data)) return false; $a = $data[$c]; $b = $old[$c] ?? null;
            return is_numeric($a) && is_numeric($b) ? abs((float) $a - (float) $b) > 0.00001 : (string) ($a ?? '') !== (string) ($b ?? '') && ! (in_array($a, [null, '', 0, '0'], true) && in_array($b, [null, '', 0, '0'], true)); }));
    }

    /** Before the save: field => why not. */
    public static function check(string $table, array $data, array $old, ?int $id): array
    {
        if (isset(self::OWN_SCREEN[$table])) { [$cols, $why] = self::OWN_SCREEN[$table]; if (! $id) return ['_form' => $why]; return ($c = self::changed($data, $old, $cols)) ? [$c[0] => $why] : []; }
        if ($table === 'fin_bank_transactions' && $id) {
            if ($c = self::changed($data, $old, ['match_status', 'matched_to_type', 'matched_to_id'])) return [$c[0] => 'What a bank line is matched to is said or undone on Money › Bank – then the books follow.'];
            if (($old['match_status'] ?? '') !== 'UNMATCHED' && ($c = self::changed($data, $old, self::BANK_LINE))) return [$c[0] => 'This bank line is in the books already. Undo its match on Money › Bank first.'];
        }
        if ($table === 'fin_expenses' && $id && ! empty($old['fk_id_bank_line']) && ($c = self::changed($data, $old, self::EXPENSE))) return [$c[0] => 'This expense is matched to a bank line. Undo the match on Money › Bank first.'];
        return [];
    }

    /** After the save, in the same transaction: the books follow. */
    public static function after(string $table, int $id, array $data, array $old, bool $created): void
    {
        try {
            if ($table === 'fin_expenses' && ($created || self::changed($data, $old, self::EXPENSE))) self::expense($id, $created || (bool) self::changed($data, $old, ['amount', 'fk_id_currency', 'd_expense']));
            if ($table === 'fin_bank_accounts' && ($created || self::changed($data, $old, ['opening_balance', 'opening_date', 'currency']))) self::opening($id);
        } catch (\RuntimeException $e) { throw new \InvalidArgumentException($e->getMessage()); }      // a locked month or a missing rate: said plainly, nothing is saved
    }

    private static function takeBack(string $source, int $id, string $why): void
    {
        foreach (DB::table('gl_journals')->where('source_type', $source)->where('source_id', $id)->whereNull('reverses_id')->whereNull('reversed_by_id')->get(['id', 'fk_id_ent', 'journal_date', 'period']) as $j)
            Ledger::reverse((int) $j->id, Ledger::periodLocked((int) $j->fk_id_ent, (string) $j->period) ? null : (string) $j->journal_date, $why);
    }

    private static function expense(int $id, bool $rate): void
    {
        $e = DB::table('fin_expenses')->where('id', $id)->first(); $ent = (int) $e->fk_id_ent; if ($e->source === 'BANK' || $e->fk_id_bank_line) return;
        if ($rate || $e->amount_gbp === null) { $cur = Fx::code($e->fk_id_currency ? (int) $e->fk_id_currency : null, $ent); $r = Fx::rate($cur, (string) $e->d_expense, $ent); DB::table('fin_expenses')->where('id', $id)->update(['exchange_rate' => $r, 'amount_gbp' => round((float) $e->amount * $r, 2)]); }
        self::takeBack('EXPENSE', $id, 'Expense corrected');
        if ((int) $e->f_active && $e->fk_id_paid_from && (float) $e->amount > 0) MoneyService::postExpense($id);      // no bank account given = a cost without a payment yet: it counts in the profit, the books take it with its bank line
    }

    private static function opening(int $id): void
    {
        $b = DB::table('fin_bank_accounts')->where('id', $id)->first(); self::takeBack('OPENING_BANK', $id, 'Opening balance corrected'); MoneyService::postOpening($b);
    }
}
