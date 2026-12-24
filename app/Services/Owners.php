<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 10-12 06:25: "jahan sirf Owner se poocha jata hai aur sirf Sheikh Sahab set hain, wahan Ahmad Sheikh bhi" –
 * every Owner login counts as the Owner. A task, approval or bell that falls to "the Owner" goes to the Owner with the
 * fewest open tasks, and every other Owner watches it and gets the bell too. Nothing names one Owner by hand.
 */
class Owners
{
    /** Every active Owner login (no custom role), for this company or for all. */
    public static function ids(?int $ent = null): array
    {
        return DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->whereNull('custom_role')
            ->when($ent, fn ($q) => $q->where(fn ($w) => $w->where('fk_id_ent', $ent)->orWhereNull('fk_id_ent')->orWhere('fk_id_ent', 0)))
            ->orderBy('id')->pluck('id')->map(fn ($x) => (int) $x)->all() ?: DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->orderBy('id')->pluck('id')->map(fn ($x) => (int) $x)->all();
    }

    /** The Owner who takes a task that falls to "the Owner": fewest open tasks, not away; else the first Owner. */
    public static function pick(int $ent): int
    {
        return TaskOwner::fewestOpen('OWNER', $ent) ?: (self::ids($ent)[0] ?? 0);
    }

    public static function is(int $userId): bool
    {
        return $userId > 0 && DB::table('t_users')->where('id', $userId)->where('role_code', 'OWNER')->exists();
    }

    /** A task given to an Owner: the other Owners watch it and get the same bell. Returns how many were added. */
    public static function share(int $taskId, int $ownerId, int $ent, string $title, ?string $url, string $level = 'NOW'): int
    {
        if (! self::is($ownerId)) return 0; $n = 0;
        foreach (self::ids($ent) as $o) { if ($o === $ownerId) continue;
            DB::table('task_watchers')->insertOrIgnore(['task_id' => $taskId, 'user_id' => $o]);
            try { Notify::push($o, 'TASK', $title, $url ?: '#/tasks', $taskId, true, $level); } catch (\Throwable $e) {}
            $n++; }
        return $n;
    }
}
