<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 23-12: people and expenses beside the partners' capital.
 *  - A person (his name can be changed any time, it changes everywhere) gets a % and / or a salary of one or many accounts, from a month to a month.
 *    A new % starts a new line from its month; the months before keep the old one.
 *  - An expense is an amount a month, from – to (one month = a one-off), of a type, an account and a person if he has one.
 *  - STATE says what it does to the partners' profit: COUNTED = already inside the profit lines · NOTE = only shown · ADD = to be taken off the profit.
 *    Nothing changes a partner's capital by itself: only book() does, after a preview, with lines that can be taken out again. Booking twice changes nothing.
 */
class PartnerPay
{
    public const BASES = ['NET' => 'Profit after the costs – postage and the rest come off first', 'PROFIT' => 'Profit of the account (before his own share)', 'GROSS' => 'Gross profit (before shared costs)', 'SALES' => 'Sales'];
    public const LOSS = ['MONTH' => 'Each month alone – a loss month pays nothing', 'CARRY' => 'Losses first – a loss is earned back before he is paid again'];
    public const STATES = ['COUNTED' => 'Already inside the profit', 'NOTE' => 'Only shown – profit not changed', 'ADD' => 'Take it off the partners\' profit (when you press Book)'];
    public const PAID_BY = ['CUSTOMER' => 'The customer paid it', 'US' => 'We paid it', 'MARKETPLACE' => 'The marketplace paid it'];      // postage (owner 23-12 18:40)
    public const TYPES = ['Salary', 'Commission', 'Storage', 'Software', 'Bank fees', 'Office address', 'Company fees', 'Ads', 'Samples & videos', 'Inspection', 'Shipping & 3PL', 'Other'];

    private static function m(?string $x, string $what = 'the month'): string { $x = substr(trim((string) $x), 0, 7); if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $x)) throw new \InvalidArgumentException("Choose $what."); return $x; }
    private static function p($x): int { return (int) round(((float) $x) * 100); }
    private static function months(string $a, string $b): array { $o = []; for ($m = $a, $i = 0; $m <= $b && $i < 240; $i++) { $o[] = $m; $m = date('Y-m', strtotime($m . '-01 +1 month')); } return $o; }

    /**
     * One rule worked out month by month: [month => ['figure' => the account's figure, 'costs' => what comes off first, 'base' => ?int, 'share' => int, 'salary' => int, 'amount' => share + salary]]. A month without the account's figures has base null and only the salary.
     * NET (owner 23-12 21:19): the costs of his accounts that are taken off the partners' profit (state ADD) come off first – all types or the chosen ones, never his own lines; a cost that is only shown, or is inside the figure already, does not.
     */
    public static function work(object $r, string $until, array $fig, array $costs = []): array
    {
        $net = $r->basis === 'NET'; $types = json_decode((string) ($r->first_types_json ?? ''), true) ?: null; $own = (int) ($r->person_id ?? 0);
        $acc = is_array($r->accounts_json) ? $r->accounts_json : (json_decode((string) $r->accounts_json, true) ?: []); $f = ($net ? 'profit' : strtolower($r->basis)) . '_p'; $out = []; $run = 0; $top = 0;
        foreach (self::months($r->from_month, min($r->to_month ?: $until, $until)) as $m) {
            $base = null; foreach ($acc as $a) if (isset($fig[$a][$m])) $base = ($base ?? 0) + (int) $fig[$a][$m]->$f;
            $figure = $base; $off = 0; if ($net && $base !== null) { foreach ($costs as $c) if ($c->from_month <= $m && (! $c->to_month || $c->to_month >= $m) && in_array($c->account, $acc, true) && (! $own || (int) $c->person_id !== $own) && (! $types || in_array($c->type, $types, true))) $off += (int) $c->amount_p; $base -= $off; }
            if (! empty($r->salary_first) && $base !== null) { $off += (int) $r->fixed_p; $base -= (int) $r->fixed_p; }
            if ($r->loss_rule === 'CARRY') { $run += $base ?? 0; $pay = max(0, $run - $top); $top = max($top, $run); } else $pay = max(0, $base ?? 0);
            $sh = (int) round($pay * (float) $r->pct / 100); $out[$m] = ['figure' => $figure, 'costs' => $off, 'base' => $base, 'share' => $sh, 'salary' => (int) $r->fixed_p, 'amount' => $sh + (int) $r->fixed_p];
        }
        return $out;
    }

    private static function firstCosts(int $ent): array { return DB::table('pc_costs')->where('fk_id_ent', $ent)->whereNull('out_at')->where('state', 'ADD')->whereNotNull('account')->get()->all(); }
    private static function figures(int $ent): array { $o = []; foreach (DB::table('pc_account_months')->where('fk_id_ent', $ent)->orderBy('month')->get() as $x) $o[$x->account][$x->month] = $x; return $o; }
    private static function live(string $t, int $ent) { return DB::table($t)->where('fk_id_ent', $ent)->whereNull('out_at')->orderBy('from_month')->orderBy('id')->get(); }

    private static function live2(string $t, int $ent) { return DB::table($t)->where('fk_id_ent', $ent)->whereNull('out_at')->orderBy('month')->orderBy('id')->get(); }

    /** Everything on one list, a line per month: what, who, account, amount, state, and each partner's part (by the month's own shares). */
    public static function lines(int $ent, ?string $until = null): array
    {
        $fig = self::figures($ent); $last = collect($fig)->flatMap(fn ($x) => array_keys($x))->max(); $until = $until ?: max($last ?: '0000-00', date('Y-m', strtotime('first day of last month')));
        $people = DB::table('pc_people')->where('fk_id_ent', $ent)->pluck('name', 'id'); $rows = PartnerCapital::compute($ent)['rows']; $out = [];
        $parts = function (int $v, string $m, int $a) use ($rows) { $w = []; foreach ($rows[$v] ?? [] as $p => $ms) if (($ms[$m]['pct'] ?? null) > 0) $w[$p] = (float) $ms[$m]['pct']; return $w ? PartnerCapital::split($a, $w) : []; };
        $costs = self::firstCosts($ent);
        foreach (self::live('pc_pay_rules', $ent) as $r) foreach (self::work($r, $until, $fig, $costs) as $m => $x) foreach (['share' => '', 'salary' => ':s'] as $w => $tail) {      // the % and the salary are two lines, so each has its own column and filter
            if ($w === 'salary' ? ! $x['salary'] : ($x['base'] === null || ! (float) $r->pct)) continue;
            $out[] = ['key' => "pay:$r->id:$m$tail", 'of' => 'PAY', 'id' => (int) $r->id, 'month' => $m, 'venture_id' => (int) $r->venture_id, 'person_id' => (int) $r->person_id, 'person' => $people[$r->person_id] ?? '?', 'accounts' => json_decode($r->accounts_json, true) ?: [], 'type' => $w === 'salary' ? 'Salary' : 'Commission',
                'item' => $w === 'salary' ? 'Salary' : rtrim(rtrim(number_format((float) $r->pct, 2, '.', ''), '0'), '.') . '%', 'pct' => (float) $r->pct, 'figure' => $x['figure'], 'costs' => $x['costs'], 'base' => $x['base'], 'amount' => $x[$w], 'state' => $r->state, 'parts' => $parts((int) $r->venture_id, $m, $x[$w])];
        }
        foreach (self::live2('pc_pay_adjusts', $ent) as $a) $out[] = ['key' => "pay:a$a->id:$a->month", 'of' => 'ADJ', 'id' => (int) $a->id, 'month' => $a->month, 'venture_id' => (int) $a->venture_id, 'person_id' => (int) $a->person_id, 'person' => $people[$a->person_id] ?? '?', 'accounts' => $a->account ? [$a->account] : [], 'type' => 'More or less',
            'item' => $a->note, 'base' => null, 'amount' => (int) $a->amount_p, 'state' => $a->state, 'parts' => $parts((int) $a->venture_id, $a->month, (int) $a->amount_p)];
        foreach (self::live('pc_costs', $ent) as $c) foreach (self::months($c->from_month, min($c->to_month ?: $until, max($until, $c->to_month ?: $until))) as $m)
            $out[] = ['key' => "cost:$c->id:$m", 'of' => 'COST', 'id' => (int) $c->id, 'month' => $m, 'venture_id' => (int) $c->venture_id, 'person_id' => $c->person_id ? (int) $c->person_id : null, 'person' => $c->person_id ? ($people[$c->person_id] ?? '?') : null, 'accounts' => $c->account ? [$c->account] : [], 'type' => $c->type,
                'item' => $c->item, 'base' => null, 'amount' => (int) $c->amount_p, 'state' => $c->state, 'parts' => $parts((int) $c->venture_id, $m, (int) $c->amount_p)];
        usort($out, fn ($a, $b) => [$a['month'], $a['of'], $a['id']] <=> [$b['month'], $b['of'], $b['id']]);
        return $out;
    }

    public static function show(object $u, int $ent): array
    {
        PartnerCapital::canEdit($u);      // salaries: the Owner and Finance only – a partner login does not see who is paid what
        $lines = self::lines($ent); $fig = self::figures($ent); $ids = []; foreach ($lines as $l) foreach ($l['parts'] as $p => $_) $ids[$p] = PartnerService::name((int) $p);
        $dec = fn ($t) => self::live($t, $ent)->map(fn ($x) => array_merge((array) $x, isset($x->first_types_json) ? ['first_types' => json_decode($x->first_types_json, true) ?: []] : [], isset($x->accounts_json) ? ['accounts' => json_decode($x->accounts_json, true) ?: []] : []))->values();
        return ['lines' => $lines, 'people' => DB::table('pc_people')->where('fk_id_ent', $ent)->orderBy('name')->get(['id', 'name', 'work']), 'rules' => $dec('pc_pay_rules'), 'costs' => $dec('pc_costs'), 'partners' => $ids,
            'figures' => collect($fig)->flatMap(fn ($x) => array_values($x))->values(), 'accounts' => collect(array_keys($fig))->merge(DB::table('pc_costs')->where('fk_id_ent', $ent)->whereNotNull('account')->distinct()->pluck('account'))->unique()->sort()->values(),
            'types' => collect(self::TYPES)->merge(DB::table('pc_costs')->where('fk_id_ent', $ent)->distinct()->pluck('type'))->unique()->values(), 'bases' => self::BASES, 'loss' => self::LOSS, 'states' => self::STATES, 'to_book' => count(self::plan($ent)['do']),
            'closed' => PartnerPeriods::closed($ent), 'couriers' => array_values(PartnerCourier::COURIERS), 'paid_by' => self::PAID_BY, 'checks' => DB::table('pc_account_checks')->where('fk_id_ent', $ent)->orderByDesc('as_of')->orderByDesc('id')->get(['id', 'account', 'as_of', 'money_p', 'goods_p', 'note'])];
    }

    public static function savePerson(object $u, int $ent, array $d, ?int $id = null): array
    {
        PartnerCapital::canEdit($u); $n = trim((string) ($d['name'] ?? '')); if ($n === '') throw new \InvalidArgumentException('Type the name.');
        if (DB::table('pc_people')->where('fk_id_ent', $ent)->where('name', $n)->when($id, fn ($q) => $q->where('id', '<>', $id))->exists()) throw new \InvalidArgumentException("$n is on the list already.");
        $row = ['name' => mb_substr($n, 0, 120), 'work' => mb_substr(trim((string) ($d['work'] ?? '')), 0, 120) ?: null, 'updated_at' => now()];
        if ($id) { $old = DB::table('pc_people')->where('id', $id)->where('fk_id_ent', $ent)->first() ?? throw new \InvalidArgumentException('Not found.'); DB::table('pc_people')->where('id', $id)->update($row); Audit::log('pc_people', $id, 'UPDATE', ['name' => [$old->name, $n]]); }
        else $id = (int) DB::table('pc_people')->insertGetId($row + ['fk_id_ent' => $ent, 'created_at' => now()]);
        return ['id' => $id, 'name' => $n, 'message' => 'Saved – the name shows everywhere.'];
    }

    private static function rule(int $ent, array $d): array
    {
        $pct = (float) ($d['pct'] ?? 0); $fx = self::p($d['fixed'] ?? 0); if ($pct < 0 || $pct > 100) throw new \InvalidArgumentException('The % must be between 0 and 100.');
        if ($pct <= 0 && $fx <= 0) throw new \InvalidArgumentException('Type his % or his salary.');
        $acc = array_values(array_unique(array_filter(array_map(fn ($x) => mb_substr(trim((string) $x), 0, 80), (array) ($d['accounts'] ?? []))))); if ($pct > 0 && ! $acc) throw new \InvalidArgumentException('Choose the account(s) his % is of.');
        $from = self::m($d['from'] ?? null, 'the month it starts'); $to = trim((string) ($d['to'] ?? '')) === '' ? null : self::m($d['to'], 'the last month'); if ($to && $to < $from) throw new \InvalidArgumentException('The last month is before the first.');
        return ['fk_id_ent' => $ent, 'accounts_json' => json_encode($acc, JSON_UNESCAPED_UNICODE), 'basis' => isset(self::BASES[$d['basis'] ?? '']) ? $d['basis'] : 'PROFIT', 'pct' => $pct, 'fixed_p' => $fx, 'salary_first' => ! empty($d['salary_first']) && $fx > 0, 'first_types_json' => ($ft = array_values(array_filter(array_map(fn ($x) => mb_substr(trim((string) $x), 0, 60), (array) ($d['first_types'] ?? []))))) ? json_encode($ft, JSON_UNESCAPED_UNICODE) : null, 'loss_rule' => isset(self::LOSS[$d['loss'] ?? '']) ? $d['loss'] : 'MONTH',
            'from_month' => $from, 'to_month' => $to, 'state' => isset(self::STATES[$d['state'] ?? '']) ? $d['state'] : 'NOTE', 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255) ?: null];
    }

    /** What a % would give, month by month, before anything is saved. */
    public static function preview(object $u, int $ent, array $d): array
    {
        PartnerCapital::canEdit($u); $r = (object) (self::rule($ent, $d) + ['person_id' => (int) ($d['person_id'] ?? 0)]); $fig = self::figures($ent); $until = max(collect($fig)->flatMap(fn ($x) => array_keys($x))->max() ?: $r->from_month, $r->from_month);
        $w = self::work($r, $until, $fig, self::firstCosts($ent)); return ['months' => $w, 'total' => array_sum(array_column($w, 'amount'))];
    }

    /** New, or a change of an old one: from a later month the old line ends the month before (its months stay as they were); from the same month it is replaced. */
    public static function saveRule(object $u, int $ent, array $d, ?int $id = null): array
    {
        PartnerCapital::canEdit($u); $row = self::rule($ent, $d); $who = (int) ($d['person_id'] ?? 0); $v = (int) ($d['venture_id'] ?? 0);
        if (! DB::table('pc_people')->where('id', $who)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose the person.');
        if (! DB::table('pc_ventures')->where('id', $v)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose whose profit it comes from.');
        PartnerPeriods::guard($ent, $row['from_month']);
        return DB::transaction(function () use ($u, $ent, $id, $row, $who, $v) {
            $msg = 'Saved.';
            if ($id) {
                $old = DB::table('pc_pay_rules')->where('id', $id)->where('fk_id_ent', $ent)->whereNull('out_at')->first() ?? throw new \InvalidArgumentException('Not found.');
                if ($row['from_month'] > $old->from_month) { $end = date('Y-m', strtotime($row['from_month'] . '-01 -1 month')); DB::table('pc_pay_rules')->where('id', $id)->update(['to_month' => $old->to_month && $old->to_month < $end ? $old->to_month : $end, 'updated_at' => now()]); $msg = "Saved from {$row['from_month']}. The months before stay as they were."; }
                else DB::table('pc_pay_rules')->where('id', $id)->update(['out_at' => now(), 'out_why' => 'Replaced', 'updated_at' => now()]);
            }
            $new = (int) DB::table('pc_pay_rules')->insertGetId($row + ['person_id' => $who, 'venture_id' => $v, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
            Audit::log('pc_pay_rules', $new, $id ? 'UPDATE' : 'INSERT', ['pct' => $row['pct'], 'from' => $row['from_month'], 'replaces' => $id]);
            return ['id' => $new, 'message' => $msg];
        });
    }

    public static function saveCost(object $u, int $ent, array $d, ?int $id = null): array
    {
        PartnerCapital::canEdit($u); $v = (int) ($d['venture_id'] ?? 0); if (! DB::table('pc_ventures')->where('id', $v)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose whose profit it comes from.');
        $item = trim((string) ($d['item'] ?? '')); if ($item === '') throw new \InvalidArgumentException('What is it for?');
        $a = self::p($d['amount'] ?? 0); if (! $a) throw new \InvalidArgumentException('Type the amount.');
        $from = self::m($d['from'] ?? null, 'the month'); $to = ($d['to'] ?? '') === 'open' ? null : (trim((string) ($d['to'] ?? '')) === '' ? $from : self::m($d['to'], 'the last month')); if ($to && $to < $from) throw new \InvalidArgumentException('The last month is before the first.');
        $who = (int) ($d['person_id'] ?? 0) ?: null; if ($who && ! DB::table('pc_people')->where('id', $who)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose the person again.');
        PartnerPeriods::guard($ent, $from); if ($id) PartnerPeriods::guard($ent, DB::table('pc_costs')->where('id', $id)->where('fk_id_ent', $ent)->value('from_month'));
        return DB::transaction(function () use ($u, $ent, $id, $d, $v, $item, $a, $from, $to, $who) {
            if ($id && ! DB::table('pc_costs')->where('id', $id)->where('fk_id_ent', $ent)->whereNull('out_at')->update(['out_at' => now(), 'out_why' => 'Replaced', 'updated_at' => now()])) throw new \InvalidArgumentException('Not found.');
            $new = (int) DB::table('pc_costs')->insertGetId(['fk_id_ent' => $ent, 'venture_id' => $v, 'person_id' => $who, 'account' => mb_substr(trim((string) ($d['account'] ?? '')), 0, 80) ?: null, 'type' => mb_substr(trim((string) ($d['type'] ?? '')) ?: 'Other', 0, 60), 'item' => mb_substr($item, 0, 160), 'amount_p' => $a,
                'units' => (int) ($d['units'] ?? 0) > 0 ? (int) $d['units'] : null, 'courier' => mb_substr(trim((string) ($d['courier'] ?? '')), 0, 40) ?: null,
                'paid_by' => isset(self::PAID_BY[$d['paid_by'] ?? '']) ? $d['paid_by'] : null, 'customer_p' => is_numeric($d['customer'] ?? null) ? self::p($d['customer']) : null,
                'from_month' => $from, 'to_month' => $to, 'state' => isset(self::STATES[$d['state'] ?? '']) ? $d['state'] : 'NOTE', 'source' => isset(PartnerCapital::SOURCES[$d['source'] ?? '']) ? $d['source'] : 'MANUAL', 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255) ?: null, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
            Audit::log('pc_costs', $new, $id ? 'UPDATE' : 'INSERT', ['amount' => $a, 'from' => $from, 'to' => $to, 'replaces' => $id]);
            return ['id' => $new, 'message' => 'Saved.'];
        });
    }

    /** A month of a person made more (+) or less (−), always with the reason. */
    public static function saveAdjust(object $u, int $ent, array $d): array
    {
        PartnerCapital::canEdit($u); $m = self::m($d['month'] ?? null); PartnerPeriods::guard($ent, $m); $a = self::p($d['amount'] ?? 0); if (! $a) throw new \InvalidArgumentException('Type how much more, or less with a minus.'); $n = trim((string) ($d['note'] ?? '')); if ($n === '') throw new \InvalidArgumentException('Type the reason.');
        $who = (int) ($d['person_id'] ?? 0); $v = (int) ($d['venture_id'] ?? 0); if (! DB::table('pc_people')->where('id', $who)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose the person.'); if (! DB::table('pc_ventures')->where('id', $v)->where('fk_id_ent', $ent)->exists()) throw new \InvalidArgumentException('Choose whose profit it comes from.');
        $id = (int) DB::table('pc_pay_adjusts')->insertGetId(['fk_id_ent' => $ent, 'person_id' => $who, 'venture_id' => $v, 'account' => mb_substr(trim((string) ($d['account'] ?? '')), 0, 80) ?: null, 'month' => $m, 'amount_p' => $a, 'state' => isset(self::STATES[$d['state'] ?? '']) ? $d['state'] : 'NOTE', 'note' => mb_substr($n, 0, 255), 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('pc_pay_adjusts', $id, 'INSERT', ['person' => $who, 'month' => $m, 'amount_p' => $a, 'why' => $n]); return ['id' => $id, 'message' => 'Saved.'];
    }

    /** Many expense lines at once: taken off the partners' profit, only shown, or inside it already. */
    public static function costState(object $u, int $ent, array $ids, string $state): array
    {
        PartnerCapital::canEdit($u); if (! isset(self::STATES[$state])) throw new \InvalidArgumentException('Choose what they do to the profit.'); $ls = DB::table('pc_costs')->where('fk_id_ent', $ent)->whereIn('id', array_map('intval', $ids))->whereNull('out_at')->get(['id', 'from_month', 'state']); if ($ls->isEmpty()) throw new \InvalidArgumentException('Tick the lines first.');
        foreach ($ls as $l) PartnerPeriods::guard($ent, $l->from_month); $ch = $ls->where('state', '<>', $state)->pluck('id')->all();
        if ($ch) { DB::table('pc_costs')->whereIn('id', $ch)->update(['state' => $state, 'updated_at' => now()]); Audit::log('pc_costs', (int) $ch[0], 'UPDATE', ['state' => $state, 'lines' => $ch]); } return ['message' => count($ch) . ' line(s) changed: ' . self::STATES[$state] . '.'];
    }

    public static function takeOut(object $u, int $ent, string $what, int $id, string $why): array
    {
        PartnerCapital::canEdit($u); if (trim($why) === '') throw new \InvalidArgumentException('Why is it taken out?'); $t = ['rule' => 'pc_pay_rules', 'cost' => 'pc_costs', 'adjust' => 'pc_pay_adjusts'][$what] ?? throw new \InvalidArgumentException('Not found.');
        PartnerPeriods::guard($ent, DB::table($t)->where('id', $id)->where('fk_id_ent', $ent)->value($what === 'adjust' ? 'month' : 'from_month'));
        if (! DB::table($t)->where('id', $id)->where('fk_id_ent', $ent)->whereNull('out_at')->update(['out_at' => now(), 'out_why' => mb_substr($why, 0, 255), 'updated_at' => now()])) throw new \InvalidArgumentException('Not found.');
        Audit::log($t, $id, 'UPDATE', ['taken_out' => $why]); return ['message' => 'Taken out. It stays in the history.'];
    }

    public static function saveFigure(object $u, int $ent, array $d): array
    {
        PartnerCapital::canEdit($u); $a = mb_substr(trim((string) ($d['account'] ?? '')), 0, 80); if ($a === '') throw new \InvalidArgumentException('Which account?'); $m = self::m($d['month'] ?? null); PartnerPeriods::guard($ent, $m);
        $new = ['sales_p' => self::p($d['sales'] ?? 0), 'gross_p' => self::p(($d['gross'] ?? '') === '' ? ($d['profit'] ?? 0) : $d['gross']), 'profit_p' => self::p($d['profit'] ?? 0)];
        $old = DB::table('pc_account_months')->where(['fk_id_ent' => $ent, 'account' => $a, 'month' => $m])->first();
        DB::table('pc_account_months')->updateOrInsert(['fk_id_ent' => $ent, 'account' => $a, 'month' => $m], $new + ['source' => isset(PartnerCapital::SOURCES[$d['source'] ?? '']) ? $d['source'] : 'MANUAL', 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255) ?: null, 'updated_at' => now()] + ($old ? [] : ['created_at' => now()]));
        Audit::log('pc_account_months', $old->id ?? 0, $old ? 'UPDATE' : 'INSERT', ['account' => $a, 'month' => $m] + $new + ($old ? ['old' => [$old->sales_p, $old->gross_p, $old->profit_p]] : []));
        return ['message' => 'Saved.'];
    }

    /** What the marketplace itself says it holds of this account on a day (money and goods at cost) – compared with what should be there. The newest line of a day counts. */
    public static function saveCheck(object $u, int $ent, array $d): array
    {
        PartnerCapital::canEdit($u); $a = mb_substr(trim((string) ($d['account'] ?? '')), 0, 80); if ($a === '') throw new \InvalidArgumentException('Which account?'); if (! strtotime((string) ($d['date'] ?? ''))) throw new \InvalidArgumentException('Choose the date.');
        $n = fn ($k) => is_numeric($d[$k] ?? null) ? self::p($d[$k]) : null; if ($n('money') === null && $n('goods') === null) throw new \InvalidArgumentException('Type the money or the goods.');
        $id = (int) DB::table('pc_account_checks')->insertGetId(['fk_id_ent' => $ent, 'account' => $a, 'as_of' => date('Y-m-d', strtotime($d['date'])), 'money_p' => $n('money'), 'goods_p' => $n('goods'), 'note' => mb_substr((string) ($d['note'] ?? ''), 0, 255) ?: null, 'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        Audit::log('pc_account_checks', $id, 'INSERT', ['account' => $a]); return ['id' => $id, 'message' => 'Saved.'];
    }

    /** The figures of the tool's own locked months, a line per shop and month. A figure typed or brought from a report before is not touched. */
    public static function pullFigures(object $u, int $ent): array
    {
        PartnerCapital::canEdit($u); $n = 0; $shut = PartnerPeriods::closed($ent);
        foreach (DB::table('aud_runs as r')->join('t_branches as b', 'b.id', '=', 'r.fk_id_branch')->where('r.fk_id_ent', $ent)->where('r.status', 'LOCKED')->orderBy('r.version')->get(['r.*', 'b.shop_no', 'b.shop_name']) as $r) {
            $a = mb_substr(trim($r->shop_no . ' ' . $r->shop_name), 0, 80); $k = ['fk_id_ent' => $ent, 'account' => $a, 'month' => $r->period_month]; $old = DB::table('pc_account_months')->where($k)->first(); if (($old && $old->source !== 'CALC') || ($shut && $r->period_month <= $shut)) continue;
            $s = (float) $r->gross_sales - abs((float) $r->refunds); $g = $s - abs((float) $r->fees) - abs((float) $r->ads) - abs((float) $r->postage) - abs((float) $r->cost_of_goods);
            DB::table('pc_account_months')->updateOrInsert($k, ['sales_p' => self::p($s), 'gross_p' => self::p($g), 'profit_p' => self::p($r->net_profit), 'source' => 'CALC', 'note' => 'Locked month', 'updated_at' => now()] + ($old ? [] : ['created_at' => now()])); $n++;
        }
        return ['message' => $n ? "$n account month(s) brought from the locked months." : 'No locked month in the tool yet. Type the figures, or lock the months first (Money › Month close).'];
    }

    /** What booking would do: every ADD line that is not in the partners' profit yet, or is there with another amount; and lines that should no longer be there. */
    public static function plan(int $ent): array
    {
        $want = []; foreach (self::lines($ent) as $l) if ($l['state'] === 'ADD' && $l['amount']) $want[$l['key']] = $l;
        $gone = DB::table('pc_events')->where('fk_id_ent', $ent)->whereNotNull('reverses_id')->pluck('reverses_id')->all() ?: [0]; $have = [];
        foreach (DB::table('pc_events')->where('fk_id_ent', $ent)->where('scenario_id', 0)->whereNull('reverses_id')->whereNotIn('id', $gone)->where(fn ($w) => $w->where('ref', 'like', 'pay:%')->orWhere('ref', 'like', 'cost:%'))->get() as $e) $have[$e->ref] = $e;
        $do = [];
        foreach ($have as $k => $e) if (! isset($want[$k]) || -$want[$k]['amount'] !== (int) $e->amount_p || $want[$k]['venture_id'] !== (int) $e->venture_id) $do[] = ['take_out' => (int) $e->id, 'key' => $k, 'month' => substr($e->event_date, 0, 7), 'text' => (string) $e->note, 'venture_id' => (int) $e->venture_id, 'amount' => -(int) $e->amount_p];
        foreach ($want as $k => $l) if (! isset($have[$k]) || (int) $have[$k]->amount_p !== -$l['amount'] || (int) $have[$k]->venture_id !== $l['venture_id']) $do[] = ['take_out' => null, 'key' => $k, 'month' => $l['month'], 'text' => trim(($l['person'] ? $l['person'] . ' – ' : '') . $l['type'] . ' – ' . $l['item']), 'venture_id' => $l['venture_id'], 'amount' => -$l['amount']];
        if ($shut = PartnerPeriods::closed($ent)) $do = array_values(array_filter($do, fn ($x) => $x['month'] > $shut));      // a closed month is not touched
        return ['do' => $do, 'total' => array_sum(array_column($do, 'amount'))];
    }

    public static function book(object $u, int $ent, bool $preview): array
    {
        PartnerCapital::canEdit($u); $p = self::plan($ent); if ($preview) return $p; if (! $p['do']) return ['message' => 'Nothing to book – the partners\' profit has it all already.'];
        DB::transaction(function () use ($u, $ent, $p) { foreach ($p['do'] as $x) { if ($x['take_out']) PartnerCapital::reverse($u, $ent, $x['take_out'], 'changed on People & expenses'); else PartnerCapital::addEvent($u, $ent, ['venture_id' => $x['venture_id'], 'kind' => 'PROFIT', 'date' => $x['month'] . '-01', 'amount' => $x['amount'] / 100, 'source' => 'CALC', 'ref' => $x['key'], 'note' => $x['text']]); } });
        return ['message' => count($p['do']) . ' line(s) booked. The partners\' profit is worked out again.'];
    }
}
