<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The only writer of stock (PHASE_03). Stock is a ledger of movements, never a typed number:
 *   t_stock_movements  one line per change (product, signed qty, location, lot, owner, unit cost, source)
 *   fin_lots           units received together, with landed cost, owner, date, visibility (POOL / PRIVATE)
 *   fin_lot_balances   where the units of a lot are now (lot × location)
 * t_product_vendors.stock is a cache = sum of the balances, written here in the same transaction.
 * Every method runs in one transaction and locks the balance rows it changes, so two people can never take the same unit.
 */
class StockService
{
    /** Movement types that never change value in the ledger accounts (a move between places of the same owner). */
    public const NOT_SELLABLE = ['FBA', 'DAMAGED', 'RETURNS', 'PRODUCTION', 'TRANSIT', 'WRITTEN_OFF', 'QUARANTINE', 'MISSING', 'SUPPLIER', 'CUSTOMER', 'SHIPPED', 'DISPATCH', 'RECEIVING'];

    /**
     * Receive units: one lot per line. Called by GRN post (step 3) and by the opening stock entry.
     * $lines: product, qty, location, unit_cost; optional owner, visibility, received_date, damaged_qty, po_id, cycle_id.
     * $opt: lot_source (GRN / OPENING / MANUAL …), contra = ledger account credited (default 3000 for OPENING, 1210 else), post = false to skip the journal.
     */
    public static function receive(int $ent, array $lines, string $sourceType, ?int $sourceId, array $opt = []): array
    {
        return DB::transaction(function () use ($ent, $lines, $sourceType, $sourceId, $opt) {
            $lotIds = []; $value = 0.0;
            $lotSource = $opt['lot_source'] ?? 'GRN';
            foreach ($lines as $l) {
                $qty = (int) $l['qty']; $dmg = (int) ($l['damaged_qty'] ?? 0);
                if ($qty <= 0) throw new \InvalidArgumentException('Received quantity must be more than zero.');
                if ($dmg < 0 || $dmg > $qty) throw new \InvalidArgumentException('Damaged quantity cannot be more than the received quantity.');
                $p = self::product((int) $l['product'], $ent);
                self::location((int) $l['location'], $ent);
                $cost = round((float) $l['unit_cost'], 4);
                if ($cost < 0) throw new \InvalidArgumentException('Unit cost cannot be negative.');
                $date = $l['received_date'] ?? date('Y-m-d');
                $lotId = DB::table('fin_lots')->insertGetId([
                    'company_id' => $ent, 'sku' => (string) $p->SKU_VENDOR, 'po_id' => $l['po_id'] ?? null, 'source' => $lotSource, 'source_id' => $sourceId,
                    'received_date' => $date, 'qty' => $qty, 'qty_left' => $qty, 'unit_cost_gbp' => $cost, 'created_at' => now(),
                    'lot_code' => Numbering::next('LOT', $ent, $date), 'fk_id_product' => $p->id, 'fk_id_owner' => $l['owner'] ?? null,
                    'fk_id_cycle' => $l['cycle_id'] ?? null, 'landed_status' => $l['landed_status'] ?? 'PROVISIONAL',
                    'visibility' => $l['visibility'] ?? ProductVisibility::lotDefault((int) $p->id, isset($l['location']) ? (int) $l['location'] : null) ?? (($p->e_product_type ?? 'pool') === 'private' ? 'PRIVATE' : 'POOL'),      // R-D-20
                ]);
                FxLock::lockLots($lotId);      // owner 10-12: the batch keeps the rate of its own day
                $good = $qty - $dmg;
                if ($good > 0) {
                    self::addBalance($lotId, (int) $l['location'], $good);
                    self::move($ent, $p->id, 'purchase_in', $good, (int) $l['location'], $lotId, $l['owner'] ?? null, $cost, $sourceType, $sourceId);
                }
                if ($dmg > 0) {
                    $dl = self::systemLocation($ent, 'DAMAGED');
                    self::addBalance($lotId, $dl, $dmg);
                    self::move($ent, $p->id, 'damaged', $dmg, $dl, $lotId, $l['owner'] ?? null, $cost, $sourceType, $sourceId, 'Arrived damaged');
                    TaskEngine::open('SRC_GRN_SHORT', $sourceType === 'GRN' && $sourceId ? CycleAlerts::key('SRC_GRN_SHORT', (int) $sourceId) : [$sourceId ?? 0], "Damaged on arrival – claim from the supplier: $dmg × {$p->SKU_VENDOR}", ['ent' => $ent, 'module' => 'fin_lots', 'record_id' => $lotId, 'amount' => round($dmg * $cost, 2)]);
                }
                self::refreshCache($p->id);
                $lotIds[] = $lotId; $value += $qty * $cost;
            }
            $value = round($value, 2);
            if ($value > 0 && ($opt['post'] ?? true)) {
                $contra = $opt['contra'] ?? ($lotSource === 'OPENING' ? '3000' : '1210');
                Ledger::post($ent, $lines[0]['received_date'] ?? date('Y-m-d'), $sourceType, $sourceId, [
                    ['account' => '1200', 'debit' => $value], ['account' => $contra, 'credit' => $value, 'ref_id' => $opt['contra_ref'] ?? null],
                ], ['memo' => 'Stock received', 'allow_no_ref' => true]);
            }
            EventBus::fire('GRN_POSTED', $sourceType === 'GRN' ? 't_src_grn' : 'fin_lots', $sourceId ?? $lotIds[0], ['lots' => $lotIds, 'value' => $value, 'source' => $lotSource], $ent);
            return ['lots' => $lotIds, 'value' => $value];
        });
    }

    /** Move units between two locations: oldest lots first, the lot and its cost travel with the units. */
    public static function transfer(int $ent, int $productId, int $qty, int $fromLoc, int $toLoc, ?string $reason = null, array $opt = []): array
    {
        if ($qty <= 0) throw new \InvalidArgumentException('Quantity must be more than zero.');
        if ($fromLoc === $toLoc) throw new \InvalidArgumentException('Choose two different locations.');
        return DB::transaction(function () use ($ent, $productId, $qty, $fromLoc, $toLoc, $reason, $opt) {
            $p = self::product($productId, $ent);
            self::location($toLoc, $ent);
            $picks = self::pick($productId, $fromLoc, $qty, $opt['owner'] ?? null, $opt['rule'] ?? null, isset($opt['lot']) ? (int) $opt['lot'] : null);      // 'lot' = only that lot (a two-step transfer keeps the lots picked)      // rule POOL / PRIVATE for units leaving the shelf for a sale
            $pair = null; $out = [];
            foreach ($picks as $pk) {
                self::addBalance($pk['lot'], $fromLoc, -$pk['qty']);
                self::addBalance($pk['lot'], $toLoc, $pk['qty']);
                $a = self::move($ent, $productId, $opt['type_out'] ?? 'transfer_out', -$pk['qty'], $fromLoc, $pk['lot'], $pk['owner'], $pk['cost'], $opt['source_type'] ?? 'TRANSFER', $opt['source_id'] ?? null, $reason);
                $pair ??= $a;
                $b = self::move($ent, $productId, $opt['type_in'] ?? 'transfer_in', $pk['qty'], $toLoc, $pk['lot'], $pk['owner'], $pk['cost'], $opt['source_type'] ?? 'TRANSFER', $opt['source_id'] ?? null, $reason, $pair);
                DB::table('t_stock_movements')->where('id', $a)->update(['pair_id' => $pair]);
                $out[] = ['lot' => $pk['lot'], 'qty' => $pk['qty']];
            }
            self::refreshCache($productId);
            EventBus::fire('STOCK_TRANSFERRED', 't_product_vendors', $productId, ['qty' => $qty, 'from' => $fromLoc, 'to' => $toLoc], $ent);
            return $out;
        });
    }

    /**
     * Take units for a confirmed sale: FIFO by received date, then lot id. A PRIVATE rule takes only that owner's lots;
     * POOL takes pool lots. Writes sale_out lines and the consumption rows that carry cost and owner to Finance.
     * Refuses when there is not enough stock at the location. Returns ['cost' => total, 'rows' => [...]].
     */
    public static function consumeForSale(int $ent, int $saleId, int $productId, int $qty, int $locId, ?int $privateOwner = null, array $opt = []): array
    {
        if ($qty <= 0) throw new \InvalidArgumentException('Quantity must be more than zero.');
        return DB::transaction(function () use ($ent, $saleId, $productId, $qty, $locId, $privateOwner, $opt) {
            $p = self::product($productId, $ent);
            $picks = self::pick($productId, $locId, $qty, $privateOwner, $privateOwner ? 'PRIVATE' : 'POOL');
            $date = $opt['date'] ?? date('Y-m-d'); $total = 0.0; $rows = [];
            foreach ($picks as $pk) {
                self::addBalance($pk['lot'], $locId, -$pk['qty']);
                DB::table('fin_lots')->where('id', $pk['lot'])->decrement('qty_left', $pk['qty']);
                $mv = self::move($ent, $productId, 'sale_out', -$pk['qty'], $locId, $pk['lot'], $pk['owner'], $pk['cost'], 'SALE', $saleId);
                DB::table('fin_lot_consumption')->insert([
                    'period_id' => (int) ($opt['period_id'] ?? 0), 'settlement_line_id' => (int) ($opt['settlement_line_id'] ?? 0), 'lot_id' => $pk['lot'], 'sku' => (string) $p->SKU_VENDOR,
                    'qty' => $pk['qty'], 'unit_cost_gbp' => $pk['cost'], 'fk_id_sale' => $saleId, 'fk_id_owner' => $pk['owner'], 'fk_id_movement' => $mv, 'consumed_on' => $date, 'reason' => $opt['reason'] ?? 'SALE',
                ]);
                $total += $pk['qty'] * $pk['cost'];
                $rows[] = ['lot' => $pk['lot'], 'qty' => $pk['qty'], 'unit_cost' => $pk['cost'], 'owner' => $pk['owner']];
                EventBus::fire('STOCK_CONSUMED', 'fin_lots', $pk['lot'], ['sale' => $saleId, 'qty' => $pk['qty'], 'left' => (int) DB::table('fin_lots')->where('id', $pk['lot'])->value('qty_left')], $ent);
            }
            self::refreshCache($productId);
            $total = round($total, 2);
            if ($total > 0 && ($opt['post'] ?? true)) {      // cost of goods sold leaves the stock account in the same transaction
                Ledger::post($ent, $date, 'SALE_CONFIRM', $saleId, [['account' => '5000', 'debit' => $total], ['account' => '1200', 'credit' => $total]], ['memo' => "Cost of sale " . (DB::table('t_sales')->where('id', $saleId)->value('order_no') ?: 'no. ' . $saleId) . " ({$p->SKU_VENDOR})"]);
            }
            return ['cost' => $total, 'rows' => $rows];
        });
    }

    /**
     * Two layers (choice STOCK_COST_LAYER = FIFO_AT_CONFIRM): before a sale is booked from the shipped place, the oldest lots of the product
     * (by the shop's owner rule, wherever they stand) take the place of the lots that were picked. Physically nothing moves: every place keeps
     * the same number of units of the product, every lot keeps its quantity – only which lot is where swaps (spec R-H-1 / D-W1).
     * Returns the number of units swapped.
     */
    public static function swapToFifo(int $ent, int $productId, int $qty, int $shippedLoc, ?int $privateOwner = null): int
    {
        return DB::transaction(function () use ($ent, $productId, $qty, $shippedLoc, $privateOwner) {
            $rule = $privateOwner ? 'PRIVATE' : 'POOL';
            $all = DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')
                ->where('l.fk_id_product', $productId)->where('b.qty', '>', 0)->where(fn ($w) => $w->where('c.f_sellable', 1)->orWhere('b.fk_id_location', $shippedLoc))
                ->when($rule === 'PRIVATE', fn ($q) => $q->where('l.fk_id_owner', $privateOwner))
                ->when($rule === 'POOL', fn ($q) => $q->where(fn ($w) => $w->where('l.visibility', 'POOL')->orWhereNull('l.fk_id_owner')))
                ->orderBy('l.received_date')->orderBy('l.id')->lockForUpdate()->get(['b.fk_id_lot as lot', 'b.fk_id_location as loc', 'b.qty']);
            // the lots FIFO would sell, and how many of each
            $want = []; $left = $qty;
            foreach ($all->groupBy('lot') as $lot => $rows) { if ($left <= 0) break; $t = min($left, (int) $rows->sum('qty')); $want[(int) $lot] = $t; $left -= $t; }
            $here = $all->where('loc', $shippedLoc)->mapWithKeys(fn ($r) => [(int) $r->lot => (int) $r->qty])->all();
            // lots at the shipped place that FIFO would not sell (yet) give their place to FIFO lots standing elsewhere
            $give = []; $need = [];
            $toUse = $qty;
            foreach ($want as $lot => $n) { $at = min($n, $here[$lot] ?? 0); $here[$lot] = ($here[$lot] ?? 0) - $at; $toUse -= $at; if ($n - $at > 0) $need[$lot] = $n - $at; }
            foreach ($here as $lot => $n) if ($n > 0) $give[$lot] = $n;
            $swapped = 0;
            foreach ($need as $lotIn => $n) {
                $elsewhere = $all->where('lot', $lotIn)->where('loc', '!=', $shippedLoc)->values();
                foreach ($elsewhere as $e) {
                    while ($n > 0 && (int) $e->qty > 0 && $give) {
                        $lotOut = array_key_first($give); $k = min($n, (int) $e->qty, $give[$lotOut]);
                        self::addBalance($lotIn, (int) $e->loc, -$k); self::addBalance($lotIn, $shippedLoc, $k);
                        self::addBalance($lotOut, $shippedLoc, -$k); self::addBalance($lotOut, (int) $e->loc, $k);
                        $n -= $k; $e->qty -= $k; $give[$lotOut] -= $k; if ($give[$lotOut] <= 0) unset($give[$lotOut]); $swapped += $k;
                    }
                }
            }
            if ($swapped) { self::refreshCache($productId); Audit::log('fin_lots', 0, 'UPDATE', ['product' => $productId, 'units_swapped' => $swapped, 'rule' => 'FIFO at Month confirm'], 'Two-layer stock: oldest lots booked', $ent); }
            return $swapped;
        });
    }

    /** A return booked as received: the units go back into the lot they came from, at the location for their condition. */
    public static function returnIn(int $ent, int $saleId, int $qty, string $condition = 'SELLABLE', ?int $toLoc = null): array
    {
        if ($qty <= 0) throw new \InvalidArgumentException('Quantity must be more than zero.');
        return DB::transaction(function () use ($ent, $saleId, $qty, $condition, $toLoc) {
            $cons = DB::table('fin_lot_consumption')->where('fk_id_sale', $saleId)->whereNull('fk_id_reverses')->orderByDesc('id')->lockForUpdate()->get();   // newest consumption first
            $back = (int) abs(DB::table('fin_lot_consumption')->where('fk_id_sale', $saleId)->whereNotNull('fk_id_reverses')->lockForUpdate()->sum('qty'));
            $sold = (int) $cons->sum('qty');
            if ($qty > $sold - $back) throw new \RuntimeException('Only ' . ($sold - $back) . ' unit(s) of this sale can still come back.');
            $kinds = ['SELLABLE' => null, 'DAMAGED' => 'DAMAGED', 'MISSING' => 'WRITTEN_OFF', 'QUARANTINE' => 'QUARANTINE'];
            $kind = array_key_exists($condition, $kinds) ? $kinds[$condition] : 'RETURNS';
            $left = $qty; $cost = 0.0; $loss = 0.0; $productId = null;
            $sale = DB::table('t_sales')->where('id', $saleId)->first(['fk_id_branch', 'd_order', 'cost_gbp', 'buy_amount', 'total_amount_gbp', 'qty']);
            $month = $sale ? substr((string) $sale->d_order, 0, 7) : null; $locked = $sale && $sale->fk_id_branch && LandedVersions::isLocked((int) $sale->fk_id_branch, $month);      /* R-D-88 / R-FIN-47 */
            foreach ($cons as $c) {
                if ($left <= 0) break;
                $already = (int) abs(DB::table('fin_lot_consumption')->where('fk_id_reverses', $c->id)->sum('qty'));
                $take = min($left, $c->qty - $already);
                if ($take <= 0) continue;
                $lot = DB::table('fin_lots')->where('id', $c->lot_id)->lockForUpdate()->first();
                $productId = (int) $lot->fk_id_product;
                $orig = DB::table('t_stock_movements')->where('id', $c->fk_id_movement)->first();
                $loc = $toLoc ?? ($kind ? self::systemLocation($ent, $kind) : (int) $orig->fk_id_location);
                if ($condition !== 'MISSING') {
                    self::addBalance($lot->id, $loc, $take);
                    DB::table('fin_lots')->where('id', $lot->id)->increment('qty_left', $take);
                }
                $mv = self::move($ent, $productId, $condition === 'MISSING' ? 'written_off' : 'return_in', $condition === 'MISSING' ? 0 : $take, $loc, $lot->id, $c->fk_id_owner, (float) $c->unit_cost_gbp, 'RETURN', $saleId, "Return: $condition");
                if ($condition === 'MISSING') $loss += $take * (float) $c->unit_cost_gbp;      /* R-D-88: nothing came back – no reversing row; the cost moves from cost of sale to stock loss (STOCK_LOSS) */
                else DB::table('fin_lot_consumption')->insert(['period_id' => $c->period_id, 'settlement_line_id' => $c->settlement_line_id, 'lot_id' => $lot->id, 'sku' => $c->sku, 'qty' => -$take,
                    'unit_cost_gbp' => $c->unit_cost_gbp, 'fk_id_sale' => $saleId, 'fk_id_owner' => $c->fk_id_owner, 'fk_id_movement' => $mv, 'consumed_on' => Ledger::openDate($ent), 'fk_id_reverses' => $c->id, 'reason' => 'RETURN']);
                if ($condition !== 'MISSING') $cost += $take * (float) $c->unit_cost_gbp;
                if ($condition !== 'MISSING' && $locked) {      /* the LOCKED sale month is not edited: a negative cost-correction line in the shop's next open month */
                    $target = LandedVersions::nextOpen((int) $sale->fk_id_branch, $month); CloseService::open($ent, (int) $sale->fk_id_branch, $target, 'placeholder for a return correction');
                    DB::table('fin_cogs_corrections')->insert(['fk_id_ent' => $ent, 'fk_id_branch' => (int) $sale->fk_id_branch, 'fk_id_product' => $productId, 'lot_id' => $lot->id, 'source_month' => $month, 'target_month' => $target,
                        'units' => -$take, 'unit_delta' => (float) $c->unit_cost_gbp, 'amount' => round(-$take * (float) $c->unit_cost_gbp, 2), 'reason' => mb_substr("Return $condition of sale #$saleId", 0, 255), 'source_type' => 'RETURN', 'source_id' => $saleId, 'created_by' => Context::userId(), 'created_at' => now()]);
                }
                $left -= $take;
            }
            if ($productId) self::refreshCache($productId);
            $cost = round($cost, 2);
            if ($cost > 0 && $sale && ! $locked && (float) $sale->cost_gbp > 0) {      /* open sale month: the sale's cost of goods goes down in that month */
                $nc = round(max(0, (float) $sale->cost_gbp - $cost), 2);
                DB::table('t_sales')->where('id', $saleId)->update(['cost_gbp' => $nc, 'buy_amount' => $nc, 'profit' => round((float) $sale->total_amount_gbp - $nc, 2)]);
            }
            if (($loss = round($loss, 2)) > 0) {
                Ledger::post($ent, Ledger::openDate($ent), 'RETURN_WRITE_OFF', $saleId, [['account' => '5500', 'debit' => $loss], ['account' => '5000', 'credit' => $loss]], ['memo' => "Return not received back (sale #$saleId) – written off as stock loss"]);
            }
            if ($cost > 0) Ledger::post($ent, Ledger::openDate($ent), 'RETURN', $saleId, [['account' => '1200', 'debit' => $cost], ['account' => '5000', 'credit' => $cost]], ['memo' => "Return of sale " . (DB::table('t_sales')->where('id', $saleId)->value('order_no') ?: 'no. ' . $saleId) . " back into stock"]);
            TaskEngine::close('SAL_RETURN_EXPECTED', [$saleId], 'The return was booked as received');
            return ['cost_back' => $cost, 'written_off' => $loss];
        });
    }

    /** Correct a quantity at one location. Minus takes oldest lots first; plus needs a lot to add to (or creates a MANUAL lot at the given cost). */
    public static function adjust(int $ent, int $productId, int $locId, int $qty, string $reason, array $opt = []): array
    {
        if ($qty === 0) throw new \InvalidArgumentException('The change cannot be zero.');
        if (trim($reason) === '') throw new \InvalidArgumentException('Give the reason for the adjustment.');
        if ($qty > 0 && empty($opt['lot']) && empty($opt['type']) && preg_match('/^found\s*(?:[–:-]\s*(.*))?$/iu', trim($reason), $m))      /* R-H-48: reason Found = MISSING first, then a found-stock lot */
            return CountService::found($ent, $productId, $locId, $qty, trim($m[1] ?? ''));
        return DB::transaction(function () use ($ent, $productId, $locId, $qty, $reason, $opt) {
            $p = self::product($productId, $ent);
            self::location($locId, $ent);
            $value = 0.0;
            if ($qty < 0) {
                foreach (self::pick($productId, $locId, -$qty, $opt['owner'] ?? null, null) as $pk) {
                    self::addBalance($pk['lot'], $locId, -$pk['qty']);
                    DB::table('fin_lots')->where('id', $pk['lot'])->decrement('qty_left', $pk['qty']);
                    self::move($ent, $productId, $opt['type'] ?? 'adjustment', -$pk['qty'], $locId, $pk['lot'], $pk['owner'], $pk['cost'], $opt['source_type'] ?? 'ADJUST', $opt['source_id'] ?? null, $reason);
                    $value -= $pk['qty'] * $pk['cost'];
                }
            } else {
                $lot = ! empty($opt['lot']) ? DB::table('fin_lots')->where('id', $opt['lot'])->where('fk_id_product', $productId)->lockForUpdate()->first()
                    : DB::table('fin_lots')->where('fk_id_product', $productId)->where('company_id', $ent)->orderByDesc('received_date')->orderByDesc('id')->lockForUpdate()->first();
                if (! $lot) {
                    if (! isset($opt['unit_cost'])) throw new \RuntimeException('This product has no lot yet. Give the unit cost so a lot can be made.');
                    $r = self::receive($ent, [['product' => $productId, 'qty' => $qty, 'location' => $locId, 'unit_cost' => $opt['unit_cost'], 'owner' => $opt['owner'] ?? null]], 'ADJUST', null, ['lot_source' => 'MANUAL', 'contra' => '4100']);
                    Audit::log('t_product_vendors', $productId, 'UPDATE', ['stock_adjust' => [0, $qty], 'reason' => $reason], $reason, $ent);
                    return ['value' => $r['value']];
                }
                self::addBalance($lot->id, $locId, $qty);
                DB::table('fin_lots')->where('id', $lot->id)->increment('qty_left', $qty);
                self::move($ent, $productId, $opt['type'] ?? 'adjustment', $qty, $locId, $lot->id, $lot->fk_id_owner, (float) $lot->unit_cost_gbp, $opt['source_type'] ?? 'ADJUST', $opt['source_id'] ?? null, $reason);
                $value += $qty * (float) $lot->unit_cost_gbp;
            }
            $value = round($value, 2);
            if ($value != 0.0) {
                Ledger::post($ent, date('Y-m-d'), 'STOCK_ADJUST', $productId, $value < 0
                    ? [['account' => $opt['expense'] ?? '5500', 'debit' => -$value], ['account' => '1200', 'credit' => -$value]]
                    : [['account' => '1200', 'debit' => $value], ['account' => '4100', 'credit' => $value]], ['memo' => mb_substr($opt['memo'] ?? "Stock adjustment {$p->SKU_VENDOR}: $reason", 0, 255)]);
            }
            self::refreshCache($productId);
            Audit::log('t_product_vendors', $productId, 'UPDATE', ['stock_adjust' => [null, $qty], 'location' => $locId], $reason, $ent);
            EventBus::fire('STOCK_ADJUSTED', 't_product_vendors', $productId, ['qty' => $qty, 'location' => $locId, 'value' => $value], $ent);
            return ['value' => $value];
        });
    }

    /**
     * R-D-43 void a purchase: only a hand-made lot (opening / manual) that is unconsumed – nothing sold, moved or counted. The lot stays as a record with
     * status VOID; its units leave stock with one reversal line and the books are reversed. Otherwise: "N units already sold – return or adjust first".
     */
    public static function voidLot(int $ent, int $lotId, string $reason): array
    {
        if (trim($reason) === '') throw new \InvalidArgumentException('Give the reason for voiding this purchase.');
        return DB::transaction(function () use ($ent, $lotId, $reason) {
            $lot = DB::table('fin_lots')->where('id', $lotId)->where('company_id', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Lot not found.');
            if (($lot->lot_status ?? 'ACTIVE') === 'VOID') throw new \InvalidArgumentException('This purchase is already void.');
            if (! in_array($lot->source, ['OPENING', 'MANUAL'], true)) throw new \InvalidArgumentException('This lot came from a purchase order – its receipt is corrected on the PO, not voided here.');
            $sold = (int) DB::table('fin_lot_consumption')->where('lot_id', $lotId)->sum('qty'); $gone = max($sold, (int) $lot->qty - (int) $lot->qty_left);
            if ($gone > 0) throw new \InvalidArgumentException("$gone unit" . ($gone === 1 ? '' : 's') . ' already sold – return or adjust first');
            $moves = DB::table('t_stock_movements')->where('fk_id_lot', $lotId)->count(); $places = DB::table('fin_lot_balances')->where('fk_id_lot', $lotId)->where('qty', '>', 0)->get();
            if ($moves > 1 || $places->count() !== 1 || (int) $places[0]->qty !== (int) $lot->qty) throw new \InvalidArgumentException((int) $lot->qty . ' unit' . ((int) $lot->qty === 1 ? '' : 's') . ' already moved or counted – return or adjust first');
            $loc = (int) $places[0]->fk_id_location; $qty = (int) $lot->qty; $value = round($qty * (float) $lot->unit_cost_gbp, 2); $p = self::product((int) $lot->fk_id_product, $ent);
            self::addBalance($lotId, $loc, -$qty);
            DB::table('fin_lots')->where('id', $lotId)->update(['qty_left' => 0, 'lot_status' => 'VOID', 'void_reason' => mb_substr(trim($reason), 0, 255), 'voided_at' => now(), 'voided_by' => Context::userId()]);
            self::move($ent, (int) $lot->fk_id_product, 'adjustment', -$qty, $loc, $lotId, $lot->fk_id_owner, (float) $lot->unit_cost_gbp, 'VOID', $lotId, "Reversal of voided purchase #$lotId: " . trim($reason));
            if ($value != 0.0) Ledger::post($ent, Ledger::openDate($ent), 'STOCK_ADJUST', (int) $lot->fk_id_product, [['account' => $lot->source === 'OPENING' ? '3000' : '4100', 'debit' => $value], ['account' => '1200', 'credit' => $value]], ['memo' => mb_substr("Void of purchase {$lot->lot_code} ({$p->SKU_VENDOR}): $reason", 0, 255)]);
            self::refreshCache((int) $lot->fk_id_product);
            Audit::log('fin_lots', $lotId, 'UPDATE', ['lot_status' => ['ACTIVE', 'VOID'], 'qty_left' => [$qty, 0]], $reason, $ent);
            EventBus::fire('STOCK_ADJUSTED', 't_product_vendors', (int) $lot->fk_id_product, ['qty' => -$qty, 'location' => $loc, 'value' => -$value, 'void_lot' => $lotId], $ent);
            return ['lot' => $lotId, 'qty' => $qty, 'value' => $value, 'message' => 'Purchase voided: ' . $qty . ' unit(s) taken back out of stock. The lot stays as a record (VOID).'];
        });
    }

    /** Give units of a lot to another owner: the lot is split (same cost and date, so FIFO order is kept). */
    public static function transferOwnership(int $ent, int $lotId, int $qty, int $toOwner, ?float $unitValue = null): int
    {
        if ($qty <= 0) throw new \InvalidArgumentException('Quantity must be more than zero.');
        return DB::transaction(function () use ($ent, $lotId, $qty, $toOwner, $unitValue) {
            $lot = DB::table('fin_lots')->where('id', $lotId)->where('company_id', $ent)->lockForUpdate()->first() ?? throw new \RuntimeException('Lot not found.');
            if ((int) $lot->fk_id_owner === $toOwner) throw new \InvalidArgumentException('The lot already belongs to this owner.');
            if ($qty > $lot->qty_left) throw new \RuntimeException("Only {$lot->qty_left} unit(s) are left in this lot.");
            $newId = DB::table('fin_lots')->insertGetId(['company_id' => $ent, 'sku' => $lot->sku, 'po_id' => $lot->po_id, 'source' => 'SPLIT', 'source_id' => $lot->id, 'received_date' => $lot->received_date,
                'qty' => $qty, 'qty_left' => $qty, 'unit_cost_gbp' => $lot->unit_cost_gbp, 'created_at' => now(), 'lot_code' => Numbering::next('LOT', $ent, $lot->received_date), 'fk_id_product' => $lot->fk_id_product,
                'fk_id_owner' => $toOwner, 'fk_id_cycle' => $lot->fk_id_cycle, 'landed_status' => $lot->landed_status, 'visibility' => $lot->visibility, 'fx_currency' => $lot->fx_currency ?? null, 'fx_rate' => $lot->fx_rate ?? null, 'fx_date' => $lot->fx_date ?? null, 'unit_cost_cur' => $lot->unit_cost_cur ?? null]);
            if (empty($lot->fx_rate)) FxLock::lockLots($newId);
            $left = $qty;
            foreach (DB::table('fin_lot_balances')->where('fk_id_lot', $lotId)->where('qty', '>', 0)->orderBy('id')->lockForUpdate()->get() as $b) {
                if ($left <= 0) break;
                $take = min($left, $b->qty);
                self::addBalance($lotId, (int) $b->fk_id_location, -$take);
                self::addBalance($newId, (int) $b->fk_id_location, $take);
                $o = self::move($ent, (int) $lot->fk_id_product, 'ownership_out', -$take, (int) $b->fk_id_location, $lotId, $lot->fk_id_owner, (float) $lot->unit_cost_gbp, 'OWNERSHIP', $newId);
                self::move($ent, (int) $lot->fk_id_product, 'ownership_in', $take, (int) $b->fk_id_location, $newId, $toOwner, (float) $lot->unit_cost_gbp, 'OWNERSHIP', $newId, null, $o);
                $left -= $take;
            }
            if ($left > 0) throw new \RuntimeException('The units of this lot are not all in stock locations.');
            DB::table('fin_lots')->where('id', $lotId)->decrement('qty_left', $qty);
            DB::table('fin_lots')->where('id', $lotId)->decrement('qty', $qty);
            EventBus::fire('OWNERSHIP_TRANSFERRED', 'fin_lots', $newId, ['from_lot' => $lotId, 'qty' => $qty, 'from_owner' => $lot->fk_id_owner, 'to_owner' => $toOwner, 'unit_value' => $unitValue ?? (float) $lot->unit_cost_gbp], $ent);
            return $newId;
        });
    }

    // ---------- reads ----------

    /** Units of a product: everywhere, at one location, or of one owner. */
    public static function balance(int $productId, ?int $locId = null, ?int $ownerId = null): int
    {
        return (int) DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->where('l.fk_id_product', $productId)
            ->when($locId, fn ($q) => $q->where('b.fk_id_location', $locId))->when($ownerId, fn ($q) => $q->where('l.fk_id_owner', $ownerId))->sum('b.qty');
    }

    /** Units that can be sold: sellable locations only, minus what is reserved. */
    /** R-H-15 owner-rule available for a Private owner: that owner's lots in sellable bins − his open commitments; never more than the physical available. */
    public static function availableFor(int $productId, ?int $owner, bool $now = false): int
    {
        $all = self::available($productId, $now);
        if (! $owner) {      // R-H-11: a pool order never counts a segregated owner's units
            $seg = self::segregated((int) DB::table('t_product_vendors')->where('id', $productId)->value('fk_id_ent')); if (! $seg) return $all;
            $sell = (int) DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')->where('l.fk_id_product', $productId)->where(fn ($w) => $w->whereNull('l.fk_id_owner')->orWhereNotIn('l.fk_id_owner', $seg))
                ->where(fn ($w) => $w->whereNull('c.kind')->orWhereNotIn('c.kind', self::NOT_SELLABLE))->where(fn ($w) => $w->whereNull('c.f_sellable')->orWhere('c.f_sellable', 1))->sum('b.qty');
            $held = (int) DB::table('wh_reservations')->where('fk_id_product', $productId)->whereIn('status', ['OPEN', 'ALLOCATED'])->where(fn ($w) => $w->where('owner_rule', '<>', 'PRIVATE')->orWhereNotIn('fk_id_owner_seg', $seg))->when($now, fn ($q) => $q->sharedLock())->sum(DB::raw('qty - COALESCE(qty_picked,0)'));
            return max(0, min($all, $sell - $held));
        }
        $mine = (int) DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')->where('l.fk_id_product', $productId)->where('l.fk_id_owner', $owner)
            ->where(fn ($w) => $w->whereNull('c.kind')->orWhereNotIn('c.kind', self::NOT_SELLABLE))->where(fn ($w) => $w->whereNull('c.f_sellable')->orWhere('c.f_sellable', 1))->sum('b.qty');
        $held = (int) DB::table('wh_reservations')->where('fk_id_product', $productId)->where('owner_rule', 'PRIVATE')->where('fk_id_owner_seg', $owner)->whereIn('status', ['OPEN', 'ALLOCATED'])->when($now, fn ($q) => $q->sharedLock())->sum(DB::raw('qty - COALESCE(qty_picked,0)'));
        return max(0, min($all, $mine - $held));
    }

    /** recheck 05-12 (live: Guide me on Inventory took 13–19 s – one pair of queries per listing): the sellable − reserved units of many products in two queries,
     *  kept only while one screen is worked out (pass null to forget them). */
    private static ?array $avail = null;
    public static function preloadAvailable(?array $productIds): void
    {
        if ($productIds === null) { self::$avail = null; return; }
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds)))); self::$avail = array_fill_keys($ids, 0);
        foreach (array_chunk($ids, 2000) as $ch) {
            foreach (DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')->whereIn('l.fk_id_product', $ch)
                ->where(fn ($w) => $w->whereNull('c.kind')->orWhereNotIn('c.kind', self::NOT_SELLABLE))->where(fn ($w) => $w->whereNull('c.f_sellable')->orWhere('c.f_sellable', 1))
                ->groupBy('l.fk_id_product')->selectRaw('l.fk_id_product p, SUM(b.qty) q')->get() as $r) self::$avail[(int) $r->p] += (int) $r->q;
            foreach (DB::table('wh_reservations')->whereIn('fk_id_product', $ch)->whereIn('status', ['OPEN', 'ALLOCATED'])->groupBy('fk_id_product')->selectRaw('fk_id_product p, SUM(qty - COALESCE(qty_picked,0)) q')->get() as $r) self::$avail[(int) $r->p] -= (int) $r->q;
        }
    }

    /** $now = while reserving: read what other people reserved up to this moment, not what the transaction saw when it began (audit 24-12: the last unit could be promised twice). */
    public static function available(int $productId, bool $now = false): int
    {
        if (! $now && self::$avail !== null && array_key_exists($productId, self::$avail)) return max(0, self::$avail[$productId]);
        $sellable = (int) DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')
            ->where('l.fk_id_product', $productId)->where(fn ($w) => $w->whereNull('c.kind')->orWhereNotIn('c.kind', self::NOT_SELLABLE))->where(fn ($w) => $w->whereNull('c.f_sellable')->orWhere('c.f_sellable', 1))->sum('b.qty');
        $reserved = (int) DB::table('wh_reservations')->where('fk_id_product', $productId)->whereIn('status', ['OPEN', 'ALLOCATED'])->when($now, fn ($q) => $q->sharedLock())->sum(DB::raw('qty - COALESCE(qty_picked,0)'));       // picked units already left the sellable bins
        return max(0, $sellable - $reserved);
    }

    /** Value of the stock of a company at cost (units in stock × lot cost). Must equal ledger account 1200. */
    public static function value(int $ent, ?int $productId = null): float
    {
        return round((float) DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->where('l.company_id', $ent)
            ->when($productId, fn ($q) => $q->where('l.fk_id_product', $productId))->sum(DB::raw('b.qty * l.unit_cost_gbp')), 2);
    }

    /** Stock on hand per product for the list screen. */
    public static function onHand(int $ent, ?string $q = null, int $limit = 200): array
    {
        $rows = DB::table('t_product_vendors as p')->leftJoin('fin_lots as l', fn ($j) => $j->on('l.fk_id_product', '=', 'p.id')->where('l.company_id', $ent))->leftJoin('fin_lot_balances as b', 'b.fk_id_lot', '=', 'l.id')
            ->where('p.fk_id_ent', $ent)->when($q, fn ($x) => $x->where(function ($w) use ($q, $ent) { $w->where('p.SKU_VENDOR', 'like', "%$q%")->orWhere('p.product_name_vendor', 'like', "%$q%"); ProductFind::orListing($w, 'p.id', $ent, $q, 'p'); }))
            ->groupBy('p.id', 'p.SKU_VENDOR', 'p.product_name_vendor', 'p.stock', 'p.min_level')->orderByRaw('COALESCE(SUM(b.qty),0) DESC')->limit($limit)
            ->get(['p.id', 'p.SKU_VENDOR as sku', 'p.product_name_vendor as name', 'p.stock as cached', 'p.min_level', DB::raw('COALESCE(SUM(b.qty),0) as units'), DB::raw('COALESCE(SUM(b.qty * l.unit_cost_gbp),0) as value')]);
        return $rows->map(fn ($r) => ['id' => $r->id, 'sku' => $r->sku, 'name' => $r->name, 'units' => (int) $r->units, 'available' => self::available($r->id), 'value' => round((float) $r->value, 2),
            'low' => $r->min_level > 0 && $r->units <= $r->min_level, 'mismatch' => (int) $r->cached !== (int) $r->units])->all();
    }

    /** Where the units of one product are, by location and by lot. */
    public static function productStock(int $productId): array
    {
        $by = DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')->leftJoin('t_account as a', 'a.id', '=', 'l.fk_id_owner')
            ->where('l.fk_id_product', $productId)->where('b.qty', '<>', 0)->orderBy('l.received_date')->orderBy('l.id')->orderBy('c.location_name')
            ->get(['c.location_name as location', 'c.kind', 'l.id as lot_id', 'l.lot_code', 'l.received_date', 'l.unit_cost_gbp', 'l.visibility', 'l.landed_status', 'b.qty', 'l.po_id', 'l.fk_id_cycle', DB::raw("TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)) as owner")])
            ->map(function ($r) { $r->type = ProductsList::lotType($r); return $r; });      // R-D-25 chip on the lot
        return ['units' => self::balance($productId), 'available' => self::available($productId), 'rows' => $by] + self::productLocations($productId);
    }

    /**
     * R-D-44 locations of a product: units per location from the ledger (never typed), the label "Parent › Location (Type)" with the full path,
     * the bin / shelf note of each row, the badge "Placed N of stock M" and a warning when stock sits on an inactive location.
     */
    public static function productLocations(int $productId): array
    {
        $rows = DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->where('l.fk_id_product', $productId)->whereNotNull('b.fk_id_location')->groupBy('b.fk_id_location')->havingRaw('SUM(b.qty) <> 0')->selectRaw('b.fk_id_location as id, SUM(b.qty) as qty')->get();
        $notes = DB::table('t_product_locations')->where('fk_id_product', $productId)->where('fk_id_owner_seg', 0)->pluck('notes', 'fk_id_location'); $out = []; $placed = 0; $bad = [];
        foreach ($rows as $r) { $lab = self::locationLabel((int) $r->id); $q = (float) $r->qty; $placed += $q; if (! $lab['active']) $bad[] = $lab['label'];
            $out[] = ['id' => (int) $r->id, 'label' => $lab['label'], 'qty' => $q + 0, 'note' => (string) ($notes[$r->id] ?? ''), 'inactive' => ! $lab['active']]; }
        usort($out, fn ($a, $b) => strcmp($a['label'], $b['label'])); $stock = self::balance($productId);
        return ['locations' => $out, 'placed_text' => 'Placed ' . ($placed + 0) . ' of stock ' . ($stock + 0), 'location_warning' => $bad ? 'Stock sits on a location that is switched off: ' . implode(', ', $bad) . ' – move it or switch the location on.' : null];
    }

    /**
     * R-D-44 the old typed quantities (t_product_locations.qty) become placements only where they reconcile: the typed total of a product equals its ledger stock
     * and those units still sit in the unassigned place → they are moved to the typed locations (a transfer, no value change) and the typed qty is cleared.
     * Every other product goes to the review list with the reason; nothing is guessed. $apply = false is a dry run and writes nothing.
     */
    public static function oldLocationQty(int $ent, bool $apply, object $u): array
    {
        if ($apply && ($u->role_code ?? '') !== 'OWNER') throw new \InvalidArgumentException('Only the Owner places the old quantities.');
        $un = (int) DB::table('cat_inventory_locations')->where('fk_id_ent', $ent)->where('kind', 'UNASSIGNED')->orderBy('id')->value('id'); $ok = []; $review = [];      /* read only – a dry run creates nothing */
        $typed = DB::table('t_product_locations as t')->join('t_product_vendors as p', 'p.id', '=', 't.fk_id_product')->where('p.fk_id_ent', $ent)->where('t.qty', '>', 0)->where('t.fk_id_owner_seg', 0)      /* R-H-11 owner rows are kept by the system, never old typed figures */->orderBy('t.fk_id_product')->get(['t.id', 't.fk_id_product', 't.fk_id_location', 't.qty', 'p.SKU_VENDOR'])->groupBy('fk_id_product');
        foreach ($typed as $pid => $rows) {
            $sum = (float) $rows->sum('qty'); $stock = (float) self::balance((int) $pid); $atUn = $un ? (float) self::balance((int) $pid, $un) : 0.0; $sku = $rows[0]->SKU_VENDOR;
            $why = abs($sum - $stock) > 0.0001 ? 'typed ' . ($sum + 0) . ', stock ' . ($stock + 0) : (abs($atUn - $sum) > 0.0001 ? 'the units are already placed elsewhere' : ($rows->contains(fn ($r) => (int) $r->fk_id_location === $un || ! DB::table('cat_inventory_locations')->where('id', $r->fk_id_location)->where('f_active', 1)->exists()) ? 'a typed location is switched off or unknown' : null));
            if ($why) { $review[] = ['product' => (int) $pid, 'sku' => $sku, 'reason' => $why]; continue; }
            $ok[] = ['product' => (int) $pid, 'sku' => $sku, 'units' => $sum + 0, 'rows' => $rows->map(fn ($r) => ['id' => (int) $r->id, 'location' => (int) $r->fk_id_location, 'qty' => (float) $r->qty])->all()];
        }
        $out = ['applied' => false, 'ready' => count($ok), 'review' => $review, 'message' => count($ok) . ' product(s) reconcile and can be placed; ' . count($review) . ' need a look.'];
        if (! $apply || ! $ok) return $out;
        DB::transaction(function () use ($ok, $ent, $un) { foreach ($ok as $o) foreach ($o['rows'] as $r) { self::transfer($ent, $o['product'], (int) $r['qty'], $un, $r['location'], 'Old typed location quantity'); DB::table('t_product_locations')->where('id', $r['id'])->update(['qty' => 0, 'updated_at' => now()]); } });
        return ['applied' => true, 'message' => count($ok) . ' product(s) placed on their old locations; ' . count($review) . ' left for review.'] + $out;
    }

    /** "Warehouse 1 › Shelf 2 (Shelf)": the full path of active parents, then the type name. */
    public static function locationLabel(int $id): array
    {
        $c = DB::table('cat_inventory_locations')->where('id', $id)->first(); if (! $c) return ['label' => "Location $id", 'active' => false];
        $path = [(string) $c->location_name]; $p = (int) ($c->fk_id_parent ?? 0); $seen = [$id => 1];
        while ($p && ! isset($seen[$p]) && ($x = DB::table('cat_inventory_locations')->where('id', $p)->first())) { $seen[$p] = 1; if ((int) $x->f_active) array_unshift($path, (string) $x->location_name); $p = (int) ($x->fk_id_parent ?? 0); }
        $type = $c->fk_id_location_type ? (string) DB::table('cat_location_types')->where('id', $c->fk_id_location_type)->value('type_name') : ''; if ($type === '') $type = ucfirst(strtolower(str_replace('_', ' ', (string) $c->kind)));
        return ['label' => implode(' › ', $path) . ($type !== '' ? " ($type)" : ''), 'active' => (bool) $c->f_active];
    }

    /** The bin / shelf note of a product at a location (the units are never typed here). */
    public static function locationNote(int $productId, int $locationId, string $note, object $u): array
    {
        Perm::need($u, 'stock.CHANGE'); $ent = (int) Context::ent();
        if (! DB::table('t_product_vendors')->where('id', $productId)->where('fk_id_ent', $ent)->exists() || ! DB::table('cat_inventory_locations')->where('id', $locationId)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Product or location not found.');
        $note = mb_substr(trim($note), 0, 255); $old = DB::table('t_product_locations')->where('fk_id_product', $productId)->where('fk_id_location', $locationId)->where('fk_id_owner_seg', 0)->first();      // the shared row (R-H-11 owner rows are kept by the system)
        if ($old) DB::table('t_product_locations')->where('id', $old->id)->update(['notes' => $note, 'updated_at' => now()]);
        else DB::table('t_product_locations')->insert(RecordService::fillNotNull('t_product_locations', ['fk_id_product' => $productId, 'fk_id_location' => $locationId, 'qty' => 0, 'notes' => $note, 'created_by' => $u->id, 'created_at' => now()]));
        Audit::log('t_product_locations', (int) ($old->id ?? DB::getPdo()->lastInsertId()), $old ? 'UPDATE' : 'INSERT', ['notes' => [$old->notes ?? null, $note]], null, $ent);
        return ['message' => 'Note saved.'];
    }

    /** Nightly self-check: the cached stock number equals the ledger; no balance is negative. Opens / closes STK_LEDGER_MISMATCH. */
    public static function selfCheck(int $ent): array
    {
        $bad = DB::table('t_product_vendors as p')->where('p.fk_id_ent', $ent)
            ->selectRaw('p.id, p.SKU_VENDOR sku, p.stock cached, (SELECT COALESCE(SUM(b.qty),0) FROM fin_lot_balances b JOIN fin_lots l ON l.id=b.fk_id_lot WHERE l.fk_id_product=p.id) units, (SELECT COALESCE(SUM(m.qty_change),0) FROM t_stock_movements m WHERE m.fk_id_product=p.id) ledger, (SELECT COALESCE(SUM(b.qty),0) FROM fin_lot_balances b JOIN fin_lots l ON l.id=b.fk_id_lot WHERE l.fk_id_product=p.id AND b.fk_id_location IS NOT NULL) at_loc')
            ->havingRaw('cached <> units OR units <> ledger OR cached <> at_loc')->get();      // R-F_SETUP-28: also product stock vs Σ location qty (stock > 0 without any location row counts)
        $r = TaskEngine::sync('STK_LEDGER_MISMATCH', $bad->map(fn ($b) => ['key' => [$b->id], 'title' => "Stock differs for {$b->sku}: product says " . (float) $b->cached . ', locations ' . (float) $b->at_loc . ', lots ' . (float) $b->units . ', ledger ' . (float) $b->ledger, 'opt' => ['module' => 't_product_vendors', 'record_id' => $b->id]])->all(), null, $ent);
        $neg = DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->where('l.company_id', $ent)->where('b.qty', '<', 0)->count();
        $gl = Ledger::balance($ent, '1200');
        return ['mismatch' => $bad->count(), 'negative_balances' => $neg, 'stock_value' => self::value($ent), 'ledger_1200' => $gl, 'value_matches_ledger' => abs(self::value($ent) - $gl) < 0.005] + $r;
    }

    /**
     * Give an opening (or hand-made) lot its real unit cost. Units still in stock change the stock value (Dr 1200); units already sold correct the cost of sales (Dr 5000);
     * the other side is the opening equity (3000). Lots from a purchase order get their cost from the PO and landed cost, not here.
     */
    public static function setLotCost(int $ent, int $lotId, float $cost, string $reason): array
    {
        return DB::transaction(function () use ($ent, $lotId, $cost, $reason) {
            $lot = DB::table('fin_lots')->where('id', $lotId)->where('company_id', $ent)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Lot not found.');
            if (! in_array($lot->source, ['OPENING', 'MANUAL'], true)) throw new \InvalidArgumentException('This lot came from a purchase order: its cost comes from the PO and the landed cost.');
            if ($cost < 0) throw new \InvalidArgumentException('Unit cost cannot be negative.');
            if (trim($reason) === '') throw new \InvalidArgumentException('Say where this cost comes from (for example: supplier invoice, last purchase price).');
            $cost = round($cost, 4); $delta = round($cost - (float) $lot->unit_cost_gbp, 4);
            if ($delta == 0.0) throw new \InvalidArgumentException('That is already the cost of this lot.');
            $inStock = (int) DB::table('fin_lot_balances')->where('fk_id_lot', $lotId)->sum('qty'); $sold = (int) DB::table('fin_lot_consumption')->where('lot_id', $lotId)->sum('qty');
            $vStock = round($inStock * $delta, 2); $vSold = round($sold * $delta, 2); $lines = [];
            $side = fn (float $v, bool $debitWhenPositive) => ($v > 0) === $debitWhenPositive ? 'debit' : 'credit';
            if ($vStock != 0.0) $lines[] = ['account' => '1200', $side($vStock, true) => abs($vStock), 'memo' => "$inStock unit(s) in stock"];
            if ($vSold != 0.0) $lines[] = ['account' => '5000', $side($vSold, true) => abs($vSold), 'memo' => "$sold unit(s) already sold"];
            $tot = round($vStock + $vSold, 2);
            if ($tot != 0.0) $lines[] = ['account' => '3000', $side($tot, false) => abs($tot)];
            DB::table('fin_lots')->where('id', $lotId)->update(['unit_cost_gbp' => $cost, 'landed_status' => 'FINAL', 'cost_source' => 'MANUAL']);      // R-F_SETUP-25: typed by hand, reason logged
            DB::table('fin_lot_consumption')->where('lot_id', $lotId)->update(['unit_cost_gbp' => $cost]);
            if (count($lines) >= 2) Ledger::post($ent, date('Y-m-d'), 'LOT_COST', $lotId, $lines, ['memo' => "Cost of lot {$lot->lot_code} set to " . rtrim(rtrim(number_format($cost, 4, '.', ''), '0'), '.') . ' · ' . mb_substr($reason, 0, 80)]);
            Audit::log('fin_lots', $lotId, 'UPDATE', ['unit_cost' => [(float) $lot->unit_cost_gbp, $cost]], $reason, $ent);
            return ['stock_value_change' => $vStock, 'cost_of_sales_change' => $vSold];
        });
    }

    /** Pool view: per product, units and value per owner, pool and private. */
    public static function pool(int $ent): array
    {
        return DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('t_product_vendors as p', 'p.id', '=', 'l.fk_id_product')->leftJoin('t_account as a', 'a.id', '=', 'l.fk_id_owner')
            ->where('l.company_id', $ent)->where('b.qty', '>', 0)->groupBy('p.id', 'p.SKU_VENDOR', 'p.product_name_vendor', 'l.fk_id_owner', 'a.first_name', 'a.sur_name', 'l.visibility')->orderBy('p.SKU_VENDOR')->orderBy('l.visibility')
            ->get(['p.id as product_id', 'p.SKU_VENDOR as sku', 'p.product_name_vendor as name', 'l.visibility', DB::raw("TRIM(CONCAT_WS(' ', a.first_name, a.sur_name)) as owner"), DB::raw('SUM(b.qty) as units'), DB::raw('ROUND(SUM(b.qty * l.unit_cost_gbp), 2) as value')])->all();
    }

    /** Held stock: units that are in stock but cannot be sold (returns, quarantine, damaged, missing), with how long they have been there. */
    public static function held(int $ent): array
    {
        return DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->join('t_product_vendors as p', 'p.id', '=', 'l.fk_id_product')->join('cat_inventory_locations as c', 'c.id', '=', 'b.fk_id_location')
            ->where('l.company_id', $ent)->where('b.qty', '>', 0)->where(fn ($w) => $w->whereIn('c.kind', ['DAMAGED', 'RETURNS', 'QUARANTINE', 'MISSING'])->orWhere('c.f_sellable', 0))
            ->orderBy('b.updated_at')->get(['p.id as product_id', 'p.SKU_VENDOR as sku', 'p.product_name_vendor as name', 'c.id as location_id', 'c.location_name as location', 'c.kind', 'l.lot_code', 'b.qty', 'b.updated_at',
                DB::raw('ROUND(b.qty * l.unit_cost_gbp, 2) as value'), DB::raw('DATEDIFF(NOW(), b.updated_at) as days')])->all();
    }

    /** STK_LOW: a task per product at or under its minimum level (when the alert is switched on); closes when stock is back above it. */
    public static function lowStockTasks(int $ent): array
    {
        return StockAlerts::syncLow($ent);      // R-D-46: one definition with the Stock alerts page (available stock, non-child products)
    }

    // ---------- internals ----------

    /** Choose lots FIFO at a location and lock their balance rows. $rule: POOL / PRIVATE / null (any). Refuses when short. */
    private static function pick(int $productId, int $locId, int $qty, ?int $owner, ?string $rule, ?int $lot = null): array
    {
        $rows = DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')
            ->where('l.fk_id_product', $productId)->where('b.fk_id_location', $locId)->where('b.qty', '>', 0)
            ->when($rule === 'PRIVATE', fn ($q) => $q->where('l.fk_id_owner', $owner))
            ->when($rule === 'POOL', fn ($q) => $q->where(fn ($w) => $w->where('l.visibility', 'POOL')->orWhereNull('l.fk_id_owner')))   // pool lots and the company's own lots; never a partner's private lot
            ->when($rule === 'POOL' && ($seg = self::segregated((int) DB::table('t_product_vendors')->where('id', $productId)->value('fk_id_ent'))), fn ($q) => $q->where(fn ($w) => $w->whereNull('l.fk_id_owner')->orWhereNotIn('l.fk_id_owner', $seg)))      // R-H-11 a segregated owner's units are never picked for a pool order
            ->when($rule === null && $owner, fn ($q) => $q->where('l.fk_id_owner', $owner))
            ->when($lot, fn ($q) => $q->where('l.id', $lot))
            ->orderBy('l.received_date')->orderBy('l.id')->lockForUpdate()
            ->get(['b.id as bid', 'b.qty', 'l.id as lot', 'l.unit_cost_gbp as cost', 'l.fk_id_owner as owner']);
        $have = (int) $rows->sum('qty');
        if ($have < $qty) {
            $sku = DB::table('t_product_vendors')->where('id', $productId)->value('SKU_VENDOR');
            $loc = DB::table('cat_inventory_locations')->where('id', $locId)->value('location_name');
            $locEnt = (int) DB::table('cat_inventory_locations')->where('id', $locId)->value('fk_id_ent');
            if (DB::table('cat_inventory_locations')->where('id', $locId)->value('kind') === 'BIN') CountTriggers::negativeAttempt($locEnt, $locId, $productId);      // R-H-47 (3): a negative attempt puts the bin on the count list
            throw new \RuntimeException("Not enough stock of $sku at $loc: need $qty, have $have.");
        }
        $out = []; $left = $qty;
        foreach ($rows as $r) {
            if ($left <= 0) break;
            $take = min($left, (int) $r->qty);
            $out[] = ['lot' => (int) $r->lot, 'qty' => $take, 'cost' => (float) $r->cost, 'owner' => $r->owner ? (int) $r->owner : null];
            $left -= $take;
        }
        return $out;
    }

    private static function addBalance(int $lotId, int $locId, int $delta): void
    {
        $b = DB::table('fin_lot_balances')->where(['fk_id_lot' => $lotId, 'fk_id_location' => $locId])->lockForUpdate()->first();
        $new = ($b->qty ?? 0) + $delta;
        if ($new < 0) throw new \RuntimeException('Stock cannot go below zero.');
        $b ? DB::table('fin_lot_balances')->where('id', $b->id)->update(['qty' => $new, 'updated_at' => now()])
           : DB::table('fin_lot_balances')->insert(['fk_id_lot' => $lotId, 'fk_id_location' => $locId, 'qty' => $new, 'updated_at' => now()]);
        $l = DB::table('fin_lots')->where('id', $lotId)->first(['company_id', 'fk_id_owner', 'fk_id_product']);      // R-H-11 a segregated owner's units have their own physical row
        if ($l && $l->fk_id_owner && in_array((int) $l->fk_id_owner, self::segregated((int) $l->company_id), true)) self::syncSeg((int) $l->fk_id_product, $locId, (int) $l->fk_id_owner);
    }

    // ---------- R-H-11 segregated owners ----------

    /** Owners whose units sit apart (Settings › Warehouse WH_SEGREGATED_OWNERS, default none). */
    public static function segregated(int $ent): array
    {
        return array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) Settings::get('WH_SEGREGATED_OWNERS', $ent, ''))))));
    }

    /** The physical row (SKU, bin, owner) = that owner's lot units in the bin. Shared stock keeps owner 0. */
    public static function syncSeg(int $productId, int $locId, int $owner): void
    {
        $qty = (int) DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->where('l.fk_id_product', $productId)->where('l.fk_id_owner', $owner)->where('b.fk_id_location', $locId)->sum('b.qty');
        $row = DB::table('t_product_locations')->where(['fk_id_product' => $productId, 'fk_id_location' => $locId, 'fk_id_owner_seg' => $owner])->first();
        if ($row) DB::table('t_product_locations')->where('id', $row->id)->update(['qty' => $qty, 'last_move_at' => now(), 'updated_at' => now()]);
        elseif ($qty) DB::table('t_product_locations')->insert(RecordService::fillNotNull('t_product_locations', ['fk_id_product' => $productId, 'fk_id_location' => $locId, 'fk_id_owner_seg' => $owner, 'qty' => $qty, 'last_move_at' => now(), 'created_by' => (int) Context::userId(), 'created_at' => now()]));
    }

    /** Rebuild every segregated row of a company (after the setting changes or a go-live move); rows of owners no longer segregated go to 0. */
    public static function syncSegAll(int $ent): int
    {
        $seg = self::segregated($ent); $n = 0;
        DB::table('t_product_locations as t')->join('t_product_vendors as p', 'p.id', '=', 't.fk_id_product')->where('p.fk_id_ent', $ent)->where('t.fk_id_owner_seg', '<>', 0)->update(['t.qty' => 0]);
        if (! $seg) return 0;
        foreach (DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->where('l.company_id', $ent)->whereIn('l.fk_id_owner', $seg)->where('b.qty', '>', 0)->distinct()->get(['l.fk_id_product', 'b.fk_id_location', 'l.fk_id_owner']) as $r) { self::syncSeg((int) $r->fk_id_product, (int) $r->fk_id_location, (int) $r->fk_id_owner); $n++; }
        return $n;
    }

    /** R-H-11 / R-H-54 reconciliation per SKU and segregated owner: physical rows = book lots, per site. */
    public static function segCheck(int $ent): array
    {
        $bad = [];
        foreach (self::segregated($ent) as $o) {
            $book = DB::table('fin_lot_balances as b')->join('fin_lots as l', 'l.id', '=', 'b.fk_id_lot')->where('l.company_id', $ent)->where('l.fk_id_owner', $o)->groupBy('l.fk_id_product', 'b.fk_id_location')->selectRaw('l.fk_id_product p, b.fk_id_location loc, SUM(b.qty) q')->get()->keyBy(fn ($r) => $r->p . ':' . $r->loc);
            $phys = DB::table('t_product_locations as t')->join('t_product_vendors as pv', 'pv.id', '=', 't.fk_id_product')->where('pv.fk_id_ent', $ent)->where('t.fk_id_owner_seg', $o)->get(['t.fk_id_product as p', 't.fk_id_location as loc', 't.qty as q'])->keyBy(fn ($r) => $r->p . ':' . $r->loc);
            foreach ($book->keys()->merge($phys->keys())->unique() as $k) { $b = (int) ($book[$k]->q ?? 0); $f = (int) ($phys[$k]->q ?? 0); if ($b !== $f) $bad[] = ['owner' => $o, 'product' => (int) explode(':', $k)[0], 'location' => (int) explode(':', $k)[1], 'book' => $b, 'physical' => $f]; }
        }
        return $bad;
    }

    private static function move(int $ent, int $productId, string $type, int $qty, int $locId, ?int $lotId, ?int $owner, float $cost, ?string $srcType, ?int $srcId, ?string $note = null, ?int $pair = null): int
    {
        $after = (int) DB::table('t_stock_movements')->where('fk_id_product', $productId)->sum('qty_change') + $qty;
        return (int) DB::table('t_stock_movements')->insertGetId(['fk_id_product' => $productId, 'movement_type' => $type, 'qty_change' => $qty, 'stock_after' => $after, 'notes' => $note ? mb_substr($note, 0, 255) : null,
            'created_by' => Context::userId() ?? 0, 'created_at' => now(), 'fk_id_ent' => $ent, 'fk_id_location' => $locId, 'fk_id_lot' => $lotId, 'fk_id_owner' => $owner, 'unit_cost_gbp' => $cost,
            'source_type' => $srcType, 'source_id' => $srcId, 'pair_id' => $pair]);
    }

    public static function refreshCache(int $productId): void
    {
        $units = self::balance($productId);
        DB::table('t_product_vendors')->where('id', $productId)->update(['stock' => $units]);
        ProductStockFlag::apply($productId);      // R-D-7: out of stock from the available quantity (manual tick = override), listings too, events
    }

    private static function product(int $id, int $ent): object
    {
        return DB::table('t_product_vendors')->where('id', $id)->where('fk_id_ent', $ent)->lockForUpdate()->first() ?? throw new \RuntimeException('Product not found in this company.');
    }

    private static function location(int $id, int $ent): object
    {
        $l = DB::table('cat_inventory_locations')->where('id', $id)->first();      // R-H-8: a bin of a site shared with this company counts too
        if ($l && WarehouseSites::mine($l, $ent)) return $l;
        return DB::table('cat_inventory_locations')->where('id', 0)->first() ?? throw new \RuntimeException('Location not found in this company.');
    }

    /** The one DAMAGED / RETURNS / WRITTEN_OFF … location of a company; made the first time it is needed. */
    public static function systemLocation(int $ent, string $kind, ?int $site = null): int
    {
        if ($site && ($b = WarehouseSites::systemBin($site, $kind))) return $b;      // R-H-3 the managed site's own system bin
        $id = DB::table('cat_inventory_locations')->where('fk_id_ent', $ent)->where('kind', $kind)->orderBy('id')->value('id');
        if ($id) return (int) $id;
        $names = ['DISPATCH' => 'Dispatch area', 'RECEIVING' => 'Receiving', 'SHIPPED' => 'Shipped (awaiting month confirm)', 'DAMAGED' => 'Damaged', 'RETURNS' => 'Returns', 'WRITTEN_OFF' => 'Written off', 'QUARANTINE' => 'Quarantine', 'TRANSIT' => 'In transit', 'MISSING' => 'Missing'];
        return (int) DB::table('cat_inventory_locations')->insertGetId(['location_name' => $names[$kind] ?? ucfirst(strtolower($kind)), 'fk_id_location_type' => 0, 'f_active' => 1, 'created_at' => now(),
            'fk_id_ent' => $ent, 'location_code' => substr($kind, 0, 30), 'kind' => $kind, 'f_sellable' => 0]);
    }
}
