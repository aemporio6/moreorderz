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
        if ($id && ($why = self::buying($table, $data, $old, $id))) return $why;
        if (! $id && $table === 't_src_grn' && strtoupper((string) ($data['posting_status'] ?? '')) === 'POSTED') return ['posting_status' => 'A receipt is posted with the "Post" button – then the stock and the books follow.'];
        return [];
    }

    private static function booked(string $source, int $id): bool { return DB::table('gl_journals')->where('source_type', $source)->where('source_id', $id)->whereNull('reverses_id')->whereNull('reversed_by_id')->exists(); }
    /** A receipt whose units are in the stock (or that was posted by the tool). */
    private static function posted(int $grn): bool { return DB::table('t_src_grn')->where('id', $grn)->where('posting_status', 'POSTED')->exists() && (DB::table('fin_lots')->where('source', 'GRN')->where('source_id', $grn)->exists() || DB::table('t_src_grn')->where('id', $grn)->whereNotNull('approved_at')->exists()); }

    private const PAY = ['payment_amount', 'base_amount', 'exchange_rate', 'fk_id_currency', 'payment_date', 'fk_id_supplier', 'f_active', 'status'];
    private const GRN = ['posting_status', 'status', 'f_active', 'fk_id_shipment', 'fk_id_cycle', 'expected_units', 'units_received', 'damaged_units', 'missing_units', 'shortage_qty', 'claim_status'];
    private const GRN_LINE = ['fk_id_grn', 'fk_id_product', 'fk_id_po_line', 'expected_qty', 'accepted_qty', 'received_qty', 'damaged_qty', 'missing_qty', 'f_active'];

    /** audit 24-12: orders, shipments, receipts and payments that are already in the stock or in the books. */
    private static function buying(string $t, array $data, array $old, int $id): array
    {
        if ($t === 't_src_payments' && ! empty($old['fk_id_bank_line']) && ($c = self::changed($data, $old, self::PAY))) return [$c[0] => 'This payment is matched to a bank line. Undo the match on Money › Bank first.'];
        if ($t === 't_src_grn') {
            if (self::posted($id) && ($c = self::changed($data, $old, self::GRN))) return [$c[0] => 'This receipt is posted: its units are in the stock. Correct units with "Adjust stock", missing or damaged goods with the claim.'];
            if (strtoupper((string) ($data['posting_status'] ?? '')) === 'POSTED' && strtoupper((string) ($old['posting_status'] ?? '')) !== 'POSTED') return ['posting_status' => 'A receipt is posted with the "Post" button – then the stock and the books follow.'];
        }
        if ($t === 't_src_grn_lines' && self::posted((int) ($old['fk_id_grn'] ?? 0)) && ($c = self::changed($data, $old, self::GRN_LINE))) return [$c[0] => 'This receipt is posted: its units are in the stock. Correct units with "Adjust stock", missing or damaged goods with the claim.'];
        if ($t === 't_src_shipment_po_link' && DB::table('t_src_grn')->where('fk_id_shipment', (int) ($old['fk_id_shipment'] ?? 0))->where('f_active', 1)->exists() && ($c = self::changed($data, $old, ['fk_id_shipment', 'fk_id_po', 'fk_id_po_line', 'fk_id_product', 'actual_qty', 'f_active']))) return [$c[0] => 'This shipment is already received (GRN): what was on it cannot change.'];
        if ($t === 't_src_shipments' && ($c = self::changed($data, $old, ['f_active', 'fk_id_po', 'fk_id_supplier'])) && DB::table('t_src_grn')->where('fk_id_shipment', $id)->where('f_active', 1)->exists()) return [$c[0] => 'This shipment is already received (GRN): its order and supplier stay, and it cannot be switched off.'];
        if ($t === 't_src_payment_terms' && self::changed($data, $old, ['f_active']) && DB::table('t_src_payments')->where('fk_id_term', $id)->where('f_active', 1)->exists()) return ['f_active' => 'A payment stands on this stage, so it cannot be switched off.'];
        if ($t === 't_src_po' && ($c = self::changed($data, $old, ['f_active', 'fk_id_supplier', 'fk_id_currency'])) && ($w = self::poUsed($id))) return [$c[0] => "This order already has $w, so its supplier and currency stay and it cannot be switched off."];
        if ($t === 't_src_po_lines') {
            $in = (float) DB::table('t_src_grn_lines as l')->join('t_src_grn as g', 'g.id', '=', 'l.fk_id_grn')->where('l.fk_id_po_line', $id)->where('g.f_active', 1)->sum('l.received_qty'); if ($in <= 0) return [];
            if ($c = self::changed($data, $old, ['f_active', 'fk_id_product', 'fk_id_po', 'line_type'])) return [$c[0] => 'Goods of this line are already received, so its product stays and it cannot be switched off.'];
            foreach (['qty_ordered', 'qty_confirmed'] as $k) if (self::changed($data, $old, [$k]) && (float) $data[$k] < min($in, (float) ($old[$k] ?? 0)) - 0.0001) return [$k => "$in unit(s) of this line are already received – the quantity cannot be less."];
        }
        return [];
    }

    private static function poUsed(int $po): ?string
    {
        foreach (DB::table('t_src_payments')->where('fk_id_po', $po)->where('f_active', 1)->pluck('id') as $p) if (self::booked('PAYMENT', (int) $p)) return 'a payment in the books';
        foreach (DB::table('t_src_grn as g')->join('t_src_shipments as s', 's.id', '=', 'g.fk_id_shipment')->where('s.fk_id_po', $po)->where('g.f_active', 1)->pluck('g.id') as $g) if (self::posted((int) $g)) return 'received goods in the stock';
        return null;
    }

    /** A booked supplier payment changed on its form: the old entry is taken back and the right one is written (same day, same bank). */
    private static function payment(int $id, bool $worth): void
    {
        $j = DB::table('gl_journals')->where('source_type', 'PAYMENT')->where('source_id', $id)->whereNull('reverses_id')->whereNull('reversed_by_id')->orderByDesc('id')->first(['id', 'memo']); if (! $j) return;      // not in the books: nothing to follow
        $p = DB::table('t_src_payments')->where('id', $id)->first(); $ent = (int) $p->fk_id_ent;
        $bank = (int) DB::table('gl_lines as l')->join('gl_accounts as a', 'a.id', '=', 'l.account_id')->where('l.journal_id', $j->id)->where('a.code', '1000')->value('l.ref_id'); if (! $bank) return;
        $cur = Fx::code((int) $p->fk_id_currency ?: null, $ent); $amt = round((float) $p->payment_amount, 2);
        if ($worth) { $rate = (float) $p->exchange_rate > 0 ? (float) $p->exchange_rate : Fx::rate($cur, (string) $p->payment_date, $ent); if ($cur === Fx::base($ent)) $rate = 1.0; $p->base_amount = round($amt * $rate, 2); DB::table('t_src_payments')->where('id', $id)->update(['base_amount' => $p->base_amount, 'exchange_rate' => $rate]); }
        self::takeBack('PAYMENT', $id, 'Supplier payment corrected'); $base = round((float) $p->base_amount, 2);
        if (! (int) $p->f_active || in_array(strtoupper((string) $p->status), ['CANCELLED', 'REJECTED'], true) || $base <= 0 || $amt <= 0) return;
        if (! $p->payment_date) throw new \RuntimeException('This payment is in the books – it needs its date.');
        Ledger::post($ent, (string) $p->payment_date, 'PAYMENT', $id, [['account' => '1300', 'debit' => $base, 'ref_id' => (int) $p->fk_id_supplier, 'amount_cur' => $amt], ['account' => '1000', 'credit' => $base, 'ref_id' => $bank, 'amount_cur' => -$amt]], ['memo' => $j->memo, 'currency' => $cur, 'fx_rate' => round($base / $amt, 6)]);
        BuyingService::applyAdvances($ent, (int) $p->fk_id_supplier);
    }

    /** After the save, in the same transaction: the books follow. */
    public static function after(string $table, int $id, array $data, array $old, bool $created): void
    {
        try {
            if ($table === 'fin_expenses' && ($created || self::changed($data, $old, self::EXPENSE))) self::expense($id, $created || (bool) self::changed($data, $old, ['amount', 'fk_id_currency', 'd_expense']));
            if ($table === 't_src_payments' && ! $created && self::changed($data, $old, self::PAY)) self::payment($id, (bool) self::changed($data, $old, ['payment_amount', 'exchange_rate', 'fk_id_currency', 'payment_date']) && ! self::changed($data, $old, ['base_amount']));
            if ($table === 't_src_po_lines' && ! $created && self::changed($data, $old, ['unit_price'])) PriceAfterReceipt::apply($id, (float) ($old['unit_price'] ?? 0));      // owner 24-12 17:05: received already – the debt and the cost follow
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
