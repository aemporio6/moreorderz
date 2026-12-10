<?php

namespace App\Services;

/**
 * Owner 10-12 02:23 / 02:40 – "SH-0102 se pata nahi chalta kaun si invoice hai": every record is shown by its FACE, not by its number alone.
 * The face is worked out BY ITSELF from the table's own columns and the central field list – nobody writes it per screen:
 *   code · who (supplier / forwarder / party, from the field's own source) · parent paper (PO / shipment) · how many (cartons, pcs) ·
 *   weight / CBM · money with its currency · main date · status
 * It is one SQL expression on alias t, so every place that names a record uses it: dropdowns (and their search – type "247" or "9193"),
 * saved values, record titles, search, the capture agent. A new table gets its face the day it exists; Registry::LABELS still wins where
 * a hand-made label is better.
 */
class RecordFace
{
    /** Who a record is "of", in this order. */
    public const WHO = ['t_src_suppliers' => 'supplier_name', 't_src_forwarders' => null, 't_inv_parties' => null, 't_account' => "TRIM(CONCAT_WS(' ', NULLIF(x.first_name,''), NULLIF(x.sur_name,'')))", 't_branches' => 'shop_name', 'crm_customers' => 'display_name'];
    /** The paper it belongs to. */
    public const PARENT = ['t_src_po' => "COALESCE(NULLIF(x.po_number,''), x.po_code)", 't_src_shipments' => 'shipment_code', 't_invoices' => 'invoice_no'];
    public const COUNT = [['actual_cartons', 'cartons'], ['planned_cartons', 'cartons'], ['cartons', 'cartons'], ['box_count', 'boxes'], ['actual_shipped_qty', 'pcs'], ['confirmed_qty', 'pcs'], ['planned_qty', 'pcs'], ['qty_ordered', 'pcs'], ['total_qty', 'pcs'], ['qty', 'pcs']];
    public const MONEY = ['total', 'po_total', 'total_cost', 'grand_total', 'payment_amount', 'amount', 'planned_amount', 'amount_gbp', 'total_amount', 'line_total'];
    public const DATE = ['etd', 'po_date', 'd_invoice', 'invoice_date', 'payment_date', 'paid_date', 'd_payment', 'd_order', 'txn_date', 'd_expense', 'eta'];

    private static array $cache = [];

    /** The face of a table as SQL on alias t, or null when its own label is already a name (lists, people, products …). */
    public static function expr(string $table, bool $money = true): ?string
    {
        $k = $table . ($money ? '' : '|nomoney');
        if (array_key_exists($k, self::$cache)) return self::$cache[$k];
        return self::$cache[$k] = self::build($table, $money);
    }

    /** False when the signed-in person may not see a money box this face would show (Phase 9.1 switches, 1.2 money right). */
    public static function moneyFor(string $formKey, string $table, $u): bool
    {
        if (! $u) return true; $cols = array_values(array_intersect(self::MONEY, Registry::columns($table)));
        if (! $cols) return true;
        $hidden = array_merge(Mask::hidden($formKey, $u), Hide::columns($u, $table, array_column(Registry::fields($formKey), 'column_name')));
        return ! array_intersect($cols, $hidden);
    }

    private static function build(string $table, bool $money = true): ?string
    {
        if (preg_match('/^(cat_|sys_|t_account|t_inv_parties|t_src_investors|label_print_log|imp_batches|aud_)/', $table) || ! Registry::columns($table)) return null;      /* people's own details and logs keep their short label */
        $cols = Registry::columns($table); $lc = Registry::labelColumn($table);
        if ($lc && ! preg_match('/(_code|_no|_number|_ref|^id)$/', $lc)) return null;      // already known by a name
        $has = fn (string $c) => in_array($c, $cols, true);
        $parts = [];
        $head = $lc ? "NULLIF(t.$lc,'')" : null; if ($table === 't_src_po' && $has('po_number')) $head = "COALESCE(NULLIF(t.po_number,''), NULLIF(t.po_code,''))";
        $parts[] = "COALESCE(" . ($head ? "$head, " : '') . "CONCAT('#', t." . Registry::pk($table) . "))";
        /* owner 10-12 07:04: the order's own reference (as it came from MY TOOL / the supplier) right after the number – "Order ref: Royaumann-13Jun2024" in the notes, or a ref column */
        foreach (['order_ref', 'supplier_ref', 'supplier_order_no', 'pi_number', 'supplier_invoice_no'] as $rc) if ($has($rc)) { $parts[] = "NULLIF(t.$rc,'')"; break; }
        if ($has('notes')) $parts[] = "IF(t.notes LIKE 'Order ref:%', NULLIF(TRIM(SUBSTRING_INDEX(SUBSTRING(t.notes, 11), '\\n', 1)), ''), NULL)";
        // who and which paper – from the central field list: the field says which table it points to
        $form = RecordService::formOfTable($table); $src = [];
        foreach ($form ? Registry::fields($form) : [] as $f) if (preg_match('/^(table|own):([a-z0-9_]+)/', (string) $f['source'], $m) && $has((string) $f['column_name'])) $src[(string) $f['column_name']] = $m[2];
        foreach (['fk_id_supplier' => 't_src_suppliers', 'fk_id_forwarder' => 't_src_forwarders', 'fk_id_po' => 't_src_po', 'fk_id_shipment' => 't_src_shipments'] as $c => $t) if ($has($c) && ! isset($src[$c])) $src[$c] = $t;
        $strong = false; foreach (array_merge(self::MONEY, array_column(self::COUNT, 0), ['fk_id_po', 'fk_id_shipment']) as $c) if ($has($c)) $strong = true;
        $who = null; foreach (self::WHO as $t => $col) { foreach ($src as $c => $tt) if ($tt === $t && $tt !== $table) { $who = self::sub($t, $col, "t.$c"); break 2; } }
        if ($who) $parts[] = $who;
        foreach (self::PARENT as $t => $col) foreach ($src as $c => $tt) if ($tt === $t && $tt !== $table) { $parts[] = self::sub($t, $col, "t.$c"); break 2; }
        if ($what = self::what($table, $has)) $parts[] = $what;      // what was bought: the first product + how many more
        foreach (self::COUNT as [$c, $unit]) if ($has($c)) { $parts[] = "IF(COALESCE(t.$c,0) > 0, CONCAT(FORMAT(t.$c, 0), ' $unit'), NULL)"; break; }
        if ($has('total_gross_weight')) $parts[] = "IF(COALESCE(t.total_gross_weight,0) > 0, CONCAT(FORMAT(t.total_gross_weight, 0), ' kg'), NULL)";
        if ($has('total_cbm')) $parts[] = "IF(COALESCE(t.total_cbm,0) > 0, CONCAT(FORMAT(t.total_cbm, 1), ' CBM'), NULL)";
        foreach ($money ? self::MONEY : [] as $c) if ($has($c)) {
            $cur = $has('fk_id_currency') ? "(SELECT cu.currency_code FROM cat_currency cu WHERE cu.id = t.fk_id_currency)" : ($has('currency') ? 't.currency' : "''");
            $parts[] = "IF(COALESCE(t.$c,0) <> 0, TRIM(CONCAT(FORMAT(t.$c, 2), ' ', COALESCE($cur, ''))), NULL)"; break;
        }
        foreach (self::DATE as $c) if ($has($c)) { $parts[] = "DATE_FORMAT(t.$c, '%d %b %y')"; break; }
        foreach (['status', 'e_status'] as $c) if ($has($c)) { $parts[] = "NULLIF(t.$c,'')"; break; }
        $paper = $who || $strong; if (! $paper) return null;      /* only real papers: something owed, counted, or of somebody – plain lists keep their own label */
        return count($parts) > 1 ? "(CONVERT(CONCAT_WS(' · ', " . implode(', ', array_map(fn ($p) => "CONVERT($p USING utf8mb4)", $parts)) . ") USING utf8mb4) COLLATE utf8mb4_unicode_ci)" : null;      /* one text kind: searchable with LIKE whatever the columns are */
    }

    /** The goods of a paper, read from its own lines table ({table}_lines) or, for a paper of a PO, from the PO's lines. */
    private static function what(string $table, callable $has): ?string
    {
        $lines = null; $key = null;
        if (Registry::columns($table . '_lines') && ($fk = collect(Registry::columns($table . '_lines'))->first(fn ($c) => str_starts_with($c, 'fk_id_') && str_ends_with($table, substr($c, 6))))) { $lines = $table . '_lines'; $key = "l.$fk = t." . Registry::pk($table); }
        elseif ($table !== 't_src_po' && $has('fk_id_po') && Registry::columns('t_src_po_lines')) { $lines = 't_src_po_lines'; $key = 'l.fk_id_po = t.fk_id_po'; }
        if (! $lines) return null;
        $lc = Registry::columns($lines); $name = in_array('fk_id_product', $lc, true) ? "COALESCE((SELECT NULLIF(pv.product_name_vendor,'') FROM t_product_vendors pv WHERE pv.id = l.fk_id_product), NULLIF(l.sku,''))" : (in_array('sku', $lc, true) ? 'l.sku' : null);
        if (! $name) return null;
        $first = "(SELECT LEFT($name, 40) FROM $lines l WHERE $key ORDER BY l.id LIMIT 1)";
        $more = "(SELECT COUNT(*) - 1 FROM $lines l WHERE $key)";
        return "CONCAT($first, IF($more > 0, CONCAT(' + ', $more, ' more'), ''))";
    }

    private static function sub(string $table, ?string $col, string $key): string
    {
        $col ??= Registry::labelColumn($table) ?: 'id';
        $e = str_contains($col, '(') ? $col : "x.$col";
        return "(SELECT $e FROM $table x WHERE x." . Registry::pk($table) . " = $key LIMIT 1)";
    }

    /** One row's face (for screens that already hold the row id). */
    public static function of(string $table, int $id): ?string
    {
        $e = Registry::LABELS[$table] ?? self::expr($table); if (! $e) return null;
        return (string) (\Illuminate\Support\Facades\DB::table($table . ' as t')->where('t.' . Registry::pk($table), $id)->selectRaw("$e as f")->value('f') ?? '') ?: null;
    }
}
