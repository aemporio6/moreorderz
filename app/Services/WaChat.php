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

    /** Owner 06-12 20:44: the window is closed – ask him to open it, free: an e-mail (and the bell) with a one-tap "Open chat" link to the MoreOrderz number,
     *  and the same words for the Owner to send from his own WhatsApp. When he taps and sends "Hi", the 24 hours start and the chat is live. */
    public static function knock(int $ent, int $accountId, object $by): array
    {
        $p = DB::table('t_account')->where('id', $accountId)->first(['id', 'first_name', 'sur_name', 'whatsapp_number']) ?? throw new \InvalidArgumentException('Person not found.');
        $biz = preg_replace('/\D/', '', (string) Settings::get('WA_BUSINESS_NUMBER', $ent ?: 1, ''));
        if ($biz === '') throw new \InvalidArgumentException('The MoreOrderz WhatsApp number is not set (setting WA_BUSINESS_NUMBER).');
        $name = trim($p->first_name . ' ' . $p->sur_name); $from = trim((string) ($by->display_name ?? 'MoreOrderz'));
        $open = 'https://wa.me/' . $biz . '?text=' . rawurlencode('Hi MoreOrderz');
        $text = "Hello $name, $from would like to chat with you on MoreOrderz.\nTap to open the chat and press Send: $open\n\nKind regards, MoreOrderz";
        $done = [];
        if ($mail = Messenger::emailOf($accountId, true)) { if (Messenger::emailReady($ent)) { Messenger::queueEmail($ent, $accountId, $mail, "$from would like to chat with you", $text, null, 'WA_KNOCK', 't_account', $accountId); $done[] = 'e-mail'; } }
        foreach (DB::table('t_users')->where('fk_id_account', $accountId)->where('f_active', 1)->pluck('id') as $uid) { Notify::push((int) $uid, 'SYSTEM', "$from would like to chat with you on WhatsApp – tap the link in your e-mail or send \"Hi\" to +$biz"); $done[] = 'bell'; }
        Audit::log('t_account', $accountId, 'UPDATE', ['wa_knock' => [null, implode(',', array_unique($done)) ?: 'owner WhatsApp only']], 'Asked to open the WhatsApp chat', $ent);
        return ['sent' => array_values(array_unique($done)), 'text' => $text, 'phone' => preg_replace('/\D/', '', (string) $p->whatsapp_number) ?: null,
            'message' => ($done ? 'Asked by ' . implode(' and ', array_unique($done)) . '. ' : '') . 'Send it from your own WhatsApp too – it reaches him at once. When he presses Send, the chat opens here by itself.'];
    }

    /** The dashboard: who wrote / was written to on WhatsApp in the last $hours – one line per person (first, last, how many); the words only when 1–2 messages. */
    public static function summary(int $hours = 24): array
    {
        $since = now()->subHours(max(1, min(24 * 14, $hours)));
        $in = DB::table('wa_inbound')->whereNotNull('fk_id_account')->where('received_at', '>=', $since)->get(['fk_id_account as a', 'body as t', 'received_at as at'])->map(fn ($r) => (array) $r + ['d' => 'in']);
        $out = DB::table('tm_messages')->whereNotNull('fk_id_account')->where('channel', 'WHATSAPP')->where('direction', 'OUT')->whereNotIn('status', ['IGNORED', 'FAILED'])->where('held', 0)
            ->where('created_at', '>=', $since)->get(['fk_id_account as a', 'text as t', 'created_at as at'])->map(fn ($r) => (array) $r + ['d' => 'out']);
        $by = $in->concat($out)->groupBy('a');
        $names = DB::table('t_account')->whereIn('id', $by->keys()->all())->get(['id', 'first_name', 'sur_name'])->keyBy('id');
        $rows = $by->map(function ($ms, $a) use ($names) {
            $ms = $ms->sortBy('at')->values(); $n = $names[$a] ?? null; $w = self::window((int) $a);
            return ['account_id' => (int) $a, 'name' => $n ? trim($n->first_name . ' ' . $n->sur_name) : '#' . $a, 'count' => $ms->count(), 'in' => $ms->where('d', 'in')->count(), 'out' => $ms->where('d', 'out')->count(),
                'first_at' => (string) $ms->first()['at'], 'last_at' => (string) $ms->last()['at'], 'last_dir' => $ms->last()['d'], 'open' => $w['open'], 'minutes_left' => $w['minutes_left'],
                'messages' => $ms->count() <= 2 ? $ms->map(fn ($m) => ['dir' => $m['d'], 'text' => mb_substr((string) $m['t'], 0, 160), 'at' => (string) $m['at']])->all() : null];
        })->sortByDesc('last_at')->values()->all();
        return ['hours' => $hours, 'people' => count($rows), 'messages' => array_sum(array_column($rows, 'count')), 'rows' => $rows];
    }
}
