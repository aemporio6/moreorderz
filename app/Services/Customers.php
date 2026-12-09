<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * MR-0072 customer record (was a form only): every buyer becomes one customer by itself – the same name and postcode on the same marketplace –
 * and the customer page shows everything of that buyer in one place: all orders with their shops, what was refunded or returned, open cases,
 * what was spent and earned, and the return-abuse warning. Sale lines are linked every night and when the list is opened; nothing is typed.
 */
class Customers
{
    private static function norm(?string $s): string { return trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower((string) $s))); }

    /** The buyer of a sale line: name + postcode (the same rule as the return-abuse check). Null = not enough to know who it is. */
    public static function ref(object $s): ?string
    {
        $n = self::norm(($s->ship_to_name ?? '') ?: ($s->cust_name ?? '')); if ($n === '') return null;
        $p = str_replace(' ', '', self::norm($s->ship_to_postcode ?? ''));
        if ($p === '' && preg_match_all('/\b([A-Z]{1,2}\d[A-Z\d]?)\s*(\d[A-Z]{2})\b/i', (string) ($s->ship_to_address ?? ''), $m)) $p = strtolower(end($m[1]) . end($m[2]));      // old-tool lines: the postcode is inside the address
        if ($p === '') { $c = (string) ($s->cust_contacts ?? ''); if (preg_match('/[\w.+-]+@[\w-]+\.[\w.-]+/', $c, $e)) $p = 'c:' . strtolower($e[0]); elseif (strlen($d = preg_replace('/\D+/', '', $c)) >= 9) $p = 'c:' . substr($d, -10); }      // …or the same phone / e-mail
        return $p !== '' ? mb_substr("$n|$p", 0, 120) : null;
    }

    /** Link sale lines without a customer to their customer (made when new). Returns [linked, made]. */
    public static function sync(int $ent, int $max = 5000, int $after = 0): array
    {
        $linked = 0; $made = 0; $prof = DB::table('t_branches')->where('fk_id_ent', $ent)->pluck('fk_id_mp_profile', 'id');
        $rows = DB::table('t_sales')->where('fk_id_ent', $ent)->whereNull('fk_id_customer')->where('id', '>', $after)->orderBy('id')->limit($max)
            ->get(['id', 'fk_id_branch', 'cust_name', 'cust_contacts', 'ship_to_name', 'ship_to_postcode', 'ship_to_address', 'd_order']);
        $groups = []; foreach ($rows as $s) { if (! ($ref = self::ref($s))) continue; $groups[(int) ($prof[$s->fk_id_branch] ?? 0) . '|' . $ref][] = $s; }
        foreach ($groups as $k => $list) {
            [$mp, $ref] = explode('|', $k, 2); $dates = array_filter(array_map(fn ($s) => substr((string) $s->d_order, 0, 10), $list)); sort($dates);
            $c = DB::table('crm_customers')->where('fk_id_ent', $ent)->where('fk_id_mp_profile', (int) $mp)->where('buyer_ref', $ref)->first(['id', 'first_order_date', 'last_order_date']);
            if (! $c) { $id = (int) DB::table('crm_customers')->insertGetId(RecordService::fillNotNull('crm_customers', ['fk_id_ent' => $ent, 'fk_id_mp_profile' => (int) $mp, 'buyer_ref' => $ref, 'display_name' => mb_substr(trim((string) (($list[0]->ship_to_name ?? '') ?: $list[0]->cust_name)), 0, 150),
                    'first_order_date' => $dates[0] ?? null, 'last_order_date' => end($dates) ?: null, 'f_flagged' => 0, 'created_at' => now(), 'updated_at' => now()])); $made++; }
            else { $id = (int) $c->id; $set = array_filter(['first_order_date' => $dates && (! $c->first_order_date || $dates[0] < substr((string) $c->first_order_date, 0, 10)) ? $dates[0] : null, 'last_order_date' => $dates && (! $c->last_order_date || end($dates) > substr((string) $c->last_order_date, 0, 10)) ? end($dates) : null]);
                if ($set) DB::table('crm_customers')->where('id', $id)->update($set + ['updated_at' => now()]); }
            $linked += DB::table('t_sales')->whereIn('id', array_map(fn ($s) => $s->id, $list))->update(['fk_id_customer' => $id]);
        }
        return ['linked' => $linked, 'made' => $made, 'last' => $rows->isEmpty() ? null : (int) $rows->last()->id];      // 'last' lets a long first run go on past lines nobody can be told from
    }

    /** The customers list: who buys again first. $f: q (name), only (repeat | flagged | refunds), page. */
    public const SORTS = ['az' => 'Name A→Z', 'za' => 'Name Z→A', 'best' => 'Best buyers first', 'spent' => 'Most spent', 'recent' => 'Last order first'];
    public static function list(int $ent, ?object $u, array $f = []): array
    {
        $per = 50; $pg = max(1, (int) ($f['page'] ?? 1));
        $agg = DB::table('t_sales as s')->where('s.fk_id_ent', $ent)->whereNotNull('s.fk_id_customer')->where('s.status', '<>', 'Cancelled'); if ($u) $agg = Perm::mine($agg, 's.fk_id_branch');
        $agg->groupBy('s.fk_id_customer')->selectRaw('s.fk_id_customer cid, COUNT(DISTINCT s.order_no) orders, SUM(s.qty) units, SUM(COALESCE(s.total_amount_gbp, s.total_amount)) spent, SUM(s.profit) profit, SUM(s.refunded_at IS NOT NULL) refunds, COUNT(*) line_n, MAX(s.d_order) last_order, MAX(s.fk_id_marketplace) mp');
        $q = DB::table('crm_customers as c')->joinSub($agg, 'a', 'a.cid', '=', 'c.id')->leftJoin('mp_profiles as m', 'm.id', '=', 'c.fk_id_mp_profile')->where('c.fk_id_ent', $ent);
        if (($s = trim((string) ($f['q'] ?? ''))) !== '') $q->where(fn ($w) => $w->where('c.display_name', 'like', '%' . addcslashes($s, '%_\\') . '%')->orWhere('c.buyer_ref', 'like', '%' . addcslashes(mb_strtolower($s), '%_\\') . '%'));
        $only = (string) ($f['only'] ?? ''); if ($only === 'repeat') $q->where('a.orders', '>', 1); elseif ($only === 'flagged') $q->where('c.f_flagged', 1); elseif ($only === 'refunds') $q->where('a.refunds', '>', 0);
        /* owner 09-12 23:46: more filters from the back end – marketplace, how many orders, how much spent, last order – each with its count under the others */
        $exprs = self::FILTER_EXPR; $vals = []; foreach (array_keys($exprs) as $k) { $v = array_values(array_filter(array_map('strval', is_array($f[$k] ?? null) ? $f[$k] : explode(',', (string) ($f[$k] ?? ''))), fn ($x) => $x !== '')); if ($v) $vals[$k] = $v; }
        $base = clone $q; $apply = function ($x, ?string $skip) use ($vals, $exprs) { foreach ($vals as $k => $v) if ($k !== $skip) $x->whereIn(DB::raw($exprs[$k]), $v); return $x; };
        $filters = [];
        foreach ($exprs as $k => $e) {
            $n = $apply(clone $base, $k)->selectRaw("$e v, COUNT(*) n")->groupBy('v')->pluck('n', 'v')->all();
            $lab = $k === 'mp' ? DB::table('cat_marketplaces')->whereIn('id', array_keys($n))->pluck(DB::raw("COALESCE(NULLIF(marketplace_short,''), marketplace_descr)"), 'id')->all() : self::FILTER_LABELS[$k];
            $order = $k === 'mp' ? array_keys($n) : array_keys(self::FILTER_LABELS[$k]);
            $opts = []; foreach ($order as $v) if (isset($n[$v])) $opts[] = [(string) $v, (string) ($lab[$v] ?? ($v ?: 'Not known')), (int) $n[$v]];
            if ($k === 'mp') usort($opts, fn ($a, $b) => strnatcasecmp($a[1], $b[1]));
            $filters[] = ['key' => $k, 'label' => self::FILTER_NAMES[$k], 'options' => $opts];
        }
        $apply($q, null);
        $count = (clone $q)->count();
        $sort = (string) ($f['sort'] ?? 'az'); if (! isset(self::SORTS[$sort])) $sort = 'az';      // 8.2g: A→Z first; best buyers, most spent, last order, Z→A by choice
        match ($sort) { 'az' => $q->orderByRaw("c.display_name IS NULL OR c.display_name = ''")->orderBy('c.display_name'), 'za' => $q->orderByDesc('c.display_name'), 'best' => $q->orderByDesc('c.f_flagged')->orderByDesc('a.orders')->orderByDesc('a.spent'),
            'spent' => $q->orderByDesc('a.spent'), 'recent' => $q->orderByDesc('a.last_order') }; $q->orderBy('c.id');
        $rows = $q->offset(($pg - 1) * $per)->limit($per)->get(['c.id', 'c.display_name', 'c.f_flagged', 'm.name as marketplace', 'a.orders', 'a.units', 'a.spent', 'a.profit', 'a.refunds', 'a.line_n', 'a.last_order'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->display_name ?: 'Customer ' . $r->id, 'flagged' => (bool) $r->f_flagged, 'marketplace' => $r->marketplace, 'orders' => (int) $r->orders, 'units' => (int) $r->units, 'spent' => round((float) $r->spent, 2), 'profit' => round((float) $r->profit, 2),
                'refunds' => (int) $r->refunds, 'refund_rate' => $r->line_n ? (int) round(100 * $r->refunds / $r->line_n) : 0, 'last' => substr((string) $r->last_order, 0, 10)])->all();
        $tot = ReadCache::remember('cust:tot2:' . $ent . ':' . ($u->id ?? 0), 600, fn () => ['customers' => (int) DB::table('crm_customers')->where('fk_id_ent', $ent)->count(), 'repeat' => (int) DB::query()->fromSub((clone $agg), 'a')->where('a.orders', '>', 1)->count(), 'refunds' => (int) DB::query()->fromSub((clone $agg), 'a')->where('a.refunds', '>', 0)->count(),
            'flagged' => (int) DB::table('crm_customers')->where('fk_id_ent', $ent)->where('f_flagged', 1)->count(), 'unlinked' => (int) DB::table('t_sales')->where('fk_id_ent', $ent)->whereNull('fk_id_customer')->count()]);
        return ['filters' => $filters, 'f' => $vals, 'sort' => $sort, 'sorts' => self::SORTS, 'rows' => $rows, 'count' => $count, 'page' => $pg, 'pages' => (int) ceil($count / $per), 'totals' => $tot, 'currency' => Fx::base($ent)];
    }

    public const FILTER_NAMES = ['mp' => 'Marketplace', 'orders' => 'Orders', 'spent' => 'Spent', 'last' => 'Last order'];
    public const FILTER_EXPR = [
        'mp' => 'COALESCE(a.mp, 0)',      /* the marketplace the buyer bought on (from the sales) */
        'orders' => "CASE WHEN a.orders <= 1 THEN '1' WHEN a.orders <= 3 THEN '2-3' ELSE '4-' END",
        'spent' => "CASE WHEN a.spent < 10 THEN '0-10' WHEN a.spent < 50 THEN '10-50' WHEN a.spent < 250 THEN '50-250' ELSE '250-' END",
        'last' => "CASE WHEN a.last_order >= CURDATE() - INTERVAL 30 DAY THEN '30' WHEN a.last_order >= CURDATE() - INTERVAL 90 DAY THEN '90' WHEN a.last_order >= CURDATE() - INTERVAL 365 DAY THEN '365' ELSE 'old' END",
    ];
    public const FILTER_LABELS = ['orders' => ['1' => 'One order', '2-3' => '2 – 3 orders', '4-' => '4 or more'], 'spent' => ['0-10' => 'Under 10', '10-50' => '10 – 50', '50-250' => '50 – 250', '250-' => '250 and more'],
        'last' => ['30' => 'Last 30 days', '90' => '31 – 90 days ago', '365' => '3 – 12 months ago', 'old' => 'Over a year ago']];

    /** Everything of one buyer. */
    public static function page(int $ent, int $id, ?object $u): array
    {
        $c = DB::table('crm_customers as c')->leftJoin('mp_profiles as m', 'm.id', '=', 'c.fk_id_mp_profile')->where('c.id', $id)->where('c.fk_id_ent', $ent)->first(['c.*', 'm.name as profile_name']) ?? throw new \InvalidArgumentException('Customer not found.');
        $q = DB::table('t_sales as s')->leftJoin('t_branches as b', 'b.id', '=', 's.fk_id_branch')->where('s.fk_id_ent', $ent)->where('s.fk_id_customer', $id); if ($u) $q = Perm::mine($q, 's.fk_id_branch');
        $lines = $q->orderByDesc('s.d_order')->orderByDesc('s.id')->limit(500)->get(['s.id', 's.order_no', 's.d_order', 's.sku', 's.product_info', 's.qty', 's.total_amount', 's.total_amount_gbp', 's.profit', 's.status', 's.refunded_at', 's.refund_reason', 's.refund_loss_amount', 's.tracking_no',
            's.fk_product_id', 's.ship_to_city', 's.ship_to_postcode', 's.ship_to_country_code', 'b.shop_name']);
        $form = RecordService::formOfTable('t_sales'); $money = fn ($s) => (float) ($s->total_amount_gbp ?? $s->total_amount);
        $live = $lines->filter(fn ($s) => $s->status !== 'Cancelled'); $ref = $lines->filter(fn ($s) => $s->refunded_at);
        $cases = DB::table('t_sale_order_reminders')->where('fk_id_customer', $id)->orderByDesc('id')->limit(50)->get(['ebay_order_no', 'e_status', 'd_reply_by', 'priority'])->map(fn ($x) => ['order' => $x->ebay_order_no, 'status' => $x->e_status, 'reply_by' => $x->d_reply_by ? substr((string) $x->d_reply_by, 0, 10) : null, 'priority' => $x->priority,
            'overdue' => $x->e_status === 'PENDING' && $x->d_reply_by && substr((string) $x->d_reply_by, 0, 10) < date('Y-m-d')])->all();
        $warn = null; if ($first = $lines->first()) { try { $warn = ReturnAbuse::warning($ent, (int) $first->id); } catch (\Throwable $e) { } }
        $last = $lines->first();
        return ['customer' => ['id' => (int) $c->id, 'name' => $c->display_name ?: 'Customer ' . $c->id, 'marketplace' => $c->profile_name, 'first' => $c->first_order_date, 'last' => $c->last_order_date, 'flagged' => (bool) $c->f_flagged, 'notes' => $c->notes,
                'place' => $last ? trim(implode(', ', array_filter([$last->ship_to_city, $last->ship_to_postcode, $last->ship_to_country_code]))) : null, 'record' => ($f = RecordService::formOfTable('crm_customers')) ? "#/rec/$f/$id" : null],
            'stats' => ['orders' => $live->pluck('order_no')->unique()->count(), 'lines' => $live->count(), 'units' => (int) $live->sum('qty'), 'spent' => round($live->sum($money), 2), 'profit' => round((float) $live->sum('profit'), 2), 'refunds' => $ref->count(),
                'refund_rate' => $live->count() ? round(100 * $ref->count() / $live->count()) : 0, 'refund_loss' => round((float) $ref->sum('refund_loss_amount'), 2), 'shops' => $lines->pluck('shop_name')->filter()->unique()->values()->all()],
            'orders' => $lines->map(fn ($s) => ['id' => (int) $s->id, 'url' => $form ? "#/rec/$form/{$s->id}" : null, 'order' => $s->order_no, 'date' => substr((string) $s->d_order, 0, 10), 'shop' => $s->shop_name, 'sku' => $s->sku, 'product' => $s->fk_product_id ? (int) $s->fk_product_id : null, 'name' => mb_substr((string) $s->product_info, 0, 70),
                'qty' => (int) $s->qty, 'amount' => round($money($s), 2), 'profit' => $s->profit !== null ? round((float) $s->profit, 2) : null, 'status' => $s->status, 'refunded' => $s->refunded_at ? substr((string) $s->refunded_at, 0, 10) : null, 'refund_reason' => $s->refund_reason, 'tracking' => $s->tracking_no])->all(),
            'cases' => $cases, 'warning' => $warn, 'currency' => Fx::base($ent)];
    }

    public static function flag(int $ent, int $id, bool $on, ?string $notes): string
    {
        $c = DB::table('crm_customers')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Customer not found.');
        $set = ['f_flagged' => (int) $on, 'updated_at' => now()]; if ($notes !== null) $set['notes'] = mb_substr(trim($notes), 0, 2000) ?: null;
        DB::table('crm_customers')->where('id', $id)->update($set); Audit::log('crm_customers', $id, 'UPDATE', ['f_flagged' => [(int) $c->f_flagged, (int) $on]] + ($notes !== null ? ['notes' => [$c->notes, $set['notes']]] : []), 'Customer page', $ent);
        return $on ? 'Flagged – a warning shows on this buyer\'s next order.' : 'Saved.';
    }
}
