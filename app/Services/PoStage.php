<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 10-12 07:15: every PO says where it is – Draft, Confirmed, In production, On the way (in transit), Arrived, Partly received,
 * Received, Closed, Cancelled – and how much is paid (Not paid / Part paid / Paid in full), worked out from its own shipments,
 * receipts and payments (never typed, never written to the PO). One SQL on alias $t, used by the list column and its filter.
 */
class PoStage
{
    public const STAGES = ['Draft', 'Confirmed', 'In production', 'On the way', 'Arrived', 'Partly received', 'Received', 'Closed', 'Cancelled'];
    public const PAID = ['Not paid', 'Part paid', 'Paid in full'];

    public static function paidSql(string $t): string
    {
        return "(SELECT COALESCE(SUM(x.payment_amount),0) FROM t_src_payments x WHERE x.fk_id_po = `$t`.id AND COALESCE(x.f_active,1) = 1)";
    }

    private static function ship(string $t, string $more = ''): string
    {
        return "EXISTS (SELECT 1 FROM t_src_shipments s WHERE s.f_active = 1 AND (s.fk_id_po = `$t`.id OR s.id IN (SELECT k.fk_id_shipment FROM t_src_shipment_po_link k WHERE k.fk_id_po = `$t`.id))$more)";
    }

    public static function stageSql(string $t): string
    {
        $ord = "(SELECT COALESCE(SUM(l.qty_ordered),0) FROM t_src_po_lines l WHERE l.fk_id_po = `$t`.id AND l.f_active = 1 AND COALESCE(l.line_type,'PRODUCT') = 'PRODUCT')";
        $rec = "(SELECT COALESCE(SUM(g.received_qty),0) FROM t_src_grn_lines g JOIN t_src_po_lines l ON l.id = g.fk_id_po_line WHERE l.fk_id_po = `$t`.id)";
        $st = "UPPER(COALESCE(`$t`.status,''))";
        $arr = " AND (s.actual_arrival IS NOT NULL OR UPPER(COALESCE(s.status,'')) IN ('ARRIVED','DELIVERED','RECEIVED','CLOSED','COMPLETED'))";
        return "(CASE WHEN $st = 'CANCELLED' THEN 'Cancelled' WHEN $st IN ('CLOSED','COMPLETED') THEN 'Closed'"
            . " WHEN $rec > 0 AND $rec >= $ord THEN 'Received' WHEN $rec > 0 THEN 'Partly received'"
            . " WHEN " . self::ship($t, $arr) . " THEN 'Arrived' WHEN " . self::ship($t) . " OR $st IN ('SHIPPED','IN_TRANSIT','IN TRANSIT') THEN 'On the way'"
            . " WHEN $st IN ('','DRAFT') THEN 'Draft' WHEN $st LIKE '%PRODUCTION%' OR (`$t`.expected_production_date IS NOT NULL AND `$t`.expected_production_date >= CURDATE()) THEN 'In production'"
            . " ELSE 'Confirmed' END)";
    }

    public static function paidStateSql(string $t): string
    {
        $p = self::paidSql($t); $w = "(SELECT COALESCE(SUM(w.waived_amount),0) FROM t_src_payment_terms w WHERE w.fk_id_po = `$t`.id AND w.f_active = 1 AND w.waived_at IS NOT NULL)";      /* what the Owner marked as not owed */
        return "(CASE WHEN COALESCE(`$t`.f_paid_in_full,0) = 1 OR ($p > 0 AND $p + $w >= COALESCE(`$t`.po_total,0) - 0.01) THEN 'Paid in full' WHEN $p > 0 THEN 'Part paid' ELSE 'Not paid' END)";
    }

    /** [id => [stage, paid state, paid amount]] for the rows of a list page. */
    public static function of(array $ids): array
    {
        if (! $ids) return [];
        return DB::table('t_src_po as p')->whereIn('p.id', $ids)->selectRaw('p.id, ' . self::stageSql('p') . ' st, ' . self::paidStateSql('p') . ' ps, ' . self::paidSql('p') . ' pa')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->id => [$r->st, $r->ps, (float) $r->pa]])->all();
    }

    /**
     * Owner 10-12 07:19 / 07:21 (MY TOOL as a reference only – ours goes further): each PO row tells, without opening it, what was bought, what is next
     * and where the money stands – [order card, money card, chips] per id. Everything read from the PO's own lines, payments, shipments and receipts.
     */
    public static function cards(array $ids, bool $money = true): array
    {
        if (! $ids) return [];
        $rows = DB::table('t_src_po as p')->leftJoin('t_src_suppliers as s', 's.id', '=', 'p.fk_id_supplier')->leftJoin('cat_currency as c', 'c.id', '=', 'p.fk_id_currency')->whereIn('p.id', $ids)
            ->selectRaw('p.id, p.po_number, p.po_code, p.po_date, p.po_total, p.exchange_rate, p.fk_id_ent, p.expected_production_date, p.notes, p.status, s.supplier_name, c.currency_code cur, '
                . self::stageSql('p') . ' st, ' . self::paidSql('p') . ' paid')->get();
        $lines = DB::table('t_src_po_lines as l')->leftJoin('t_product_vendors as v', 'v.id', '=', 'l.fk_id_product')->whereIn('l.fk_id_po', $ids)->where('l.f_active', 1)->whereRaw("COALESCE(l.line_type,'PRODUCT') = 'PRODUCT'")
            ->orderBy('l.id')->get(['l.fk_id_po', 'l.qty_ordered', 'l.sku', 'l.line_notes', 'v.product_name_vendor', 'v.SKU_VENDOR'])->groupBy('fk_id_po');
        $ships = DB::table('t_src_shipments as s')->leftJoin('t_src_shipment_po_link as k', 'k.fk_id_shipment', '=', 's.id')->where('s.f_active', 1)
            ->where(fn ($w) => $w->whereIn('s.fk_id_po', $ids)->orWhereIn('k.fk_id_po', $ids))->orderByDesc('s.id')->get(['s.fk_id_po', 'k.fk_id_po as kpo', 's.shipment_code', 's.eta', 's.actual_arrival', 's.shipping_mode', 's.container_number', DB::raw('COALESCE(NULLIF(s.actual_cartons,0), s.planned_cartons, 0) ctn')]);
        $shipOf = []; foreach ($ships as $x) foreach (array_filter([(int) $x->fk_id_po, (int) $x->kpo]) as $po) $shipOf[$po] ??= $x;
        $goodsOf = PaperCards::goodsOfPo(array_map('intval', $ids));
        $waivedOf = \Illuminate\Support\Facades\Schema::hasColumn('t_src_payment_terms', 'waived_amount') ? DB::table('t_src_payment_terms')->whereIn('fk_id_po', $ids)->where('f_active', 1)->whereNotNull('waived_at')->groupBy('fk_id_po')->selectRaw('fk_id_po p, SUM(waived_amount) w')->pluck('w', 'p')->all() : [];      /* product lines → the cycle's products → a line's own note */
        $base = Fx::base(); $today = date('Y-m-d'); $out = [];
        /* owner 10-12 07:44: under the number – cartons, amount, the Drive folder and the documents of the order */
        $ctn = []; foreach ($ships as $x) foreach (array_unique(array_filter([(int) $x->fk_id_po, (int) $x->kpo])) as $po) $ctn[$po] = ($ctn[$po] ?? 0) + (int) ($x->ctn ?? 0);
        $docs = DB::table('t_src_documents')->whereIn('fk_id_po', $ids)->where('f_active', 1)->groupBy('fk_id_po')->selectRaw('fk_id_po p, COUNT(*) n')->pluck('n', 'p');
        $drive = DB::table('t_src_po as p')->join('t_src_cycles as c', 'c.id', '=', 'p.fk_id_cycle')->whereIn('p.id', $ids)->whereNotNull('c.drive_folder_url')->where('c.drive_folder_url', '<>', '')->pluck('c.drive_folder_url', 'p.id');
        foreach ($rows as $r) {
            $id = (int) $r->id; $ls = $lines[$id] ?? collect(); $units = (int) $ls->sum('qty_ordered');
            $name = (string) ($goodsOf[$id] ?? '');      /* an old MY TOOL line carries its goods in its note */
            $goods = $name !== '' ? $name : 'No goods on the PO yet';
            $ref = preg_match('/^Order ref:\s*([^\r\n]+)/i', (string) $r->notes, $m) ? trim($m[1]) : null;
            $cur = $r->cur ?: $base; $total = round((float) $r->po_total, 2); $paid = round((float) $r->paid, 2); $left = max(0, round($total - $paid - (float) ($waivedOf[$id] ?? 0), 2));      /* what the Owner marked as not owed is not asked */
            $pct = $total > 0 ? (int) min(100, floor($paid / $total * 100)) : ($paid > 0 ? 100 : 0);
            $rate = (float) $r->exchange_rate; if ($rate <= 0 && $cur !== $base) { try { $rate = Fx::rate($cur, (string) ($r->po_date ?: $today), (int) $r->fk_id_ent); } catch (\RuntimeException $e) { $rate = 0; } }
            $inBase = $cur === $base ? null : ($rate > 0 ? round($total * $rate, 0) : null);
            $sh = $shipOf[$id] ?? null; $amt = fn ($v) => number_format($v, 2) . ' ' . $cur;
            $toPay = $left > 0.009 ? ($money ? $amt($left) . ' is still to pay to the supplier' : 'money still to pay') : 'the supplier is paid in full';
            $next = match ($r->st) {
                'Draft' => 'Confirm the PO with the supplier',
                'Cancelled' => 'Cancelled – nothing to do',
                'Closed' => 'Closed',
                'Received' => $left > 0.009 ? 'Pay the balance — ' . $toPay : 'Done – received and paid',
                'Partly received' => 'Receive the rest — some units are still to come',
                'Arrived' => 'Receive it into stock — ' . ($sh->shipment_code ?? 'the shipment') . ' has arrived',
                'On the way' => 'Wait for it to arrive — ' . ($sh ? ($sh->shipment_code ?: 'shipment') . ($sh->eta ? ($sh->eta < $today ? ' was due ' : ' is due ') . date('d M y', strtotime($sh->eta)) . ($sh->eta < $today ? ' (late)' : '') : ' (no ETA yet)') : 'no shipment booked'),
                'In production' => ($paid <= 0 && $total > 0 ? 'Pay the deposit — ' : 'In production — ') . ($r->expected_production_date ? 'ready ' . date('d M y', strtotime($r->expected_production_date)) . ' · ' : '') . $toPay,
                default => ($paid <= 0 && $total > 0 ? 'Pay the deposit — ' . $toPay : 'Book the shipment — ' . $toPay),
            };
            $late = $r->st === 'On the way' && $sh && $sh->eta && $sh->eta < $today;
            $out[$id] = [
                'order' => ['no' => $r->po_number ?: $r->po_code, 'units' => $units, 'cartons' => (int) ($ctn[$id] ?? 0), 'amount' => $money && $total > 0 ? number_format($total, 0) . ' ' . $cur : null, 'docs' => (int) ($docs[$id] ?? 0), 'drive' => $drive[$id] ?? null, 'goods' => $goods, 'next' => $next, 'late' => $late,
                    'meta' => implode(' · ', array_filter([$r->supplier_name, $r->po_date ? date('d M y', strtotime($r->po_date)) : null, $ref ? 'Ref ' . $ref : null, $sh && $sh->shipping_mode ? ucfirst(strtolower($sh->shipping_mode)) : null, $sh->container_number ?? null]))],
                'money' => $money ? ['total' => $total, 'cur' => $cur, 'base' => $inBase, 'base_cur' => $base, 'pct' => $pct, 'left' => $left] : null,
                'chips' => array_values(array_filter([$r->st, $pct >= 100 || ($paid > 0 && $left <= 0.009) ? 'Paid' : ($pct > 0 ? ($r->st === 'Confirmed' || $r->st === 'In production' ? 'Deposit paid' : 'Part paid') : ($total > 0 ? 'Not paid' : null)), $late ? 'Late' : null])),
            ];
        }
        return $out;
    }
}
