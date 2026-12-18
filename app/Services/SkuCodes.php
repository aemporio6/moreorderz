<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The letters in front of a SKU (owner 18-12 22:49: "ALX = AliExpress, VAL …, HX …"): what each code means, kept once in the centre.
 * A code is a SUPPLIER (then it points to a supplier of the list), a SALE tag (marketplace / shop / person who listed it) or OTHER.
 * Codes the system finds in the SKUs but nobody has explained yet are listed with how often they are used – nothing is guessed.
 */
class SkuCodes
{
    public const KINDS = ['SUPPLIER' => 'A supplier – bought from them', 'SALE' => 'Where it is sold (marketplace / shop)', 'OTHER' => 'Something else (a person, a range …)'];

    /** code → vendor row, for every code set to a supplier (used by the buy readers next to the supplier's own short code). */
    public static function vendors(): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('mo_sku_codes')) return [];
        return DB::table('mo_sku_codes as c')->join('t_vendors as v', 'v.id', '=', 'c.fk_id_vendor')->where('c.kind', 'SUPPLIER')->get(['c.code', 'v.id', 'v.iso_vendor', 'v.audit_profile'])->keyBy(fn ($c) => mb_strtoupper($c->code))->all();
    }

    private static function codeOf(string $sku): string { return mb_strtoupper((string) preg_replace('/[^A-Za-z].*$/s', '', trim($sku))); }

    public static function list(?object $u): array
    {
        SkuCentre::check($u, []); $ent = (int) Context::ent(); $known = DB::table('mo_sku_codes')->where('fk_id_ent', $ent)->get()->keyBy(fn ($c) => mb_strtoupper($c->code));
        $iso = DB::table('t_vendors')->where('f_active', 1)->whereRaw("TRIM(COALESCE(iso_vendor,'')) <> ''")->pluck('vendor_name', 'iso_vendor')->mapWithKeys(fn ($n, $c) => [mb_strtoupper(trim($c)) => $n])->all(); $seen = [];
        foreach (['t_sales' => 'sku', 't_product_vendors' => 'SKU_VENDOR', 't_product_listings' => 'marketplace_sku'] as $t => $col)      // counted in the database: the letters before the first other sign
            foreach (DB::select("SELECT UPPER(REGEXP_SUBSTR(TRIM($col), '^[A-Za-z]+')) c, COUNT(*) n FROM $t WHERE fk_id_ent = ? AND $col IS NOT NULL GROUP BY c", [$ent]) as $x) { $c = (string) $x->c; if ($c !== '' && strlen($c) <= 6 && preg_match('/^[A-Z]+$/', $c)) $seen[$c] = ($seen[$c] ?? 0) + (int) $x->n; }
        $vend = DB::table('t_vendors')->where('f_active', 1)->orderBy('vendor_name')->get(['id', 'vendor_name', 'iso_vendor'])->map(fn ($v) => ['id' => (int) $v->id, 'name' => $v->vendor_name . ($v->iso_vendor ? ' (' . $v->iso_vendor . ')' : '')])->all(); $rows = [];
        foreach (array_unique(array_merge(array_keys($seen), $known->keys()->all())) as $c) { $k = $known[$c] ?? null; if (! $k && isset($iso[$c])) continue;      // a supplier's own short code explains itself
            if (! $k && ($seen[$c] ?? 0) < 3) continue;
            $rows[] = ['code' => $c, 'used' => $seen[$c] ?? 0, 'kind' => $k->kind ?? null, 'vendor' => $k ? (int) $k->fk_id_vendor : null, 'label' => $k->label ?? '', 'state' => $k ? 'SET' : 'OPEN']; }
        usort($rows, fn ($a, $b) => [$a['state'] === 'SET', -$a['used']] <=> [$b['state'] === 'SET', -$b['used']]);
        return ['rows' => $rows, 'kinds' => self::KINDS, 'vendors' => $vend, 'own_codes' => count($iso), 'open' => count(array_filter($rows, fn ($r) => $r['state'] === 'OPEN'))];
    }

    public static function save(?object $u, array $in): array
    {
        SkuCentre::check($u, []); $c = mb_strtoupper(trim((string) ($in['code'] ?? ''))); $kind = (string) ($in['kind'] ?? ''); $v = (int) ($in['vendor'] ?? 0) ?: null;
        if (! preg_match('/^[A-Z]{1,6}$/', $c)) throw new \InvalidArgumentException('A code is 1 to 6 letters.');
        if ($kind === '') { DB::table('mo_sku_codes')->where('fk_id_ent', Context::ent())->where('code', $c)->delete(); return ['message' => "$c is open again."]; }
        if (! isset(self::KINDS[$kind])) throw new \InvalidArgumentException('Choose what the code means.');
        if ($kind === 'SUPPLIER' && (! $v || ! DB::table('t_vendors')->where('id', $v)->exists())) throw new \InvalidArgumentException('Choose the supplier from the list.');
        DB::table('mo_sku_codes')->updateOrInsert(['fk_id_ent' => Context::ent(), 'code' => $c], ['kind' => $kind, 'fk_id_vendor' => $kind === 'SUPPLIER' ? $v : null, 'label' => mb_substr(trim((string) ($in['label'] ?? '')), 0, 120) ?: null, 'created_by' => $u->id, 'updated_at' => now(), 'created_at' => now()]);
        Audit::log('mo_sku_codes', 0, 'UPDATE', ['code' => $c, 'kind' => $kind, 'vendor' => $v], 'SKU code explained', Context::ent());
        return ['message' => "$c saved – every SKU starting with $c now reads this way."];
    }
}
