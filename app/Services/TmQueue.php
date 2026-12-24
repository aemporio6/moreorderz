<?php

namespace App\Services;

use App\Services\Connect\ApiError;
use App\Services\Connect\Connections;
use App\Services\Connect\Messenger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * R-G_CORE-46 the task message queue tm_messages – the sender (every minute, mo:send-messages):
 * - only rows that are QUEUED and due (send_after empty or passed – quiet hours, R-G_CORE-47) are taken;
 * - claim before send: UPDATE … SET status = SENDING WHERE id = ? AND status = QUEUED – a row is sent only by the run that claimed it (web, cron and webhook never double-send);
 * - WhatsApp: inside the 24-hour window (the person wrote to us) free text, outside it only an APPROVED template of the register (R-G_CORE-53), else FAILED
 *   "Outside the 24-hour window – template needed"; provider = the company's WhatsApp connection (Meta, 360dialog or the log provider);
 * - no connection / no mail server yet → back to QUEUED with the reason, no try counted (it goes as soon as one is set up);
 * - a failed send goes back to QUEUED after send_retry_minutes (10); FAILED with the provider error after send_retry_max (3) retries or at once when the error is permanent;
 * - status only moves forward SENT → DELIVERED → READ (a late "delivered" after "read" is ignored).
 */
class TmQueue
{
    public const ORDER = ['QUEUED' => 0, 'SENDING' => 1, 'SENT' => 2, 'DELIVERED' => 3, 'READ' => 4];

    /** Did this person write to us in the last 24 hours (WhatsApp lets us answer with free text)? */
    public static function inWindow(?int $accountId, ?\DateTimeInterface $now = null, ?string $phone = null): bool
    {
        $since = (\DateTimeImmutable::createFromInterface($now ?? new \DateTimeImmutable()))->modify('-24 hours')->format('Y-m-d H:i:s');
        $digits = preg_replace('/\D/', '', (string) $phone);      // owner 12-12: the 24 hours count for the number that wrote (an unknown number too) and for the person who wrote
        if ($digits !== '' && DB::table('wa_inbound')->where('received_at', '>=', $since)->where('phone', $digits)->exists()) return true;
        if (! $accountId) return false;
        return DB::table('wa_inbound')->where('fk_id_account', $accountId)->where('received_at', '>=', $since)->exists();
    }

    public const HOLD_DAYS = 7;
    public const META_CARD_NOTE = 'waits: Meta wants a payment method on the WhatsApp account – goes once added';
    public const HOLD_NOTE = 'waits for him to write on WhatsApp – then it goes free';

    /** WA_PAID_MESSAGES: OFF (only free – the default), CAP_200 (at most 200 paid a month), ON. */
    public static function paidAllowed(int $ent, \DateTimeInterface $now): bool
    {
        $v = Choices::get('WA_PAID_MESSAGES', $ent ?: null);
        if ($v === 'ON') return true;
        if ($v !== 'CAP_200') return false;
        return DB::table('tm_messages')->where('channel', 'WHATSAPP')->where('billable', 1)->where('sent_at', '>=', $now->format('Y-m-01 00:00:00'))->count() < 200;
    }

    /** The free WhatsApp messages a month the tool may use (Meta: 1,000 per business number; Settings WA_FREE_MONTH_CAP, default 950). */
    public static function freeCap(): int { return max(0, (int) (Settings::get('WA_FREE_MONTH_CAP', null, '950') ?: 950)); }

    /** What keeps WhatsApp when the free messages run short: the Owners' relay and answers, sign-in watch, approvals, greetings, sign-in links. */
    // Owner 23-12: no task messages on WhatsApp for now (N7 "done – waiting approval" too) – bell, phone and e-mail have them; put N7 into WA_IMPORTANT_CODES to bring it back
    public const WA_IMPORTANT = 'FREE_TEXT,OWNER_WATCH,LOGIN_APPROVAL,LOGIN_CODE,PASSWORD_RESET,CAPITAL_CALL,PARTNER_NOTICE,STATEMENT,PAY_SLIP';

    /** Owner 19-12 20:57: WhatsApp is the Owner's only – the 1,000 free a month are gone in a day otherwise. Other people get the bell, the app and e-mail;
     *  only a sign-in code may go to anybody (else he cannot sign in). Settings WA_OWNER_ONLY (ON) and WA_DAILY_MAX (30 a day, sign-in codes and approvals not counted). */
    public const WA_ANYONE = ['LOGIN_CODE'];
    public static function forOwner(?int $userId, ?int $accountId): bool
    {
        $q = DB::table('t_users')->where('f_active', 1)->where('role_code', 'OWNER')->whereNull('custom_role');
        if ($userId) return (clone $q)->where('id', $userId)->exists();
        return $accountId ? (clone $q)->where('fk_id_account', $accountId)->exists() : false;
    }
    /** May this WhatsApp go at all (before the free / paid checks)? null = yes, else the reason it goes by bell / e-mail instead. */
    public static function waGate(object $m, ?int $accountId, \DateTimeInterface $now): ?string
    {
        $code = (string) ($m->rule_code ?: $m->template_key ?: 'FREE_TEXT');
        if (in_array($code, self::WA_ANYONE, true)) return null;
        if ((string) Settings::get('WA_OWNER_ONLY', null, 'ON') !== 'OFF' && ! self::forOwner($m->user_id ? (int) $m->user_id : null, $accountId)) return 'not sent on WhatsApp – WhatsApp is kept for the Owner; bell, app and e-mail';
        if (! self::important($m) && (string) Settings::get('WA_ONLY_IMPORTANT', null, 'ON') !== 'OFF') return 'not sent on WhatsApp (only important messages go there) – bell and e-mail';
        $max = max(1, (int) (Settings::get('WA_DAILY_MAX', null, '30') ?: 30));
        if (! in_array($code, ['LOGIN_APPROVAL', 'LOGIN_CODE'], true) && DB::table('tm_messages')->where('channel', 'WHATSAPP')->where('direction', 'OUT')->whereNotNull('sent_at')->where('sent_at', '>=', \DateTimeImmutable::createFromInterface($now)->format('Y-m-d 00:00:00'))->where('status', '<>', 'FAILED')->whereNotIn('rule_code', ['LOGIN_APPROVAL', 'LOGIN_CODE'])->count() >= $max)
            return "not sent on WhatsApp – today's $max WhatsApp messages are used (sign-in approvals still go); bell and e-mail";
        return null;
    }

    /** Owner 17-12: WhatsApp only for what matters – approvals (sign-in, waiting approval), 🔴 danger zone / ⚠️ stuck / 🔑 sign-in, the relay and his answers,
     *  sign-in links, partners' money notices. Everything else goes to the bell and e-mail. The list: Settings WA_IMPORTANT_CODES. */
    public static function important(object $m): bool
    {
        $code = (string) ($m->rule_code ?: $m->template_key ?: 'FREE_TEXT');
        $list = array_filter(array_map('trim', explode(',', (string) (Settings::get('WA_IMPORTANT_CODES', null, self::WA_IMPORTANT) ?: self::WA_IMPORTANT))));
        return in_array($code, $list, true) || in_array((string) ($m->link_table ?? ''), ['wa_inbound', 'sys_login_requests'], true);
    }

    /** Routine alerts: at most their share of the month a day – (cap − 300 kept for the important ones) ÷ days in the month. */
    public static function overDailyShare(\DateTimeInterface $now): bool
    {
        $share = max(1, intdiv(max(0, self::freeCap() - 300), (int) $now->format('t')));
        $today = DB::table('tm_messages')->where('channel', 'WHATSAPP')->where('direction', 'OUT')->where('billable', 0)->whereNotNull('sent_at')->where('sent_at', '>=', $now->format('Y-m-d 00:00:00'))->where('status', '<>', 'FAILED')
            ->whereNotIn('rule_code', ['FREE_TEXT', 'OWNER_WATCH', 'WA_KEEP_OPEN', 'PASSWORD_RESET', 'LOGIN_APPROVAL', 'LOGIN_CODE'])->count();
        return $today >= $share || self::freeUsed($now) >= self::freeCap() - 300;
    }

    /** Free WhatsApp messages that left this month (sent and not refused by Meta). */
    public static function freeUsed(?\DateTimeInterface $now = null): int
    {
        $from = (\DateTimeImmutable::createFromInterface($now ?? new \DateTimeImmutable()))->format('Y-m-01 00:00:00');
        return DB::table('tm_messages')->where('channel', 'WHATSAPP')->where('direction', 'OUT')->where('billable', 0)->whereNotNull('sent_at')->where('sent_at', '>=', $from)->where('status', '<>', 'FAILED')->count();
    }

    /** He wrote: every message held for him goes now – inside his free window. */
    public static function release(int $accountId): int
    {
        $users = DB::table('t_users')->where('fk_id_account', $accountId)->pluck('id')->all();
        return DB::table('tm_messages')->where('channel', 'WHATSAPP')->where('status', 'QUEUED')->where('held', 1)
            ->where(fn ($w) => $w->where('fk_id_account', $accountId)->when($users, fn ($x) => $x->orWhereIn('user_id', $users)))->update(['send_after' => null]);
    }

    /** One e-mail a day: "send hi to the MoreOrderz number – your messages are waiting". */
    private static function askToWrite(int $ent, ?int $acc, ?int $userId, \DateTimeImmutable $now): void
    {
        $acc = $acc ?: ($userId ? (int) DB::table('t_users')->where('id', $userId)->value('fk_id_account') : 0); if (! $acc) return;
        if (DB::table('tm_messages')->where('rule_code', 'WA_SAY_HI')->where('fk_id_account', $acc)->where('created_at', '>=', $now->modify('-1 day')->format('Y-m-d H:i:s'))->exists()) return;
        $to = Messenger::emailOf($acc); if (! $to) return;
        $n = DB::table('tm_messages')->where('channel', 'WHATSAPP')->where('status', 'QUEUED')->where('held', 1)->where(fn ($w) => $w->where('fk_id_account', $acc)->when($userId, fn ($x) => $x->orWhere('user_id', $userId)))->count();
        Messenger::queueEmail($ent, $acc, $to, 'MoreOrderz: send "hi" on WhatsApp', "Assalam o alaikum,\n\n$n WhatsApp message(s) from MoreOrderz are waiting for you. Send \"hi\" to the MoreOrderz WhatsApp number and they come at once (free).\n\nMoreOrderz", null, 'WA_SAY_HI');
    }

    public const KEEP_TEXT = "Your MoreOrderz messages stay on for 24 hours after you write. Tap the button to keep them coming for the next 24 hours – it is free.";

    /** Owner 16-12: messages stopped for days because WhatsApp is free only for 24 hours after a person writes. ~2 hours before that runs out,
     *  every login with a WhatsApp number (Owners first – they get the relayed messages) gets ONE free message with a button; the tap opens the next 24 hours. */
    public static function keepOpen(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable(); if ((string) Settings::get('WA_KEEP_OPEN', null, 'OFF') !== 'ON') return 0;      // owner 17-12: since 01-10-2026 every reply counts in Meta's 1,000 – off unless switched on
        $from = $now->modify('-23 hours 30 minutes')->format('Y-m-d H:i:s'); $to = $now->modify('-21 hours')->format('Y-m-d H:i:s');
        $last = DB::table('wa_inbound')->whereNotNull('fk_id_account')->where('received_at', '>=', $now->modify('-24 hours')->format('Y-m-d H:i:s'))
            ->groupBy('fk_id_account')->selectRaw('fk_id_account acc, MAX(received_at) at, MAX(fk_id_ent) ent')->get();
        $n = 0;
        foreach ($last as $r) {
            if ($r->at < $from || $r->at > $to) continue;      // only when the 24 hours are about to run out
            $u = DB::table('t_users')->where('fk_id_account', $r->acc)->where('f_active', 1)->first(['id']); if (! $u) continue;      // people with a login (team, Owners, partners)
            if (DB::table('tm_messages')->where('rule_code', 'WA_KEEP_OPEN')->where('fk_id_account', $r->acc)->where('created_at', '>', $r->at)->exists()) continue;      // once per 24 hours
            $wa = preg_replace('/\D/', '', (string) DB::table('t_account')->where('id', $r->acc)->value('whatsapp_number')); if ($wa === '') continue;
            $ent = (int) ($r->ent ?: DB::table('t_account')->where('id', $r->acc)->value('fk_id_ent') ?: 1); if (Sandbox::is($ent)) continue;
            $id = DB::table('tm_messages')->insertGetId(['fk_id_ent' => $ent, 'fk_id_account' => (int) $r->acc, 'user_id' => (int) $u->id, 'channel' => 'WHATSAPP', 'direction' => 'OUT', 'to_address' => $wa,
                'template_key' => 'WA_KEEP_OPEN', 'rule_code' => 'WA_KEEP_OPEN', 'text' => self::KEEP_TEXT, 'event_key' => 'KEEP:' . $r->acc . ':' . substr(str_replace([' ', ':', '-'], '', (string) $r->at), 0, 14), 'status' => 'QUEUED', 'retry_count' => 0, 'created_at' => $now->format('Y-m-d H:i:s')]);
            if ($id) $n++;
        }
        return $n;
    }

    public const FLOOD_AT = 4;      // more than 3 automatic messages of one kind waiting for one person → one combined message

    /** Flood guard (owner 07-12 12:24): automatic messages of the same rule waiting for the same person on the same channel are joined into ONE message
     *  ("12 tasks wait for your approval" with the first lines and one link); the single ones are kept as IGNORED with the reason, the bell keeps each one. */
    public static function collapse(string $ts): int
    {
        $made = 0;
        $groups = DB::table('tm_messages')->where('status', 'QUEUED')->whereIn('channel', ['WHATSAPP', 'EMAIL'])->whereNotNull('rule_code')->whereNotNull('user_id')
            ->where('event_key', 'not like', 'FLOOD:%')
            ->groupBy('user_id', 'channel', 'rule_code')->havingRaw('COUNT(*) >= ?', [self::FLOOD_AT])->selectRaw('user_id, channel, rule_code, COUNT(*) n, MAX(id) last_id')->get();
        foreach ($groups as $g) {
            $ms = DB::table('tm_messages')->where('status', 'QUEUED')->where('user_id', $g->user_id)->where('channel', $g->channel)->where('rule_code', $g->rule_code)
                ->where('event_key', 'not like', 'FLOOD:%')->orderBy('id')->get(['id', 'text', 'task_id', 'to_address', 'subject', 'fk_id_ent', 'fk_id_account', 'held', 'send_after']);      // waiting ones too (quiet hours, WhatsApp window): the joined one waits like them
            if ($ms->count() < self::FLOOD_AT) continue;
            $first = (string) (DB::table('t_users as u')->leftJoin('t_account as a', 'a.id', '=', 'u.fk_id_account')->where('u.id', $g->user_id)->value('a.first_name') ?: 'there');
            $label = ['N7' => 'tasks are done and wait for your approval', 'N1' => 'new tasks for you', 'N2' => 'tasks are not yet started', 'N3' => 'tasks are due tomorrow', 'N5' => 'tasks are late', 'N6' => 'tasks are stuck', 'N12' => 'tasks had no update for a while'][$g->rule_code] ?? 'updates for you';
            $lines = $ms->take(5)->map(fn ($m) => '• ' . mb_substr(preg_replace('/^Hi [^,]+,\s*/u', '', preg_replace('~\s*https?://\S+~', '', (string) $m->text)), 0, 110))->implode("\n");
            $link = rtrim((string) config('app.url'), '/') . '/#/tasks';
            $text = "Hi $first, {$ms->count()} $label.\n$lines" . ($ms->count() > 5 ? "\n… and " . ($ms->count() - 5) . ' more.' : '') . "\nAll of them here: $link";
            $one = $ms->last();
            DB::table('tm_messages')->insert(['user_id' => $g->user_id, 'task_id' => null, 'rule_code' => $g->rule_code, 'channel' => $g->channel, 'to_address' => $one->to_address, 'direction' => 'OUT', 'template_key' => null,
                'subject' => $g->channel === 'EMAIL' ? mb_substr(ucfirst($ms->count() . ' ' . $label), 0, 200) : null, 'event_key' => mb_substr('FLOOD:' . $g->rule_code . ':' . $g->user_id . ':' . $one->id, 0, 120), 'text' => $text,
                'status' => 'QUEUED', 'held' => (int) $ms->max('held'), 'send_after' => $ms->whereNotNull('send_after')->min('send_after'), 'fk_id_ent' => $one->fk_id_ent, 'fk_id_account' => $one->fk_id_account, 'note' => 'Joined ' . $ms->count() . ' messages into one (flood guard)', 'created_at' => now()]);
            DB::table('tm_messages')->whereIn('id', $ms->pluck('id'))->update(['status' => 'IGNORED', 'note' => 'Joined into one message with ' . ($ms->count() - 1) . ' others (flood guard)']);
            $made++;
        }
        return $made;
    }

    public static function dispatch(int $max = 200, ?\DateTimeInterface $now = null): array
    {
        $now = \DateTimeImmutable::createFromInterface($now ?? new \DateTimeImmutable()); $ts = $now->format('Y-m-d H:i:s');
        $done = ['sent' => 0, 'waiting' => 0, 'retry' => 0, 'failed' => 0];
        try { self::dropOld($now); } catch (\Throwable $e) { report($e); }
        try { OneMail::gather($now); } catch (\Throwable $e) { report($e); }      // owner 24-12: one e-mail a day
        try { self::collapse($ts); } catch (\Throwable $e) { report($e); }
        try { self::keepOpen($now); } catch (\Throwable $e) { report($e); }      // owner 16-12: WhatsApp's free 24 hours kept open with one tap a day      // owner 07-12: 400–500 approval messages in one go – many of one kind to one person become ONE message
        $rows = DB::table('tm_messages')->where('status', 'QUEUED')->whereIn('channel', ['WHATSAPP', 'EMAIL'])->where(fn ($w) => $w->whereNull('send_after')->orWhere('send_after', '<=', $ts))->orderBy('id')->limit($max)->get();
        foreach ($rows as $m) {
            if (! DB::table('tm_messages')->where('id', $m->id)->where('status', 'QUEUED')->update(['status' => 'SENDING'])) continue;      // claimed by another run
            $user = $m->user_id ? DB::table('t_users')->where('id', $m->user_id)->first(['id', 'fk_id_ent', 'fk_id_account']) : null;
            $ent = (int) ($m->fk_id_ent ?? 0) ?: (int) ($user->fk_id_ent ?? 0); $acc = (int) ($m->fk_id_account ?? 0) ?: (int) ($user->fk_id_account ?? 0); $c = null;
            if (self::stale($m, $ent, $now)) {      // owner 06-12: an automatic alert that waited too long is never sent late (2,329 old alerts nearly went out)
                DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'IGNORED', 'held' => 0, 'note' => 'Too old to send – an automatic alert older than ' . self::staleHours($ent) . ' hours is never sent late.']); $done['stale'] = ($done['stale'] ?? 0) + 1; continue; }
            try {
                if ($m->channel === 'WHATSAPP') {
                    $c = Messenger::waConnection($ent);
                    if (! $c) { self::wait($m, 'No WhatsApp connection is set up (System › API connections). It goes out as soon as one is.'); $done['waiting']++; continue; }
                    $ad = Connections::adapter($c);
                    $free = self::inWindow($acc ?: null, $now, (string) $m->to_address); $billable = $free ? 0 : 1;
                    if ($why = self::waGate($m, $acc ?: null, $now)) {      // owner 17-12 / 19-12: only important, only the Owner, at most WA_DAILY_MAX a day → bell (already there) + e-mail
                        DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'IGNORED', 'note' => mb_substr($why, 0, 250)]);
                        if ($acc && ($mail = Messenger::emailOf($acc))) Messenger::queueEmail($ent, $acc, $mail, (string) ($m->subject ?: 'MoreOrderz'), (string) $m->text, null, 'WA_CAP_MAIL', 'tm_messages', (int) $m->id, 'CAPMAIL:' . $m->id);
                        $done['waiting']++; continue;
                    }
                    if ($free && ! self::paidAllowed($ent, $now) && ! self::important($m) && self::freeUsed($now) < self::freeCap() && self::overDailyShare($now)) {      // owner 16-12: 998 in 11 days – routine alerts get a daily share, the rest of the day by e-mail (the important ones keep WhatsApp)
                        DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'IGNORED', 'note' => 'went by e-mail – today\'s share of the free WhatsApp messages was used']);
                        if ($acc && ($mail = Messenger::emailOf($acc))) Messenger::queueEmail($ent, $acc, $mail, (string) ($m->subject ?: 'MoreOrderz'), (string) $m->text, null, 'WA_CAP_MAIL', 'tm_messages', (int) $m->id, 'CAPMAIL:' . $m->id);
                        $done['waiting']++; continue;
                    }
                    if ($free && ! self::paidAllowed($ent, $now) && self::freeUsed($now) >= self::freeCap()) {      // owner 16-12: Meta gives 1,000 free replies a month per number – the tool stops before, so the card is never charged
                        DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'IGNORED', 'held' => 0, 'send_after' => null, 'note' => 'not sent on WhatsApp – this month\'s ' . self::freeCap() . ' free WhatsApp messages are used; went by e-mail, never sent late']);      // owner 23-12: nothing is kept for the 1st, so old messages never arrive all at once
                        if ($acc && ($mail = Messenger::emailOf($acc)) && $m->rule_code !== 'WA_KEEP_OPEN') Messenger::queueEmail($ent, $acc, $mail, (string) ($m->subject ?: 'MoreOrderz'), (string) $m->text, null, 'WA_CAP_MAIL', 'tm_messages', (int) $m->id, 'CAPMAIL:' . $m->id);
                        $done['waiting']++; continue;
                    }
                    if (! $free && ! self::paidAllowed($ent, $now)) {      // owner 06-12 02:31: only free messages unless he says otherwise
                        if (strtotime((string) $m->created_at) < $now->getTimestamp() - self::HOLD_DAYS * 86400) {
                            DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'FAILED', 'failed_at' => now(), 'held' => 0, 'error' => 'Not sent: he did not write to the MoreOrderz number in ' . self::HOLD_DAYS . ' days, and paid messages are off.']); $done['failed']++; continue; }
                        DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'QUEUED', 'held' => 1, 'note' => self::HOLD_NOTE, 'error' => null, 'send_after' => $now->modify('+1 day')->format('Y-m-d H:i:s')]);
                        self::askToWrite($ent, $acc ?: null, $m->user_id ? (int) $m->user_id : null, $now); $done['waiting']++; continue;
                    }
                    if ($free && $m->template_key === 'WA_KEEP_OPEN' && method_exists($ad, 'sendButtons')) $id = $ad->sendButtons((string) $m->to_address, (string) $m->text, [['KEEP', '✅ Keep it on']]);      // owner 16-12: one tap keeps WhatsApp free for the next 24 hours
                    elseif ($free) $id = $ad->sendText((string) $m->to_address, Logos::plain((string) $m->text, $ent ?: 1));      // :whatsapp: → WhatsApp outside the tool
                    elseif ($m->template_key === 'FREE_TEXT') throw new \DomainException('Outside the 24-hour window – template needed');
                    else {
                        $tpl = DB::table('wa_templates')->where('code', $m->template_key)->where('f_active', 1)->where('approval_status', 'APPROVED')->first();
                        if (! $tpl) throw new \DomainException('Outside the 24-hour window – template needed');
                        $id = $ad->send((string) $m->to_address, (string) ($tpl->provider_name ?: $tpl->code), json_decode((string) $m->template_params, true) ?: []);
                    }
                    $note = $c->adapter === 'WHATSAPP_LOG' ? 'log provider' : null; $from = 'WhatsApp · ' . ($c->label ?: 'MoreOrderz');
                    $f = (string) ($m->attachment ?? '');      // R-G_CORE-44: the report PDF as a WhatsApp document – free form, so only inside the 24-hour window
                    if ($f !== '' && method_exists($ad, 'sendDocument') && \Illuminate\Support\Facades\Storage::disk('local')->exists($f)) {
                        if (self::inWindow($acc ?: null, $now)) { $ad->sendDocument((string) $m->to_address, \Illuminate\Support\Facades\Storage::disk('local')->get($f), basename($f), (string) ($m->subject ?? '')); $note = trim(($note ? $note . ' · ' : '') . 'PDF sent as document'); }
                        else $note = trim(($note ? $note . ' · ' : '') . 'PDF not sent – outside the 24-hour window (the e-mail has it)');
                    }
                } else {
                    if ($m->rule_code === 'PASSWORD_RESET' && strtotime((string) $m->created_at) < time() - 60 * \App\Services\PasswordReset::minutes($ent ?: null)) {      // owner 05-12 14:53: a password link that ran out is never sent late
                        DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'FAILED', 'failed_at' => now(), 'error' => 'The link ran out before it could be sent – press "Reset password" (or "Send the invitation") again.']); $done['failed']++; continue; }
                    $viaGmail = null;      // owner 06-12: EMAIL_VIA = GMAIL – from the connected Google account (no attachment); if Gmail fails, the mailbox
                    if (empty($m->attachment) && Google::mailOn($ent ?: null)) { try { $viaGmail = Google::mail((string) $m->to_address, (string) ($m->subject ?: 'MoreOrderz'), (string) $m->text); } catch (\Throwable $e) { $viaGmail = null; } }
                    if ($viaGmail !== null) { $id = $viaGmail; $note = 'sent by Gmail'; $billable = 0; $from = 'Gmail · ' . (json_decode((string) (Google::conn()->settings_json ?? ''), true)['account'] ?? 'Google'); }
                    else {
                    if (! Messenger::emailReady($ent ?: null)) { self::wait($m, 'No e-mail is set up yet (System › API connections › E-mail). It goes out as soon as it is.'); $done['waiting']++; continue; }
                    $send = str_starts_with(ltrim((string) $m->text), '<') ? 'html' : 'raw';      // an HTML report (N14) goes as HTML
                    Mail::$send(Logos::plain((string) $m->text, $ent ?: 1), function ($msg) use ($m) {
                        $msg->to((string) $m->to_address)->subject((string) ($m->subject ?: 'MoreOrderz'));
                        $from = trim((string) Settings::get('EMAIL_SENDER_ADDRESS', (int) ($m->fk_id_ent ?? 0) ?: null, ''));      /* R-ACC-22: the sender comes from the settings, never from code */
                        if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL)) $msg->from($from, (string) Settings::get('EMAIL_SENDER_NAME', (int) ($m->fk_id_ent ?? 0) ?: null, '') ?: null);
                        $f = (string) ($m->attachment ?? '');
                        if ($f !== '' && \Illuminate\Support\Facades\Storage::disk('local')->exists($f)) $msg->attach(\Illuminate\Support\Facades\Storage::disk('local')->path($f), ['as' => basename($f)]);
                    });
                    $id = null; $note = null; $billable = 0;
                    $from = trim((string) Settings::get('EMAIL_SENDER_ADDRESS', $ent ?: null, '')) ?: (string) config('mail.from.address');
                    }
                }
                if ($m->channel === 'WHATSAPP' && Settings::get('WA_META_CARD_MISSING', 0, '')) Settings::set('WA_META_CARD_MISSING', '', 0);      // a WhatsApp went – the account works again
                DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'SENT', 'sent_at' => now(), 'provider_id' => $id, 'error' => null, 'held' => 0, 'from_address' => mb_substr((string) $from, 0, 190), 'billable' => $billable] + (($n2 = trim(($m->note === self::HOLD_NOTE ? 'waited for him to write – went free' : '') . ($note && $m->note === self::HOLD_NOTE ? ' · ' : '') . ($note ?? ''))) !== '' ? ['note' => mb_substr($n2, 0, 120)] : []));
                if ($m->channel === 'WHATSAPP') TaskEngine::close('SYS_WA_FAILING', [$ent], 'WhatsApp sends again');
                $done['sent']++;
            } catch (\Throwable $e) {
                if ($e instanceof ApiError && $e->auth && $c) DB::table('api_connections')->where('id', $c->id)->update(['status' => 'EXPIRED', 'last_error' => mb_substr($e->getMessage(), 0, 255)]);
                if ($m->channel === 'WHATSAPP' && stripos($e->getMessage(), 'eligibility payment') !== false) {      // owner 16-12: Meta blocks the whole account until a payment method is added – nothing is lost, it waits and goes then
                    if (strtotime((string) $m->created_at) < $now->getTimestamp() - self::HOLD_DAYS * 86400) { DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'FAILED', 'failed_at' => now(), 'held' => 0, 'error' => 'Not sent in ' . self::HOLD_DAYS . ' days: Meta wants a payment method on the WhatsApp account']); $done['failed']++; continue; }
                    DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'QUEUED', 'held' => 1, 'error' => null, 'note' => self::META_CARD_NOTE, 'send_after' => $now->modify('+1 hour')->format('Y-m-d H:i:s')]);
                    Settings::set('WA_META_CARD_MISSING', $now->format('Y-m-d H:i:s'), 0); $done['waiting']++; continue;
                }
                $tries = (int) $m->retry_count + 1; $max_ = (int) AlertRules::threshold('send_retry_max') ?: 3;
                $permanent = $e instanceof \DomainException || ($e instanceof ApiError && $e->auth);
                if ($permanent || $tries > $max_) {
                    DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'FAILED', 'failed_at' => now(), 'retry_count' => $tries, 'error' => mb_substr($e->getMessage(), 0, 255)]); $done['failed']++;
                    /* MR-1526: SYS_WA_FAILING after WA_FAIL_LIMIT (5) WhatsApp failures in 24 hours */
                    if ($m->channel === 'WHATSAPP' && ! $e instanceof \DomainException && DB::table('tm_messages')->where('channel', 'WHATSAPP')->where('status', 'FAILED')->where('failed_at', '>=', date('Y-m-d H:i:s', time() - 86400))->count() >= max(1, (int) Settings::get('WA_FAIL_LIMIT', $ent, 5))) TaskEngine::open('SYS_WA_FAILING', [$ent], 'WhatsApp messages are not going out: ' . mb_substr($e->getMessage(), 0, 150), ['ent' => $ent, 'fix_url' => '#/messages']);
                } else {
                    DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'QUEUED', 'retry_count' => $tries, 'error' => mb_substr($e->getMessage(), 0, 255),
                        'send_after' => $now->modify('+' . ((int) AlertRules::threshold('send_retry_minutes') ?: 10) . ' minutes')->format('Y-m-d H:i:s')]); $done['retry']++;
                }
            }
        }
        return $done;
    }

    /** Settings STALE_ALERT_HOURS (default 24). */
    public static function staleHours(int $ent): int
    {
        return max(1, (int) (Settings::get('STALE_ALERT_HOURS', $ent ?: null) ?: 24));
    }

    /** An automatic alert (it has a rule) that is not held for a reply and not a password link (they have their own rules), queued longer ago than STALE_ALERT_HOURS. */
    public static function stale(object $m, int $ent, \DateTimeInterface $now): bool
    {
        if (! $m->rule_code || (int) ($m->held ?? 0) || in_array($m->rule_code, ['PASSWORD_RESET', 'WA_SAY_HI', 'FREE_TEXT'], true)) return false;      // FREE_TEXT = typed by a person
        return strtotime((string) $m->created_at) < $now->getTimestamp() - self::staleHours($ent) * 3600;
    }

    /** Owner 23-12: an old WhatsApp never comes late – whatever still waits after STALE_ALERT_HOURS (24) is dropped, held ones too (the bell and e-mail had it). */
    public static function dropOld(\DateTimeInterface $now): int
    {
        return DB::table('tm_messages')->where('channel', 'WHATSAPP')->where('status', 'QUEUED')->where('created_at', '<', \DateTimeImmutable::createFromInterface($now)->modify('-' . self::staleHours(0) . ' hours')->format('Y-m-d H:i:s'))
            ->update(['status' => 'IGNORED', 'held' => 0, 'send_after' => null, 'note' => 'Too old to send – an old WhatsApp message is never sent late.']);
    }

    private static function wait(object $m, string $why): void
    {
        DB::table('tm_messages')->where('id', $m->id)->update(['status' => 'QUEUED', 'error' => $why]);
    }

    /** A delivery receipt: moves only forward (SENT → DELIVERED → READ); FAILED from the provider is kept with its error. */
    public static function receipt(string $providerId, string $status, ?string $error = null): bool
    {
        $m = DB::table('tm_messages')->where('provider_id', $providerId)->first(); if (! $m) return false;
        $status = strtoupper($status);
        if ($status === 'FAILED') return (bool) DB::table('tm_messages')->where('id', $m->id)->whereIn('status', ['SENT', 'SENDING'])->update(['status' => 'FAILED', 'failed_at' => now(), 'error' => mb_substr((string) $error, 0, 255)]);
        if (! isset(self::ORDER[$status]) || self::ORDER[$status] <= (self::ORDER[$m->status] ?? 99)) return false;      // backwards or unknown: ignored
        return (bool) DB::table('tm_messages')->where('id', $m->id)->update(['status' => $status] + ($status === 'DELIVERED' ? ['delivered_at' => now()] : ['read_at' => now()]));
    }
}
