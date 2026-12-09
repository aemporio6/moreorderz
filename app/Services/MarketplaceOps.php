<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Phase 13.3 (owner 07-12 02:49 / 02:53, again 09-12 17:39): Marketplace operations = one big tab per marketplace.
 * Dropdowns on top, chained: Company → Marketplace → Account (shop) → Month, plus search and status. The tab shows EVERYTHING of that marketplace:
 * numbers of the month, every account with its orders, money, refunds, fees, payouts, health, files, tasks and warnings, the money files,
 * the refunds waiting and the open tasks – each line numbered, sortable, with the link to the place where it is fixed.
 * Reads only. Respects the person's own limits (companies, shops).
 */
class MarketplaceOps
{
    private static function companies(?object $u): array
    {
        $mine = Perm::companies($u);
        return DB::table('t_enterprise')->where('f_active', 1)->when($mine !== null, fn ($q) => $q->whereIn('id', $mine ?: [0]))->orderBy('ent_name')->get(['id', 'ent_name'])->map(fn ($e) => ['id' => (int) $e->id, 'name' => (string) $e->ent_name])->all();
    }

    public static function page(array $f, ?object $u): array
    {
        $cos = self::companies($u); $coIds = array_column($cos, 'id');
        $arr = fn ($v) => array_values(array_filter(array_map('trim', is_array($v) ? $v : explode(',', (string) $v)), fn ($x) => $x !== ''));      // one or several (dropdowns with ticks)
        $cosSel = array_values(array_intersect(array_map('intval', $arr($f['company'] ?? [])), $coIds)); $co = count($cosSel) === 1 ? $cosSel[0] : 0;
        $month = preg_match('/^\d{4}-\d{2}$/', (string) ($f['month'] ?? '')) ? $f['month'] : date('Y-m');
        $from = $month . '-01'; $to = date('Y-m-t', strtotime($from)); $mps = $arr($f['marketplace'] ?? []); $mp = count($mps) === 1 ? $mps[0] : ''; $shopsSel = array_map('intval', $arr($f['shop'] ?? [])); $shopF = count($shopsSel) === 1 ? $shopsSel[0] : 0; $q = trim((string) ($f['q'] ?? ''));
        $allowed = Perm::shops($u);
        $shops = DB::table('t_branches as b')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->leftJoin('t_enterprise as e', 'e.id', '=', 'b.fk_id_ent')
            ->whereIn('b.fk_id_ent', $cosSel ?: ($coIds ?: [0]))->where(fn ($w) => $w->whereNull('b.f_active')->orWhere('b.f_active', 1))
            ->when($allowed !== null, fn ($w) => $w->whereIn('b.id', $allowed ?: [0]))
            ->orderBy('b.shop_name')->get(['b.id', 'b.shop_name', 'b.shop_no', 'b.fk_id_ent', 'e.ent_name', 'm.marketplace_short as mp', 'b.fk_id_mp_profile']);
        $tabs = $shops->groupBy(fn ($s) => $s->mp ?: 'Other')->map(fn ($g, $k) => ['key' => $k, 'shops' => $g->count()])->sortBy('key')->values()->all();
        $inTab = $shops->filter(fn ($s) => ! $mps || in_array($s->mp ?: 'Other', $mps, true));
        $found = $q !== '' && mb_strlen($q) >= 2 ? self::find($q, $inTab->pluck('id')->map(fn ($i) => (int) $i)->all()) : [];      // search anything: order, SKU, money file, refund, task
        $hitShops = array_unique(array_column($found, 'shop_id'));
        $sel = $inTab->filter(fn ($s) => (! $shopsSel || in_array((int) $s->id, $shopsSel, true)) && ($q === '' || stripos($s->shop_name . ' ' . $s->ent_name . ' ' . $s->mp, $q) !== false || in_array((int) $s->id, $hitShops, true)));
        $ids = $sel->pluck('id')->map(fn ($i) => (int) $i)->all() ?: [0];

        $sales = DB::table('t_sales')->whereIn('fk_id_branch', $ids)->where(fn ($w) => $w->whereNull('sale_source')->orWhere('sale_source', '<>', 'history'))->whereBetween('d_order', [$from, $to])
            ->groupBy('fk_id_branch')->selectRaw("fk_id_branch, COUNT(DISTINCT order_no) orders, SUM(CASE WHEN status = 'Confirmed' THEN total_amount_gbp ELSE 0 END) sales, SUM(status = 'Cancelled') cancelled, SUM(fk_product_id IS NULL AND status <> 'Cancelled') unknown_sku")->get()->keyBy('fk_id_branch');
        $last = DB::table('t_sales')->whereIn('fk_id_branch', $ids)->groupBy('fk_id_branch')->selectRaw('fk_id_branch, MAX(d_order) last_order')->pluck('last_order', 'fk_id_branch');
        $money = DB::table('fin_settlement_lines')->whereIn('branch_id', $ids)->whereRaw('DATE(COALESCE(posted_date, deposit_date, settlement_end)) BETWEEN ? AND ?', [$from, $to])
            ->groupBy('branch_id', 'bucket')->selectRaw('branch_id, bucket, SUM(amount) v')->get()->groupBy('branch_id');
        $sts = DB::table('mo_settlements')->whereIn('fk_id_branch', $ids)->groupBy('fk_id_branch')
            ->selectRaw("fk_id_branch, MAX(statement_date) last_statement, SUM(status = 'LOADED') not_booked, SUM(status = 'POSTED') not_on_bank, SUM(CASE WHEN statement_date BETWEEN ? AND ? THEN payable ELSE 0 END) payout", [$from, $to])->get()->keyBy('fk_id_branch');
        $refOpen = DB::table('t_sale_refund_proposals')->whereIn('fk_id_branch', $ids)->whereIn('status', ['PROPOSED', 'TO_CLASSIFY', 'UNKNOWN'])->groupBy('fk_id_branch')->selectRaw('fk_id_branch, COUNT(*) n, SUM(amount) v')->get()->keyBy('fk_id_branch');
        $health = DB::table('mo_shop_health')->whereIn('fk_id_branch', $ids)->where('year', (int) substr($month, 0, 4))->where('month', (int) substr($month, 5, 2))->get(['fk_id_branch', 'seller_level', 'nf_total'])->keyBy('fk_id_branch');
        $runs = \Illuminate\Support\Facades\Schema::hasTable('shop_month_runs') ? DB::table('shop_month_runs')->whereIn('fk_id_branch', $ids)->where('period', $month)->get(['fk_id_branch', 'red', 'at_risk', 'profit', 'docs_missing'])->keyBy('fk_id_branch') : collect();
        $tasks = DB::table('tasks')->where('linked_module', 't_branches')->whereIn('linked_record_id', $ids)->whereNotIn('status', ['APPROVED', 'CANCELLED', 'DONE'])->groupBy('linked_record_id')->selectRaw('linked_record_id, COUNT(*) n')->pluck('n', 'linked_record_id');
        $conn = DB::table('api_connections')->whereIn('fk_id_branch', $ids)->get(['fk_id_branch', 'adapter', 'status', 'last_sync_at'])->groupBy('fk_id_branch');

        $r2 = fn ($v) => round((float) $v, 2);
        $rows = $sel->map(function ($s) use ($sales, $last, $money, $sts, $refOpen, $health, $runs, $tasks, $conn, $r2, $month) {
            $id = (int) $s->id; $o = $sales[$id] ?? null; $b = ($money[$id] ?? collect())->pluck('v', 'bucket'); $st = $sts[$id] ?? null; $rf = $refOpen[$id] ?? null; $h = $health[$id] ?? null; $run = $runs[$id] ?? null;
            $api = ($conn[$id] ?? collect())->first(fn ($c) => $c->adapter && $c->adapter !== 'FILE');
            $warn = [];
            if ($o && $o->unknown_sku) $warn[] = $o->unknown_sku . ' line(s) with an unknown SKU';
            if ($st && $st->not_booked) $warn[] = $st->not_booked . ' money file(s) not booked';
            if ($st && $st->not_on_bank) $warn[] = $st->not_on_bank . ' payout(s) not on the bank';
            if (! $st || ! $st->last_statement || $st->last_statement < date('Y-m-d', strtotime('-40 days'))) $warn[] = 'No money file for 40+ days';
            if ($rf) $warn[] = $rf->n . ' refund(s) waiting for a decision';
            if ($run && $run->red) $warn[] = $run->red . ' watch check(s) red';
            if ($api && $api->status !== 'CONNECTED') $warn[] = 'Connection ' . strtolower((string) $api->status);
            return ['id' => $id, 'shop' => (string) ($s->shop_name ?: 'Shop ' . $s->shop_no), 'company' => (string) $s->ent_name, 'company_id' => (int) $s->fk_id_ent, 'marketplace' => (string) ($s->mp ?: 'Other'),
                'orders' => (int) ($o->orders ?? 0), 'sales' => $r2($o->sales ?? 0), 'cancelled' => (int) ($o->cancelled ?? 0), 'last_order' => $last[$id] ?? null,
                'fees' => $r2(($b['FEE'] ?? 0) + ($b['SHIPPING'] ?? 0)), 'refunds' => $r2($b['REFUND'] ?? 0), 'payout' => $r2($st->payout ?? 0), 'last_money' => $st->last_statement ?? null,
                'refunds_open' => (int) ($rf->n ?? 0), 'health' => $h ? trim((string) $h->seller_level) : null, 'negative' => (int) ($h->nf_total ?? 0),
                'profit' => $run ? $r2($run->profit) : null, 'red' => (int) ($run->red ?? 0), 'docs_missing' => $run ? (int) $run->docs_missing : null, 'tasks' => (int) ($tasks[$id] ?? 0),
                'connection' => $api ? ['adapter' => $api->adapter, 'status' => $api->status, 'last' => $api->last_sync_at] : null, 'warnings' => $warn,
                'links' => ['month' => "#/shop-month/$id/$month", 'health' => '#/shop-health', 'orders' => '#/sales?shop=' . $id, 'money' => '#/settlements?shop=' . $id, 'refunds' => '#/refunds']];
        })->values()->all();

        $sum = fn ($k) => round(array_sum(array_column($rows, $k)), 2);
        $files = DB::table('mo_settlements as s')->leftJoin('t_branches as b', 'b.id', '=', 's.fk_id_branch')->whereIn('s.fk_id_branch', $ids)->whereBetween('s.statement_date', [$from, $to])->orderByDesc('s.statement_date')->limit(200)
            ->get(['s.id', 'b.shop_name', 's.statement_date', 's.payout_date', 's.currency', 's.net_sales', 's.fees', 's.payable', 's.status'])->map(fn ($x) => (array) $x)->all();
        $refunds = DB::table('t_sale_refund_proposals as p')->leftJoin('t_branches as b', 'b.id', '=', 'p.fk_id_branch')->whereIn('p.fk_id_branch', $ids)->whereIn('p.status', ['PROPOSED', 'TO_CLASSIFY', 'UNKNOWN'])->orderBy('p.id')->limit(200)
            ->get(['p.id', 'b.shop_name', 'p.order_no', 'p.sku', 'p.amount', 'p.refund_kind', 'p.status', 'p.d_refund'])->map(fn ($x) => (array) $x)->all();
        $openTasks = DB::table('tasks as t')->leftJoin('t_branches as b', 'b.id', '=', 't.linked_record_id')->where('t.linked_module', 't_branches')->whereIn('t.linked_record_id', $ids)->whereNotIn('t.status', ['APPROVED', 'CANCELLED', 'DONE'])->orderBy('t.due_at')->limit(200)
            ->get(['t.id', 'b.shop_name', 't.title', 't.status', 't.due_at', 't.priority'])->map(fn ($x) => (array) $x)->all();
        $months = []; for ($i = 0; $i < 13; $i++) { $m = date('Y-m', strtotime(date('Y-m-01') . " -$i month")); $months[] = ['key' => $m, 'name' => date('M Y', strtotime($m . '-01'))]; }
        return ['month' => $month, 'month_name' => date('F Y', strtotime($from)), 'marketplace' => $mp, 'marketplaces' => $mps, 'company' => $co, 'companies' => $cosSel, 'shop' => $shopF, 'shops' => $shopsSel, 'q' => $q, 'found' => $found,
            'filters' => ['companies' => $cos, 'months' => $months, 'marketplaces' => $tabs,
                'shops' => $inTab->map(fn ($s) => ['id' => (int) $s->id, 'name' => (string) ($s->shop_name ?: 'Shop ' . $s->shop_no), 'company' => (string) $s->ent_name])->sortBy('name')->values()->all()],
            'kpis' => ['accounts' => count($rows), 'orders' => (int) $sum('orders'), 'sales' => $sum('sales'), 'fees' => $sum('fees'), 'refunds' => $sum('refunds'), 'payout' => $sum('payout'),
                'refunds_open' => (int) $sum('refunds_open'), 'tasks' => (int) $sum('tasks'), 'warnings' => count(array_filter($rows, fn ($r) => $r['warnings']))],
            'rows' => $rows, 'files' => $files, 'refunds' => $refunds, 'tasks' => $openTasks];
    }

    /** Search anything inside the chosen marketplaces: an order number, a SKU, a money file, a refund, a task – the account it belongs to and where to open it. */
    public static function find(string $q, array $shopIds): array
    {
        // every word must be somewhere in the line, in any order (owner 09-12 19:17: find anything by any name)
        if (! $shopIds) return []; $out = [];
        $words = array_values(array_filter(preg_split('/\s+/u', trim($q)), fn ($w) => $w !== ''));
        $all = function ($x, array $cols) use ($words) { $cat = 'CONCAT_WS(\' \', ' . implode(', ', array_map(fn ($c) => "CONVERT(COALESCE($c, '') USING utf8mb4)", $cols)) . ') COLLATE utf8mb4_unicode_ci';      // one collation, any case
            foreach ($words as $w) $x->whereRaw("$cat LIKE ?", ['%' . addcslashes($w, '%_\\') . '%']); return $x; };
        $names = DB::table('t_branches')->whereIn('id', $shopIds)->pluck('shop_name', 'id');
        $sh = fn ($id) => (string) ($names[$id] ?? '');
        foreach ($all(DB::table('t_sales')->whereIn('fk_id_branch', $shopIds), ['order_no', 'sku', 'cust_name', 'tracking_no', 'product_info', 'ship_to_postcode'])->orderByDesc('d_order')->limit(30)->get(['id', 'fk_id_branch', 'order_no', 'sku', 'cust_name', 'tracking_no', 'product_info', 'd_order', 'status', 'total_amount_gbp']) as $r)
            $out[] = ['kind' => 'Order', 'shop_id' => (int) $r->fk_id_branch, 'shop' => $sh($r->fk_id_branch), 'what' => implode(' · ', array_filter([$r->order_no, $r->sku, $r->cust_name, $r->tracking_no ? 'tracking ' . $r->tracking_no : null])), 'more' => mb_substr((string) $r->product_info, 0, 80), 'date' => $r->d_order, 'status' => $r->status, 'amount' => (float) $r->total_amount_gbp, 'link' => '#/sales?shop=' . $r->fk_id_branch . '&q=' . rawurlencode((string) $r->order_no)];
        foreach ($all(DB::table('t_product_listings as l')->leftJoin('t_product_vendors as p', 'p.id', '=', 'l.fk_id_product')->whereIn('l.fk_id_branch', $shopIds), ['l.marketplace_sku', 'l.asin', 'l.item_id', 'l.fnsku', 'l.listing_title', 'p.SKU_VENDOR', 'p.product_name_vendor'])->orderByDesc('l.id')->limit(20)->get(['l.fk_id_branch', 'l.fk_id_product', 'l.marketplace_sku', 'l.asin', 'l.item_id', 'l.listing_title', 'l.status', 'l.price', 'p.SKU_VENDOR', 'p.product_name_vendor']) as $r)
            $out[] = ['kind' => 'Listing', 'shop_id' => (int) $r->fk_id_branch, 'shop' => $sh($r->fk_id_branch), 'what' => implode(' · ', array_filter([$r->marketplace_sku, $r->asin ?: $r->item_id, $r->SKU_VENDOR])), 'more' => mb_substr((string) ($r->listing_title ?: $r->product_name_vendor), 0, 80), 'date' => null, 'status' => $r->status, 'amount' => $r->price !== null ? (float) $r->price : null, 'link' => $r->fk_id_product ? '#/inventory/' . $r->fk_id_product : '#/list/listing'];
        foreach ($all(DB::table('fin_settlement_lines')->whereIn('branch_id', $shopIds), ['order_id', 'sku', 'settlement_id', 'transaction_type', 'amount_description'])->orderByDesc('id')->limit(25)->get(['branch_id', 'order_id', 'sku', 'transaction_type', 'amount_description', 'amount', 'posted_date', 'settlement_id']) as $r)
            $out[] = ['kind' => 'Money line', 'shop_id' => (int) $r->branch_id, 'shop' => $sh($r->branch_id), 'what' => trim($r->transaction_type . ' · ' . $r->order_id . ' ' . $r->sku), 'more' => (string) $r->amount_description, 'date' => $r->posted_date, 'status' => $r->settlement_id, 'amount' => (float) $r->amount, 'link' => '#/settlements?shop=' . $r->branch_id];
        foreach ($all(DB::table('t_sale_refund_proposals')->whereIn('fk_id_branch', $shopIds), ['order_no', 'sku', 'refund_kind', 'status'])->orderByDesc('id')->limit(15)->get(['fk_id_branch', 'order_no', 'sku', 'refund_kind', 'amount', 'status', 'd_refund']) as $r)
            $out[] = ['kind' => 'Refund', 'shop_id' => (int) $r->fk_id_branch, 'shop' => $sh($r->fk_id_branch), 'what' => trim($r->order_no . ' · ' . $r->sku), 'more' => (string) $r->refund_kind, 'date' => $r->d_refund, 'status' => $r->status, 'amount' => (float) $r->amount, 'link' => '#/refunds'];
        foreach ($all(DB::table('tasks')->where('linked_module', 't_branches')->whereIn('linked_record_id', $shopIds), ['title', 'description', 'rule_code'])->orderByDesc('id')->limit(15)->get(['id', 'linked_record_id', 'title', 'status', 'due_at']) as $r)
            $out[] = ['kind' => 'Task', 'shop_id' => (int) $r->linked_record_id, 'shop' => $sh($r->linked_record_id), 'what' => (string) $r->title, 'more' => 'T-' . str_pad((string) $r->id, 4, '0', STR_PAD_LEFT), 'date' => substr((string) $r->due_at, 0, 10), 'status' => $r->status, 'amount' => null, 'link' => '#/task/' . $r->id];
        return $out;
    }
}
