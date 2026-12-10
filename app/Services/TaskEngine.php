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
        $id = DB::table('tasks')->insertGetId($data);
        if ($follows) self::history($id, 'FOLLOWS', 'Follows ' . TaskFlow::ref((int) $follows->id) . ' – closed with a reason, problem still there');
        self::history($id, 'CREATED', "Opened by rule $ruleCode · owner by " . (['given' => 'the caller', 'cycle' => 'the cycle responsible', 'shop' => "the shop's person", 'category' => "the category's default owner", 'role' => 'the role, fewest open tasks', 'owner' => 'nobody found → Owner'][$step] ?? str_replace('record.', 'the record: ', $step)) . ($note ? " ($note)" : ''));
        if ($data['owner_user_id'] && ! TaskFlow::announce((int) $id)) Notify::push((int) $data['owner_user_id'], 'TASK', $data['title'], $data['fix_url'] ?: '#/tasks', (int) $id);      // N1 (R-G_CORE-3): bell + WhatsApp by the rule's channels, quiet hours respected unless URGENT
        if ($data['owner_user_id']) Owners::share((int) $id, (int) $data['owner_user_id'], (int) $ent, $data['title'], $data['fix_url']);      // owner 10-12: a task of one Owner – every other Owner watches it and gets the bell
        return $id;
    }

    /** A closing reason that says the task was never the person's to do. */
    public static function neverHis(string $why): bool { return (bool) preg_match('/kept as history|a newer line of the same|no longer due \\(inactive or removed\\)/i', $why); }

    /** Close the task of a rule when its problem is gone. */
    public static function close(string $ruleCode, array $keyParts, string $why = 'Problem is gone'): bool
    {
        $key = $ruleCode . ':' . implode(':', $keyParts);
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
        foreach ($problems as $p) {
            $keys[] = $ruleCode . ':' . implode(':', $p['key']);
            $before = self::isOpen($ruleCode, $p['key']);
            self::open($ruleCode, $p['key'], $p['title'], ($p['opt'] ?? []) + ['ent' => $ent]);
            $opened += $before ? 0 : 1;
        }
        $q = DB::table('tasks')->where('rule_code', $ruleCode)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED'])->whereNotIn('dedupe_key', $keys ?: ['-']);
        if ($scopePrefix !== null) $q->where('dedupe_key', 'like', $ruleCode . ':' . $scopePrefix . '%');
        if ($ent) $q->where('fk_id_ent', $ent);
        $closed = 0;
        foreach ($q->get(['id']) as $t) {
            DB::table('tasks')->where('id', $t->id)->update(['status' => 'DONE', 'done_at' => now(), 'last_update_at' => now()]);
            self::history($t->id, 'AUTO_CLOSED', 'Problem is gone');
            TaskScore::system((int) $t->id);
            $closed++;
        }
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
        self::$checks = [];
    }
}
