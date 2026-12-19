<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * THE BIG PLAN 1.1 (owner 04-12-2026): "Today" – one door for everybody. The work comes to the person:
 * one list of what needs HIM today, most important first, one button each. A line leaves when it is done.
 * Each person sees only his own: his tasks, approvals within his own limit, decisions only for the roles that decide,
 * files only he shared (the Owner / Manager: everybody's). Other parts of the system add lines with Today::source() (Control room, alarms…).
 */
class Today
{
    /** Extra sources: fn (object $u, int $ent): array of lines. Registered by other parts (Control room, alarms…). */
    private static array $sources = [];

    public static function source(string $key, callable $fn): void { self::$sources[$key] = $fn; }

    /** Which group a line belongs to, in the order the screen shows the chips. */
    public const WHAT = ['FORM_PAYMENT' => 'Supplier payment (typed)', 'FORM_EXPENSE' => 'Expense (typed)', 'FORM_WITHDRAWAL' => 'Partner withdrawal (typed)', 'FORM_FREIGHT' => 'Freight cost', 'FORM_DUTY' => 'Customs duty', 'FORM_INVOICE_PAYMENT' => 'Invoice payment', 'FORM_CREDIT_NOTE' => 'Credit note', 'FORM_REFUND' => 'Refund', 'BANK_CATEGORY' => 'Bank line said by hand', 'LOT_COST' => 'Lot cost / void', 'EXPENSE' => 'Expense', 'PAYMENT' => 'Supplier payment', 'STOCK_ADJUST' => 'Stock adjustment', 'WITHDRAWAL' => 'Partner withdrawal', 'SUP_BANK' => 'Supplier bank details', 'SRC_HISTORICAL' => 'Old purchase entry'];

    public const GROUPS = ['late' => 'Late', 'approve' => 'To approve', 'check' => 'Checks', 'decide' => 'Decisions', 'today' => 'Due today', 'place' => 'To put in place', 'next' => 'Coming up'];

    public static function for(object $u, int $ent): array
    {
        $lines = []; $skipped = [];
        $add = function (string $key, callable $fn) use (&$lines, &$skipped, $u, $ent) { try { foreach ($fn($u, $ent) as $l) $lines[] = $l; } catch (\Throwable $e) { $skipped[] = $key; report($e); } };
        $add('tasks', fn ($u, $ent) => self::tasks($u));
        $add('approvals', fn ($u, $ent) => self::approvals($u, $ent));
        $add('decisions', fn ($u, $ent) => self::decisions($u, $ent));
        $add('place', fn ($u, $ent) => self::place($u, $ent));
        $add('control', fn ($u, $ent) => ControlRoom::todayLines($u, $ent));
        $add('capture', fn ($u, $ent) => CaptureLog::todayLines($u, $ent));
        $add('alarms', fn ($u, $ent) => Alarms::todayLines($u, $ent));
        $add('mail', fn ($u, $ent) => MailIntake::todayLines($u, $ent));
        $add('access', fn ($u, $ent) => AccessGrants::todayLines($u));      // owner 19-12 19:38: who has more access for a while      // owner 19-12: important mail, offers worth a look, money without its bank line
        $add('exports', fn ($u, $ent) => ExportLog::todayLines($u, $ent));
        $add('loginhelp', fn ($u, $ent) => LoginHelp::todayLines($u, $ent));      /* owner 10-12 08:41 */      // Phase 9.8
        $add('forecast', fn ($u, $ent) => Forecasts::todayLines($u, $ent));      // THE BIG PLAN 5.2      // THE BIG PLAN 3.3      // THE BIG PLAN 2.4: captured money waits for a person to book it      // THE BIG PLAN 1.5: red / amber self-checks to the people who fix them
        foreach (self::$sources as $k => $fn) $add($k, $fn);
        usort($lines, fn ($a, $b) => [$b['weight'], $a['due'] ?? '9999'] <=> [$a['weight'], $b['due'] ?? '9999']);
        $counts = array_fill_keys(array_keys(self::GROUPS), 0); foreach ($lines as $l) $counts[$l['group']] = ($counts[$l['group']] ?? 0) + 1;
        $doneToday = (int) DB::table('tasks')->where('owner_user_id', $u->id)->whereIn('status', ['DONE', 'APPROVED'])->whereDate('done_at', date('Y-m-d'))->count();
        return ['lines' => array_slice($lines, 0, 300), 'counts' => $counts, 'groups' => self::GROUPS, 'total' => count($lines), 'done_today' => $doneToday,
            'name' => trim((string) ($u->display_name ?? '')) ?: 'there', 'role' => (string) ($u->role_code ?? ''), 'date' => date('Y-m-d'), 'skipped' => $skipped, 'morning' => self::morning($u), 'straight' => self::straight($u, $ent)];
    }

    /** THE BIG PLAN 3.2: how much of today's work went through by itself – for the people who run the company. */
    private static function straight(object $u, int $ent): ?array
    {
        if (! in_array((string) ($u->role_code ?? ''), StraightThrough::ROLES, true)) return null;
        try { return StraightThrough::summary($ent); } catch (\Throwable $e) { report($e); return null; }
    }

    /** THE BIG PLAN 1.7: when and how the morning summary of this Today reaches him. */
    private static function morning(object $u): ?array
    {
        try { $h = TaskDigest::how($u); $f = $h['account'] ? RecordService::formOfTable('t_account') : null; return $h + ['change' => $f ? "#/rec/$f/{$h['account']}" : null]; } catch (\Throwable $e) { report($e); return null; }
    }

    /** His tasks: late, due today, then the coming week; tasks waiting for his check, people stuck on him, tasks he covers. */
    private static function tasks(object $u): array
    {
        $m = TaskLists::mine($u); $today = TaskHealth::today(); $week = date('Y-m-d', strtotime($today . ' +7 days'));
        $pri = ['URGENT' => 8, 'HIGH' => 4, 'NORMAL' => 0, 'LOW' => -2];
        $out = self::ruleGroups($u, $today, $week);      // tasks made by rules: one line per kind ("3,309 listings suppressed") – never a wall of single lines
        foreach ($m['tasks'] as $t) {
            if (($t['source'] ?? '') === 'RULE') continue;
            $due = $t['due_at'] ? substr((string) $t['due_at'], 0, 10) : null;
            $group = $due && $due < $today ? 'late' : ($due === $today ? 'today' : 'next');
            if ($group === 'next' && $due && $due > $week && ($t['priority'] ?? '') !== 'URGENT') continue;      // only the coming week – the rest is on My tasks
            $out[] = self::line('task', $group, (string) $t['title'], self::taskWhy($t), '#/task/' . $t['id'], 'Open', $due,
                ($group === 'late' ? 100 : ($group === 'today' ? 70 : 30)) + ($pri[$t['priority'] ?? 'NORMAL'] ?? 0), ['ref' => $t['ref'] ?? null]);
        }
        foreach ($m['waiting']['to_approve'] as $t) $out[] = self::line('task_check', 'approve', 'Check: ' . $t['title'], 'Done by ' . (self::userName((int) $t['owner_user_id']) ?: 'someone') . ' – check it and approve or send it back', '#/task/' . $t['id'], 'Check', null, 82);
        foreach ($m['waiting']['stuck_on_me'] as $t) $out[] = self::line('task_stuck', 'approve', 'Waiting for you: ' . $t['title'], (self::userName((int) $t['owner_user_id']) ?: 'Someone') . ' is stuck and needs your answer', '#/task/' . $t['id'], 'Answer', null, 88);
        foreach ($m['waiting']['covering'] as $t) { $due = $t['due_at'] ? substr((string) $t['due_at'], 0, 10) : null;
            $out[] = self::line('task_cover', $due && $due <= $today ? 'today' : 'next', 'Covering: ' . $t['title'], (self::userName((int) $t['owner_user_id']) ?: 'A colleague') . ' is away – you cover', '#/task/' . $t['id'], 'Open', $due, 60); }
        return $out;
    }

    /** His open rule tasks, one line per rule: how many, how late, the rule's own words, a button to that kind on All tasks (where they are done in bulk). A rule with one or two tasks shows them one by one. */
    private static function ruleGroups(object $u, string $today, string $week): array
    {
        $rows = DB::table('tasks as t')->leftJoin('sys_rules as r', fn ($j) => $j->on(DB::raw('r.rule_code COLLATE utf8mb4_unicode_ci'), '=', DB::raw('t.rule_code COLLATE utf8mb4_unicode_ci')))->where('t.owner_user_id', $u->id)->where('t.source', 'RULE')->whereIn('t.status', TaskLists::OPEN)
            ->where(fn ($w) => $w->whereIn('t.fk_id_ent', Context::ents() ?: [0])->orWhere('t.fk_id_ent', 0)->orWhereNull('t.fk_id_ent'))
            ->groupBy('t.rule_code', 'r.name', 'r.priority', 'r.fix_link')->selectRaw("t.rule_code code, r.name, r.priority, r.fix_link, COUNT(*) n, MIN(t.due_at) first_due, SUM(t.due_at IS NOT NULL AND DATE(t.due_at) < ?) late, SUM(t.priority = 'URGENT') urgent, MIN(t.id) one, MIN(t.title) title", [$today])->get();
        $pri = ['URGENT' => 8, 'HIGH' => 4, 'NORMAL' => 0, 'LOW' => -6]; $out = [];
        foreach ($rows as $g) {
            $n = (int) $g->n; $first = $g->first_due ? substr((string) $g->first_due, 0, 10) : null; $late = (int) $g->late;
            $group = $late ? 'late' : ($first === $today ? 'today' : 'next'); if ($group === 'next' && $first && $first > $week && ! (int) $g->urgent) continue;
            $w = ($group === 'late' ? 75 : ($group === 'today' ? 62 : 25)) + ($pri[(string) $g->priority] ?? 0) + ((int) $g->urgent ? 8 : 0) + min(6, (int) floor(log10(max(1, $n))));
            $name = trim((string) ($g->name ?: ucfirst(strtolower(str_replace('_', ' ', (string) $g->code)))));
            if ($n === 1) { $out[] = self::line('task_rule', $group, (string) $g->title, $name . ' · made by the system', '#/task/' . $g->one, 'Open', $first, $w); continue; }
            $fix = str_starts_with((string) $g->fix_link, '#/') ? (string) $g->fix_link : null;
            $out[] = self::line('task_rule', $group, number_format($n) . ' × ' . $name, ($late ? number_format($late) . ' late' . ($late < $n ? ', ' . number_format($n - $late) . ' coming' : '') : 'due from ' . $first) . ' · made by the system – open them together, fix the cause once and they close by themselves',
                '#/tasks?scope=all&chip=open&source=RULE&rule=' . rawurlencode((string) $g->code), 'Open all ' . number_format($n), $first, $w, ['n' => $n, 'more' => $fix]);
        }
        return $out;
    }

    private static function taskWhy(array $t): string
    {
        return implode(' · ', array_filter([$t['linked'] ?? null, $t['source_label'] ?? null, ($t['proof'] ?? '') === 'required' ? 'proof required' : null, ! empty($t['absent']) ? 'owner away' : null]));
    }

    /** Money approvals waiting, only those this person may decide (Owner / Partner always; others within their own limit and right); never his own request. */
    private static function approvals(object $u, int $ent): array
    {
        $role = (string) ($u->role_code ?? ''); if (! in_array($role, ['OWNER', 'PARTNER'], true) && ! Perm::has($u, 'money.approve')) return [];
        $out = [];
        foreach (DB::table('sys_approvals')->where('fk_id_ent', $ent)->where('status', 'PENDING')->orderBy('requested_at')->limit(100)->get() as $a) {
            if ((int) $a->requested_by === (int) $u->id) continue;
            $lim = Approvals::decideLimit($u, (string) $a->action_code, $ent); if ($lim !== null && (float) $a->amount_gbp > $lim) continue;
            $what = self::WHAT[$a->action_code] ?? ucfirst(strtolower(str_replace('_', ' ', (string) $a->action_code)));
            $out[] = self::line('approval', 'approve', $what . ((float) $a->amount_gbp > 0 ? ' · ' . number_format((float) $a->amount_gbp, 2) . ' ' . Fx::base($ent) : ''),
                trim(($a->entity_table ? RecordService::refText((string) $a->entity_table, (int) $a->entity_id ?: null) : '') . ' · asked by ' . (self::userName((int) $a->requested_by) ?: 'someone') . ' on ' . substr((string) $a->requested_at, 0, 10), ' ·'),
                '#/approvals?id=' . $a->id, 'Decide', substr((string) $a->requested_at, 0, 10), 90 + min(9, (int) floor(log10(max(1, (float) $a->amount_gbp)))), ['approval' => (int) $a->id, 'money' => (float) $a->amount_gbp]);
        }
        return $out;
    }

    /** "What to do next" – the decisions with their money; for the roles that decide (Owner, Partner, Manager). */
    private static function decisions(object $u, int $ent): array
    {
        if (! in_array((string) ($u->role_code ?? ''), ['OWNER', 'PARTNER', 'MANAGER'], true)) return [];
        $out = []; $items = Decisions::all($ent)['items'] ?? [];
        /* owner 10-12 (ease): one line per product on Today – "ship it another way" is said INSIDE its order line, not as a second card (the Decisions page keeps both kinds) */
        $pid = fn (array $d) => preg_match('~(?:product=|#/icc/)(\d+)~', (string) ($d['go'] ?? ''), $m) ? (int) $m[1] : 0;
        $ship = []; foreach ($items as $d) if (($d['code'] ?? '') === 'SWITCH_MODE' && ($k = $pid($d))) $ship[$k] = $d;
        $ordered = []; foreach ($items as $d) if (($d['code'] ?? '') === 'ORDER_NOW' && ($k = $pid($d)) && isset($ship[$k])) $ordered[$k] = true;
        $items = array_values(array_filter(array_map(function (array $d) use ($pid, $ship, $ordered) {
            $k = $pid($d);
            if (($d['code'] ?? '') === 'SWITCH_MODE' && isset($ordered[$k])) return null;
            if (($d['code'] ?? '') === 'ORDER_NOW' && isset($ship[$k]) && preg_match('~ by (\w+) instead of (\w+)$~', (string) $ship[$k]['title'], $m)) { $d['why'] = trim(($d['why'] ?? '') . ' · ship by ' . $m[1] . ' instead of ' . $m[2] . ' – ' . $ship[$k]['money'], ' ·'); $d['more'] = $ship[$k]['go']; }
            return $d;
        }, $items)));
        foreach (array_slice($items, 0, 15) as $d)
            $out[] = self::line('decision', 'decide', (string) ($d['title'] ?? $d['label'] ?? 'Decision'), trim(($d['why'] ?? '') . (! empty($d['money']) ? ' · ' . $d['money'] : ''), ' ·'), (string) ($d['go'] ?? '#/decisions'), (string) ($d['go_label'] ?? 'Open'), null,
                55 + min(14, (int) floor(log10(max(1, (float) ($d['amount'] ?? 0)))) * 2), ['money' => (float) ($d['amount'] ?? 0), 'more' => $d['more'] ?? '#/decisions']);
        return $out;
    }

    /** Things shared or filed that wait for their place: his own (the Owner / Manager: everybody's). */
    private static function place(object $u, int $ent): array
    {
        $q = DB::table('mo_intake')->where('fk_id_ent', $ent)->where('status', 'NEW');
        if (! in_array((string) ($u->role_code ?? ''), ['OWNER', 'MANAGER'], true)) $q->where('user_id', $u->id);
        $n = (clone $q)->count(); if (! $n) return [];
        $names = (clone $q)->orderByDesc('id')->limit(3)->pluck('name')->filter()->map(fn ($x) => mb_strimwidth((string) $x, 0, 40, '…'))->all();
        return [self::line('place', 'place', $n . ' thing' . ($n === 1 ? '' : 's') . ' to put in place', implode(' · ', $names) ?: 'shared or filed, waiting for their record', '#/import', 'Put in place', null, 50, ['n' => $n])];
    }

    public static function line(string $kind, string $group, string $title, string $why, string $url, string $button, ?string $due, int $weight, array $extra = []): array
    {
        return ['kind' => $kind, 'group' => $group, 'title' => mb_strimwidth($title, 0, 160, '…'), 'why' => mb_strimwidth($why, 0, 220, '…'), 'url' => $url, 'button' => $button, 'due' => $due, 'weight' => $weight] + $extra;
    }

    private static function userName(int $id): ?string
    {
        static $n = []; if (! $id) return null;
        return $n[$id] ??= (string) (DB::table('t_users')->where('id', $id)->value('display_name') ?: '') ?: null;
    }
}
