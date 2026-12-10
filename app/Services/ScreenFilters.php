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
    public const SHOWN = 6;
    /** Owner 10-12 07:24: a list's filters in groups – press "Shipping" and every shipping filter is there, "Buying" every buying one … */
    public const GROUPS = ['t_src_po' => [
        'Buying' => ['v_stage', 'fk_id_supplier', 'd_po_date', 'status', 'approved_by', 'requested_by', 'fk_id_cycle', 'fk_id_incoterm', 'd_expected_production_date', 'd_approval_date', 'v_qc'],
        'Shipping' => ['v_shipping', 'v_eta', 'v_forwarder', 'v_received', 'd_required_ship_date', 'fk_id_incoterm', 'v_stage'],
        'Money' => ['v_paid', 'a_po_total', 'a_deposit_amount', 'a_balance_amount', 'fk_id_currency', 'fk_id_payment_term'],
        'Goods' => ['v_product', 'v_received', 'v_qc', 'fk_id_supplier'],
    ], 't_src_shipments' => [
        'Where it is' => ['status', 'd_eta', 'd_etd', 'd_actual_arrival', 'd_actual_departure', 'd_cargo_ready_date'],
        'Who and how' => ['fk_id_supplier', 'fk_id_forwarder', 'shipping_mode', 'fcl_lcl', 'container_type', 'fk_id_port_loading', 'fk_id_port_discharge', 'fk_id_warehouse'],
        'Order' => ['fk_id_po', 'fk_id_cycle', 'fk_id_country_origin'],
    ], 't_src_payments' => [
        'Status' => ['status', 'payment_type', 'paid_via', 'd_payment_date'],
        'Who' => ['fk_id_supplier', 'fk_id_po', 'fk_id_cycle', 'approved_by'],
        'Money' => ['a_payment_amount', 'a_base_amount', 'fk_id_currency', 'payment_method'],
    ], 't_src_cycles' => [
        'Status' => ['status', 'priority', 'cycle_type', 'approval_status'],
        'Who' => ['requested_by', 'approved_by', 'fk_id_owner', 'fk_id_main_branch', 'brand'],
        'When' => ['d_sourcing_date', 'd_required_delivery_date'],
    ]];
    public const FIRST = ['t_src_po' => ['v_stage', 'v_paid', 'fk_id_supplier', 'd_po_date', 'a_po_total', 'v_shipping', 'v_eta', 'v_product', 'approved_by', 'fk_id_payment_term', 'fk_id_currency', 'v_received']];      // the first ones show in the bar, the rest under "More filters"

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
        $codes = RefCodes::map(); $out = []; $i = 0; $fieldsBy = [];
        foreach ($fields as $f0) $fieldsBy[(string) $f0['column_name']] = $f0;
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
            foreach ($o['options'] as &$op) if ((string) $op[0] === '0' && (string) $op[1] === '0') $op[1] = '(none)'; unset($op);      /* a bare 0 is "none", never shown as "0" */
            $src0 = (string) ($fieldsBy[$o['key']]['source'] ?? '');
            if ($src0 !== '' && preg_match('/^(table|list|ref|own):/', $src0) && ! str_starts_with($src0, 'table:t_users') && $o['type'] !== 'check') {      /* owner 10-12 07:04: the WHOLE list from the back end (every supplier, every status …), not only the values the rows use – unused ones with 0 */
                try { $all = Registry::options($fieldsBy[$o['key']], (int) Context::ent(), null, 301); } catch (\Throwable $e) { $all = []; }
                if (preg_match('/^table:([a-z0-9_]+)/', $src0, $tm) && ($af = RecordService::formOfTable($tm[1]))) $o['add'] = $af;      /* + Add right in the filter: the new value goes to Setup and is in every list at once */
                if ($all && count($all) <= 300) { $seen = []; foreach ($o['options'] as $x) { $seen[mb_strtolower((string) $x[0])] = 1; $seen[mb_strtolower((string) $x[1])] = 1; } foreach ($all as $x) if (! isset($seen[mb_strtolower((string) $x[0])]) && ! isset($seen[mb_strtolower((string) $x[1])]) && (string) $x[0] !== '') $o['options'][] = [(string) $x[0], (string) $x[1], 0, ($codes[mb_strtolower((string) $x[1])] ?? [''])[0]]; }
            }
            if (str_starts_with((string) ($fieldsBy[$o['key']]['source'] ?? ''), 'table:t_users')) $o['options'] = self::people($o['options'], (bool) preg_match('/approv/i', $o['key']));      /* every person filter: every Owner, real names */
        }
        foreach (self::related($formKey) as $k => [$label, $opts]) {      /* the related ones (brand, supplier, owner, stock, price, date …) after the list's own */
            $st = $set[$k] ?? null; $hid = $st && ! (int) $st['f_active']; if ($hid && ! $withHidden) continue;
            try { $o2 = $hid ? [] : $opts(); } catch (\Throwable $e) { $o2 = []; }
            $out[] = ['key' => $k, 'label' => (string) ($st['label'] ?? '') ?: $label, 'type' => 'related', 'sort' => $st ? (int) $st['sort'] : 2000 + count($out), 'hidden' => $hid, 'shown' => false, 'options' => array_map(fn ($x) => [$x[0], $x[1], $x[2] ?? '', ''], $o2), 'more' => false];
        }
        $grp = self::GROUPS[Registry::table($formKey)] ?? [];
        foreach ($out as &$o5) { $o5['groups'] = []; foreach ($grp as $g => $keys) if (in_array($o5['key'], $keys, true)) $o5['groups'][] = $g; } unset($o5);
        $first = self::FIRST[Registry::table($formKey)] ?? [];      /* owner 10-12 07:15: the filters a person asks first come first and show in the bar */
        foreach ($out as &$o4) if (($i4 = array_search($o4['key'], $first, true)) !== false && ! isset(($set[$o4['key']] ?? [])['sort'])) $o4['sort'] = -100 + $i4; unset($o4);
        usort($out, fn ($a, $b) => $a['sort'] <=> $b['sort']); $shown = $first ? max(self::SHOWN, count($first)) : self::SHOWN; foreach ($out as $n => &$o3) $o3['shown'] = $n < $shown; unset($o3);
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
        if ($T === 't_src_po') return self::poRelated() + self::generic($formKey);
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

    /** Owner 10-12 06:48 / 06:52: a person filter (requested by, approved by, made by …) lists EVERY Owner login first – Ahmad Sheikh with Mo Sheikh – even before he
     *  has a row (count 0), then whoever the rows already name. A person who left keeps his own name ("…, switched off"), never "No longer in the list". */
    private static function people(array $opts, bool $approver = false): array
    {
        $byId = DB::table('t_users')->get(['id', 'display_name', 'login_id', 'role_code', 'f_active'])->keyBy('id');
        $ids = true; foreach ($opts as $o) if ((string) $o[0] !== '' && (string) $o[0] !== '0' && ! preg_match('/^\d+$/', (string) $o[0])) $ids = false;
        foreach ($opts as &$o) if ($ids && preg_match('/^\d+$/', (string) $o[0]) && (int) $o[0] > 0) {
            $u = $byId[(int) $o[0]] ?? null;
            if ($u) $o[1] = trim((string) ($u->display_name ?: $u->login_id)) . ((int) $u->f_active ? '' : ' (switched off)');
            elseif (str_contains((string) $o[1], 'No longer')) $o[1] = 'Login no. ' . $o[0] . ' (removed)';
        } unset($o);
        $roles = ['OWNER'];      /* owner 10-12 07:02: only the Owners are added; anybody else shows only when a row already has him */
        $want = $byId->filter(fn ($u) => (int) $u->f_active && in_array($u->role_code, $roles, true) && trim((string) $u->display_name) !== '' && ! preg_match('/^\d+$/', trim((string) $u->display_name)))
            ->sortBy(fn ($u) => [$u->role_code === 'OWNER' ? 0 : 1, mb_strtolower((string) $u->display_name)]);
        $have = []; foreach ($opts as $i => $o) { $have[mb_strtolower(trim((string) $o[1]))] = $i; $have[mb_strtolower(trim((string) $o[0]))] = $i; }
        $first = [];
        foreach ($want as $u) { $k = mb_strtolower(trim((string) $u->display_name)); $i = $have[$ids ? (string) $u->id : $k] ?? $have[$k] ?? null;
            if ($i !== null && isset($opts[$i])) { $opts[$i][1] = $u->display_name; $first[] = $opts[$i]; unset($opts[$i]); continue; }
            $first[] = [$ids ? (string) $u->id : (string) $u->display_name, (string) $u->display_name, 0, '']; }
        return array_values(array_merge($first, $opts));
    }

    /** Purchase orders (owner 10-12 06:48 "saare filter – product wise, date wise, forwarder, shipping …"): what a PO is linked to – its goods, shipment, forwarder, money, receiving, QC. */
    private static function poRelated(): array
    {
        $ent = (int) Context::ent();
        $po = fn () => DB::table('t_src_po as p')->where('p.fk_id_ent', $ent)->where('p.f_active', 1);
        $ship = fn () => DB::table('t_src_shipments as s')->where('s.f_active', 1)->where(fn ($w) => $w->whereColumn('s.fk_id_po', 'p.id')->orWhereIn('s.id', DB::table('t_src_shipment_po_link as k')->whereColumn('k.fk_id_po', 'p.id')->select('k.fk_id_shipment')));
        $stg = fn () => DB::table('t_src_po as p')->where('p.fk_id_ent', $ent)->where('p.f_active', 1)->selectRaw(PoStage::stageSql('p') . ' v, COUNT(*) n')->groupBy('v')->pluck('n', 'v');
        $out = [
            'v_stage' => ['Where it is', function () use ($stg) { $n = $stg(); return array_map(fn ($s) => [$s, $s, (int) ($n[$s] ?? 0)], PoStage::STAGES); }, null],
            'v_paid' => ['Paid', function () use ($ent) { $n = DB::table('t_src_po as p')->where('p.fk_id_ent', $ent)->where('p.f_active', 1)->selectRaw(PoStage::paidStateSql('p') . ' v, COUNT(*) n')->groupBy('v')->pluck('n', 'v'); return [['none', 'Not paid', (int) ($n['Not paid'] ?? 0)], ['part', 'Part paid', (int) ($n['Part paid'] ?? 0)], ['full', 'Paid in full', (int) ($n['Paid in full'] ?? 0)]]; }, null],
            'v_product' => ['Product', fn () => DB::table('t_src_po_lines as l')->join('t_src_po as p', 'p.id', '=', 'l.fk_id_po')->leftJoin('t_product_vendors as v', 'v.id', '=', 'l.fk_id_product')->where('p.fk_id_ent', $ent)->where('p.f_active', 1)->where('l.f_active', 1)
                ->selectRaw("COALESCE(l.fk_id_product, 0) pid, MAX(COALESCE(NULLIF(v.SKU_VENDOR,''), NULLIF(l.sku,''))) sku, MAX(v.product_name_vendor) nm, MAX(l.sku) raw, COUNT(DISTINCT p.id) n")->groupBy('pid', DB::raw("CASE WHEN l.fk_id_product IS NULL THEN l.sku ELSE '' END"))->orderBy('sku')->limit(400)->get()
                ->map(fn ($r) => [(int) $r->pid > 0 ? (string) $r->pid : 'sku:' . $r->raw, trim(($r->sku ?: $r->raw) . ($r->nm ? ' · ' . $r->nm : '')), (int) $r->n])->filter(fn ($x) => $x[1] !== '')->values()->all(), null],
            'v_forwarder' => ['Forwarder', function () use ($po, $ship, $ent) {
                $pairs = DB::query()->fromSub(DB::table('t_src_shipments')->where('f_active', 1)->whereNotNull('fk_id_forwarder')->whereNotNull('fk_id_po')->select('fk_id_po as po', 'fk_id_forwarder as fw')
                    ->union(DB::table('t_src_shipment_po_link as k')->join('t_src_shipments as s', 's.id', '=', 'k.fk_id_shipment')->where('s.f_active', 1)->whereNotNull('s.fk_id_forwarder')->select('k.fk_id_po as po', 's.fk_id_forwarder as fw')), 'x')
                    ->join('t_src_po as p', 'p.id', '=', 'x.po')->where('p.fk_id_ent', $ent)->where('p.f_active', 1)->selectRaw('x.fw v, COUNT(DISTINCT x.po) n')->groupBy('x.fw')->get();
                $none = $po()->whereNotExists($ship()->whereNotNull('s.fk_id_forwarder')->select(DB::raw(1)))->count();
                return array_merge(self::named($pairs, 't_src_forwarders'), [['none', 'No forwarder yet', $none]]); }, null],
            'v_shipping' => ['Shipping', fn () => [
                ['none', 'Not shipped yet', $po()->whereNotExists($ship()->select(DB::raw(1)))->count()],
                ['way', 'On the way', $po()->whereExists($ship()->whereNull('s.actual_arrival')->select(DB::raw(1)))->count()],
                ['arrived', 'Arrived', $po()->whereExists($ship()->whereNotNull('s.actual_arrival')->select(DB::raw(1)))->count()],
                ['sea', 'By sea', $po()->whereExists($ship()->whereRaw("UPPER(COALESCE(s.shipping_mode,'')) LIKE '%SEA%'")->select(DB::raw(1)))->count()],
                ['air', 'By air', $po()->whereExists($ship()->whereRaw("UPPER(COALESCE(s.shipping_mode,'')) LIKE '%AIR%'")->select(DB::raw(1)))->count()],
                ['rail', 'By rail / road', $po()->whereExists($ship()->whereRaw("UPPER(COALESCE(s.shipping_mode,'')) REGEXP 'RAIL|ROAD|TRUCK'")->select(DB::raw(1)))->count()],
            ], null],
            'v_eta' => ['Arrives (ETA)', fn () => [['late', 'Late – ETA passed, not arrived', null], ['7', 'In the next 7 days', null], ['30', 'In the next 30 days', null], ['noeta', 'Shipped, no ETA', null]], null],
            'v_received' => ['Received', fn () => [['none', 'Nothing received', null], ['part', 'Part received', null], ['full', 'All received', null]], null],
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('t_src_qc', 'fk_id_po')) $out['v_qc'] = ['QC', fn () => [['none', 'No QC yet', null], ['pass', 'QC passed', null], ['fail', 'QC failed', null]], null];
        return $out;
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
            if (in_array($f['type'], ['date', 'datetime'], true) && $d < 4) { $out['d_' . $f['column_name']] = [$f['label'], fn () => array_map(fn ($x) => [$x[0], $x[1], null], self::DATE_BANDS), null]; $d++; }
            if ($f['type'] === 'money' && $m < 3) { $out['a_' . $f['column_name']] = [$f['label'], fn () => array_map(fn ($x) => [$x[0], $x[1], null], self::AMOUNT_BANDS), null]; $m++; }
        }
        return $out;
    }

    private static function named($rows, string $table): array
    {
        $ids = collect($rows)->pluck('v')->filter()->map(fn ($x) => (int) $x)->all(); $lab = Registry::labelColumn($table);
        $names = $ids && $lab ? DB::table($table)->whereIn('id', $ids)->pluck($lab, 'id') : collect();
        if ($ids && $lab && preg_match('/_(code|no)$/', $lab) && ($nm = collect(Registry::columns($table))->first(fn ($c) => str_ends_with($c, '_name')))) $names = DB::table($table)->whereIn('id', $ids)->get(['id', $lab, $nm])->mapWithKeys(fn ($r) => [$r->id => trim(implode(' · ', array_filter([(string) $r->$nm, (string) $r->$lab])))]);      /* known by its name, with its code */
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
                'v_stage' => $q->where(fn ($w) => $w->whereRaw(PoStage::stageSql($t) . ' IN (' . implode(',', array_fill(0, count($vals), '?')) . ')', $vals)),
                'v_product', 'v_forwarder', 'v_shipping', 'v_eta', 'v_paid', 'v_received', 'v_qc' => self::applyPo($k, $vals, $q, $t),
                'v_brands' => $q->where(function ($w) use ($vals, $t) { foreach ($vals as $v) $w->orWhereRaw("FIND_IN_SET(?, REPLACE($t.brand_ids, ' ', ''))", [(int) $v]); }),
                'v_listings' => (in_array('yes', $vals) xor in_array('no', $vals)) ? (in_array('yes', $vals) ? $q->whereIn("$t.id", DB::table('t_product_listings')->where('f_active', 1)->select('fk_id_branch')) : $q->whereNotIn("$t.id", DB::table('t_product_listings')->where('f_active', 1)->whereNotNull('fk_id_branch')->select('fk_id_branch'))) : null,
                'v_orders' => $q->where(function ($w) use ($vals, $t) { foreach ($vals as $v) { $sub = fn (int $d) => DB::table('t_sales')->where('d_order', '>=', date('Y-m-d', strtotime("-$d days")))->whereNotNull('fk_id_branch')->select('fk_id_branch');
                    if ($v === 'none30') $w->orWhereNotIn("$t.id", $sub(30)); elseif (in_array($v, ['7', '30'], true)) $w->orWhereIn("$t.id", $sub((int) $v)); } }),
                'v_listed' => $q->where(function ($w) use ($vals, $t) { foreach ($vals as $v) { if ($v === 'never') $w->orWhereNull("$t.d_listed"); elseif ($v === 'old') $w->orWhere("$t.d_listed", '<', now()->subDays(90)->toDateString()); else $w->orWhere("$t.d_listed", '>=', now()->subDays((int) $v)->toDateString()); } }),
                default => null,
            };
        }
    }

    /** The PO filters: each chosen value widens (OR) inside its own filter. */
    private static function applyPo(string $k, array $vals, $q, string $t): void
    {
        $ship = fn () => DB::table('t_src_shipments as s')->where('s.f_active', 1)->where(fn ($w) => $w->whereColumn('s.fk_id_po', "$t.id")->orWhereIn('s.id', DB::table('t_src_shipment_po_link as k')->whereColumn('k.fk_id_po', "$t.id")->select('k.fk_id_shipment')));
        $paid = "(SELECT COALESCE(SUM(x.payment_amount),0) FROM t_src_payments x WHERE x.fk_id_po = `$t`.id AND COALESCE(x.f_active,1) = 1)";
        $ord = "(SELECT COALESCE(SUM(l.qty_ordered),0) FROM t_src_po_lines l WHERE l.fk_id_po = `$t`.id AND l.f_active = 1 AND COALESCE(l.line_type,'PRODUCT') = 'PRODUCT')";
        $rec = Schema::hasTable('t_src_grn_lines') && Schema::hasColumn('t_src_grn_lines', 'fk_id_po_line') ? "(SELECT COALESCE(SUM(g.received_qty),0) FROM t_src_grn_lines g JOIN t_src_po_lines l ON l.id = g.fk_id_po_line WHERE l.fk_id_po = `$t`.id)" : '0';
        $q->where(function ($w) use ($k, $vals, $t, $ship, $paid, $ord, $rec) {
            foreach ($vals as $v) match ($k) {
                'v_product' => str_starts_with($v, 'sku:') ? $w->orWhereIn("$t.id", DB::table('t_src_po_lines')->where('f_active', 1)->whereNull('fk_id_product')->where('sku', substr($v, 4))->select('fk_id_po')) : $w->orWhereIn("$t.id", DB::table('t_src_po_lines')->where('f_active', 1)->where('fk_id_product', (int) $v)->select('fk_id_po')),
                'v_forwarder' => $v === 'none' ? $w->orWhereNotExists($ship()->whereNotNull('s.fk_id_forwarder')->select(DB::raw(1))) : $w->orWhereExists($ship()->where('s.fk_id_forwarder', (int) $v)->select(DB::raw(1))),
                'v_shipping' => match ($v) { 'none' => $w->orWhereNotExists($ship()->select(DB::raw(1))), 'way' => $w->orWhereExists($ship()->whereNull('s.actual_arrival')->select(DB::raw(1))), 'arrived' => $w->orWhereExists($ship()->whereNotNull('s.actual_arrival')->select(DB::raw(1))),
                    'sea' => $w->orWhereExists($ship()->whereRaw("UPPER(COALESCE(s.shipping_mode,'')) LIKE '%SEA%'")->select(DB::raw(1))), 'air' => $w->orWhereExists($ship()->whereRaw("UPPER(COALESCE(s.shipping_mode,'')) LIKE '%AIR%'")->select(DB::raw(1))), default => $w->orWhereExists($ship()->whereRaw("UPPER(COALESCE(s.shipping_mode,'')) REGEXP 'RAIL|ROAD|TRUCK'")->select(DB::raw(1))) },
                'v_eta' => match ($v) { 'late' => $w->orWhereExists($ship()->whereNull('s.actual_arrival')->where('s.eta', '<', date('Y-m-d'))->select(DB::raw(1))), 'noeta' => $w->orWhereExists($ship()->whereNull('s.eta')->whereNull('s.actual_arrival')->select(DB::raw(1))), default => $w->orWhereExists($ship()->whereNull('s.actual_arrival')->whereBetween('s.eta', [date('Y-m-d'), date('Y-m-d', strtotime('+' . (int) $v . ' days'))])->select(DB::raw(1))) },
                'v_paid' => match ($v) { 'none' => $w->orWhereRaw("$paid <= 0 AND COALESCE(`$t`.f_paid_in_full,0) = 0"), 'full' => $w->orWhereRaw("(COALESCE(`$t`.f_paid_in_full,0) = 1 OR ($paid > 0 AND $paid >= COALESCE(`$t`.po_total,0) - 0.01))"), default => $w->orWhereRaw("$paid > 0 AND $paid < COALESCE(`$t`.po_total,0) - 0.01 AND COALESCE(`$t`.f_paid_in_full,0) = 0") },
                'v_received' => match ($v) { 'none' => $w->orWhereRaw("$rec <= 0"), 'full' => $w->orWhereRaw("$rec > 0 AND $rec >= $ord"), default => $w->orWhereRaw("$rec > 0 AND $rec < $ord") },
                'v_qc' => match ($v) { 'none' => $w->orWhereNotIn("$t.id", DB::table('t_src_qc')->whereNotNull('fk_id_po')->select('fk_id_po')), 'pass' => $w->orWhereIn("$t.id", DB::table('t_src_qc')->whereRaw("UPPER(COALESCE(qc_result, '')) LIKE 'PASS%'")->select('fk_id_po')), default => $w->orWhereIn("$t.id", DB::table('t_src_qc')->whereRaw("UPPER(COALESCE(qc_result, '')) LIKE 'FAIL%'")->select('fk_id_po')) },
                default => null,
            };
        });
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
