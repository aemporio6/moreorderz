<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 1.4 (owner 04-12-2026): each role his own dashboard. Home of a VA, team lead, warehouse, finance, accountant or sourcing
 * person shows the numbers of HIS work – only his shops (Perm::shops) and never money he has no right to – each tile opens the screen where it is done.
 * The Owner's own tiles (HomeCards core) stay his. Registered once, from HomeCards::core().
 */
class RoleCards
{
    private const OPEN_WH = ['RESERVED', 'SHORT', 'PICKING', 'PICKED', 'PACKED'];

    public static function register(): void
    {
        // ---- the orders of his shops (VA, team lead) / of the warehouse
        HomeCards::register(['VA', 'TL', 'WAREHOUSE'], function ($ent, $u) {
            $q = self::sales($ent, $u)->whereIn('s.wh_status', self::OPEN_WH);
            $n = (clone $q)->count(); $late = (clone $q)->whereNotNull('s.dispatch_by')->where('s.dispatch_by', '<', now())->count();
            $by = (clone $q)->groupBy('s.wh_status')->selectRaw('s.wh_status st, COUNT(*) n')->pluck('n', 'st');
            $foot = implode(' · ', array_filter([($by['RESERVED'] ?? 0) ? $by['RESERVED'] . ' to pick' : null, (($by['PICKING'] ?? 0) + ($by['PICKED'] ?? 0)) ? (($by['PICKING'] ?? 0) + ($by['PICKED'] ?? 0)) . ' to pack' : null,
                ($by['PACKED'] ?? 0) ? $by['PACKED'] . ' ready for the courier' : null, ($by['SHORT'] ?? 0) ? $by['SHORT'] . ' short of stock' : null]));
            return ['label' => in_array($u->role_code, ['VA', 'TL'], true) ? 'Orders of my shops to send' : 'Orders to send', 'value' => $n, 'foot' => $late ? "$late late · " . $foot : ($foot ?: 'nothing waiting'),
                'tone' => $late ? 'err' : ($n ? 'warn' : 'done'), 'go' => $u->role_code === 'WAREHOUSE' ? '#/work' : '#/orders'];
        });
        HomeCards::register(['VA', 'TL'], function ($ent, $u) {      // customer cases of his shops
            $q = DB::table('t_sale_order_reminders as r')->join('t_sales as s', 's.id', '=', 'r.fk_id_t_sale_orders')->where('s.fk_id_ent', $ent)->where('r.e_status', 'PENDING');
            if (($sh = Perm::shops($u)) !== null) $q->whereIn('s.fk_id_branch', $sh ?: [0]);
            $n = $q->count();
            return ['label' => 'Open customer cases', 'value' => $n, 'foot' => $n ? 'buyers waiting for an answer' : 'no buyer is waiting', 'tone' => $n ? 'warn' : 'done', 'go' => '#/list/customer_case'];
        });
        HomeCards::register(['VA', 'TL'], function ($ent, $u) {      // listings of his shops that are not live
            $q = DB::table('t_product_listings')->where('fk_id_ent', $ent)->where('f_active', 1)->where(fn ($w) => $w->whereNull('status')->orWhere('status', '<>', 'ACTIVE'));
            if (($sh = Perm::shops($u)) !== null) $q->whereIn('fk_id_branch', $sh ?: [0]);
            $n = $q->count(); $all = DB::table('t_product_listings')->where('fk_id_ent', $ent)->where('f_active', 1)->when(($sh = Perm::shops($u)) !== null, fn ($x) => $x->whereIn('fk_id_branch', $sh ?: [0]))->count();
            return ['label' => 'Listings not live', 'value' => $n, 'foot' => $all ? "of $all listings of my shops" : 'no listing yet', 'tone' => $n ? 'warn' : 'done', 'go' => '#/list/listing'];
        });
        HomeCards::register(['VA', 'TL', 'WAREHOUSE'], function ($ent, $u) {      // returns of his shops to look at
            $q = DB::table('t_sale_returns as r')->leftJoin('t_sales as s', 's.id', '=', 'r.fk_id_sale')->where('r.fk_id_ent', $ent)->where('r.d_received', '>=', now()->subDays(30)->toDateString());
            if (($sh = Perm::shops($u)) !== null) $q->whereIn('s.fk_id_branch', $sh ?: [0]);
            $n = $q->count();
            return ['label' => 'Returns, last 30 days', 'value' => $n, 'foot' => $n ? 'parcels that came back' : 'nothing came back', 'tone' => '', 'go' => '#/returns'];
        });
        // ---- warehouse: goods in, counts, held stock
        HomeCards::register(['WAREHOUSE'], function ($ent) {
            $n = (int) DB::table('fin_lot_balances as b')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')
                ->where('l.company_id', $ent)->where('c.kind', 'RECEIVING')->where('b.qty', '>', 0)->sum('b.qty');
            return ['label' => 'Units to put away', 'value' => $n, 'foot' => $n ? 'waiting in Receiving' : 'nothing waits in Receiving', 'tone' => $n ? 'warn' : 'done', 'go' => '#/putaway'];
        });
        HomeCards::register(['WAREHOUSE'], function ($ent) {
            $n = DB::table('t_stock_counts')->where('fk_id_ent', $ent)->whereNotIn('status', ['APPROVED', 'POSTED', 'CANCELLED', 'CLOSED'])->count();
            return ['label' => 'Stock counts open', 'value' => $n, 'foot' => $n ? 'counts not approved yet' : 'no count open', 'tone' => $n ? 'warn' : 'done', 'go' => '#/stock/counts'];
        });
        HomeCards::register(['WAREHOUSE'], function ($ent) {
            $n = (int) DB::table('fin_lot_balances as b')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')
                ->where('l.company_id', $ent)->whereIn('c.kind', ['DAMAGED', 'QUARANTINE', 'RETURNS', 'MISSING'])->where('b.qty', '>', 0)->sum('b.qty');
            return ['label' => 'Held units', 'value' => $n, 'foot' => $n ? 'damaged, returned or kept apart – decide: shelf or write off' : 'nothing held', 'tone' => $n ? 'warn' : 'done', 'go' => '#/stock/held'];
        });
        // ---- finance: the bank and the marketplace money
        HomeCards::register(['FINANCE', 'ACCOUNTANT'], function ($ent) {
            $n = DB::table('mo_settlements')->where('fk_id_ent', $ent)->where('status', 'LOADED')->count();
            return ['label' => 'Statements to book', 'value' => $n, 'foot' => $n ? 'marketplace money files loaded, not booked' : 'every statement is booked', 'tone' => $n ? 'warn' : 'done', 'go' => '#/settlements'];
        });
        HomeCards::register(['FINANCE', 'ACCOUNTANT'], function ($ent) {
            $n = DB::table('mo_settlements')->where('fk_id_ent', $ent)->where('status', 'POSTED')->count();
            return ['label' => 'Payouts not on the bank yet', 'value' => $n, 'foot' => $n ? 'booked – match them when the bank file comes' : 'every payout reached the bank', 'tone' => $n ? 'prog' : 'done', 'go' => '#/bank'];
        });
        HomeCards::register(['ACCOUNTANT', 'FINANCE'], function ($ent) {      // shop months still open (not locked) that have ended
            $q = DB::table('fin_periods')->where('company_id', $ent)->where('period_end', '<', date('Y-m-01'))->where(fn ($w) => $w->whereNull('status')->orWhere('status', '<>', 'LOCKED'));
            $n = $q->count();
            return ['label' => 'Months to lock', 'value' => $n, 'foot' => $n ? 'ended shop months not locked yet' : 'every ended month is locked', 'tone' => $n ? 'warn' : 'done', 'go' => '#/close'];
        });
        // ---- THE BIG PLAN 3.2: how much went through by itself today
        HomeCards::register(['OWNER', 'MANAGER', 'FINANCE', 'ACCOUNTANT'], function ($ent) {
            $s = StraightThrough::summary($ent); $need = $s['needs'][0] ?? null;
            return ['label' => 'Done by itself today', 'value' => $s['pct'] === null ? '–' : $s['pct'] . ' %', 'foot' => $s['all'] ? "{$s['auto']} of {$s['all']}" . ($need ? ' · hands most: ' . strtolower($need['name']) : '') : 'nothing came in yet today',
                'tone' => $s['pct'] === null ? '' : ($s['pct'] >= 80 ? 'done' : ($s['pct'] >= 50 ? 'prog' : 'warn')), 'go' => '#/auto-steps'];
        });
        // ---- sourcing: open purchase orders
        HomeCards::register(['SOURCING', 'MANAGER'], function ($ent) {
            $n = DB::table('t_src_po')->where('fk_id_ent', $ent)->where('f_active', 1)->whereNotIn('status', ['RECEIVED', 'CLOSED', 'CANCELLED'])->count();
            return ['label' => 'Purchase orders open', 'value' => $n, 'foot' => $n ? 'not received yet' : 'every PO is received', 'tone' => $n ? 'prog' : 'done', 'go' => '#/list/t_src_po'];
        });
    }

    /** Sale lines of this company; for a person limited to shops, only his shops. */
    private static function sales(int $ent, object $u)
    {
        $q = DB::table('t_sales as s')->where('s.fk_id_ent', $ent);
        if (($sh = Perm::shops($u)) !== null) $q->whereIn('s.fk_id_branch', $sh ?: [0]);
        return $q;
    }
}
