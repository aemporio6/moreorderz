<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 24-12 17:05 ("yes"): a heap of old tasks the tool made by itself becomes ONE line per kind and person, with a new date – nothing is deleted.
 * Who goes in: made by a rule, not started, no comment, no proof, not URGENT, late by more than TASK_LATE_LINE_DAYS days; and at least MIN of the same kind lie with the same person
 * (or the line of that kind is already there). The tasks stay open for the tool itself (status IN_LINE): it still closes each one when its problem is gone, and never makes it twice.
 * They leave the lists, the board, the counts and the reminders; the line shows them all, each can be taken out again.
 */
class TaskLateLine
{
    public const RULE = 'TASK_LATE_LINE';
    public const MIN = 5;
    /** Work with goods or money in the hand always stands alone. */
    public const ALONE = ['TASK_LATE_LINE', 'WH_PUTAWAY_WAITING', 'WH_PARCEL_LOST', 'WH_REPLEN', 'PAY_APPROVE', 'PAY_TO_PAY', 'SRC_PAY_DUE', 'FIN_LOAN_DUE', 'MAIL_MONEY'];
    public const NEW_DATE_DAYS = 30;

    public static function days(): int { return max(0, (int) (Choices::get('TASK_LATE_LINE_DAYS', 1) ?? 7)); }

    private static function late(string $today): \Illuminate\Database\Query\Builder
    {
        return DB::table('tasks as t')->where('t.source', 'RULE')->where('t.status', 'TODO')->where('t.priority', '<>', 'URGENT')->whereNotNull('t.rule_code')->whereNotIn('t.rule_code', self::ALONE)->whereNotNull('t.owner_user_id')
            ->where('t.dedupe_key', 'not like', '%:PILE:%')->whereNull('t.parent_task_id')->where('t.due_at', '<', date('Y-m-d', strtotime("$today -" . self::days() . ' days')))
            ->whereNotExists(fn ($q) => $q->from('task_comments as c')->whereColumn('c.task_id', 't.id'))->whereNotExists(fn ($q) => $q->from('task_evidence as e')->whereColumn('e.task_id', 't.id'));
    }

    /** Every night: old ones go into the line of their kind, the lines count again, an empty line goes away. */
    public static function sweep(?string $today = null): array
    {
        $today ??= date('Y-m-d'); $in = 0; $lines = 0;
        if (self::days() > 0) foreach (self::late($today)->groupBy('t.rule_code', 't.fk_id_ent', 't.owner_user_id')->selectRaw('t.rule_code, t.fk_id_ent, t.owner_user_id, COUNT(*) n')->get() as $g) {
            $key = [(string) $g->rule_code, (int) $g->fk_id_ent, (int) $g->owner_user_id]; $has = TaskEngine::isOpen(self::RULE, $key); if (! $has && (int) $g->n < self::MIN) continue;
            $in += DB::transaction(function () use ($g, $key, $today) {
                $ids = self::late($today)->where('t.rule_code', $g->rule_code)->where('t.fk_id_ent', $g->fk_id_ent)->where('t.owner_user_id', $g->owner_user_id)->lockForUpdate()->pluck('t.id')->all(); if (! $ids) return 0;
                $rule = DB::table('sys_rules')->where('rule_code', $g->rule_code)->first();
                $line = TaskEngine::open(self::RULE, $key, 'Old tasks in one line', ['ent' => (int) $g->fk_id_ent, 'owner_user_id' => (int) $g->owner_user_id, 'fix_url' => $rule->fix_link ?? null]); if (! $line) return 0;
                foreach (array_chunk($ids, 500) as $part) {
                    $old = DB::table('tasks')->whereIn('id', $part)->pluck('due_at', 'id'); DB::table('tasks')->whereIn('id', $part)->update(['status' => 'IN_LINE', 'fk_id_line' => $line, 'due_at' => date('Y-m-d', strtotime("$today +" . self::NEW_DATE_DAYS . ' days')), 'last_update_at' => now()]);
                    DB::table('task_history')->insert(array_map(fn ($id) => ['task_id' => $id, 'at' => now(), 'user_id' => 0, 'field' => 'status', 'old_value' => 'TODO', 'new_value' => 'IN_LINE', 'reason' => 'Late since ' . substr((string) $old[$id], 0, 10) . ' – stands in one line with the others of its kind (' . TaskFlow::ref($line) . '), with a new date. Nothing is deleted.'], $part));
                }
                return count($ids);
            });
        }
        foreach (DB::table('tasks')->where('rule_code', self::RULE)->whereNotIn('status', ['APPROVED', 'CANCELLED'])->get(['id', 'dedupe_key', 'status', 'due_at']) as $l) {
            $n = self::count((int) $l->id); if (! $n) { TaskEngine::close(self::RULE, array_slice(explode(':', (string) $l->dedupe_key), 1), 'Nothing more is waiting'); continue; }
            $lines++; $code = explode(':', (string) $l->dedupe_key)[1] ?? ''; $name = trim((string) DB::table('sys_rules')->where('rule_code', $code)->value('name')) ?: $code;
            // a tax or company filing has its own date by law, a mail may be a warning: such a line stays HIGH
            DB::table('tasks')->where('id', $l->id)->update(['title' => mb_substr("$n old tasks in one line · $name", 0, 255), 'evidence_required' => 0, 'priority' => preg_match('/^(ACC|TAX|MAIL)_/', $code) ? 'HIGH' : 'LOW', 'description' => 'Old tasks of one kind that nobody started. Open this line to see each one; press "Take out" to work on one alone. The tool closes each by itself when its problem is gone.']
                + ($l->status === 'DONE' ? ['status' => 'TODO', 'done_at' => null] : []));      // ticked as done while problems are still there: it stays open
        }
        return ['in' => $in, 'lines' => $lines];
    }

    public static function count(int $line): int { return DB::table('tasks')->where('fk_id_line', $line)->where('status', 'IN_LINE')->count(); }

    /** The tasks of a line, for its page. */
    public static function rows(int $line): array
    {
        return DB::table('tasks')->where('fk_id_line', $line)->where('status', 'IN_LINE')->orderBy('created_at')->limit(300)->get(['id', 'title', 'priority', 'created_at', 'fix_url'])
            ->map(fn ($t) => ['id' => (int) $t->id, 'ref' => TaskFlow::ref((int) $t->id), 'title' => $t->title, 'priority' => $t->priority, 'since' => substr((string) $t->created_at, 0, 10), 'fix_url' => $t->fix_url])->all();
    }

    /** One task (or every task of a line) becomes a task of its own again, due in a week. */
    public static function takeOut(int $id, object $u): array
    {
        $t = DB::table('tasks')->where('id', $id)->first() ?? throw new \InvalidArgumentException('Task not found.');
        if (! TaskVisibility::apply(DB::table('tasks as t'), $u)->where('t.id', $id)->exists()) throw new \InvalidArgumentException('Task not found.');
        $q = $t->rule_code === self::RULE ? DB::table('tasks')->where('fk_id_line', $id)->where('status', 'IN_LINE') : DB::table('tasks')->where('id', $id)->where('status', 'IN_LINE');
        $ids = $q->pluck('id')->all(); if (! $ids) throw new \InvalidArgumentException('This task does not stand in a line.');
        DB::table('tasks')->whereIn('id', $ids)->update(['status' => 'TODO', 'fk_id_line' => null, 'due_at' => date('Y-m-d', strtotime('+7 days')), 'last_update_at' => now()]);
        DB::table('task_history')->insert(array_map(fn ($x) => ['task_id' => $x, 'at' => now(), 'user_id' => (int) $u->id, 'field' => 'status', 'old_value' => 'IN_LINE', 'new_value' => 'TODO', 'reason' => 'Taken out of the line – a task of its own again, due in 7 days'], $ids));
        if ($t->fk_id_line ?? null) DB::table('tasks')->where('id', $t->fk_id_line)->update(['last_update_at' => now()]);
        return ['taken' => count($ids), 'message' => count($ids) === 1 ? 'A task of its own again – due in 7 days.' : count($ids) . ' tasks stand alone again – due in 7 days.'];
    }
}
