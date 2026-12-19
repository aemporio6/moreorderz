<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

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
    public const TREATMENTS = ['SHARE' => 'With profit – the partnership sells it; the owner gets landed cost; profit shared', 'COST' => 'Landed cost only – the partnership pays the owner landed cost, keeps the rest', 'OWNER' => 'The owner\'s sale – the account keeps its costs, the rest is owed to the owner'];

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
        $cap = []; $acc = []; $last = null; $rows = []; $warn = []; $tot = ['in' => 0, 'out' => 0, 'profit' => 0, 'open' => 0];
        $row = function ($v, $p, $m) use (&$rows, &$cap) { $rows[$v][$p][$m] ??= ['opening' => $cap[$v][$p] ?? 0, 'in' => 0, 'out' => 0, 'join' => 0, 'profit' => 0, 'closing' => 0, 'pct' => null]; };
        $advance = function (string $to) use (&$cap, &$acc, &$last) { if ($last !== null && $to > $last) { $d = self::days($last, $to); foreach ($cap as $v => $ps) foreach ($ps as $p => $c) $acc[$v][$p] = ($acc[$v][$p] ?? 0) + max(0, $c) * $d; } $last = $to; };
        $monthOf = fn (string $d) => substr($d, 0, 7);
        $curMonth = null;
        foreach ($ev as $e) {
            $m = $monthOf($e->event_date);
            if ($curMonth !== null && $m !== $curMonth) { $advance(date('Y-m-01', strtotime($m . '-01'))); $acc = []; }      // a new month: capital-days start again
            if ($curMonth === null || $m !== $curMonth) { $curMonth = $m; if ($last === null || $last < $m . '-01') $last = $m . '-01'; }
            $v = (int) $e->venture_id; $p = $e->party_id ? (int) $e->party_id : null;
            if ($e->kind !== 'PROFIT') $advance($e->event_date);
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
                    if (($vs[$v]->method ?? 'CAPITAL') === 'FIXED') {
                        foreach ($members[$v] ?? [] as $mb) if ($mb->date_from <= $e->event_date && (! $mb->date_to || $mb->date_to >= $e->event_date)) $weights[(int) $mb->party_id] = (float) $mb->fixed_pct;
                    } else {
                        $tmp = $acc[$v] ?? []; if ($last !== null && $end > $last) foreach ($cap[$v] ?? [] as $pp => $c) $tmp[$pp] = ($tmp[$pp] ?? 0) + max(0, $c) * self::days($last, $end);
                        $weights = array_filter($tmp, fn ($w) => $w > 0);
                        if (! $weights) foreach ($members[$v] ?? [] as $mb) if ($mb->date_from <= $e->event_date && (! $mb->date_to || $mb->date_to >= $e->event_date)) $weights[(int) $mb->party_id] = (float) ($mb->fixed_pct ?: 1);
                    }
                    if (! $weights) { $warn[] = 'Profit of ' . $m . ' in ' . ($vs[$v]->name ?? $v) . ' has nobody to go to – add its partners.'; break; }
                    $sumW = array_sum($weights);
                    foreach (self::split((int) $e->amount_p, $weights) as $pp => $part) {
                        $row($v, $pp, $m); $rows[$v][$pp][$m]['profit'] += $part; $rows[$v][$pp][$m]['pct'] = round(100 * $weights[$pp] / $sumW, 4);
                        $cap[$v][$pp] = ($cap[$v][$pp] ?? 0) + $part;
                    }
                    $tot['profit'] += (int) $e->amount_p; break;
            }
            foreach ($cap as $vv => $ps) foreach ($ps as $pp => $c) if (isset($rows[$vv][$pp][$m])) $rows[$vv][$pp][$m]['closing'] = $c;
        }
        // closing for every row, and months without events carried (so a statement has no holes)
        foreach ($rows as $v => &$ps) foreach ($ps as $p => &$ms) { ksort($ms); $run = null; foreach ($ms as $m => &$r) { if ($run !== null) $r['opening'] = $run; $r['closing'] = $r['opening'] + $r['in'] - $r['out'] + $r['join'] + $r['profit']; $run = $r['closing']; } unset($r); } unset($ps, $ms);
        $capital = 0; foreach ($cap as $ps) $capital += array_sum($ps);
        $proofs = [['Partners\' capital = opening + money in − money out + profit (joins only move it)', $capital, $tot['open'] + $tot['in'] - $tot['out'] + $tot['profit']]];
        return ['rows' => $rows, 'capital' => $cap, 'total' => $capital, 'totals' => $tot, 'proofs' => array_map(fn ($x) => ['check' => $x[0], 'a' => $x[1], 'b' => $x[2], 'ok' => $x[1] === $x[2]], $proofs), 'warnings' => $warn];
    }

    // ---------------- reading for the screen ----------------
    public static function page(object $u, int $ent, array $f): array
    {
        $scen = (int) ($f['scenario'] ?? 0); $c = self::compute($ent, $scen, $f['until'] ?? null);
        $vs = DB::table('pc_ventures')->where('fk_id_ent', $ent)->orderBy('parent_id')->orderBy('name')->get();
        $parties = collect($c['capital'])->flatMap(fn ($ps) => array_keys($ps))->merge(DB::table('pc_members')->whereIn('venture_id', $vs->pluck('id')->all() ?: [0])->pluck('party_id'))->unique()->filter()->values();
        $only = PartnerService::partnerOfUser((int) $u->id);      // a partner sees only himself
        $name = fn ($id) => PartnerService::name((int) $id);
        $ventures = $vs->map(function ($v) use ($c, $name, $only) {
            $caps = $c['capital'][$v->id] ?? []; $tot = array_sum($caps);
            $mem = DB::table('pc_members')->where('venture_id', $v->id)->get();
            return ['id' => (int) $v->id, 'name' => $v->name, 'parent_id' => $v->parent_id ? (int) $v->parent_id : null, 'method' => $v->method, 'color' => $v->color, 'scope' => json_decode((string) $v->scope_json, true) ?: [], 'start' => $v->start_date, 'note' => $v->note,
                'capital' => $tot, 'profit' => array_sum(array_map(fn ($ms) => array_sum(array_column($ms, 'profit')), $c['rows'][$v->id] ?? [])),
                'partners' => collect($caps)->filter(fn ($x, $p) => ! $only || $p === $only)->map(fn ($x, $p) => ['id' => $p, 'name' => $name($p), 'capital' => $x, 'pct' => $tot ? round(100 * $x / $tot, 2) : 0])->values(),
                'members' => $mem->filter(fn ($m) => ! $only || (int) $m->party_id === $only)->map(fn ($m) => ['id' => (int) $m->id, 'party_id' => (int) $m->party_id, 'name' => $name($m->party_id), 'fixed_pct' => $m->fixed_pct !== null ? (float) $m->fixed_pct : null, 'from' => $m->date_from, 'to' => $m->date_to])->values()];
        });
        $statement = [];
        foreach ($c['rows'] as $v => $ps) foreach ($ps as $p => $ms) { if ($only && $p !== $only) continue; foreach ($ms as $m => $r) $statement[] = ['venture_id' => $v, 'party_id' => $p, 'name' => $name($p), 'month' => $m] + $r; }
        $events = DB::table('pc_events')->where('fk_id_ent', $ent)->whereIn('scenario_id', [0, $scen])->when($only, fn ($q) => $q->where(fn ($w) => $w->where('party_id', $only)->orWhereNull('party_id')))->orderByDesc('event_date')->orderByDesc('id')->limit(2000)->get()
            ->map(fn ($e) => ['id' => (int) $e->id, 'venture_id' => (int) $e->venture_id, 'party_id' => $e->party_id ? (int) $e->party_id : null, 'name' => $e->party_id ? $name($e->party_id) : null, 'date' => $e->event_date, 'kind' => $e->kind, 'amount' => (int) $e->amount_p, 'pct' => $e->pct !== null ? (float) $e->pct : null, 'source' => $e->source, 'ref' => $e->ref, 'note' => $e->note, 'scenario' => (int) $e->scenario_id, 'reversed' => DB::table('pc_events')->where('reverses_id', $e->id)->exists(), 'is_reversal' => (bool) $e->reverses_id]);
        $snap = DB::table('pc_snapshots')->where('fk_id_ent', $ent)->orderByDesc('id')->first();
        return ['ventures' => $ventures, 'statement' => $statement, 'events' => $events, 'total' => $c['total'], 'totals' => $c['totals'], 'proofs' => $c['proofs'], 'warnings' => $c['warnings'], 'scenario' => $scen,
            'partners' => $only ? [['id' => $only, 'name' => $name($only)]] : DB::table('t_account')->where('fk_id_ent', $ent)->where('f_active', 1)->orderBy('first_name')->limit(1000)->get(['id'])->map(fn ($a) => ['id' => (int) $a->id, 'name' => $name($a->id)])->values(),
            'with_capital' => $parties->map(fn ($p) => ['id' => (int) $p, 'name' => $name($p)])->values(),
            'products' => DB::table('pc_products')->where('fk_id_ent', $ent)->orderBy('owner_party_id')->orderBy('name')->get()->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'words' => $r->match_words, 'owner_party_id' => $r->owner_party_id ? (int) $r->owner_party_id : null, 'owner' => $r->owner_party_id ? $name($r->owner_party_id) : 'The partnership', 'treatment' => $r->treatment, 'from' => $r->date_from, 'to' => $r->date_to, 'note' => $r->note]),
            'shops' => DB::table('t_branches')->where('fk_id_ent', $ent)->orderBy('shop_no')->get(['id', 'shop_no', 'shop_name', 'fk_id_marketplace'])->map(fn ($b) => ['id' => (int) $b->id, 'name' => trim($b->shop_no . ' ' . $b->shop_name), 'mp' => (int) $b->fk_id_marketplace]),
            'kinds' => self::KINDS, 'sources' => self::SOURCES, 'treatments' => self::TREATMENTS, 'snapshot' => $snap ? ['id' => (int) $snap->id, 'title' => $snap->title, 'taken_at' => $snap->taken_at, 'source' => $snap->source, 'data' => json_decode($snap->data_json, true)] : null,
            'can_edit' => ! $only && (SecretLock::realOwner($u) || Perm::has($u, 'admin.permissions') || ($u->role_code ?? '') === 'FINANCE')];
    }

    // ---------------- changes (owner / finance) ----------------
    private static function guard(object $u): void
    {
        if (PartnerService::partnerOfUser((int) $u->id) || ! (SecretLock::realOwner($u) || Perm::has($u, 'admin.permissions') || ($u->role_code ?? '') === 'FINANCE')) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner or Finance changes partner capital.');
    }

    public static function saveVenture(object $u, int $ent, array $d, ?int $id = null): array
    {
        self::guard($u);
        $name = trim((string) ($d['name'] ?? '')); if ($name === '') throw new \InvalidArgumentException('Name the venture (e.g. TikTok).');
        $parent = ! empty($d['parent_id']) ? (int) $d['parent_id'] : null;
        if ($parent && ($parent === $id || ! DB::table('pc_ventures')->where('id', $parent)->where('fk_id_ent', $ent)->exists())) throw new \InvalidArgumentException('Choose its pool.');
        $row = ['fk_id_ent' => $ent, 'name' => mb_substr($name, 0, 80), 'parent_id' => $parent, 'method' => ($d['method'] ?? 'CAPITAL') === 'FIXED' ? 'FIXED' : 'CAPITAL', 'color' => preg_match('/^#[0-9a-f]{6}$/i', (string) ($d['color'] ?? '')) ? $d['color'] : null,
            'scope_json' => json_encode(['shops' => array_values(array_map('intval', (array) ($d['shops'] ?? []))), 'products' => array_values(array_map('intval', (array) ($d['products'] ?? [])))]),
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
        $id = (int) DB::table('pc_events')->insertGetId(['fk_id_ent' => $ent, 'venture_id' => $v, 'party_id' => $party, 'event_date' => $date, 'kind' => $kind, 'amount_p' => $amount, 'pct' => $d['pct'] ?? null, 'source' => $src,
            'ref' => mb_substr((string) ($d['ref'] ?? ''), 0, 120), 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255), 'scenario_id' => (int) ($d['scenario'] ?? 0), 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        return ['id' => $id, 'message' => self::KINDS[$kind] . ' saved.'];
    }

    /** A wrong fact is never changed or deleted – a reversal line takes it out (both stay in the history). */
    public static function reverse(object $u, int $ent, int $id, string $why): array
    {
        self::guard($u); if (trim($why) === '') throw new \InvalidArgumentException('Why is it taken out?');
        $e = DB::table('pc_events')->where('id', $id)->where('fk_id_ent', $ent)->whereNull('reverses_id')->first() ?? throw new \InvalidArgumentException('Not found.');
        if (DB::table('pc_events')->where('reverses_id', $id)->exists()) return ['message' => 'Already taken out.'];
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
}
