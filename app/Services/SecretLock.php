<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Phase 9.3 (owner 05-12 03:59): the real Owner's lock on secrets – bank numbers, IDs, passwords and every vault value.
 * Built on what was there: Vault::reveal (sealed values, every attempt logged), AccHubAdmin::revealPerson (UTR / NI), SecureStep (the phone-app code),
 * the reveals log (Setup › People & accounts compliance › Revealed). What changed:
 *   - a role is never enough: besides the real Owner (role OWNER, no custom role) only the logins he ticks one by one ("May open secrets" on the
 *     access card) may reveal – a Manager, an Owner-like custom role or a hub member with can_reveal no longer opens anything by role alone;
 *   - a named person opens a secret only with his OWN second step every time the secure time has passed – without two-step set up he cannot;
 *   - the real Owner is told at once in the bell ("X looked at <record>: <box>"), never the value; the reveals log keeps it (no value).
 * A view-only login never opens secrets.
 */
class SecretLock
{
    public static function realOwner(?object $u): bool
    {
        return $u && $u->role_code === 'OWNER' && ! $u->custom_role && ! Perm::viewing();
    }

    /** May this login open secrets at all? */
    public static function may(?object $u): bool
    {
        if (! $u || ViewOnly::is($u) || ! (int) ($u->f_active ?? 1)) return false;
        if (self::realOwner($u)) return true;
        return (bool) (int) ($u->may_reveal ?? 0);
    }

    /** The second step before a reveal: the usual secure check; a named (non-Owner) person must have two-step – it is never optional for him. */
    public static function step(Request $r, object $u): ?array
    {
        if (EasyLogin::is($u)) return null;      // Phase 9.6b: a named Partner opens what the Owner gave him without a code
        if (! self::realOwner($u) && empty($u->totp_secret)) return ['need' => 'SETUP', 'message' => 'Opening secrets needs your own two-step sign-in. Set it up under My profile › Two-step sign-in, then open this again.'];
        return SecureStep::needed($r, $u);
    }

    /** After a secret was shown to somebody other than the real Owner: every real Owner is told at once (never the value). */
    public static function told(object $u, string $what, ?string $url = null): void
    {
        if (self::realOwner($u)) return;
        $who = $u->display_name ?: $u->login_id;
        foreach (DB::table('t_users')->where('role_code', 'OWNER')->whereNull('custom_role')->where('f_active', 1)->pluck('id') as $o)
            Notify::push((int) $o, 'ACCESS', "🔓 $who looked at $what – " . date('d M H:i'), $url ?? '#/compliance');
    }

    /** Only the real Owner names who may open secrets; logged. */
    public static function set(int $userId, bool $on, object $by): void
    {
        if (! self::realOwner($by)) throw new \Illuminate\Auth\Access\AuthorizationException('Only the Owner himself decides who may open secrets.');
        $u = DB::table('t_users')->where('id', $userId)->first() ?? throw new \InvalidArgumentException('Person not found.');
        if (self::realOwner($u)) return;
        if ((bool) (int) $u->may_reveal === $on) return;
        DB::table('t_users')->where('id', $userId)->update(['may_reveal' => $on ? 1 : 0]);
        Audit::log('t_users', $userId, 'UPDATE', ['may_reveal' => [(bool) (int) $u->may_reveal, $on]], $on ? 'Access card: may open secrets (named by the Owner)' : 'Access card: may no longer open secrets', (int) ($u->fk_id_ent ?? 0));
    }
}
