<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 19-12 00:10: whatever sheet comes in, the system goes through its SKUs by itself –
 *   OURS     the SKU is one of ours (warehouse SKU, a shop's listing, another name, or found inside it) → it is our inventory;
 *   OUTSIDE  not ours (bought outside: AliExpress, Amazon …). It can get OUR OWN SKU – the system proposes one in the way we gave such SKUs
 *            before (it learns from them), the owner keeps it or types his own. Such a product is marked "outside": known, sold, never stock.
 * The best sellers among the outside SKUs come first, so the ones worth a SKU (or worth stocking) are seen.
 */
class SkuScan
{
    private static function titleOf(?string $raw): string
    {
        foreach ((array) json_decode((string) $raw, true) as $k => $v) if (in_array(mb_strtolower(trim((string) $k)), ['item title', 'title', 'product name', 'item name', 'product'], true) && trim((string) $v) !== '') return mb_substr(trim((string) $v), 0, 250);
        return '';
    }

    /** The way we gave our own SKU to outside products before: the commonest "letters + number" → the next free number. */
    public static function proposal(int $ent): array
    {
        $pre = []; $max = []; $len = [];
        foreach (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('f_outside', 1)->orderByDesc('id')->limit(2000)->pluck('SKU_VENDOR') as $s)
            if (preg_match('/^(.*?[^\d])(\d{2,})$/', trim((string) $s), $m)) { $pre[$m[1]] = ($pre[$m[1]] ?? 0) + 1; $max[$m[1]] = max($max[$m[1]] ?? 0, (int) $m[2]); $len[$m[1]] = max($len[$m[1]] ?? 0, strlen($m[2])); }
        arsort($pre); $p = array_key_first($pre) ?? 'OUT-'; $n = ($max[$p] ?? 0) + 1; $l = $len[$p] ?? 4;
        do { $sku = $p . str_pad((string) $n, $l, '0', STR_PAD_LEFT); $n++; } while (DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('SKU_VENDOR', $sku)->exists());
        return ['sku' => $sku, 'learned' => (bool) $pre, 'pattern' => $p . str_repeat('#', $l)];
    }

    public static function list(?object $u, array $f = []): array
    {
        SkuCentre::check($u, []); $ent = (int) Context::ent(); $days = max(30, min(730, (int) ($f['days'] ?? 180))); $from = date('Y-m-d', strtotime("-$days days"));
        $rows = DB::table('t_sales as s')->leftJoin('t_branches as b', 'b.id', '=', 's.fk_id_branch')->where('s.fk_id_ent', $ent)->where(fn ($w) => $w->whereNull('s.fk_product_id')->orWhere('s.fk_product_id', 0))
            ->whereRaw("TRIM(COALESCE(s.sku,'')) <> ''")->where('s.d_order', '>=', $from)->groupBy('s.sku')
            ->selectRaw("s.sku, COUNT(DISTINCT s.order_no) orders, SUM(s.qty) units, SUM(s.total_amount_gbp) sales, GROUP_CONCAT(DISTINCT b.shop_no) shops, MAX(s.d_order) last, MAX(s.fk_id_marketplace) mp, MAX(s.id) any_id")
            ->orderByDesc('orders')->limit(400)->get();
        $prop = self::proposal($ent); $out = []; $t = ['Not linked SKUs' => 0, 'Ours – found' => 0, 'Outside' => 0, 'Sold 5 times or more' => 0];
        SkuResolver::preload($ent); $hit = []; foreach ($rows as $i => $r) $hit[$i] = SkuResolver::find($ent, (int) $r->mp, (string) $r->sku); SkuResolver::preload(null);
        $names = DB::table('t_product_vendors')->whereIn('id', array_column(array_filter($hit), 0) ?: [0])->pluck('product_name_vendor', 'id'); $raw = DB::table('t_sales')->whereIn('id', $rows->pluck('any_id')->all() ?: [0])->pluck('raw_csv', 'id');
        foreach ($rows as $i => $r) { $found = $hit[$i]; $t['Not linked SKUs']++; $found ? $t['Ours – found']++ : $t['Outside']++; if ($r->orders >= 5) $t['Sold 5 times or more']++;
            $out[] = ['sku' => $r->sku, 'orders' => (int) $r->orders, 'units' => (int) $r->units, 'sales' => round((float) $r->sales, 2), 'shops' => (string) $r->shops, 'last' => substr((string) $r->last, 0, 10),
                'state' => $found ? 'OURS' : 'OUTSIDE', 'product' => $found[0] ?? null, 'how' => $found[1] ?? null, 'product_name' => $found ? (string) ($names[$found[0]] ?? '') : '',
                'title' => self::titleOf($raw[$r->any_id] ?? null), 'hot' => $r->orders >= 5]; }
        return ['rows' => $out, 'tiles' => $t, 'proposal' => $prop, 'days' => $days];
    }

    /** OURS: the SKU is kept as another name of the product (next imports find it). OUTSIDE: a product with our own SKU, marked outside (never stock); the SKU of the sheet becomes its other name. */
    public static function decide(?object $u, array $in): array
    {
        SkuCentre::check($u, []); $ent = (int) Context::ent(); $sku = trim((string) ($in['sku'] ?? '')); $as = (string) ($in['as'] ?? ''); if ($sku === '') throw new \InvalidArgumentException('No SKU.');
        $alias = function (int $pid, string $kind) use ($ent, $sku, $u) { DB::table('mo_sku_aliases')->updateOrInsert(['fk_id_ent' => $ent, 'fk_id_marketplace' => 0, 'kind' => $kind, 'alias_key' => mb_strtolower($sku)], ['fk_id_product' => $pid, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]); };
        if ($as === 'OURS') { $pid = (int) ($in['product'] ?? 0); if (! DB::table('t_product_vendors')->where('id', $pid)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose the product.');
            $alias($pid, 'SKU'); Audit::log('mo_sku_aliases', $pid, 'INSERT', ['alias' => [null, $sku]], 'SKU scan – ours', $ent); return ['message' => "$sku is ours – kept as another name of that product. The next imports find it by itself."]; }
        if ($as !== 'OUTSIDE') throw new \InvalidArgumentException('Choose: ours, or an outside product with our own SKU.');
        $own = trim((string) ($in['own_sku'] ?? '')) ?: self::proposal($ent)['sku']; if (mb_strlen($own) > 50) throw new \InvalidArgumentException('A SKU is at most 50 signs.');
        if ($d = array_filter(SkuCentre::check($u, ['sku' => $own]), fn ($x) => $x['what'] === 'SKU')) throw new \InvalidArgumentException("$own is already " . reset($d)['where'] . ': ' . reset($d)['name'] . '.');
        $id = (int) DB::table('t_product_vendors')->insertGetId(RecordService::fillNotNull('t_product_vendors', array_filter(['fk_id_ent' => $ent, 'fk_id_vendor' => (int) ($in['vendor'] ?? 0) ?: null, 'SKU_VENDOR' => $own, 'product_name_vendor' => mb_substr(trim((string) ($in['name'] ?? '')) ?: $sku, 0, 250), 'e_product_type' => 'pool', 'created_by' => $u->id], fn ($x) => $x !== null) + ['f_active' => 1, 'stock' => 0, 'f_outside' => 1]));
        $alias($id, 'SKU'); Audit::log('t_product_vendors', $id, 'INSERT', ['SKU_VENDOR' => [null, $own], 'outside' => 1, 'sheet_sku' => $sku], 'SKU scan – outside product given our SKU', $ent);
        return ['message' => "$own made for it – an outside product (not stock); $sku is kept as its other name.", 'product' => $id, 'sku' => $own];
    }
}
