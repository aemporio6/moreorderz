<?php

namespace App\Services;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/**
 * Phase 9.6 (owner 05-12 03:59 "two-step for everybody who gets a role"). Built on what was there: My account › 2-step sign-in (QR + code,
 * me/two-step), the WhatsApp login code (LoginCode, LOGIN_CODE_ROLES) and Settings › Choices SECURE_2FA.
 *   - after the password, a login without a second step goes through ONE set-up screen (QR + the first code) before anything opens;
 *   - then 10 recovery codes, shown once, kept only as hashes, each works once (My account › New recovery codes);
 *   - nobody switches his own two-step off; the real Owner resets somebody's from the access card (logged);
 *   - the real Owner is NEVER locked out: "Later" lets him in (at most 3 times; each sign-in reminds him), and a trusted device (9.5) asks once.
 */
class TwoStep
{
    public const LATER_MAX = 3;

    /** Does this login need two-step? (every active login; Settings › Choices TWO_STEP_FOR = OFF switches the gate off) */
    public static function required(object $u): bool
    {
        return Choices::get('TWO_STEP_FOR', (int) ($u->fk_id_ent ?? 0) ?: null) !== 'OFF';
    }

    public static function has(object $u): bool { return ! empty($u->totp_secret); }

    /** The set-up: a new secret kept in the session until the first code proves it; the QR to scan. */
    public static function setup(string $secret, string $login): array
    {
        $uri = (new Google2FA())->getQRCodeUrl(config('app.name'), $login, $secret);
        return ['secret' => $secret, 'uri' => $uri, 'qr_svg' => (new Writer(new ImageRenderer(new RendererStyle(200, 1), new SvgImageBackEnd())))->writeString($uri)];
    }

    public static function newSecret(): string { return (new Google2FA())->generateSecretKey(32); }

    /** The first code proves the phone; two-step is on and 10 recovery codes are made (returned once). */
    public static function enable(object $u, string $secret, string $code): array
    {
        if (! (new Google2FA())->verifyKey($secret, preg_replace('/\s+/', '', $code), 1)) throw new \InvalidArgumentException('That code is not right. Check the time on your phone and try the next code.');
        DB::table('t_users')->where('id', $u->id)->update(['totp_secret' => encrypt($secret), 'two_step_later' => 0]);
        Audit::log('t_users', (int) $u->id, 'UPDATE', ['two_step' => ['off', 'on']], 'Two-step set up', (int) ($u->fk_id_ent ?? 0));
        return self::newCodes($u);
    }

    /** 10 new recovery codes (the old ones stop working); returned once, kept as hashes. */
    public static function newCodes(object $u): array
    {
        $codes = []; for ($i = 0; $i < 10; $i++) $codes[] = strtolower(substr(bin2hex(random_bytes(4)), 0, 4) . '-' . substr(bin2hex(random_bytes(4)), 0, 4));
        DB::table('t_users')->where('id', $u->id)->update(['recovery_codes' => json_encode(array_map(fn ($c) => hash('sha256', $u->id . '|' . $c), $codes))]);
        Audit::log('t_users', (int) $u->id, 'UPDATE', ['recovery_codes' => '10 new (kept as hashes)'], null, (int) ($u->fk_id_ent ?? 0));
        return $codes;
    }

    public static function isRecoveryShape(string $code): bool { return (bool) preg_match('/^[0-9a-f]{4}-?[0-9a-f]{4}$/i', trim($code)); }

    /** A recovery code instead of the phone code – works once. */
    public static function useRecovery(object $u, string $code): bool
    {
        $c = strtolower(trim($code)); if (! str_contains($c, '-')) $c = substr($c, 0, 4) . '-' . substr($c, 4);
        $list = json_decode((string) DB::table('t_users')->where('id', $u->id)->value('recovery_codes'), true) ?: [];
        $h = hash('sha256', $u->id . '|' . $c); $i = array_search($h, $list, true);
        if ($i === false) return false;
        unset($list[$i]); DB::table('t_users')->where('id', $u->id)->update(['recovery_codes' => json_encode(array_values($list))]);
        Audit::log('t_users', (int) $u->id, 'LOGIN', ['recovery_code' => 'used (' . count($list) . ' left)'], 'Signed in with a recovery code', (int) ($u->fk_id_ent ?? 0));
        foreach (DB::table('t_users')->where('role_code', 'OWNER')->whereNull('custom_role')->where('f_active', 1)->pluck('id') as $o)
            Notify::push((int) $o, 'ACCESS', '🔑 ' . ($u->display_name ?: $u->login_id) . ' signed in with a recovery code (' . count($list) . ' left)', '#/me');
        return true;
    }

    public static function codesLeft(object $u): int { return count(json_decode((string) DB::table('t_users')->where('id', $u->id)->value('recovery_codes'), true) ?: []); }

    /** The real Owner may go on without it – at most LATER_MAX times. */
    public static function mayLater(object $u): bool { return SecretLock::realOwner($u) && (int) ($u->two_step_later ?? 0) < self::LATER_MAX; }
    public static function later(object $u): int
    {
        DB::table('t_users')->where('id', $u->id)->increment('two_step_later');
        Audit::log('t_users', (int) $u->id, 'UPDATE', ['two_step' => 'later'], 'Two-step set-up put off by the Owner', (int) ($u->fk_id_ent ?? 0));
        return self::LATER_MAX - (int) DB::table('t_users')->where('id', $u->id)->value('two_step_later');
    }

    /** Switching it off: never for oneself while it is required; the real Owner resets another login (it sets up again at the next sign-in). */
    public static function off(object $target, object $by): void
    {
        $self = (int) $target->id === (int) $by->id;
        if ($self && self::required($target)) throw new \InvalidArgumentException('Two-step cannot be switched off – it keeps your login safe. A new phone? Use a recovery code, or ask the Owner to reset it.');
        if (! $self && ! SecretLock::realOwner($by)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner resets somebody\'s two-step.');
        DB::table('t_users')->where('id', $target->id)->update(['totp_secret' => null, 'recovery_codes' => null]);
        DB::table('sys_trusted_devices')->where('user_id', $target->id)->whereNull('ended_at')->update(['ended_at' => now(), 'end_reason' => 'TWO_STEP_RESET', 'signed_in' => 0]);
        Audit::log('t_users', (int) $target->id, 'UPDATE', ['two_step' => ['on', 'reset']], $self ? 'Two-step switched off' : 'Two-step reset by the Owner – set up again at the next sign-in', (int) ($target->fk_id_ent ?? 0));
    }

    /** Who has it (for the security page). */
    public static function overview(): array
    {
        return DB::table('t_users')->where('f_active', 1)->orderBy('display_name')->get(['id', 'display_name', 'login_id', 'role_code', 'totp_secret', 'recovery_codes', 'two_step_later'])
            ->map(fn ($u) => ['id' => (int) $u->id, 'name' => $u->display_name ?: $u->login_id, 'role' => $u->role_code, 'two_step' => ! empty($u->totp_secret),
                'recovery_left' => count(json_decode((string) $u->recovery_codes, true) ?: []), 'later_used' => (int) $u->two_step_later])->all();
    }
}
