<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 19-12 22:12: answer from the phone notification itself (Android / computer) – no need to open the tool.
 * The buttons follow what the message is about (found by itself, not a fixed list):
 *   a sign-in waiting for approval → ✅ Approve · ❌ Refuse
 *   a new task of his → 👍 Got it · ✓ Done
 *   a task done and waiting for his approval → ✅ Approve (good) · Open
 *   an email waiting for him → ✓ Done
 * Each button is a one-time key, only inside the encrypted message to his own phone, for 30 minutes. What it did is written in the history.
 */
class PushActions
{
    public const MINUTES = 30;

    /** The buttons for one bell message of this person: [[action, title, token], …] (at most 2). */
    public static function for(object $n): array
    {
        if ((string) Settings::get('WEB_PUSH_ACTIONS', null, 'ON') === 'OFF') return [];
        $url = (string) ($n->url ?? ''); $uid = (int) $n->user_id; $out = [];
        if (preg_match('/^#\/login-approvals\?r=(\d+)$/', $url, $m) && DB::table('sys_login_requests')->where('id', $m[1])->where('status', 'PENDING')->exists() && SecretLock::realOwner(DB::table('t_users')->where('id', $uid)->first()))
            $out = [['approve', '✅ Approve', 'LOGIN', (int) $m[1]], ['refuse', '❌ Refuse', 'LOGIN', (int) $m[1]]];
        elseif (preg_match('/[?&]req=(\d+)$/', $url, $m) && DB::table('mo_access_requests')->where('id', $m[1])->where('status', 'OPEN')->exists() && Perm::has(DB::table('t_users')->where('id', $uid)->first(), 'admin.permissions'))
            $out = [['day', '✅ Give for 1 day', 'RIGHT', (int) $m[1]], ['no', '❌ No', 'RIGHT', (int) $m[1]]];      // 26-12: a right asked for, answered on the phone
        elseif (! empty($n->task_id) && ($t = DB::table('tasks')->where('id', $n->task_id)->first())) {
            if ((int) $t->owner_user_id === $uid && ! $t->acknowledged_at && ! in_array($t->status, ['DONE', 'APPROVED', 'CANCELLED'], true)) $out = [['ack', '👍 Got it', 'TASK', (int) $t->id], ['done', '✓ Done', 'TASK', (int) $t->id]];
            elseif ((int) $t->owner_user_id === $uid && ! in_array($t->status, ['DONE', 'APPROVED', 'CANCELLED'], true)) $out = [['done', '✓ Done', 'TASK', (int) $t->id]];
            elseif ($t->status === 'DONE' && (int) ($t->assigned_by_user_id ?? 0) === $uid) $out = [['approve', '✅ Approve (good)', 'TASK', (int) $t->id]];
        } elseif (preg_match('/^#\/mail\?open=(\d+)$/', $url, $m) && DB::table('mail_messages')->where('id', $m[1])->whereIn('status', ['NEW', 'TASK', 'WAIT', 'NOTE'])->exists())
            $out = [['done', '✓ Done', 'MAIL', (int) $m[1]]];
        $res = [];
        foreach (array_slice($out, 0, 2) as [$a, $title, $kind, $ref]) {
            $tok = bin2hex(random_bytes(20));
            DB::table('push_actions')->insert(['token_hash' => hash('sha256', $tok), 'user_id' => $uid, 'kind' => $kind, 'ref_id' => $ref, 'action' => $a, 'expires_at' => now()->addMinutes(self::MINUTES), 'created_at' => now()]);
            $res[] = ['action' => $a, 'title' => $title, 'url' => '/push/act/' . $tok];
        }
        return $res;
    }

    private static function right(int $id, bool $day, object $u): string
    {
        if (! Perm::has(DB::table('t_users')->where('id', $u->id)->first(), 'admin.permissions')) throw new \InvalidArgumentException('You may not decide rights.');
        Perm::decide($id, $day, $day ? null : 'Not needed for this work', null, $u, $day ? 24.0 : null); return $day ? 'Given for 1 day ✓' : 'Answered: no ✓';
    }

    /** A button pressed on the phone. Returns the short answer the phone shows. */
    public static function act(string $token): array
    {
        $a = DB::table('push_actions')->where('token_hash', hash('sha256', $token))->first();
        if (! $a || $a->used_at || strtotime((string) $a->expires_at) < time()) return ['ok' => false, 'message' => 'This button has run out – open MoreOrderz.'];
        DB::table('push_actions')->where('id', $a->id)->whereNull('used_at')->update(['used_at' => now()]);
        $u = \App\Models\User::where('id', $a->user_id)->where('f_active', 1)->first(); if (! $u) return ['ok' => false, 'message' => 'Your login is switched off.'];
        Context::set((int) ($u->fk_id_ent ?: 1), (int) $u->id);
        try {
            $msg = match ($a->kind . ':' . $a->action) {
                'LOGIN:approve', 'LOGIN:refuse' => LoginApproval::decide((int) $a->ref_id, $a->action === 'approve', $u, 'PUSH')['message'],
                'RIGHT:day', 'RIGHT:no' => self::right((int) $a->ref_id, $a->action === 'day', $u),
                'TASK:ack' => (string) TaskActions::acknowledge((int) $a->ref_id, $u, 'PHONE'),
                'TASK:done' => (TaskFlow::move((int) $a->ref_id, $u, 'DONE', 'Done from the phone notification', 'PHONE') ? 'Marked done ✓' : ''),
                'TASK:approve' => (TaskScore::approve((int) $a->ref_id, $u, 'GOOD') ? 'Approved ✓' : ''),
                'MAIL:done' => MailIntake::done((int) $a->ref_id, true, 'done from the phone notification')['message'],
                default => throw new \InvalidArgumentException('Unknown button.'),
            };
        } catch (\Throwable $e) { return ['ok' => false, 'message' => mb_strimwidth($e->getMessage(), 0, 140, '…')]; }
        Audit::log('push_actions', (int) $a->id, 'UPDATE', ['phone_button' => $a->kind . ' ' . $a->action . ' #' . $a->ref_id], 'Pressed on the phone notification', (int) ($u->fk_id_ent ?? 0));
        return ['ok' => true, 'message' => $msg ?: 'Done ✓'];
    }
}
