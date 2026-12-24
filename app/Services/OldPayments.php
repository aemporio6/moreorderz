<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 24-12: supplier payments that came in with the old data stand on their orders but were never booked. This books each one the way a payment made in the
 * tool is booked (paid ahead to the supplier 1300 / bank 1000, on its own day) from one bank account chosen for it. A row that cannot be right (no date, no amount,
 * a pound value that does not fit the amount) is left out and named. Nothing is booked twice; undo reverses every booking of that account made here.
 */
class OldPayments
{
    public const MEMO = 'Old payment';

    /** Every payment without a booking: ['book' => rows, 'left' => rows with the reason]. */
    public static function plan(int $ent): array
    {
        $book = []; $left = [];
        $rows = DB::table('t_src_payments as p')->leftJoin('t_src_po as o', 'o.id', '=', 'p.fk_id_po')->where('p.fk_id_ent', $ent)->where('p.f_active', 1)->where(fn ($w) => $w->whereNull('p.paid_via')->orWhere('p.paid_via', 'BANK'))->whereNull('p.fk_id_bank_line')
            ->whereNotExists(fn ($q) => $q->from('gl_journals as j')->whereColumn('j.source_id', 'p.id')->where('j.source_type', 'PAYMENT')->whereNull('j.reversed_by_id')->whereNull('j.reverses_id'))
            ->where(fn ($w) => $w->whereNull('p.status')->orWhereNotIn('p.status', ['PENDING_APPROVAL', 'CANCELLED', 'REJECTED']))->orderBy('p.payment_date')->orderBy('p.id')->get(['p.*', 'o.po_number']);
        foreach ($rows as $p) {
            $amt = round((float) $p->payment_amount, 2); $base = round((float) $p->base_amount, 2); $day = substr((string) $p->payment_date, 0, 10); $why = null; $cur = null;
            if ($amt <= 0) $why = 'no amount';
            elseif ($day === '' || $day < '2000-01-01') $why = 'no payment date';
            elseif ($day > date('Y-m-d')) $why = 'its date is in the future';
            elseif (! (int) $p->fk_id_supplier) $why = 'no supplier';
            elseif (! (int) $p->fk_id_currency) $why = 'no currency';
            else {
                $cur = Fx::code((int) $p->fk_id_currency, $ent); $should = round($amt * Fx::rate($cur, $day, $ent), 2);
                if ($base <= 0) $base = $should;
                elseif ($should > 0 && ($base / $should > 2 || $base / $should < 0.5)) $why = "its value $base does not fit $amt $cur (about $should)";
            }
            $r = ['id' => (int) $p->id, 'code' => $p->payment_code, 'po' => $p->po_number, 'supplier' => (int) $p->fk_id_supplier, 'date' => $day, 'amount' => $amt, 'currency' => $cur, 'base' => $base, 'base_was' => round((float) $p->base_amount, 2)];
            if ($why) $left[] = $r + ['why' => $why]; else $book[] = $r;
        }
        return ['book' => $book, 'left' => $left, 'total' => round(array_sum(array_column($book, 'base')), 2)];
    }

    public static function book(int $ent, string $bankName, string $label): array
    {
        return DB::transaction(function () use ($ent, $bankName, $label) {
            DB::table('t_enterprise')->where('id', $ent)->lockForUpdate()->first(['id']);      // pressed twice: the second finds nothing left
            $x = self::plan($ent); if (! $x['book']) throw new \InvalidArgumentException('Every old payment is booked already.');
            $bank = (int) DB::table('fin_bank_accounts')->where('company_id', $ent)->where('bank_name', $bankName)->where('account_label', $label)->value('id')
                ?: MoneyService::createBank($ent, ['bank_name' => $bankName, 'account_label' => $label, 'currency' => Fx::base($ent), 'opening_balance' => 0, 'opening_date' => $x['book'][0]['date']]);
            foreach ($x['book'] as $r) {
                $rate = round($r['base'] / $r['amount'], 6);
                if ($r['base_was'] <= 0) { DB::table('t_src_payments')->where('id', $r['id'])->update(['base_amount' => $r['base'], 'exchange_rate' => $rate]); Audit::log('t_src_payments', $r['id'], 'UPDATE', ['base_amount' => [$r['base_was'], $r['base']]], 'Its pound value was missing', $ent); }
                Ledger::post($ent, $r['date'], 'PAYMENT', $r['id'], [['account' => '1300', 'debit' => $r['base'], 'ref_id' => $r['supplier'], 'amount_cur' => $r['amount']], ['account' => '1000', 'credit' => $r['base'], 'ref_id' => $bank, 'amount_cur' => -$r['amount']]],
                    ['memo' => self::MEMO . ' ' . trim(($r['code'] ?: '#' . $r['id']) . ' ' . $r['po']), 'currency' => $r['currency'], 'fx_rate' => $rate]);
            }
            foreach (array_unique(array_column($x['book'], 'supplier')) as $s) BuyingService::applyAdvances($ent, $s);
            Audit::log('fin_bank_accounts', $bank, 'UPDATE', ['old supplier payments booked' => count($x['book']), 'total' => $x['total'], 'left out' => count($x['left'])], null, $ent);
            return $x + ['bank' => $bank, 'bank_balance' => Ledger::balance($ent, '1000', null, $bank)];
        });
    }

    /** Take every booking made here back out of the books (same day, reversed); the account is switched off when nothing else is on it. */
    public static function undo(int $ent, string $bankName, string $label): array
    {
        return DB::transaction(function () use ($ent, $bankName, $label) {
            $bank = (int) DB::table('fin_bank_accounts')->where('company_id', $ent)->where('bank_name', $bankName)->where('account_label', $label)->lockForUpdate()->value('id') ?: throw new \InvalidArgumentException('That account is not there.');
            $js = DB::table('gl_journals as j')->join('gl_lines as l', 'l.journal_id', '=', 'j.id')->join('gl_accounts as a', 'a.id', '=', 'l.account_id')->where('j.fk_id_ent', $ent)->where('j.source_type', 'PAYMENT')->where('j.memo', 'like', self::MEMO . ' %')
                ->whereNull('j.reversed_by_id')->whereNull('j.reverses_id')->where('a.code', '1000')->where('l.ref_id', $bank)->whereNotIn('j.source_id', DB::table('t_src_payments')->whereNotNull('fk_id_bank_line')->select('id'))->get(['j.id', 'j.journal_date']);
            foreach ($js as $j) Ledger::reverse((int) $j->id, substr((string) $j->journal_date, 0, 10));
            $left = Ledger::balance($ent, '1000', null, $bank); if ($left == 0.0 && ! DB::table('fin_bank_transactions')->where('bank_account_id', $bank)->exists()) DB::table('fin_bank_accounts')->where('id', $bank)->update(['is_active' => 0]);
            Audit::log('fin_bank_accounts', $bank, 'UPDATE', ['old supplier payments taken back' => $js->count()], null, $ent);
            return ['back' => $js->count(), 'bank_balance' => $left];
        });
    }
}
