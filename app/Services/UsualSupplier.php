<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 03-12 19:23 (the system learns): who a product is bought from. Every PO line notes product → supplier in the one learning place;
 * once the same supplier was used often enough it becomes the product's usual supplier by itself (only where none is set – a supplier set by hand stays),
 * and "Create PO for N" opens with that supplier already chosen.
 */
class UsualSupplier
{
    public static function bought(int $ent, object $p, int $supplier): void
    {
        $sku = trim((string) ($p->SKU_VENDOR ?? '')); if ($sku === '' || $supplier < 1) return;
        Learn::note($ent, 'po.supplier', $sku, (string) $supplier);
        if (empty($p->fk_id_default_supplier) && (int) Learn::auto($ent, 'po.supplier', $sku) === $supplier) {
            DB::table('t_product_vendors')->where('id', $p->id)->update(['fk_id_default_supplier' => $supplier]);
            Audit::log('t_product_vendors', (int) $p->id, 'UPDATE', ['fk_id_default_supplier' => [null, $supplier]], 'Learned: the supplier it is always bought from', $ent);
        }
    }

    /** ['supplier' => id, 'name', 'why', 'sure' (choose it by itself)] or null. */
    public static function of(int $ent, int $productId): ?array
    {
        $p = DB::table('t_product_vendors')->where('id', $productId)->where('fk_id_ent', $ent)->first(['id', 'SKU_VENDOR', 'fk_id_default_supplier']); if (! $p) return null;
        $ok = fn ($id) => $id ? DB::table('t_src_suppliers')->where('id', $id)->where('fk_id_ent', $ent)->where('f_active', 1)->value('supplier_name') : null;
        if ($n = $ok((int) $p->fk_id_default_supplier)) return ['supplier' => (int) $p->fk_id_default_supplier, 'name' => $n, 'why' => 'the usual supplier of this product', 'sure' => true];
        foreach (Learn::suggest($ent, 'po.supplier', (string) $p->SKU_VENDOR, 1) as $l) if ($n = $ok((int) $l['value'])) return ['supplier' => (int) $l['value'], 'name' => $n, 'why' => 'bought from it ' . $l['times'] . ' time' . ($l['times'] === 1 ? '' : 's') . ' before', 'sure' => $l['auto']];
        $h = DB::table('t_src_po_lines as l')->join('t_src_po as o', 'o.id', '=', 'l.fk_id_po')->where('l.fk_id_product', $productId)->where('o.fk_id_ent', $ent)->where('o.f_active', 1)->whereNotIn('o.status', ['CANCELLED'])
            ->groupBy('o.fk_id_supplier')->selectRaw('o.fk_id_supplier s, COUNT(DISTINCT o.id) n, MAX(o.po_date) d')->orderByDesc('n')->orderByDesc('d')->first();
        return $h && ($n = $ok((int) $h->s)) ? ['supplier' => (int) $h->s, 'name' => $n, 'why' => 'on ' . $h->n . ' earlier PO' . ((int) $h->n === 1 ? '' : 's') . ' (last ' . substr((string) $h->d, 0, 10) . ')', 'sure' => (int) $h->n >= Learn::autoAfter($ent)] : null;
    }
}
