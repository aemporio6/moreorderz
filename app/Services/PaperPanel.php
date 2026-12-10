<?php

namespace App\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Phase 15.3 (owner 10-12 09:24, "poore tool mein – har screen"): the side panel the PO has, for the other papers of buying – a shipment,
 * a supplier payment, a sourcing cycle. One shape for all three, read from the paper's own records (reads only, nothing is written):
 * title · steps · what is NEXT with its buttons · what is still open with the press that fixes it · details · tables · its folder.
 * A button "#/create/…" or "#/edit/…" opens its small form over the panel – the person never loses his place in the list.
 */
class PaperPanel
{
    public static function of(string $table, int $id): array
    {
        if (! in_array($table, PaperCards::TABLES, true)) throw new \InvalidArgumentException('This list has no side panel.');
        $ent = (int) Context::ent();
        $row = DB::table($table)->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.');
        $money = RecordFace::moneyFor($table, $table, Auth::user());
        $card = PaperCards::of($table, [$id], $money)[$id] ?? ['card' => [], 'chips' => [], 'money' => null];
        $out = match ($table) { 't_src_shipments' => self::shipment($row, $money), 't_src_payments' => self::payment($row, $money, $card), 't_src_grn' => self::grn($row, $money), 't_src_transfers' => self::transfer($row, $money), 't_src_ownership_transfers' => self::ownerMove($row, $money), 'src_research' => self::research($row, $money), default => self::cycle($row, $money) };
        $c = $card['card'];
        return $out + [
            'table' => $table, 'id' => $id, 'no' => $c['no'] ?? ('#' . $id), 'goods' => $c['goods'] ?? '', 'meta' => $c['meta'] ?? '', 'amount' => $c['amount'] ?? null,
            'units' => (int) ($c['units'] ?? 0), 'cartons' => (int) ($c['cartons'] ?? 0), 'chips' => $card['chips'] ?? [], 'next' => $c['next'] ?? null, 'late' => (bool) ($c['late'] ?? false),
            'full' => '#/rec/' . $table . '/' . $id,
        ];
    }

    private static function d($v): ?string { return $v ? date('d M y', strtotime((string) $v)) : null; }
    /** A person kept as a number is shown by his name. */
    private static function who($v) { return $v && ctype_digit((string) $v) ? (rescue(fn () => trim((string) DB::table('t_account')->where('id', (int) $v)->selectRaw("CONCAT_WS(' ', first_name, sur_name) n")->value('n')), null, false) ?: (string) $v) : $v; }
    private static function f(array $pairs): array { return array_values(array_filter($pairs, fn ($x) => $x[1] !== null && $x[1] !== '')); }

    /** Documents of a paper, grouped the way the PO's folder is. */
    private static function folder($q): array
    {
        $docs = $q->where('f_active', 1)->orderByDesc('id')->limit(60)->get(['id', 'doc_name', 'doc_type', 'doc_category', 'drive_url', 'created_at']);
        return $docs->groupBy(fn ($x) => trim((string) ($x->doc_category ?: $x->doc_type ?: 'Other')) ?: 'Other')
            ->map(fn ($g, $k) => ['kind' => $k, 'n' => $g->count(), 'newest' => self::d($g->first()->created_at), 'items' => $g->take(6)->map(fn ($x) => ['name' => $x->doc_name ?: $x->doc_type, 'url' => $x->drive_url])->values()->all()])->values()->all();
    }

    private static function shipment(object $s, bool $money): array
    {
        $id = (int) $s->id; $today = date('Y-m-d'); $edit = '#/edit/t_src_shipments/' . $id;
        $fw = $s->fk_id_forwarder ? DB::table('t_src_forwarders')->where('id', $s->fk_id_forwarder)->value('forwarder_name') : null;
        $sup = $s->fk_id_supplier ? DB::table('t_src_suppliers')->where('id', $s->fk_id_supplier)->value('supplier_name') : null;
        $links = DB::table('t_src_shipment_po_link as k')->join('t_src_po as p', 'p.id', '=', 'k.fk_id_po')->leftJoin('t_src_suppliers as su', 'su.id', '=', 'p.fk_id_supplier')->where('k.fk_id_shipment', $id)
            ->where(fn ($w) => $w->whereNull('k.f_active')->orWhere('k.f_active', 1))->groupBy('p.id', 'p.po_number', 'p.po_code', 'su.supplier_name')
            ->selectRaw('p.id, p.po_number, p.po_code, su.supplier_name, SUM(COALESCE(k.planned_qty,0)) planned, SUM(COALESCE(k.actual_qty,0)) actual')->get()->keyBy('id');
        if ($s->fk_id_po && ! isset($links[$s->fk_id_po]) && ($p = DB::table('t_src_po as p')->leftJoin('t_src_suppliers as su', 'su.id', '=', 'p.fk_id_supplier')->where('p.id', $s->fk_id_po)->first(['p.id', 'p.po_number', 'p.po_code', 'su.supplier_name'])))
            $links[$p->id] = (object) ['id' => $p->id, 'po_number' => $p->po_number, 'po_code' => $p->po_code, 'supplier_name' => $p->supplier_name, 'planned' => (float) $s->planned_qty, 'actual' => (float) $s->actual_shipped_qty];
        $goods = PaperCards::goodsOfPo($links->keys()->all());
        $grns = DB::table('t_src_grn')->where('f_active', 1)->where('fk_id_shipment', $id)->orderBy('id')->get(['id', 'grn_code', 'grn_date', 'units_received', 'damaged_units', 'missing_units', 'cartons_received', 'posting_status']);
        $posted = $grns->firstWhere('posting_status', 'POSTED');
        $arrived = $s->actual_arrival || in_array(strtoupper((string) $s->status), ['ARRIVED', 'DELIVERED', 'RECEIVED'], true);
        $left = $s->actual_departure || ($s->etd && $s->etd <= $today) || $arrived;
        $late = ! $arrived && $s->eta && $s->eta < $today;
        $units = (float) $s->actual_shipped_qty ?: ((float) $s->confirmed_qty ?: (float) $s->planned_qty); $got = (float) $grns->sum('units_received');
        $steps = [
            ['Booked', true, self::d($s->created_at)],
            ['Left', (bool) $left, $s->actual_departure ? self::d($s->actual_departure) : ($s->etd ? 'ETD ' . self::d($s->etd) : 'no date')],
            ['Arrived', (bool) $arrived, $arrived ? (self::d($s->actual_arrival) ?: 'arrived') : ($s->eta ? 'due ' . self::d($s->eta) . ($late ? ' – late' : '') : 'no ETA')],
            ['Received', $grns->isNotEmpty(), $grns->isNotEmpty() ? number_format($got) . ' units' : 'not yet'],
            ['In stock', (bool) $posted, $posted ? $posted->grn_code . ' · ' . self::d($posted->grn_date) : 'not posted'],
        ];
        $actions = match (true) {
            (bool) $posted => [['See the stock it made', '#/stock/ledger']],
            $grns->isNotEmpty() => [['Open the receipt', '#/panel/t_src_grn/' . (int) $grns->first()->id], ['Change the shipment', $edit]],
            (bool) $arrived => [['Receive it (GRN)', '#/receive/' . $id], ['Change the shipment', $edit]],
            ! $s->fk_id_forwarder => [['Choose the forwarder', $edit . '?focus=fk_id_forwarder'], ['Change the shipment', $edit]],
            ! $s->eta => [['Put in the ETA', $edit . '?focus=eta'], ['Change the shipment', $edit]],
            default => [['It has arrived – put in the date', $edit . '?focus=actual_arrival'], ['Change the shipment', $edit]],
        };
        $open = [];
        if ($links->isEmpty()) $open[] = ['po', 'No purchase order is linked to it', ['Link its PO', $edit . '?focus=fk_id_po']];
        $usual = ! $s->fk_id_forwarder && $s->fk_id_supplier ? (Learn::suggest((int) $s->fk_id_ent, 'ship.forwarder', 'supplier:' . (int) $s->fk_id_supplier, 1)[0] ?? null) : null;      /* 15.10: what was chosen for this supplier before */
        $usualName = $usual ? DB::table('t_src_forwarders')->where('id', (int) $usual['value'])->value('forwarder_name') : null;
        if (! $s->fk_id_forwarder) $open[] = ['fw', 'No forwarder chosen' . ($usualName ? ' – for this supplier it is usually ' . $usualName . ' (' . $usual['why'] . ')' : ''), ['Choose', $edit . '?focus=fk_id_forwarder']];
        if (! $s->eta && ! $arrived) $open[] = ['eta', 'No ETA – nobody knows when it comes', ['Put it in', $edit . '?focus=eta']];
        if ($late) $open[] = ['late', 'It was due ' . self::d($s->eta) . ' and has not arrived', ['It has arrived', $edit . '?focus=actual_arrival']];
        if ($left && ! $arrived && ! $s->container_number && ! $s->booking_number && ! $s->tracking_url) $open[] = ['track', 'On the way without a container, booking or tracking number', ['Add it', $edit . '?focus=container_number']];
        if ((float) $s->actual_cartons <= 0 && (float) $s->planned_cartons <= 0) $open[] = ['ctn', 'No cartons written', ['Add them', $edit . '?focus=planned_cartons']];
        if ($grns->isNotEmpty() && $units > 0 && abs($units - $got) > 0.5) $open[] = ['short', number_format($units) . ' were shipped, ' . number_format($got) . ' received', ['Open the receipt', '#/panel/t_src_grn/' . (int) $grns->first()->id]];
        if ($posted) $open = array_values(array_filter($open, fn ($x) => $x[0] === 'short'));      /* it is in stock – old gaps are history, only a real difference still counts */
        $port = fn ($pid) => $pid ? rescue(fn () => DB::table('cat_ports')->where('id', $pid)->value('port_name'), null, false) : null;
        $checks = [
            ['Shipped = on its POs (units)', $units ?: null, (float) $links->sum(fn ($l) => (float) $l->actual ?: (float) $l->planned) ?: null],
            ['Shipped = received (units)', $units ?: null, $got ?: null],
            ['Cartons sent = cartons received', (float) $s->actual_cartons ?: ((float) $s->planned_cartons ?: null), (float) $grns->sum('cartons_received') ?: null],
        ];
        return [
            'steps' => $steps, 'actions' => $actions, 'open' => $open, 'drive' => $s->tracking_url ?: null, 'drive_label' => '🔎 Track it',
            'fields' => self::f([['Status', $s->status], ['Supplier', $sup], ['Forwarder', $fw], ['How', trim(($s->shipping_mode ?: '') . ' ' . ($s->fcl_lcl ?: '') . ' ' . ($s->container_type ?: '')) ?: null], ['Container', $s->container_number], ['Booking', $s->booking_number],
                ['From', trim(($s->origin_city ?: '') . ' ' . ($port($s->fk_id_port_loading) ?: '')) ?: null], ['To', $port($s->fk_id_port_discharge)], ['Cargo ready', self::d($s->cargo_ready_date)], ['ETD', self::d($s->etd)], ['Left', self::d($s->actual_departure)], ['ETA', self::d($s->eta)], ['Arrived', self::d($s->actual_arrival)],
                ['Units', $units ? number_format($units) : null], ['Cartons', (float) $s->actual_cartons ?: ((float) $s->planned_cartons ?: null)], ['Weight', (float) $s->total_gross_weight > 0 ? number_format((float) $s->total_gross_weight, 1) . ' kg' : null], ['Volume', (float) $s->total_cbm > 0 ? number_format((float) $s->total_cbm, 2) . ' CBM' : null]]),
            'sections' => [
                ['title' => 'Purchase orders on it', 'cols' => [['no', 'PO', 'link'], ['supplier', 'Supplier', ''], ['goods', 'Goods', ''], ['planned', 'Planned', 'num'], ['actual', 'Shipped', 'num']],
                    'rows' => $links->values()->map(fn ($l) => ['no' => $l->po_number ?: $l->po_code, '_panel' => ['t_src_po', (int) $l->id], 'supplier' => $l->supplier_name, 'goods' => $goods[(int) $l->id] ?? '', 'planned' => (float) $l->planned, 'actual' => (float) $l->actual])->all()],
                ['title' => 'Receipts (GRN)', 'cols' => [['code', 'GRN', 'link'], ['date', 'Date', ''], ['units', 'Units', 'num'], ['damaged', 'Damaged', 'num'], ['missing', 'Missing', 'num'], ['cartons', 'Cartons', 'num'], ['posted', 'In stock', 'tick']],
                    'rows' => $grns->map(fn ($g) => ['code' => $g->grn_code ?: '#' . $g->id, '_panel' => ['t_src_grn', (int) $g->id], 'date' => self::d($g->grn_date), 'units' => (float) $g->units_received, 'damaged' => (float) $g->damaged_units, 'missing' => (float) $g->missing_units, 'cartons' => (float) $g->cartons_received, 'posted' => $g->posting_status === 'POSTED'])->all()],
            ],
            'folder' => self::folder(DB::table('t_src_documents')->where('fk_id_shipment', $id)),
            'checks' => array_values(array_map(fn ($c) => ['label' => $c[0], 'is' => $c[1], 'should' => $c[2], 'ok' => $c[1] === null || $c[2] === null || abs((float) $c[1] - (float) $c[2]) < 0.5], $checks)),
        ];
    }

    private static function payment(object $x, bool $money, array $card): array
    {
        $id = (int) $x->id; $edit = '#/edit/t_src_payments/' . $id; $st = strtoupper((string) $x->status); $base = Fx::base();
        $cur = ($x->fk_id_currency ? DB::table('cat_currency')->where('id', $x->fk_id_currency)->value('currency_code') : null) ?: $base;
        $poId = $x->fk_id_po ?: ($x->fk_id_cycle ? DB::table('t_src_po')->where('fk_id_cycle', $x->fk_id_cycle)->where('f_active', 1)->orderBy('id')->value('id') : null);      /* an old payment hangs on its cycle – its PO is the cycle's PO */
        $po = $poId ? DB::table('t_src_po')->where('id', $poId)->first(['id', 'po_number', 'po_code', 'po_total', 'notes']) : null;
        $sup = $x->fk_id_supplier ? DB::table('t_src_suppliers')->where('id', $x->fk_id_supplier)->value('supplier_name') : null;
        $sib = $po ? DB::table('t_src_payments')->where('fk_id_po', $po->id)->where(fn ($w) => $w->whereNull('f_active')->orWhere('f_active', 1))->orderBy('payment_date')->orderBy('id')->get(['id', 'payment_code', 'payment_type', 'payment_amount', 'base_amount', 'payment_date', 'status']) : collect();
        if ($po && ! $sib->contains('id', $id)) $sib->push((object) ['id' => $id, 'payment_code' => $x->payment_code, 'payment_type' => $x->payment_type, 'payment_amount' => $x->payment_amount, 'base_amount' => $x->base_amount, 'payment_date' => $x->payment_date, 'status' => $x->status]);
        $terms = $po ? DB::table('t_src_payment_terms')->where('fk_id_po', $po->id)->where('f_active', 1)->orderBy('term_no')->get(['id', 'term_no', 'milestone', 'pct', 'planned_amount', 'paid_amount', 'due_date', 'due_rule', 'status']) : collect();
        $dead = in_array($st, ['CANCELLED', 'REJECTED', 'FAILED'], true); $paid = $st === 'PAID' || $st === 'COMPLETED' || $st === 'CLEARED'; $approved = $paid || in_array($st, ['APPROVED', 'SCHEDULED'], true) || $x->approved_at;
        $foreign = $cur !== $base; $rateMissing = $foreign && (float) $x->exchange_rate <= 0 && $x->base_amount === null;
        $poPaid = round((float) $sib->whereNotIn('status', ['CANCELLED', 'FAILED', 'REJECTED'])->sum('payment_amount'), 2); $poTotal = $po ? round((float) $po->po_total, 2) : 0.0; $left = round($poTotal - $poPaid, 2);
        $stmt = isset(PaperCards::bankMonths()[substr((string) $x->payment_date, 0, 7)]);      /* is the bank statement of its month in the tool? without it there is nothing to match */
        $steps = [
            ['Entered', true, self::d($x->created_at)],
            ['Approved', (bool) $approved && ! $dead, $x->approved_at ? self::d($x->approved_at) . ($x->approved_by ? ' · ' . $x->approved_by : '') : ($approved && ! $dead ? 'yes' : ($dead ? strtolower($st) : 'waiting'))],
            ['Paid', $paid, $paid ? (self::d($x->payment_date) ?: 'paid') : ($x->payment_date ? 'planned ' . self::d($x->payment_date) : 'no date')],
            ['On the bank', (bool) $x->fk_id_bank_line || ($paid && ! PaperCards::viaBank($x)), $x->fk_id_bank_line ? 'matched' : (PaperCards::viaBank($x) ? ($stmt ? 'not matched' : 'statement of ' . ($x->payment_date ? date('M y', strtotime((string) $x->payment_date)) : 'that month') . ' not loaded') : 'not needed – ' . strtolower((string) ($x->payment_method ?: $x->paid_via ?: 'cash')))],
        ];
        $actions = match (true) {
            $dead => [['Open its PO', '#/panel/t_src_po/' . (int) $poId]],
            ! $paid => [['Change / mark it paid', $edit . '?focus=status'], ['Supplier schedule', '#/supplier-schedule']],
            $paid && ! $x->fk_id_bank_line && PaperCards::viaBank($x) && $stmt => [['Match it on the bank', '#/bank'], ['Change the payment', $edit]],
            $po && $left > 0.009 => [['Record the next payment', '#/create/t_src_payments?fk_id_po=' . $po->id], ['Change the payment', $edit]],
            default => [['Change the payment', $edit]],
        };
        if ($po && ! $dead) $actions[] = ['Open its PO', '#/panel/t_src_po/' . $po->id];
        $actions = array_values(array_filter($actions, fn ($a) => ! str_ends_with($a[1], '/0')));
        $hasDoc = DB::table('t_src_documents')->where('f_active', 1)->where('fk_id_payment', $id)->exists();
        $open = [];
        if (! $po) $open[] = ['po', 'It is not tied to a purchase order', ['Tie it', $edit . '?focus=fk_id_po']];
        if (! $x->payment_date) $open[] = ['date', 'No payment date', ['Put it in', $edit . '?focus=payment_date']];
        if ($rateMissing && $money) $open[] = ['rate', "Paid in $cur without a rate – its value in $base is not known", ['Put in the rate', $edit . '?focus=exchange_rate']];
        if ($paid && ! $x->txn_ref) $open[] = ['ref', 'Paid, but no bank / transfer reference', ['Add it', $edit . '?focus=txn_ref']];
        if ($paid && ! $hasDoc) $open[] = ['doc', 'No receipt / bank slip kept with it', ['Add a document', '#/capture']];
        if (! $x->payment_method) $open[] = ['how', 'How it was paid is not written', ['Choose', $edit . '?focus=payment_method']];
        $ref = $po && preg_match('/^Order ref:\s*([^\r\n]+)/i', (string) $po->notes, $m) ? trim($m[1]) : null;
        $m2 = fn ($v) => $money ? (float) $v : null;
        return [
            'steps' => $steps, 'actions' => $actions, 'open' => $open, 'drive' => null,
            'fields' => self::f([['Status', $x->status], ['Supplier', $sup], ['PO', $po ? ($po->po_number ?: $po->po_code) : null], ['Supplier\'s order ref', $ref], ['Kind', $x->payment_type], ['How', $x->payment_method], ['Paid through', $x->paid_via], ['Date', self::d($x->payment_date)], ['Reference', $x->txn_ref],
                ['Amount', $money ? number_format((float) $x->payment_amount, 2) . ' ' . $cur : null], ['Rate', $money && $foreign && (float) $x->exchange_rate > 0 ? rtrim(rtrim(number_format((float) $x->exchange_rate, 6), '0'), '.') : null], ['In ' . $base, $money && $foreign && $x->base_amount !== null ? number_format((float) $x->base_amount, 2) : null],
                ['Approved by', self::who($x->approved_by)], ['Note', $x->notes ? mb_strimwidth((string) $x->notes, 0, 160, '…') : null]]),
            'sections' => $money ? array_values(array_filter([
                $po ? ['title' => 'Every payment of ' . ($po->po_number ?: $po->po_code), 'note' => number_format($poPaid, 2) . " $cur paid of " . number_format($poTotal, 2) . ($left > 0.009 ? ' · ' . number_format($left, 2) . ' still to pay' : ' · fully paid'),
                    'cols' => [['code', 'No', 'link'], ['date', 'Date', ''], ['type', 'Kind', ''], ['amount', 'Amount', 'money'], ['base', $base, 'money'], ['status', 'Status', 'chip']],
                    'rows' => $sib->map(fn ($p) => ['code' => ($p->payment_code ?: '#' . $p->id) . ((int) $p->id === $id ? '  ← this one' : ''), '_panel' => (int) $p->id === $id ? null : ['t_src_payments', (int) $p->id], 'date' => self::d($p->payment_date), 'type' => $p->payment_type, 'amount' => (float) $p->payment_amount, 'base' => $p->base_amount !== null ? (float) $p->base_amount : null, 'status' => $p->status])->values()->all()] : null,
                $terms->count() ? ['title' => 'Payment schedule of the PO', 'cols' => [['no', '#', ''], ['milestone', 'Milestone', ''], ['pct', '%', 'num'], ['amount', 'Amount', 'money'], ['paid', 'Paid', 'money'], ['due', 'Due', ''], ['status', 'Status', 'chip']],
                    'rows' => $terms->map(fn ($t) => ['no' => (int) $t->term_no . ((int) $t->id === (int) $x->fk_id_term ? ' ←' : ''), 'milestone' => $t->milestone, 'pct' => (float) $t->pct, 'amount' => (float) $t->planned_amount, 'paid' => (float) $t->paid_amount, 'due' => self::d($t->due_date) ?: $t->due_rule, 'status' => $t->status])->all()] : null,
            ])) : [],
            'folder' => self::folder(DB::table('t_src_documents')->where('fk_id_payment', $id)),
            'checks' => $money && $po ? [
                ['label' => 'Payments of the PO ≤ PO total', 'is' => $poPaid, 'should' => $poTotal, 'ok' => $poPaid <= $poTotal + 0.01 || $poTotal == 0.0],
                ['label' => 'Amount × rate = value in ' . $base, 'is' => $foreign && (float) $x->exchange_rate > 0 ? round((float) $x->payment_amount * (float) $x->exchange_rate, 2) : null, 'should' => $foreign && $x->base_amount !== null ? round((float) $x->base_amount, 2) : null,
                    'ok' => ! $foreign || (float) $x->exchange_rate <= 0 || $x->base_amount === null || abs((float) $x->payment_amount * (float) $x->exchange_rate - (float) $x->base_amount) < max(0.05, abs((float) $x->base_amount) * 0.002)],
            ] : [],
        ];
    }

    private static function cycle(object $c, bool $money): array
    {
        $id = (int) $c->id; $edit = '#/edit/t_src_cycles/' . $id;
        try { $pl = CycleAlerts::pipeline(clone $c); } catch (\Throwable $e) { $pl = ['steps' => [], 'current' => null, 'missing' => [], 'progress_pct' => 0]; }
        $steps = array_map(fn ($s) => [preg_replace('/\s*[·\/].*$/u', '', (string) $s['name']), in_array($s['state'], ['done', 'skipped'], true), $s['state'] === 'skipped' ? 'skipped' : ($s['count'] ? $s['count'] . ' record' . ($s['count'] > 1 ? 's' : '') : ($s['state'] === 'missing' ? 'missing' : ($s['state'] === 'current' ? 'now' : '—')))], (array) ($pl['steps'] ?? []));
        $pos = DB::table('t_src_po as p')->leftJoin('t_src_suppliers as s', 's.id', '=', 'p.fk_id_supplier')->leftJoin('cat_currency as cu', 'cu.id', '=', 'p.fk_id_currency')->where('p.fk_id_cycle', $id)->where('p.f_active', 1)->orderBy('p.id')
            ->get(['p.id', 'p.po_number', 'p.po_code', 'p.po_date', 'p.po_total', 'p.status', 's.supplier_name', 'cu.currency_code as cur']);
        $poIds = $pos->pluck('id')->all(); $goods = PaperCards::goodsOfPo($poIds);
        $prods = DB::table('t_src_cycle_products as cp')->leftJoin('t_src_suppliers as s', 's.id', '=', 'cp.fk_id_supplier')->where('cp.fk_id_cycle', $id)->where('cp.f_active', 1)->orderBy('cp.id')->get(['cp.id', 'cp.product_name', 'cp.sku', 'cp.variation', 'cp.target_qty', 'cp.target_unit_cost', 'cp.row_status', 'cp.fk_id_product', 's.supplier_name']);
        $ships = DB::table('t_src_shipments')->where('f_active', 1)->where(fn ($w) => $w->where('fk_id_cycle', $id)->orWhereIn('fk_id_po', $poIds ?: [0]))->orderBy('id')->get(['id', 'shipment_code', 'shipping_mode', 'etd', 'eta', 'actual_arrival', 'status', 'planned_cartons', 'actual_cartons']);
        $pays = DB::table('t_src_payments')->where(fn ($w) => $w->whereNull('f_active')->orWhere('f_active', 1))->where(fn ($w) => $w->where('fk_id_cycle', $id)->orWhereIn('fk_id_po', $poIds ?: [0]))->orderBy('payment_date')->orderBy('id')->get(['id', 'payment_code', 'payment_type', 'payment_amount', 'payment_date', 'status']);
        $closed = in_array(strtoupper((string) $c->status), ['CLOSED', 'CANCELLED', 'COMPLETED'], true);
        $miss = (array) ($pl['missing'] ?? []); $cur = $pl['current'] ?? null;
        /* where a step's record is made – its own screen when it has one, else its form */
        $make = ['rfq' => '#/create/t_src_rfq?fk_id_cycle=' . $id, 'samples' => '#/create/t_src_samples?fk_id_cycle=' . $id, 'po' => '#/direct-po?cycle=' . $id, 'pay' => '#/create/t_src_payments?fk_id_cycle=' . $id . ($poIds ? '&fk_id_po=' . $poIds[0] : ''),
            'production' => '#/create/t_src_production?fk_id_cycle=' . $id, 'qc' => '#/create/t_src_qc?fk_id_cycle=' . $id . ($poIds ? '&fk_id_po=' . $poIds[0] : ''), 'allocation' => '#/create/t_src_allocations?fk_id_cycle=' . $id,
            'shipment' => '#/create/t_src_shipments?fk_id_cycle=' . $id . ($poIds ? '&fk_id_po=' . $poIds[0] : ''), 'freight' => '#/create/t_src_freight?fk_id_cycle=' . $id, 'customs' => '#/create/t_src_customs?fk_id_cycle=' . $id, 'grn' => '#/inbound', 'landed_cost' => '#/inbound'];
        $name = fn ($k) => CycleAlerts::GROUPS[$k] ?? $k;
        $actions = [];
        if (! $closed) { foreach (array_slice($miss, 0, 2) as $k) if (isset($make[$k])) $actions[] = ['Add: ' . preg_replace('/\s*[·\/].*$/u', '', $name($k)), $make[$k]];
            if (! $actions && $cur && isset($make[$cur])) $actions[] = ['Do it: ' . preg_replace('/\s*[·\/].*$/u', '', $name($cur)), $make[$cur]]; }
        $actions[] = ['Open the whole cycle', '#/rec/t_src_cycles/' . $id];
        $open = [];
        foreach ($miss as $k) $open[] = ['miss', 'Step without a record: ' . $name($k), isset($make[$k]) ? ['Add it', $make[$k]] : null];
        if (! $c->drive_folder_url) $open[] = ['folder', 'No Drive folder on this cycle', ['Fill it in', $edit . '?focus=drive_folder_url']];
        if (trim((string) ($c->product_name ?: $c->sku)) === '' && $prods->isEmpty() && ! $poIds) $open[] = ['prod', 'No product named', ['Name it', $edit . '?focus=product_name']];
        if (! $closed && $c->required_delivery_date && $c->required_delivery_date < date('Y-m-d')) $open[] = ['late', 'It was needed by ' . self::d($c->required_delivery_date), ['Change the date', $edit . '?focus=required_delivery_date']];
        if (! $c->fk_id_owner) $open[] = ['owner', 'Nobody owns this cycle', ['Choose the owner', $edit . '?focus=fk_id_owner']];
        if ($closed) $open = [];      /* a closed cycle is done – nothing nags */
        $hist = strtoupper((string) $c->cycle_type) === 'HISTORICAL';
        if ($hist && ! $closed) {      /* an old order kept for the record: its empty steps are not chased – its PO says what is still to pay / to come */
            $open = array_values(array_filter($open, fn ($x) => ! in_array($x[0], ['miss', 'owner', 'late'], true)));
            $actions = array_values(array_filter([$poIds ? ['Open its PO', '#/panel/t_src_po/' . $poIds[0]] : null, ['Open the whole cycle', '#/rec/t_src_cycles/' . $id]]));
            $steps = array_map(fn ($s) => $s[2] === 'missing' || $s[2] === 'now' ? [$s[0], $s[1], '—'] : $s, $steps);
        }
        $who = fn ($v) => $v && ctype_digit((string) $v) ? (rescue(fn () => trim((string) DB::table('t_account')->where('id', (int) $v)->selectRaw("CONCAT_WS(' ', first_name, sur_name) n")->value('n')), null, false) ?: (string) $v) : $v;
        $owner = $c->fk_id_owner ? rescue(fn () => trim((string) DB::table('t_account')->where('id', $c->fk_id_owner)->selectRaw("CONCAT_WS(' ', first_name, sur_name) n")->value('n')) ?: null, null, false) : null;
        $units = (float) $prods->sum('target_qty') ?: (float) $c->target_qty;
        return [
            'steps' => $steps, 'actions' => $actions, 'open' => $open, 'drive' => $c->drive_folder_url ?: null, ...($closed || $hist ? ['late' => false] : []), 'drive_label' => '📁 Open the Drive folder', 'progress' => (int) ($pl['progress_pct'] ?? 0),
            'fields' => self::f([['Status', $c->status], ['Kind', $c->cycle_type], ['Priority', $c->priority], ['Started', self::d($c->sourcing_date)], ['Needed by', self::d($c->required_delivery_date)], ['Asked by', $who($c->requested_by)], ['Owner', $owner], ['Brand', $c->brand],
                ['Supplier\'s order ref', $c->order_ref], ['Target units', $units ? number_format($units) : null], ['Target unit cost', $money && (float) $c->target_unit_cost > 0 ? number_format((float) $c->target_unit_cost, 4) : null], ['Approval', $c->approval_status], ['Note', $c->notes ? mb_strimwidth((string) $c->notes, 0, 160, '…') : null]]),
            'sections' => array_values(array_filter([
                ['title' => 'Products', 'cols' => array_values(array_filter([['name', 'Product', ''], ['sku', 'SKU', ''], ['supplier', 'Supplier', ''], ['qty', 'Target', 'num'], $money ? ['cost', 'Target cost', 'num4'] : null, ['status', 'Status', 'chip']])),
                    'rows' => $prods->map(fn ($p) => ['name' => trim(($p->product_name ?: '') . ($p->variation ? ' · ' . $p->variation : '')), 'sku' => $p->sku, 'supplier' => $p->supplier_name, 'qty' => (float) $p->target_qty, 'cost' => $money ? (float) $p->target_unit_cost : null, 'status' => $p->row_status])->all()],
                ['title' => 'Purchase orders', 'cols' => array_values(array_filter([['no', 'PO', 'link'], ['date', 'Date', ''], ['supplier', 'Supplier', ''], ['goods', 'Goods', ''], $money ? ['total', 'Total', 'money'] : null, $money ? ['cur', '', ''] : null, ['status', 'Status', 'chip']])),
                    'rows' => $pos->map(fn ($p) => ['no' => $p->po_number ?: $p->po_code, '_panel' => ['t_src_po', (int) $p->id], 'date' => self::d($p->po_date), 'supplier' => $p->supplier_name, 'goods' => $goods[(int) $p->id] ?? '', 'total' => $money ? (float) $p->po_total : null, 'cur' => $p->cur, 'status' => $p->status])->all()],
                ['title' => 'Shipments', 'cols' => [['code', 'No', 'link'], ['mode', 'How', ''], ['cartons', 'Cartons', 'num'], ['etd', 'Left', ''], ['eta', 'ETA', ''], ['arrived', 'Arrived', ''], ['status', 'Status', 'chip']],
                    'rows' => $ships->map(fn ($s) => ['code' => $s->shipment_code ?: '#' . $s->id, '_panel' => ['t_src_shipments', (int) $s->id], 'mode' => $s->shipping_mode, 'cartons' => (float) $s->actual_cartons ?: (float) $s->planned_cartons, 'etd' => self::d($s->etd), 'eta' => self::d($s->eta), 'arrived' => self::d($s->actual_arrival), 'status' => $s->status])->all()],
                $money ? ['title' => 'Payments', 'cols' => [['code', 'No', 'link'], ['date', 'Date', ''], ['type', 'Kind', ''], ['amount', 'Amount', 'money'], ['status', 'Status', 'chip']],
                    'rows' => $pays->map(fn ($p) => ['code' => $p->payment_code ?: '#' . $p->id, '_panel' => ['t_src_payments', (int) $p->id], 'date' => self::d($p->payment_date), 'type' => $p->payment_type, 'amount' => (float) $p->payment_amount, 'status' => $p->status])->all()] : null,
            ])),
            'folder' => self::folder(DB::table('t_src_documents')->where('fk_id_cycle', $id)),
            'checks' => [],
        ];
    }
    /** 15.4: a goods receipt – counted → in stock → cost set → damage claimed; its lines, the lots it made, its claim. */
    private static function grn(object $g, bool $money): array
    {
        $id = (int) $g->id; $edit = '#/edit/t_src_grn/' . $id; $posted = strtoupper((string) $g->posting_status) === 'POSTED';
        $ship = $g->fk_id_shipment ? DB::table('t_src_shipments')->where('id', $g->fk_id_shipment)->first(['id', 'shipment_code', 'fk_id_po', 'actual_arrival', 'eta', 'planned_qty', 'actual_shipped_qty', 'confirmed_qty']) : null;
        $lines = DB::table('t_src_grn_lines as l')->leftJoin('t_product_vendors as v', 'v.id', '=', 'l.fk_id_product')->leftJoin('cat_inventory_locations as loc', 'loc.id', '=', 'l.fk_id_location')->where('l.fk_id_grn', $id)->orderBy('l.id')
            ->get(['l.id', 'l.sku', 'l.expected_qty', 'l.received_qty', 'l.accepted_qty', 'l.damaged_qty', 'l.missing_qty', 'l.fk_id_product', 'v.product_name_vendor as name', 'v.SKU_VENDOR', 'loc.location_code as place']);
        $lots = DB::table('fin_lots')->where('source', 'GRN')->where('source_id', $id)->whereNull('voided_at')->orderBy('id')->get(['id', 'lot_code', 'sku', 'qty', 'qty_left', 'unit_cost_gbp', 'landed_status', 'fx_currency', 'unit_cost_cur']);
        $noCost = $lots->filter(fn ($l) => (float) $l->qty_left > 0 && (float) $l->unit_cost_gbp <= 0)->count();
        $bad = (float) $g->damaged_units + (float) $g->missing_units; $claim = strtoupper((string) $g->claim_status); $claimDone = in_array($claim, ['SETTLED', 'CLOSED', 'WAIVED', 'REJECTED'], true);
        $exp = (float) $g->expected_units ?: (float) $lines->sum('expected_qty'); $got = (float) $g->units_received ?: (float) $lines->sum('received_qty');
        $steps = [
            ['Arrived', true, self::d($g->arrival_date ?: ($ship->actual_arrival ?? null)) ?: 'yes'],
            ['Counted', $lines->isNotEmpty() || $got > 0, $got > 0 ? number_format($got) . ' units' : 'no count'],
            ['In stock', $posted, $posted ? (self::d($g->grn_date) ?: 'posted') : 'not posted'],
            ['Cost set', $posted && $lots->isNotEmpty() && $noCost === 0, ! $posted ? '—' : ($lots->isEmpty() ? 'no lot' : ($noCost ? $noCost . ' without' : 'every lot'))],
        ];
        if ($bad > 0) $steps[] = ['Claim', $claimDone, $claim !== '' ? strtolower($claim) : 'not claimed'];
        $cyc = $g->fk_id_cycle ? '#/cycle/' . (int) $g->fk_id_cycle : null;
        $actions = array_values(array_filter(match (true) {
            ! $posted => [$cyc ? ['Post it on its cycle', $cyc] : null, ['Change the receipt', $edit]],
            $noCost > 0 => [['Set the cost of its lots', '#/stock/lots'], $cyc ? ['Landed cost on its cycle', $cyc] : null],
            $bad > 0 && ! $claimDone => [$cyc ? ['Open the claim on its cycle', $cyc] : null, ['Change the receipt', $edit]],
            default => [['See the stock it made', '#/stock/lots'], $ship ? ['Open its shipment', '#/panel/t_src_shipments/' . (int) $ship->id] : null],
        }));
        $open = [];
        if (! $posted) $open[] = ['post', 'Counted but not posted – the units are not in stock', $cyc ? ['Post it', $cyc] : null];
        if (! $g->fk_id_shipment) $open[] = ['ship', 'It is not tied to a shipment', ['Tie it', $edit . '?focus=fk_id_shipment']];
        if ($posted && $noCost > 0) $open[] = ['cost', $noCost . ' of its lots have no cost – their stock counts as worth 0', ['Set the cost', '#/stock/lots']];
        if ($bad > 0 && $claim === '') $open[] = ['claim', number_format($bad) . ' units damaged / missing and nothing claimed', $cyc ? ['Open the claim', $cyc] : null];
        if ($exp > 0 && abs($exp - $got - (float) $g->missing_units) > 0.5 && $got > 0) $open[] = ['diff', number_format($exp) . ' expected, ' . number_format($got) . ' received – the difference is not explained', ['Change the receipt', $edit]];
        if ($posted && ! $g->fk_id_warehouse && $lines->whereNotNull('place')->isEmpty()) $open[] = ['place', 'Where it was put is not written', ['Put it away', '#/putaway']];
        $ccur = $g->fk_id_claim_currency ? DB::table('cat_currency')->where('id', $g->fk_id_claim_currency)->value('currency_code') : null;
        return [
            'steps' => $steps, 'actions' => $actions, 'open' => $open, 'drive' => "/api/grn/$id/pdf", 'drive_label' => '🖨 Goods receipt note (PDF)',
            'fields' => self::f([['Status', $posted ? 'In stock (posted)' : ($g->status ?: 'Not posted')], ['Receipt date', self::d($g->grn_date)], ['Arrived', self::d($g->arrival_date)], ['Shipment', $ship->shipment_code ?? null], ['Received by', self::who($g->received_by)], ['Expected', $exp ? number_format($exp) . ' units' : null], ['Received', number_format($got) . ' units'],
                ['Damaged', (float) $g->damaged_units > 0 ? number_format((float) $g->damaged_units) : null], ['Missing', (float) $g->missing_units > 0 ? number_format((float) $g->missing_units) : null], ['Cartons', (float) $g->cartons_received > 0 ? number_format((float) $g->cartons_received) . ((float) $g->expected_cartons > 0 ? ' of ' . number_format((float) $g->expected_cartons) : '') : null],
                ['QC on receiving', $g->receiving_qc_status], ['Claim', $claim !== '' ? ucfirst(strtolower($claim)) . ($g->claim_settled_as ? ' as ' . strtolower((string) $g->claim_settled_as) : '') : null], ['Claim amount', $money && (float) $g->claim_amount > 0 ? number_format((float) $g->claim_amount, 2) . ' ' . ($ccur ?: '') : null], ['Claim ref', $g->claim_reference],
                ['Approved by', self::who($g->approved_by)], ['Note', $g->notes ? mb_strimwidth((string) $g->notes, 0, 160, '…') : null]]),
            'sections' => [
                ['title' => 'Lines', 'cols' => [['sku', 'SKU', ''], ['name', 'Product', ''], ['expected', 'Expected', 'num'], ['received', 'Received', 'num'], ['damaged', 'Damaged', 'num'], ['missing', 'Missing', 'num'], ['place', 'Put in', '']],
                    'rows' => $lines->map(fn ($l) => ['sku' => $l->SKU_VENDOR ?: $l->sku, 'name' => $l->name, 'expected' => (float) $l->expected_qty, 'received' => (float) $l->received_qty, 'damaged' => (float) $l->damaged_qty, 'missing' => (float) $l->missing_qty, 'place' => $l->place])->all()],
                ['title' => 'Stock lots it made', 'cols' => array_values(array_filter([['lot', 'Lot', ''], ['sku', 'SKU', ''], ['qty', 'Units', 'num'], ['left', 'Left', 'num'], $money ? ['cost', 'Unit cost', 'num4'] : null, ['landed', 'Cost is', 'chip']])),
                    'rows' => $lots->map(fn ($l) => ['lot' => $l->lot_code ?: '#' . $l->id, 'sku' => $l->sku, 'qty' => (float) $l->qty, 'left' => (float) $l->qty_left, 'cost' => $money ? (float) $l->unit_cost_gbp : null, 'landed' => (float) $l->unit_cost_gbp <= 0 ? 'missing' : ($l->landed_status ?: 'set')])->all()],
            ],
            'folder' => self::folder(DB::table('t_src_documents')->where('fk_id_grn', $id)),
            'checks' => [
                ['label' => 'Expected = received + missing (units)', 'is' => $got + (float) $g->missing_units ?: null, 'should' => $exp ?: null, 'ok' => ! $exp || abs($exp - $got - (float) $g->missing_units) < 0.5],
                ['label' => 'Lines add up to the receipt (units)', 'is' => (float) $lines->sum('received_qty') ?: null, 'should' => (float) $g->units_received ?: null, 'ok' => ! (float) $g->units_received || $lines->isEmpty() || abs((float) $lines->sum('received_qty') - (float) $g->units_received) < 0.5],
                ['label' => 'Units in its lots = accepted units', 'is' => $posted ? (float) $lots->sum('qty') ?: null : null, 'should' => $posted ? ((float) $lines->sum('accepted_qty') ?: ($got - (float) $g->damaged_units ?: null)) : null, 'ok' => ! $posted || $lots->isEmpty() || abs((float) $lots->sum('qty') - ((float) $lines->sum('accepted_qty') ?: ($got - (float) $g->damaged_units))) < 0.5],
            ],
        ];
    }
    /** 15.4: a transfer between warehouses – asked → confirmed → sent → received. */
    private static function transfer(object $t, bool $money): array
    {
        $id = (int) $t->id; $edit = '#/edit/t_src_transfers/' . $id; [$next, $late, $stage] = PaperCards::transferState($t);
        $wh = fn ($w) => $w ? DB::table('cat_inventory_locations')->where('id', $w)->value('location_name') : null;
        $req = (float) $t->qty_requested; $conf = (float) $t->qty_confirmed; $disp = (float) $t->qty_dispatched; $rec = (float) $t->qty_received; $done = $stage === 'Received'; $dead = $stage === 'Cancelled';
        $steps = [['Asked', $req > 0, $req > 0 ? number_format($req) . ' units' : 'no quantity'], ['Confirmed', $conf > 0 || $disp > 0, $conf > 0 ? number_format($conf) : '—'], ['Sent', $disp > 0, $disp > 0 ? number_format($disp) . ($t->transfer_date ? ' · ' . self::d($t->transfer_date) : '') : 'not sent'], ['Received', $done, $rec > 0 ? number_format($rec) . ($t->actual_arrival ? ' · ' . self::d($t->actual_arrival) : '') : ($t->expected_arrival ? 'due ' . self::d($t->expected_arrival) : '—')]];
        $actions = $done || $dead ? [['Stock ledger', '#/stock/ledger']] : ($disp <= 0 ? [[$conf > 0 ? 'It was sent – put in how many' : 'Confirm how many can go', $edit . '?focus=' . ($conf > 0 ? 'qty_dispatched' : 'qty_confirmed')], ['Change the transfer', $edit]] : [['It arrived – put in what came', $edit . '?focus=qty_received'], ['Change the transfer', $edit]]);
        $open = [];
        if (! $done && ! $dead) {
            if (! $t->fk_id_warehouse_src) $open[] = ['from', 'Where it leaves from is not chosen', ['Choose', $edit . '?focus=fk_id_warehouse_src']];
            if (! $t->fk_id_warehouse_dest && ! $t->seller_account) $open[] = ['to', 'Where it goes is not chosen', ['Choose', $edit . '?focus=fk_id_warehouse_dest']];
            if ($disp > 0 && ! $t->expected_arrival) $open[] = ['eta', 'Sent, with no date it should arrive', ['Put it in', $edit . '?focus=expected_arrival']];
            if ($late) $open[] = ['late', 'It was due ' . self::d($t->expected_arrival) . ' and is not received', ['It arrived', $edit . '?focus=qty_received']];
        }
        if ($done && $disp > 0 && abs($disp - $rec - (float) $t->qty_missing) > 0.5) $open[] = ['diff', number_format($disp) . ' sent, ' . number_format($rec) . ' received – the difference is not explained', ['Change the transfer', $edit]];
        return [
            'steps' => $steps, 'actions' => $actions, 'open' => $open, 'drive' => null,
            'fields' => self::f([['Status', $t->status ?: $stage], ['Product', $t->sku], ['From', $wh($t->fk_id_warehouse_src)], ['To', $wh($t->fk_id_warehouse_dest) ?: $t->seller_account], ['Sent on', self::d($t->transfer_date)], ['Due', self::d($t->expected_arrival)], ['Arrived', self::d($t->actual_arrival)],
                ['In transit', (float) $t->qty_in_transit > 0 ? number_format((float) $t->qty_in_transit) : null], ['Accepted', (float) $t->qty_accepted > 0 ? number_format((float) $t->qty_accepted) : null], ['Damaged', (float) $t->qty_damaged > 0 ? number_format((float) $t->qty_damaged) : null], ['Missing', (float) $t->qty_missing > 0 ? number_format((float) $t->qty_missing) : null],
                ['Cost of moving it', $money && (float) $t->transfer_cost > 0 ? number_format((float) $t->transfer_cost, 2) : null], ['Note', $t->notes ? mb_strimwidth((string) $t->notes, 0, 160, '…') : null]]),
            'sections' => [], 'folder' => [],
            'checks' => [['label' => 'Sent = received + missing (units)', 'is' => $rec + (float) $t->qty_missing ?: null, 'should' => $disp ?: null, 'ok' => ! $disp || ! $rec || abs($disp - $rec - (float) $t->qty_missing) < 0.5]],
        ];
    }
    /** A change of owner of stock: whose it was, whose it is now, how many, from which lot. */
    private static function ownerMove(object $o, bool $money): array
    {
        $id = (int) $o->id; $edit = '#/edit/t_src_ownership_transfers/' . $id; [, $miss] = PaperCards::ownerMoveState($o);
        $lot = $o->fk_id_lot ? DB::table('fin_lots')->where('id', $o->fk_id_lot)->first(['id', 'lot_code', 'sku', 'qty', 'qty_left', 'unit_cost_gbp']) : null;
        $focus = ['who gets it' => 'fk_id_owner_to', 'how many units' => 'transfer_qty', 'which stock' => 'sku', 'the date' => 'transfer_date'];
        return [
            'steps' => [['Whose it was', true, PaperCards::person($o->fk_id_owner_from) ?: 'Company'], ['Whose it is now', (bool) $o->fk_id_owner_to, PaperCards::person($o->fk_id_owner_to) ?: 'not chosen'], ['How many', (float) $o->transfer_qty > 0, (float) $o->transfer_qty > 0 ? number_format((float) $o->transfer_qty) . ' units' : '—'], ['Recorded', ! $miss, ! $miss ? (self::d($o->transfer_date) ?: 'yes') : 'not complete']],
            'actions' => $miss ? [['Fill in ' . $miss[0], $edit . '?focus=' . $focus[$miss[0]]], ['Change it', $edit]] : [['Lots & owners', '#/stock/lots'], ['Change it', $edit]],
            'open' => array_map(fn ($m) => ['miss', ucfirst($m) . ' is not written', ['Fill it in', $edit . '?focus=' . $focus[$m]]], $miss), 'drive' => null,
            'fields' => self::f([['Kind', $o->status], ['Product', $o->sku], ['Units', (float) $o->transfer_qty > 0 ? number_format((float) $o->transfer_qty) : null], ['Value', $money && (float) $o->transfer_value > 0 ? number_format((float) $o->transfer_value, 2) : null], ['Date', self::d($o->transfer_date)], ['Why', $o->reason]]),
            'sections' => $lot ? [['title' => 'The lot', 'cols' => array_values(array_filter([['lot', 'Lot', ''], ['sku', 'SKU', ''], ['qty', 'Units', 'num'], ['left', 'Left', 'num'], $money ? ['cost', 'Unit cost', 'num4'] : null])), 'rows' => [['lot' => $lot->lot_code ?: '#' . $lot->id, 'sku' => $lot->sku, 'qty' => (float) $lot->qty, 'left' => (float) $lot->qty_left, 'cost' => $money ? (float) $lot->unit_cost_gbp : null]]]] : [],
            'folder' => [], 'late' => (bool) $miss,
            'checks' => $lot ? [['label' => 'Units moved ≤ units of the lot', 'is' => (float) $o->transfer_qty, 'should' => (float) $lot->qty, 'ok' => (float) $o->transfer_qty <= (float) $lot->qty + 0.5]] : [],
        ];
    }

    /** Product research: idea → numbers → shortlist → decided; the sums it was judged by. */
    private static function research(object $r, bool $money): array
    {
        $id = (int) $r->id; $edit = '#/edit/src_research/' . $id; $st = strtoupper((string) $r->status); [, $miss, $closed] = PaperCards::researchState($r);
        $focus = ['the selling price' => 'target_sell_price', 'the unit cost' => 'est_unit_cost', 'units a month' => 'est_monthly_units'];
        $sell = (float) $r->target_sell_price; $cost = (float) $r->est_unit_cost + (float) $r->est_freight_per_unit; $fees = $sell * ((float) $r->est_fee_pct + (float) $r->est_ad_pct) / 100; $profit = $sell - $cost - $fees;
        $comp = DB::table('src_research_competitors')->where('fk_id_research', $id)->count(); $sups = DB::table('src_research_suppliers')->where('fk_id_research', $id)->count();
        $open = array_map(fn ($m) => ['miss', ucfirst($m) . ' is not written', ['Fill it in', $edit . '?focus=' . $focus[$m]]], $closed ? [] : $miss);
        if (! $closed && ! $comp) $open[] = ['comp', 'No competitor looked at', ['Open the research', '#/rec/src_research/' . $id]];
        if (! $closed && ! $sups) $open[] = ['sup', 'No supplier found yet', ['Open the research', '#/rec/src_research/' . $id]];
        if ($st === 'GO' && ! $r->fk_id_cycle) $open[] = ['cycle', 'It is Go, but no buying cycle was made', ['Open the research', '#/rec/src_research/' . $id]];
        return [
            'steps' => [['Idea', true, self::d($r->created_at)], ['Numbers', ! $miss, $miss ? count($miss) . ' missing' : 'in'], ['Looked around', $comp > 0 && $sups > 0, $comp . ' competitor(s) · ' . $sups . ' supplier(s)'], ['Decided', $closed, $closed ? strtolower(str_replace('_', ' ', $st)) . ($r->decided_at ? ' · ' . self::d($r->decided_at) : '') : 'not yet']],
            'actions' => array_values(array_filter([$closed ? null : ($miss ? ['Fill in ' . $miss[0], $edit . '?focus=' . $focus[$miss[0]]] : ['Decide – open the research', '#/rec/src_research/' . $id]), $r->fk_id_cycle ? ['Open its buying cycle', '#/panel/t_src_cycles/' . (int) $r->fk_id_cycle] : null, ['Change it', $edit]])),
            'open' => $open, 'drive' => null,
            'fields' => self::f([['Status', $r->status], ['Country', $r->target_country], ['Keywords', $r->keywords], ['Units a month', (float) $r->est_monthly_units > 0 ? number_format((float) $r->est_monthly_units) : null], ['Demand', $r->demand_level], ['Competition', $r->competition_level], ['Season', $r->seasonality], ['Risks', $r->risk_flags],
                ['Competitors sell at', $money && (float) $r->competitor_price_high > 0 ? number_format((float) $r->competitor_price_low, 2) . ' – ' . number_format((float) $r->competitor_price_high, 2) : null], ['Why decided', $r->decision_reason], ['Note', $r->notes ? mb_strimwidth((string) $r->notes, 0, 160, '…') : null]]),
            'sections' => $money && $sell > 0 ? [['title' => 'The sum for one unit', 'note' => 'From the numbers on the research – ' . ($r->currency ?: ''), 'cols' => [['what', 'What', ''], ['amount', 'Amount', 'money']],
                'rows' => [['what' => 'Selling price', 'amount' => $sell], ['what' => 'Cost of the unit', 'amount' => -(float) $r->est_unit_cost], ['what' => 'Freight', 'amount' => -(float) $r->est_freight_per_unit], ['what' => 'Marketplace fees + ads (' . ((float) $r->est_fee_pct + (float) $r->est_ad_pct) . ' %)', 'amount' => -round($fees, 2)], ['what' => 'Left for us', 'amount' => round($profit, 2)]]]] : [],
            'folder' => [],
            'checks' => $money && $sell > 0 && $r->est_margin_pct !== null ? [['label' => 'Margin written = margin worked out (%)', 'is' => round((float) $r->est_margin_pct, 1), 'should' => round($profit / $sell * 100, 1), 'ok' => abs((float) $r->est_margin_pct - $profit / $sell * 100) < 1.0]] : [],
        ];
    }
}
