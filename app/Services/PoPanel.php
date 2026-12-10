<?php

namespace App\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Owner 10-12 07:52 (MY TOOL's order panel as a reference only – ours goes further): one PO opened beside its list, everything about it
 * on one panel, read from its own records – head, the six steps, what is next, what is still open, its folder, the payment schedule,
 * lines, payments, shipments, receipts, QC, and "Does it add up?" (every figure checked against the others). Reads only.
 */
class PoPanel
{
    public static function of(int $id): array
    {
        $ent = (int) Context::ent();
        $p = DB::table('t_src_po as p')->leftJoin('t_src_suppliers as s', 's.id', '=', 'p.fk_id_supplier')->leftJoin('cat_currency as c', 'c.id', '=', 'p.fk_id_currency')
            ->leftJoin('cat_payment_terms as pt', 'pt.id', '=', 'p.fk_id_payment_term')->leftJoin('cat_incoterm as i', 'i.id', '=', 'p.fk_id_incoterm')->leftJoin('t_src_cycles as cy', 'cy.id', '=', 'p.fk_id_cycle')
            ->where('p.id', $id)->where('p.fk_id_ent', $ent)
            ->first(['p.*', 's.supplier_name', 'c.currency_code as cur', 'pt.term_short as term', 'i.incoterm_code as inco', 'cy.cycle_code', 'cy.drive_folder_url']) ?? throw new \InvalidArgumentException('Purchase order not found.');
        $money = RecordFace::moneyFor('t_src_po', 't_src_po', Auth::user());
        $card = PoStage::cards([$id], $money)[$id] ?? [];
        $base = Fx::base($ent); $cur = $p->cur ?: $base; $today = date('Y-m-d');
        $rate = (float) $p->exchange_rate; if ($rate <= 0 && $cur !== $base) { try { $rate = Fx::rate($cur, (string) ($p->po_date ?: $today), $ent); } catch (\RuntimeException $e) { $rate = 0; } } elseif ($cur === $base) $rate = 1.0;

        $lines = DB::table('t_src_po_lines as l')->leftJoin('t_product_vendors as v', 'v.id', '=', 'l.fk_id_product')->where('l.fk_id_po', $id)->where('l.f_active', 1)->orderBy('l.id')
            ->get(['l.id', 'l.sku', 'l.line_type', 'l.qty_ordered', 'l.qty_confirmed', 'l.unit_price', 'l.line_total', 'l.line_notes', 'l.fk_id_product', 'v.product_name_vendor as name', 'v.SKU_VENDOR', 'v.product_img']);
        $rec = DB::table('t_src_grn_lines as g')->join('t_src_po_lines as l', 'l.id', '=', 'g.fk_id_po_line')->where('l.fk_id_po', $id)->groupBy('g.fk_id_po_line')->selectRaw('g.fk_id_po_line k, SUM(g.received_qty) r, SUM(g.damaged_qty) d')->get()->keyBy('k');
        $shipIds = DB::table('t_src_shipments')->where('f_active', 1)->where('fk_id_po', $id)->pluck('id')->merge(DB::table('t_src_shipment_po_link')->where('fk_id_po', $id)->pluck('fk_id_shipment'))->unique()->values()->all();
        $ships = DB::table('t_src_shipments as s')->leftJoin('t_src_forwarders as f', 'f.id', '=', 's.fk_id_forwarder')->whereIn('s.id', $shipIds ?: [0])->orderBy('s.id')
            ->get(['s.id', 's.shipment_code', 's.shipping_mode', 's.planned_cartons', 's.actual_cartons', 's.total_gross_weight', 's.total_cbm', 's.etd', 's.eta', 's.actual_departure', 's.actual_arrival', 's.status', 's.container_number', 's.booking_number', 'f.forwarder_name']);
        $grns = DB::table('t_src_grn')->where('f_active', 1)->whereIn('fk_id_shipment', $shipIds ?: [0])->orderBy('id')->get(['id', 'grn_code', 'grn_date', 'units_received', 'damaged_units', 'missing_units', 'posting_status', 'cartons_received']);
        $pays = DB::table('t_src_payments')->where('fk_id_po', $id)->where(fn ($w) => $w->whereNull('f_active')->orWhere('f_active', 1))->orderBy('payment_date')->orderBy('id')
            ->get(['id', 'payment_code', 'payment_type', 'payment_method', 'payment_amount', 'base_amount', 'payment_date', 'status', 'paid_via', 'txn_ref']);
        $terms = DB::table('t_src_payment_terms')->where('fk_id_po', $id)->where('f_active', 1)->orderBy('term_no')->get(['id', 'term_no', 'milestone', 'pct', 'planned_amount', 'paid_amount', 'due_date', 'due_rule', 'status', 'waived_at', 'waived_amount']);
        $qc = DB::table('t_src_qc')->where('fk_id_po', $id)->where('f_active', 1)->orderByDesc('inspection_date')->get(['id', 'qc_code', 'inspection_type', 'inspector', 'inspection_date', 'qty_inspected', 'qty_failed', 'defect_rate', 'qc_result']);
        $docs = DB::table('t_src_documents')->where('f_active', 1)->where(fn ($w) => $w->where('fk_id_po', $id)->orWhereIn('fk_id_payment', $pays->pluck('id')->all() ?: [0])->orWhereIn('fk_id_shipment', $shipIds ?: [0])->orWhereIn('fk_id_qc', $qc->pluck('id')->all() ?: [0]))
            ->orderByDesc('id')->get(['id', 'doc_name', 'doc_type', 'doc_category', 'drive_url', 'created_at']);

        $units = (float) $lines->where('line_type', '!==', 'FEE')->sum('qty_ordered'); $linesTotal = round((float) $lines->sum('line_total'), 2);
        $cartons = (int) $ships->sum(fn ($s) => (int) ((float) $s->actual_cartons ?: (float) $s->planned_cartons));
        $shipped = (int) DB::table('t_src_shipment_po_link')->where('fk_id_po', $id)->sum(DB::raw('COALESCE(actual_qty, planned_qty, 0)'));
        $received = (float) $rec->sum('r'); $paid = round((float) $pays->whereNotIn('status', ['CANCELLED', 'FAILED', 'REJECTED'])->sum('payment_amount'), 2);
        $waived = round((float) $terms->sum(fn ($t) => $t->waived_at ? (float) $t->waived_amount : 0), 2);
        $total = round((float) $p->po_total, 2); $left = round($total - $paid - $waived, 2);
        $qcLast = $qc->first(); $grnPosted = $grns->firstWhere('posting_status', 'POSTED');
        $ship1 = $ships->first(); $arrived = $ships->first(fn ($s) => $s->actual_arrival || in_array(strtoupper((string) $s->status), ['ARRIVED', 'DELIVERED', 'RECEIVED'], true));
        $d = fn ($v) => $v ? date('d M y', strtotime((string) $v)) : null;
        $steps = [
            ['Ordered', true, $d($p->po_date)],
            ['Paid', $total > 0 && $paid >= $total - 0.01, $total > 0 ? (int) min(100, floor($paid / $total * 100)) . '%' . ($left > 0.009 && $money ? ' · ' . number_format($left, 2) . ' ' . $cur . ' to go' : '') : ($paid > 0 ? 'paid' : 'nothing yet')],
            ['Inspected', (bool) $qcLast, $qcLast ? ($qcLast->qc_result ?: 'booked') . ' · ' . $d($qcLast->inspection_date) : 'none booked'],
            ['Shipped', (bool) $ship1, $ship1 ? ($ship1->shipment_code . ($ship1->etd ? ' · ' . $d($ship1->etd) : '')) : 'not shipped'],
            ['Arrived', (bool) $arrived, $arrived ? $d($arrived->actual_arrival) ?: 'arrived' : ($ship1 && $ship1->eta ? 'due ' . $d($ship1->eta) . ($ship1->eta < $today ? ' – late' : '') : '—')],
            ['In stock', (bool) $grnPosted, $grnPosted ? ($grnPosted->grn_code . ' · ' . $d($grnPosted->grn_date)) : ($received > 0 ? number_format($received) . ' received' : 'not received')],
        ];
        $actions = match (true) {
            ! $ship1 && ! in_array(strtoupper((string) $p->status), ['DRAFT', 'CANCELLED'], true) => [['Create the shipment', '#/create/t_src_shipments?fk_id_po=' . $id], ['Record a payment', '#/create/t_src_payments?fk_id_po=' . $id]],
            $ship1 && ! $arrived => [['Open the shipment', '#/rec/t_src_shipments/' . $ship1->id], ['Record a payment', '#/create/t_src_payments?fk_id_po=' . $id]],
            $arrived && ! $grnPosted => [['Receive it (GRN)', '#/receive/' . (int) $arrived->id], ['Record a payment', '#/create/t_src_payments?fk_id_po=' . $id]],
            default => [['Record a payment', '#/create/t_src_payments?fk_id_po=' . $id], ['Open the full PO', '#/po/' . $id]],
        };
        $open = [];
        if ($money && $left > 0.009) $open[] = ['money', number_format($left, 2) . " $cur still to pay", ['Record a payment', '#/create/t_src_payments?fk_id_po=' . $id]];
        if (! $p->drive_folder_url) $open[] = ['folder', 'No Drive folder on its cycle yet', $p->fk_id_cycle ? ['Fill it in', '#/rec/t_src_cycles/' . $p->fk_id_cycle] : null];
        if (! $docs->first(fn ($x) => preg_match('/PI|PROFORMA|INVOICE/i', (string) ($x->doc_type . ' ' . $x->doc_category . ' ' . $x->doc_name)))) $open[] = ['doc', 'No PI / invoice in its folder', ['Add a document', '#/capture']];
        if ($ship1 && ! $ship1->forwarder_name) $open[] = ['ship', 'The shipment has no forwarder', ['Open the shipment', '#/rec/t_src_shipments/' . $ship1->id]];
        foreach ($terms as $t) if (! $t->waived_at && $t->due_date && $t->due_date < $today && (float) $t->planned_amount - (float) $t->paid_amount > 0.009 && $money) $open[] = ['late', 'Term ' . $t->term_no . ' (' . $t->milestone . ') was due ' . $d($t->due_date), ['Record a payment', '#/create/t_src_payments?fk_id_po=' . $id]];

        $folder = $docs->groupBy(fn ($x) => self::kind($x))->map(fn ($g, $k) => ['kind' => $k, 'n' => $g->count(), 'newest' => $d($g->first()->created_at), 'items' => $g->take(6)->map(fn ($x) => ['name' => $x->doc_name ?: $x->doc_type, 'url' => $x->drive_url, 'id' => (int) $x->id])->values()->all()])->values()->all();
        $checks = [
            ['Lines total = PO total', $linesTotal, $total, abs($linesTotal - $total) < 0.01 || $linesTotal == 0.0],
            [$waived > 0 ? 'Paid + still to pay + not owed = PO total' : 'Paid + still to pay = PO total', round($paid + max(0, $left) + $waived, 2), $total, true],
            ['Ordered = shipped (units)', $units, $shipped ?: null, ! $shipped || abs($units - $shipped) < 0.5],
            ['Shipped = received (units)', $shipped ?: null, $received ?: null, ! $shipped || ! $received || abs($shipped - $received) < 0.5],
            ['Terms add up to 100 %', round((float) $terms->sum('pct'), 2), $terms->count() ? 100.0 : null, ! $terms->count() || abs((float) $terms->sum('pct') - 100) < 0.01],
        ];
        $hide = fn ($rows) => $money ? $rows : [];
        return [
            'id' => $id, 'no' => $p->po_number ?: $p->po_code, 'code' => $p->po_code, 'cycle' => $p->cycle_code, 'cycle_id' => $p->fk_id_cycle ? (int) $p->fk_id_cycle : null,
            'head' => ['supplier' => $p->supplier_name, 'supplier_id' => $p->fk_id_supplier ? (int) $p->fk_id_supplier : null, 'units' => $units, 'cartons' => $cartons, 'total' => $money ? $total : null, 'cur' => $cur, 'base' => $money && $rate > 0 && $cur !== $base ? round($total * $rate, 2) : null, 'base_cur' => $base,
                'rate' => $money && $cur !== $base && $rate > 0 ? ['rate' => $rate, 'date' => $p->po_date, 'locked' => (float) $p->exchange_rate > 0] : null, 'goods' => $card['order']['goods'] ?? '', 'meta' => $card['order']['meta'] ?? '', 'chips' => $card['chips'] ?? []],
            'next' => $card['order']['next'] ?? null, 'late' => (bool) ($card['order']['late'] ?? false), 'actions' => $actions, 'steps' => $steps, 'open' => $open,
            'folder' => $folder, 'drive' => $p->drive_folder_url,
            'fields' => array_values(array_filter([['Status', $p->status], ['PO date', $d($p->po_date)], ['Payment terms', $p->term], ['Incoterm', $p->inco], ['Currency', $cur], ['Production ready', $d($p->expected_production_date)], ['Ship by', $d($p->required_ship_date)], ['Approved by', $p->approved_by], ['Cycle', $p->cycle_code], ['Notes', $p->notes]], fn ($x) => $x[1] !== null && $x[1] !== '')),
            'terms' => $hide($terms->map(fn ($t) => ['no' => (int) $t->term_no, 'milestone' => $t->milestone, 'pct' => (float) $t->pct, 'amount' => (float) $t->planned_amount, 'paid' => (float) $t->paid_amount, 'due' => $d($t->due_date), 'rule' => $t->due_rule, 'status' => $t->status])->all()),
            'lines' => $lines->map(fn ($l) => ['sku' => $l->SKU_VENDOR ?: $l->sku, 'name' => $l->name ?: $l->line_notes, 'type' => $l->line_type ?: 'PRODUCT', 'qty' => (float) $l->qty_ordered, 'price' => $money ? (float) $l->unit_price : null, 'total' => $money ? (float) $l->line_total : null, 'received' => (float) ($rec[$l->id]->r ?? 0), 'damaged' => (float) ($rec[$l->id]->d ?? 0), 'product' => $l->fk_id_product ? (int) $l->fk_id_product : null, 'img' => $l->product_img])->all(),
            'payments' => $hide($pays->map(fn ($x) => ['id' => (int) $x->id, 'code' => $x->payment_code, 'date' => $d($x->payment_date), 'type' => $x->payment_type, 'method' => $x->payment_method, 'amount' => (float) $x->payment_amount, 'base' => $x->base_amount !== null ? (float) $x->base_amount : null, 'status' => $x->status, 'ref' => $x->txn_ref])->all()),
            'shipments' => $ships->map(fn ($s) => ['id' => (int) $s->id, 'code' => $s->shipment_code, 'mode' => $s->shipping_mode, 'cartons' => (int) ((float) $s->actual_cartons ?: (float) $s->planned_cartons), 'kg' => (float) $s->total_gross_weight, 'cbm' => (float) $s->total_cbm, 'etd' => $d($s->actual_departure ?: $s->etd), 'eta' => $d($s->eta), 'arrived' => $d($s->actual_arrival), 'status' => $s->status, 'forwarder' => $s->forwarder_name, 'container' => $s->container_number])->all(),
            'receipts' => $grns->map(fn ($g) => ['id' => (int) $g->id, 'code' => $g->grn_code, 'date' => $d($g->grn_date), 'units' => (float) $g->units_received, 'damaged' => (float) $g->damaged_units, 'missing' => (float) $g->missing_units, 'cartons' => (int) $g->cartons_received, 'posted' => $g->posting_status === 'POSTED'])->all(),
            'qc' => $qc->map(fn ($q) => ['code' => $q->qc_code, 'date' => $d($q->inspection_date), 'type' => $q->inspection_type, 'result' => $q->qc_result, 'inspected' => (float) $q->qty_inspected, 'failed' => (float) $q->qty_failed, 'inspector' => $q->inspector])->all(),
            'checks' => $money ? array_map(fn ($c) => ['label' => $c[0], 'is' => $c[1], 'should' => $c[2], 'ok' => (bool) $c[3]], $checks) : [],
        ];
    }

    private static function kind(object $x): string
    {
        $t = strtoupper((string) ($x->doc_type . ' ' . $x->doc_category . ' ' . $x->doc_name));
        return match (true) {
            (bool) preg_match('/PROFORMA|\bPI\b|INVOICE/', $t) => 'Invoice / PI',
            (bool) preg_match('/PAY|RECEIPT|SWIFT|TT|BANK/', $t) => 'Payments & receipts',
            (bool) preg_match('/PACK/', $t) => 'Packing list',
            (bool) preg_match('/B\/L|BILL OF LADING|AWB|SHIP|FREIGHT/', $t) => 'Shipping papers',
            (bool) preg_match('/QC|INSPECT|PHOTO|PICTURE/', $t) => 'QC & photos',
            (bool) preg_match('/CUSTOM|DUTY|C88|IMPORT/', $t) => 'Customs',
            default => 'Other',
        };
    }
}
