<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 8.1f (owner 04-12-2026 12:53): a person's code when the person leaves / another person takes his place.
 * The rule big companies keep: a code (person 116, his companies 116-C1, his banks 116-HSBC1) is NEVER deleted and NEVER given to another person
 * – the past (sales, statements, journals, closed months, lots already sold) keeps its meaning. A person who leaves is switched off and keeps his
 * code on every old record. When another person takes his place: ONE hand over, from a date – everything still RUNNING moves to the new person:
 *   partner agreements (the old one ends the day before, the same terms start for the new one), stock lots still on the shelf, product investor
 *   links, shops he owns or works on, companies where he is a director, bank-account attachments, open buying cycles and research he owns, his open
 *   tasks (when the new person has a login). A preview shows every group before; each moved row is written down, so Undo puts every row back.
 * The old code then shows "left – taken over by 117 from <date>", and the old code finds the new person (search, person tree).
 * Merging two records of the SAME person is Setup › Merge duplicates (Merges) – a hand over is between two different persons.
 */
class Handover
{
    /** group → label */
    public const GROUPS = ['agreements' => 'Partner agreements still running', 'lots' => 'Stock lots still on hand he owns', 'products' => 'Products he invests in',
        'shops' => 'Shops he owns', 'shop_work' => 'Shops he works on (access)', 'companies' => 'Companies where he is a director', 'banks' => 'Bank accounts attached to him',
        'cycles' => 'Open buying cycles he owns', 'research' => 'Open research he owns', 'tasks' => 'His open tasks'];

    private static function person(int $ent, int $id): object
    {
        return DB::table('t_account')->where('id', $id)->where('fk_id_ent', $ent)->first(['id', 'account_code', 'first_name', 'sur_name', 'f_active']) ?? throw new \InvalidArgumentException('This person is not in this company.');
    }
    public static function label(object $p): string { return trim(($p->account_code ? $p->account_code . ' · ' : '') . trim($p->first_name . ' ' . $p->sur_name)); }
    private static function userOf(int $acc): ?int { $u = DB::table('t_users')->where('fk_id_account', $acc)->value('id'); return $u ? (int) $u : null; }

    /** What is still running for the person on that date – [group => rows [table, id, column(s), text]] */
    private static function running(int $ent, int $from, string $date): array
    {
        $g = [];
        $g['agreements'] = DB::table('fin_investor_agreements')->where('investor_id', $from)->where('company_id', $ent)->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', ['ENDED', 'CANCELLED', 'CLOSED']))
            ->where(fn ($w) => $w->whereNull('effective_to')->orWhere('effective_to', '>=', $date))->get()->map(fn ($a) => ['t' => 'fin_investor_agreements', 'id' => (int) $a->id, 'text' => trim(($a->partner_type ?: 'Agreement') . ' · ' . ($a->profit_share_pct !== null ? (float) $a->profit_share_pct . ' %' : '') . ' · from ' . ($a->effective_from ?: '–'))])->all();
        $g['lots'] = DB::table('fin_lots')->where('company_id', $ent)->where('fk_id_owner', $from)->where('qty_left', '>', 0)->get(['id', 'lot_code', 'sku', 'qty_left'])->map(fn ($l) => ['t' => 'fin_lots', 'id' => (int) $l->id, 'c' => 'fk_id_owner', 'text' => trim(($l->lot_code ?: 'Lot #' . $l->id) . ' · ' . $l->sku . ' · ' . (int) $l->qty_left . ' on hand')])->all();
        $g['products'] = DB::table('t_product_investors as i')->join('t_product_vendors as p', 'p.id', '=', 'i.fk_id_product')->where('p.fk_id_ent', $ent)->where('i.fk_id_account', $from)->get(['i.id', 'p.SKU_VENDOR'])->map(fn ($x) => ['t' => 't_product_investors', 'id' => (int) $x->id, 'c' => 'fk_id_account', 'text' => (string) $x->SKU_VENDOR])->all();
        $g['shops'] = DB::table('t_branches')->where('fk_id_ent', $ent)->where('fk_id_owner', $from)->get(['id', 'shop_name'])->map(fn ($x) => ['t' => 't_branches', 'id' => (int) $x->id, 'c' => 'fk_id_owner', 'text' => (string) $x->shop_name])->all();
        $g['shop_work'] = DB::table('t_account_branches as a')->join('t_branches as b', 'b.id', '=', 'a.fk_id_branch')->where('b.fk_id_ent', $ent)->where('a.fk_id_account', $from)->where('a.f_active', 1)->where(fn ($w) => $w->whereNull('a.d_to')->orWhere('a.d_to', '>=', $date))
            ->get(['a.id', 'b.shop_name', 'a.role_code'])->map(fn ($x) => ['t' => 't_account_branches', 'id' => (int) $x->id, 'text' => $x->shop_name . ($x->role_code ? ' · ' . $x->role_code : '')])->all();
        $g['companies'] = [];
        foreach (DB::table('cat_company_house')->whereIn('fk_id_ent', [0, $ent])->where(fn ($w) => $w->where('fk_director_1', $from)->orWhere('fk_director_2', $from)->orWhere('fk_director_3', $from))->get() as $c)
            foreach ([1, 2, 3] as $i) if ((int) $c->{"fk_director_$i"} === $from) $g['companies'][] = ['t' => 'cat_company_house', 'id' => (int) $c->id, 'c' => "fk_director_$i", 'text' => trim(($c->company_code ? $c->company_code . ' · ' : '') . $c->company_name) . ' (director ' . $i . ')'];
        $g['banks'] = DB::table('t_account_bank_links')->where('kind', 'PERSON')->where('ref_id', $from)->get(['id', 'fk_id_bank'])->map(fn ($x) => ['t' => 't_account_bank_links', 'id' => (int) $x->id, 'c' => 'ref_id', 'text' => (string) (DB::table('t_account_banks')->where('id', $x->fk_id_bank)->value('bank_code') ?: 'Bank account #' . $x->fk_id_bank)])->all();
        $g['cycles'] = DB::table('t_src_cycles')->where('fk_id_ent', $ent)->where('fk_id_owner', $from)->where('f_active', 1)->where(fn ($w) => $w->whereNull('status')->orWhereRaw("UPPER(status) NOT IN ('CLOSED','CANCELLED','DONE','COMPLETED')"))->get(['id', 'cycle_code'])->map(fn ($x) => ['t' => 't_src_cycles', 'id' => (int) $x->id, 'c' => 'fk_id_owner', 'text' => (string) $x->cycle_code])->all();
        $g['research'] = DB::table('src_research')->where('fk_id_ent', $ent)->where('fk_id_owner', $from)->whereNull('decided_at')->get(['id', 'research_code', 'title'])->map(fn ($x) => ['t' => 'src_research', 'id' => (int) $x->id, 'c' => 'fk_id_owner', 'text' => trim($x->research_code . ' · ' . $x->title)])->all();
        $u = self::userOf($from);
        $g['tasks'] = $u ? DB::table('tasks')->where('fk_id_ent', $ent)->where('owner_user_id', $u)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->limit(2000)->get(['id', 'title'])->map(fn ($x) => ['t' => 'tasks', 'id' => (int) $x->id, 'c' => 'owner_user_id', 'text' => mb_substr((string) $x->title, 0, 80)])->all() : [];
        return $g;
    }

    /** label => how many, everything still running for this person today (the leaver list). */
    public static function holds(int $ent, int $person): array
    {
        if (! DB::table('t_account')->where('id', $person)->exists()) return []; $r = self::running($ent, $person, date('Y-m-d')); $o = []; foreach (self::GROUPS as $k => $l) $o[$l] = count($r[$k] ?? []); return $o;
    }

    /** The preview: what moves, group by group; what stays. */
    public static function preview(int $ent, int $from, int $to, ?string $date = null): array
    {
        if ($from === $to) throw new \InvalidArgumentException('Choose another person to take over.');
        $a = self::person($ent, $from); $b = self::person($ent, $to); $date = $date ?: date('Y-m-d');
        $run = self::running($ent, $from, $date); $groups = [];
        foreach (self::GROUPS as $k => $label) $groups[] = ['key' => $k, 'label' => $label, 'n' => count($run[$k]), 'items' => array_slice(array_column($run[$k], 'text'), 0, 8),
            'note' => $k === 'tasks' && ! self::userOf($to) && self::userOf($from) ? 'The new person has no login – the tasks stay until he has one.' : ($k === 'agreements' ? 'The old one ends the day before; the same terms start for the new person on the date.' : null)];
        return ['from' => ['id' => $from, 'label' => self::label($a), 'code' => $a->account_code], 'to' => ['id' => $to, 'label' => self::label($b), 'code' => $b->account_code], 'date' => $date, 'groups' => $groups,
            'total' => array_sum(array_column($groups, 'n')), 'stays' => 'Stays with ' . ($a->account_code ?: 'the old code') . ': every sale, statement, journal, closed month, withdrawal, capital and lot already sold – the past keeps its meaning. His code is never deleted or given to anybody else.',
            'done' => self::of($ent, $from)];
    }

    /** One press: move every running thing of the chosen groups. Each moved row is written down for Undo. */
    public static function run(int $ent, int $from, int $to, string $date, array $only, string $reason, bool $switchOff, ?int $by = null): array
    {
        if (trim($reason) === '') throw new \InvalidArgumentException('Say why (e.g. "Ali left – Bilal takes his place").');
        if ($date < '2000-01-01' || ! strtotime($date)) throw new \InvalidArgumentException('Choose the date from which the new person takes over.');
        if (DB::table('sys_handovers')->where('fk_id_ent', $ent)->where('from_id', $from)->whereNull('undone_at')->exists()) throw new \InvalidArgumentException('This person was already handed over – undo that first.');
        $a = self::person($ent, $from); $b = self::person($ent, $to); if ($from === $to) throw new \InvalidArgumentException('Choose another person to take over.');
        $groups = array_values(array_intersect(array_keys(self::GROUPS), $only ?: array_keys(self::GROUPS)));
        return DB::transaction(function () use ($ent, $from, $to, $date, $groups, $reason, $switchOff, $by, $a, $b) {
            $run = self::running($ent, $from, $date); $moved = []; $counts = []; $toUser = self::userOf($to); $day0 = date('Y-m-d', strtotime("$date -1 day"));
            foreach ($groups as $g) { $counts[$g] = 0;
                foreach ($run[$g] as $r) {
                    if ($g === 'agreements') {      // the old one ends the day before; the same terms start for the new person
                        $old = DB::table('fin_investor_agreements')->where('id', $r['id'])->first(); $new = (array) $old; unset($new['id']);
                        $new = array_merge($new, ['investor_id' => $to, 'effective_from' => max($date, (string) ($old->effective_from ?: $date)), 'status' => $old->status, 'ended_reason' => null, 'created_by' => $by, 'created_at' => now()]);
                        $nid = (int) DB::table('fin_investor_agreements')->insertGetId($new);
                        DB::table('fin_investor_agreements')->where('id', $r['id'])->update(['effective_to' => $day0, 'status' => 'ENDED', 'ended_reason' => mb_substr('Handed over to ' . self::label($b) . ': ' . $reason, 0, 255)]);
                        $moved[] = ['t' => 'fin_investor_agreements', 'id' => $r['id'], 'set' => ['effective_to' => $old->effective_to, 'status' => $old->status, 'ended_reason' => $old->ended_reason], 'added' => $nid];
                    } elseif ($g === 'shop_work') {      // his access ends the day before; the new person gets the same from the date
                        $old = DB::table('t_account_branches')->where('id', $r['id'])->first(); $new = (array) $old; unset($new['id']);
                        $nid = (int) DB::table('t_account_branches')->insertGetId(array_merge($new, ['fk_id_account' => $to, 'd_from' => $date, 'd_to' => $old->d_to, 'created_by' => $by, 'created_at' => now(), 'updated_at' => now()]));
                        DB::table('t_account_branches')->where('id', $r['id'])->update(['d_to' => $day0, 'updated_at' => now()]);
                        $moved[] = ['t' => 't_account_branches', 'id' => $r['id'], 'set' => ['d_to' => $old->d_to], 'added' => $nid];
                    } elseif ($g === 'tasks') {
                        if (! $toUser) continue;
                        DB::table('tasks')->where('id', $r['id'])->update(['owner_user_id' => $toUser, 'reassigned_at' => now()]);
                        $moved[] = ['t' => 'tasks', 'id' => $r['id'], 'c' => 'owner_user_id', 'old' => self::userOf($from), 'new' => $toUser];
                    } else {
                        DB::table($r['t'])->where('id', $r['id'])->where($r['c'], $from)->update([$r['c'] => $to]);
                        $moved[] = ['t' => $r['t'], 'id' => $r['id'], 'c' => $r['c'], 'old' => $from, 'new' => $to];
                    }
                    $counts[$g]++;
                }
            }
            $off = $switchOff && (int) $a->f_active === 1; if ($off) DB::table('t_account')->where('id', $from)->update(['f_active' => 0]);
            $hid = (int) DB::table('sys_handovers')->insertGetId(['fk_id_ent' => $ent, 'from_id' => $from, 'to_id' => $to, 'from_date' => $date, 'reason' => mb_substr($reason, 0, 255), 'switched_off' => $off ? 1 : 0,
                'moved_json' => json_encode($moved), 'counts_json' => json_encode($counts), 'created_by' => $by, 'created_at' => now()]);
            Audit::log('t_account', $from, 'UPDATE', ['handover_to' => self::label($b), 'from_date' => $date, 'moved' => $counts], $reason, $ent);
            foreach ([$from, $to] as $p) try { if ($f = RecordService::formOfTable('t_account')) SearchIndex::put($f, 't_account', $p, $ent); } catch (\Throwable $e) { }
            $n = array_sum($counts);
            return ['id' => $hid, 'moved' => $counts, 'message' => "$n thing" . ($n === 1 ? '' : 's') . ' handed over from ' . self::label($a) . ' to ' . self::label($b) . " from $date" . ($off ? '; ' . ($a->account_code ?: 'the old person') . ' is switched off (his code stays on every old record)' : '') . '.'];
        });
    }

    /** Undo: every moved row back (rows changed by somebody since are left as they are and named). */
    public static function undo(int $ent, int $id): array
    {
        $h = DB::table('sys_handovers')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.');
        if ($h->undone_at) throw new \InvalidArgumentException('Already undone.');
        return DB::transaction(function () use ($h, $ent) {
            $back = 0; $kept = 0;
            foreach (json_decode((string) $h->moved_json, true) ?: [] as $m) {
                if (! empty($m['added'])) { DB::table($m['t'])->where('id', $m['added'])->delete(); DB::table($m['t'])->where('id', $m['id'])->update($m['set']); $back++; continue; }
                $n = DB::table($m['t'])->where('id', $m['id'])->where($m['c'], $m['new'])->update([$m['c'] => $m['old']]); $n ? $back++ : $kept++;
            }
            if ($h->switched_off) DB::table('t_account')->where('id', $h->from_id)->update(['f_active' => 1]);
            DB::table('sys_handovers')->where('id', $h->id)->update(['undone_at' => now()]);
            Audit::log('t_account', (int) $h->from_id, 'RESTORE', ['handover_undone' => (int) $h->id, 'back' => $back, 'kept' => $kept], 'Hand over undone', $ent);
            return ['message' => "$back thing" . ($back === 1 ? '' : 's') . ' back with the old person' . ($kept ? " · $kept changed by somebody since – left as they are" : '') . '.'];
        });
    }

    /** For a person: left and taken over by …, and/or took over from … (shown on his tree, record and in the search). */
    public static function of(int $ent, int $id): array
    {
        $out = [];
        if ($h = DB::table('sys_handovers')->where('fk_id_ent', $ent)->where('from_id', $id)->whereNull('undone_at')->orderByDesc('id')->first()) {
            $b = DB::table('t_account')->where('id', $h->to_id)->first(['id', 'account_code', 'first_name', 'sur_name']);
            $out['left'] = ['id' => (int) $h->id, 'to' => (int) $h->to_id, 'to_label' => $b ? self::label($b) : '#' . $h->to_id, 'to_code' => $b->account_code ?? null, 'date' => (string) $h->from_date, 'reason' => $h->reason,
                'text' => 'Left – taken over by ' . ($b ? self::label($b) : '#' . $h->to_id) . ' from ' . $h->from_date, 'counts' => json_decode((string) $h->counts_json, true)];
        }
        $took = DB::table('sys_handovers as h')->join('t_account as a', 'a.id', '=', 'h.from_id')->where('h.fk_id_ent', $ent)->where('h.to_id', $id)->whereNull('h.undone_at')->get(['h.id', 'h.from_id', 'h.from_date', 'a.account_code', 'a.first_name', 'a.sur_name']);
        if ($took->isNotEmpty()) $out['took_over'] = $took->map(fn ($t) => ['id' => (int) $t->id, 'from' => (int) $t->from_id, 'from_label' => self::label($t), 'date' => (string) $t->from_date])->all();
        return $out;
    }

    /** The code of a person who left points to whoever took over (search, person tree, a code typed anywhere). */
    public static function successorOfCode(int $ent, string $code): ?array
    {
        $a = DB::table('t_account')->where('fk_id_ent', $ent)->whereRaw('UPPER(account_code) = ?', [strtoupper(trim($code))])->first(['id']); if (! $a) return null;
        $o = self::of($ent, (int) $a->id); return isset($o['left']) ? ['from' => (int) $a->id] + $o['left'] : null;
    }
}
