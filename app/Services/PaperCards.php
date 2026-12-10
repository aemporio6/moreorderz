<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 10-12 08:43 / 09:06 ("poore tool mein – dekh kar pata chale kya karna hai"): the same row card the PO list has, for the other
 * papers of buying – shipments, supplier payments, sourcing cycles. Each row says what it is, what is NEXT and its chips, read from its own
 * records (never typed, never written). [id => ['card' => [...], 'money' => [...]|null, 'chips' => [...]]]
 */
class PaperCards
{
    public const TABLES = ['t_src_shipments', 't_src_payments', 't_src_cycles', 't_src_grn', 't_src_transfers', 't_src_ownership_transfers', 'src_research'];
    public const LABEL = ['t_src_shipments' => 'Shipment', 't_src_payments' => 'Payment', 't_src_cycles' => 'Cycle', 't_src_grn' => 'Receipt', 't_src_transfers' => 'Transfer', 't_src_ownership_transfers' => 'Change of owner', 'src_research' => 'Research'];

    public static function of(string $table, array $ids, bool $money): array
    {
        if (! $ids) return [];
        return match ($table) { 't_src_shipments' => self::shipments($ids), 't_src_payments' => self::payments($ids, $money), 't_src_cycles' => self::cycles($ids), 't_src_grn' => self::grns($ids, $money), 't_src_transfers' => self::transfers($ids), 't_src_ownership_transfers' => self::ownerMoves($ids, $money), 'src_research' => self::research($ids, $money), default => [] };
    }

    /** Paid through the bank (so it has a bank line to be matched to) – cash in hand never has one. */
    public static function viaBank(object $x): bool { return (($x->paid_via ?? '') === 'BANK' || ! ($x->paid_via ?? '')) && ! preg_match('/cash/i', (string) ($x->payment_method ?? '')); }

    /** The months whose bank statement is in the tool – a payment of a month without one has nothing to be matched to (an old payment is not chased for ever). */
    public static function bankMonths(): array { return DB::table('fin_bank_transactions')->where('company_id', (int) Context::ent())->selectRaw("DISTINCT DATE_FORMAT(txn_date, '%Y-%m') m")->pluck('m')->flip()->all(); }

    private static function d($v): ?string { return $v ? date('d M y', strtotime((string) $v)) : null; }

    /** The goods of a PO in words: its product lines (name / SKU) → the products of its cycle → a line's own note (never a system remark). */
    public static function goodsOfPo(array $poIds): array
    {
        $out = []; if (! $poIds) return $out;
        $lines = DB::table('t_src_po_lines as l')->leftJoin('t_product_vendors as v', 'v.id', '=', 'l.fk_id_product')->whereIn('l.fk_id_po', $poIds)->where('l.f_active', 1)->whereRaw("COALESCE(l.line_type,'PRODUCT') = 'PRODUCT'")->orderBy('l.id')->get(['l.fk_id_po', 'l.sku', 'l.line_notes', 'v.product_name_vendor', 'v.SKU_VENDOR'])->groupBy('fk_id_po');
        $cyOf = DB::table('t_src_po')->whereIn('id', $poIds)->whereNotNull('fk_id_cycle')->pluck('fk_id_cycle', 'id')->all();
        $cyProd = $cyOf ? DB::table('t_src_cycle_products')->whereIn('fk_id_cycle', array_values($cyOf))->where('f_active', 1)->orderBy('id')->get(['fk_id_cycle', 'product_name', 'sku'])->groupBy('fk_id_cycle') : collect();
        $say = fn ($names) => $names->isEmpty() ? '' : mb_strimwidth((string) $names[0], 0, 80, '…') . ($names->count() > 1 ? ' + ' . ($names->count() - 1) . ' more' : '');
        foreach ($poIds as $po) {
            $ls = collect($lines[$po] ?? []);
            $a = $ls->map(fn ($x) => trim((string) ($x->product_name_vendor ?: $x->SKU_VENDOR ?: $x->sku)))->filter()->values();
            if ($a->isNotEmpty()) { $out[(int) $po] = mb_strimwidth((string) $a[0], 0, 80, '…') . ($ls->count() > 1 ? ' + ' . ($ls->count() - 1) . ' more' : ''); continue; }
            $b = collect($cyProd[$cyOf[$po] ?? 0] ?? [])->map(fn ($x) => trim((string) ($x->product_name ?: $x->sku)))->filter()->values();
            if ($b->isNotEmpty()) { $out[(int) $po] = $say($b); continue; }
            $c = $ls->map(fn ($x) => trim((string) $x->line_notes))->filter(fn ($t) => $t !== '' && ! str_starts_with($t, '[') && ! preg_match('/^(matches|complex order|order #|note:)/i', $t))->values();
            $out[(int) $po] = $say($c);
        }
        return $out;
    }

    private static function shipments(array $ids): array
    {
        $today = date('Y-m-d'); $out = [];
        $rows = DB::table('t_src_shipments as s')->leftJoin('t_src_suppliers as su', 'su.id', '=', 's.fk_id_supplier')->leftJoin('t_src_forwarders as f', 'f.id', '=', 's.fk_id_forwarder')->leftJoin('t_src_po as p', 'p.id', '=', 's.fk_id_po')->whereIn('s.id', $ids)
            ->get(['s.*', 'su.supplier_name', 'f.forwarder_name', 'p.po_number']);
        $links = DB::table('t_src_shipment_po_link as k')->join('t_src_po as p', 'p.id', '=', 'k.fk_id_po')->whereIn('k.fk_id_shipment', $ids)->get(['k.fk_id_shipment', 'k.fk_id_po', 'p.po_number'])->groupBy('fk_id_shipment');
        $goods = self::goodsOfPo($rows->pluck('fk_id_po')->merge($links->flatten(1)->pluck('fk_id_po'))->filter()->unique()->values()->all());
        $grn = DB::table('t_src_grn')->whereIn('fk_id_shipment', $ids)->where('f_active', 1)->get(['fk_id_shipment', 'posting_status', 'grn_code'])->groupBy('fk_id_shipment');
        foreach ($rows as $s) {
            $id = (int) $s->id; $pos = collect($links[$id] ?? [])->pluck('po_number', 'fk_id_po')->all(); if ($s->fk_id_po) $pos[(int) $s->fk_id_po] = $s->po_number;
            $g = ''; foreach (array_keys($pos) as $po) if (($goods[$po] ?? '') !== '') { $g = $goods[$po]; break; }
            $arrived = $s->actual_arrival || in_array(strtoupper((string) $s->status), ['ARRIVED', 'DELIVERED', 'RECEIVED'], true);
            $gr = collect($grn[$id] ?? []); $posted = $gr->firstWhere('posting_status', 'POSTED'); $late = ! $arrived && $s->eta && $s->eta < $today;
            $next = match (true) {
                (bool) $posted => 'Done – in stock (' . $posted->grn_code . ')',
                $gr->isNotEmpty() => 'Post the receipt – it is received but not in stock yet',
                $arrived => 'Receive it into stock (GRN)',
                ! $s->fk_id_forwarder => 'Choose the forwarder',
                ! $s->eta => 'Ask for the ETA – none yet',
                $late => 'Chase it – it was due ' . self::d($s->eta),
                default => 'Wait for it to arrive – due ' . self::d($s->eta),
            };
            $stage = $posted ? 'In stock' : ($arrived ? 'Arrived' : ($s->actual_departure || ($s->etd && $s->etd <= $today) || in_array(strtoupper(str_replace([' ', '-'], '_', (string) $s->status)), ['IN_TRANSIT', 'SHIPPED', 'ON_THE_WAY'], true) ? 'On the way' : 'Booked'));
            $ctn = (int) ((float) $s->actual_cartons ?: (float) $s->planned_cartons);      /* "0.00" is not empty in PHP */
            $out[$id] = ['card' => ['no' => $s->shipment_code ?: 'Shipment ' . $id, 'units' => (int) ((float) $s->actual_shipped_qty ?: (float) $s->confirmed_qty ?: (float) $s->planned_qty), 'cartons' => $ctn, 'goods' => $g !== '' ? $g : 'No goods linked yet', 'next' => $next, 'late' => (bool) $late,
                    'amount' => trim(((float) $s->total_gross_weight > 0 ? number_format((float) $s->total_gross_weight) . ' kg' : '') . ((float) $s->total_cbm > 0 ? ' · ' . number_format((float) $s->total_cbm, 1) . ' CBM' : ''), ' ·') ?: null,
                    'meta' => implode(' · ', array_filter([$s->supplier_name, $s->forwarder_name, $s->shipping_mode ? ucfirst(strtolower($s->shipping_mode)) : null, $s->container_number, $pos ? 'PO ' . implode(', ', array_filter($pos)) : null, $s->etd ? 'left ' . self::d($s->actual_departure ?: $s->etd) : null]))],
                'money' => null, 'chips' => array_values(array_filter([$stage, $late ? 'Late' : null]))];
        }
        return $out;
    }

    private static function payments(array $ids, bool $money): array
    {
        $out = [];
        $rows = DB::table('t_src_payments as x')->leftJoin('t_src_suppliers as su', 'su.id', '=', 'x.fk_id_supplier')->leftJoin('t_src_po as p', 'p.id', '=', 'x.fk_id_po')->leftJoin('cat_currency as c', 'c.id', '=', 'x.fk_id_currency')->whereIn('x.id', $ids)
            ->get(['x.*', 'su.supplier_name', 'p.po_number', 'p.po_total', 'p.notes as po_notes', 'c.currency_code as cur']);
        $byCycle = DB::table('t_src_po')->whereIn('fk_id_cycle', $rows->whereNull('fk_id_po')->pluck('fk_id_cycle')->filter()->unique()->values()->all() ?: [0])->where('f_active', 1)->orderBy('id')->get(['id', 'fk_id_cycle', 'po_number', 'po_total', 'notes'])->keyBy('fk_id_cycle');
        foreach ($rows as $x) if (! $x->fk_id_po && $x->fk_id_cycle && ($cp = $byCycle[$x->fk_id_cycle] ?? null)) { $x->fk_id_po = $cp->id; $x->po_number = $cp->po_number; $x->po_total = $cp->po_total; $x->po_notes = $cp->notes; }      /* an old payment hangs on its cycle – its PO is the cycle's PO */
        $goods = self::goodsOfPo($rows->pluck('fk_id_po')->filter()->unique()->values()->all()); $base = Fx::base();
        $paidOf = DB::table('t_src_payments')->whereIn('fk_id_po', $rows->pluck('fk_id_po')->filter()->unique()->values()->all() ?: [0])->where(fn ($w) => $w->whereNull('f_active')->orWhere('f_active', 1))->groupBy('fk_id_po')->selectRaw('fk_id_po p, SUM(payment_amount) a')->pluck('a', 'p');
        $bankM = self::bankMonths();
        foreach ($rows as $x) {
            $id = (int) $x->id; $st = strtoupper((string) $x->status); $cur = $x->cur ?: $base; $amt = round((float) $x->payment_amount, 2);
            $ref = preg_match('/^Order ref:\s*([^\r\n]+)/i', (string) $x->po_notes, $m) ? trim($m[1]) : null;
            $poPaid = (float) ($paidOf[$x->fk_id_po] ?? 0); $poTotal = (float) $x->po_total; $left = max(0, round($poTotal - $poPaid, 2));
            $next = match (true) {
                in_array($st, ['CANCELLED', 'REJECTED', 'FAILED'], true) => ucfirst(strtolower($st)) . ' – nothing to do',
                in_array($st, ['PENDING', 'DRAFT', ''], true) => 'Approve and pay it',
                in_array($st, ['APPROVED', 'SCHEDULED'], true) => 'Pay it at the bank, then mark it paid',
                $st === 'PAID' && self::viaBank($x) && ! $x->fk_id_bank_line && isset($bankM[substr((string) $x->payment_date, 0, 7)]) => 'Match it to its bank line',
                $x->fk_id_po && $left > 0.009 => 'Paid – ' . ($money ? number_format($left, 2) . " $cur" : 'a balance') . ' still to pay on this PO',
                default => 'Done – paid',
            };
            $out[$id] = ['card' => ['no' => $x->payment_code ?: 'Payment ' . $id, 'units' => 0, 'goods' => trim(($x->payment_type ?: 'Payment') . ($x->po_number ? ' for ' . $x->po_number : '') . (($goods[(int) $x->fk_id_po] ?? '') !== '' ? ' · ' . $goods[(int) $x->fk_id_po] : '')), 'next' => $next, 'late' => false,
                    'amount' => $money ? number_format($amt, 2) . ' ' . $cur : null,
                    'meta' => implode(' · ', array_filter([$x->supplier_name, self::d($x->payment_date), $x->payment_method, $x->txn_ref ? 'Ref ' . $x->txn_ref : null, $ref ? 'Order ' . $ref : null]))],
                'money' => $money ? ['total' => $amt, 'cur' => $cur, 'base' => $cur !== $base && $x->base_amount !== null ? round((float) $x->base_amount, 0) : null, 'base_cur' => $base, 'pct' => $poTotal > 0 ? (int) min(100, floor($poPaid / $poTotal * 100)) : 100, 'left' => $x->fk_id_po ? $left : 0] : null,
                'chips' => array_values(array_filter([$x->status ? ucfirst(strtolower((string) $x->status)) : 'Pending', $x->fk_id_bank_line ? 'On the bank' : null]))];
        }
        return $out;
    }

    private static function cycles(array $ids): array
    {
        $out = []; CycleAlerts::preload($ids);
        $sup = DB::table('t_src_po as p')->join('t_src_suppliers as s', 's.id', '=', 'p.fk_id_supplier')->whereIn('p.fk_id_cycle', $ids)->where('p.f_active', 1)->get(['p.fk_id_cycle', 's.supplier_name', 'p.po_number'])->groupBy('fk_id_cycle');
        $cyPo = DB::table('t_src_po')->whereIn('fk_id_cycle', $ids)->where('f_active', 1)->orderBy('id')->pluck('id', 'fk_id_cycle')->all(); $poGoods = self::goodsOfPo(array_values($cyPo));
        $cyProd = DB::table('t_src_cycle_products')->whereIn('fk_id_cycle', $ids)->where('f_active', 1)->orderBy('id')->get(['fk_id_cycle', 'product_name', 'sku'])->groupBy('fk_id_cycle');
        foreach (DB::table('t_src_cycles')->whereIn('id', $ids)->get() as $c) {
            $id = (int) $c->id; $cp = collect($cyProd[$id] ?? [])->map(fn ($x) => trim((string) ($x->product_name ?: $x->sku)))->filter()->values();
            if (trim((string) ($c->product_name ?: $c->sku)) === '' && $cp->isNotEmpty()) $c->product_name = mb_strimwidth($cp[0], 0, 80, '…') . ($cp->count() > 1 ? ' + ' . ($cp->count() - 1) . ' more' : '');      /* the cycle's own products */
            if (trim((string) ($c->product_name ?: $c->sku)) === '' && ($poGoods[$cyPo[$id] ?? 0] ?? '') !== '') $c->product_name = $poGoods[$cyPo[$id]];      /* an old cycle is named by the goods of its PO */
            try { $pl = CycleAlerts::pipeline($c); } catch (\Throwable $e) { $pl = ['current_name' => null, 'progress_pct' => 0, 'missing' => []]; }
            $cur = $pl['current_name'] ?? ($pl['current'] ? (CycleAlerts::GROUPS[$pl['current']] ?? $pl['current']) : null);
            $closed = in_array(strtoupper((string) $c->status), ['CLOSED', 'CANCELLED', 'COMPLETED'], true);
            $miss = array_map(fn ($k) => CycleAlerts::GROUPS[$k] ?? $k, (array) ($pl['missing'] ?? []));
            $next = $closed ? ucfirst(strtolower((string) $c->status)) : ($miss ? 'Fill what is missing: ' . implode(', ', array_slice($miss, 0, 3)) : ($cur ? 'Do the next step: ' . $cur : 'Every step has its record – close the cycle'));
            if (strtoupper((string) $c->cycle_type) === 'HISTORICAL' && ! $closed) {      /* an old order kept for the record: its steps are not chased – only its money and goods (the PO says what is next) */
                $pn = isset($cyPo[$id]) ? (PoStage::cards([(int) $cyPo[$id]], false)[(int) $cyPo[$id]]['order']['next'] ?? null) : null;
                $next = $pn ?: 'Old order – kept for the record, nothing to do'; $miss = [];
            }
            $pos = collect($sup[$id] ?? []);
            $out[$id] = ['card' => ['no' => $c->cycle_code ?: 'Cycle ' . $id, 'units' => (int) $c->target_qty, 'goods' => mb_strimwidth(trim((string) ($c->product_name ?: $c->sku ?: 'No product named yet')), 0, 90, '…'), 'next' => $next, 'late' => (bool) $miss, 'drive' => $c->drive_folder_url ?: null, 'docs' => 0,
                    'meta' => implode(' · ', array_filter([$pos->pluck('supplier_name')->unique()->implode(', ') ?: null, self::d($c->sourcing_date), $c->order_ref ? 'Ref ' . $c->order_ref : null, $pos->count() ? 'PO ' . $pos->pluck('po_number')->filter()->take(2)->implode(', ') : null, $c->priority && strtoupper($c->priority) !== 'NORMAL' ? $c->priority : null]))],
                'money' => null, 'chips' => array_values(array_filter([$c->status ?: 'Open', (int) ($pl['progress_pct'] ?? 0) . '% done', $miss ? 'Record missing' : null]))];
        }
        return $out;
    }
    /** 15.4: a goods receipt in one line – what came, what is next (post it · claim the damage · done). */
    private static function grns(array $ids, bool $money): array
    {
        $out = [];
        $rows = DB::table('t_src_grn as g')->leftJoin('t_src_shipments as s', 's.id', '=', 'g.fk_id_shipment')->leftJoin('t_src_suppliers as su', 'su.id', '=', 's.fk_id_supplier')->leftJoin('t_src_po as p', 'p.id', '=', 's.fk_id_po')->whereIn('g.id', $ids)
            ->get(['g.*', 's.shipment_code', 's.fk_id_po', 'su.supplier_name', 'p.po_number']);
        $goods = self::goodsOfPo($rows->pluck('fk_id_po')->filter()->unique()->values()->all());
        $noCost = DB::table('fin_lots')->where('source', 'GRN')->whereIn('source_id', $ids)->where('qty_left', '>', 0)->where(fn ($w) => $w->whereNull('unit_cost_gbp')->orWhere('unit_cost_gbp', '<=', 0))->whereNull('voided_at')->groupBy('source_id')->selectRaw('source_id k, COUNT(*) n')->pluck('n', 'k');
        foreach ($rows as $g) {
            $id = (int) $g->id; $posted = strtoupper((string) $g->posting_status) === 'POSTED'; $bad = (float) $g->damaged_units + (float) $g->missing_units; $claim = strtoupper((string) $g->claim_status);
            $next = match (true) {
                ! $posted => 'Post it – the units are counted but not in stock yet',
                (int) ($noCost[$id] ?? 0) > 0 => 'Set the cost – ' . (int) $noCost[$id] . ' of its lots have none',
                $bad > 0 && $claim === '' => 'Claim ' . number_format($bad) . ' damaged / missing units from the supplier',
                $bad > 0 && ! in_array($claim, ['SETTLED', 'CLOSED', 'WAIVED', 'REJECTED'], true) => 'Chase the claim – ' . strtolower($claim),
                default => 'Done – in stock',
            };
            $out[$id] = ['card' => ['no' => $g->grn_code ?: ($g->grn_number ?: 'Receipt ' . $id), 'units' => (int) (float) $g->units_received, 'cartons' => (int) (float) $g->cartons_received,
                    'goods' => ($goods[(int) $g->fk_id_po] ?? '') !== '' ? $goods[(int) $g->fk_id_po] : 'Goods of ' . ($g->shipment_code ?: 'a shipment'), 'next' => $next, 'late' => ! $posted, 'amount' => null,
                    'meta' => implode(' · ', array_filter([$g->supplier_name, self::d($g->grn_date ?: $g->arrival_date), $g->shipment_code, $g->po_number ? 'PO ' . $g->po_number : null]))],
                'money' => null, 'chips' => array_values(array_filter([$posted ? 'In stock' : 'Not posted', (float) $g->damaged_units > 0 ? number_format((float) $g->damaged_units) . ' damaged' : null, (float) $g->missing_units > 0 ? number_format((float) $g->missing_units) . ' missing' : null, $claim !== '' ? 'Claim ' . strtolower($claim) : null]))];
        }
        return $out;
    }
    /** 15.4: a transfer between warehouses in one line – what moves, from where to where, what is next. */
    public static function transferState(object $t): array
    {
        $req = (float) $t->qty_requested; $disp = (float) $t->qty_dispatched; $rec = (float) $t->qty_received; $st = strtoupper((string) $t->status); $today = date('Y-m-d');
        $cancel = in_array($st, ['CANCELLED', 'REJECTED'], true); $done = ! $cancel && ($rec > 0 && $rec + (float) $t->qty_missing >= max($disp, $req) - 0.5 || in_array($st, ['RECEIVED', 'CLOSED', 'COMPLETED'], true));
        $late = ! $done && ! $cancel && $disp > 0 && $t->expected_arrival && $t->expected_arrival < $today;
        $next = match (true) {
            $cancel => 'Nothing to do – ' . strtolower($st),
            $done => (float) $t->qty_damaged + (float) $t->qty_missing > 0 ? 'Done – received, ' . number_format((float) $t->qty_damaged + (float) $t->qty_missing) . ' damaged / missing to look at' : 'Done – received',
            $disp <= 0 && (float) $t->qty_confirmed <= 0 => 'Confirm how many can go',
            $disp <= 0 => 'Send it – ' . number_format((float) $t->qty_confirmed) . ' confirmed',
            $late => 'Chase it – it was due ' . self::d($t->expected_arrival),
            $rec > 0 => 'Receive the rest – ' . number_format($disp - $rec) . ' still on the way',
            default => 'Receive it when it arrives' . ($t->expected_arrival ? ' – due ' . self::d($t->expected_arrival) : ''),
        };
        return [$next, $late, $done ? 'Received' : ($cancel ? 'Cancelled' : ($disp > 0 ? 'On the way' : ((float) $t->qty_confirmed > 0 ? 'Confirmed' : 'Asked')))];
    }

    private static function transfers(array $ids): array
    {
        $out = []; $wh = DB::table('cat_inventory_locations')->pluck('location_name', 'id');
        foreach (DB::table('t_src_transfers')->whereIn('id', $ids)->get() as $t) {
            [$next, $late, $stage] = self::transferState($t); $id = (int) $t->id;
            $from = $wh[$t->fk_id_warehouse_src] ?? null; $to = $wh[$t->fk_id_warehouse_dest] ?? ($t->seller_account ?: null);
            $out[$id] = ['card' => ['no' => $t->transfer_code ?: 'Transfer ' . $id, 'units' => (int) ((float) $t->qty_dispatched ?: (float) $t->qty_confirmed ?: (float) $t->qty_requested), 'cartons' => 0, 'goods' => trim((string) $t->sku) ?: 'No product named', 'next' => $next, 'late' => $late, 'amount' => null,
                    'meta' => implode(' · ', array_filter([trim(($from ?: '?') . ' → ' . ($to ?: '?')), self::d($t->transfer_date), $t->expected_arrival ? 'due ' . self::d($t->expected_arrival) : null]))],
                'money' => null, 'chips' => array_values(array_filter([$stage, $late ? 'Late' : null]))];
        }
        return $out;
    }
    public static function person($id): ?string { return $id ? (trim((string) DB::table('t_account')->where('id', (int) $id)->selectRaw("CONCAT_WS(' ', first_name, sur_name) n")->value('n')) ?: null) : null; }

    /** What is still missing on a change of owner, and what is next. */
    public static function ownerMoveState(object $o): array
    {
        $miss = array_values(array_filter([! $o->fk_id_owner_to ? 'who gets it' : null, (float) $o->transfer_qty <= 0 ? 'how many units' : null, ! $o->fk_id_lot && ! trim((string) $o->sku) ? 'which stock' : null, ! $o->transfer_date ? 'the date' : null]));
        return [$miss ? 'Fill in ' . implode(', ', $miss) : 'Done – recorded', $miss];
    }

    private static function ownerMoves(array $ids, bool $money): array
    {
        $out = [];
        foreach (DB::table('t_src_ownership_transfers')->whereIn('id', $ids)->get() as $o) {
            $id = (int) $o->id; [$next, $miss] = self::ownerMoveState($o);
            $out[$id] = ['card' => ['no' => $o->ot_code ?: 'Change ' . $id, 'units' => (int) (float) $o->transfer_qty, 'cartons' => 0, 'goods' => trim((string) $o->sku) ?: 'No product named', 'next' => $next, 'late' => (bool) $miss,
                    'amount' => $money && (float) $o->transfer_value > 0 ? number_format((float) $o->transfer_value, 2) : null,
                    'meta' => implode(' · ', array_filter([(self::person($o->fk_id_owner_from) ?: 'Company') . ' → ' . (self::person($o->fk_id_owner_to) ?: '?'), self::d($o->transfer_date), $o->reason ? mb_strimwidth((string) $o->reason, 0, 50, '…') : null]))],
                'money' => null, 'chips' => array_values(array_filter([$o->status ?: null, $miss ? 'Not complete' : 'Recorded']))];
        }
        return $out;
    }

    /** Product research in one line: the idea, its numbers, what is next (research → shortlist → decide → buying). */
    public static function researchState(object $r): array
    {
        $st = strtoupper((string) $r->status);
        $miss = array_values(array_filter([(float) $r->target_sell_price <= 0 ? 'the selling price' : null, (float) $r->est_unit_cost <= 0 ? 'the unit cost' : null, (float) $r->est_monthly_units <= 0 ? 'units a month' : null]));
        $next = match (true) {
            $st === 'GO' => 'Done – it went to buying' . ($r->fk_id_cycle ? '' : ' (no cycle made yet)'),
            in_array($st, ['NO_GO', 'PARKED', 'DROPPED'], true) => 'Nothing to do – ' . strtolower(str_replace('_', ' ', $st)),
            (bool) $miss => 'Fill in ' . implode(', ', $miss),
            $st === 'SHORTLIST' => 'Decide: Go (makes the product and its buying cycle) or No-go',
            default => 'Shortlist it or drop it – the numbers are in',
        };
        return [$next, $miss, in_array($st, ['GO', 'NO_GO', 'PARKED', 'DROPPED'], true)];
    }

    private static function research(array $ids, bool $money): array
    {
        $out = [];
        foreach (DB::table('src_research')->whereIn('id', $ids)->get() as $r) {
            $id = (int) $r->id; [$next, $miss, $closed] = self::researchState($r);
            $out[$id] = ['card' => ['no' => $r->research_code ?: 'Research ' . $id, 'units' => (int) (float) $r->est_monthly_units, 'cartons' => 0, 'goods' => mb_strimwidth(trim((string) $r->title) ?: 'No name yet', 0, 90, '…'), 'next' => $next, 'late' => false,
                    'amount' => $money && (float) $r->target_sell_price > 0 ? 'sell ' . number_format((float) $r->target_sell_price, 2) . ' ' . ($r->currency ?: '') . ((float) $r->est_unit_cost > 0 ? ' · cost ' . number_format((float) $r->est_unit_cost, 2) : '') : null,
                    'meta' => implode(' · ', array_filter([$r->target_country, $r->keywords ? mb_strimwidth((string) $r->keywords, 0, 50, '…') : null, $r->demand_level ? 'demand ' . strtolower((string) $r->demand_level) : null, $r->competition_level ? 'competition ' . strtolower((string) $r->competition_level) : null, self::d($r->created_at)]))],
                'money' => null, 'chips' => array_values(array_filter([ucfirst(strtolower(str_replace('_', ' ', (string) ($r->status ?: 'Idea')))), $money && $r->est_margin_pct !== null && (float) $r->est_margin_pct != 0.0 ? round((float) $r->est_margin_pct) . '% margin' : null, ! $closed && $miss ? 'Numbers missing' : null]))];
        }
        return $out;
    }
}
