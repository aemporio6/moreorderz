<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * Phase 9.6b (owner 05-12 11:27 / 11:34): the real Owner – and a Partner – sign in once and are not asked again.
 *   - two-step only at sign-in, once per device; their trusted device does not run out after 30 days (kept while used);
 *   - after that NO code anywhere: not for roles, access cards, bank accounts, backups or the sensitive zone (SecureStep never asks them);
 *   - a Partner still sees and opens only what the Owner gives him (his access card: what he may see, may open secrets …) – only the asking goes;
 *   - for the real Owner, only where a mistake can break things (CONFIRM below) a quick fingerprint / face – when he has one on the device;
 *     without one the page's own "are you sure" is the step. Never a 6-digit code.
 */
class EasyLogin
{
    /** actions that cannot be taken back or change the whole system */
    public const CONFIRM = [
        '#^api/backups/sets/[0-9_\-]+/restore$#' => 'Put a backup set back',
        '#^api/backups/sets/[0-9_\-]+/delete$#' => 'Delete a backup set',
        '#^api/backups/key$#' => 'Make a new backup key',
        '#^api/users/\d+/two-step-off$#' => 'Reset somebody\'s two-step',
        '#^api/owner-options/workspace/\d+$#' => 'Switch off or delete a workspace',
    ];
    public const CONFIRM_SECONDS = 120;
    /** tests of the code mechanism itself use the Owner as a login with every right – they switch this off */
    public static bool $off = false;

    public static function is(?object $u): bool
    {
        if (! $u || self::$off || ViewOnly::is($u)) return false;
        return SecretLock::realOwner($u) || ((string) ($u->role_code ?? '') === 'PARTNER' && ! $u->custom_role);
    }

    /** The Owner's quick confirm before a can-break action (only with a fingerprint / face on his login). */
    public static function confirmNeeded(Request $r, object $u): ?array
    {
        if ($r->isMethod('GET') || ! SecretLock::realOwner($u) || ! Passkeys::count($u)) return null;
        $p = ltrim($r->path(), '/'); $what = null;
        foreach (self::CONFIRM as $rx => $label) if (preg_match($rx, $p)) { $what = $label; break; }
        if (! $what) return null;
        $ok = (array) $r->session()->get('owner_confirm', []);
        if (isset($ok[$p]) && time() - (int) $ok[$p] <= self::CONFIRM_SECONDS) { unset($ok[$p]); $r->session()->put('owner_confirm', $ok); return null; }      // used once
        return ['need' => 'CONFIRM', 'what' => $what, 'path' => $p, 'message' => "$what – confirm with your fingerprint / face."];
    }

    public static function confirmed(Request $r, string $path): void
    {
        $ok = (array) $r->session()->get('owner_confirm', []); $ok[ltrim($path, '/')] = time(); $r->session()->put('owner_confirm', $ok);
    }
}
