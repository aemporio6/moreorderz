<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Register MR-1272 "cover shortages from the pool": an order of a private product is short because the owner's own units ran out, while units of the
 * same product stand on the shelf under another owner (the company or a pool partner). The short-order task already asked "cover from pool?" –
 * now one press does it: the missing units pass to the order's owner at cost through the ledger (the lot is split, same cost and date, the partner
 * ledger sees the transfer), oldest pool lots first, never from a segregated owner, never units another order has reserved – and the order is reserved again.
 */
class PoolCover
{
    private static function sellable($q) { return $q->where(fn ($w) => $w->whereNull('c.kind')->orWhereNotIn('c.kind', StockService::NOT_SELLABLE))->where(fn ($w) => $w->whereNull('c.f_sellable')->orWhere('c.f_sellable', 1)); }

    /** How many units the pool can really give for this product to this owner (on the shelf, not reserved by another order). */
    private static function free(int $ent, int $product, int $owner): int
    {
        return max(0, min((int) array_sum(array_map(fn ($l) => (int) $l->qty, self::lots($ent, $product, $owner))), StockService::available($product) - StockService::availableFor($product, $owner)));
    }

    /** Lots of other owners with units on sellable shelves: company / pool lots first, then oldest. */
    private static function lots(int $ent, int $product, int $owner): array
    {
        $seg = StockService::segregated($ent);
        return self::sellable(DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location'))
            ->where('l.company_id', $ent)->where('l.fk_id_product', $product)->where('b.qty', '>', 0)->where(fn ($w) => $w->whereNull('l.fk_id_owner')->orWhere(fn ($x) => $x->where('l.fk_id_owner', '<>', $owner)->where('l.visibility', 'POOL')))      // the company's units and units given to the pool – never another owner's private units
            ->when($seg, fn ($q) => $q->where(fn ($w) => $w->whereNull('l.fk_id_owner')->orWhereNotIn('l.fk_id_owner', $seg)))
            ->groupBy('l.id', 'l.fk_id_owner', 'l.visibility', 'l.received_date', 'l.unit_cost_gbp')->orderByRaw('l.fk_id_owner IS NULL DESC')->orderByRaw("l.visibility = 'POOL' DESC")->orderBy('l.received_date')->orderBy('l.id')
            ->get(['l.id', 'l.fk_id_owner', 'l.unit_cost_gbp', DB::raw('SUM(b.qty) as qty')])->all();
    }

    /** Short orders that the pool can cover (whole or part). */
    public static function list(int $ent, ?object $u = null): array
    {
        $q = DB::table('wh_reservations as r')->join('t_sales as s', 's.id', '=', 'r.fk_id_sale')->leftJoin('t_branches as b', 'b.id', '=', 's.fk_id_branch')->where('r.fk_id_ent', $ent)->where('r.status', 'OPEN')->where('r.qty_short', '>', 0)->where('r.owner_rule', 'PRIVATE')->where('r.fk_id_owner_seg', '>', 0);
        if ($u) $q = Perm::mine($q, 's.fk_id_branch');
        $out = []; $free = [];      // one answer per product and owner (many short orders are of the same product)
        foreach ($q->orderByRaw('r.dispatch_by IS NULL, r.dispatch_by')->orderBy('r.id')->limit(300)->get(['r.fk_id_sale as sale', 'r.fk_id_product as product', 'r.fk_id_owner_seg as owner', 'r.qty_short as short', 'r.dispatch_by', 's.order_no', 's.sku', 's.qty', 'b.shop_name']) as $r) {
            $k = $r->product . '|' . $r->owner; $free[$k] ??= self::free($ent, (int) $r->product, (int) $r->owner); if ($free[$k] <= 0) continue;
            $can = min((int) $r->short, $free[$k]); $cost = (float) (self::lots($ent, (int) $r->product, (int) $r->owner)[0]->unit_cost_gbp ?? 0);
            $out[] = ['sale' => (int) $r->sale, 'order' => $r->order_no, 'shop' => $r->shop_name, 'sku' => $r->sku, 'product' => (int) $r->product, 'needs' => (int) $r->qty, 'short' => (int) $r->short, 'can' => $can, 'owner' => PartnerService::name((int) $r->owner),
                'value' => round($can * $cost, 2), 'dispatch_by' => $r->dispatch_by ? substr((string) $r->dispatch_by, 0, 16) : null];
        }
        return $out;
    }

    /** Cover one short order from the pool. */
    public static function cover(int $ent, int $saleId): array
    {
        return DB::transaction(function () use ($ent, $saleId) {
            $r = DB::table('wh_reservations')->where('fk_id_ent', $ent)->where('fk_id_sale', $saleId)->where('status', 'OPEN')->lockForUpdate()->first() ?? throw new \InvalidArgumentException('This order has no open reservation.');
            if ((int) $r->qty_short <= 0) throw new \InvalidArgumentException('This order is not short any more.');
            if ($r->owner_rule !== 'PRIVATE' || ! (int) $r->fk_id_owner_seg) throw new \InvalidArgumentException('This order already takes from the pool – it is short because there is no stock at all.');
            $owner = (int) $r->fk_id_owner_seg; $product = (int) $r->fk_id_product;
            $free = self::free($ent, $product, $owner); $need = min((int) $r->qty_short, $free);
            if ($need <= 0) throw new \InvalidArgumentException('The pool has no free units of this product on the shelf (another owner\'s private units are never taken).');
            $left = $need; $value = 0.0; $from = [];
            foreach (self::lots($ent, $product, $owner) as $l) { if ($left <= 0) break; $take = min($left, (int) $l->qty, (int) DB::table('fin_lots')->where('id', $l->id)->value('qty_left')); if ($take <= 0) continue;
                StockService::transferOwnership($ent, (int) $l->id, $take, $owner); $left -= $take; $value += $take * (float) $l->unit_cost_gbp; $from[] = $l->fk_id_owner ? PartnerService::name((int) $l->fk_id_owner) : 'Company'; }
            $moved = $need - $left; if ($moved <= 0) throw new \InvalidArgumentException('The pool units could not be moved – they are not on a sellable shelf.');
            DispatchService::reserve($saleId);
            $short = (int) DB::table('wh_reservations')->where('id', $r->id)->value('qty_short');
            Audit::log('t_sales', $saleId, 'UPDATE', ['covered_from_pool' => [0, $moved], 'value_at_cost' => round($value, 2), 'from' => implode(', ', array_unique($from)), 'to_owner' => $owner], 'Shortage covered from the pool', $ent);
            return ['moved' => $moved, 'still_short' => $short, 'value' => round($value, 2), 'message' => "$moved unit(s) passed to " . PartnerService::name($owner) . ' at cost (' . number_format($value, 2) . ') and reserved for the order' . ($short > 0 ? " – still $short short." : '.')];
        });
    }
}
