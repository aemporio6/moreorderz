<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** The bell: short in-app messages for one person (tm_notifications). Types: TASK, APPROVAL, FINANCE, IMPORT, ACCESS, SYSTEM. */
class Notify
{
    public const TYPES = ['TASK' => 'Tasks', 'APPROVAL' => 'Approvals', 'FINANCE' => 'Finance', 'IMPORT' => 'Imports', 'ACCESS' => 'Rights', 'DUE' => 'Due dates', 'SYSTEM' => 'System'];

    /** Owner 24-12 18:17: these come as ONE line a day per kind ("12 tasks are late"), never one line per task. code => [one, many, where] */
    public const LINES = [
        'N1' => ['new task found by the tool', 'new tasks found by the tool', '#/tasks'], 'N2' => ['task was given and not seen yet', 'tasks were given and not seen yet', '#/tasks?scope=all'],
        'N3' => ['task is due tomorrow', 'tasks are due tomorrow', '#/tasks'], 'N5' => ['task is late', 'tasks are late', '#/tasks?scope=all&chip=late'],
        'N7' => ['task is done and waits for your approval', 'tasks are done and wait for your approval', '#/tasks?scope=to_approve'], 'N12' => ['task had no update for a while', 'tasks had no update for a while', '#/tasks'],
    ];

    /**
     * The bell. $log: also one INAPP row of the one message queue (R-G_CORE-46) – AlertRules writes its own row and passes false.
     * $level (owner 24-12 18:17): NOW = it needs the person – it pops up on the phone and at the top of the open tool; DAY = it can wait – only a line in
     * the bell, and the same words are not said again for 30 days. $line = a code of LINES: all of one kind and day stand in one line that counts up.
     */
    public static function push(int $userId, string $type, string $text, ?string $url = null, ?int $taskId = null, bool $log = true, string $level = 'NOW', ?string $line = null): void
    {
        if ($userId <= 0 || trim($text) === '') return;
        $text = mb_substr($text, 0, 500); $day = $level === 'DAY';
        if ($day && $line === null && DB::table('tm_notifications')->where('user_id', $userId)->where('created_at', '>=', now()->subDays(30))->where('text', $text)->exists()) return;
        if ($line !== null && isset(self::LINES[$line])) { self::line($userId, $type, $line, $text, $url, $taskId); return; }
        if ($log) DB::table('tm_messages')->insertOrIgnore(['user_id' => $userId, 'task_id' => $taskId, 'rule_code' => 'BELL_' . (isset(self::TYPES[$type]) ? $type : 'SYSTEM'), 'channel' => 'INAPP', 'direction' => 'OUT',
            'text' => mb_substr($text, 0, 500), 'event_key' => 'BELL:' . bin2hex(random_bytes(10)), 'status' => 'SENT', 'sent_at' => now(), 'retry_count' => 0, 'created_at' => now(),
            'fk_id_ent' => (int) (DB::table('t_users')->where('id', $userId)->value('fk_id_ent') ?? 0)]);
        DB::table('tm_notifications')->insert(['user_id' => $userId, 'task_id' => $taskId, 'type' => isset(self::TYPES[$type]) ? $type : 'SYSTEM', 'text' => mb_substr($text, 0, 500), 'url' => $url ? mb_substr($url, 0, 255) : null, 'level' => $day ? 'DAY' : 'NOW', 'created_at' => now()]);
    }

    /** One line per kind and day; the line of an earlier day is read, so the bell never fills with yesterday's. */
    private static function line(int $userId, string $type, string $code, string $text, ?string $url, ?int $taskId): void
    {
        $grp = $code . ':' . now()->format('Ymd'); $q = fn () => DB::table('tm_notifications')->where('user_id', $userId);
        if ($r = $q()->where('grp', $grp)->first()) {
            $n = (int) $r->n + 1; [, $many, $where] = self::LINES[$code];
            DB::table('tm_notifications')->where('id', $r->id)->update(['n' => $n, 'text' => "$n $many", 'url' => $where, 'task_id' => null]); return;
        }
        $q()->where('grp', 'like', $code . ':%')->whereNull('read_at')->update(['read_at' => now()]);
        DB::table('tm_notifications')->insert(['user_id' => $userId, 'task_id' => $taskId, 'type' => isset(self::TYPES[$type]) ? $type : 'SYSTEM', 'text' => $text, 'url' => $url ? mb_substr($url, 0, 255) : null, 'level' => 'DAY', 'grp' => $grp, 'n' => 1, 'created_at' => now()]);
    }

    /** To everyone who holds a right (for example: who may approve). Never to the person who caused it. */
    public static function toRight(string $right, string $type, string $text, ?string $url = null, ?int $exceptUser = null, string $level = 'NOW'): int
    {
        $n = 0;
        foreach (\App\Models\User::where('f_active', 1)->get() as $u) { if ((int) $u->id === (int) $exceptUser || ! Perm::has($u, $right)) continue; self::push((int) $u->id, $type, $text, $url, null, true, $level); $n++; }
        return $n;
    }

    public static function bell(object $u): array
    {
        // the red number = what needs him now (and his own open tasks); what can wait is counted inside the list only. A line without a level is from before 24-12: it can wait.
        $unread = DB::table('tm_notifications')->where('user_id', $u->id)->whereNull('read_at')->count(); $now = $unread ? DB::table('tm_notifications')->where('user_id', $u->id)->whereNull('read_at')->where('level', 'NOW')->count() : 0;
        $tasks = DB::table('tasks')->where('owner_user_id', $u->id)->whereNotIn('status', ['DONE', 'APPROVED', 'CANCELLED', 'IN_LINE'])->count();
        $items = DB::table('tm_notifications')->where('user_id', $u->id)->orderByRaw("(read_at IS NULL AND level = 'NOW') DESC")->orderByDesc('id')->limit(10)->get()->map(fn ($n) => ['id' => $n->id, 'type' => $n->type, 'group' => self::TYPES[$n->type] ?? 'System', 'text' => $n->text, 'url' => $n->url ?: '#/tasks', 'unread' => $n->read_at === null, 'level' => $n->level ?: 'DAY', 'at' => (string) $n->created_at])->all();
        $total = $now + $tasks;
        return ['badge' => $total > 99 ? '99+' : (string) $total, 'count' => $total, 'unread' => $unread, 'now' => $now, 'open_tasks' => $tasks, 'items' => $items];
    }

    public static function read(object $u, ?int $id): array
    {
        DB::table('tm_notifications')->where('user_id', $u->id)->whereNull('read_at')->when($id, fn ($q) => $q->where('id', $id))->update(['read_at' => now()]);
        return self::bell($u);
    }
}
