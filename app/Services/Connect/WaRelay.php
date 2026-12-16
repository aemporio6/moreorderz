<?php

namespace App\Services\Connect;

use App\Models\User;
use App\Services\Owners;
use Illuminate\Support\Facades\DB;

/**
 * Owner 12-12 03:57 / 03:58 – the tool's WhatsApp number talks for the business:
 *  - a greeting ("Hi", "Salaam") gets ONE friendly answer a day: linked with MoreOrderz, the team answers within 24 hours;
 *  - whatever a person writes to the tool (that the tool did not act on by itself) goes to every Owner on his own WhatsApp: who, his number, the words;
 *  - the Owner answers that message (swipe right / Reply) – or writes "@Omer your words" – and it goes to that person FROM the tool, never from the Owner's number.
 * Everything stays in the one message log (wa_inbound / tm_messages).
 */
class WaRelay
{
    public const LINK = 'wa_inbound';

    /** The answer to a greeting, once in 24 hours per number; null = no answer now. */
    public static function greeting(int $ent, ?int $acc, string $phone, string $text, bool $unknown = false): ?string
    {
        if (! WaCommands::chat($text) || ! preg_match('/^(hi+|hello|hey|salaa?m|assalam|aoa|asalam|good (morning|evening|afternoon))\b/u', mb_strtolower(trim($text)))) return null;      // only a greeting – thanks / emoji stay quiet
        $digits = preg_replace('/\D/', '', $phone);
        $sent = DB::table('tm_messages')->where('channel', 'WHATSAPP')->where('direction', 'OUT')->whereRaw("REGEXP_REPLACE(to_address, '[^0-9]', '') = ?", [$digits])
            ->where('text', 'like', '%Your message has reached our team%')->where('created_at', '>=', now()->subDay())->exists();
        if ($sent) return null;
        $name = $acc ? trim((string) DB::table('t_account')->where('id', $acc)->value('first_name')) : '';
        $text = $unknown || ! $acc
            ? "Hi 👋 This is MoreOrderz.\nYour message has reached our team – you will get a reply within 24 hours.\n– MoreOrderz"
            : 'Hi ' . ($name !== '' ? $name . ' ' : '') . "👋\nYour number is linked with MoreOrderz ✅\nYour message has reached our team – you will get a reply within 24 hours.\nYour tasks and alerts will come to you here.\n– MoreOrderz";
        return $text;
    }

    /** Somebody wrote to the tool: every Owner (not the writer) gets it on his own WhatsApp, with how to answer. */
    public static function toOwners(int $ent, int $inboundId, ?int $acc, string $phone, string $text, string $type = 'text'): int
    {
        $writerUser = $acc ? (int) DB::table('t_users')->where('fk_id_account', $acc)->where('f_active', 1)->value('id') : 0;
        if ($writerUser && Owners::is($writerUser)) return 0;      // an Owner's own words are never sent back to the Owners
        $who = $acc ? trim((string) DB::table('t_account')->where('id', $acc)->selectRaw("CONCAT_WS(' ', first_name, sur_name) n")->value('n')) : '';
        $role = $writerUser ? (string) DB::table('t_users')->where('id', $writerUser)->value('role_code') : '';
        $what = $text !== '' ? '“' . mb_substr($text, 0, 1500) . '”' : '(' . ($type === 'text' ? 'empty message' : 'a ' . $type) . ')';
        $body = '📩 ' . ($who !== '' ? $who . ($role ? ' (' . ucfirst(strtolower($role)) . ')' : '') : 'Unknown number') . ' · +' . preg_replace('/\D/', '', $phone) . "\n" . $what
            . "\n\n↩️ Reply to THIS message to answer " . ($who !== '' ? strtok($who, ' ') : 'him') . ' from MoreOrderz.';
        $n = 0;
        foreach (Owners::ids($ent) as $oid) {
            $o = DB::table('t_users as u')->join('t_account as a', 'a.id', '=', 'u.fk_id_account')->where('u.id', $oid)->first(['a.id', 'a.whatsapp_number']);
            if (! $o || ! $o->whatsapp_number || preg_replace('/\D/', '', $o->whatsapp_number) === preg_replace('/\D/', '', $phone)) continue;
            Messenger::queueText($ent, (int) $o->id, preg_replace('/\D/', '', $o->whatsapp_number), $body, self::LINK, $inboundId); $n++;
            if (! \App\Services\TmQueue::inWindow((int) $o->id, null, (string) $o->whatsapp_number) && ($mail = Messenger::emailOf((int) $o->id)))      // owner 16-12: his WhatsApp's 24 hours are over – the same words by e-mail at once; the WhatsApp copy comes when he taps / writes
                Messenger::queueEmail($ent, (int) $o->id, $mail, 'MoreOrderz WhatsApp: ' . ($who !== '' ? $who : '+' . preg_replace('/\D/', '', $phone)) . ' wrote', $body . "\n\n(Your MoreOrderz WhatsApp is paused – send \"Hi\" to the MoreOrderz number and this message, with a Reply button, comes to your WhatsApp too.)", null, 'WA_RELAY_MAIL', self::LINK, $inboundId);
        }
        return $n;
    }

    /** An Owner answers a relayed message (or writes "@Name words"): the words go to that person from the tool. Null = not a relay answer. */
    public static function ownerReply(int $ent, User $u, array $msg, string $text, ?object $out): ?array
    {
        $in = null;
        if ($out && ($out->link_table ?? '') === self::LINK) $in = DB::table('wa_inbound')->where('id', (int) $out->link_id)->first();
        elseif (preg_match('/^@([\p{L}0-9._-]{2,40})\s+(.+)$/su', $text, $m)) {      // "@Omer the words" – the latest person of that name who wrote in the last 7 days
            $hit = DB::table('wa_inbound as w')->leftJoin('t_account as a', 'a.id', '=', 'w.fk_id_account')->where('w.received_at', '>=', now()->subDays(7))
                ->where(fn ($q) => $q->where('a.first_name', 'like', $m[1] . '%')->orWhere('a.sur_name', 'like', $m[1] . '%')->orWhere('w.phone', 'like', '%' . preg_replace('/\D/', '', $m[1]) . '%'))
                ->whereNotIn('w.fk_id_account', array_filter(array_map(fn ($id) => (int) DB::table('t_users')->where('id', $id)->value('fk_id_account'), Owners::ids($ent))) ?: [0])
                ->orderByDesc('w.id')->first(['w.*']);
            if (! $hit) return null;
            $in = $hit; $text = trim($m[2]);
        }
        if (! $in) return null;
        if (trim($text) === '') return ['RELAY_FAILED', 'RECEIVED', 'Empty answer', 'Write the words you want to send (only text goes for now).', null, null];
        $to = (string) $in->phone; $acc = $in->fk_id_account ? (int) $in->fk_id_account : null;
        $name = $acc ? trim((string) DB::table('t_account')->where('id', $acc)->value('first_name')) : '';
        Messenger::queueText($ent, $acc, $to, trim($text), self::LINK, (int) $in->id);
        $open = \App\Services\TmQueue::inWindow($acc, null, $to);
        return ['RELAYED', 'ACTED', 'Sent to ' . ($name ?: '+' . $to) . ' from the tool', '✓ Sent to ' . ($name ?: '+' . $to) . ' from MoreOrderz' . ($open ? '.' : ' – it goes out when ' . ($name ?: 'he') . ' writes again (WhatsApp’s 24 hours have passed).'), null, null];
    }
}
