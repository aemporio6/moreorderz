<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * R-B_SOURCING-30 one place that works out a term from its payments: paid = Σ the active, booked payments of the term in PO currency
 * (same currency → the amount; another currency → amount × payment rate ÷ PO rate, 2 dp); remaining = planned − paid; completion % = round(paid ÷ planned × 100, 2)
 * (0 when planned = 0); status DUE (pending) / PART_PAID (paid > 0 and remaining > SRC_MONEY_TOL) / PAID (planned > 0 and remaining ≤ SRC_MONEY_TOL).
 * Run after every payment save, change, move to another term (both terms), reversal or delete.
 */
class PaymentTerms
{
    public const COUNTED = ['PAID'];      // PENDING_APPROVAL and CANCELLED payments are not counted

    /** A payment's amount in the PO's currency. */
    public static function inPoCurrency(object $pay, object $po, int $ent): float
    {
        $amt = (float) $pay->payment_amount;
        if (! $pay->fk_id_currency || (int) $pay->fk_id_currency === (int) $po->fk_id_currency) return round($amt, 2);
        $poCur = Fx::code($po->fk_id_currency, $ent); $date = (string) ($pay->payment_date ?: date('Y-m-d'));
        $payRate = (float) $pay->exchange_rate ?: Fx::rate(Fx::code($pay->fk_id_currency, $ent), $date, $ent); $poRate = Fx::rate($poCur, $date, $ent);
        return $poRate > 0 ? round($amt * $payRate / $poRate, 2) : round($amt, 2);
    }

    public static function sync(?int $termId): ?array
    {
        if (! $termId) return null;
        $t = DB::table('t_src_payment_terms')->where('id', $termId)->first(); if (! $t) return null;
        $ent = (int) $t->fk_id_ent; $po = DB::table('t_src_po')->where('id', $t->fk_id_po)->first(); $tol = (float) Settings::get('SRC_MONEY_TOL', $ent, 0.009);
        $paid = 0.0;
        foreach (DB::table('t_src_payments')->where('fk_id_term', $termId)->where('f_active', 1)->whereIn('status', self::COUNTED)->get() as $p) $paid += $po ? self::inPoCurrency($p, $po, $ent) : (float) $p->payment_amount;
        $paid = round($paid, 2); $planned = round((float) $t->planned_amount, 2); $rem = round($planned - $paid, 2);
        $status = $planned > 0 && $rem <= $tol ? 'PAID' : ($paid > 0 ? 'PART_PAID' : 'DUE');
        if (! empty($t->waived_at) && $status !== 'PAID') { $status = 'WAIVED'; $rem = 0.0; }      /* the Owner said the rest is not owed – nothing is asked any more */
        $row = ['paid_amount' => $paid, 'remaining_amount' => max(0, $rem), 'completion_pct' => $planned > 0 ? round($paid / $planned * 100, 2) : 0.0, 'status' => $status];
        DB::table('t_src_payment_terms')->where('id', $termId)->update($row);
        if ($status === 'PAID' || $status === 'WAIVED') TaskEngine::close('SRC_PAY_DUE', CycleAlerts::key('SRC_PAY_DUE', $termId), 'Term paid');
        return $row;
    }

    /** Owner 10-12 13:03: "Not owed any more" – what is left of a term is let go with a reason. Planned and paid stay as they were; only the Owner; undone with owedAgain(). */
    public static function waive(int $termId, string $reason, ?object $u): array
    {
        if (($u->role_code ?? null) !== 'OWNER') throw new \InvalidArgumentException('Only the Owner says a balance is not owed any more.');
        $reason = trim($reason); if (mb_strlen($reason) < 3) throw new \InvalidArgumentException('Give the reason – why is it not owed?');
        $t = DB::table('t_src_payment_terms')->where('id', $termId)->where('fk_id_ent', (int) Context::ent())->first() ?? throw new \InvalidArgumentException('Payment term not found.');
        if ($t->waived_at) throw new \InvalidArgumentException('It is already marked as not owed.');
        self::sync($termId); $t = DB::table('t_src_payment_terms')->where('id', $termId)->first();
        $left = round((float) $t->planned_amount - (float) $t->paid_amount, 2); if ($left <= 0.009) throw new \InvalidArgumentException('Nothing is left on this term.');
        DB::table('t_src_payment_terms')->where('id', $termId)->update(['waived_amount' => $left, 'waived_at' => now(), 'waived_by' => (int) $u->id, 'waive_reason' => mb_substr($reason, 0, 255)]);
        self::sync($termId);
        Audit::log('t_src_payment_terms', $termId, 'UPDATE', ['not_owed' => $left, 'reason' => $reason], 'Supplier schedule › Not owed any more');
        return ['message' => 'Marked as not owed – ' . number_format($left, 2) . ' is no longer asked. "Owed again" brings it back.', 'waived' => $left];
    }

    public static function owedAgain(int $termId, ?object $u): array
    {
        if (($u->role_code ?? null) !== 'OWNER') throw new \InvalidArgumentException('Only the Owner brings a balance back.');
        $t = DB::table('t_src_payment_terms')->where('id', $termId)->where('fk_id_ent', (int) Context::ent())->first() ?? throw new \InvalidArgumentException('Payment term not found.');
        if (! $t->waived_at) return ['message' => 'It was not marked as not owed.'];
        DB::table('t_src_payment_terms')->where('id', $termId)->update(['waived_amount' => null, 'waived_at' => null, 'waived_by' => null, 'waive_reason' => null]);
        self::sync($termId);
        Audit::log('t_src_payment_terms', $termId, 'UPDATE', ['not_owed' => null], 'Supplier schedule › Owed again');
        return ['message' => 'It is owed again – back on the schedule.'];
    }
}
