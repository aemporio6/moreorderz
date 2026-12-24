<?php

namespace App\Services;

use App\Services\Connect\Messenger;
use Illuminate\Support\Facades\DB;

/**
 * Owner 16-12 15:54: the Owners are told – on their own WhatsApp and the bell – without stopping anybody's work:
 *  🔑 somebody signed in (the first time that day, or on a new device),
 *  ⚠️ somebody cannot get in (3 wrong passwords / codes in 15 minutes, waiting for approval, network not allowed, papers…),
 *  🔴 somebody opened a high-risk screen (bank, partners, setup, exports…).
 * One message per person, kind and hour (the event key); many waiting messages to one Owner are joined by the queue's flood guard.
 * An Owner's own sign-in / visit is never reported. Choice OWNER_WATCH (ALL / STUCK_DANGER / OFF).
 */
class OwnerWatch
{
    public const FAILS = 3;

    public static function on(string $kind): bool
    {
        $c = (string) Settings::get('OWNER_WATCH', null, 'ALL');
        return $c === 'ALL' || ($c === 'STUCK_DANGER' && $kind !== 'SIGNIN');
    }

    private static function name(object $u): string
    {
        $role = (string) ($u->role_code ?? '');
        return ($u->display_name ?: $u->login_id) . ($role ? ' (' . ucfirst(strtolower(str_replace('_', ' ', $role))) . ')' : '');
    }

    /** Tell every Owner: bell + his WhatsApp (keyed so the same thing is told once an hour). */
    public static function tell(string $kind, ?object $u, string $text, string $link, string $bucket): int
    {
        if (! self::on($kind)) return 0;
        if ($u && Owners::is((int) $u->id)) return 0;
        $ent = (int) ($u->fk_id_ent ?? 0) ?: 1; $n = 0; $base = rtrim((string) config('app.url'), '/');
        foreach (Owners::ids($ent) as $oid) {
            try {
                $key = 'OW:' . $kind . ':' . ($u->id ?? 'x') . ':' . $bucket . ':' . $oid;
                if (\Illuminate\Support\Facades\Cache::add('ow:' . $key, 1, 7200)) Notify::push((int) $oid, 'ACCESS', $text, $link, null, true, $kind === 'SIGNIN' && ! str_contains($text, 'NEW device') ? 'DAY' : 'NOW');
                $acc = (int) DB::table('t_users')->where('id', $oid)->value('fk_id_account');
                $wa = $acc ? preg_replace('/\D/', '', (string) DB::table('t_account')->where('id', $acc)->value('whatsapp_number')) : '';
                if ($wa === '' || DB::table('tm_messages')->where('event_key', $key)->exists()) continue;
                Messenger::queueTextKeyed($ent, $acc, $wa, $text . "\n" . $base . '/' . ltrim($link, '/'), $key, 'OWNER_WATCH');
                $n++;
            } catch (\Throwable $e) { report($e); }
        }
        return $n;
    }

    /** 🔑 signed in – the first time that day, or a new device. */
    public static function signedIn(object $u, string $device, bool $newDevice): int
    {
        $t = '🔑 ' . self::name($u) . ' signed in' . ($newDevice ? ' · NEW device' : '') . ' · ' . $device . ' · ' . now()->format('H:i');
        return self::tell('SIGNIN', $u, $t, '#/security', ($newDevice ? 'D' . substr(md5($device), 0, 6) : '') . now()->format('Ymd'));
    }

    /** ⚠️ cannot get in – the reason and the page that fixes it. */
    public static function stuck(?object $u, string $why, ?string $login = null): int
    {
        $who = $u ? self::name($u) : 'Somebody (login “' . mb_substr((string) $login, 0, 40) . '”)';
        return self::tell('STUCK', $u ?? (object) ['id' => 'L' . substr(md5((string) $login), 0, 8), 'fk_id_ent' => 1], '⚠️ ' . $who . ' cannot sign in – ' . mb_substr($why, 0, 160) . ' · ' . now()->format('H:i'), '#/security', now()->format('YmdH'));
    }

    /** A wrong password / code: the third in 15 minutes tells the Owners. */
    public static function failed(string $login, ?object $u, string $what = 'wrong password'): void
    {
        try {
            $n = (int) DB::table('sys_login_attempts')->where('login_id', mb_substr($login, 0, 150))->where('f_success', 0)->where('created_at', '>=', now()->subMinutes(15))->count();
            if ($n >= self::FAILS) self::stuck($u, $what . ' ' . $n . ' times in 15 minutes', $login);
        } catch (\Throwable $e) { report($e); }
    }

    /** 🔴 a high-risk screen opened (his work goes on – this only tells). */
    public static function danger(object $u, string $route, string $title): int
    {
        return self::tell('DANGER', $u, '🔴 ' . self::name($u) . ' opened ' . ($title !== '' ? $title : $route) . ' (high-risk) · ' . now()->format('H:i'), '#/risk-activity', substr(md5($route), 0, 6) . now()->format('YmdH'));
    }
}
