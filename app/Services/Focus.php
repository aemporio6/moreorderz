<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 09-12 20:58 – "Focus": next to the company (books) switch, one picker to narrow the WHOLE tool to what you want to look at:
 * shops (by marketplace, with logos), marketplaces, our limited companies, people (owner / seller / supervisor / listing manager / handler
 * of a shop) and brands. Several of each may be ticked. It only narrows what a person may already see (never widens), it is kept for the
 * session, and every screen that follows the shop scope follows it by itself (Perm::shops). Brands narrow the product lists.
 */
class Focus
{
    private static ?array $cache = null;
    public static bool $off = false;      // permission checks (may he open this shop?) never use the focus – only what is shown

    public static function get(): array
    {
        try { $f = session('mo_focus'); } catch (\Throwable $e) { $f = null; }
        return is_array($f) ? $f : [];
    }

    /** The shops the focus leaves, or null when nothing narrows by shop. */
    public static function shopIds(?object $u): ?array
    {
        if (self::$off) return null;
        $f = self::get(); $dims = array_filter(['shops' => $f['shops'] ?? [], 'marketplaces' => $f['marketplaces'] ?? [], 'companies' => $f['companies'] ?? [], 'people' => $f['people'] ?? []]);
        if (! $dims) return null;
        $key = md5(json_encode($dims)); if (self::$cache && self::$cache[0] === $key) return self::$cache[1];
        $ids = null;
        foreach ($dims as $d => $vals) {
            $vals = array_map('intval', (array) $vals);
            $q = DB::table('t_branches')->where('f_active', 1);
            if ($d === 'shops') $q->whereIn('id', $vals);
            if ($d === 'marketplaces') $q->whereIn('fk_id_marketplace', $vals);
            if ($d === 'companies') $q->whereIn('fk_id_company', $vals);
            if ($d === 'people') $q->where(fn ($w) => $w->whereIn('fk_id_owner', $vals)->orWhereIn('fk_id_seller', $vals)->orWhereIn('fk_id_supervisor', $vals)->orWhereIn('fk_id_listing_manager', $vals)->orWhereIn('fk_id_handler_party', $vals));
            $set = $q->pluck('id')->map(fn ($x) => (int) $x)->all();
            $ids = $ids === null ? $set : array_values(array_intersect($ids, $set));      // every kind ticked must hold (shop AND person …)
        }
        self::$cache = [$key, $ids ?: [0]];
        return $ids ?: [0];
    }

    public static function brands(): array { return array_map('intval', (array) (self::get()['brands'] ?? [])); }

    /** The choices, only within what the person may see. */
    public static function options(?object $u): array
    {
        self::$off = true;
        try {
            $ent = (int) Context::ent(); $scope = Perm::shops($u);
            $shops = DB::table('t_branches as b')->leftJoin('cat_marketplaces as m', 'm.id', '=', 'b.fk_id_marketplace')->where('b.f_active', 1)
                ->whereIn('b.fk_id_ent', Context::ents() ?: [$ent])->when($scope !== null, fn ($q) => $q->whereIn('b.id', $scope ?: [0]))
                ->orderBy('m.marketplace_short')->orderBy('b.shop_name')->get(['b.id', 'b.shop_name', 'b.shop_no', 'b.fk_id_marketplace', 'b.fk_id_company', 'b.fk_id_owner', 'b.fk_id_seller', 'b.fk_id_supervisor', 'b.fk_id_listing_manager', 'b.fk_id_handler_party', DB::raw("COALESCE(NULLIF(m.marketplace_short,''), 'Other') as mp")]);
            $count = fn ($col, $id) => $shops->filter(fn ($s) => (int) $s->$col === (int) $id)->count();
            $people = []; foreach (['fk_id_owner' => 'owner', 'fk_id_seller' => 'seller', 'fk_id_supervisor' => 'supervisor', 'fk_id_listing_manager' => 'listing manager', 'fk_id_handler_party' => 'handler'] as $c => $role)
                foreach ($shops as $s) if ((int) $s->$c > 0) { $people[(int) $s->$c]['roles'][$role] = 1; $people[(int) $s->$c]['n'] = ($people[(int) $s->$c]['n'] ?? 0) + 1; }
            $names = $people ? DB::table('t_account')->whereIn('id', array_keys($people))->get(['id', 'first_name', 'sur_name', 'account_code'])->keyBy('id') : collect();
            $cos = $shops->pluck('fk_id_company')->filter()->unique()->values()->all();
            return [
                'shops' => $shops->map(fn ($s) => ['id' => (int) $s->id, 'name' => (string) ($s->shop_name ?: 'Shop ' . $s->shop_no), 'group' => (string) $s->mp])->values()->all(),
                'marketplaces' => $shops->groupBy('fk_id_marketplace')->map(fn ($g, $id) => ['id' => (int) $id, 'name' => (string) $g->first()->mp, 'n' => $g->count()])->values()->all(),
                'companies' => $cos ? DB::table('cat_company_house')->whereIn('id', $cos)->orderBy('company_name')->get(['id', 'company_name'])->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->company_name, 'n' => $count('fk_id_company', $c->id)])->all() : [],
                'people' => collect($people)->map(fn ($p, $id) => ['id' => (int) $id, 'name' => trim(($names[$id]->first_name ?? '') . ' ' . ($names[$id]->sur_name ?? '')) ?: 'Person ' . $id, 'code' => (string) ($names[$id]->account_code ?? ''), 'roles' => implode(', ', array_keys($p['roles'])), 'n' => $p['n']])->sortBy('name')->values()->all(),
                'brands' => DB::table('cat_brands')->whereIn('fk_id_ent', [0, $ent])->where(fn ($w) => $w->whereNull('f_active')->orWhere('f_active', 1))->orderBy(Registry::labelColumn('cat_brands') ?: 'id')->get()->map(fn ($b) => ['id' => (int) $b->id, 'name' => (string) ($b->{Registry::labelColumn('cat_brands') ?: 'id'} ?? $b->id)])->all(),
                'current' => self::get(), 'summary' => self::summary($u),
            ];
        } finally { self::$off = false; }
    }

    /** Keep the focus for the session (only ids the person may see). Empty = everything. */
    public static function set(?object $u, array $in): array
    {
        $opt = self::options($u); $ok = []; $clean = [];
        foreach (['shops', 'marketplaces', 'companies', 'people', 'brands'] as $k) { $ok = array_column($opt[$k], 'id'); $v = array_values(array_intersect(array_map('intval', (array) ($in[$k] ?? [])), $ok)); if ($v) $clean[$k] = $v; }
        session(['mo_focus' => $clean]); self::$cache = null;
        return ['ok' => true, 'summary' => self::summary($u), 'message' => $clean ? 'Focus set – every screen shows only this' : 'Focus cleared – everything shows'];
    }

    /** "3 shops · Amazon · 1 brand" for the top bar. */
    public static function summary(?object $u): ?array
    {
        $f = self::get(); if (! array_filter($f)) return null;
        $parts = []; foreach (['shops' => 'shop', 'marketplaces' => 'marketplace', 'companies' => 'company', 'people' => 'person', 'brands' => 'brand'] as $k => $w) if (! empty($f[$k])) $parts[] = count($f[$k]) . ' ' . $w . (count($f[$k]) > 1 ? ($w === 'company' ? '' : 's') : '');
        $parts = array_map(fn ($p) => str_replace(['companys', 'persons'], ['companies', 'people'], $p), $parts);
        $n = self::shopIds($u); return ['label' => implode(' · ', $parts), 'shops' => $n === null ? null : count(array_filter($n))];
    }
}
