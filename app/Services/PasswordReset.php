<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * RULES_G_CORE R-G_CORE-65 forgot password: login name AND registered e-mail must match the same active login; the answer is always the same.
 * A one-time link valid RESET_LINK_MINUTES (Settings › Choices, default 30) goes by e-mail (and WhatsApp when a number is on file) through the one message door;
 * the new password follows the password rule (at least 10 characters), every other session of the login ends, everything is logged (never the token).
 */
class PasswordReset
{
    public const ANSWER = 'If the details match, we have sent a link.';

    public static function minutes(?int $ent): int { return max(5, (int) (Choices::get('RESET_LINK_MINUTES', $ent) ?: 30)); }

    /** Owner 06-12 14:06: ONE short, professional English invitation – the same text by e-mail, by the business WhatsApp and for the Owner to send himself. */
    public static function inviteText(string $name, string $login, string $link, string $valid, ?int $ent = null): string
    {
        $wa = trim((string) Settings::get('WA_BUSINESS_NUMBER', $ent, ''));
        return "Hello " . (trim($name) !== '' ? trim(strtok(trim($name), ' ')) : 'there') . ",\n\nYou have been invited to MoreOrderz, the platform our team uses to manage our daily work.\n\n"
            . "Login ID: $login\nSet your password (one-time link, valid for $valid):\n$link\n\nAfterwards you can sign in at " . rtrim((string) config('app.url'), '/') . "\n\n"
            . ($wa !== '' ? "To receive updates on WhatsApp, please save $wa and send it a short \"Hi\".\n\n" : '') . "Kind regards,\nMoreOrderz";
    }

    /** Hours an invitation (a login that never had a password, or one without an e-mail) stays open – long enough to be sent by WhatsApp. */
    public static function inviteHours(?int $ent): int { return max(1, (int) (Settings::get('INVITE_LINK_HOURS', $ent, 48) ?: 48)); }

    /** Owner 06-12 14:06: a person with no e-mail still gets his invitation – the real Owner receives the one-time link and the message, to send by his own WhatsApp. */
    public static function invite(int $userId, object $admin, ?string $ip, ?string &$token = null): array
    {
        if (! SecretLock::realOwner($admin)) throw new \InvalidArgumentException('This person has no e-mail on record – add one to the person first (or ask the Owner to send the invitation).');
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('User not found.');
        if (! (int) $u->f_active) throw new \InvalidArgumentException('This person cannot sign in – switch "Can sign in" on first.');
        $ent = (int) ($u->fk_id_ent ?? 0) ?: null; $h = self::inviteHours($ent); $token = bin2hex(random_bytes(24));
        DB::table('sys_password_resets')->where('user_id', $u->id)->whereNull('used_at')->update(['used_at' => now()]);
        DB::table('sys_password_resets')->insert(['user_id' => $u->id, 'token_hash' => hash('sha256', $token), 'created_at' => now(), 'expires_at' => now()->addHours($h), 'ip' => $ip]);
        Audit::log('t_users', (int) $u->id, 'RESET_REQUEST', ['result' => 'invitation handed to the Owner (no e-mail on record)', 'by' => (int) $admin->id, 'hours' => $h], null, (int) ($u->fk_id_ent ?? 0));
        $link = rtrim((string) config('app.url'), '/') . '/reset/' . $token; $name = (string) ($u->display_name ?: $u->login_id);
        $phone = $u->fk_id_account ? preg_replace('/\D/', '', (string) Connect\Messenger::whatsappOf((int) $u->fk_id_account)) : '';
        $text = self::inviteText($name, (string) $u->login_id, $link, $h . ' hours', $ent); $acc = (int) ($u->fk_id_account ?? 0);
        if ($phone && $acc) Connect\Messenger::queueText((int) ($u->fk_id_ent ?? 0), $acc, '+' . $phone, $text, 't_users', (int) $u->id);      // owner 06-12: also from the MoreOrderz WhatsApp (arrives now if he wrote in the last 24 h, else when he does)
        return ['sent' => false, 'invite_link' => $link, 'minutes' => $h * 60, 'valid' => $h . ' hours', 'to' => $name, 'login' => $u->login_id, 'phone' => $phone ?: null,
            'wa_tool' => ! $phone ? 'none' : (TmQueue::inWindow($acc) ? 'now' : 'waits'), 'account_id' => $acc ?: null,
            'text' => $text,
            'message' => 'No e-mail on record – send the invitation yourself: it opens in your WhatsApp' . ($phone ? ' with his number' : '') . '. The link works once, for ' . $h . ' hours.'];
    }

    /** R-C-45 / R-C-44 "Reset password" by an administrator: the same one-time link, sent to the person's own e-mail on record. Nothing secret is returned. */
    public static function byAdmin(int $userId, object $admin, ?string $ip, ?string &$token = null): array
    {
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('User not found.');
        if (! (int) $u->f_active) throw new \InvalidArgumentException('This person cannot sign in – switch "Can sign in" on first.');
        if ($u->role_code === 'OWNER' && ($admin->role_code ?? '') !== 'OWNER') throw new \InvalidArgumentException('Only the Owner resets the Owner\'s password.');
        $emails = array_values(array_filter(array_merge($u->fk_id_account ? DB::table('t_account_emails')->where('fk_id_account', $u->fk_id_account)->where('f_active', 1)->pluck('email')->all() : [], filter_var($u->login_id, FILTER_VALIDATE_EMAIL) ? [$u->login_id] : [])));
        if (! $emails) return self::invite($userId, $admin, $ip, $token);      // owner 06-12: no e-mail – the Owner sends it by WhatsApp
        $before = (int) DB::table('sys_password_resets')->where('user_id', $u->id)->max('id');
        self::request((string) $u->login_id, (string) $emails[0], $ip, $token);
        if ((int) DB::table('sys_password_resets')->where('user_id', $u->id)->max('id') === $before) throw new \InvalidArgumentException('The link could not be made – try again.');
        Audit::log('t_users', (int) $u->id, 'RESET_REQUEST', ['result' => 'link sent by an administrator', 'by' => (int) $admin->id], null, (int) ($u->fk_id_ent ?? 0));
        $m = $emails[0]; $at = strpos($m, '@'); $shown = substr($m, 0, 1) . '•••' . ($at !== false ? substr($m, $at) : '');
        $ent = (int) ($u->fk_id_ent ?? 0) ?: null; $min = self::minutes($ent);
        $wa = $u->fk_id_account && Connect\Messenger::whatsappOf((int) $u->fk_id_account) && Connect\Messenger::waConnection((int) ($ent ?? 0));
        if (Connect\Messenger::emailReady($ent)) {
            $first = empty($u->password_hash); $valid = $first ? self::inviteHours($ent) . ' hours' : $min . ' minutes';
            $out = ['message' => ($first ? 'Invitation sent – a' : 'A') . ' link to choose a new password was sent by e-mail to ' . $shown . '. It works once, for ' . $valid . '.', 'sent' => true, 'email' => $shown];
            if (SecretLock::realOwner($admin) && $token) {      // owner 06-12 20:37: the Owner also sees the WhatsApp side – what reached, and the message to send from his own WhatsApp
                $acc = (int) ($u->fk_id_account ?? 0); $phone = $acc ? preg_replace('/\D/', '', (string) Connect\Messenger::whatsappOf($acc)) : '';
                $link = rtrim((string) config('app.url'), '/') . '/reset/' . $token; $name = (string) ($u->display_name ?: $u->login_id);
                $out += ['invite_link' => $link, 'valid' => $valid, 'to' => $name, 'login' => $u->login_id, 'phone' => $phone ?: null,
                    'text' => $first ? self::inviteText($name, (string) $u->login_id, $link, $valid, $ent) : "Hello $name, here is your link to choose a new MoreOrderz password (login {$u->login_id}). It works once, for $valid: $link",
                    'wa_tool' => ! $phone ? 'none' : ($acc && TmQueue::inWindow($acc) ? 'now' : 'waits'), 'account_id' => $acc ?: null];
            }
            return $out;
        }
        /* owner 05-12 14:53: the screen said "sent" while no e-mail could leave the server – the person never got it. Now it says so plainly; the real Owner
           gets the link to pass on himself (by his own WhatsApp) – it only lets that person choose his own password, works once, for $min minutes; logged. */
        $out = ['sent' => (bool) $wa, 'email_ready' => false, 'message' => ($wa ? 'Sent by WhatsApp. ' : '') . 'The e-mail to ' . $shown . ' could NOT go out – no e-mail is set up yet (System › API connections › E-mail, your own mail account, e.g. Gmail).'];
        if (\App\Services\SecretLock::realOwner($admin) && $token) {
            $out['invite_link'] = rtrim((string) config('app.url'), '/') . '/reset/' . $token; $out['minutes'] = $min; $out['to'] = $u->display_name ?: $u->login_id; $out['login'] = $u->login_id;
            $out['phone'] = $u->fk_id_account ? (preg_replace('/\D/', '', (string) Connect\Messenger::whatsappOf((int) $u->fk_id_account)) ?: null) : null; $out['text'] = self::inviteText((string) $out['to'], (string) $u->login_id, $out['invite_link'], "$min minutes", $ent);
            $out['message'] .= ' Send him the link yourself – it works once, for ' . $min . ' minutes.';
            Audit::log('t_users', (int) $u->id, 'RESET_REQUEST', ['result' => 'link handed to the Owner – no e-mail set up', 'by' => (int) $admin->id], null, (int) ($u->fk_id_ent ?? 0));
        } else $out['message'] .= ' Ask the Owner to set up e-mail, then press "Reset password" again.';
        return $out;
    }

    /** Step 1. Returns the same answer in every case; $token is filled only for a match (tests / the mailer). */
    public static function request(string $login, string $email, ?string $ip, ?string &$token = null): string
    {
        $login = trim($login); $email = mb_strtolower(trim($email)); $token = null;
        $u = $login !== '' ? DB::table('t_users')->where('login_id', $login)->where('f_active', 1)->first() : null;
        $emails = $u ? array_map('mb_strtolower', array_filter(array_merge($u->fk_id_account ? DB::table('t_account_emails')->where('fk_id_account', $u->fk_id_account)->where('f_active', 1)->pluck('email')->all() : [],
            filter_var($u->login_id, FILTER_VALIDATE_EMAIL) ? [$u->login_id] : []))) : [];
        if (! $u || $email === '' || ! in_array($email, $emails, true)) {
            Audit::log('t_users', $u->id ?? null, 'RESET_REQUEST', ['result' => 'no match', 'ip' => $ip], 'reset: no match', (int) ($u->fk_id_ent ?? 0));
            return self::ANSWER;
        }
        $token = bin2hex(random_bytes(24)); $ent = (int) ($u->fk_id_ent ?? 0) ?: null;
        DB::table('sys_password_resets')->where('user_id', $u->id)->whereNull('used_at')->update(['used_at' => now()]);      // older links stop working
        $first = empty($u->password_hash);      // owner 06-12: a login that never had a password gets the invitation (valid INVITE_LINK_HOURS), not "a new password was asked"
        DB::table('sys_password_resets')->insert(['user_id' => $u->id, 'token_hash' => hash('sha256', $token), 'created_at' => now(), 'expires_at' => $first ? now()->addHours(self::inviteHours($ent)) : now()->addMinutes(self::minutes($ent)), 'ip' => $ip]);
        $link = rtrim((string) config('app.url'), '/') . '/reset/' . $token; $min = self::minutes($ent);
        $body = $first ? self::inviteText((string) ($u->display_name ?: $u->login_id), (string) $u->login_id, $link, self::inviteHours($ent) . ' hours', $ent)
            : "Hello, a new password was asked for your login {$u->login_id}. Open this link within $min minutes to choose it (it works once): $link — If you did not ask for this, do nothing; your password stays as it is.";
        Connect\Messenger::queueEmail((int) ($u->fk_id_ent ?? 0), $u->fk_id_account ? (int) $u->fk_id_account : null, $email, $first ? 'Your invitation to MoreOrderz' : 'Your new password', $body, null, 'PASSWORD_RESET', 't_users', (int) $u->id);
        if ($u->fk_id_account && ($wa = Connect\Messenger::whatsappOf((int) $u->fk_id_account))) Connect\Messenger::queueText((int) ($u->fk_id_ent ?? 0), (int) $u->fk_id_account, $wa, $body, 't_users', (int) $u->id);
        Audit::log('t_users', (int) $u->id, 'RESET_REQUEST', ['result' => 'link sent', 'ip' => $ip], null, (int) ($u->fk_id_ent ?? 0));
        return self::ANSWER;
    }

    /** The open link: the reset row when it is valid, else null. */
    public static function valid(string $token): ?object
    {
        if (! preg_match('/^[0-9a-f]{48}$/', $token)) return null;
        return DB::table('sys_password_resets')->where('token_hash', hash('sha256', $token))->whereNull('used_at')->where('expires_at', '>', now())->first();
    }

    /** Step 2: set the new password; the link works once; every other session of the login ends. */
    public static function reset(string $token, string $new, string $again): string
    {
        $row = self::valid($token) ?? throw new \InvalidArgumentException('This link has expired or was used already. Ask for a new one.');
        if (mb_strlen($new) < 10) throw new \InvalidArgumentException('The new password needs at least 10 characters.');
        if ($new !== $again) throw new \InvalidArgumentException('The two passwords are not the same.');
        $u = DB::table('t_users')->where('id', $row->user_id)->where('f_active', 1)->first() ?? throw new \InvalidArgumentException('This link has expired or was used already. Ask for a new one.');
        if ($why = SelfSignup::weak($new, array_merge(preg_split('/\s+/', (string) $u->display_name) ?: [], [strtok((string) $u->login_id, '@')]))) throw new \InvalidArgumentException($why);      // audit 24-12: the same rule as a new login
        DB::transaction(function () use ($row, $u, $new) {
            DB::table('sys_signin_links')->where('user_id', $u->id)->whereNull('used_at')->update(['used_at' => now()]);      // a sign-in link sent before the new password stops working
            DB::table('sys_password_resets')->where('id', $row->id)->update(['used_at' => now()]);
            DB::table('t_users')->where('id', $u->id)->update(['password_hash' => Hash::make($new), 'remember_token' => null]);
            DB::table('sys_user_sessions')->where('user_id', $u->id)->whereNull('ended_at')->update(['ended_at' => now(), 'end_reason' => 'PWD_RESET']);      // every other session ends (the reset is no sign-in)
        });
        Audit::log('t_users', (int) $u->id, 'UPDATE', ['password' => ['***', '***'], 'by' => 'reset link'], 'password reset', (int) ($u->fk_id_ent ?? 0));
        return 'Your new password is saved. Sign in with it.';
    }
}
