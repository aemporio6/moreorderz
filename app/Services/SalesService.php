<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Sale lines (t_sales): intake of orders, matching to product / listing / price period, and Sales Month Confirm –
 * the only place where the cost of a sale is taken from the lots (RULES_A_SALES-32, IC-1).
 */
class SalesService
{
    /**
     * Take in order lines for one shop. Each line: order_no, d_order, sku (product SKU or the listing's marketplace SKU), qty, sale_rate,
     * optional cust_name, ship_to_*, tracking_no, dispatch_by, currency. The same order line arriving again (shop + order no + SKU) updates
     * the line instead of making a second one. Returns counts and the ids.
     */
    /** Optional fields an order file may carry onto the line (R-A_SALES-16 eBay named fields, R-A_SALES-61 bought from). */
    public const EXTRA_KEYS = ['ds_note', 'raw_csv', 'f_promoted', 'vat_amount', 'mp_tax_amount', 'tax_status', 'd_dispatched', 'bought_vendor_id', 'bought_ref', 'bought_ref_hold', 'bought_date', 'bought_qty', 'bought_rate', 'bought_total', 'bought_reason', 'bought_local'];

    public static function intake(int $branchId, array $lines, array $opt = []): array
    {
        $ent = (int) Context::ent();
        $shop = DB::table('t_branches')->where('id', $branchId)->where('fk_id_ent', $ent)->first() ?? throw new \RuntimeException('Shop not found in this company.');
        $out = ['new' => 0, 'updated' => 0, 'unmatched' => 0, 'short' => 0, 'ids' => []];
        $batch = $opt['batch'] ?? null;
        foreach ($lines as $i => $l) {
            $r = DB::transaction(function () use ($l, $i, $shop, $ent, $batch, $opt) {
                foreach (['order_no', 'd_order', 'sku', 'qty'] as $k) if (! isset($l[$k]) || $l[$k] === '') throw new \InvalidArgumentException('Line ' . ($i + 1) . ": $k is missing.");
                $qty = (int) $l['qty']; if ($qty <= 0) throw new \InvalidArgumentException('Line ' . ($i + 1) . ': quantity must be more than zero.');
                $sku = trim((string) $l['sku']); $pack = 1; $listing = null;
                /* R-H-19 resolution order: (1) the shop's listing by item id or channel SKU (pack / bundle), (2) the product SKU; (3) aliases and (4) Needs Attention follow in the import */
                $listing = DB::table('t_product_listings')->where('fk_id_ent', $ent)->where('fk_id_branch', $shop->id)->where(fn ($w) => $w->where('marketplace_sku', $sku)->orWhere('item_id', $sku))->where('f_active', 1)->first();
                $product = $listing ? DB::table('t_product_vendors')->where('id', $listing->fk_id_product)->first() : null;
                if ($listing && $product) $pack = (int) $listing->f_bundle ? 1 : max(1, (int) $listing->pack_qty);
                else { $listing = null; $product = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('SKU_VENDOR', $sku)->first(); }
                $rate = round((float) ($l['sale_rate'] ?? 0), 2); $total = round($qty * $rate, 2);
                $cur = strtoupper($l['currency'] ?? Fx::code($shop->fk_id_payout_currency, $ent));
                $period = $product ? PriceService::on((int) $product->id, (int) $shop->fk_id_marketplace, $l['d_order']) : null;
                $row = ['fk_id_ent' => $ent, 'fk_id_import' => (int) ($batch ?? 0), 'fk_id_branch' => $shop->id, 'fk_id_marketplace' => (int) $shop->fk_id_marketplace, 'fk_product_id' => $product->id ?? 0, 'order_no' => trim((string) $l['order_no']),
                    'd_order' => $l['d_order'], 'cust_name' => (string) ($l['cust_name'] ?? ''), 'cust_contacts' => (string) ($l['cust_contacts'] ?? ''), 'sku' => $sku, 'product_info' => (string) ($l['product_info'] ?? ($product->product_name_vendor ?? '')),
                    'qty' => $qty * $pack, 'sale_rate' => $pack > 1 ? round($rate / $pack, 2) : $rate, 'total_amount' => $total, 'raw_price' => $period->raw_price ?? 0, 'fk_id_price_period' => $period->id ?? null, 'f_out_of_period' => $product && ! $period ? 1 : 0,
                    'status' => 'Pending', 'sale_source' => $product ? 'active' : 'unmatched', 'fk_id_listing' => $listing->id ?? null, 'fk_id_currency' => BuyingService::currencyId($cur), 'total_amount_gbp' => Fx::toBase($total, $cur, $l['d_order'], $ent),
                    'fk_id_batch' => $batch, 'line_status' => 'OPEN', 'fulfilment_channel' => ($ch = $l['fulfilment_channel'] ?? (isset($listing->fulfilment_channel) && $listing->fulfilment_channel ? $listing->fulfilment_channel : ($shop->fulfilment_channel ?: 'SELF'))),
                    'fk_id_sell_location' => $ch === 'SELF' ? $shop->fk_id_main_location : FcLocations::sellLocation($shop, $ch),      /* R-D-87 the channel picks the selling location */
                    'tracking_no' => $l['tracking_no'] ?? null, 'ship_to_name' => $l['ship_to_name'] ?? ($l['cust_name'] ?? null), 'ship_to_phone' => $l['ship_to_phone'] ?? null, 'ship_to_address' => $l['ship_to_address'] ?? null,
                    'ship_to_city' => $l['ship_to_city'] ?? null, 'ship_to_postcode' => $l['ship_to_postcode'] ?? null, 'ship_to_country_code' => isset($l['ship_to_country_code']) ? strtoupper(substr($l['ship_to_country_code'], 0, 2)) : null,
                    'dispatch_by' => $l['dispatch_by'] ?? DispatchDeadline::compute($ent, (int) $shop->id, (string) ($l['order_time'] ?? ($l['d_order'] === date('Y-m-d') ? date('Y-m-d H:i:s') : $l['d_order'] . ' 00:00:00'))),      // R-H-24: from the file, else handling days in working days
                    'carrier_service_text' => $l['carrier_service_text'] ?? null] + array_intersect_key($l, array_flip(self::EXTRA_KEYS));      /* R-A_SALES-16 named fields, R-A_SALES-61 bought from */
                // expected cost of an own-stock line on its order date: raw, carrier, packing, where it came from; one formula for buy amount and profit (R-A_SALES-27 / 28)
                if ($product) $row = array_merge($row, SaleLines::intakeCost($product, $shop, (string) $l['d_order'], $row['qty'], (float) $row['sale_rate'], $total, $ent));
                $old = DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_id_branch', $shop->id)->where('order_no', $row['order_no'])->where('sku', $sku)->lockForUpdate()->first();
                if ($old) {
                    if ($old->status !== 'Pending' || $old->f_locked) return ['id' => (int) $old->id, 'kind' => 'locked'];
                    if ((int) $old->qty !== (int) $row['qty'] && $old->sale_source === 'active' && ($why = DispatchService::quantityBlock((int) $old->id, (int) $row['qty']))) {      // audit 24-12: picked / packed / sent already – the line stays as it is and a task says so
                        TaskEngine::open('SRC_QTY_MISMATCH', ['SALE' . $old->id, $row['qty']], "The file says {$row['qty']} instead of {$old->qty}: " . $why, ['ent' => $ent, 'module' => 't_sales', 'record_id' => (int) $old->id, 'fix_url' => '#/orders']); return ['id' => (int) $old->id, 'kind' => 'locked']; }
                    DB::table('t_sales')->where('id', $old->id)->update(array_intersect_key($row, array_flip(['qty', 'sale_rate', 'total_amount', 'total_amount_gbp', 'tracking_no', 'ship_to_name', 'ship_to_phone', 'ship_to_address', 'ship_to_city', 'ship_to_postcode', 'dispatch_by', 'fk_product_id', 'sale_source', 'fk_id_listing', 'fk_id_price_period', 'raw_price'])) + ['updated_at' => now(), 'f_edited' => 1]);
                    if ($ex = array_intersect_key($row, array_flip(self::EXTRA_KEYS))) DB::table('t_sales')->where('id', $old->id)->update($ex);
                    if ($product) DB::table('t_sales')->where('id', $old->id)->update(array_intersect_key($row, array_flip(['raw_price', 'fk_id_car_pkg_svc', 'carrier_rate', 'fk_id_packing', 'packing_rate', 'cost_source', 'fk_id_price_period', 'buy_rate', 'buy_amount', 'profit'])));
                    $id = (int) $old->id; $kind = 'updated';
                } else {
                    $id = (int) DB::table('t_sales')->insertGetId(RecordService::fillNotNull('t_sales', $row + ['created_by' => Context::userId(), 'created_at' => now()]));
                    $kind = 'new';
                }
                if (($l['postage'] ?? 0) > 0) DB::table('t_sale_charges')->updateOrInsert(['fk_id_sale' => $id, 'kind' => 'POSTAGE_CHARGED'], RecordService::fillNotNull('t_sale_charges', ['fk_id_sale' => $id, 'kind' => 'POSTAGE_CHARGED', 'fk_id_ent' => $ent, 'fk_id_branch' => $shop->id, 'order_no' => $row['order_no'], 'sku' => $sku, 'fk_id_product' => (int) $row['fk_product_id'],
                    'amount' => round((float) $l['postage'], 2), 'fk_id_currency' => $row['fk_id_currency'], 'amount_gbp' => Fx::toBase(round((float) $l['postage'], 2), $cur, $l['d_order'], $ent), 'd_charge' => $l['d_order'], 'f_estimated' => 1, 'note' => 'Postage paid by the buyer (order file)', 'created_at' => now()]));      /* R-A_SALES-16 */
                $short = 0;
                if ($product && $row['fulfilment_channel'] === 'SELF') { $old && (int) $old->qty !== (int) $row['qty'] ? DispatchService::requantity($id) : DispatchService::reserve($id); $short = (int) DB::table('wh_reservations')->where('fk_id_sale', $id)->whereNotIn('status', ['RELEASED'])->value('qty_short'); }
                if ($total <= 0 && empty($opt['no_zero_task'])) TaskEngine::open('SAL_ZERO', [$id], "Sale line with zero value: order {$row['order_no']} · $sku", ['ent' => $ent, 'module' => 't_sales', 'record_id' => $id]);
                return ['id' => $id, 'kind' => $kind, 'unmatched' => ! $product, 'short' => $short > 0];
            }, 3);      // two people on the same product in the same moment: tried again instead of an error
            $out['ids'][] = $r['id'];
            if ($r['kind'] === 'new') $out['new']++; elseif ($r['kind'] === 'updated') $out['updated']++;
            if (! empty($r['unmatched'])) $out['unmatched']++;
            if (! empty($r['short'])) $out['short']++;
        }
        $month = substr((string) ($lines[0]['d_order'] ?? date('Y-m-d')), 0, 7);
        $unm = DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->where('sale_source', 'unmatched')->where('status', 'Pending')->whereRaw("DATE_FORMAT(d_order,'%Y-%m') = ?", [$month])->count();
        $unm ? TaskEngine::open('SAL_UNMATCHED', [$branchId, $month], "$unm sale line(s) of {$shop->shop_name} $month are not matched to a product", ['ent' => $ent, 'module' => 't_branches', 'record_id' => $branchId])
             : TaskEngine::close('SAL_UNMATCHED', [$branchId, $month], 'All lines matched');
        return $out;
    }

    /** Lines of one shop and month that Confirm would work on. */
    private static function monthLines(int $ent, int $branchId, string $month)
    {
        return DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->whereRaw("DATE_FORMAT(d_order,'%Y-%m') = ?", [$month])->whereIn('status', ['Pending', 'Refunded'])->where(fn ($w) => $w->whereNull('f_locked')->orWhere('f_locked', 0))->orderBy('id');
    }

    /** What Confirm will do, before doing it: counts, the units that leave stock, lines not shipped through the tool, and shortages. */
    public static function confirmPreview(int $branchId, string $month): array
    {
        $ent = (int) Context::ent();
        $lines = self::monthLines($ent, $branchId, $month)->get();
        $shipped = StockService::systemLocation($ent, 'SHIPPED');
        $take = []; $unshipped = []; $unmatched = 0; $refunded = 0;
        foreach ($lines as $s) {
            if ($s->status === 'Refunded') { $refunded++; continue; }
            if ($s->sale_source !== 'active' || ! $s->fk_product_id) { $unmatched++; continue; }
            if (in_array($s->fulfilment_channel, ['MARKETPLACE_FC', 'THREE_PL'], true)) {      /* R-D-87 FC / 3PL lines confirm from the centre's stock */
                $fc[$s->fulfilment_channel . ':' . $s->fk_product_id] = ($fc[$s->fulfilment_channel . ':' . $s->fk_product_id] ?? 0) + (int) $s->qty; continue;
            }
            if (($s->fulfilment_channel ?: 'SELF') !== 'SELF') continue;
            $out = (int) $s->qty_shipped - (int) $s->qty_returned_unconfirmed; $never = max(0, (int) $s->qty - (int) $s->qty_shipped);      /* R-H-38: a unit returned before Confirm is not "unshipped" */
            if ($never > 0) $unshipped[] = ['id' => $s->id, 'order_no' => $s->order_no, 'sku' => $s->sku, 'qty' => $never, 'wh_status' => $s->wh_status];
            $take[$s->fk_product_id] = ($take[$s->fk_product_id] ?? ['shipped' => 0, 'unshipped' => 0]);
            $take[$s->fk_product_id]['shipped'] += max(0, $out); $take[$s->fk_product_id]['unshipped'] += $never;
        }
        $short = [];
        foreach ($take as $pid => $t) {
            $inShipped = StockService::balance((int) $pid, $shipped);
            $onShelf = StockService::available((int) $pid) + StockService::balance((int) $pid, StockService::systemLocation($ent, 'DISPATCH'))       // sellable + already picked + what these very lines have reserved
                + (int) DB::table('wh_reservations')->where('fk_id_product', $pid)->whereIn('status', ['OPEN', 'ALLOCATED'])->sum(DB::raw('qty - COALESCE(qty_picked,0)'));
            if ($t['shipped'] > $inShipped || $t['unshipped'] > $onShelf) {
                $p = DB::table('t_product_vendors')->where('id', $pid)->first(['SKU_VENDOR', 'product_name_vendor']);
                $short[] = ['product' => (int) $pid, 'sku' => $p->SKU_VENDOR, 'name' => $p->product_name_vendor, 'in_stock' => $inShipped + $onShelf, 'needed' => $t['shipped'] + $t['unshipped']];
            }
        }
        foreach ($fc ?? [] as $k => $need) { [$ch, $pid] = explode(':', $k); $have = FcLocations::units($branchId, $ch, (int) $pid);
            if ($need > $have) { $p = DB::table('t_product_vendors')->where('id', $pid)->first(['SKU_VENDOR', 'product_name_vendor']); $short[] = ['product' => (int) $pid, 'sku' => $p->SKU_VENDOR, 'name' => $p->product_name_vendor, 'in_stock' => $have, 'needed' => $need, 'where' => $ch === 'MARKETPLACE_FC' ? 'fulfilment centre' : '3PL']; } }
        $pending = $lines->where('status', 'Pending');
        return ['month' => $month, 'lines' => $lines->count(), 'to_confirm' => $pending->count(), 'refunded_kept' => $refunded, 'unmatched' => $unmatched, 'units_out' => array_sum(array_map(fn ($t) => $t['shipped'] + $t['unshipped'], $take)),
            'sales_total' => round((float) $pending->sum('total_amount_gbp'), 2), 'unshipped' => $unshipped, 'shortages' => $short, 'already_confirmed' => $lines->isEmpty() && DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->whereRaw("DATE_FORMAT(d_order,'%Y-%m') = ?", [$month])->where('status', 'Confirmed')->exists()];
    }

    /**
     * Confirm the sales of one shop and month, all or nothing. Stock lines take their units out of SHIPPED (oldest lot first, owner rule),
     * which books the cost of sale; revenue is booked against the marketplace receivable of the shop. Lines that never went through
     * pick / pack / handover are booked as shipped now when $bookUnshipped is true (setting WH_UNSHIPPED_AT_CONFIRM), else Confirm is refused.
     */
    public static function confirmMonth(int $branchId, string $month, bool $bookUnshipped = false): array
    {
        $ent = (int) Context::ent();
        $pre = self::confirmPreview($branchId, $month);
        if ($pre['already_confirmed']) throw new \RuntimeException('This month is already confirmed.');
        if ($pre['lines'] === 0) throw new \RuntimeException('There are no sale lines to confirm in this month.');
        if ($why = RefundProposals::confirmBlock($branchId, $month)) throw new \RuntimeException($why);      // open refund proposals block Confirm (R-A_SALES-86)
        if ($why = Fulfilment::confirmBlock($branchId, $month)) throw new \RuntimeException($why);      // a daily fulfilment order without its sale price blocks Confirm (R-A_SALES-75)
        $shop = DB::table('t_branches')->where('id', $branchId)->first();
        if ($pre['shortages']) {
            foreach ($pre['shortages'] as $sh) TaskEngine::open('SAL_STOCK_SHORT', [$sh['sku'], $branchId . '-' . $month], "Not enough stock to confirm $month of {$shop->shop_name}: {$sh['sku']} needs {$sh['needed']}, has {$sh['in_stock']}", ['ent' => $ent, 'module' => 't_product_vendors', 'record_id' => $sh['product']]);
            throw new \RuntimeException('Not enough stock for ' . count($pre['shortages']) . ' product(s). Nothing was confirmed.');
        }
        $mode = Choices::get('WH_UNSHIPPED_AT_CONFIRM', $ent, $branchId);
        if ($pre['unshipped'] && ! $bookUnshipped && $mode !== 'AUTO') {
            TaskEngine::open('WH_UNSHIPPED_LINES', [$branchId . '-' . $month], count($pre['unshipped']) . " own-stock line(s) of {$shop->shop_name} $month have no shipment in the tool", ['ent' => $ent, 'module' => 't_branches', 'record_id' => $branchId]);
            throw new \RuntimeException(count($pre['unshipped']) . ' line(s) were not shipped through the tool. Choose "Book as shipped now" to confirm them, or ship them first.');
        }
        if (Ledger::periodLocked($ent, $month) && Choices::get('LATE_LINES_LOCKED_MONTH', $ent, $branchId) === 'REFUSE') {
            TaskEngine::open('WH_UNSHIPPED_LINES', ['late-' . $branchId . '-' . $month], "{$pre['lines']} sale line(s) of {$shop->shop_name} are dated in $month, which is locked – decide what to do with them", ['ent' => $ent, 'module' => 't_branches', 'record_id' => $branchId]);
            throw new \RuntimeException("Month $month is locked and the company's choice is not to book late lines forward. The Owner can change this under Settings › Choices.");
        }
        $res = DB::transaction(function () use ($ent, $branchId, $month, $shop) {
            $shipped = StockService::systemLocation($ent, 'SHIPPED'); $end = date('Y-m-t', strtotime($month . '-01'));
            // a late line of a locked month is booked forward, dated today; the locked month itself never changes (R-FIN-47)
            $postDate = Ledger::periodLocked($ent, $month) ? date('Y-m-d') : min($end, date('Y-m-d'));
            $n = 0; $units = 0; $cogs = 0.0; $revenue = 0.0; $backfilled = 0;
            $todo = self::monthLines($ent, $branchId, $month)->lockForUpdate()->get(); if ($todo->isEmpty()) throw new \RuntimeException('This month is already confirmed.');      // audit 24-12: two people pressed Confirm in the same moment
            foreach ($todo as $s) {
                $upd = ['f_locked' => 1, 'd_confirmed' => now(), 'confirmed_by' => Context::userId(), 'updated_at' => now()];
                if ($s->status === 'Pending') {
                    $upd['status'] = 'Confirmed'; $revenue += (float) $s->total_amount_gbp; $n++;
                    if ($s->sale_source === 'active' && $s->fk_product_id && ($s->fulfilment_channel ?: 'SELF') === 'SELF' && ($comps = Bundles::of($s))) {      /* R-H-19 a bundle: each component leaves stock, cost = Σ */
                        $r = DB::table('wh_reservations')->where('fk_id_sale', $s->id)->orderByDesc('id')->first(); $own = ($r->fk_id_owner_seg ?? 0) ?: null;
                        $cost = Bundles::confirm($ent, $s, $comps, $shipped, $own, $postDate, fn ($pid, $q) => self::shelfBins($pid, $ent, $q));
                        $upd += ['f_stock_deducted' => 1, 'cost_gbp' => $cost, 'buy_amount' => $cost, 'buy_rate' => $s->qty > 0 ? round($cost / $s->qty, 2) : 0, 'cost_source' => 'lots', 'profit' => round((float) $s->total_amount_gbp - $cost, 2), 'wh_status' => 'CONFIRMED', 'qty_shipped' => (int) $s->qty];
                        $units += (int) $s->qty; $cogs += $cost;
                    } elseif ($s->sale_source === 'active' && $s->fk_product_id && in_array($s->fulfilment_channel, ['MARKETPLACE_FC', 'THREE_PL'], true)) {      /* R-D-87 from the centre's lots */
                        $own = DispatchService::ownerRule($s); $cost = FcLocations::consume($ent, $s, (int) $s->qty, $own, $postDate);
                        $upd += ['f_stock_deducted' => 1, 'cost_gbp' => $cost, 'buy_amount' => $cost, 'buy_rate' => $s->qty > 0 ? round($cost / $s->qty, 2) : 0, 'cost_source' => 'lots', 'profit' => round((float) $s->total_amount_gbp - $cost, 2)];
                        $units += (int) $s->qty; $cogs += $cost;
                    } elseif ($s->sale_source === 'active' && $s->fk_product_id && ($s->fulfilment_channel ?: 'SELF') === 'SELF') {
                        $r = DB::table('wh_reservations')->where('fk_id_sale', $s->id)->orderByDesc('id')->first();
                        $rule = ['rule' => ($r->owner_rule ?? 'POOL') === 'PRIVATE' ? 'PRIVATE' : 'POOL', 'owner' => ($r->fk_id_owner_seg ?? 0) ?: null];
                        $ret = (int) $s->qty_returned_unconfirmed; $miss = max(0, (int) $s->qty - (int) $s->qty_shipped);      /* R-H-37 / 38: backfill only what never shipped; units returned before Confirm are not consumed */
                        if ($miss > 0) {      // shipped outside the tool: book it as shipped now, from the shelf (or from Dispatch when already picked)
                            foreach (DB::table('wh_reservations')->where('fk_id_sale', $s->id)->whereIn('status', ['OPEN', 'ALLOCATED', 'PICKED'])->get() as $x) {
                                DB::table('wh_pick_task_lines')->where('fk_id_reservation', $x->id)->where('line_status', 'OPEN')->update(['line_status' => 'CANCELLED']);
                                DB::table('wh_reservations')->where('id', $x->id)->update(['status' => 'SHIPPED', 'release_reason' => 'Booked as shipped at Month Confirm', 'updated_at' => now()]);
                            }
                            foreach (self::shelfBins((int) $s->fk_product_id, $ent, $miss) as [$loc, $q]) StockService::transfer($ent, (int) $s->fk_product_id, $q, $loc, $shipped, 'Backfill at Month Confirm', $rule + ['source_type' => 'SHIP', 'source_id' => $s->id]);
                            $upd['f_ship_backfill'] = 1; $upd['qty_shipped'] = (int) $s->qty_shipped + $miss; $backfilled++;
                        }
                        $take = max(0, (int) $s->qty - $ret);      /* exactly the shipped-awaiting qty */
                        if (Choices::get('STOCK_COST_LAYER', $ent, (int) $s->fk_id_branch) === 'FIFO_AT_CONFIRM' && $take > 0) StockService::swapToFifo($ent, (int) $s->fk_product_id, $take, $shipped, $rule['owner']);   // two layers: the oldest lots are the ones sold
                        $c = $take > 0 ? StockService::consumeForSale($ent, (int) $s->id, (int) $s->fk_product_id, $take, $shipped, $rule['owner'], ['date' => $postDate]) : ['cost' => 0.0];
                        $upd += ['f_stock_deducted' => 1, 'cost_gbp' => $c['cost'], 'buy_amount' => $c['cost'], 'buy_rate' => $take > 0 ? round($c['cost'] / $take, 2) : 0, 'cost_source' => 'lots', 'profit' => round((float) $s->total_amount_gbp - $c['cost'], 2), 'wh_status' => 'CONFIRMED'];
                        $units += $take; $cogs += $c['cost'];
                    } else {
                        $upd += ['f_stock_deducted' => 0, 'profit' => $s->sale_source === 'active' ? (float) $s->total_amount_gbp : 0];
                    }
                }
                elseif ($s->status === 'Refunded') {
                    // a refunded line keeps its status; what is left of its total is revenue; its units leave stock unless the item came back (full refund, loss without the product)
                    $revenue += (float) $s->total_amount_gbp;
                    if (SaleLines::takesStock($s) && ($s->fulfilment_channel ?: 'SELF') === 'SELF') {
                        $r = DB::table('wh_reservations')->where('fk_id_sale', $s->id)->orderByDesc('id')->first();
                        $rule = ['rule' => ($r->owner_rule ?? 'POOL') === 'PRIVATE' ? 'PRIVATE' : 'POOL', 'owner' => ($r->fk_id_owner_seg ?? 0) ?: null];
                        $miss = (int) $s->qty - max(0, (int) $s->qty_shipped - (int) $s->qty_returned_unconfirmed);
                        if ($miss > 0) { DB::table('wh_reservations')->where('fk_id_sale', $s->id)->whereIn('status', ['OPEN', 'ALLOCATED', 'PICKED'])->update(['status' => 'SHIPPED', 'release_reason' => 'Booked as shipped at Month Confirm', 'updated_at' => now()]);
                            foreach (self::shelfBins((int) $s->fk_product_id, $ent, $miss) as [$loc, $q]) StockService::transfer($ent, (int) $s->fk_product_id, $q, $loc, $shipped, 'Backfill at Month Confirm', $rule + ['source_type' => 'SHIP', 'source_id' => $s->id]);
                            $upd['qty_shipped'] = (int) $s->qty_shipped + $miss; }
                        $lost = (float) $s->total_amount <= 0 && str_contains((string) $s->refund_loss_nature, 'Product');      // a full refund where the product is lost: consumed and marked as a write-off in the lot ledger (R-A_SALES-33)
                        $c = StockService::consumeForSale($ent, (int) $s->id, (int) $s->fk_product_id, (int) $s->qty, $shipped, $rule['owner'], ['date' => $postDate] + ($lost ? ['reason' => 'WRITE_OFF'] : []));
                        $upd += ['f_stock_deducted' => 1, 'cost_gbp' => $c['cost'], 'wh_status' => 'SHIPPED']; $units += (int) $s->qty; $cogs += $c['cost'];
                    } else $upd += ['f_stock_deducted' => 0];
                }
                DB::table('t_sales')->where('id', $s->id)->update($upd);
            }
            $revenue = round($revenue, 2);
            if ($revenue > 0) Ledger::post($ent, $postDate, 'SALE_CONFIRM', $branchId, [['account' => '1100', 'debit' => $revenue, 'ref_id' => $branchId], ['account' => '4000', 'credit' => $revenue, 'ref_id' => $branchId]], ['memo' => "Sales {$shop->shop_name} $month"]);
            SalesReports::syncShares();      // the VA share of each batch is saved as it stands at Confirm
            // the import batches of this shop + month leave the Pending list once none of their lines is open
            [$yy, $mm] = array_map('intval', explode('-', $month));
            foreach (DB::table('t_sale_imports')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->where('period_year', $yy)->where('period_month', $mm)->where('status', '<>', 'Confirmed')->get() as $b) {
                $open = DB::table('t_sales')->where('fk_id_import', $b->id)->where('status', 'Pending')->where(fn ($w) => $w->whereNull('f_locked')->orWhere('f_locked', 0))->exists();
                DB::table('t_sale_imports')->where('id', $b->id)->update(['status' => $open ? 'Partially Confirmed' : 'Confirmed', 'confirmed_at' => now(), 'confirmed_by' => Context::userId(), 'confirmed_by_name' => (string) (DB::table('t_users')->where('id', Context::userId())->value('display_name') ?? ''), 'updated_at' => now()]);
            }
            Audit::log('t_branches', $branchId, 'LOCK', ['month' => $month, 'lines' => $n, 'units' => $units, 'sales' => $revenue, 'cost' => round($cogs, 2)], 'Sales Month Confirm', $ent);
            TaskEngine::close('WH_UNSHIPPED_LINES', [$branchId . '-' . $month], 'Confirmed');
            EventBus::fire('SALE_MONTH_CONFIRMED', 't_branches', $branchId, ['month' => $month, 'lines' => $n, 'units' => $units, 'sales' => $revenue, 'cost' => round($cogs, 2)], $ent);
            return ['lines' => $n, 'units' => $units, 'sales' => $revenue, 'cost' => round($cogs, 2), 'profit_before_fees' => round($revenue - $cogs, 2), 'backfilled' => $backfilled];
        });
        if ($b = SettlementService::bookAtConfirm($ent, $branchId, $month)) $res['refunds_booked'] = $b;      // owner 19-12: part refunds accepted before Confirm are booked now, as adjustments
        SalesWatch::tasks($ent);      // tasks whose problem ended with this Confirm close at once (SAL_STOCK_SHORT …)
        return $res;
    }

    /** What an unlock of a confirmed shop + month would undo (for the question on the screen). */
    public static function unlockInfo(int $branchId, string $month): array
    {
        $ent = (int) Context::ent(); $q = DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->whereRaw("DATE_FORMAT(d_order,'%Y-%m') = ?", [$month])->where('f_locked', 1)->where('sale_source', '<>', 'history');
        $closed = Ledger::periodLocked($ent, $month) || ((CloseService::run($ent, $branchId, $month)->status ?? '') === 'LOCKED');
        return ['month' => $month, 'month_name' => date('F Y', strtotime($month . '-01')), 'lines' => (clone $q)->count(), 'deducted' => (clone $q)->where('f_stock_deducted', 1)->count(), 'units' => (int) (clone $q)->where('f_stock_deducted', 1)->sum('qty'), 'closed' => $closed,
            'text' => $closed ? 'This month is closed in Month Close, so it can no longer be unlocked. Corrections go into the next open month.' : null];
    }

    /**
     * Owner unlock of a confirmed shop + month (R-A_SALES-34): needs a reason, keeps a version of every line, puts the units back where Confirm took them
     * (the shipped place of their own lot, cost of sale reversed), reverses the revenue journal, and the lines are Pending again. Refused when the month is closed.
     */
    public static function unlockMonth(int $branchId, string $month, string $reason, ?object $u): array
    {
        Perm::need($u, 'orders.saleUnlock'); $reason = trim($reason); $ent = (int) Context::ent();
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) throw new \InvalidArgumentException('Choose the month.');
        if (mb_strlen($reason) < 3) throw new \InvalidArgumentException('Write the reason for the unlock.');
        $shop = DB::table('t_branches')->where('id', $branchId)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Shop not found.');
        $info = self::unlockInfo($branchId, $month);
        if ($info['closed']) throw new \InvalidArgumentException($info['text']);
        if (! $info['lines']) throw new \InvalidArgumentException('Nothing of this month is confirmed.');
        return DB::transaction(function () use ($ent, $branchId, $month, $reason, $u, $shop) {
            $shipped = StockService::systemLocation($ent, 'SHIPPED'); $n = 0; $units = 0; $cost = 0.0; $key = uniqid('u'); $who = $u ? ($u->display_name ?: $u->login_id) : 'system';
            foreach (DB::table('t_sales')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->whereRaw("DATE_FORMAT(d_order,'%Y-%m') = ?", [$month])->where('f_locked', 1)->where('sale_source', '<>', 'history')->lockForUpdate()->get() as $s) {
                DB::table('imp_batch_effects')->insert(['fk_id_batch' => (int) $s->fk_id_import, 'table_name' => 't_sales', 'record_id' => $s->id, 'effect' => 'UPDATE', 'before_json' => json_encode((array) $s)]);      // the version before the unlock
                $upd = ['f_locked' => 0, 'd_confirmed' => null, 'confirmed_by' => null, 'updated_at' => now()];
                if ((int) $s->f_stock_deducted) {
                    $out = (int) DB::table('fin_lot_consumption')->where('fk_id_sale', $s->id)->sum('qty');      // consumed minus what already came back
                    if ($out > 0) { $r = StockService::returnIn($ent, (int) $s->id, $out, 'SELLABLE', $shipped); $units += $out; $cost += (float) $r['cost_back']; }
                    $upd += ['f_stock_deducted' => 0, 'wh_status' => 'SHIPPED'];
                }
                if ($s->status === 'Confirmed') $upd['status'] = 'Pending';
                DB::table('t_sales')->where('id', $s->id)->update($upd); $n++;
                History::sale(['fk_id_sale' => $s->id, 'save_key' => $key, 'action' => 'Unlock', 'field_name' => 'status', 'field_label' => 'Status', 'old_value' => $s->status . ' (locked)', 'new_value' => ($upd['status'] ?? $s->status) . ' – unlocked: ' . mb_substr($reason, 0, 180), 'fk_id_user' => $u->id ?? null, 'changed_by' => $who, 'changed_at' => now()]);
            }
            // the revenue journal(s) of this shop + month are reversed
            foreach (DB::table('gl_journals')->where('fk_id_ent', $ent)->where('source_type', 'SALE_CONFIRM')->where('source_id', $branchId)->where('memo', "Sales {$shop->shop_name} $month")->whereNull('reversed_by_id')->whereNull('reverses_id')->pluck('id') as $j) Ledger::reverse((int) $j, null, "Unlock of sales {$shop->shop_name} $month: " . mb_substr($reason, 0, 120));
            [$yy, $mm] = array_map('intval', explode('-', $month));
            DB::table('t_sale_imports')->where('fk_id_ent', $ent)->where('fk_id_branch', $branchId)->where('period_year', $yy)->where('period_month', $mm)->update(['status' => 'Pending', 'confirmed_at' => null, 'confirmed_by' => null, 'confirmed_by_name' => '', 'updated_at' => now()]);
            Audit::log('t_branches', $branchId, 'UNLOCK', ['month' => $month, 'lines' => $n, 'units_back' => $units, 'cost_back' => round($cost, 2)], $reason, $ent);
            EventBus::fire('SALE_MONTH_UNCONFIRMED', 't_branches', $branchId, ['month' => $month, 'lines' => $n, 'units' => $units, 'reason' => $reason], $ent);
            return ['message' => "Unlocked: $n line(s) of " . date('F Y', strtotime($month . '-01')) . ' are Pending again' . ($units ? ", $units unit(s) are back in stock." : '.'), 'lines' => $n, 'units' => $units, 'cost_back' => round($cost, 2)];
        });
    }

    /** Bins to take $qty units from for a backfill: Dispatch first (already picked), then sellable shelves in walking order. */
    private static function shelfBins(int $productId, int $ent, int $qty): array
    {
        $out = []; $left = $qty;
        $rows = DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')->where('l.fk_id_product', $productId)->where('l.company_id', $ent)->where('b.qty', '>', 0)
            ->where(fn ($w) => $w->where('c.kind', 'DISPATCH')->orWhere(fn ($x) => $x->where(fn ($y) => $y->whereNull('c.kind')->orWhereNotIn('c.kind', ['DAMAGED', 'RETURNS', 'PRODUCTION', 'TRANSIT', 'WRITTEN_OFF', 'QUARANTINE', 'MISSING', 'SUPPLIER', 'CUSTOMER', 'SHIPPED', 'RECEIVING']))->where(fn ($y) => $y->whereNull('c.f_sellable')->orWhere('c.f_sellable', 1))))
            ->groupBy('b.fk_id_location', 'c.kind', 'c.pick_seq')->orderByRaw("c.kind = 'DISPATCH' DESC")->orderByRaw('c.pick_seq IS NULL, c.pick_seq')->get(['b.fk_id_location as loc', DB::raw('SUM(b.qty) as qty')]);
        foreach ($rows as $r) { if ($left <= 0) break; $t = min($left, (int) $r->qty); $out[] = [(int) $r->loc, $t]; $left -= $t; }
        if ($left > 0) throw new \RuntimeException('Not enough stock on the shelves to book the unshipped lines.');
        return $out;
    }
}
