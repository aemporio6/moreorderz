<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 27-11 09:33: "the rate of the day of the deal is locked; when the next one comes, show that the rate has moved".
 * For everything agreed in another currency: the rate locked on its day, the rate today, and what the move means in the base currency.
 *   Purchase orders  – what is still to pay: remaining × (today − deal). Rate up = the rest costs more (loss), down = it costs less (gain).
 *   Stock lots       – bought through a PO in another currency: what the units left would cost at today's rate vs what they cost (information).
 *   Investments      – paid in another currency: worth today vs worth on its day.
 * Nothing is changed – locked amounts stay locked; this only shows the move. Read only.
 */
class FxMove
{
    public static function page(int $ent): array
    {
        $base = Fx::base($ent); $today = now()->toDateString(); $now = []; $rate = function (string $c) use (&$now, $today, $ent) { return $now[$c] ??= self::safe($c, $today, $ent); };
        $cur = DB::table('cat_currency')->pluck('currency_code', 'id');
        $pos = [];
        $rem = DB::table('t_src_payment_terms')->where('fk_id_ent', $ent)->where('f_active', 1)->groupBy('fk_id_po')->selectRaw('fk_id_po p, SUM(remaining_amount) r')->pluck('r', 'p');
        foreach (DB::table('t_src_po')->where('fk_id_ent', $ent)->where('f_active', 1)->orderByDesc('po_date')->limit(500)->get(['id', 'po_code', 'po_date', 'fk_id_currency', 'po_total', 'exchange_rate', 'status']) as $p) {
            $c = strtoupper((string) ($cur[$p->fk_id_currency] ?? '')); if ($c === '' || $c === $base) continue; $deal = (float) $p->exchange_rate; $t = $rate($c); if ($deal <= 0 || $t === null) continue;
            $left = round((float) ($rem[$p->id] ?? 0), 2);
            $pos[] = ['id' => (int) $p->id, 'code' => $p->po_code, 'date' => $p->po_date, 'currency' => $c, 'total' => round((float) $p->po_total, 2), 'left' => $left, 'deal' => $deal, 'today' => $t, 'pct' => round(($t - $deal) / $deal * 100, 2),
                'left_deal' => round($left * $deal, 2), 'left_today' => round($left * $t, 2), 'move' => round($left * ($t - $deal), 2), 'url' => '#/po/' . $p->id];
        }
        $inv = [];
        foreach (DB::table('t_src_investments')->where('fk_id_ent', $ent)->orderByDesc('invest_date')->limit(500)->get(['id', 'invest_code', 'invest_amount', 'fk_id_currency', 'exchange_rate', 'base_amount', 'invest_date']) as $i) {
            $c = strtoupper((string) ($cur[$i->fk_id_currency] ?? '')); if ($c === '' || $c === $base) continue; $deal = (float) $i->exchange_rate; $t = $rate($c); if ($deal <= 0 || $t === null) continue;
            $was = round((float) ($i->base_amount ?: (float) $i->invest_amount * $deal), 2); $is = round((float) $i->invest_amount * $t, 2);
            $inv[] = ['id' => (int) $i->id, 'code' => $i->invest_code, 'date' => $i->invest_date, 'currency' => $c, 'amount' => round((float) $i->invest_amount, 2), 'deal' => $deal, 'today' => $t, 'pct' => round(($t - $deal) / $deal * 100, 2), 'was' => $was, 'is' => $is, 'move' => round($is - $was, 2)];
        }
        $lots = [];
        foreach (DB::table('fin_lots as l')->join('t_src_po as p', 'p.id', '=', 'l.po_id')->where('l.company_id', $ent)->where('l.qty_left', '>', 0)->whereNull('l.voided_at')->orderByDesc('l.received_date')->limit(500)
            ->get(['l.id', 'l.lot_code', 'l.sku', 'l.received_date', 'l.qty_left', 'l.unit_cost_gbp', 'l.fk_id_product', 'p.po_code', 'p.fk_id_currency', 'p.exchange_rate']) as $l) {
            $c = strtoupper((string) ($cur[$l->fk_id_currency] ?? '')); if ($c === '' || $c === $base) continue; $deal = (float) $l->exchange_rate; $t = $rate($c); if ($deal <= 0 || $t === null) continue;
            $cost = round((float) $l->qty_left * (float) $l->unit_cost_gbp, 2); $again = round($cost * $t / $deal, 2);
            $lots[] = ['id' => (int) $l->id, 'code' => $l->lot_code ?: ('Lot ' . $l->id), 'sku' => $l->sku, 'po' => $l->po_code, 'date' => $l->received_date, 'currency' => $c, 'units' => (float) $l->qty_left, 'deal' => $deal, 'today' => $t,
                'pct' => round(($t - $deal) / $deal * 100, 2), 'cost' => $cost, 'again' => $again, 'move' => round($again - $cost, 2), 'url' => $l->fk_id_product ? '#/inventory/' . $l->fk_id_product : null];
        }
        $sum = fn (array $a) => round(array_sum(array_column($a, 'move')), 2);
        return ['base' => $base, 'today' => $today, 'rates' => $now, 'pos' => $pos, 'investments' => $inv, 'lots' => $lots,
            'totals' => ['to_pay' => $sum($pos), 'investments' => $sum($inv), 'restock' => $sum($lots)]];
    }

    private static function safe(string $c, string $date, int $ent): ?float { try { $r = Fx::rate($c, $date, $ent); return $r > 0 ? $r : null; } catch (\Throwable $e) { return null; } }

    /** One purchase order (for its page). */
    public static function po(int $ent, int $id): ?array { foreach (self::page($ent)['pos'] as $p) if ($p['id'] === $id) return $p; return null; }
}
