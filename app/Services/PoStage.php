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
        $p = self::paidSql($t);
        return "(CASE WHEN COALESCE(`$t`.f_paid_in_full,0) = 1 OR ($p > 0 AND $p >= COALESCE(`$t`.po_total,0) - 0.01) THEN 'Paid in full' WHEN $p > 0 THEN 'Part paid' ELSE 'Not paid' END)";
    }

    /** [id => [stage, paid state, paid amount]] for the rows of a list page. */
    public static function of(array $ids): array
    {
        if (! $ids) return [];
        return DB::table('t_src_po as p')->whereIn('p.id', $ids)->selectRaw('p.id, ' . self::stageSql('p') . ' st, ' . self::paidStateSql('p') . ' ps, ' . self::paidSql('p') . ' pa')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->id => [$r->st, $r->ps, (float) $r->pa]])->all();
    }
}
