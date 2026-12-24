<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner 20-12 (claude/PARTNER_CAPITAL_DESIGN.md) – partner capital by ventures.
 *  • One pool (e.g. Vartleaves, opening £55,055 on 31 Dec 2025) and ventures inside it (TikTok, OnBuy, eBay, Temu …) or beside it (Amazon with its 5 investors).
 *  • Turnover is not capital: the same money goes round. Capital moves only by money in (IN), money out (OUT), profit / loss (PROFIT) and joins / leaves.
 *  • CAPITAL method: a month's profit is shared by capital × days (whose money ran from which date counts by itself); FIXED: the members' agreed %.
 *  • JOIN: a partner added to a venture brings pct % of his capital in the parent pool on that date (it leaves the pool and enters the venture); LEAVE reverses it.
 *  • Money in pence; every split by the largest remainder, so it adds to the penny. Events are facts: never edited – a wrong one is reversed.
 */
class PartnerCapital
{
    public const KINDS = ['OPEN' => 'Opening capital', 'IN' => 'Money put in', 'OUT' => 'Money taken out', 'PROFIT' => 'Profit / loss of the month', 'JOIN' => 'Joins this venture from the pool', 'LEAVE' => 'Leaves this venture back to the pool'];
    public const SOURCES = ['REPORT' => ['Marketplace report', '#1e8449'], 'INVOICE' => ['Invoice', '#1e8449'], 'BANK' => ['Bank line', '#1e8449'], 'CALC' => ['Worked out from proven figures', '#1f6fb2'],
        'DECISION' => ['Partners\' decision', '#b7950b'], 'SNAPSHOT' => ['Partner Audit 2026 (owner\'s figures)', '#6c3483'], 'MANUAL' => ['Typed by hand (with a reason)', '#d35400']];
    public const TREATMENTS = ['COST' => 'Landed cost only – the partnership pays the owner the landed cost and keeps the profit', 'SHARE' => 'Landed cost + a share of the profit – the owner gets the landed cost and his agreed % of the profit (or loss)', 'OWNER' => 'The owner\'s sale – all the money after the marketplace fees goes to the owner'];

    /** Split $total pence by $weights so the parts add to the penny (largest remainder). */
    public static function split(int $total, array $weights): array
    {
        $sum = array_sum($weights); if (! $weights) return [];
        if ($sum <= 0) { $n = count($weights); $weights = array_fill_keys(array_keys($weights), 1); $sum = $n; }
        $out = []; $rem = []; $given = 0; $sign = $total < 0 ? -1 : 1; $abs = abs($total);
        foreach ($weights as $k => $w) { $exact = $abs * $w / $sum; $out[$k] = (int) floor($exact); $rem[$k] = $exact - $out[$k]; $given += $out[$k]; }
        arsort($rem); foreach (array_slice(array_keys($rem), 0, $abs - $given) as $k) $out[$k]++;
        return array_map(fn ($v) => $v * $sign, $out);
    }

    private static function days(string $a, string $b): int { return (int) round((strtotime($b) - strtotime($a)) / 86400); }

    /**
     * The whole calculation from the events (scenario 0 = Actual, or a scenario on top of Actual).
     * Returns per venture × partner × month: opening, in, out, join, profit, closing, share % (the weight used), and the proofs.
     */
    public static function compute(int $ent, int $scenario = 0, ?string $until = null): array
    {
        $vs = DB::table('pc_ventures')->where('fk_id_ent', $ent)->orderBy('id')->get()->keyBy('id');
        $members = DB::table('pc_members')->whereIn('venture_id', $vs->keys()->all() ?: [0])->get()->groupBy('venture_id');
        $ev = DB::table('pc_events')->where('fk_id_ent', $ent)->whereIn('scenario_id', array_unique([0, $scenario]))
            ->whereNotIn('id', DB::table('pc_events')->where('fk_id_ent', $ent)->whereNotNull('reverses_id')->pluck('reverses_id')->all() ?: [0])->whereNull('reverses_id')
            ->when($until, fn ($q) => $q->where('event_date', '<=', $until))->orderBy('event_date')->orderByRaw("FIELD(kind,'OPEN','IN','JOIN','LEAVE','OUT','PROFIT')")->orderBy('id')->get();
        // 23-12, the same as Partner Audit: money taken out still worked on the day it left, so it counts to the end of that day (as a membership's last day does)
        $eff = fn ($e) => $e->kind === 'OUT' ? date('Y-m-d', strtotime($e->event_date . ' +1 day')) : substr((string) $e->event_date, 0, 10);
        $rank = array_flip(['OPEN', 'IN', 'JOIN', 'LEAVE', 'OUT', 'PROFIT']);
        $ev = $ev->sort(fn ($a, $b) => [substr($a->event_date, 0, 7), $eff($a), $rank[$a->kind] ?? 9, $a->id] <=> [substr($b->event_date, 0, 7), $eff($b), $rank[$b->kind] ?? 9, $b->id])->values();
        $cap = []; $acc = []; $last = null; $rows = []; $vprof = []; $vpct = []; $warn = []; $evp = []; $tot = ['in' => 0, 'out' => 0, 'profit' => 0, 'open' => 0];
        $row = function ($v, $p, $m) use (&$rows, &$cap) { $rows[$v][$p][$m] ??= ['opening' => $cap[$v][$p] ?? 0, 'in' => 0, 'out' => 0, 'join' => 0, 'profit' => 0, 'closing' => 0, 'pct' => null]; };
        // owner 20-12 (as Partner Audit: "Fahad stops on his exit date"): a partner whose membership of a venture ended earns there only up to that day
        $ends = []; foreach ($members as $vv => $ms) foreach ($ms->groupBy('party_id') as $pp => $rs) $ends[$vv][(int) $pp] = $rs->contains(fn ($r) => ! $r->date_to) ? null : date('Y-m-d', strtotime($rs->max('date_to') . ' +1 day'));
        $span = function ($v, $p, string $a, string $b) use (&$ends) { $e = $ends[$v][$p] ?? null; if ($e !== null && $e < $b) $b = $e; return $b > $a ? self::days($a, $b) : 0; };
        $advance = function (string $to) use (&$cap, &$acc, &$last, $span) { if ($last !== null && $to > $last) { foreach ($cap as $v => $ps) foreach ($ps as $p => $c) $acc[$v][$p] = ($acc[$v][$p] ?? 0) + max(0, $c) * $span($v, $p, $last, $to); } $last = $to; };
        $monthOf = fn (string $d) => substr($d, 0, 7);
        $curMonth = null;
        foreach ($ev as $e) {
            $m = $monthOf($e->event_date);
            if ($curMonth !== null && $m !== $curMonth) { $advance(date('Y-m-01', strtotime($m . '-01'))); $acc = []; }      // a new month: capital-days start again
            if ($curMonth === null || $m !== $curMonth) { $curMonth = $m; if ($last === null || $last < $m . '-01') $last = $m . '-01'; }
            $v = (int) $e->venture_id; $p = $e->party_id ? (int) $e->party_id : null;
            if ($e->kind !== 'PROFIT') $advance($eff($e));
            switch ($e->kind) {
                case 'OPEN': case 'IN':
                    $row($v, $p, $m); $rows[$v][$p][$m]['in'] += (int) $e->amount_p; $cap[$v][$p] = ($cap[$v][$p] ?? 0) + (int) $e->amount_p; $tot[$e->kind === 'OPEN' ? 'open' : 'in'] += (int) $e->amount_p; break;
                case 'OUT':
                    $row($v, $p, $m); $rows[$v][$p][$m]['out'] += (int) $e->amount_p; $cap[$v][$p] = ($cap[$v][$p] ?? 0) - (int) $e->amount_p; $tot['out'] += (int) $e->amount_p; break;
                case 'JOIN': case 'LEAVE':
                    $parent = $e->kind === 'JOIN' ? (int) ($vs[$v]->parent_id ?? 0) : $v; $child = $e->kind === 'JOIN' ? $v : (int) ($vs[$v]->parent_id ?? 0);
                    if (! $parent || ! $child) { $warn[] = "Event #{$e->id}: the venture has no pool above it."; break; }
                    $amt = (int) round(($cap[$parent][$p] ?? 0) * ((float) $e->pct) / 100);
                    $row($parent, $p, $m); $rows[$parent][$p][$m]['join'] -= $amt; $row($child, $p, $m); $rows[$child][$p][$m]['join'] += $amt;
                    $cap[$parent][$p] = ($cap[$parent][$p] ?? 0) - $amt; $cap[$child][$p] = ($cap[$child][$p] ?? 0) + $amt; break;
                case 'PROFIT':
                    $end = date('Y-m-d', strtotime($m . '-01 +1 month'));
                    $weights = [];
                    if (($vs[$v]->method ?? '') === 'POOL') {      // owner 20-12: a venture on the pool's money – profit by its members' pool capital × days (as Partner Audit: Vartleaves by Omer's and Aashiq's capital); the profit is the venture's own
                        $par = (int) ($vs[$v]->parent_id ?? 0); if (! $par) { $warn[] = ($vs[$v]->name ?? $v) . ' shares the pool\'s money but has no pool above it.'; break; }
                        $mem = []; foreach ($members[$v] ?? [] as $mb) if ($mb->date_from <= $e->event_date && (! $mb->date_to || $mb->date_to >= $e->event_date)) $mem[(int) $mb->party_id] = (float) ($mb->fixed_pct ?: 1);
                        $tmp = $acc[$par] ?? []; if ($last !== null && $end > $last) foreach ($cap[$par] ?? [] as $pp => $c) $tmp[$pp] = ($tmp[$pp] ?? 0) + max(0, $c) * $span($par, $pp, $last, $end);
                        $weights = array_filter(array_intersect_key($tmp, $mem), fn ($w) => $w > 0); if (! $weights) $weights = $mem;
                        if (! $weights) { $warn[] = 'Profit of ' . $m . ' in ' . ($vs[$v]->name ?? $v) . ' has nobody to go to – add its partners.'; break; }
                        $sumW = array_sum($weights);
                        foreach (self::split((int) $e->amount_p, $weights) as $pp => $part) {
                            $row($v, $pp, $m); $rows[$v][$pp][$m]['profit'] += $part; $rows[$v][$pp][$m]['pct'] = round(100 * $weights[$pp] / $sumW, 4); $cap[$v][$pp] = ($cap[$v][$pp] ?? 0) + $part;
                            $vprof[$v][$pp] = ($vprof[$v][$pp] ?? 0) + $part; $vpct[$v][$pp] = round(100 * $weights[$pp] / $sumW, 4);
                        }
                        $tot['profit'] += (int) $e->amount_p; $evp[$v] = ($evp[$v] ?? 0) + (int) $e->amount_p; break;
                    }
                    if (($vs[$v]->method ?? 'CAPITAL') === 'FIXED') {
                        foreach ($members[$v] ?? [] as $mb) if ($mb->date_from <= $e->event_date && (! $mb->date_to || $mb->date_to >= $e->event_date)) $weights[(int) $mb->party_id] = (float) $mb->fixed_pct;
                    } else {
                        $tmp = $acc[$v] ?? []; if ($last !== null && $end > $last) foreach ($cap[$v] ?? [] as $pp => $c) $tmp[$pp] = ($tmp[$pp] ?? 0) + max(0, $c) * $span($v, $pp, $last, $end);
                        $weights = array_filter($tmp, fn ($w) => $w > 0);
                        if (! $weights) foreach ($members[$v] ?? [] as $mb) if ($mb->date_from <= $e->event_date && (! $mb->date_to || $mb->date_to >= $e->event_date)) $weights[(int) $mb->party_id] = (float) ($mb->fixed_pct ?: 1);
                    }
                    if (! $weights) { $warn[] = 'Profit of ' . $m . ' in ' . ($vs[$v]->name ?? $v) . ' has nobody to go to – add its partners.'; break; }
                    $sumW = array_sum($weights);
                    foreach (self::split((int) $e->amount_p, $weights) as $pp => $part) {
                        $row($v, $pp, $m); $rows[$v][$pp][$m]['profit'] += $part; $rows[$v][$pp][$m]['pct'] = round(100 * $weights[$pp] / $sumW, 4);
                        $cap[$v][$pp] = ($cap[$v][$pp] ?? 0) + $part;
                    }
                    $tot['profit'] += (int) $e->amount_p; $evp[$v] = ($evp[$v] ?? 0) + (int) $e->amount_p; break;
            }
            foreach ($cap as $vv => $ps) foreach ($ps as $pp => $c) if (isset($rows[$vv][$pp][$m])) $rows[$vv][$pp][$m]['closing'] = $c;
        }
        // closing for every row, and months without events carried (so a statement has no holes)
        foreach ($rows as $v => &$ps) foreach ($ps as $p => &$ms) { ksort($ms); $run = null; foreach ($ms as $m => &$r) { if ($run !== null) $r['opening'] = $run; $r['closing'] = $r['opening'] + $r['in'] - $r['out'] + $r['join'] + $r['profit']; $run = $r['closing']; } unset($r); } unset($ps, $ms);
        $capital = 0; foreach ($cap as $ps) $capital += array_sum($ps);
        $proofs = [['Partners\' capital = opening + money in − money out + profit (joins only move it)', $capital, $tot['open'] + $tot['in'] - $tot['out'] + $tot['profit']]];
        // owner 20-12 (Rule 0, as Partner Audit "all checks match to the penny"): every total worked out a second way, from the statement lines
        $sIn = 0; $sOut = 0; $sJoin = 0; $sProf = []; $last = []; $perP = [];
        foreach ($rows as $v => $ps) foreach ($ps as $p => $ms) { foreach ($ms as $r) { $sIn += $r['in']; $sOut += $r['out']; $sJoin += $r['join']; $sProf[$v] = ($sProf[$v] ?? 0) + $r['profit']; } $l = end($ms); $last[$v][$p] = $l['closing']; $perP[$p] = ($perP[$p] ?? 0) + $l['closing']; }
        $proofs[] = ['Statement: the last closing of every partner in every venture adds up to the capital', array_sum(array_map('array_sum', $last)), $capital];
        $proofs[] = ['Statement: money in on the lines = opening + money in', $sIn, $tot['open'] + $tot['in']];
        $proofs[] = ['Statement: money out on the lines = money out', $sOut, $tot['out']];
        $proofs[] = ['Joins only move capital between pool and venture – they add up to nothing', $sJoin, 0];
        foreach ($evp as $v => $amt) $proofs[] = [($vs[$v]->name ?? ('Venture ' . $v)) . ': profit shared out to partners = its profit lines', $sProf[$v] ?? 0, $amt];
        $perC = []; foreach ($cap as $v => $ps) foreach ($ps as $p => $x) $perC[$p] = ($perC[$p] ?? 0) + $x;
        foreach ($perC as $p => $x) $proofs[] = [($p ? PartnerService::name((int) $p) : 'Not given to anyone') . ': capital worked out line by line = statement closing', $x, $perP[$p] ?? 0];
        foreach ($cap as $v => $ps) foreach ($ps as $p => $x) if (isset($last[$v][$p])) $proofs[] = [($vs[$v]->name ?? $v) . ' · ' . ($p ? PartnerService::name((int) $p) : '—') . ': capital = statement', $x, $last[$v][$p]];
        return ['rows' => $rows, 'capital' => $cap, 'total' => $capital, 'totals' => $tot, 'proofs' => array_map(fn ($x) => ['check' => $x[0], 'a' => $x[1], 'b' => $x[2], 'ok' => $x[1] === $x[2]], $proofs), 'warnings' => $warn, 'venture_profit' => $vprof, 'venture_pct' => $vpct];
    }

    // ---------------- reading for the screen ----------------
    public static function page(object $u, int $ent, array $f): array
    {
        self::canRead($u);
        $scen = (int) ($f['scenario'] ?? 0); $c = self::compute($ent, $scen, $f['until'] ?? null);
        $vs = DB::table('pc_ventures')->where('fk_id_ent', $ent)->orderBy('parent_id')->orderBy('name')->get();
        $parties = collect($c['capital'])->flatMap(fn ($ps) => array_keys($ps))->merge(DB::table('pc_members')->whereIn('venture_id', $vs->pluck('id')->all() ?: [0])->pluck('party_id'))->unique()->filter()->values();
        $only = PartnerService::partnerOfUser((int) $u->id);      // a partner sees only himself
        $name = fn ($id) => PartnerService::name((int) $id);
        $ventures = $vs->map(function ($v) use ($c, $name, $only) {
            $mem = DB::table('pc_members')->where('venture_id', $v->id)->get();
            $caps = $c['capital'][$v->id] ?? []; $prof = []; foreach ($c['rows'][$v->id] ?? [] as $p => $ms) $prof[$p] = array_sum(array_column($ms, 'profit'));
            $tot = array_sum($caps);
            return ['id' => (int) $v->id, 'name' => $v->name, 'parent_id' => $v->parent_id ? (int) $v->parent_id : null, 'method' => $v->method, 'color' => $v->color, 'scope' => json_decode((string) $v->scope_json, true) ?: [], 'start' => $v->start_date, 'note' => $v->note,
                'opening_cash' => $v->opening_cash_p !== null ? (int) $v->opening_cash_p : null, 'opening_goods' => isset($v->opening_goods_p) && $v->opening_goods_p !== null ? (int) $v->opening_goods_p : null, 'funder_party_id' => $v->funder_party_id ? (int) $v->funder_party_id : null,
                'capital' => $tot, 'profit' => array_sum($prof),
                'partners' => collect($caps + array_fill_keys(array_keys($prof), 0))->filter(fn ($x, $p) => ! $only || $p === $only)->map(fn ($x, $p) => ['id' => $p, 'name' => $name($p), 'capital' => $x, 'profit' => $prof[$p] ?? 0, 'pct' => $v->method === 'POOL' ? ($c['venture_pct'][$v->id][$p] ?? ($tot ? round(100 * $x / $tot, 2) : 0)) : ($tot ? round(100 * $x / $tot, 2) : 0)])->values(),
                'members' => $mem->filter(fn ($m) => ! $only || (int) $m->party_id === $only)->map(fn ($m) => ['id' => (int) $m->id, 'party_id' => (int) $m->party_id, 'name' => $name($m->party_id), 'fixed_pct' => $m->fixed_pct !== null ? (float) $m->fixed_pct : null, 'from' => $m->date_from, 'to' => $m->date_to])->values()];
        });
        $statement = [];
        foreach ($c['rows'] as $v => $ps) foreach ($ps as $p => $ms) { if ($only && $p !== $only) continue; foreach ($ms as $m => $r) $statement[] = ['venture_id' => $v, 'party_id' => $p, 'name' => $name($p), 'month' => $m] + $r; }
        $events = DB::table('pc_events')->where('fk_id_ent', $ent)->whereIn('scenario_id', [0, $scen])->when($only, fn ($q) => $q->where(fn ($w) => $w->where('party_id', $only)->orWhereNull('party_id')))->orderByDesc('event_date')->orderByDesc('id')->limit(2000)->get()
            ->map(fn ($e) => ['id' => (int) $e->id, 'venture_id' => (int) $e->venture_id, 'party_id' => $e->party_id ? (int) $e->party_id : null, 'name' => $e->party_id ? $name($e->party_id) : null, 'date' => $e->event_date, 'kind' => $e->kind, 'amount' => (int) $e->amount_p, 'pct' => $e->pct !== null ? (float) $e->pct : null, 'source' => $e->source, 'ref' => $e->ref, 'note' => $e->note, 'scenario' => (int) $e->scenario_id, 'paper' => $e->paper_id ? (int) $e->paper_id : null, 'reversed' => DB::table('pc_events')->where('reverses_id', $e->id)->exists(), 'is_reversal' => (bool) $e->reverses_id]);
        $snap = DB::table('pc_snapshots')->where('fk_id_ent', $ent)->orderByDesc('id')->first();
        $confidence = self::confidence($ent, $scen);
        $compare = null;      // owner 20-12: What-if on top of Actual – each partner's capital both ways
        if ($scen > 0) { $a = self::compute($ent, 0, $f['until'] ?? null); $per = fn ($cc) => collect($cc['capital'])->reduce(function ($t, $ps) { foreach ($ps as $p => $x) $t[$p] = ($t[$p] ?? 0) + $x; return $t; }, []);
            $pa = $per($a); $pw = $per($c); $compare = collect(array_unique(array_merge(array_keys($pa), array_keys($pw))))->filter(fn ($p) => ! $only || $p === $only)->map(fn ($p) => ['id' => $p, 'name' => $name($p), 'actual' => $pa[$p] ?? 0, 'whatif' => $pw[$p] ?? 0, 'diff' => ($pw[$p] ?? 0) - ($pa[$p] ?? 0)])->values()->all();
            $compare = ['rows' => $compare, 'lines' => DB::table('pc_events')->where('fk_id_ent', $ent)->where('scenario_id', $scen)->whereNull('reverses_id')->count()]; }
        return ['ventures' => $ventures, 'statement' => $statement, 'events' => $events, 'total' => $c['total'], 'totals' => $c['totals'], 'proofs' => $c['proofs'], 'warnings' => $c['warnings'], 'scenario' => $scen, 'compare' => $compare, 'confidence' => $confidence,
            'partners' => $only ? [['id' => $only, 'name' => $name($only), 'is_partner' => true]] : self::people($ent, $parties->all()),
            'with_capital' => $parties->map(fn ($p) => ['id' => (int) $p, 'name' => $name($p)])->values(),
            'products' => DB::table('pc_products')->where('fk_id_ent', $ent)->orderBy('owner_party_id')->orderBy('name')->get()->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'words' => $r->match_words, 'owner_party_id' => $r->owner_party_id ? (int) $r->owner_party_id : null, 'owner' => $r->owner_party_id ? $name($r->owner_party_id) : 'The partnership', 'treatment' => $r->treatment, 'landed_each' => $r->landed_each_p !== null ? (int) $r->landed_each_p : null, 'owner_share_pct' => $r->owner_share_pct !== null ? (float) $r->owner_share_pct : null, 'from' => $r->date_from, 'to' => $r->date_to, 'note' => $r->note]),
            'shops' => DB::table('t_branches')->where('fk_id_ent', $ent)->orderBy('shop_no')->get(['id', 'shop_no', 'shop_name', 'fk_id_marketplace'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => trim($b->shop_no . ' ' . $b->shop_name), 'mp' => (int) $b->fk_id_marketplace]),
            'kinds' => self::KINDS, 'bases' => self::BASES, 'sources' => self::SOURCES, 'treatments' => self::TREATMENTS, 'snapshot' => $snap ? ['id' => (int) $snap->id, 'title' => $snap->title, 'taken_at' => \Illuminate\Support\Carbon::parse($snap->taken_at)->setTimezone('Asia/Karachi')->format('Y-m-d H:i'), 'source' => $snap->source, 'data' => json_decode($snap->data_json, true)] : null,
            'cash' => $only ? [] : self::cash($ent), 'vat' => $only ? null : (function () use ($ent) { try { return self::vat($ent); } catch (\Throwable $e) { return ['periods' => [], 'error' => $e->getMessage()]; } })(), 'owner_sales' => $only ? [] : self::ownerSales($ent),
            'banks' => $only ? [] : DB::table('fin_bank_accounts')->where('is_active', 1)->orderBy('bank_name')->get(['id', 'bank_name', 'account_label', 'currency'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => trim($b->bank_name . ' ' . $b->account_label . ' ' . $b->currency)]),
            'can_edit' => ! $only && (SecretLock::realOwner($u) || Perm::has($u, 'admin.permissions') || ($u->role_code ?? '') === 'FINANCE')];
    }

    // ---------------- changes (owner / finance) ----------------
    /** Who may read: the Owner, Finance (or the permissions right), and a partner his own part – as the menu says; nobody else, not even by typing the address (23-12). */
    public static function canRead(object $u): void
    {
        if (! PartnerService::partnerOfUser((int) $u->id)) self::guard($u);
    }

    /** The same gate for the pages beside this one (holdings). */
    public static function canEdit(object $u): void { self::guard($u); }

    private static function guard(object $u): void
    {
        if (PartnerService::partnerOfUser((int) $u->id) || ! (SecretLock::realOwner($u) || Perm::has($u, 'admin.permissions') || ($u->role_code ?? '') === 'FINANCE')) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner or Finance changes partner capital.');
    }

    public static function saveVenture(object $u, int $ent, array $d, ?int $id = null): array
    {
        self::guard($u);
        $name = trim((string) ($d['name'] ?? '')); if ($name === '') throw new \InvalidArgumentException('Name the venture (e.g. TikTok).');
        $parent = ! empty($d['parent_id']) ? (int) $d['parent_id'] : null;
        if (($d['method'] ?? '') === 'POOL' && ! $parent) throw new \InvalidArgumentException('A venture on the pool\'s money needs its pool.');
        if ($parent && ($parent === $id || ! DB::table('pc_ventures')->where('id', $parent)->where('fk_id_ent', $ent)->exists())) throw new \InvalidArgumentException('Choose its pool.');
        $row = ['fk_id_ent' => $ent, 'name' => mb_substr($name, 0, 80), 'parent_id' => $parent, 'method' => in_array($d['method'] ?? '', ['FIXED', 'POOL'], true) ? $d['method'] : 'CAPITAL', 'color' => preg_match('/^#[0-9a-f]{6}$/i', (string) ($d['color'] ?? '')) ? $d['color'] : null,
            'scope_json' => json_encode(['shops' => array_values(array_map('intval', (array) ($d['shops'] ?? []))), 'products' => array_values(array_map('intval', (array) ($d['products'] ?? []))), 'banks' => array_values(array_map('intval', (array) ($d['banks'] ?? [])))]),
            'opening_cash_p' => isset($d['opening_cash']) && $d['opening_cash'] !== '' && $d['opening_cash'] !== null ? (int) round((float) $d['opening_cash'] * 100) : null, 'funder_party_id' => ! empty($d['funder_party_id']) ? (int) $d['funder_party_id'] : null,
            'opening_goods_p' => isset($d['opening_goods']) && $d['opening_goods'] !== '' && $d['opening_goods'] !== null ? (int) round((float) $d['opening_goods'] * 100) : null,
            'start_date' => ! empty($d['start']) ? date('Y-m-d', strtotime((string) $d['start'])) : '2026-01-01', 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255), 'updated_at' => now()];
        if ($id) DB::table('pc_ventures')->where('id', $id)->where('fk_id_ent', $ent)->update($row); else $id = (int) DB::table('pc_ventures')->insertGetId($row + ['created_at' => now()]);
        Audit::log('pc_ventures', $id, $id ? 'UPDATE' : 'INSERT', ['venture' => [null, $name]], null, $ent);
        return ['id' => $id, 'message' => "Saved: $name."];
    }

    public static function saveMember(object $u, int $ent, array $d, ?int $id = null): array
    {
        self::guard($u);
        $v = (int) ($d['venture_id'] ?? 0); if (! DB::table('pc_ventures')->where('id', $v)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose the venture.');
        $parties = array_values(array_filter(array_map('intval', (array) ($d['party_ids'] ?? [$d['party_id'] ?? 0])))); if (! $parties) throw new \InvalidArgumentException('Choose the partner(s).');
        $from = date('Y-m-d', strtotime((string) ($d['from'] ?? 'today'))); $to = ! empty($d['to']) ? date('Y-m-d', strtotime((string) $d['to'])) : null;
        $n = 0;
        foreach ($parties as $p) {
            $row = ['venture_id' => $v, 'party_id' => $p, 'fixed_pct' => isset($d['fixed_pct']) && $d['fixed_pct'] !== '' ? (float) $d['fixed_pct'] : null, 'date_from' => $from, 'date_to' => $to, 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255), 'updated_at' => now()];
            if ($id) DB::table('pc_members')->where('id', $id)->update($row); else DB::table('pc_members')->insert($row + ['created_at' => now()]);
            if (! $id && ! empty($d['join_pct']) && DB::table('pc_ventures')->where('id', $v)->value('parent_id'))      // joins with that share of his pool capital
                self::addEvent($u, $ent, ['venture_id' => $v, 'party_id' => $p, 'date' => $from, 'kind' => 'JOIN', 'pct' => (float) $d['join_pct'], 'source' => 'DECISION', 'note' => 'Joined from the pool with ' . (float) $d['join_pct'] . '% of his pool capital']);
            $n++;
        }
        return ['message' => "$n partner(s) saved."];
    }

    public static function addEvent(object $u, int $ent, array $d): array
    {
        self::guard($u);
        $v = (int) ($d['venture_id'] ?? 0); if (! DB::table('pc_ventures')->where('id', $v)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose the venture.');
        $kind = (string) ($d['kind'] ?? ''); if (! isset(self::KINDS[$kind])) throw new \InvalidArgumentException('Choose what happened.');
        $date = (string) ($d['date'] ?? ''); if (! strtotime($date)) throw new \InvalidArgumentException('Choose the date.');
        $party = ! empty($d['party_id']) ? (int) $d['party_id'] : null;
        if ($kind !== 'PROFIT' && ! $party) throw new \InvalidArgumentException('Choose whose money it is.');
        if (in_array($kind, ['JOIN', 'LEAVE'], true) && (! isset($d['pct']) || (float) $d['pct'] <= 0 || (float) $d['pct'] > 100)) throw new \InvalidArgumentException('How much of his capital moves (1–100 %)?');
        $amount = (int) round(((float) ($d['amount'] ?? 0)) * 100);
        if (! in_array($kind, ['JOIN', 'LEAVE', 'PROFIT'], true) && $amount <= 0) throw new \InvalidArgumentException('Type the amount (more than 0).');
        $src = isset(self::SOURCES[$d['source'] ?? '']) ? $d['source'] : 'MANUAL';
        if ($src === 'MANUAL' && trim((string) ($d['note'] ?? '')) === '') throw new \InvalidArgumentException('A figure typed by hand needs its reason.');
        $date = date('Y-m-d', strtotime($date)); if ($kind === 'PROFIT') $date = date('Y-m-t', strtotime($date));      // a month's profit sits on its last day
        if (! (int) ($d['scenario'] ?? 0)) PartnerPeriods::guard($ent, $date);
        $id = (int) DB::table('pc_events')->insertGetId(['fk_id_ent' => $ent, 'venture_id' => $v, 'party_id' => $party, 'event_date' => $date, 'kind' => $kind, 'amount_p' => $amount, 'pct' => $d['pct'] ?? null, 'source' => $src,
            'ref' => mb_substr((string) ($d['ref'] ?? ''), 0, 120), 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255), 'scenario_id' => (int) ($d['scenario'] ?? 0), 'paper_id' => self::paper($ent, $d), 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        self::keepPaper($u, $ent, $d, self::KINDS[$kind]);
        return ['id' => $id, 'message' => self::KINDS[$kind] . ' saved.' . (self::paper($ent, $d) ? ' Its paper is kept with it.' : '')];
    }

    /** A wrong fact is never changed or deleted – a reversal line takes it out (both stay in the history). */
    public static function reverse(object $u, int $ent, int $id, string $why): array
    {
        self::guard($u); if (trim($why) === '') throw new \InvalidArgumentException('Why is it taken out?');
        $e = DB::table('pc_events')->where('id', $id)->where('fk_id_ent', $ent)->whereNull('reverses_id')->first() ?? throw new \InvalidArgumentException('Not found.');
        if (DB::table('pc_events')->where('reverses_id', $id)->exists()) return ['message' => 'Already taken out.'];
        if (! $e->scenario_id) PartnerPeriods::guard($ent, (string) $e->event_date);
        DB::table('pc_events')->insert(['fk_id_ent' => $ent, 'venture_id' => $e->venture_id, 'party_id' => $e->party_id, 'event_date' => $e->event_date, 'kind' => $e->kind, 'amount_p' => $e->amount_p, 'pct' => $e->pct, 'source' => $e->source, 'ref' => $e->ref,
            'note' => 'Taken out: ' . mb_substr($why, 0, 200), 'scenario_id' => $e->scenario_id, 'reverses_id' => $id, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        return ['message' => 'Taken out – the figures are worked out again.'];
    }

    /** Monthly profit of a venture from MoreOrderz's own locked months of its shops (source CALC). */
    public static function pullProfit(object $u, int $ent, int $ventureId, string $from, string $to): array
    {
        self::guard($u);
        $v = DB::table('pc_ventures')->where('id', $ventureId)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.');
        $shops = (json_decode((string) $v->scope_json, true)['shops'] ?? []) ?: throw new \InvalidArgumentException('Choose the venture\'s shops first.');
        $months = DB::table('aud_runs')->whereIn('fk_id_branch', $shops)->where('status', 'LOCKED')->whereBetween('period_month', [substr($from, 0, 7), substr($to, 0, 7)])->selectRaw('period_month m, SUM(net_profit) p')->groupBy('m')->pluck('p', 'm');
        $n = 0;
        foreach ($months as $m => $p) {
            $date = date('Y-m-t', strtotime($m . '-01'));
            if (DB::table('pc_events')->where('venture_id', $ventureId)->where('kind', 'PROFIT')->where('event_date', $date)->where('source', 'CALC')->where('scenario_id', 0)->whereNull('reverses_id')->whereNotIn('id', DB::table('pc_events')->whereNotNull('reverses_id')->pluck('reverses_id')->all() ?: [0])->exists()) continue;
            self::addEvent($u, $ent, ['venture_id' => $ventureId, 'kind' => 'PROFIT', 'date' => $date, 'amount' => round((float) $p, 2), 'source' => 'CALC', 'ref' => 'locked months ' . $m, 'note' => 'From the locked months of its shops']); $n++;
        }
        return ['message' => $n ? "$n month(s) of profit brought from the locked months." : 'No new locked month to bring.'];
    }

    public static function saveProduct(object $u, int $ent, array $d, ?int $id = null): array
    {
        self::guard($u);
        $name = trim((string) ($d['name'] ?? '')); $words = trim((string) ($d['words'] ?? '')); if ($name === '' || $words === '') throw new \InvalidArgumentException('Name the product and the words that find it.');
        $t = in_array($d['treatment'] ?? 'SHARE', ['SHARE', 'COST', 'OWNER'], true) ? $d['treatment'] : 'SHARE';
        $row = ['fk_id_ent' => $ent, 'name' => mb_substr($name, 0, 120), 'match_words' => mb_substr($words, 0, 255), 'owner_party_id' => ! empty($d['owner_party_id']) ? (int) $d['owner_party_id'] : null, 'treatment' => $t,
            'landed_each_p' => isset($d['landed_each']) && $d['landed_each'] !== '' && $d['landed_each'] !== null ? (int) round((float) $d['landed_each'] * 100) : null, 'owner_share_pct' => isset($d['owner_share_pct']) && $d['owner_share_pct'] !== '' ? max(0, min(100, (float) $d['owner_share_pct'])) : null,
            'date_from' => ! empty($d['from']) ? $d['from'] : null, 'date_to' => ! empty($d['to']) ? $d['to'] : null, 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255), 'updated_at' => now()];
        if ($id) DB::table('pc_products')->where('id', $id)->where('fk_id_ent', $ent)->update($row); else $id = (int) DB::table('pc_products')->insertGetId($row + ['created_at' => now()]);
        return ['id' => $id, 'message' => "Saved: $name."];
    }

    /** The Partner Audit's own figures, kept as they are (read only). */
    public static function saveSnapshot(object $u, int $ent, array $data, string $title, string $source): array
    {
        if (! SecretLock::realOwner($u)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner.');
        $id = (int) DB::table('pc_snapshots')->insertGetId(['fk_id_ent' => $ent, 'title' => mb_substr($title, 0, 120), 'source' => mb_substr($source, 0, 255), 'taken_at' => now(), 'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE), 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        return ['id' => $id, 'message' => 'The Partner Audit figures are kept (read only).'];
    }

    // ---------------- the pool's cash (owner 20-12 01:02) ----------------
    /** Owner 20-12 (Rule 0, as Partner Audit "confidence"): of all the £ on the money lines, how much comes straight from reports, invoices or the bank. */
    public static function confidence(int $ent, int $scenario = 0): array
    {
        $gone = DB::table('pc_events')->where('fk_id_ent', $ent)->whereNotNull('reverses_id')->pluck('reverses_id')->all() ?: [0];
        $by = DB::table('pc_events')->where('fk_id_ent', $ent)->whereIn('scenario_id', array_unique([0, $scenario]))->whereNull('reverses_id')->whereNotIn('id', $gone)
            ->selectRaw('source, SUM(ABS(amount_p)) AS p, COUNT(*) AS n')->groupBy('source')->get();
        $all = (int) $by->sum('p'); $straight = (int) $by->whereIn('source', ['REPORT', 'INVOICE', 'BANK'])->sum('p');
        $rows = $by->map(fn ($r) => ['source' => $r->source, 'label' => self::SOURCES[$r->source][0] ?? $r->source, 'color' => self::SOURCES[$r->source][1] ?? '#888', 'amount' => (int) $r->p, 'lines' => (int) $r->n, 'pct' => $all ? round(100 * $r->p / $all, 1) : 0])->sortByDesc('amount')->values()->all();
        return ['pct' => $all ? round(100 * $straight / $all, 1) : 0, 'straight' => $straight, 'all' => $all, 'by' => $rows];
    }

    private static function liveCash($q) { return $q->whereNull('reverses_id')->whereNotIn('id', DB::table('pc_cash')->whereNotNull('reverses_id')->pluck('reverses_id')->all() ?: [0]); }

    /**
     * Each pool with an opening cash: month by month money in / out and the cash at month end, the lowest point,
     * and where the cash (with the sales money back in) would go below nothing – from that date whoever paid (the funder) put his money in.
     * Partner money paid straight to suppliers is not pool cash (it is a money-in event); a funding line made here is.
     */
    public static function cash(int $ent): array
    {
        $out = [];
        foreach (DB::table('pc_ventures')->where('fk_id_ent', $ent)->whereNotNull('opening_cash_p')->orderBy('id')->get() as $v) {
            $ids = array_merge([(int) $v->id], DB::table('pc_ventures')->where('parent_id', $v->id)->whereNull('opening_cash_p')->pluck('id')->map(fn ($x) => (int) $x)->all());      // a venture inside the pool spends the pool's cash
            $lines = self::liveCash(DB::table('pc_cash')->whereIn('venture_id', $ids)->where('kind', 'TRADE'))->orderBy('line_date')->orderBy('id')->get()->map(fn ($l) => ['d' => $l->line_date, 'a' => (int) $l->amount_p, 'f' => 0]);
            $fund = DB::table('pc_events')->where('venture_id', $v->id)->where('kind', 'IN')->where('ref', 'like', 'pool cash ran out%')->where('scenario_id', 0)->whereNull('reverses_id')
                ->whereNotIn('id', DB::table('pc_events')->whereNotNull('reverses_id')->pluck('reverses_id')->all() ?: [0])->get()->map(fn ($e) => ['d' => $e->event_date, 'a' => (int) $e->amount_p, 'f' => 1]);
            $all = $lines->concat($fund)->sortBy(fn ($x) => $x['d'] . ($x['f'] ? '0' : '1'))->values();      // a funding line on a day comes before that day's payments
            $bal = (int) $v->opening_cash_p; $low = [$bal, $v->start_date]; $months = []; $short = []; $sim = $bal;
            foreach ($all as $x) {
                $m = substr($x['d'], 0, 7); $months[$m] ??= ['month' => $m, 'in' => 0, 'out' => 0, 'funded' => 0, 'end' => 0];
                if ($x['f']) $months[$m]['funded'] += $x['a']; elseif ($x['a'] >= 0) $months[$m]['in'] += $x['a']; else $months[$m]['out'] -= $x['a'];
                $bal += $x['a']; $sim += $x['a']; $months[$m]['end'] = $bal;
                if ($bal < $low[0]) $low = [$bal, $x['d']];
                if ($sim < 0) { $short[] = ['date' => $x['d'], 'amount' => -$sim]; $sim = 0; }      // what the funder would have to put in on that day
            }
            ksort($months);
            $out[] = ['venture_id' => (int) $v->id, 'name' => $v->name, 'opening' => (int) $v->opening_cash_p, 'since' => $v->start_date, 'funder_party_id' => $v->funder_party_id ? (int) $v->funder_party_id : null,
                'funder' => $v->funder_party_id ? PartnerService::name((int) $v->funder_party_id) : null, 'months' => array_values($months), 'now' => $bal, 'lowest' => ['amount' => $low[0], 'date' => $low[1]],
                'funder_in' => $v->funder_party_id ? DB::table('pc_events')->where('venture_id', $v->id)->where('party_id', $v->funder_party_id)->where('kind', 'IN')->where('scenario_id', 0)->whereNull('reverses_id')
                    ->whereNotIn('id', DB::table('pc_events')->whereNotNull('reverses_id')->pluck('reverses_id')->all() ?: [0])->orderBy('event_date')->get()->map(fn ($e) => ['date' => $e->event_date, 'amount' => (int) $e->amount_p, 'ref' => $e->ref,
                        'at_start' => $e->event_date <= date('Y-m-d', strtotime($v->start_date . ' +1 day'))])->all() : [],      // owner 20-12: money held for the year before (put in on the first day) is his share of the opening, not money he paid in
                'inside' => DB::table('pc_ventures')->where('parent_id', $v->id)->orderBy('name')->get()->map(function ($c) { $run = 0; $peak = 0; $when = null;
                    foreach (self::liveCash(DB::table('pc_cash')->where('venture_id', $c->id))->orderBy('line_date')->orderBy('id')->get() as $l) { $run += (int) $l->amount_p; if ($run < $peak) { $peak = $run; $when = $l->line_date; } }
                    return ['id' => (int) $c->id, 'name' => $c->name, 'peak_used' => -$peak, 'on' => $when]; })->all(),
                'ran_out' => $short, 'lines' => self::liveCash(DB::table('pc_cash')->whereIn('venture_id', $ids))->orderByDesc('line_date')->orderByDesc('id')->limit(1500)->get()
                    ->map(fn ($l) => ['id' => (int) $l->id, 'venture_id' => (int) $l->venture_id, 'date' => $l->line_date, 'amount' => (int) $l->amount_p, 'kind' => $l->kind, 'source' => $l->source, 'ref' => $l->ref, 'note' => $l->note, 'paper' => $l->paper_id ? (int) $l->paper_id : null])];
        }
        return $out;
    }

    private static function pool(int $ent, int $id): object
    {
        return DB::table('pc_ventures')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Choose the pool.');
    }

    public static function addCash(object $u, int $ent, array $d): array
    {
        self::guard($u); $v = self::pool($ent, (int) ($d['venture_id'] ?? 0));
        if ($v->opening_cash_p === null && ! $v->parent_id) throw new \InvalidArgumentException('Type the pool\'s opening cash first (Ventures › Edit).');      // a venture inside a pool runs on the pool's money from 0
        $date = (string) ($d['date'] ?? ''); if (! strtotime($date)) throw new \InvalidArgumentException('Choose the date.');
        $amt = (int) round(((float) ($d['amount'] ?? 0)) * 100); if ($amt === 0) throw new \InvalidArgumentException('Type the amount (+ came in, − went out).');
        $src = isset(self::SOURCES[$d['source'] ?? '']) ? $d['source'] : 'MANUAL';
        if ($src === 'MANUAL' && trim((string) ($d['note'] ?? '')) === '') throw new \InvalidArgumentException('A figure typed by hand needs its reason.');
        $id = (int) DB::table('pc_cash')->insertGetId(['fk_id_ent' => $ent, 'venture_id' => $v->id, 'line_date' => date('Y-m-d', strtotime($date)), 'amount_p' => $amt, 'kind' => ($d['kind'] ?? 'TRADE') === 'PARTNER' ? 'PARTNER' : 'TRADE',
            'source' => $src, 'ref' => mb_substr((string) ($d['ref'] ?? ''), 0, 120), 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255), 'paper_id' => self::paper($ent, $d), 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        self::keepPaper($u, $ent, $d, 'Pool cash line');
        return ['id' => $id, 'message' => 'Cash line saved.' . (self::paper($ent, $d) ? ' Its paper is kept with it.' : '')];
    }

    public static function reverseCash(object $u, int $ent, int $id, string $why): array
    {
        self::guard($u); if (trim($why) === '') throw new \InvalidArgumentException('Why is it taken out?');
        $l = DB::table('pc_cash')->where('id', $id)->where('fk_id_ent', $ent)->whereNull('reverses_id')->first() ?? throw new \InvalidArgumentException('Not found.');
        if (DB::table('pc_cash')->where('reverses_id', $id)->exists()) return ['message' => 'Already taken out.'];
        DB::table('pc_cash')->insert(['fk_id_ent' => $ent, 'venture_id' => $l->venture_id, 'line_date' => $l->line_date, 'amount_p' => $l->amount_p, 'kind' => $l->kind, 'source' => $l->source, 'ref' => $l->ref, 'bank_txn_id' => null,
            'note' => 'Taken out: ' . mb_substr($why, 0, 200), 'reverses_id' => $id, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        return ['message' => 'Taken out – the cash is worked out again.'];
    }

    /** A bank line that was partner money (not trade): it is kept, but not counted as pool cash, so it is never counted twice. */
    public static function markCash(object $u, int $ent, int $id, string $kind): array
    {
        self::guard($u); $k = $kind === 'PARTNER' ? 'PARTNER' : 'TRADE';
        $n = DB::table('pc_cash')->where('id', $id)->where('fk_id_ent', $ent)->whereNull('reverses_id')->update(['kind' => $k, 'updated_at' => now()]);
        if ($n) Audit::log('pc_cash', $id, 'UPDATE', ['kind' => [null, $k]], 'partner money or trade', $ent);
        return ['message' => $k === 'PARTNER' ? 'Marked as partner money – add it as his money in, if it is.' : 'Counted as pool cash again.'];
    }

    /** The pool's bank lines (its bank accounts, from its opening date) as cash lines – each bank line once. */
    public static function pullBank(object $u, int $ent, int $ventureId): array
    {
        self::guard($u); $v = self::pool($ent, $ventureId);
        $banks = (json_decode((string) $v->scope_json, true)['banks'] ?? []) ?: throw new \InvalidArgumentException('Choose the pool\'s bank accounts first (Ventures › Edit).');
        if ($v->opening_cash_p === null) throw new \InvalidArgumentException('Type the pool\'s opening cash first.');
        $have = DB::table('pc_cash')->where('venture_id', $v->id)->whereNotNull('bank_txn_id')->pluck('bank_txn_id')->flip();
        $n = 0;
        foreach (DB::table('fin_bank_transactions')->whereIn('bank_account_id', $banks)->where('txn_date', '>', $v->start_date)->orderBy('txn_date')->orderBy('id')->get() as $b) {
            if (isset($have[$b->id])) continue;
            $amt = (int) round(((float) ($b->amount_gbp ?? $b->amount)) * 100); if ($amt === 0) continue;
            DB::table('pc_cash')->insert(['fk_id_ent' => $ent, 'venture_id' => $v->id, 'line_date' => $b->txn_date, 'amount_p' => $amt, 'kind' => 'TRADE', 'source' => 'BANK', 'ref' => mb_substr(trim(($b->counterparty ?? '') . ' ' . ($b->reference_no ?? '')), 0, 120),
                'bank_txn_id' => $b->id, 'note' => mb_substr((string) $b->description, 0, 255), 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]); $n++;
        }
        return ['message' => $n ? "$n bank line(s) brought in. Mark any partner money as such." : 'No new bank line.'];
    }

    /** Owner 20-12: when the pool's cash ran out, whoever paid put his money in from that date – one money-in line per day it ran out. */
    public static function makeFunding(object $u, int $ent, int $ventureId): array
    {
        self::guard($u); $v = self::pool($ent, $ventureId);
        if (! $v->funder_party_id) throw new \InvalidArgumentException('Choose who pays when the pool\'s cash runs out (Ventures › Edit).');
        $c = collect(self::cash($ent))->firstWhere('venture_id', $v->id) ?? throw new \InvalidArgumentException('No cash for this pool yet.');
        foreach ($c['ran_out'] as $s) self::addEvent($u, $ent, ['venture_id' => $v->id, 'party_id' => $v->funder_party_id, 'kind' => 'IN', 'date' => $s['date'], 'amount' => $s['amount'] / 100, 'source' => 'CALC',
            'ref' => 'pool cash ran out ' . $s['date'], 'note' => 'The pool\'s cash (with the sales money back in) ran out – paid by ' . PartnerService::name((int) $v->funder_party_id) . ' from this date']);
        return ['message' => count($c['ran_out']) ? count($c['ran_out']) . ' money-in line(s) made – his capital and share grow from those dates.' : 'The pool never ran out – nothing to make.'];
    }

    // ---------------- an owner's own stock sold in partnership accounts ----------------
    public static function owed(string $t, int $units, int $net, int $landed, ?float $sharePct): int
    {
        $cost = $units * $landed;
        return match ($t) { 'OWNER' => $net, 'SHARE' => $cost + (int) round(($net - $cost) * ((float) ($sharePct ?? 50)) / 100), default => $cost };
    }

    public static function ownerSales(int $ent): array
    {
        $prod = DB::table('pc_products')->where('fk_id_ent', $ent)->get()->keyBy('id'); $vn = DB::table('pc_ventures')->where('fk_id_ent', $ent)->pluck('name', 'id');
        return DB::table('pc_owner_sales')->where('fk_id_ent', $ent)->orderBy('month')->orderBy('product_id')->get()->map(function ($r) use ($prod, $vn) {
            $p = $prod[$r->product_id] ?? null;
            return ['id' => (int) $r->id, 'product_id' => (int) $r->product_id, 'product' => $p->name ?? '#' . $r->product_id, 'owner' => $p && $p->owner_party_id ? PartnerService::name((int) $p->owner_party_id) : null, 'venture' => $r->venture_id ? ($vn[$r->venture_id] ?? null) : null,
                'month' => $r->month, 'units' => (int) $r->units, 'sales' => (int) $r->sales_p, 'net' => (int) $r->net_p, 'landed_each' => (int) $r->landed_each_p, 'treatment' => $r->treatment, 'owner_share_pct' => $r->owner_share_pct !== null ? (float) $r->owner_share_pct : null,
                'owed' => (int) $r->owed_p, 'paper' => $r->paper_id ? (int) $r->paper_id : null, 'partnership_keeps' => (int) $r->net_p - (int) $r->owed_p, 'source' => $r->source, 'note' => $r->note];
        })->all();
    }

    /** From the sales of each venture's shops: every owner's product (by its words), month by month – units, sales, money after fees; owed by its treatment. Typed rows are kept. */
    public static function pullOwnerSales(object $u, int $ent): array
    {
        self::guard($u); $n = 0; $miss = [];
        $products = DB::table('pc_products')->where('fk_id_ent', $ent)->whereNotNull('owner_party_id')->get();
        foreach (DB::table('pc_ventures')->where('fk_id_ent', $ent)->get() as $v) {
            $shops = json_decode((string) $v->scope_json, true)['shops'] ?? []; if (! $shops) continue;
            foreach ($products as $p) {
                if ($p->landed_each_p === null) { $miss[$p->name] = 1; continue; }
                $words = array_filter(array_map('trim', explode('|', mb_strtolower($p->match_words)))); if (! $words) continue;
                $rows = DB::table('t_sales')->where('fk_id_ent', $ent)->whereIn('fk_id_branch', $shops)->whereNotIn('status', ['Cancelled'])
                    ->when($p->date_from, fn ($q) => $q->where('d_order', '>=', $p->date_from))->when($p->date_to, fn ($q) => $q->where('d_order', '<=', $p->date_to))
                    ->where(function ($q) use ($words) { foreach ($words as $w) $q->orWhereRaw('LOWER(sku) LIKE ?', ['%' . $w . '%'])->orWhereRaw('LOWER(product_info) LIKE ?', ['%' . $w . '%']); })
                    ->selectRaw("DATE_FORMAT(d_order,'%Y-%m') m, SUM(CASE WHEN status='Refunded' THEN 0 ELSE qty END) u, SUM(CASE WHEN status='Refunded' THEN 0 ELSE COALESCE(total_amount_gbp,total_amount) END) s, SUM(COALESCE(net_after_charges,0)) nt")->groupBy('m')->get();
                foreach ($rows as $r) {
                    $key = ['product_id' => $p->id, 'venture_id' => $v->id, 'month' => $r->m];
                    if (DB::table('pc_owner_sales')->where($key)->where('source', 'MANUAL')->exists()) continue;      // a typed month is kept as typed
                    $units = (int) $r->u; $net = (int) round((float) $r->nt * 100);
                    DB::table('pc_owner_sales')->updateOrInsert($key, ['fk_id_ent' => $ent, 'units' => $units, 'sales_p' => (int) round((float) $r->s * 100), 'net_p' => $net, 'landed_each_p' => (int) $p->landed_each_p, 'treatment' => $p->treatment,
                        'owner_share_pct' => $p->owner_share_pct, 'owed_p' => self::owed($p->treatment, $units, $net, (int) $p->landed_each_p, $p->owner_share_pct !== null ? (float) $p->owner_share_pct : null), 'source' => 'REPORT',
                        'note' => 'From the sales of ' . $v->name . '\'s shops', 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]); $n++;
                }
            }
        }
        return ['message' => ($n ? "$n month(s) of the owners' products worked out." : 'No sale of an owner\'s product found.') . ($miss ? ' Type the landed cost of: ' . implode(', ', array_keys($miss)) . '.' : '')];
    }

    /** A month typed by hand (e.g. from the Partner Audit) – the owed amount is worked out by the treatment. */
    public static function saveOwnerSale(object $u, int $ent, array $d): array
    {
        self::guard($u);
        $p = DB::table('pc_products')->where('id', (int) ($d['product_id'] ?? 0))->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Choose the product.');
        if (! $p->owner_party_id) throw new \InvalidArgumentException('This product is the partnership\'s – choose its owner first.');
        $m = (string) ($d['month'] ?? ''); if (! preg_match('/^\d{4}-\d{2}$/', $m)) throw new \InvalidArgumentException('Choose the month.');
        $t = isset(self::TREATMENTS[$d['treatment'] ?? '']) ? $d['treatment'] : $p->treatment;
        $units = (int) ($d['units'] ?? 0); $net = (int) round((float) ($d['net'] ?? 0) * 100); $landed = (int) round((float) ($d['landed_each'] ?? (($p->landed_each_p ?? 0) / 100)) * 100);
        if ($units <= 0 || $landed <= 0) throw new \InvalidArgumentException('Type the units sold and the landed cost of one.');
        $src = isset(self::SOURCES[$d['source'] ?? '']) ? $d['source'] : 'MANUAL'; if ($src === 'MANUAL' && trim((string) ($d['note'] ?? '')) === '') throw new \InvalidArgumentException('A figure typed by hand needs its reason.');
        $share = isset($d['owner_share_pct']) && $d['owner_share_pct'] !== '' ? (float) $d['owner_share_pct'] : ($p->owner_share_pct !== null ? (float) $p->owner_share_pct : null);
        DB::table('pc_owner_sales')->updateOrInsert(['product_id' => $p->id, 'venture_id' => ! empty($d['venture_id']) ? (int) $d['venture_id'] : null, 'month' => $m],
            ['fk_id_ent' => $ent, 'units' => $units, 'sales_p' => (int) round((float) ($d['sales'] ?? 0) * 100), 'net_p' => $net, 'landed_each_p' => $landed, 'treatment' => $t, 'owner_share_pct' => $share,
                'owed_p' => self::owed($t, $units, $net, $landed, $share), 'source' => $src === 'REPORT' ? 'REPORT' : 'MANUAL', 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255), 'paper_id' => self::paper($ent, $d), 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        self::keepPaper($u, $ent, $d, 'Owner product sale');
        return ['message' => 'Saved – owed to the owner: £' . number_format(self::owed($t, $units, $net, $landed, $share) / 100, 2) . '.'];
    }

    /** Switch the treatment of a product: every month of it is worked out again (the history keeps the switch). */
    public static function switchTreatment(object $u, int $ent, int $productId, string $t, ?float $share): array
    {
        self::guard($u); if (! isset(self::TREATMENTS[$t])) throw new \InvalidArgumentException('Choose COST, SHARE or OWNER.');
        $p = DB::table('pc_products')->where('id', $productId)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.');
        DB::table('pc_products')->where('id', $p->id)->update(['treatment' => $t, 'owner_share_pct' => $share ?? $p->owner_share_pct, 'updated_at' => now()]);
        foreach (DB::table('pc_owner_sales')->where('product_id', $p->id)->get() as $r)
            DB::table('pc_owner_sales')->where('id', $r->id)->update(['treatment' => $t, 'owner_share_pct' => $share ?? $r->owner_share_pct, 'owed_p' => self::owed($t, (int) $r->units, (int) $r->net_p, (int) $r->landed_each_p, $share ?? ($r->owner_share_pct !== null ? (float) $r->owner_share_pct : null)), 'updated_at' => now()]);
        Audit::log('pc_products', $p->id, 'UPDATE', ['treatment' => [$p->treatment, $t]], 'owner stock treatment switched', $ent);
        return ['message' => $p->name . ': now ' . $t . ' – every month worked out again.'];
    }

    // ---------------- papers: the document desk fills a line (owner 20-12 01:44) ----------------
    private static function paper(int $ent, array $d): ?int
    {
        $id = (int) ($d['paper_id'] ?? 0); return $id && DB::table('mo_intake')->where('id', $id)->where('fk_id_ent', $ent)->exists() ? $id : null;
    }

    /** The paper is kept in Documents (searchable), marked done – the line shows it. */
    private static function keepPaper(object $u, int $ent, array $d, string $what): void
    {
        if (! ($id = self::paper($ent, $d))) return;
        try { if (DB::table('mo_intake')->where('id', $id)->value('status') !== 'DONE') Intake::decide($ent, $id, ['action' => 'keep', 'category' => 'Partner capital – ' . $what], $u); } catch (\Throwable $e) { }
    }

    /**
     * What a paper on the desk can be in Partner capital – each with its boxes already filled (the person checks and saves):
     * a pool cash line (payout / bank line in, invoice / receipt out), a partner's money in (his name on the paper), a month's profit (a report), an owner product's sale (its words).
     */
    public static function paperTargets(int $ent, object $r, string $kind, array $f): array
    {
        $vs = DB::table('pc_ventures')->where('fk_id_ent', $ent)->orderBy('parent_id')->orderBy('id')->get(); if ($vs->isEmpty()) return [];
        $v = fn ($k) => $f[$k]['value'] ?? null; $text = mb_strtolower((string) $r->text . ' ' . $r->name . ' ' . $kind);
        $amt = DocDesk::num((string) $v('total')) ?? (str_contains((string) $r->facts_json, '"paper":{') ? null : (Intake::money((string) $r->text)['amount'] ?? null)); $date = DocDesk::date((string) $v('date')) ?: (Intake::money((string) $r->text)['date'] ?: date('Y-m-d'));
        if (! in_array(mb_strtoupper((string) $v('currency')), ['', 'GBP'], true)) $amt = null;      /* the pool is in pounds: an amount in dollars or yuan is never offered as pounds (24-12) */
        $isIn = (bool) preg_match('/payout|settlement|remittance|disbursement|transfer(red)? to you|deposit(ed)?|statement|credit/u', $text);
        $isOut = (bool) preg_match('/invoice|receipt|proforma|\bpi\b|bill|purchase|freight|order confirmation/u', $text);
        $ref = 'paper #' . $r->id . ($v('invoice_no') ? ' · ' . $v('invoice_no') : ''); $note = trim((string) ($v('seller') ?: $r->name));
        $t = []; $pool = $vs->first(fn ($x) => $x->opening_cash_p !== null);
        if ($pool && $amt) $t[] = ['action' => 'pc', 'do' => 'cash', 'title' => 'Partner capital: pool cash ' . ($isOut && ! $isIn ? 'out' : 'in') . ' £' . number_format(abs($amt), 2) . ' on ' . $date . ' (' . $pool->name . ')',
            'why' => $isIn ? 'a payout / bank paper – money came into the pool' : ($isOut ? 'an invoice / receipt – the pool paid it' : 'it has an amount and a date'), 'score' => ($isIn || $isOut) ? 74 : 50,
            'preset' => ['venture_id' => (int) $pool->id, 'date' => $date, 'amount' => ($isOut && ! $isIn ? -1 : 1) * abs($amt), 'source' => $isIn && str_contains($text, 'bank') ? 'BANK' : ($isOut ? 'INVOICE' : 'REPORT'), 'ref' => $ref, 'note' => $note]];
        $parties = DB::table('pc_members')->whereIn('venture_id', $vs->pluck('id'))->pluck('party_id')->merge(DB::table('pc_events')->where('fk_id_ent', $ent)->whereNotNull('party_id')->pluck('party_id'))->unique();
        foreach ($parties as $pid) {
            $nm = PartnerService::name((int) $pid); $first = mb_strtolower(trim(explode(' ', $nm)[0] ?? ''));
            if (mb_strlen($first) < 3 || ! preg_match('/\b' . preg_quote($first, '/') . '\b/u', $text) || ! $amt) continue;
            $t[] = ['action' => 'pc', 'do' => 'event', 'title' => "Partner capital: money put in by $nm £" . number_format(abs($amt), 2) . " on $date", 'why' => "his name ($nm) is on the paper", 'score' => 72,
                'preset' => ['venture_id' => (int) ($pool->id ?? $vs->first()->id), 'kind' => 'IN', 'party_id' => (int) $pid, 'date' => $date, 'amount' => abs($amt), 'source' => str_contains($text, 'bank') ? 'BANK' : 'INVOICE', 'ref' => $ref, 'note' => 'From the paper: ' . $note]];
        }
        if ($amt && preg_match('/profit|p\s*&\s*l|net income|monthly report|summary report/u', $text))
            $t[] = ['action' => 'pc', 'do' => 'event', 'title' => 'Partner capital: profit of ' . substr($date, 0, 7) . ' £' . number_format($amt, 2), 'why' => 'a profit / summary report', 'score' => 66,
                'preset' => ['venture_id' => (int) $vs->first()->id, 'kind' => 'PROFIT', 'date' => $date, 'amount' => $amt, 'source' => 'REPORT', 'ref' => $ref, 'note' => $note]];
        foreach (DB::table('pc_products')->where('fk_id_ent', $ent)->whereNotNull('owner_party_id')->get() as $p) {
            $hit = collect(explode('|', mb_strtolower($p->match_words)))->map(fn ($w) => trim($w))->filter()->first(fn ($w) => str_contains($text, $w)); if (! $hit) continue;
            $units = preg_match('/(\d{1,6})\s*(?:x|pcs|units|qty|sold)/u', $text, $m) ? (int) $m[1] : null;
            $t[] = ['action' => 'pc', 'do' => 'owner', 'title' => 'Partner capital: ' . $p->name . ' sold in a partnership account (' . substr($date, 0, 7) . ')', 'why' => "the paper names it (\"$hit\")", 'score' => 68,
                'preset' => ['product_id' => (int) $p->id, 'month' => substr($date, 0, 7), 'units' => $units, 'net' => $amt, 'source' => 'REPORT', 'note' => 'From ' . $ref]];
        }
        return $t;
    }

    /** Everyone who can be a partner – the partners first (in a venture, with capital or an investor agreement), then the others; by name. */
    private static function people(int $ent, array $inUse): array
    {
        $known = collect($inUse)->merge(Schema::hasTable('fin_investor_agreements') ? DB::table('fin_investor_agreements')->where('company_id', $ent)->pluck('investor_id') : [])->map(fn ($x) => (int) $x)->unique()->flip();
        return DB::table('t_account')->where('fk_id_ent', $ent)->where('f_active', 1)->orderBy('first_name')->orderBy('sur_name')->limit(2000)->get(['id'])
            ->map(fn ($a) => ['id' => (int) $a->id, 'name' => PartnerService::name((int) $a->id), 'is_partner' => isset($known[(int) $a->id])])
            ->sortBy(fn ($p) => ($p['is_partner'] ? '0' : '1') . mb_strtolower($p['name']))->values()->all();
    }

    /** A partner who is not in the tool yet (e.g. one who left): made here as a person, then in every list. */
    public static function newParty(object $u, int $ent, array $d): array
    {
        self::guard($u);
        $full = trim(preg_replace('/\s+/u', ' ', (string) ($d['name'] ?? ''))); if (mb_strlen($full) < 2) throw new \InvalidArgumentException('Type his name.');
        [$first, $sur] = array_pad(explode(' ', $full, 2), 2, '');
        if ($dup = DB::table('t_account')->where('fk_id_ent', $ent)->whereRaw("LOWER(TRIM(CONCAT_WS(' ', first_name, NULLIF(sur_name,'')))) = ?", [mb_strtolower($full)])->value('id')) return ['id' => (int) $dup, 'message' => 'Already here – chosen.'];
        $id = (int) DB::table('t_account')->insertGetId(RecordService::fillNotNull('t_account', ['fk_id_ent' => $ent, 'first_name' => mb_substr($first, 0, 60), 'sur_name' => mb_substr($sur, 0, 60), 'f_active' => 1]));
        Audit::log('t_account', $id, 'INSERT', ['person' => [null, $full]], 'partner made on Partner capital', $ent);
        return ['id' => $id, 'name' => PartnerService::name($id), 'message' => "$full made – he is in every list now."];
    }

    // ---------------- VAT per quarter and platform, and each venture's share (owner 20-12) ----------------
    /**
     * Every VAT period (the company's stagger): per marketplace its sales and the output VAT of its settlement TAX lines; the input VAT (bank lines) of the
     * company; the net – and each venture's share of the net by the sales of its shops (as Partner Audit takes Vartleaves' "VAT share").
     */
    public static function vat(int $ent, int $n = 6): array
    {
        $vatShops = VatCompany::shops($ent);      // owner 24-12: only the shops of the VAT registered company; null = nothing marked
        $shops = DB::table('t_branches')->where('fk_id_ent', $ent)->get(['id', 'fk_id_marketplace'])->keyBy('id');
        $mpName = DB::table('cat_marketplaces')->pluck('marketplace_short', 'id');
        $ventures = DB::table('pc_ventures')->where('fk_id_ent', $ent)->get()->map(fn ($v) => ['id' => (int) $v->id, 'name' => $v->name, 'shops' => array_map('intval', json_decode((string) $v->scope_json, true)['shops'] ?? [])])->filter(fn ($v) => $v['shops'])->values();
        $out = [];
        foreach (VatCard::periods($ent, null, $n) as $per) { $from = $per['from']; $to = $per['to'];
            $card = VatCard::card($ent, $from, $to);
            $sales = DB::table('t_sales')->where('fk_id_ent', $ent)->whereBetween('d_order', [$from, $to])->whereNotIn('status', ['Cancelled', 'Refunded'])->when($vatShops !== null, fn ($q) => $q->whereIn('fk_id_branch', $vatShops ?: [0]))
                ->selectRaw('fk_id_branch b, SUM(COALESCE(total_amount_gbp, total_amount)) s')->groupBy('b')->pluck('s', 'b')->map(fn ($x) => (float) $x);
            $tax = [];
            foreach (DB::table('fin_settlement_lines')->where('company_id', $ent)->where('bucket', 'TAX')->when($vatShops !== null, fn ($q) => $q->whereIn('branch_id', $vatShops ?: [0]))->whereBetween('posted_date', [$from, $to])->get(['branch_id', 'amount', 'currency', 'posted_date']) as $l) {
                try { $tax[(int) $l->branch_id] = ($tax[(int) $l->branch_id] ?? 0) + Fx::toBase((float) $l->amount, $l->currency ?: Fx::base($ent), (string) $l->posted_date, $ent); } catch (\Throwable $e) { }
            }
            $byMp = [];
            foreach (array_unique(array_merge(array_keys($sales->all()), array_keys($tax))) as $b) {
                $mp = (int) ($shops[$b]->fk_id_marketplace ?? 0); $k = $mpName[$mp] ?? ($mp ? '#' . $mp : 'No shop');
                $byMp[$k] ??= ['platform' => $k, 'sales' => 0.0, 'output_vat' => 0.0]; $byMp[$k]['sales'] += $sales[$b] ?? 0; $byMp[$k]['output_vat'] += $tax[$b] ?? 0;
            }
            $total = array_sum($sales->all());
            $vs = $ventures->map(function ($v) use ($sales, $total, $card) { $s = array_sum(array_intersect_key($sales->all(), array_flip($v['shops']))); $sh = $total > 0 ? $s / $total : 0;
                return ['venture_id' => $v['id'], 'name' => $v['name'], 'sales' => round($s, 2), 'share_pct' => round(100 * $sh, 1), 'vat_share' => round($card['net'] * $sh, 2)]; })->values()->all();
            $out[] = ['from' => $from, 'to' => $to, 'platforms' => array_values(array_map(fn ($r) => ['platform' => $r['platform'], 'sales' => round($r['sales'], 2), 'output_vat' => round($r['output_vat'], 2)], $byMp)),
                'output_vat' => $card['output_vat'], 'input_vat' => $card['input_vat'], 'net' => $card['net'], 'obligation' => $card['obligation'], 'all_locked' => $card['all_locked'], 'ventures' => $vs];
        }
        return ['periods' => $out, 'plan' => VatCard::plan($ent)];
    }

    /** Take every What-if line out (reversal lines – the history keeps them); Actual is untouched. */
    public static function clearWhatIf(object $u, int $ent, int $scen = 1): array
    {
        self::guard($u); if ($scen < 1) throw new \InvalidArgumentException('Only a What-if is cleared.');
        $n = 0; foreach (DB::table('pc_events')->where('fk_id_ent', $ent)->where('scenario_id', $scen)->whereNull('reverses_id')->whereNotIn('id', DB::table('pc_events')->whereNotNull('reverses_id')->pluck('reverses_id')->all() ?: [0])->pluck('id') as $id) { self::reverse($u, $ent, (int) $id, 'What-if cleared'); $n++; }
        return ['message' => $n ? "$n What-if line(s) taken out – Actual is as it was." : 'The What-if was empty.'];
    }

    // ---------------- shared costs split between ventures (owner 20-12) ----------------
    public const BASES = ['SALES' => 'By the sales of each venture\'s shops in that month', 'UNITS' => 'By the units each venture\'s shops sold in that month', 'EQUAL' => 'Equally', 'FIXED' => 'By the % you type'];

    /** How a shared cost (one bill for many ventures – software, rent, a VA, an accountant) falls on each venture; [preview, parts]. */
    public static function splitPreview(int $ent, array $d): array
    {
        $amt = (int) round(((float) ($d['amount'] ?? 0)) * 100); if ($amt <= 0) throw new \InvalidArgumentException('Type the cost (more than 0).');
        $ids = array_values(array_unique(array_map('intval', (array) ($d['ventures'] ?? [])))); if (count($ids) < 2) throw new \InvalidArgumentException('Choose at least two ventures to share it.');
        $vs = DB::table('pc_ventures')->where('fk_id_ent', $ent)->whereIn('id', $ids)->get()->keyBy('id'); if ($vs->count() !== count($ids)) throw new \InvalidArgumentException('Choose the ventures again.');
        $basis = isset(self::BASES[$d['basis'] ?? '']) ? $d['basis'] : 'SALES';
        $m = preg_match('/^\d{4}-\d{2}/', (string) ($d['month'] ?? '')) ? substr((string) $d['month'], 0, 7) : date('Y-m'); $from = $m . '-01'; $to = date('Y-m-t', strtotime($from));
        $w = [];
        foreach ($ids as $v) {
            $shops = json_decode((string) $vs[$v]->scope_json, true)['shops'] ?? [];
            $q = fn () => DB::table('t_sales')->where('fk_id_ent', $ent)->whereIn('fk_id_branch', $shops ?: [0])->whereBetween('d_order', [$from, $to])->whereNotIn('status', ['Cancelled', 'Refunded']);
            $w[$v] = match ($basis) { 'SALES' => (float) $q()->sum(DB::raw('COALESCE(total_amount_gbp, total_amount)')), 'UNITS' => (float) $q()->sum('qty'), 'FIXED' => (float) (($d['pcts'] ?? [])[$v] ?? 0), default => 1.0 };
        }
        if ($basis === 'FIXED' && abs(array_sum($w) - 100) > 0.01) throw new \InvalidArgumentException('The % should add up to 100 (now ' . round(array_sum($w), 2) . ').');
        if (array_sum($w) <= 0) throw new \InvalidArgumentException($basis === 'SALES' ? 'No sales of these ventures\' shops in ' . $m . ' – choose Equally or type the %.' : ($basis === 'UNITS' ? 'No units sold in ' . $m . ' – choose another way.' : 'Nothing to split by.'));
        $parts = self::split($amt, $w); $sum = array_sum($w);
        return ['month' => $m, 'basis' => $basis, 'amount' => $amt, 'proof' => array_sum($parts) === $amt,
            'parts' => array_map(fn ($v) => ['venture_id' => $v, 'name' => $vs[$v]->name, 'weight' => round($w[$v], 2), 'pct' => round(100 * $w[$v] / $sum, 2), 'amount' => $parts[$v]], $ids)];
    }

    /** Book it: a minus profit line on each venture for its part (source CALC, one shared reference); the parts add to the penny. */
    public static function splitCost(object $u, int $ent, array $d): array
    {
        self::guard($u); $p = self::splitPreview($ent, $d);
        $what = trim((string) ($d['note'] ?? '')); if ($what === '') throw new \InvalidArgumentException('What is the cost? (e.g. Software – Seller Board, December)');
        $ref = 'shared cost ' . substr(bin2hex(random_bytes(4)), 0, 8);
        foreach ($p['parts'] as $x) if ($x['amount'] !== 0) self::addEvent($u, $ent, ['venture_id' => $x['venture_id'], 'kind' => 'PROFIT', 'date' => $p['month'] . '-01', 'amount' => -$x['amount'] / 100, 'source' => 'CALC', 'ref' => $ref, 'paper_id' => $d['paper_id'] ?? null, 'scenario' => (int) ($d['scenario'] ?? 0),
            'note' => mb_substr($what . ' – ' . $x['pct'] . '% (' . strtolower(self::BASES[$p['basis']]) . ')', 0, 250)]);
        return ['message' => 'Shared cost booked on ' . count($p['parts']) . ' ventures – the parts add up to ' . number_format($p['amount'] / 100, 2) . '.', 'ref' => $ref] + $p;
    }
}
