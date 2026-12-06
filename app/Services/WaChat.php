<?php

namespace App\Services;

use App\Services\Connect\Messenger;
use Illuminate\Support\Facades\DB;

/**
 * Owner 06-12 20:38: a small WhatsApp chat window for every team member with a number – right where his name is.
 * Meta's rule (free messages only): after HIS last message there is a 24-hour window. Inside it we may write as much as we like, free.
 * Outside it nothing free can be sent – he has to write first (or a paid, approved template). The window shows how long it stays open.
 */
class WaChat
{
    public const WINDOW_HOURS = 24;

    public static function window(int $accountId): array
    {
        $last = DB::table('wa_inbound')->where('fk_id_account', $accountId)->max('received_at');
        $until = $last ? now()->parse((string) $last)->addHours(self::WINDOW_HOURS) : null;
        $open = $until && $until->isFuture();
        $mins = $open ? (int) now()->diffInMinutes($until) : 0;
        return ['open' => $open, 'last_in' => $last, 'until' => $until?->format('Y-m-d H:i:s'), 'minutes_left' => $mins,
            'text' => $open ? 'Open for ' . intdiv($mins, 60) . ' h ' . ($mins % 60) . ' min more – write as much as you like, free.'
                : ($last ? 'Closed – his last message was more than 24 hours ago. He has to write first (WhatsApp\'s rule for free messages).' : 'Closed – he has never written to the MoreOrderz number. Ask him to send "Hi" to it once.')];
    }

    /** The conversation: what we sent him on WhatsApp and what he wrote, oldest first (last 120). */
    public static function thread(int $accountId): array
    {
        $p = DB::table('t_account')->where('id', $accountId)->first(['id', 'first_name', 'sur_name', 'whatsapp_number']) ?? throw new \InvalidArgumentException('Person not found.');
        $out = DB::table('tm_messages')->where('fk_id_account', $accountId)->where('channel', 'WHATSAPP')->where('direction', 'OUT')->whereNotIn('status', ['IGNORED'])
            ->orderByDesc('id')->limit(120)->get(['id', 'text', 'status', 'created_at', 'sent_at', 'delivered_at', 'read_at', 'error', 'held'])
            ->map(fn ($m) => ['id' => 'o' . $m->id, 'dir' => 'out', 'text' => (string) $m->text, 'at' => (string) ($m->sent_at ?: $m->created_at), 'status' => (int) $m->held ? 'WAITING' : $m->status, 'error' => $m->error]);
        $in = DB::table('wa_inbound')->where('fk_id_account', $accountId)->orderByDesc('id')->limit(120)->get(['id', 'body', 'received_at'])
            ->map(fn ($m) => ['id' => 'i' . $m->id, 'n' => (int) $m->id, 'dir' => 'in', 'text' => (string) $m->body, 'at' => (string) $m->received_at]);
        $all = $out->concat($in)->sortBy('at')->values()->slice(-120)->values()->all();
        return ['person' => ['id' => (int) $p->id, 'name' => trim($p->first_name . ' ' . $p->sur_name), 'phone' => $p->whatsapp_number], 'messages' => $all, 'window' => self::window($accountId),
            'connected' => (bool) Messenger::waConnection(1), 'rule' => 'WhatsApp: after his last message you may write freely for 24 hours (free, no limit on the number of messages). After that he has to write first.'];
    }

    /** Send inside the window (free); outside it is refused with the reason. */
    public static function send(int $ent, int $accountId, string $text, object $by): array
    {
        $text = trim($text); if ($text === '') throw new \InvalidArgumentException('Write a message first.');
        $p = DB::table('t_account')->where('id', $accountId)->first(['id', 'whatsapp_number']) ?? throw new \InvalidArgumentException('Person not found.');
        if (! $p->whatsapp_number) throw new \InvalidArgumentException('No WhatsApp number on his record.');
        $w = self::window($accountId); if (! $w['open']) throw new \InvalidArgumentException($w['text']);
        if (! Messenger::waConnection($ent)) throw new \InvalidArgumentException('WhatsApp is not connected (System › API connections).');
        $id = Messenger::queueText($ent, $accountId, (string) $p->whatsapp_number, mb_substr($text, 0, 4000), 't_account', $accountId);
        DB::table('tm_messages')->where('id', $id)->update(['user_id' => null, 'note' => 'Written by ' . ($by->display_name ?? 'a user') . ' in the chat window']);
        TmQueue::dispatch(20);
        $m = DB::table('tm_messages')->where('id', $id)->first(['status', 'error']);
        return ['ok' => $m->status !== 'FAILED', 'status' => $m->status, 'error' => $m->error] + self::thread($accountId);
    }

    /** New messages from team members since $after (wa_inbound id) – the little pop-up. */
    public static function fresh(int $after): array
    {
        $rows = DB::table('wa_inbound as w')->join('t_account as a', 'a.id', '=', 'w.fk_id_account')->where('w.id', '>', $after)->whereNotNull('w.fk_id_account')
            ->orderBy('w.id')->limit(20)->get(['w.id', 'w.fk_id_account', 'w.body', 'w.received_at', 'a.first_name', 'a.sur_name']);
        return ['last' => (int) (DB::table('wa_inbound')->max('id') ?? 0), 'items' => $rows->map(fn ($r) => ['id' => (int) $r->id, 'account_id' => (int) $r->fk_id_account, 'name' => trim($r->first_name . ' ' . $r->sur_name), 'text' => mb_substr((string) $r->body, 0, 140), 'at' => (string) $r->received_at])->all()];
    }
}
