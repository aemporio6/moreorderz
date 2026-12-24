<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 24-12 18:17: "they fill the e-mail and there is no use in it". The tool's own e-mails about tasks and summaries go as ONE e-mail a day.
 * The parts stay queued (each says so in the message log) until a few minutes after the person's morning summary; then they become one e-mail and are
 * kept as "in the one daily e-mail". What comes later that day waits for the next morning – the bell and the phone have it at once.
 * Never held: sign-in links and codes, statements, capital calls, papers, weekly / monthly reports with a PDF, and anything typed by a person.
 */
class OneMail
{
    public const PARTS = ['N1', 'N2', 'N3', 'N5', 'N6', 'N7', 'N8', 'N10', 'N11', 'N12', 'N13', 'N16', 'N17', 'APPROVED', 'WA_SAY_HI', 'WA_CAP_MAIL'];
    /** A WhatsApp that went by e-mail instead keeps its own weight: these go at once. */
    private const AT_ONCE = ['LOGIN_APPROVAL', 'LOGIN_CODE', 'PASSWORD_RESET', 'CAPITAL_CALL', 'PARTNER_NOTICE', 'STATEMENT', 'PAY_SLIP', 'FREE_TEXT'];
    private const ORDER = ['N13' => 1, 'N16' => 2, 'N17' => 3, 'N7' => 4, 'N5' => 5, 'N2' => 6, 'N3' => 7];
    private const NOTE = 'waits for the one e-mail of the day';

    public static function on(): bool { return Choices::get('MAIL_ONE_A_DAY', null) !== '0'; }

    /** Called before every sending run. Returns the number of daily e-mails made. */
    public static function gather(\DateTimeInterface $now): int
    {
        if (! self::on()) return 0;
        $now = \DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone('UTC')); $made = 0;
        $rows = DB::table('tm_messages')->where('channel', 'EMAIL')->where('status', 'QUEUED')->whereIn('rule_code', self::PARTS)->whereNull('attachment')->where('event_key', 'not like', 'DAY:%')->orderBy('id')
            ->get(['id', 'rule_code', 'template_key', 'to_address', 'subject', 'text', 'user_id', 'fk_id_account', 'fk_id_ent', 'link_table', 'link_id', 'send_after']);
        foreach ($rows->groupBy(fn ($m) => mb_strtolower((string) $m->to_address)) as $to => $ms) {
            $from = $ms->where('link_table', 'tm_messages')->pluck('link_id')->filter()->all();
            $src = $from ? DB::table('tm_messages')->whereIn('id', $from)->pluck('rule_code', 'id') : collect();
            $ms = $ms->reject(fn ($m) => $m->rule_code === 'WA_CAP_MAIL' && (in_array($src[$m->link_id] ?? 'FREE_TEXT', self::AT_ONCE, true) || (($src[$m->link_id] ?? '') === 'OWNER_WATCH' && ! self::hasPhone($m))));
            if ($to === '' || $ms->isEmpty()) continue;
            [$local, $slot] = self::slot($ms->first(), $now); $day = $local->format('Y-m-d'); $key = 'DAY:' . substr(sha1($to), 0, 16) . ':' . $day;
            if ($local < $slot || DB::table('tm_messages')->where('event_key', $key)->exists()) {      // not yet, or today's went already → the next one
                $next = ($local < $slot ? $slot : $slot->modify('+1 day'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                DB::table('tm_messages')->whereIn('id', $ms->pluck('id'))->update(['send_after' => $next, 'note' => self::NOTE]); continue;
            }
            $one = $ms->first();
            DB::transaction(function () use ($ms, $one, $key, $local) {
                DB::table('tm_messages')->insert(['user_id' => $one->user_id, 'fk_id_account' => $one->fk_id_account, 'fk_id_ent' => $one->fk_id_ent, 'rule_code' => 'DAY_MAIL', 'channel' => 'EMAIL', 'direction' => 'OUT', 'to_address' => $one->to_address,
                    'subject' => 'MoreOrderz – your day, ' . $local->format('D d M'), 'text' => self::text($ms->all()), 'event_key' => $key, 'status' => 'QUEUED', 'retry_count' => 0, 'note' => $ms->count() . ' in one e-mail', 'created_at' => now()]);
                DB::table('tm_messages')->whereIn('id', $ms->pluck('id'))->update(['status' => 'IGNORED', 'send_after' => null, 'note' => 'in the one daily e-mail']);
            });
            $made++;
        }
        return $made;
    }

    /** [the person's local time, his moment of today: morning summary + the team summary + 5 minutes]. */
    private static function slot(object $m, \DateTimeImmutable $now): array
    {
        $acc = $m->user_id ? PersonChannels::account((int) $m->user_id) : ($m->fk_id_account ? DB::table('t_account')->where('id', $m->fk_id_account)->first(['id', 'fk_id_ent', 'timezone', 'digest_time']) : null);
        $local = $now->setTimezone(new \DateTimeZone(PersonChannels::tz($acc))); $at = substr((string) ($acc->digest_time ?? ''), 0, 5); if (! preg_match('/^\d\d:\d\d$/', $at)) $at = '08:00';
        return [$local, $local->setTime((int) substr($at, 0, 2), (int) substr($at, 3, 2))->modify('+' . ((int) AlertRules::threshold('team_digest_offset_min') + 5) . ' minutes')];
    }

    /** Does a phone of this person show the tool's messages (then a danger-zone notice need not come by e-mail at once)? */
    private static function hasPhone(object $m): bool
    {
        $uid = (int) ($m->user_id ?: DB::table('t_users')->where('fk_id_account', $m->fk_id_account)->where('f_active', 1)->value('id'));
        return $uid && (DB::table('push_subscriptions')->where('user_id', $uid)->where('last_ok_at', '>=', now()->subDays(3))->exists() || DB::table('sys_devices')->where('user_id', $uid)->where('status', 'ACTIVE')->where('now_at', '>=', now()->subDay())->exists());
    }

    /** The parts under each other, the summary first, the same words once. */
    private static function text(array $ms): string
    {
        usort($ms, fn ($a, $b) => [self::ORDER[$a->rule_code] ?? 9, $a->id] <=> [self::ORDER[$b->rule_code] ?? 9, $b->id]);
        $big = []; $small = []; $seen = [];
        foreach ($ms as $m) {
            $t = trim((string) $m->text); $k = sha1($t); if ($t === '' || isset($seen[$k])) continue; $seen[$k] = 1;
            if (str_contains($t, "\n")) $big[] = $t; else $small[] = '- ' . mb_strimwidth(trim(preg_replace(['~\s*https?://\S+~', '/^Hi [^,]+,\s*/u'], '', $t)), 0, 200, '…');
        }
        if ($small) $big[] = 'ALSO (' . count($small) . ")\n" . implode("\n", array_slice($small, 0, 40)) . (count($small) > 40 ? "\n… and " . (count($small) - 40) . ' more in the bell' : '');
        return mb_substr(implode("\n\n────────────────\n\n", $big), 0, 20000) . "\n\nThis is the one e-mail of the day. What needs you at once shows on your phone and in the bell.";
    }
}
