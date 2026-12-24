<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Rule tasks (06C task codes, table sys_rules). A task is opened once per problem (dedupe_key) and closes itself
 * when the problem is gone. Manual tasks use the same table with source MANUAL.
 */
class TaskEngine
{
    /** rule_code => callable(array $event): list of ['key' => [...], 'title' => ..., 'link' => [...]] problems that exist now */
    private static array $checks = [];

    public static function rule(string $code): ?object
    {
        return DB::table('sys_rules')->where('rule_code', $code)->where('f_active', 1)->first();
    }

    /** Open the task of a rule for one problem. Returns the task id (existing or new), or null when the rule is switched off. */
    public static function open(string $ruleCode, array $keyParts, string $title, array $opt = []): ?int
    {
        $rule = self::rule($ruleCode);
        if (! $rule) return null;
        $ent = $opt['ent'] ?? Context::ent() ?? 0;
        $key = $ruleCode . ':' . implode(':', $keyParts);
        $open = DB::table('tasks')->where('dedupe_key', $key)->first();
        if ($open && ! in_array($open->status, ['DONE', 'APPROVED', 'CANCELLED'], true)) return $open->id;
        if (self::pileFull($rule, (int) $ent, $key)) return null;      /* audit 10-12: a sweep rule keeps only pile_cap tasks open; the rest wait in ONE task and open by themselves as these get done */
        $follows = null;      // R-G_CORE-97: a Partner closed it with a reason – quiet for rule_snooze_days, then a new task that links to the closed one
        if ($open && $open->status === 'CANCELLED' && str_contains((string) $open->flags, 'SNOOZED')) {
            if (TaskActions::snoozedUntil($open)) return null;
            DB::table('tasks')->where('id', $open->id)->update(['dedupe_key' => mb_substr($key . '#' . $open->id, 0, 190)]);
            $follows = $open; $open = null;
        }
        [$owner, $note, $step] = TaskOwner::resolve($rule, (int) $ent, $opt);      // owner order (R-G_CORE-94)
        if (! $owner && $ruleCode !== 'SYS_ERROR') EventBus::sysError(['no_owner', $ruleCode], "No task owner found for $ruleCode", "A $ruleCode task was opened but nobody could own it (no role holder and no Owner login).", (int) $ent);      // MR-1508
        $data = [
            'fk_id_ent' => $ent, 'title' => mb_substr($title, 0, 255), 'description' => trim(($opt['description'] ?? '') . ($note ? "\n(Given to the Owner: $note.)" : '')) ?: null,
            'category_id' => $rule->category_id ?: 1, 'owner_user_id' => $owner,
            'priority' => TaskOwner::priority($rule, $opt, (int) $ent),      // P1/P2/P3; URGENT by level, ICC_RED or money at risk above TASK_URGENT_MONEY (IC-9)
            'status' => 'TODO', 'created_at' => now(), 'due_at' => now()->addDays((int) $rule->due_days)->toDateString(),
            'source' => 'RULE', 'rule_code' => $ruleCode, 'dedupe_key' => $key,
            'linked_module' => $opt['module'] ?? null, 'linked_record_id' => $opt['record_id'] ?? null,
            'amount_gbp' => $opt['amount'] ?? null, 'fix_url' => $opt['fix_url'] ?? $rule->fix_link, 'fk_id_event' => $opt['event_id'] ?? null,
            'last_update_at' => now(),
        ];
        if ($open) {   // the same problem came back: reopen the old task instead of a second one
            DB::table('tasks')->where('id', $open->id)->update(['status' => 'TODO', 'done_at' => null, 'due_at' => $data['due_at'], 'last_update_at' => now()]);
            self::history($open->id, 'REOPENED', 'Problem is back');
            return $open->id;
        }
        if ($follows) $data['description'] = trim('Follows ' . TaskFlow::ref((int) $follows->id) . ' (closed with a reason, the problem is still there).' . "\n" . ($data['description'] ?? ''));
        try { $id = DB::table('tasks')->insertGetId($data); }
        catch (\Illuminate\Database\UniqueConstraintViolationException $e) { return (int) (DB::table('tasks')->where('dedupe_key', $data['dedupe_key'])->lockForUpdate()->value('id') ?: throw $e); }      // audit 24-12: somebody else opened the same task in this moment – that one is it
        if ($follows) self::history($id, 'FOLLOWS', 'Follows ' . TaskFlow::ref((int) $follows->id) . ' – closed with a reason, problem still there');
        self::history($id, 'CREATED', "Opened by rule $ruleCode · owner by " . (['given' => 'the caller', 'cycle' => 'the cycle responsible', 'shop' => "the shop's person", 'category' => "the category's default owner", 'role' => 'the role, fewest open tasks', 'owner' => 'nobody found → Owner'][$step] ?? str_replace('record.', 'the record: ', $step)) . ($note ? " ($note)" : ''));
        if ($data['owner_user_id'] && ! TaskFlow::announce((int) $id)) Notify::push((int) $data['owner_user_id'], 'TASK', $data['title'], $data['fix_url'] ?: '#/tasks', (int) $id, true, $data['priority'] === 'URGENT' ? 'NOW' : 'DAY');      // N1 (R-G_CORE-3): bell + WhatsApp by the rule's channels, quiet hours respected unless URGENT
        if ($data['owner_user_id']) Owners::share((int) $id, (int) $data['owner_user_id'], (int) $ent, $data['title'], $data['fix_url'], $data['priority'] === 'URGENT' ? 'NOW' : 'DAY');      // owner 10-12: a task of one Owner – every other Owner watches it and gets the bell
        return $id;
    }

    /** A closing reason that says the task was never the person's to do. */
    public static function neverHis(string $why): bool { return (bool) preg_match('/kept as history|a newer line of the same|no longer due \\(inactive or removed\\)|waits in one task|nothing more is waiting/i', $why); }

    /* ---- the pile guard (audit 10-12) ----
     * A sweep rule (a listing whose status disagrees, a record that is not complete, stock without a cost …) can find thousands of the same problem.
     * Thousands of open tasks help nobody: sys_rules.pile_cap says how many stay open at one time. The rest wait in ONE task
     * "N more waiting · …" and open by themselves as the open ones get done. 0 = no limit (every event rule). */
    private static array $pileOpen = [];
    private static array $pileHeld = [];
    private static bool $pileHook = false;

    private static function pileFull(object $rule, int $ent, string $key): bool
    {
        if (str_contains($key, ':PILE:')) return false;
        $cap = self::pileCap($rule, $ent); if ($cap <= 0) return false;
        $code = (string) $rule->rule_code; $k = $code . '|' . $ent;
        if (! isset(self::$pileOpen[$k])) { self::$pileOpen[$k] = self::pileOpenCount($code, $ent); self::$pileHeld[$k] ??= []; }
        if (! self::$pileHook) { self::$pileHook = true; try { app()->terminating(fn () => self::pilesFlush()); } catch (\Throwable $e) { } }
        if (self::$pileOpen[$k] < $cap) { self::$pileOpen[$k]++; DB::table('task_pile_waiting')->where('dedupe_key', $key)->delete(); return false; }
        self::$pileHeld[$k][$key] = 1;
        return true;
    }

    /** How many of this rule may be open at one time: only rules marked in sys_rules.pile_cap; the number is Settings › Choices TASK_PILE_CAP (0 = no limit). */
    public static function pileCap(object $rule, int $ent): int
    {
        if ((int) ($rule->pile_cap ?? 0) <= 0) return 0;
        try { $c = Choices::get('TASK_PILE_CAP', $ent ?: 1); return $c === null || $c === '' ? (int) $rule->pile_cap : max(0, (int) $c); } catch (\Throwable $e) { return (int) $rule->pile_cap; }
    }

    private static function pileOpenCount(string $code, int $ent): int
    {
        return DB::table('tasks')->where('rule_code', $code)->where('fk_id_ent', $ent)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->where('dedupe_key', 'not like', $code . ':PILE:%')->count();
    }

    /** Write what was held back in this run and bring every touched "N more waiting" line up to date. Runs at the end of a sweep and of the request. */
    public static function pilesFlush(bool $full = false, ?string $prefix = null): void
    {
        $held = self::$pileHeld; self::$pileHeld = []; self::$pileOpen = [];
        foreach ($held as $k => $keys) { [$code, $ent] = explode('|', $k); try { self::pileCheck($code, (int) $ent, array_keys($keys), $full, $prefix); } catch (\Throwable $e) { } }
    }

    /** The end of a sweep of one rule: note the held-back problems (seen now), forget the ones not seen for two days, and set the one task to the count – or take it away when nothing waits. */
    public static function pileCheck(string $code, int $ent, ?array $keys = null, bool $full = true, ?string $prefix = null): void
    {
        $k = $code . '|' . $ent;
        if ($keys === null) { $keys = array_keys(self::$pileHeld[$k] ?? []); unset(self::$pileHeld[$k], self::$pileOpen[$k]); }
        $rule = self::rule($code); $cap = $rule ? self::pileCap($rule, $ent) : 0; $pile = $code . ':PILE:' . $ent;
        if (! $rule || $cap <= 0) { DB::table('task_pile_waiting')->where('rule_code', $code)->where('fk_id_ent', $ent)->delete(); self::close($code, ['PILE', $ent], 'Nothing more is waiting'); return; }
        foreach (array_chunk($keys, 500) as $part) DB::table('task_pile_waiting')->upsert(array_map(fn ($x) => ['rule_code' => $code, 'fk_id_ent' => $ent, 'dedupe_key' => mb_substr((string) $x, 0, 190), 'seen_at' => now()], $part), ['dedupe_key'], ['seen_at']);
        if ($full) DB::table('task_pile_waiting')->where('rule_code', $code)->where('fk_id_ent', $ent)->when($prefix !== null, fn ($q) => $q->where('dedupe_key', 'like', $code . ':' . $prefix . '%'))->whereNotIn('dedupe_key', $keys ?: ['-'])->delete();      /* a whole sweep: what it did not hold back is solved or open now */
        else DB::table('task_pile_waiting')->where('rule_code', $code)->where('fk_id_ent', $ent)->where('seen_at', '<', now()->subDays(2))->delete();
        $n = DB::table('task_pile_waiting')->where('rule_code', $code)->where('fk_id_ent', $ent)->count();
        if ($n <= 0) { if (self::pileOpenCount($code, $ent) < $cap || ! $keys) self::close($code, ['PILE', $ent], 'Nothing more is waiting'); return; }
        $title = mb_substr(number_format($n) . ' more waiting · ' . (trim((string) $rule->name) ?: $code), 0, 255);
        $t = DB::table('tasks')->where('dedupe_key', $pile)->first();
        if (! $t || in_array($t->status, ['DONE', 'APPROVED', 'CANCELLED'], true)) self::open($code, ['PILE', $ent], $title, ['ent' => $ent, 'description' => "Only $cap of this kind stay open at one time, so the list stays readable. Nothing is lost: as the open ones get done, the next ones open by themselves. This line goes away when none is waiting."]);
        DB::table('tasks')->where('dedupe_key', $pile)->update(['title' => $title, 'priority' => 'LOW', 'due_at' => now()->addDays(30)->toDateString()]);      /* a note, not a job: never late */
    }

    /** A rule got a limit (or a smaller one): the tasks above it are taken away without a score and wait in the one task. Returns how many. */
    public static function pileTrim(string $code): int
    {
        $rule = self::rule($code); if (! $rule || (int) ($rule->pile_cap ?? 0) <= 0) return 0;
        $moved = 0; $q = fn () => DB::table('tasks')->where('rule_code', $code)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->where('dedupe_key', 'not like', $code . ':PILE:%');
        foreach ($q()->distinct()->pluck('fk_id_ent') as $ent) {
            $rows = $q()->where('fk_id_ent', $ent)->orderByRaw("CASE status WHEN 'TODO' THEN 1 ELSE 0 END")->orderByRaw("FIELD(priority, 'URGENT', 'HIGH', 'NORMAL', 'LOW')")->orderBy('id')->get(['id', 'dedupe_key'])->all();      /* work already started stays; then the urgent, then the oldest */
            $cap = self::pileCap($rule, (int) $ent); if ($cap <= 0) continue;
            $extra = array_slice($rows, $cap); if (! $extra) continue;
            foreach (array_chunk($extra, 500) as $part) {
                $ids = array_map(fn ($r) => $r->id, $part);
                DB::table('tasks')->whereIn('id', $ids)->update(['status' => 'CANCELLED', 'done_at' => now(), 'last_update_at' => now()]);
                DB::table('task_history')->insert(array_map(fn ($id) => ['task_id' => $id, 'at' => now(), 'user_id' => 0, 'field' => 'status', 'old_value' => null, 'new_value' => 'AUTO_CLOSED', 'reason' => "Waits in one task with the others of its kind (only $cap stay open at one time) – taken away by the system, not counted in anybody's score"], $ids));
            }
            $moved += count($extra);
            self::pileCheck($code, (int) $ent, array_map(fn ($r) => (string) $r->dedupe_key, $extra), false);
        }
        return $moved;
    }

    /** Close the task of a rule when its problem is gone. */
    public static function close(string $ruleCode, array $keyParts, string $why = 'Problem is gone'): bool
    {
        $key = $ruleCode . ':' . implode(':', $keyParts);
        if (($keyParts[0] ?? null) === 'PILE' && $why !== 'Nothing more is waiting') return false;      /* the one "N more waiting" task is closed only by the pile guard, never by a sweep's own closer */
        $t = DB::table('tasks')->where('dedupe_key', $key)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->first();
        if (! $t) {      /* owner 10-12 07:56: done by a person and the system now SEES the problem is gone – approved by itself, nobody has to press Approve */
            $d = DB::table('tasks')->where('dedupe_key', $key)->where('status', 'DONE')->whereNull('approved_at')->first();
            if (! $d) return false;
            try { TaskScore::approve((int) $d->id, (object) ['id' => 0], 'GOOD', null, true); self::history((int) $d->id, 'AUTO_APPROVED', 'The system checked it: ' . $why); return true; } catch (\Throwable $e) { return false; }
        }
        if (self::neverHis($why)) {      /* owner 10-12 (ease): the task should never have stood (history, a newer line counts, the record is gone) – it is taken away, not "done late": no score, nothing to approve */
            DB::table('tasks')->where('id', $t->id)->update(['status' => 'CANCELLED', 'done_at' => now(), 'last_update_at' => now()]);
            self::history($t->id, 'AUTO_CLOSED', $why . ' – taken away by the system, not counted in anybody\'s score');
            return true;
        }
        DB::table('tasks')->where('id', $t->id)->update(['status' => 'DONE', 'done_at' => now(), 'last_update_at' => now()]);
        self::history($t->id, 'AUTO_CLOSED', $why);
        TaskScore::system((int) $t->id);      // closed by the system: scored as GOOD (R-G_CORE-8 / 25)
        TaskScore::autoIfAllowed((int) $t->id);      // owner 10-12 07:56: no approval for this person
        return true;
    }

    public static function isOpen(string $ruleCode, array $keyParts): bool
    {
        return DB::table('tasks')->where('dedupe_key', $ruleCode . ':' . implode(':', $keyParts))->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->exists();
    }

    /** A module registers how to find the problems of a rule. sync() opens what exists and closes what is gone. */
    public static function check(string $ruleCode, callable $fn): void
    {
        self::$checks[$ruleCode] = $fn;
    }

    /** Run one rule check: $problems = list of ['key'=>[..],'title'=>..] ; anything open under $scopeKey that is not in the list closes. */
    public static function sync(string $ruleCode, array $problems, ?string $scopePrefix = null, ?int $ent = null): array
    {
        $opened = 0;
        $keys = [];
        foreach ($problems as $p) $keys[] = $ruleCode . ':' . implode(':', $p['key']);
        /* audit 10-12: what is gone closes FIRST, so a rule with a pile limit has room for the waiting ones in the same run */
        $q = DB::table('tasks')->where('rule_code', $ruleCode)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->whereNotIn('dedupe_key', $keys ?: ['-'])->where('dedupe_key', 'not like', $ruleCode . ':PILE:%');
        if ($scopePrefix !== null) $q->where('dedupe_key', 'like', $ruleCode . ':' . $scopePrefix . '%');
        if ($ent) $q->where('fk_id_ent', $ent);
        $closed = 0;
        foreach ($q->get(['id']) as $t) {
            DB::table('tasks')->where('id', $t->id)->update(['status' => 'DONE', 'done_at' => now(), 'last_update_at' => now()]);
            self::history($t->id, 'AUTO_CLOSED', 'Problem is gone');
            TaskScore::system((int) $t->id);
            $closed++;
        }
        foreach ($problems as $p) {
            $before = self::isOpen($ruleCode, $p['key']);
            self::open($ruleCode, $p['key'], $p['title'], ($p['opt'] ?? []) + ['ent' => $ent]);
            $opened += $before ? 0 : 1;
        }
        self::pileCheck($ruleCode, (int) ($ent ?? Context::ent() ?? 0), null, true, $scopePrefix);      /* a scoped sweep (sale: / audit:) only answers for its own part */
        return ['opened' => $opened, 'closed' => $closed];
    }

    /** After every event: run the registered checks of rules triggered by it. */
    public static function onEvent(array $event): void
    {
        $codes = DB::table('sys_rules')->where('f_active', 1)->where('trigger_event', $event['code'])->pluck('rule_code');
        foreach ($codes as $code) {
            if (isset(self::$checks[$code])) (self::$checks[$code])($event);
        }
    }

    /** P1 → HIGH, P2 → NORMAL, P3 → LOW (IC-9); the plain words stay as they are. */
    public static function priorityOf(string $p): string { $p = strtoupper(trim($p)); return ['P1' => 'HIGH', 'P2' => 'NORMAL', 'P3' => 'LOW'][$p] ?? (in_array($p, ['URGENT', 'HIGH', 'NORMAL', 'LOW'], true) ? $p : 'NORMAL'); }

    /** The active, non-absent person of a role with the fewest open tasks (kept for callers; see TaskOwner). */
    public static function fewestOpen(string $role, int $ent): int { return TaskOwner::fewestOpen($role, $ent); }

    private static function history(int $taskId, string $action, string $note): void
    {
        DB::table('task_history')->insert(['task_id' => $taskId, 'at' => now(), 'user_id' => Context::userId() ?? 0, 'field' => 'status', 'old_value' => null, 'new_value' => $action, 'reason' => $note]);
    }

    public static function reset(): void
    {
        self::$checks = []; self::$pileOpen = []; self::$pileHeld = [];
    }
}
