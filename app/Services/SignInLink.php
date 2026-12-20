<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Owner 20-12 13:08 – sign-in without a password, part 2: "Send me a sign-in link".
 * The e-mail (or login) is typed; when it belongs to an active login a one-time link goes to that person's own e-mail (and WhatsApp when on file)
 * through the one message door. The link replaces only the password: every other check of the sign-in still runs (network, onboarding,
 * second step / trusted device, the Owner's approval of a login). The answer is always the same; only the hash of the link is kept; it works once.
 */
class SignInLink
{
    public const ANSWER = 'If this e-mail belongs to a login, a sign-in link is on its way (e-mail and WhatsApp). It works once, for 15 minutes.';
    public const MINUTES = 15;

    /** The active login of a typed e-mail or login name, or null. */
    public static function userFor(string $typed): ?object
    {
        $typed = trim($typed); if ($typed === '') return null;
        $u = DB::table('t_users')->where('login_id', $typed)->where('f_active', 1)->first();
        if (! $u && str_contains($typed, '@')) {
            $m = SelfSignup::userByEmail($typed); if ($m && (int) $m->f_active === 1) $u = $m;
            if (! $u) { $acc = DB::table('t_account_emails')->whereRaw('LOWER(email) = ?', [mb_strtolower($typed)])->where('f_active', 1)->value('fk_id_account');
                if ($acc) $u = DB::table('t_users')->where('fk_id_account', $acc)->where('f_active', 1)->orderBy('id')->first(); }
        }
        return $u ?: null;
    }

    /** Step 1. Same answer in every case; $token is filled only for a match (tests / the mailer). */
    public static function request(string $typed, ?string $ip, bool $remember = true, ?string &$token = null): string
    {
        $token = null; $u = self::userFor($typed);
        if (! $u) { Audit::log('t_users', null, 'LOGIN', ['result' => 'no match', 'ip' => $ip], 'sign-in link: no match', 0); return self::ANSWER; }
        return self::send($u, $ip, $remember, $token)['answer'];
    }

    /** Make the link for this login and send it to his own e-mail / WhatsApp. */
    private static function send(object $u, ?string $ip, bool $remember, ?string &$token): array
    {
        $emails = array_values(array_filter(array_unique(array_map('mb_strtolower', array_merge(
            filter_var($u->login_id, FILTER_VALIDATE_EMAIL) ? [$u->login_id] : [],
            $u->fk_id_account ? DB::table('t_account_emails')->where('fk_id_account', $u->fk_id_account)->where('f_active', 1)->pluck('email')->all() : [])))));
        $wa = $u->fk_id_account ? Connect\Messenger::whatsappOf((int) $u->fk_id_account) : null;
        if (! $emails && ! $wa) { Audit::log('t_users', (int) $u->id, 'LOGIN', ['result' => 'nowhere to send', 'ip' => $ip], null, (int) ($u->fk_id_ent ?? 0)); LoginHelp::tell($u, 'asked for a sign-in link but has no e-mail or WhatsApp on file'); return ['answer' => self::ANSWER, 'email' => null, 'whatsapp' => false]; }
        $token = bin2hex(random_bytes(24));
        DB::table('sys_signin_links')->where('user_id', $u->id)->whereNull('used_at')->update(['used_at' => now()]);      // an older link stops working
        DB::table('sys_signin_links')->insert(['user_id' => $u->id, 'token_hash' => hash('sha256', $token), 'remember' => $remember, 'ip' => $ip, 'created_at' => now(), 'expires_at' => now()->addMinutes(self::MINUTES)]);
        $link = rtrim((string) config('app.url'), '/') . '/login/link/' . $token;
        $body = "Hello, here is your link to sign in to MoreOrderz (login {$u->login_id}). It works once, for " . self::MINUTES . " minutes: $link — If you did not ask for it, do nothing; nobody can use it without your e-mail.";
        $ent = (int) ($u->fk_id_ent ?? 0); $acc = $u->fk_id_account ? (int) $u->fk_id_account : null;
        if ($emails) Connect\Messenger::queueEmail($ent, $acc, $emails[0], 'Your MoreOrderz sign-in link', $body, null, 'LOGIN_LINK', 't_users', (int) $u->id);
        if ($wa && $acc) Connect\Messenger::queueText($ent, $acc, $wa, $body, 't_users', (int) $u->id);
        Audit::log('t_users', (int) $u->id, 'LOGIN', ['result' => 'link sent', 'ip' => $ip, 'email' => (bool) $emails, 'whatsapp' => (bool) $wa], null, $ent);
        return ['answer' => self::ANSWER, 'email' => $emails[0] ?? null, 'whatsapp' => (bool) $wa];
    }

    /** Owner 20-12 (part 4): the Owner / an administrator sends a person his sign-in link – it goes to the person's own e-mail / WhatsApp only. */
    public static function byAdmin(int $userId, object $admin, ?string $ip, ?string &$token = null): array
    {
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('User not found.');
        if (! (int) $u->f_active) throw new \InvalidArgumentException('This person cannot sign in – switch "Can sign in" on first.');
        if ($u->role_code === 'OWNER' && ($admin->role_code ?? '') !== 'OWNER') throw new \InvalidArgumentException('Only the Owner sends the Owner a sign-in link.');
        $r = self::send($u, $ip, true, $token);
        if (! $r['email'] && ! $r['whatsapp']) throw new \InvalidArgumentException('This person has no e-mail or WhatsApp on record – add one to the person first.');
        Audit::log('t_users', (int) $u->id, 'LOGIN', ['result' => 'sign-in link sent by an administrator', 'by' => (int) $admin->id], null, (int) ($u->fk_id_ent ?? 0));
        $m = (string) $r['email']; $at = strpos($m, '@'); $shown = $m !== '' ? substr($m, 0, 1) . '•••' . ($at !== false ? substr($m, $at) : '') : null;
        return ['message' => 'A sign-in link went to ' . implode(' and ', array_filter([$shown ? 'his e-mail ' . $shown : null, $r['whatsapp'] ? 'his WhatsApp' : null])) . '. It works once, for ' . self::MINUTES . ' minutes – no password needed.', 'sent' => true];
    }

    /** Step 2: the link is opened – the row when it is valid (and now used), else null. */
    public static function take(string $token, ?string $ip): ?object
    {
        if (! preg_match('/^[0-9a-f]{48}$/', $token)) return null;
        return DB::transaction(function () use ($token, $ip) {
            $row = DB::table('sys_signin_links')->where('token_hash', hash('sha256', $token))->whereNull('used_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            if (! $row) return null;
            DB::table('sys_signin_links')->where('id', $row->id)->update(['used_at' => now(), 'used_ip' => $ip]);
            return $row;
        });
    }
}
