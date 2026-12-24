<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 24-12 17:05 ("yes"): the price of an order line is changed after its goods are received – what we owe the supplier and the cost of the goods follow by themselves.
 *  - the units already received are owed at the new price (2000), the difference sits in the stock that is left (1200) and in the cost of what is sold (5000; a locked month
 *    gets its correction in the next open month);
 *  - an order whose landed cost was already worked out is worked out again with the same freight / duty as before (a new version, the old one stays readable);
 *  - money already paid ahead to the supplier covers a higher debt; paid more than is owed now becomes money paid ahead for his next order.
 * Goods received before the opening date have no lot and no debt in the books: nothing is booked for them.
 */
class PriceAfterReceipt
{
    public static function apply(int $lineId, float $old): ?array
    {
        return DB::transaction(function () use ($lineId, $old) {
            $l = DB::table('t_src_po_lines')->where('id', $lineId)->lockForUpdate()->first(); $new = (float) ($l->unit_price ?? 0);
            if (! $l || ! PoLines::isStock($l->line_type) || ! $l->fk_id_product || abs($new - $old) < 0.000001) return null;
            $po = DB::table('t_src_po')->where('id', $l->fk_id_po)->lockForUpdate()->first(); if (! $po || ! (int) $po->fk_id_supplier) return null; $ent = (int) $po->fk_id_ent; $sup = (int) $po->fk_id_supplier;
            $got = DB::table('t_src_grn_lines as g')->join('t_src_grn as h', 'h.id', '=', 'g.fk_id_grn')->where('g.fk_id_po_line', $lineId)->where('g.received_qty', '>', 0)->where('h.f_active', 1)->where('h.posting_status', 'POSTED')
                ->whereExists(fn ($q) => $q->from('fin_lots as f')->whereColumn('f.source_id', 'h.id')->where('f.source', 'GRN')->whereColumn('f.fk_id_product', 'g.fk_id_product'))->get(['h.id as grn', 'g.received_qty']);
            if ($got->isEmpty()) return null;
            $rate = (float) ($po->exchange_rate ?: Fx::rate(Fx::code($po->fk_id_currency, $ent), $po->po_date, $ent)); $was = round($old * $rate, 4); $now = round($new * $rate, 4);
            $diff = round($got->sum(fn ($g) => round((float) $g->received_qty * $now, 2) - round((float) $g->received_qty * $was, 2)), 2); $why = "Price of {$l->sku} on {$po->po_number}: " . rtrim(rtrim(number_format($old, 4, '.', ''), '0'), '.') . ' → ' . rtrim(rtrim(number_format($new, 4, '.', ''), '0'), '.');
            $run = DB::table('t_src_landed_cost')->where('f_active', 1)->where(fn ($q) => $po->fk_id_cycle ? $q->where('fk_id_cycle', $po->fk_id_cycle) : $q->where('fk_id_po', $po->id))->orderByDesc('id')->first(); $waits = null;
            if ($run) {
                if (abs($diff) >= 0.01) Ledger::post($ent, Ledger::openDate($ent), 'PO_PRICE', $lineId, $diff > 0 ? [['account' => '1210', 'debit' => $diff], ['account' => '2000', 'credit' => $diff, 'ref_id' => $sup]] : [['account' => '2000', 'debit' => -$diff, 'ref_id' => $sup], ['account' => '1210', 'credit' => -$diff]], ['memo' => $why]);
                $r = BuyingService::landedCost((int) $po->id, (json_decode((string) $run->warnings, true) ?: [])['input'] ?? []);      // the same typed freight / duty; the goods' new value leaves 1210 again
                if (empty($r['applied'])) $waits = $r['waiting'];
            } else {
                $stock = 0.0; $cogs = 0.0;
                $lots = DB::table('fin_lots')->where('source', 'GRN')->whereIn('source_id', $got->pluck('grn'))->where('fk_id_product', $l->fk_id_product)->whereBetween('unit_cost_gbp', [$was - 0.00011, $was + 0.00011])->lockForUpdate()->get();
                foreach ($lots as $lot) foreach (DB::table('fin_lots')->where('id', $lot->id)->orWhere(fn ($w) => $w->where('source', 'SPLIT')->where('source_id', $lot->id))->get() as $f) {
                    $in = (int) DB::table('fin_lot_balances')->where('fk_id_lot', $f->id)->sum('qty'); $stock += round($now * $in, 2) - round((float) $f->unit_cost_gbp * $in, 2);
                    [$a, $b] = LandedVersions::revalueConsumption($ent, (int) $f->id, $now, $why, 'PO_PRICE', $lineId); $cogs += $a + $b;
                    DB::table('fin_lots')->where('id', $f->id)->update(['unit_cost_gbp' => $now]); DB::table('t_stock_movements')->where('fk_id_lot', $f->id)->update(['unit_cost_gbp' => $now]);
                }
                $stock = round($stock, 2); $cogs = round($cogs, 2); $rest = round($diff - $stock - $cogs, 2); $j = [];      // units that left another way (written off, sent out): their part is a cost of sale too
                foreach ([['1200', $stock], ['5000', round($cogs + $rest, 2)]] as [$acc, $v]) if (abs($v) >= 0.01) $j[] = $v > 0 ? ['account' => $acc, 'debit' => $v] : ['account' => $acc, 'credit' => -$v];
                if (abs($diff) >= 0.01) $j[] = $diff > 0 ? ['account' => '2000', 'credit' => $diff, 'ref_id' => $sup] : ['account' => '2000', 'debit' => -$diff, 'ref_id' => $sup];
                if ($j) Ledger::post($ent, Ledger::openDate($ent), 'PO_PRICE', $lineId, $j, ['memo' => $why]);
                DB::table('t_product_vendors')->where('id', $l->fk_id_product)->update(['landing_price' => round((float) DB::table('fin_lots')->where('fk_id_product', $l->fk_id_product)->where('source', '<>', 'DAMAGED')->orderByDesc('received_date')->orderByDesc('id')->value('unit_cost_gbp'), 4)]);
            }
            BuyingService::applyAdvances($ent, $sup);
            $over = round(Ledger::balance($ent, '2000', 'PARTY', $sup), 2);      // + = more is paid than owed now: it waits as paid ahead
            if ($diff < 0 && $over >= 0.01) Ledger::post($ent, Ledger::openDate($ent), 'PO_PRICE', $lineId, [['account' => '1300', 'debit' => min($over, -$diff), 'ref_id' => $sup], ['account' => '2000', 'credit' => min($over, -$diff), 'ref_id' => $sup]], ['memo' => "$why – paid too much, kept as paid ahead"]);
            Audit::log('t_src_po_lines', $lineId, 'UPDATE', ['price after receipt' => [$old, $new], 'owed to the supplier' => $diff, 'landed cost' => $run ? ($waits ? "waits: $waits" : 'worked out again') : 'not yet made'], $why, $ent);
            return ['owed' => $diff, 'rerun' => (bool) $run, 'waits' => $waits];
        });
    }
}
