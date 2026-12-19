<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Owner 19-12 19:38: every person makes his own login on the sign-in page – name, e-mail (his login), a password he chooses (shown / hidden,
 * strength, a suggestion, typed twice). The new login opens NOTHING until the Owner approves it once and gives the role
 * (Login approvals); until then it is a view-only VA with no shops. Forgot password works with the same e-mail.
 */
class SelfSignup
{
    /** Words a password must not be built on (with the person's own name / e-mail parts added). */
    private const WEAK = ['password', 'passw0rd', 'qwerty', 'abc123', '123456', '12345678', '123456789', 'iloveyou', 'admin', 'welcome', 'letmein', 'moreorderz', 'pakistan', 'lahore', 'karachi', 'ebay', 'amazon', 'football', 'cricket'];

    public static function on(): bool { return ! config('app.practice') && Choices::get('SELF_SIGNUP', 1) !== 'OFF'; }

    /** Is this password good enough? null = yes, else why not (the same rules the page shows while typing). */
    public static function weak(string $pw, array $hints = []): ?string
    {
        if (mb_strlen($pw) < 10) return 'At least 10 characters – a short sentence is easiest, e.g. "Blue tea at 7 pm!".';
        if (mb_strlen($pw) > 200) return 'At most 200 characters.';
        $low = mb_strtolower($pw);
        if (preg_match('/^(.)\1+$/u', $pw) || preg_match('/^(0123456789|1234567890|abcdefghij|qwertyuiop)/', $low)) return 'Not one letter or a row of the keyboard again and again.';
        $rest = $low; $hit = null;
        foreach (array_merge(self::WEAK, array_filter(array_map(fn ($h) => mb_strtolower(trim((string) $h)), $hints), fn ($h) => mb_strlen($h) >= 4)) as $w) if (str_contains($rest, $w)) { $rest = str_replace($w, '', $rest); $hit ??= $w; }
        if ($hit && mb_strlen(preg_replace('/[\d\W_]+/u', '', $rest)) + min(2, mb_strlen(preg_replace('/[^\d\W_]+/u', '', $rest))) < 6) return 'Too close to "' . $hit . '" (your name or a common word) – add words of your own.';
        $kinds = (int) preg_match('/[a-z]/', $pw) + (int) preg_match('/[A-Z]/', $pw) + (int) preg_match('/\d/', $pw) + (int) preg_match('/[^A-Za-z0-9]/', $pw);
        if ($kinds < 2 && mb_strlen($pw) < 16) return 'Mix two kinds (letters and numbers or signs) – or make it 16 characters or more.';
        return null;
    }

    /** The login that holds this e-mail (its login name, or an e-mail of its person). */
    public static function userByEmail(string $email): ?object
    {
        $email = mb_strtolower(trim($email)); if ($email === '') return null;
        $u = DB::table('t_users')->whereRaw('LOWER(login_id) = ?', [$email])->first(); if ($u) return $u;
        $acc = DB::table('t_account_emails')->whereRaw('LOWER(email) = ?', [$email])->where('f_active', 1)->pluck('fk_id_account')->all();
        $hits = $acc ? DB::table('t_users')->whereIn('fk_id_account', $acc)->get() : collect();
        return $hits->count() === 1 ? $hits->first() : null;      // the same e-mail on two persons: not guessed
    }

    public static function create(string $name, string $email, string $pw, string $again, ?string $ip): object
    {
        if (! self::on()) throw new \InvalidArgumentException(config('app.practice') ? 'Make your login on the real tool – the practice copy uses the same logins.' : 'Only the Owner makes logins here – ask him.');
        $name = trim(preg_replace('/\s+/', ' ', strip_tags($name))); $email = mb_strtolower(trim($email));
        if (mb_strlen($name) < 3 || mb_strlen($name) > 80) throw new \InvalidArgumentException('Type your full name (it is shown next to every change you make).');
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 100) throw new \InvalidArgumentException('Type your own e-mail address – you sign in with it and a forgotten password comes to it.');
        if (self::userByEmail($email)) throw new \InvalidArgumentException('This e-mail has a login already – press Sign in, or Forgot? for a new password.');
        if (DB::table('t_users')->whereNotNull('signup_at')->whereNull('access_approved_at')->where('f_active', 1)->count() >= 25) throw new \InvalidArgumentException('Many new logins are waiting for the Owner already – try again tomorrow or ask him.');      // Rule 0: a flood of made-up logins stops here
        if ($pw !== $again) throw new \InvalidArgumentException('The two passwords are not the same.');
        $parts = array_merge(explode(' ', $name), [strtok($email, '@')]);
        if ($why = self::weak($pw, $parts)) throw new \InvalidArgumentException($why);
        $ent = (int) (DB::table('t_users')->where('role_code', 'OWNER')->where('f_active', 1)->orderBy('id')->value('fk_id_ent') ?: 1);
        $id = (int) DB::table('t_users')->insertGetId(['login_id' => $email, 'display_name' => $name, 'password_hash' => Hash::make($pw), 'role_code' => 'VA', 'view_only' => 1, 'f_active' => 1, 'fk_id_ent' => $ent, 'signup_at' => now(),
            'access_approved_at' => null]);
        DB::table('mo_user_scopes')->insert(['user_id' => $id, 'kind' => 'SHOP', 'ref_id' => 0, 'created_at' => now(), 'updated_at' => now()]);      // no shop until the Owner gives them
        Audit::log('t_users', $id, 'INSERT', ['login' => $email, 'name' => $name, 'made_by' => 'himself on the sign-in page', 'ip' => $ip], 'Made his own login – waits for the Owner', $ent);
        return DB::table('t_users')->where('id', $id)->first();
    }

    /** The Owner approves a self-made login the first time: the role he gives (and view only or not). */
    public static function settle(int $userId, ?string $role, bool $viewOnly, object $by): void
    {
        $u = DB::table('t_users')->where('id', $userId)->first(); if (! $u || ! $u->signup_at || $u->access_approved_at) return;
        $role = $role ?: 'VA'; if ($role === 'OWNER' || ! array_key_exists($role, Perm::roles())) throw new \InvalidArgumentException('Choose his role (not Owner).');
        $base = in_array($role, \App\Models\User::ROLES, true) ? $role : (string) (DB::table('mo_roles')->where('role_code', $role)->value('like_role') ?: 'VA');
        DB::table('t_users')->where('id', $userId)->update(['role_code' => $base, 'custom_role' => $base === $role ? null : $role, 'view_only' => $viewOnly ? 1 : 0]);
        DB::table('mo_user_scopes')->where('user_id', $userId)->where('kind', 'SHOP')->where('ref_id', 0)->delete();      // his shops: the ones the Owner ticks (none ticked = by his role)
        Perm::flush();
        Audit::log('t_users', $userId, 'UPDATE', ['role' => ['VA (waiting)', $role], 'view_only' => $viewOnly], 'Self-made login approved by ' . ($by->display_name ?? 'the Owner'), (int) ($u->fk_id_ent ?? 0));
    }
}
