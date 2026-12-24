<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Who may approve a task (R-G_CORE-7) and the task score (R-G_CORE-8).
 * - Approve only from DONE, by the assigner, any Partner / Manager (Owner counts as Partner) or a delegate (tm_delegations from = assigner, APPROVE / ALL, today within from–to).
 *   Nobody approves a task he owns – not even a Partner. System tasks (assigned_by = 0) any boss. A RULE task is refused while the problem is still there.
 * - Quality required: EXCELLENT / GOOD / OK / POOR. Approve sets APPROVED, approved_at / by, quality, freezes the score, unblocks waiting tasks (N10) and tells the owner (APPROVED).
 * - Rework (same approvers, a reason): status REWORK, rework_count + 1, owner told (N8).
 * - Score at approval, stored in task_scores + tasks.score, never recalculated:
 *   on_time = max(0, W − per_day × late_days), proof = P when ≥ 1 counting evidence (a voice note does not count), quality = 40/30/20/10, rework = −R × rework_count, clamp 0..100.
 *   Weights and colour bands are settings (tm_settings score_*); a change applies only to tasks approved after it.
 */
class TaskScore
{
    public const QUALITY = ['EXCELLENT' => 'score_q_excellent', 'GOOD' => 'score_q_good', 'OK' => 'score_q_ok', 'POOR' => 'score_q_poor'];
    public const QUALITY_NUM = [1 => 'POOR', 2 => 'OK', 3 => 'GOOD', 4 => 'EXCELLENT'];
    public const BOSS = ['OWNER', 'PARTNER', 'MANAGER'];

    private static function w(string $k): int { return (int) AlertRules::threshold($k); }

    /** The score parts of a task as it stands now (or at $closeDay). */
    public static function parts(object $t, string $quality, ?string $closeDay = null): array
    {
        $close = $closeDay ?? date('Y-m-d'); $due = $t->due_at ? substr((string) $t->due_at, 0, 10) : $close;
        $late = max(0, (int) ((strtotime($close) - strtotime($due)) / 86400));
        $onTime = max(0, self::w('score_on_time') - self::w('score_late_per_day') * $late);
        $proof = DB::table('task_evidence')->where('task_id', $t->id)->where(fn ($w) => $w->whereNull('type')->orWhere('type', '<>', 'VOICE'))->exists() ? self::w('score_proof') : 0;
        $q = self::w(self::QUALITY[$quality] ?? 'score_q_good');
        $rw = -self::w('score_rework') * (int) $t->rework_count;
        $score = max(0, min(100, $onTime + $proof + $q + $rw));
        return ['late_days' => $late, 'on_time' => $onTime, 'proof' => $proof, 'quality' => $q, 'rework' => $rw, 'score' => $score,
            'text' => "on time $onTime + evidence $proof + quality $q" . ($rw ? ' - rework ' . abs($rw) : ''), 'band' => self::band($score)];
    }

    /** good ≥ score_band_good (teal on green), mid ≥ score_band_mid (ochre on cream), else bad (rust on peach). */
    public static function band(float $s): array
    {
        if ($s >= self::w('score_band_good')) return ['band' => 'good', 'fg' => '#0F5E63', 'bg' => '#DDEFE7'];
        if ($s >= self::w('score_band_mid')) return ['band' => 'mid', 'fg' => '#6B4E00', 'bg' => '#FFF4D6'];
        return ['band' => 'bad', 'fg' => '#7C2D12', 'bg' => '#FDEBDD'];
    }

    /** Why this person may not approve / send back this task, or null when he may. */
    public static function refusal(object $t, object $u): ?string
    {
        if ((int) $t->owner_user_id === (int) $u->id) return 'Refused: nobody can approve their own task - not even a Partner.';
        if ($t->status !== 'DONE') return "Refused: only a DONE task can be approved (this one is $t->status).";
        $boss = in_array($u->role_code, self::BOSS, true);
        if ((int) $t->assigned_by_user_id === 0) return $boss ? null : 'Refused: only the person who assigned it, a Partner or a Manager can approve.';
        if ((int) $t->assigned_by_user_id === (int) $u->id || $boss) return null;
        $del = TaskSettings::delegationFor((int) $t->assigned_by_user_id, $u);      // R-G_CORE-17
        return $del ? null : 'Refused: only the person who assigned it, a Partner or a Manager can approve.';
    }

    public static function approve(int $taskId, object $u, $quality, ?string $closeDay = null, bool $system = false): array
    {
        $quality = is_numeric($quality) ? (self::QUALITY_NUM[(int) $quality] ?? null) : strtoupper(trim((string) $quality));
        if (! isset(self::QUALITY[$quality])) throw new \InvalidArgumentException('Choose the quality: Excellent, Good, OK or Poor.');
        return DB::transaction(function () use ($taskId, $u, $quality, $closeDay, $system) {
            $t = DB::table('tasks')->where('id', $taskId)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Task not found.');
            if (! $system) {
                if ($t->source === 'RULE' && ! in_array($t->status, ['DONE', 'APPROVED', 'CANCELLED'], true)) throw new \InvalidArgumentException('Refused: problem still present: ' . $t->title);
                if ($why = self::refusal($t, $u)) throw new \InvalidArgumentException($why);
            }
            $p = self::parts($t, $quality, $closeDay);
            DB::table('tasks')->where('id', $taskId)->update(['status' => 'APPROVED', 'approved_at' => now(), 'approved_by_user_id' => $system ? null : $u->id, 'quality' => $quality, 'score' => $p['score'], 'last_update_at' => now()]);
            DB::table('task_scores')->updateOrInsert(['task_id' => $taskId], ['user_id' => (int) $t->owner_user_id, 'score' => $p['score'], 'on_time_pts' => $p['on_time'], 'evidence_pts' => $p['proof'], 'quality_pts' => $p['quality'], 'rework_pts' => $p['rework'], 'closed_at' => now()]);
            DB::table('task_history')->insert([['task_id' => $taskId, 'at' => now(), 'user_id' => $system ? null : $u->id, 'field' => 'status', 'old_value' => $t->status, 'new_value' => 'APPROVED', 'reason' => 'Quality ' . $quality],
                ['task_id' => $taskId, 'at' => now(), 'user_id' => $system ? null : $u->id, 'field' => 'score', 'old_value' => null, 'new_value' => (string) $p['score'], 'reason' => $p['text']]]);
            Audit::log('tasks', $taskId, 'APPROVE', ['quality' => $quality, 'score' => $p['score']]);
            $ref = 'T-' . str_pad((string) $taskId, 4, '0', STR_PAD_LEFT);
            if ($t->owner_user_id) AlertRules::send('APPROVED', (int) $t->owner_user_id, ['first_name' => self::first((int) $t->owner_user_id), 'task_ref' => $ref, 'title' => $t->title, 'quality' => $quality, 'score' => $p['score'], 'link' => self::link()], $taskId, "AP:$taskId");
            if (! $system && (int) $t->assigned_by_user_id && (int) $t->assigned_by_user_id !== (int) $u->id && TaskSettings::delegationFor((int) $t->assigned_by_user_id, $u))
                DB::table('task_history')->insert(['task_id' => $taskId, 'at' => now(), 'user_id' => $u->id, 'field' => 'approved_by', 'old_value' => null, 'new_value' => (string) $u->id, 'reason' => 'approved on behalf of ' . DB::table('t_users')->where('id', $t->assigned_by_user_id)->value('display_name')]);      // R-G_CORE-17 note
            TaskActions::unblock($taskId, 'approved'); TaskActions::rollUp($taskId); TaskRepeat::onClosed($taskId);      // R-G_CORE-26 the next repeat      // R-G_CORE-11 waiting TODO tasks get N10, R-G_CORE-12 parent roll-up
            return $p + ['message' => "$ref approved – score {$p['score']} ({$p['text']})."];
        });
    }

    public static function rework(int $taskId, object $u, string $reason): array
    {
        return DB::transaction(function () use ($taskId, $u, $reason) {
        $t = DB::table('tasks')->where('id', $taskId)->lockForUpdate()->first() ?? throw new \InvalidArgumentException('Task not found.');
        if ($t->status !== 'DONE') throw new \InvalidArgumentException('Refused: only a DONE task can be sent back.');
        if ($why = self::refusal($t, $u)) throw new \InvalidArgumentException(str_replace('approve', 'send back', $why));
        if (mb_strlen(trim($reason)) < 3) throw new \InvalidArgumentException('Refused: say what needs to be redone.');
        DB::table('tasks')->where('id', $taskId)->update(['status' => 'REWORK', 'rework_count' => (int) $t->rework_count + 1, 'done_at' => null, 'last_update_at' => now()]);
        DB::table('task_history')->insert(['task_id' => $taskId, 'at' => now(), 'user_id' => $u->id, 'field' => 'status', 'old_value' => 'DONE', 'new_value' => 'REWORK', 'reason' => trim($reason)]);
        DB::table('task_comments')->insert(['task_id' => $taskId, 'at' => now(), 'user_id' => $u->id, 'text' => 'REWORK: ' . trim($reason), 'via' => 'APP']);      // R-G_CORE-9
        $ref = 'T-' . str_pad((string) $taskId, 4, '0', STR_PAD_LEFT);
        if ($t->owner_user_id) AlertRules::send('N8', (int) $t->owner_user_id, ['first_name' => self::first((int) $t->owner_user_id), 'task_ref' => $ref, 'title' => $t->title, 'reason' => trim($reason), 'link' => self::link()], $taskId, "N8:$taskId:" . ((int) $t->rework_count + 1));
        return ['message' => "$ref sent back for rework."];
        });
    }

    /** A rule task closed by the system when its problem is gone: scored once with quality GOOD (status stays DONE). */
    /** Owner 10-12 07:56: a finished task of a person whose access card says "Tasks he finishes – no approval" is approved at once. */
    public static function autoIfAllowed(int $taskId): bool
    {
        $t = DB::table('tasks')->where('id', $taskId)->first(); if (! $t || $t->status !== 'DONE' || ! $t->owner_user_id) return false;
        $u = DB::table('t_users')->where('id', $t->owner_user_id)->first(); if (! $u || ! ApprovalSkips::may($u, 'TASK_DONE')) return false;
        try { self::approve($taskId, (object) ['id' => 0], 'GOOD', null, true); DB::table('task_history')->insert(['task_id' => $taskId, 'at' => now(), 'user_id' => null, 'field' => 'status', 'old_value' => 'DONE', 'new_value' => 'APPROVED', 'reason' => 'No approval needed for ' . ($u->display_name ?: $u->login_id) . ' (access card › Approvals)']); return true; } catch (\Throwable $e) { return false; }
    }

    public static function system(int $taskId): void
    {
        $t = DB::table('tasks')->where('id', $taskId)->first(); if (! $t || ! $t->owner_user_id || DB::table('task_scores')->where('task_id', $taskId)->exists()) return;
        $p = self::parts($t, 'GOOD');
        DB::table('task_scores')->insert(['task_id' => $taskId, 'user_id' => (int) $t->owner_user_id, 'score' => $p['score'], 'on_time_pts' => $p['on_time'], 'evidence_pts' => $p['proof'], 'quality_pts' => $p['quality'], 'rework_pts' => $p['rework'], 'closed_at' => now()]);
        DB::table('tasks')->where('id', $taskId)->update(['score' => $p['score'], 'quality' => 'GOOD']);
        DB::table('task_history')->insert(['task_id' => $taskId, 'at' => now(), 'user_id' => null, 'field' => 'score', 'old_value' => null, 'new_value' => (string) $p['score'], 'reason' => $p['text'] . ' (closed by the system)']);
    }

    /** Person score: rounded average of the last 30 × 24 h, with the parts. */
    public static function person(int $userId): array
    {
        $rows = DB::table('task_scores')->where('user_id', $userId)->where('closed_at', '>=', now()->subHours(30 * 24))->get(); $n = $rows->count();
        $avg = $n ? (int) round($rows->avg('score')) : null;
        return ['score' => $avg, 'n' => $n, 'band' => $avg !== null ? self::band($avg) : null,
            'line' => $n ? 'On time ' . $rows->where('on_time_pts', self::w('score_on_time'))->count() . " of $n · Proof " . $rows->where('evidence_pts', '>', 0)->count() . " of $n · Rework " . $rows->where('rework_pts', '<', 0)->count() : 'No approved task in the last 30 days.'];
    }

    private static function first(int $userId): string { $n = (string) DB::table('t_users')->where('id', $userId)->value('display_name'); return strtok($n, ' ') ?: $n; }
    private static function link(): string { return rtrim((string) config('app.url'), '/') . '/#/tasks'; }
}
