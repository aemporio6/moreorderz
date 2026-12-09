<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 14.1 (owner 09-12 20:01) – the filter centre. Which filters a screen shows lives here, in the back end, never in a page's code:
 *  - a list (list:<form>) gets a filter for every dropdown / tick / status box of its form by itself – a new box brings its own filter;
 *    each filter offers only the values that are really in the list now, with how many rows each, under the other filters;
 *  - the Owner (register keepers) can hide, show and order them (sys_screen_filters); nothing else to remember.
 */
class ScreenFilters
{
    public const KINDS = ['select', 'multiselect', 'check', 'radio'];
    public const SHOWN = 6;      // the first ones show in the bar, the rest under "More filters"

    /** The settings rows of a screen: fkey => row. */
    public static function settings(string $screen): array
    {
        if (! Schema::hasTable('sys_screen_filters')) return [];
        return DB::table('sys_screen_filters')->where('screen', $screen)->get()->keyBy('fkey')->map(fn ($r) => (array) $r)->all();
    }

    /** Every filter of a list with its live options: [key, label, type, options [[v, label, n, code]], more, shown, hidden]. */
    public static function forList(string $formKey, array $p = [], bool $withHidden = false): array
    {
        $fields = RecordService::filterable($formKey); $set = self::settings('list:' . $formKey);
        $codes = RefCodes::map(); $out = []; $i = 0;
        foreach ($fields as $f) {
            $col = (string) $f['column_name']; $s = $set[$col] ?? null; $hidden = $s && ! (int) $s['f_active'];
            if ($hidden && ! $withHidden) continue;
            $out[] = ['key' => $col, 'label' => (string) ($s['label'] ?? '') ?: (string) $f['label'], 'type' => (string) $f['type'], 'sort' => $s ? (int) $s['sort'] : 1000 + $i++, 'hidden' => $hidden, 'f' => $f];
        }
        usort($out, fn ($a, $b) => $a['sort'] <=> $b['sort']);
        foreach ($out as $n => &$o) {
            $o['shown'] = $n < self::SHOWN; unset($o['f']);
            if ($o['hidden']) { $o['options'] = []; $o['more'] = false; continue; }
            try { $v = RecordService::values($formKey, $o['key'], $p, 200); } catch (\Throwable $e) { $v = ['values' => [], 'more' => false]; }
            $o['options'] = array_map(fn ($x) => [$x['v'], $o['type'] === 'check' ? ((string) $x['v'] === '1' ? 'Yes' : ((string) $x['v'] === '' ? '(empty)' : 'No')) : $x['label'], $x['n'], ($codes[mb_strtolower($x['label'])] ?? [''])[0]], $v['values'] ?? []);
            $o['more'] = (bool) ($v['more'] ?? false);
        }
        foreach (self::related($formKey) as $k => [$label, $opts]) {      /* the related ones (brand, supplier, owner, stock, price, date …) after the list's own */
            $st = $set[$k] ?? null; $hid = $st && ! (int) $st['f_active']; if ($hid && ! $withHidden) continue;
            try { $o2 = $hid ? [] : $opts(); } catch (\Throwable $e) { $o2 = []; }
            $out[] = ['key' => $k, 'label' => (string) ($st['label'] ?? '') ?: $label, 'type' => 'related', 'sort' => $st ? (int) $st['sort'] : 2000 + count($out), 'hidden' => $hid, 'shown' => false, 'options' => array_map(fn ($x) => [$x[0], $x[1], $x[2] ?? '', ''], $o2), 'more' => false];
        }
        usort($out, fn ($a, $b) => $a['sort'] <=> $b['sort']); foreach ($out as $n => &$o3) $o3['shown'] = $n < self::SHOWN; unset($o3);
        return array_values(array_filter($out, fn ($o) => $o['hidden'] || count($o['options']) > ($o['type'] === 'related' ? 0 : 1) || array_key_exists($o['key'], (array) ($p['filter'] ?? []))));      // a filter with only one value has nothing to choose
    }

    /**
     * Owner 09-12 23:18: filters that come from what a row is LINKED to (a listing's product brand, its supplier, the shop's owner, the stock,
     * price and date bands) – kept here, in the back end, per list. key => [label, options(): [[v, label, n]], apply($q, $table, $vals)].
     */
    public static function related(string $formKey): array
    {
        $T = Registry::table($formKey);
        if ($T === 't_src_suppliers') return self::supplierRelated() + self::generic($formKey);
        if ($T === 't_branches') return self::shopRelated() + self::generic($formKey);
        if ($T !== 't_product_listings') return self::generic($formKey);
        $pv = fn ($q) => $q;
        $prodIn = fn ($col, $vals) => fn ($q, $t) => $q->whereIn("$t.fk_id_product", DB::table('t_product_vendors')->whereIn($col, array_map('intval', $vals))->select('id'));
        $cnt = fn ($sql, $lab) => DB::table('t_product_listings as l')->join('t_product_vendors as p', 'p.id', '=', 'l.fk_id_product')->where('l.fk_id_ent', Context::ent())->selectRaw("$sql v, COUNT(*) n")->groupBy('v')->get();
        return [
            'v_brand' => ['Brand', fn () => self::named($cnt('p.fk_id_brand', ''), 'cat_brands'), $prodIn('fk_id_brand', [])],
            'v_supplier' => ['Supplier', fn () => self::named($cnt('p.fk_id_default_supplier', ''), 't_src_suppliers'), $prodIn('fk_id_default_supplier', [])],
            'v_category' => ['Category', fn () => self::named($cnt('p.fk_id_product_type', ''), 'cat_product_type'), $prodIn('fk_id_product_type', [])],
            'v_owner' => ['Shop owner', fn () => self::named(DB::table('t_product_listings as l')->join('t_branches as b', 'b.id', '=', 'l.fk_id_branch')->where('l.fk_id_ent', Context::ent())->selectRaw('b.fk_id_owner v, COUNT(*) n')->groupBy('v')->get(), 't_account'), null],
            'v_marketplace' => ['Marketplace', fn () => self::named(DB::table('t_product_listings as l')->join('t_branches as b', 'b.id', '=', 'l.fk_id_branch')->where('l.fk_id_ent', Context::ent())->selectRaw('b.fk_id_marketplace v, COUNT(*) n')->groupBy('v')->get(), 'cat_marketplaces'), null],
            'v_stock' => ['Stock', fn () => [['in', 'In stock', null], ['out', 'Out of stock', null], ['low', 'Under 10', null]], null],
            'v_price' => ['Price', fn () => [['0-10', 'Under 10', null], ['10-25', '10 – 25', null], ['25-50', '25 – 50', null], ['50-100', '50 – 100', null], ['100-', '100 and more', null], ['none', 'No price', null]], null],
            'v_listed' => ['Listed', fn () => [['7', 'Last 7 days', null], ['30', 'Last 30 days', null], ['90', 'Last 90 days', null], ['old', 'Older than 90 days', null], ['never', 'No date', null]], null],
        ] + self::generic($formKey);
    }

    public const OPEN_PO = "UPPER(COALESCE(status,'')) NOT IN ('RECEIVED','CLOSED','CANCELLED','DRAFT')";

    /** Suppliers: what they are linked to – open POs, the last PO, products they supply (owner 09-12 23:46). */
    private static function supplierRelated(): array
    {
        $ent = (int) Context::ent();
        $po = fn () => DB::table('t_src_po')->where('fk_id_ent', $ent)->where('f_active', 1)->where('fk_id_supplier', '>', 0);
        $open = $po()->whereRaw(self::OPEN_PO)->distinct()->pluck('fk_id_supplier')->all();
        $last = $po()->groupBy('fk_id_supplier')->selectRaw('fk_id_supplier s, MAX(po_date) d')->pluck('d', 's')->all();
        $prod = DB::table('t_product_vendors')->where('fk_id_ent', $ent)->where('fk_id_default_supplier', '>', 0)->distinct()->pluck('fk_id_default_supplier')->all();
        $all = DB::table('t_src_suppliers')->where('fk_id_ent', $ent)->count();
        $band = function ($d) { if (! $d) return 'never'; $days = (int) floor((time() - strtotime((string) $d)) / 86400); return $days <= 30 ? '30' : ($days <= 90 ? '90' : ($days <= 365 ? '365' : 'old')); };
        $bands = array_count_values(array_map($band, $last)); $bands['never'] = max(0, $all - count($last));
        return [
            'v_openpo' => ['Open POs', fn () => [['yes', 'Has an open PO', count($open)], ['no', 'No open PO', max(0, $all - count($open))]], null],
            'v_lastpo' => ['Last PO', fn () => array_values(array_filter(array_map(fn ($k, $l) => isset($bands[$k]) && $bands[$k] ? [$k, $l, $bands[$k]] : null, ['30', '90', '365', 'old', 'never'], ['Last 30 days', 'Last 90 days', 'Last 12 months', 'Older', 'Never ordered']))), null],
            'v_products' => ['Products', fn () => [['yes', 'Supplies our products', count($prod)], ['no', 'No product linked', max(0, $all - count($prod))]], null],
        ];
    }

    /** Shops (team feedback FB-1, owner 10-12 03:07 "2 maange to 4 aur"): VA, supervisor / team lead, the shop itself, brands sold, listings, orders lately, people working on it. */
    private static function shopRelated(): array
    {
        $ent = (int) Context::ent(); $today = date('Y-m-d');
        $asg = fn (array $roles) => DB::table('t_account_branches as a')->join('t_branches as b', 'b.id', '=', 'a.fk_id_branch')->where('b.fk_id_ent', $ent)->whereIn(DB::raw('UPPER(a.role_code)'), $roles)
            ->where(fn ($w) => $w->whereNull('a.f_active')->orWhere('a.f_active', 1))->where(fn ($w) => $w->whereNull('a.d_to')->orWhere('a.d_to', '>=', $today))->selectRaw('a.fk_id_account v, COUNT(DISTINCT a.fk_id_branch) n')->groupBy('v')->get();
        $mix = function ($rows, string $col) use ($ent) {      /* people counted from the shop's own column and from the assignments, each shop once */
            $n = []; foreach ($rows as $r) $n[(int) $r->v] = (int) $r->n;
            if (Registry::hasColumn('t_branches', $col)) foreach (DB::table('t_branches')->where('fk_id_ent', $ent)->where($col, '>', 0)->groupBy($col)->selectRaw("$col v, COUNT(*) n")->get() as $r) $n[(int) $r->v] = max($n[(int) $r->v] ?? 0, (int) $r->n);
            return collect($n)->map(fn ($c, $v) => (object) ['v' => $v, 'n' => $c])->values();
        };
        $out = [
            'v_va' => ['VA', fn () => self::named($mix($asg(['VA', 'SELLER']), 'fk_id_seller'), 't_account'), null],      /* the shop's own seller + dated assignments */
            'v_lead' => ['Supervisor / team lead', fn () => self::named($mix($asg(['SUPERVISOR', 'TL', 'TEAM_LEAD', 'MANAGER']), 'fk_id_supervisor'), 't_account'), null],
            'v_shop' => ['Shop', fn () => DB::table('t_branches')->where('fk_id_ent', $ent)->orderBy('shop_name')->get(['id', 'shop_no', 'shop_name'])->map(fn ($b) => [(string) $b->id, trim($b->shop_no . ' ' . $b->shop_name), 1])->all(), null],
            'v_listings' => ['Active listings', fn () => [['yes', 'Has active listings', null], ['no', 'No active listing', null]], null],
            'v_orders' => ['Orders lately', fn () => [['7', 'Orders in the last 7 days', null], ['30', 'Orders in the last 30 days', null], ['none30', 'No order in 30 days', null]], null],
        ];
        if (Registry::hasColumn('t_branches', 'brand_ids')) $out['v_brands'] = ['Brands sold', fn () => DB::table('cat_brands')->whereIn('fk_id_ent', [0, $ent])->orderBy(Registry::labelColumn('cat_brands') ?: 'id')->get()->map(fn ($b) => [(string) $b->id, (string) ($b->{Registry::labelColumn('cat_brands') ?: 'id'}), null])->all(), null];
        return $out;
    }

    public const DATE_BANDS = [['today', 'Today'], ['7', 'Last 7 days'], ['30', 'Last 30 days'], ['90', 'Last 90 days'], ['month', 'This month'], ['lastmonth', 'Last month'], ['old', 'Older than 90 days'], ['none', '(no date)']];
    public const AMOUNT_BANDS = [['0', 'Zero / empty'], ['0-10', 'Under 10'], ['10-50', '10 – 50'], ['50-100', '50 – 100'], ['100-500', '100 – 500'], ['500-', '500 and more']];

    /** Owner 09-12 23:46 – every list in the whole system: each date box and the main amount box become filters by themselves (when, how much). */
    public static function generic(string $formKey): array
    {
        $out = []; $d = 0; $m = 0;
        foreach (RecordService::allStored($formKey) as $f) {
            if (! empty($f['secret'])) continue;
            if (in_array($f['type'], ['date', 'datetime'], true) && $d < 2) { $out['d_' . $f['column_name']] = [$f['label'], fn () => array_map(fn ($x) => [$x[0], $x[1], null], self::DATE_BANDS), null]; $d++; }
            if ($f['type'] === 'money' && $m < 1) { $out['a_' . $f['column_name']] = [$f['label'], fn () => array_map(fn ($x) => [$x[0], $x[1], null], self::AMOUNT_BANDS), null]; $m++; }
        }
        return $out;
    }

    private static function named($rows, string $table): array
    {
        $ids = collect($rows)->pluck('v')->filter()->map(fn ($x) => (int) $x)->all(); $lab = Registry::labelColumn($table);
        $names = $ids && $lab ? DB::table($table)->whereIn('id', $ids)->pluck($lab, 'id') : collect();
        if ($table === 't_account' && $ids) $names = DB::table('t_account')->whereIn('id', $ids)->get(['id', 'first_name', 'sur_name'])->mapWithKeys(fn ($r) => [$r->id => trim($r->first_name . ' ' . $r->sur_name)]);
        return collect($rows)->filter(fn ($r) => (int) $r->v > 0)->map(fn ($r) => [(string) $r->v, (string) ($names[(int) $r->v] ?? ('No. ' . $r->v)), (int) $r->n])->sortBy(1)->values()->all();
    }

    /** Narrow a list query by its related filters (filter[v_…][]); the plain filters stay for RecordService::narrow. */
    public static function applyRelated(string $formKey, $q, string $t, array &$p): void
    {
        $rel = self::related($formKey); if (! $rel) return;
        foreach ((array) ($p['filter'] ?? []) as $k => $vals) {
            if (preg_match('/^(d|a)_([A-Za-z0-9_]+)$/', (string) $k, $mm) && isset($rel[$k])) { unset($p['filter'][$k]); $col = "$t." . $mm[2]; $vals = array_values(array_filter((array) $vals, fn ($v) => $v !== '' && $v !== null)); if (! $vals) continue;
                if ($mm[1] === 'd') $q->where(function ($w) use ($vals, $col) { foreach ($vals as $v) match ($v) { 'today' => $w->orWhereDate($col, now()->toDateString()), 'month' => $w->orWhere($col, '>=', now()->startOfMonth()), 'lastmonth' => $w->orWhereBetween($col, [now()->subMonthNoOverflow()->startOfMonth(), now()->startOfMonth()]), 'old' => $w->orWhere($col, '<', now()->subDays(90)), 'none' => $w->orWhereNull($col), default => $w->orWhere($col, '>=', now()->subDays((int) $v)) }; });
                else $q->where(function ($w) use ($vals, $col) { foreach ($vals as $v) { if ($v === '0') { $w->orWhereNull($col)->orWhere($col, 0); continue; } [$lo, $hi] = array_pad(explode('-', $v), 2, ''); $w->orWhere(fn ($x) => $x->where($col, '>=', (float) $lo)->when($hi !== '', fn ($y) => $y->where($col, '<', (float) $hi))); } });
                continue; }
            if (! str_starts_with((string) $k, 'v_')) continue; unset($p['filter'][$k]); $vals = array_values(array_filter((array) $vals, fn ($v) => $v !== '' && $v !== null)); if (! $vals || ! isset($rel[$k])) continue;
            $prod = fn ($col) => $q->whereIn("$t.fk_id_product", DB::table('t_product_vendors')->whereIn($col, array_map('intval', $vals))->select('id'));
            match ($k) {
                'v_brand' => $prod('fk_id_brand'), 'v_supplier' => $prod('fk_id_default_supplier'), 'v_category' => $prod('fk_id_product_type'),
                'v_owner' => $q->whereIn("$t.fk_id_branch", DB::table('t_branches')->whereIn('fk_id_owner', array_map('intval', $vals))->select('id')),
                'v_marketplace' => $q->whereIn("$t.fk_id_branch", DB::table('t_branches')->whereIn('fk_id_marketplace', array_map('intval', $vals))->select('id')),
                'v_stock' => $q->where(function ($w) use ($vals, $t) { foreach ($vals as $v) $w->orWhereIn("$t.fk_id_product", DB::table('t_product_vendors')->when($v === 'in', fn ($x) => $x->where('stock', '>', 0))->when($v === 'out', fn ($x) => $x->where('stock', '<=', 0))->when($v === 'low', fn ($x) => $x->where('stock', '>', 0)->where('stock', '<', 10))->select('id')); }),
                'v_price' => $q->where(function ($w) use ($vals, $t) { foreach ($vals as $v) { if ($v === 'none') { $w->orWhereNull("$t.price")->orWhere("$t.price", 0); continue; } [$a, $b] = array_pad(explode('-', $v), 2, ''); $w->orWhere(fn ($x) => $x->where("$t.price", '>=', (float) $a)->when($b !== '', fn ($y) => $y->where("$t.price", '<', (float) $b))); } }),
                'v_openpo' => (in_array('yes', $vals) xor in_array('no', $vals)) ? (in_array('yes', $vals) ? $q->whereIn("$t.id", DB::table('t_src_po')->where('f_active', 1)->whereRaw(self::OPEN_PO)->select('fk_id_supplier')) : $q->whereNotIn("$t.id", DB::table('t_src_po')->where('f_active', 1)->whereRaw(self::OPEN_PO)->where('fk_id_supplier', '>', 0)->select('fk_id_supplier'))) : null,
                'v_products' => (in_array('yes', $vals) xor in_array('no', $vals)) ? (in_array('yes', $vals) ? $q->whereIn("$t.id", DB::table('t_product_vendors')->select('fk_id_default_supplier')) : $q->whereNotIn("$t.id", DB::table('t_product_vendors')->where('fk_id_default_supplier', '>', 0)->select('fk_id_default_supplier'))) : null,
                'v_lastpo' => $q->where(function ($w) use ($vals, $t) { $last = DB::table('t_src_po')->where('f_active', 1)->where('fk_id_supplier', '>', 0)->groupBy('fk_id_supplier')->selectRaw('fk_id_supplier, MAX(po_date) d');
                    foreach ($vals as $v) { if ($v === 'never') { $w->orWhereNotIn("$t.id", DB::table('t_src_po')->where('f_active', 1)->where('fk_id_supplier', '>', 0)->select('fk_id_supplier')); continue; }
                        [$lo, $hi] = ['30' => [0, 30], '90' => [31, 90], '365' => [91, 365], 'old' => [366, 100000]][$v] ?? [null, null]; if ($lo === null) continue;
                        $w->orWhereIn("$t.id", DB::query()->fromSub($last, 'x')->whereRaw('DATEDIFF(CURDATE(), x.d) BETWEEN ? AND ?', [$lo, $hi])->select('x.fk_id_supplier')); } }),
                'v_va', 'v_lead' => $q->where(fn ($w) => $w->when(Registry::hasColumn('t_branches', $k === 'v_va' ? 'fk_id_seller' : 'fk_id_supervisor'), fn ($x) => $x->orWhereIn("$t." . ($k === 'v_va' ? 'fk_id_seller' : 'fk_id_supervisor'), array_map('intval', $vals)))->orWhereIn("$t.id", DB::table('t_account_branches')->whereIn('fk_id_account', array_map('intval', $vals))->whereIn(DB::raw('UPPER(role_code)'), $k === 'v_va' ? ['VA', 'SELLER'] : ['SUPERVISOR', 'TL', 'TEAM_LEAD', 'MANAGER'])->where(fn ($w) => $w->whereNull('f_active')->orWhere('f_active', 1))->where(fn ($w) => $w->whereNull('d_to')->orWhere('d_to', '>=', date('Y-m-d')))->select('fk_id_branch'))),
                'v_shop' => $q->whereIn("$t.id", array_map('intval', $vals)),
                'v_brands' => $q->where(function ($w) use ($vals, $t) { foreach ($vals as $v) $w->orWhereRaw("FIND_IN_SET(?, REPLACE($t.brand_ids, ' ', ''))", [(int) $v]); }),
                'v_listings' => (in_array('yes', $vals) xor in_array('no', $vals)) ? (in_array('yes', $vals) ? $q->whereIn("$t.id", DB::table('t_product_listings')->where('f_active', 1)->select('fk_id_branch')) : $q->whereNotIn("$t.id", DB::table('t_product_listings')->where('f_active', 1)->whereNotNull('fk_id_branch')->select('fk_id_branch'))) : null,
                'v_orders' => $q->where(function ($w) use ($vals, $t) { foreach ($vals as $v) { $sub = fn (int $d) => DB::table('t_sales')->where('d_order', '>=', date('Y-m-d', strtotime("-$d days")))->whereNotNull('fk_id_branch')->select('fk_id_branch');
                    if ($v === 'none30') $w->orWhereNotIn("$t.id", $sub(30)); elseif (in_array($v, ['7', '30'], true)) $w->orWhereIn("$t.id", $sub((int) $v)); } }),
                'v_listed' => $q->where(function ($w) use ($vals, $t) { foreach ($vals as $v) { if ($v === 'never') $w->orWhereNull("$t.d_listed"); elseif ($v === 'old') $w->orWhere("$t.d_listed", '<', now()->subDays(90)->toDateString()); else $w->orWhere("$t.d_listed", '>=', now()->subDays((int) $v)->toDateString()); } }),
                default => null,
            };
        }
    }

    /** Hide / show / rename / order one filter of a screen (register keepers). */
    public static function save(?object $u, string $screen, string $key, array $in): array
    {
        Perm::need($u, 'admin.registry');
        if (! preg_match('/^[a-z]+:[A-Za-z0-9_\-]+$/', $screen) || ! preg_match('/^[A-Za-z0-9_\[\]]+$/', $key)) throw new \InvalidArgumentException('Unknown filter.');
        $row = ['screen' => $screen, 'fkey' => $key];
        $set = array_filter(['f_active' => isset($in['active']) ? (int) (bool) $in['active'] : null, 'sort' => isset($in['sort']) ? (int) $in['sort'] : null, 'label' => isset($in['label']) ? (mb_substr(trim((string) $in['label']), 0, 80) ?: null) : null], fn ($v) => $v !== null);
        $have = DB::table('sys_screen_filters')->where($row)->first();
        if ($have) DB::table('sys_screen_filters')->where('id', $have->id)->update($set + ['updated_at' => now(), 'updated_by' => $u->id ?? null]);
        else DB::table('sys_screen_filters')->insert($row + $set + ['f_active' => $set['f_active'] ?? 1, 'sort' => $set['sort'] ?? 500, 'created_at' => now(), 'updated_at' => now(), 'updated_by' => $u->id ?? null]);
        Audit::log('sys_screen_filters', 0, 'UPDATE', $row + $set);
        return ['ok' => true, 'message' => 'Saved'];
    }
}
